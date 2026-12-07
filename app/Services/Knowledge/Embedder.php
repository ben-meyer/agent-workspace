<?php

namespace App\Services\Knowledge;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Embeddings;
use Throwable;

/**
 * Embeds text with the Laravel AI SDK (default embeddings provider, GreenPT via openai-compatible)
 * and falls back to a deterministic local hashed bag-of-words vector when no provider key is
 * configured, so dev, CI and offline installs work. Vectors never leave the VPS except to the
 * configured embeddings provider.
 */
class Embedder
{
    protected static bool $warned = false;

    /** Whether the SDK provider will be used (versus the local fallback). */
    public function usingProvider(): bool
    {
        $driver = config('knowledge.embeddings.driver', 'auto');
        if ($driver === 'local') {
            return false;
        }
        if ($driver === 'provider' || Embeddings::isFaked()) {
            return true;
        }
        $provider = $this->providerName();

        return filled(config("ai.providers.{$provider}.key"));
    }

    public function providerName(): string
    {
        return (string) (config('knowledge.embeddings.provider') ?: config('ai.default_for_embeddings'));
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array
    {
        $texts = array_values($texts);
        if ($texts === []) {
            return [];
        }
        if (! $this->usingProvider()) {
            $this->warnOnce();

            return array_map(fn ($t) => $this->localVector($t), $texts);
        }

        $out = [];
        foreach (array_chunk($texts, max(1, (int) config('knowledge.embeddings.batch_size', 32))) as $batch) {
            // The SDK refuses blank inputs.
            $batch = array_map(fn ($t) => trim($t) === '' ? '.' : $t, $batch);
            $pending = Embeddings::for($batch);
            if ($dims = config('knowledge.embeddings.dimensions')) {
                $pending = $pending->dimensions((int) $dims);
            }
            $response = $pending->generate(
                config('knowledge.embeddings.provider') ?: null,
                config('knowledge.embeddings.model') ?: null,
            );
            foreach ($response->embeddings as $vector) {
                $out[] = array_map('floatval', $vector);
            }
        }

        return $out;
    }

    /** @return list<float> */
    public function embedOne(string $text): array
    {
        return $this->embed([$text])[0];
    }

    /** Query embedding that never throws: null means "use keyword search". @return list<float>|null */
    public function embedQuery(string $text): ?array
    {
        try {
            return $this->embedOne($text);
        } catch (Throwable $e) {
            Log::warning('Knowledge query embedding failed; using keyword search.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Deterministic hashed bag-of-words vector (feature hashing of unigrams and bigrams), L2 normalised.
     *
     * @return list<float>
     */
    public function localVector(string $text): array
    {
        $dims = max(16, (int) config('knowledge.embeddings.fallback_dimensions', 256));
        $vector = array_fill(0, $dims, 0.0);
        $tokens = self::tokens($text);
        $prev = null;
        foreach ($tokens as $token) {
            $this->bump($vector, $token, 1.0, $dims);
            if ($prev !== null) {
                $this->bump($vector, $prev.' '.$token, 0.5, $dims);
            }
            $prev = $token;
        }
        $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector)));
        if ($norm <= 0.0) {
            $vector[0] = 1.0;

            return $vector;
        }

        return array_map(fn ($v) => $v / $norm, $vector);
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);

        return array_values(array_filter($m[0], fn ($t) => mb_strlen($t) > 1 || ctype_digit($t)));
    }

    /** @param list<float> $vector */
    protected function bump(array &$vector, string $feature, float $weight, int $dims): void
    {
        $h = crc32($feature);
        $index = $h % $dims;
        $sign = (crc32('s'.$feature) & 1) ? 1.0 : -1.0;
        $vector[$index] += $sign * $weight;
    }

    protected function warnOnce(): void
    {
        if (! self::$warned) {
            self::$warned = true;
            Log::warning('Knowledge: no embeddings provider API key configured; using the local hashed bag-of-words fallback embedder. Search quality is limited.');
        }
    }

    /** pgvector text literal. @param list<float> $vector */
    public static function literal(array $vector): string
    {
        return '['.implode(',', array_map(fn ($v) => rtrim(rtrim(sprintf('%.8F', $v), '0'), '.') ?: '0', $vector)).']';
    }
}

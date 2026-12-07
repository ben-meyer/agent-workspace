<?php

namespace App\Services\Knowledge;

use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Pulls searchable text out of uploads without extra packages. Returns null when a file type
 * can't be read, in which case the item is stored but marked "not searchable".
 */
class TextExtractor
{
    public function extract(string $absolutePath, string $extension): ?string
    {
        $extension = strtolower($extension);
        $text = match ($extension) {
            'txt', 'md', 'markdown', 'csv' => $this->plain($absolutePath),
            'json' => $this->plain($absolutePath),
            'html', 'htm' => $this->html($absolutePath),
            'pdf' => $this->pdf($absolutePath),
            'docx' => $this->docx($absolutePath),
            default => null,
        };
        if ($text === null) {
            return null;
        }
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, (int) config('knowledge.uploads.max_text_chars', 2_000_000));
    }

    protected function plain(string $path): ?string
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        return $this->utf8($raw);
    }

    protected function html(string $path): ?string
    {
        $raw = $this->plain($path);
        if ($raw === null) {
            return null;
        }

        return self::htmlToText($raw);
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<!--.*?-->#s', ' ', $html) ?? $html;
        $html = preg_replace('#<\s*(br|/p|/div|/li|/tr|/h[1-6]|/section|/article)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;

        return trim(preg_replace("/\n\s*\n\s*\n+/", "\n\n", $text) ?? $text);
    }

    protected function pdf(string $path): ?string
    {
        // pdftotext (poppler) when installed; otherwise the file is stored and marked not searchable.
        try {
            $binary = (new \Symfony\Component\Process\ExecutableFinder)->find('pdftotext');
            if (! $binary) {
                return null;
            }
            $process = new Process([$binary, '-layout', '-enc', 'UTF-8', '-q', $path, '-']);
            $process->setTimeout(60);
            $process->run();

            return $process->isSuccessful() ? $this->utf8($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function docx(string $path): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) {
            return null;
        }
        $xml = preg_replace('#</w:p>#', "\n\n", $xml) ?? $xml;
        $xml = preg_replace('#<w:(tab|br)\b[^>]*/>#', ' ', $xml) ?? $xml;

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    protected function utf8(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        return str_replace("\0", '', $raw);
    }
}

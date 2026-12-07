<?php

namespace App\Services\Knowledge;

/**
 * Splits text into overlapping chunks along headings and paragraphs (~4 characters per token).
 */
class Chunker
{
    /** @return list<string> */
    public function chunk(string $text, ?int $tokens = null, ?int $overlapTokens = null): array
    {
        $max = max(200, (int) (($tokens ?? config('knowledge.chunk.tokens', 800)) * 4));
        $overlap = min((int) ($max / 2), (int) (($overlapTokens ?? config('knowledge.chunk.overlap_tokens', 100)) * 4));

        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return [];
        }

        // Paragraph-ish units: blank-line separated blocks, headings always start a new block.
        $blocks = preg_split('/\n{2,}|\n(?=#{1,6}\s)/', $text) ?: [$text];
        $units = [];
        foreach ($blocks as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            foreach ($this->splitLong($block, $max) as $piece) {
                $units[] = $piece;
            }
        }

        $chunks = [];
        $current = '';
        foreach ($units as $unit) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($unit) + 2 > $max) {
                $chunks[] = $current;
                $tail = $overlap > 0 ? $this->tail($current, $overlap) : '';
                $current = $tail !== '' ? $tail."\n\n".$unit : $unit;
            } else {
                $current = $current === '' ? $unit : $current."\n\n".$unit;
            }
        }
        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return array_values(array_filter(array_map('trim', $chunks), fn ($c) => $c !== ''));
    }

    /** @return list<string> */
    protected function splitLong(string $block, int $max): array
    {
        if (mb_strlen($block) <= $max) {
            return [$block];
        }
        $pieces = [];
        // Prefer sentence / line boundaries.
        $parts = preg_split('/(?<=[.!?])\s+|\n/', $block) ?: [$block];
        $buffer = '';
        foreach ($parts as $part) {
            while (mb_strlen($part) > $max) {
                if ($buffer !== '') {
                    $pieces[] = $buffer;
                    $buffer = '';
                }
                $pieces[] = mb_substr($part, 0, $max);
                $part = mb_substr($part, $max);
            }
            if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($part) + 1 > $max) {
                $pieces[] = $buffer;
                $buffer = $part;
            } else {
                $buffer = $buffer === '' ? $part : $buffer.' '.$part;
            }
        }
        if ($buffer !== '') {
            $pieces[] = $buffer;
        }

        return $pieces;
    }

    protected function tail(string $text, int $chars): string
    {
        if (mb_strlen($text) <= $chars) {
            return $text;
        }
        $tail = mb_substr($text, -$chars);
        // Start at a word boundary.
        $space = mb_strpos($tail, ' ');

        return $space !== false ? ltrim(mb_substr($tail, $space)) : $tail;
    }
}

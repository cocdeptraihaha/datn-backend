<?php

namespace App\Services\Ai;

/** Human-readable plain text only; no HTML or Markdown rendering contract. */
final class AiAnswerText
{
    /** @param  array<int, string>  $items */
    public static function bullets(array $items): string
    {
        return implode("\n", array_map(static fn (string $item): string => '- '.$item, $items));
    }

    /** @param  array<int, string>  $items */
    public static function numbered(array $items): string
    {
        $lines = [];
        foreach (array_values($items) as $index => $item) {
            $lines[] = ($index + 1).'. '.$item;
        }

        return implode("\n", $lines);
    }
}

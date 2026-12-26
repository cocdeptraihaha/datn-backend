<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/** Only narrowly scoped follow-up commands; everything else stays with the existing classifier. */
final class AiStorefrontFollowup
{
    private const ITEM = '(?:(?:cai|loai|san pham|mau)\s+)?(?:thu\s+)?(?<ordinal>\d{1,2}|nhat|mot|hai|ba|bon|tu|nam|sau|bay|tam)';

    /** @return array{action: string, positions: array<int, int>}|null */
    public function parse(string $message): ?array
    {
        $text = trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($message))), " \t\n\r.!?");

        if (preg_match('/^(?:(?:tim|co|cho toi|cho minh|goi y)\s+)?(?:(?:cai|loai|mau|san pham)\s+)?re hon(?:\s+(?:nua|di|khong))?$/D', $text) === 1) {
            return ['action' => 'cheaper', 'positions' => []];
        }

        if (preg_match('/^(?:(?:toi muon|hay|cho toi)\s+)?so sanh\s+(?:hai|2)\s+(?:cai|loai|mau|san pham)(?:\s+(?:nay|do|tren|vua tim))?$/D', $text) === 1) {
            return ['action' => 'compare', 'positions' => []];
        }

        $first = str_replace('?<ordinal>', '?<first>', self::ITEM);
        $second = str_replace('?<ordinal>', '?<second>', self::ITEM);
        if (preg_match('/^(?:hay\s+)?so sanh\s+'.$first.'\s+(?:va|voi)\s+'.$second.'$/D', $text, $match) === 1) {
            return ['action' => 'compare', 'positions' => [$this->position($match['first']), $this->position($match['second'])]];
        }

        if (preg_match('/^(?:(?:tim|goi y)\s+)?(?:san pham\s+)?tuong tu\s+'.$this->item().'$/D', $text, $match) === 1) {
            return ['action' => 'similar', 'positions' => [$this->position($match['ordinal'])]];
        }

        if (preg_match('/^(?:(?:cho toi xem|cho xem|xem|gia cua|gia)\s+)?(?:cai|loai|san pham|mau)\s+(?:nay|do|vua chon)(?:\s+gia bao nhieu)?$/D', $text) === 1) {
            return ['action' => 'select', 'positions' => []];
        }

        // A bare numeral may be a budget; require a product/ordinal word.
        if (preg_match('/^(?:(?:cho toi xem|cho xem|xem|gia cua|gia)\s+)?(?=(?:cai|loai|san pham|mau|thu)\s)'.$this->item().'(?:\s+(?:gia bao nhieu|bao nhieu|di))?$/D', $text, $match) === 1) {
            return ['action' => 'select', 'positions' => [$this->position($match['ordinal'])]];
        }

        return null;
    }

    private function item(): string
    {
        return self::ITEM;
    }

    private function position(string $text): int
    {
        return match ($text) {
            'nhat', 'mot' => 1,
            'hai' => 2,
            'ba' => 3,
            'bon', 'tu' => 4,
            'nam' => 5,
            'sau' => 6,
            'bay' => 7,
            'tam' => 8,
            default => (int) $text,
        };
    }
}

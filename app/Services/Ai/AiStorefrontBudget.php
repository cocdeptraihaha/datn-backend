<?php

namespace App\Services\Ai;

/**
 * Deterministically parse VND limits. A filter has two nullable bounds;
 * null (unbounded) and 0 (zero dong) are deliberately different.
 */
final class AiStorefrontBudget
{
    public const MAX_AMOUNT = 1000000000000;

    private const LOWER = 'từ|tu|trên|tren|cao\s+hơn|cao\s+hon|lớn\s+hơn|lon\s+hon|ít\s+nhất|it\s+nhat|tối\s+thiểu|toi\s+thieu|from|over|more\s+than|at\s+least|>=|≥|>';

    private const UPPER = 'không\s+quá|khong\s+qua|tối\s+đa|toi\s+da|không\s+vượt\s+quá|khong\s+vuot\s+qua|dưới|duoi|thấp\s+hơn|thap\s+hon|ít\s+hơn|it\s+hon|at\s+most|up\s+to|under|less\s+than|<=|≤|<';

    private const BUDGET_WORD = 'ngân\s+sách|ngan\s+sach|budget(?:\s+of)?';

    private const AMOUNT = '(?<number>[+-]?\d[\d.,]*(?:[ \x{00A0}]\d{3})*)(?:\s*(?<unit>triệu|trieu|tỷ|ty|tỉ|ti|nghìn|nghin|ngàn|ngan|million|thousand|billion|k|tr))?(?:\s*(?<currency>đồng|dong|vnd|₫|đ))?';

    /** @return array{min_price:?int,max_price:?int,min_exclusive:bool,max_exclusive:bool} */
    public static function filter(?int $min = null, ?int $max = null, bool $minExclusive = false, bool $maxExclusive = false): array
    {
        return [
            'min_price' => $min,
            'max_price' => $max,
            'min_exclusive' => $min !== null && $minExclusive,
            'max_exclusive' => $max !== null && $maxExclusive,
        ];
    }

    public static function validFilter(mixed $filter): bool
    {
        if (! is_array($filter) || count($filter) !== 4
            || ! array_key_exists('min_price', $filter) || ! array_key_exists('max_price', $filter)
            || ! is_bool($filter['min_exclusive'] ?? null) || ! is_bool($filter['max_exclusive'] ?? null)) {
            return false;
        }

        foreach (['min', 'max'] as $side) {
            $value = $filter[$side.'_price'];
            if ($value === null) {
                if ($filter[$side.'_exclusive']) {
                    return false;
                }
            } elseif (! is_int($value) || $value < 0 || $value > self::MAX_AMOUNT) {
                return false;
            }
        }

        $min = $filter['min_price'];
        $max = $filter['max_price'];

        return $min === null || $max === null || $min < $max
            || ($min === $max && ! $filter['min_exclusive'] && ! $filter['max_exclusive']);
    }

    public static function hasBound(array $filter): bool
    {
        return $filter['min_price'] !== null || $filter['max_price'] !== null;
    }

    /**
     * Null means no pricing intent found. Invalid explicit bounds are refused,
     * not silently sent to the model as an alternative interpretation.
     */
    public function parse(string $message): ?array
    {
        $text = rtrim(trim($message), '.!?');

        if (preg_match('/(?<![\p{L}])(?:không\s+giới\s+hạn(?:\s+(?:giá|ngân\s+sách))?|khong\s+gioi\s+han(?:\s+(?:gia|ngan\s+sach))?|bỏ\s+giới\s+hạn\s+(?:giá|ngân\s+sách)|bo\s+gioi\s+han\s+(?:gia|ngan\s+sach)|mọi\s+mức\s+giá|moi\s+muc\s+gia|no\s+price\s+limit|any\s+price)(?![\p{L}])/iu', $text, $clear, PREG_OFFSET_CAPTURE) === 1) {
            $query = trim(substr($text, 0, $clear[0][1]).' '.substr($text, $clear[0][1] + strlen($clear[0][0])));
            if (preg_match('/\d/', $query) === 1) {
                return ['valid' => false];
            }

            return $this->result(self::filter(), $query, false, false);
        }

        if (($range = $this->parseRange($text)) !== null) {
            return $range;
        }

        $operator = $this->operatorPattern();
        if (preg_match($operator, $text, $op, PREG_OFFSET_CAPTURE) === 1) {
            $offset = $op[0][1] + strlen($op[0][0]);
            $rest = substr($text, $offset);
            if (preg_match('/^'.self::AMOUNT.'(?![\p{L}\p{N}.,])/iu', $rest, $matched) !== 1) {
                return ['valid' => false];
            }

            $after = substr($rest, strlen($matched[0]));
            $before = substr($text, 0, $op[0][1]);

            if ($this->conflicting($before, $after)) {
                return ['valid' => false];
            }

            $amount = $this->amount($matched['number'], $matched['unit'] ?? '');
            if ($amount === null) {
                return ['valid' => false];
            }

            // In Vietnamese shopping conversation, a three-digit price with a
            // comparison and no explicit currency usually means thousand VND.
            // Preserve literal amounts with explicit currency and disclose the assumption.
            $assumed = ($matched['unit'] ?? '') === '' && ($matched['currency'] ?? '') === ''
                && preg_match('/^[1-9]\d{2}$/D', $matched['number']) === 1;
            if ($assumed) {
                $amount *= 1000;
            }

            $opName = trim($op['operator'][0]);
            $isLower = preg_match('/(?:^|\s)(?:'.self::LOWER.')$/iu', $opName) === 1;
            $filter = $isLower
                ? self::filter($amount, null, $this->strictLower($opName))
                : self::filter(null, $amount, false, $this->strictUpper($opName));

            return $this->result($filter, $before.' '.$after, false, $assumed && $isLower, $assumed && ! $isLower);
        }

        // A standalone amount is an inclusive maximum, not a product number.
        if (preg_match('/^'.self::AMOUNT.'$/iu', $text, $matched) === 1) {
            $amount = $this->amount($matched['number'], $matched['unit'] ?? '');

            return $amount === null ? ['valid' => false] : $this->result(self::filter(null, $amount), '', true, false);
        }

        // A malformed two-ended budget must not be reduced to one bound by
        // the model (for example "500kk tới 1tr", or mixed currency).
        if (preg_match('/(?<![\p{L}])(?:từ|tu|from|between|trong\s+khoảng)\s*[+-]?\d/iu', $text) === 1
            || preg_match('/\d[.,\d]*(?:\s*[\p{L}₫$]{1,12})?\s+(?:đến|den|tới|toi|to)\s*[\d+-]/iu', $text) === 1) {
            return ['valid' => false];
        }

        return null;
    }

    private function parseRange(string $text): ?array
    {
        $lo = str_replace(['?<number>', '?<unit>', '?<currency>'], ['?<lo_number>', '?<lo_unit>', '?<lo_currency>'], self::AMOUNT);
        $hi = str_replace(['?<number>', '?<unit>', '?<currency>'], ['?<hi_number>', '?<hi_unit>', '?<hi_currency>'], self::AMOUNT);
        $regex = '/(?<![\p{L}\p{N}.,+-])(?:(?<lo_op>'.self::LOWER.')\s*)?'.$lo
            .'\s*(?<sep>đến|den|tới|toi|to|và|va|and|[-–—])\s*(?:(?<hi_op>'.self::UPPER.')\s*)?'.$hi
            .'(?![\p{L}\p{N}.,])/iu';

        if (preg_match($regex, $text, $range, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $get = fn (string $key): string => $range[$key][0] ?? '';
        $before = substr($text, 0, $range[0][1]);
        $after = substr($text, $range[0][1] + strlen($range[0][0]));
        $loOp = $get('lo_op');
        $hiOp = $get('hi_op');
        $sep = mb_strtolower($get('sep'));

        // Conjunction alone is not a price range. Require two directed
        // bounds ("trên 500k và dưới 1tr").
        if (in_array($sep, ['và', 'va', 'and'], true) && ($loOp === '' || $hiOp === '')) {
            return ['valid' => false];
        }

        $min = $this->amount($get('lo_number'), $get('lo_unit'));
        $max = $this->amount($get('hi_number'), $get('hi_unit'));
        if ($min === null || $max === null || $this->conflicting($before, $after)) {
            return ['valid' => false];
        }

        $lowBareSmall = $get('lo_unit') === '' && $get('lo_currency') === '' && $min > 0 && $min < 1000;
        $highBareSmall = $get('hi_unit') === '' && $get('hi_currency') === '' && $max > 0 && $max < 1000;
        $assumed = false;

        // The common Vietnamese shorthand "từ 500 tới 1tr" is read as
        // 500 thousand ONLY in this explicit paired-unit context. Echo the
        // assumption in the answer; other ambiguous ranges ask for units.
        if ($lowBareSmall && preg_match('/^[1-9]\d{2}$/D', $get('lo_number')) === 1
            && preg_match('/^(?:từ|tu)$/iu', $loOp) === 1
            && in_array($sep, ['đến', 'den', 'tới', 'toi'], true)
            && preg_match('/^(?:tr|triệu|trieu|k|nghìn|nghin|ngàn|ngan)$/iu', $get('hi_unit')) === 1) {
            $min *= 1000;
            $assumed = true;
        } elseif ($lowBareSmall || $highBareSmall) {
            // Non-price numeric ranges such as product model "12-13"
            // should still reach the normal product intent classifier.
            if ($loOp === '' && $hiOp === '' && $get('lo_unit') === '' && $get('hi_unit') === ''
                && $get('lo_currency') === '' && $get('hi_currency') === '' && $lowBareSmall && $highBareSmall
                && in_array($sep, ['-', '–', '—'], true)) {
                return null;
            }

            return ['valid' => false];
        }

        $filter = self::filter($min, $max, $this->strictLower($loOp), $this->strictUpper($hiOp));
        if (! self::validFilter($filter)) {
            return ['valid' => false];
        }

        return $this->result($filter, $before.' '.$after, false, $assumed);
    }

    private function operatorPattern(): string
    {
        return '/(?<![\p{L}\p{N}])(?<operator>(?:'.self::BUDGET_WORD.')\s+(?:'.self::LOWER.'|'.self::UPPER.')|'.self::UPPER.'|'.self::LOWER.'|'.self::BUDGET_WORD.')(?![\p{L}])\s*(?:là|la|:)?\s*/iu';
    }

    private function conflicting(string $before, string $after): bool
    {
        return preg_match($this->operatorPattern(), $after) === 1
            || preg_match($this->operatorPattern(), rtrim($before)) === 1
            || preg_match('/^\s*(?:[-–—]|đến\b|den\b|tới\b|toi\b|to\b|(?:and|và|va|hoặc|hoac)\s+\d|usd\b|eur\b|\$|\d)/iu', $after) === 1
            || preg_match('/(?:^|\s)(?:từ|tu|from|between|trong\s+khoảng)\s*[\d+-]/iu', $before) === 1;
    }

    private function strictLower(string $word): bool
    {
        return preg_match('/(?:^|\s)(?:trên|tren|cao\s+hơn|cao\s+hon|lớn\s+hơn|lon\s+hon|over|more\s+than|>)$/iu', $word) === 1;
    }

    private function strictUpper(string $word): bool
    {
        return preg_match('/(?:^|\s)(?:dưới|duoi|thấp\s+hơn|thap\s+hon|ít\s+hơn|it\s+hon|under|less\s+than|<)$/iu', $word) === 1;
    }

    private function result(array $filter, string $query, bool $bare, bool $assumed, bool $assumedUpper = false): array
    {
        return [
            'valid' => true,
            'filter' => $filter,
            'query' => trim($query, " \t\n\r\0\x0B.,;!?"),
            'bare' => $bare,
            'assumed_lower' => $assumed,
            'assumed_upper' => $assumedUpper,
        ];
    }

    private function amount(string $number, string $unit): ?int
    {
        $unit = mb_strtolower($unit);
        $multiplier = match ($unit) {
            '' => 1,
            'k', 'nghìn', 'nghin', 'ngàn', 'ngan', 'thousand' => 1000,
            'tr', 'triệu', 'trieu', 'million' => 1000000,
            'tỷ', 'ty', 'tỉ', 'ti', 'billion' => 1000000000,
            default => 0,
        };

        if ($multiplier === 0 || str_starts_with($number, '-') || str_starts_with($number, '+')) {
            return null;
        }

        if ($multiplier === 1) {
            if (preg_match('/^\d{1,13}$/D', $number) === 1) {
                $digits = $number;
            } elseif (preg_match('/^\d{1,3}([., \x{00A0}])\d{3}(?:\1\d{3})*$/uD', $number) === 1) {
                $digits = preg_replace('/[., \x{00A0}]/u', '', $number);
            } else {
                return null;
            }

            $amount = (int) $digits;
        } else {
            $maxFraction = match ($multiplier) {
                1000 => 3, 1000000 => 6, default => 9
            };
            if (preg_match('/^(\d{1,10})(?:[.,](\d{1,'.$maxFraction.'}))?$/D', $number, $parts) !== 1) {
                return null;
            }

            // A dotted grouped decimal with a multiplier is ambiguous.
            if (preg_match('/^\d{1,3}\.\d{3}$/D', $number) === 1) {
                return null;
            }

            $whole = (int) $parts[1];
            if ($whole > intdiv(self::MAX_AMOUNT, $multiplier)) {
                return null;
            }

            $fraction = $parts[2] ?? '';
            $amount = $whole * $multiplier;
            if ($fraction !== '') {
                $amount += (int) $fraction * intdiv($multiplier, 10 ** strlen($fraction));
            }
        }

        return $amount >= 0 && $amount <= self::MAX_AMOUNT ? $amount : null;
    }

    /**
     * A model-proposed inclusive maximum with no explicit comparison still
     * needs a unique real stated currency/price amount.
     */
    public function matchesModelAmount(string $message, int $amount): bool
    {
        $priceWording = preg_match('/(?<![\p{L}])(?:giá|gia|price|budget|tầm|tam|khoảng|khoang)(?![\p{L}])/iu', $message) === 1;
        preg_match_all('/(?<![\p{L}\p{N}.,])'.self::AMOUNT.'(?![\p{L}\p{N}.,])/iu', rtrim(trim($message), '.!?'), $matches, PREG_SET_ORDER);
        $amounts = [];

        foreach ($matches as $candidate) {
            $currency = ($candidate['unit'] ?? '') !== '' || ($candidate['currency'] ?? '') !== '';
            if (! $currency && ! $priceWording) {
                continue;
            }
            $value = $this->amount($candidate['number'], $candidate['unit'] ?? '');
            if ($value === null) {
                return false;
            }
            $amounts[] = $value;
        }

        return count(array_unique($amounts)) === 1 && $amounts[0] === $amount;
    }

    public function isCatalogOnly(string $query): bool
    {
        $query = mb_strtolower(trim($query));

        return $query === '' || preg_match('/^(?:(?:tôi|toi|mình|minh|em)\s+(?:muốn|muon|cần|can)\s+)?(?:(?:tìm|tim|xem|gợi ý|goi y|cho xem|cho tôi xem|browse|find|show)\s*)?(?:(?:các|cac|những|nhung|all|tất\s+cả|tat\s+ca)\s+)?(?:sản phẩm|san pham|món|mon|đồ|do|products?|items?|giá|gia|price)?[.!?]?$/iu', $query) === 1;
    }
}

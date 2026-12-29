<?php

namespace App\Services\Ai;

use App\Services\Reporting\ReportDateRange;
use Illuminate\Support\Str;

/**
 * Explicit elapsed-age thresholds for the current confirmation queue, not
 * historical report windows. Never takes a field name or expression from chat.
 */
final class AiPendingOrderAge
{
    public const MAX_HOURS = ReportDateRange::MAX_RANGE_DAYS * 24;

    public static function tokenHours(string $token): ?int
    {
        if (preg_match('/\Aage:([1-9]\d{0,4})h\z/', $token, $match) !== 1) {
            return null;
        }

        $hours = (int) $match[1];

        return $hours <= self::MAX_HOURS ? $hours : null;
    }

    /**
     * A narrow local route for unambiguous, read-only questions. Other
     * natural-language requests still pass through the normal classifier.
     */
    public static function isExplicitQuestion(string $message): bool
    {
        $text = self::normalize($message);
        $subject = '(?:(?:co|shop co|liet ke|xem|kiem tra|cho toi xem|cho minh xem|cho toi biet)\s+)?(?:bao nhieu\s+)?don(?: hang)?(?: nao)?';
        $confirmation = '(?:(?:dang )?cho (?:shop )?xac nhan|chua (?:duoc )?xac nhan|can (?:duoc )?xac nhan)';
        $age = '(?:(?:hon|tren|qua|da cho)\s+)?(?:-?\d+|mot|hai|ba)\s*(?:ngay|gio)(?:\s+roi)?';
        $modifier = '(?:gap|khan cap|qua han|lau|uu tien|ko|khong|nao|vay|nhe|a|roi|'.$age.')';

        return preg_match('/\A'.$subject.'\s+'.$confirmation.'(?:\s+'.$modifier.')*\z/', $text) === 1;
    }

    public static function isFollowup(string $message): bool
    {
        $text = self::normalize($message);
        $text = (string) preg_replace('/\A(?:con|the con|vay con|the|vay)\s+/', '', $text);
        $text = (string) preg_replace('/\s+(?:thi sao|the nao|thi the nao|nhe|di|a|vay)\z/', '', $text);

        return preg_match('/\A(?:(?:hon|tren|qua|da cho)\s+)?(?:-?\d+|mot|hai|ba)\s*(?:ngay|gio)\z/', $text) === 1;
    }

    /** @return array{kind: 'age', hours: int}|array{kind: 'invalid', message: string}|null */
    public static function parse(string $message): ?array
    {
        $text = self::normalize($message);
        $age = '/(?<![\w\/])(-?\d+|mot|hai|ba)\s*(ngay|gio)\b/';
        $hasAge = preg_match_all($age, $text, $matches, PREG_SET_ORDER);
        $urgent = preg_match('/\b(gap|khan cap|qua han|lau|uu tien)\b/', $text) === 1;
        $explicitAge = preg_match('/\b(hon|tren|qua|da cho)\s+(?:-?\d+|mot|hai|ba)\s*(?:ngay|gio)\b/', $text) === 1;

        if ($hasAge === false) {
            return self::invalid();
        }

        if ($hasAge === 0) {
            return $urgent ? ['kind' => 'age', 'hours' => 24] : null;
        }

        // The age report must not reinterpret a requested historical period
        // as a wait threshold. Ask for a clear comparison instead.
        if ((! $explicitAge && ! $urgent && ! self::isFollowup($message) && ! self::isExplicitQuestion($message))
            || preg_match('/\b(gan nhat|gan day|hom nay|tuan nay|thang nay)\b/', $text) === 1
            || preg_match('/\d+[.,]\d+\s*(ngay|gio)\b/', $text) === 1
            || $hasAge !== 1) {
            return self::invalid();
        }

        $value = match ($matches[0][1]) {
            'mot' => 1,
            'hai' => 2,
            'ba' => 3,
            default => (int) $matches[0][1],
        };
        $factor = $matches[0][2] === 'ngay' ? 24 : 1;
        if ($value < 1 || $value > intdiv(self::MAX_HOURS, $factor)) {
            return self::invalid();
        }

        return ['kind' => 'age', 'hours' => $value * $factor];
    }

    /** @return array{kind: 'invalid', message: string} */
    private static function invalid(): array
    {
        return [
            'kind' => 'invalid',
            'message' => 'Vui lòng chọn một ngưỡng chờ hợp lệ, ví dụ đơn chưa xác nhận hơn 1 ngày hoặc hơn 36 giờ.',
        ];
    }

    private static function normalize(string $message): string
    {
        $text = Str::lower(Str::ascii($message));
        $text = str_replace(['(', ')', '?', '!'], ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text), " \t\n\r.");
    }
}

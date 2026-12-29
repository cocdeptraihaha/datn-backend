<?php

namespace App\Services\Ai;

use App\Services\Reporting\ReportDateRange;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class AiReportPeriod
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** @var array<int, string> */
    public const PERIODS = ['today', 'week', 'month', '7d', '30d'];

    /**
     * Parse a Vietnamese merchant report message into a single period, a
     * monthly series, a two-quarter comparison or an explicit invalid result.
     * Invalid explicit dates never fall through to the default 30-day window.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $message, ?CarbonInterface $now = null): array
    {
        $asOf = ($now ?? now())->timestamp;
        $localNow = CarbonImmutable::createFromTimestamp($asOf, self::TIMEZONE);
        $folded = Str::lower(Str::ascii($message));
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $folded));
        $dateFolded = self::normalizeVietnameseDates(
            self::normalizeShortDates(self::normalizeIsoDates($normalized), $localNow->year),
            $localNow->year,
        );

        if (preg_match('/\b\d+[.,]\d+\s*(ngay|tuan|thang|quy|nam|days?|weeks?|months?|quarters?|years?)\b/', $normalized) === 1) {
            return self::invalid('Vui lòng nhập một khoảng thời gian bằng số nguyên hoặc ngày bắt đầu và ngày kết thúc.');
        }

        // Validate any explicit DD/MM/YYYY token before period matching so
        // malformed dates cannot silently become the default 30-day report.
        if (preg_match_all('/\b(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})\b/', $dateFolded, $dateMatches, PREG_SET_ORDER) > 0) {
            foreach ($dateMatches as $match) {
                if (! self::isValidDateParts((int) $match[1], (int) $match[2], (int) $match[3])) {
                    return self::invalid('Ngày '.$match[0].' không hợp lệ. Vui lòng nhập ngày theo định dạng DD/MM/YYYY.');
                }
            }
        }

        // Compare two quarters, e.g. "so sánh doanh thu quý 1 và quý 2 năm 2026".
        $quarterMentions = self::quarterMentions($dateFolded);
        if (preg_match('/\b(so sanh|so voi)\b/', $dateFolded) === 1 && preg_match('/\b(quy|q)\b|\bq\s*\d/', $dateFolded) === 1) {
            if (count($quarterMentions) < 2) {
                return self::invalid('Vui lòng nêu rõ hai quý hợp lệ để so sánh, ví dụ quý 1 và quý 2 năm 2026.');
            }

            $quarters = array_slice($quarterMentions, 0, 2);
            $explicitYear = null;

            foreach ($quarters as $quarter) {
                if ($quarter['year'] !== null) {
                    $explicitYear = $quarter['year'];
                    break;
                }
            }

            $fallbackYear = $explicitYear ?? $localNow->year;
            $resolvedQuarters = [];

            foreach ($quarters as $quarter) {
                $year = $quarter['year'] ?? $fallbackYear;

                if (! self::isValidYear($year)) {
                    return self::invalid('Năm '.$year.' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
                }

                $token = sprintf('quarter:%04d-Q%d', $year, $quarter['quarter']);
                $resolvedQuarters[] = [
                    'period' => $token,
                    'resolved' => self::resolve($token, $asOf),
                ];
            }

            return [
                'kind' => 'compare',
                'quarters' => $resolvedQuarters,
                'as_of' => $asOf,
            ];
        }

        // Monthly series by year, e.g. "doanh thu theo tháng năm 2026".
        if (preg_match('/\b(theo\s+(?:tung\s+)?thang|tung\s+thang|moi\s+thang|cac\s+thang|doanh\s+thu\s+hang\s+thang|don\s+hang\s+hang\s+thang)\b/', $dateFolded) === 1) {
            $year = $localNow->year;

            if (preg_match('/\bnam\s+(\d+)\b/', $dateFolded, $yearMatch) === 1) {
                if (strlen($yearMatch[1]) !== 4 || ! self::isValidYear((int) $yearMatch[1])) {
                    return self::invalid('Năm '.$yearMatch[1].' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
                }

                $year = (int) $yearMatch[1];
            } elseif (preg_match('/\b(\d{4})\b/', $dateFolded, $yearMatch) === 1) {
                if (! self::isValidYear((int) $yearMatch[1])) {
                    return self::invalid('Năm '.$yearMatch[1].' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
                }

                $year = (int) $yearMatch[1];
            }

            $token = sprintf('year:%04d', $year);

            return [
                'kind' => 'series',
                'year' => $year,
                'period' => $token,
                'as_of' => $asOf,
                'resolved' => self::resolve($token, $asOf),
            ];
        }

        // Custom inclusive date range, e.g. "từ 01/12/2026 đến 15/12/2026".
        $datePart = '(?:ngay\s+)?(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})';
        if (preg_match('/\b(?:tu\s+)?'.$datePart.'\s*(?:den|toi|[\-–—])\s*'.$datePart.'\b/', $dateFolded, $rangeMatch) === 1) {
            $from = self::toIsoDate((int) $rangeMatch[1], (int) $rangeMatch[2], (int) $rangeMatch[3]);
            $to = self::toIsoDate((int) $rangeMatch[4], (int) $rangeMatch[5], (int) $rangeMatch[6]);

            if ($from === null || $to === null) {
                return self::invalid('Khoảng ngày không hợp lệ. Vui lòng nhập ngày theo định dạng DD/MM/YYYY.');
            }

            if ($from > $to) {
                return self::invalid('Ngày bắt đầu phải trước hoặc bằng ngày kết thúc.');
            }

            try {
                ReportDateRange::assertSupported($from, $to, 'day');
            } catch (\InvalidArgumentException $exception) {
                return self::invalid($exception->getMessage());
            }

            $token = 'range:'.$from.':'.$to;

            return self::single($token, $asOf);
        }

        if (preg_match('/\bhom kia\b/', $normalized) === 1) {
            return self::single('day:'.$localNow->subDays(2)->format('Y-m-d'), $asOf);
        }

        if (preg_match('/\b(hom qua|yesterday)\b/', $normalized) === 1) {
            return self::single('day:'.$localNow->subDay()->format('Y-m-d'), $asOf);
        }

        if (preg_match('/(?<!\d )\b(tuan truoc|tuan vua roi|last week|previous week)\b/', $normalized) === 1) {
            $start = $localNow->startOfWeek(CarbonInterface::MONDAY)->subWeek();

            return self::single('range:'.$start->format('Y-m-d').':'.$start->addDays(6)->format('Y-m-d'), $asOf);
        }

        // Preserve the original relative calendar periods and labels.
        foreach ([
            'today' => '/\b(hom nay|today)\b/',
            'week' => '/\b(tuan nay|this week)\b/',
            'month' => '/\b(thang nay|this month)\b/',
        ] as $token => $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return self::single($token, $asOf);
            }
        }

        // Relative previous/current larger calendar units.
        if (preg_match('/(?<!\d )\b(quy truoc|previous quarter|last quarter)\b/', $normalized) === 1) {
            $start = $localNow->startOfQuarter()->subQuarter();

            return self::single(sprintf('quarter:%04d-Q%d', $start->year, $start->quarter), $asOf);
        }

        if (preg_match('/\bquy nay\b/', $normalized) === 1) {
            $start = $localNow->startOfQuarter();

            return self::single(sprintf('quarter:%04d-Q%d', $start->year, $start->quarter), $asOf);
        }

        if (preg_match('/(?<!\d )\b(thang truoc|thang vua roi|last month|previous month)\b/', $normalized) === 1) {
            $start = $localNow->startOfMonth()->subMonth();

            return self::single('month:'.$start->format('Y-m'), $asOf);
        }

        if (preg_match('/(?<!\d )\bnam truoc\b/', $normalized) === 1) {
            return self::single(sprintf('year:%04d', $localNow->year - 1), $asOf);
        }

        if (preg_match('/\bnam nay\b/', $normalized) === 1) {
            return self::single(sprintf('year:%04d', $localNow->year), $asOf);
        }

        // Explicit single day from one DD/MM/YYYY token.
        if (preg_match_all('/\b(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})\b/', $dateFolded, $singleDates, PREG_SET_ORDER) > 0) {
            if (count($singleDates) !== 1) {
                return self::invalid('Chỉ hỗ trợ một ngày hoặc khoảng ngày dạng từ DD/MM/YYYY đến DD/MM/YYYY.');
            }

            $match = $singleDates[0];
            $iso = self::toIsoDate((int) $match[1], (int) $match[2], (int) $match[3]);

            if ($iso === null) {
                return self::invalid('Ngày '.$match[0].' không hợp lệ. Vui lòng nhập ngày theo định dạng DD/MM/YYYY.');
            }

            return self::single('day:'.$iso, $asOf);
        }

        // Explicit single month, e.g. "tháng 11/2026" or "tháng 11 năm 2026".
        if (preg_match('/\bthang\s+(\d{1,2})\b(?:\s*[\/\-]\s*(\d{4})|\s+(?:nam\s+)?(\d{4}))?/', $dateFolded, $monthMatch) === 1) {
            $month = (int) $monthMatch[1];
            $yearRaw = ($monthMatch[2] ?? '') !== '' ? $monthMatch[2] : ($monthMatch[3] ?? '');
            $year = $yearRaw !== '' ? (int) $yearRaw : $localNow->year;

            if ($month < 1 || $month > 12) {
                return self::invalid('Tháng '.$month.' không hợp lệ. Vui lòng nhập tháng từ 1 đến 12.');
            }

            if (! self::isValidYear($year)) {
                return self::invalid('Năm '.$year.' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
            }

            return self::single(sprintf('month:%04d-%02d', $year, $month), $asOf);
        }

        // Explicit single quarter, e.g. "quý 3/2026", "Q3/2026", "quý III năm 2026".
        if (preg_match('/\b(?:quy|q)\s*(\d{1,2}|iv|iii|ii|i)\b(?:\s*(?:[\/\-]\s*|nam\s+)?(\d{4}))?/', $dateFolded, $quarterMatch) === 1) {
            $quarter = self::parseQuarter($quarterMatch[1]);
            $year = ($quarterMatch[2] ?? '') !== '' ? (int) $quarterMatch[2] : $localNow->year;

            if ($quarter < 1 || $quarter > 4) {
                return self::invalid('Quý '.$quarterMatch[1].' không hợp lệ. Vui lòng nhập quý từ 1 đến 4.');
            }

            if (! self::isValidYear($year)) {
                return self::invalid('Năm '.$year.' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
            }

            return self::single(sprintf('quarter:%04d-Q%d', $year, $quarter), $asOf);
        }

        // Explicit single year, e.g. "năm 2026".
        if (preg_match('/\bnam\s+(\d+)\b/', $dateFolded, $yearMatch) === 1) {
            if (strlen($yearMatch[1]) !== 4 || ! self::isValidYear((int) $yearMatch[1])) {
                return self::invalid('Năm '.$yearMatch[1].' không hợp lệ. Vui lòng nhập năm từ 1900 đến 2100.');
            }

            return self::single(sprintf('year:%04d', (int) $yearMatch[1]), $asOf);
        }

        // A relative number of calendar months/quarters/years uses an
        // inclusive local date range. Its actual dates are explicit in the answer.
        if (preg_match('/(?<![\w\/])(-?\d+)\s*(thang|quy|nam|months?|quarters?|years?)\b(?:\s+(?:gan nhat|gan day|qua|truoc))?/', $normalized, $calendarDuration) === 1) {
            $multiplier = match ($calendarDuration[2]) {
                'quy', 'quarter', 'quarters' => 3,
                'nam', 'year', 'years' => 12,
                default => 1,
            };
            $value = (int) $calendarDuration[1];
            if ($value < 1 || $value > intdiv(120, $multiplier)) {
                return self::invalid('Khoảng thời gian báo cáo không được vượt quá 10 năm.');
            }
            $from = $localNow->subMonthsNoOverflow($value * $multiplier)->format('Y-m-d');
            $to = $localNow->format('Y-m-d');

            if (! ReportDateRange::isSupported($from, $to)) {
                return self::invalid('Khoảng ngày báo cáo vượt quá giới hạn '.ReportDateRange::MAX_RANGE_DAYS.' ngày.');
            }

            return self::single('range:'.$from.':'.$to, $asOf);
        }

        // Rolling intervals are bounded by the same maximum as normal reports.
        // Keep the exact timestamp semantics of the old 7d/30d tokens.
        $rolling = [];
        if (preg_match_all('/(?<![\w\/])(-?\d+)\s*(ngay|days?|tuan|weeks?)\b/', $normalized, $durationMatches, PREG_SET_ORDER) > 0) {
            foreach ($durationMatches as $duration) {
                $multiplier = in_array($duration[2], ['tuan', 'week', 'weeks'], true) ? 7 : 1;
                $value = (int) $duration[1];
                if ($value < 1 || $value > intdiv(ReportDateRange::MAX_RANGE_DAYS, $multiplier)) {
                    return self::invalid('Khoảng ngày báo cáo phải từ 1 đến '.ReportDateRange::MAX_RANGE_DAYS.' ngày.');
                }

                $rolling[] = $value * $multiplier;
            }
        }
        $rolling = array_values(array_unique($rolling));
        if (count($rolling) > 1) {
            return self::invalid('Vui lòng chọn một khoảng thời gian mỗi lần, ví dụ 14 ngày gần nhất.');
        }

        if ($rolling !== []) {
            return self::single($rolling[0].'d', $asOf);
        }

        if (preg_match('/\b(bay ngay|tuan qua|past week)\b/', $normalized) === 1) {
            return self::single('7d', $asOf);
        }

        if (preg_match('/\b(ngay|thang|quy|q|nam)\s+\d/', $normalized) === 1
            || preg_match('/\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{1,4}\b/', $normalized) === 1
            || preg_match('/\b(ngay\s+(mai|kia|qua)|thang\s+sau|quy\s+sau|nam\s+sau)\b/', $normalized) === 1) {
            return self::invalid('Kỳ báo cáo không hợp lệ hoặc chưa được hỗ trợ. Vui lòng dùng ngày DD/MM/YYYY, tháng MM/YYYY, quý 1-4/YYYY, năm YYYY hoặc khoảng từ DD/MM/YYYY đến DD/MM/YYYY.');
        }

        return self::single('30d', $asOf);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromMessage(string $message, ?CarbonInterface $now = null): array
    {
        $parsed = self::parse($message, $now);

        if (($parsed['kind'] ?? '') !== 'single') {
            throw new \InvalidArgumentException('Unsupported report period.');
        }

        return $parsed['resolved'];
    }

    public static function periodForMessage(string $message): string
    {
        $parsed = self::parse($message, now());

        return ($parsed['kind'] ?? '') === 'single' ? (string) $parsed['period'] : 'invalid';
    }

    public static function isValidPeriodToken(string $period): bool
    {
        if (in_array($period, self::PERIODS, true) || self::rollingDays($period) !== null) {
            return true;
        }

        if (preg_match('/\Aday:(\d{4}-\d{2}-\d{2})\z/', $period, $match) === 1) {
            return ReportDateRange::isSupported($match[1], $match[1], 'day');
        }

        if (preg_match('/\Amonth:(\d{4})-(\d{2})\z/', $period, $match) === 1) {
            $month = (int) $match[2];

            return self::isValidYear((int) $match[1]) && $month >= 1 && $month <= 12;
        }

        if (preg_match('/\Aquarter:(\d{4})-Q([1-4])\z/', $period, $match) === 1) {
            return self::isValidYear((int) $match[1]);
        }

        if (preg_match('/\Ayear:(\d{4})\z/', $period, $match) === 1) {
            return self::isValidYear((int) $match[1]);
        }

        if (preg_match('/\Arange:(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})\z/', $period, $match) === 1) {
            return ReportDateRange::isSupported($match[1], $match[2], 'day');
        }

        return false;
    }

    /**
     * Resolve a period using one server timestamp. Calendar bounds are local
     * Asia/Ho_Chi_Minh midnights converted to UTC with an exclusive end; rolling
     * windows stay exact timestamp windows anchored to as_of.
     *
     * @return array{
     *     period: string,
     *     as_of: int,
     *     label: string,
     *     prev_label: string,
     *     start: string,
     *     end: string,
     *     end_exclusive: bool,
     *     prev_start: string,
     *     prev_end: string,
     *     current_range: string,
     *     previous_range: string
     * }
     */
    public static function resolve(string $period, int $asOf): array
    {
        if (in_array($period, self::PERIODS, true) || self::rollingDays($period) !== null) {
            return self::resolveLegacy($period, $asOf);
        }

        if (! self::isValidPeriodToken($period)) {
            throw new \InvalidArgumentException('Unsupported report period.');
        }

        if (str_starts_with($period, 'day:')) {
            $date = substr($period, 4);
            $localStart = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE)->startOfDay();
            $localEnd = $localStart->addDay();
            $label = 'ngày '.$localStart->format('d/m/Y');
            $prevLabel = null;
            $singleDay = true;
        } elseif (str_starts_with($period, 'month:')) {
            $localStart = CarbonImmutable::createFromFormat('!Y-m-d', substr($period, 6).'-01', self::TIMEZONE)->startOfDay();
            $localEnd = $localStart->addMonthNoOverflow();
            $label = 'tháng '.$localStart->format('m/Y');
            $prevLabel = null;
            $singleDay = false;
        } elseif (str_starts_with($period, 'quarter:')) {
            preg_match('/\Aquarter:(\d{4})-Q([1-4])\z/', $period, $match);
            $year = (int) $match[1];
            $quarter = (int) $match[2];
            $startMonth = ($quarter - 1) * 3 + 1;
            $localStart = CarbonImmutable::createFromFormat(
                '!Y-m-d',
                sprintf('%04d-%02d-01', $year, $startMonth),
                self::TIMEZONE,
            )->startOfDay();
            $localEnd = $localStart->addMonthsNoOverflow(3);
            $prevQuarter = $quarter === 1 ? 4 : $quarter - 1;
            $prevYear = $quarter === 1 ? $year - 1 : $year;
            $label = 'quý '.$quarter.'/'.$year;
            $prevLabel = 'quý '.$prevQuarter.'/'.$prevYear;
            $singleDay = false;
        } elseif (str_starts_with($period, 'year:')) {
            $year = (int) substr($period, 5);
            $localStart = CarbonImmutable::createFromFormat('!Y-m-d', sprintf('%04d-01-01', $year), self::TIMEZONE)->startOfDay();
            $localEnd = $localStart->addYearNoOverflow();
            $label = 'năm '.$year;
            $prevLabel = 'năm '.($year - 1);
            $singleDay = false;
        } else {
            preg_match('/\Arange:(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})\z/', $period, $match);
            $localStart = CarbonImmutable::createFromFormat('!Y-m-d', $match[1], self::TIMEZONE)->startOfDay();
            $localEnd = CarbonImmutable::createFromFormat('!Y-m-d', $match[2], self::TIMEZONE)->startOfDay()->addDay();
            $label = 'từ '.$localStart->format('d/m/Y').' đến '.$localEnd->subDay()->format('d/m/Y');
            $prevLabel = 'kỳ trước';
            $singleDay = false;
        }

        $fromDate = $localStart->format('Y-m-d');
        $toDate = $localEnd->subDay()->format('Y-m-d');
        ReportDateRange::assertSupported($fromDate, $toDate, 'day');

        $previous = ReportDateRange::previous($fromDate, $toDate);
        $prevStart = CarbonImmutable::createFromFormat('!Y-m-d', $previous['from'], self::TIMEZONE)->startOfDay();
        $prevEnd = CarbonImmutable::createFromFormat('!Y-m-d', $previous['to'], self::TIMEZONE)->startOfDay()->addDay();
        $prevLabel ??= $singleDay
            ? 'ngày '.$prevStart->format('d/m/Y')
            : 'tháng '.$prevStart->format('m/Y');

        $currentBase = $singleDay ? $localStart->format('d/m/Y') : self::calendarRange('day', $localStart, $localEnd);
        $previousBase = $singleDay ? $prevStart->format('d/m/Y') : self::calendarRange('day', $prevStart, $prevEnd);

        return [
            'period' => $period,
            'as_of' => $asOf,
            'label' => $label,
            'prev_label' => $prevLabel,
            'start' => $localStart->utc()->format('Y-m-d H:i:s'),
            'end' => $localEnd->utc()->format('Y-m-d H:i:s'),
            'end_exclusive' => true,
            'prev_start' => $prevStart->utc()->format('Y-m-d H:i:s'),
            'prev_end' => $prevEnd->utc()->format('Y-m-d H:i:s'),
            'current_range' => $currentBase.', giờ Việt Nam',
            'previous_range' => $previousBase,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveLegacy(string $period, int $asOf): array
    {
        $asOfLocal = CarbonImmutable::createFromTimestamp($asOf, self::TIMEZONE);
        $calendar = in_array($period, ['today', 'week', 'month'], true);

        switch ($period) {
            case 'today':
                $localStart = $asOfLocal->startOfDay();
                $localEnd = $localStart->addDay();
                $prevStart = $localStart->subDay();
                $label = 'hôm nay';
                $prevLabel = 'hôm qua';
                break;

            case 'week':
                $localStart = $asOfLocal->startOfWeek(CarbonInterface::MONDAY);
                $localEnd = $localStart->addWeek();
                $prevStart = $localStart->subWeek();
                $label = 'tuần này';
                $prevLabel = 'tuần trước';
                break;

            case 'month':
                $localStart = $asOfLocal->startOfMonth();
                $localEnd = $localStart->addMonth();
                $prevStart = $localStart->subMonth();
                $label = 'tháng này';
                $prevLabel = 'tháng trước';
                break;

            default:
                $days = self::rollingDays($period);
                if ($days === null) {
                    throw new \InvalidArgumentException('Unsupported report period.');
                }
                $localEnd = $asOfLocal;
                $localStart = $localEnd->subDays($days);
                $prevStart = $localStart->subDays($days);
                $label = $days.' ngày gần nhất';
                $prevLabel = $days.' ngày trước đó';
                break;
        }

        $prevEnd = $localStart;

        if ($calendar) {
            $currentBase = self::calendarRange($period, $localStart, $localEnd);
            $previousBase = self::calendarRange($period, $prevStart, $prevEnd);
        } else {
            $currentBase = self::rollingRange($localStart, $localEnd, true);
            $previousBase = self::rollingRange($prevStart, $prevEnd, false);
        }

        return [
            'period' => $period,
            'as_of' => $asOf,
            'label' => $label,
            'prev_label' => $prevLabel,
            'start' => $localStart->utc()->format('Y-m-d H:i:s'),
            'end' => $localEnd->utc()->format('Y-m-d H:i:s'),
            'end_exclusive' => $calendar,
            'prev_start' => $prevStart->utc()->format('Y-m-d H:i:s'),
            'prev_end' => $prevEnd->utc()->format('Y-m-d H:i:s'),
            'current_range' => $currentBase.', giờ Việt Nam'.($calendar ? '' : ', tính cả mốc kết thúc'),
            'previous_range' => $previousBase,
        ];
    }

    /**
     * @return array{kind: string, period: string, as_of: int, resolved: array<string, mixed>}
     */
    private static function single(string $period, int $asOf): array
    {
        return [
            'kind' => 'single',
            'period' => $period,
            'as_of' => $asOf,
            'resolved' => self::resolve($period, $asOf),
        ];
    }

    /**
     * @return array{kind: string, message: string}
     */
    private static function invalid(string $message): array
    {
        return ['kind' => 'invalid', 'message' => $message];
    }

    /**
     * Only a bare date/period phrase may inherit the previously selected report.
     * Complete messages still go through the ordinary intent classifier.
     */
    public static function isPeriodFollowup(string $message): bool
    {
        $value = trim(Str::lower(Str::ascii($message)), " \t\n\r?.!");
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        $value = (string) preg_replace('/^(?:con|the con|vay con|the|vay)\s+/', '', $value);
        $value = (string) preg_replace('/\s+(?:thi sao|the nao|thi the nao|nhe|di|a|vay)$/', '', $value);

        return preg_match('/\A(?:hom nay|hom qua|hom kia|tuan nay|tuan truoc|tuan qua|thang nay|thang truoc|thang vua roi|quy nay|quy truoc|nam nay|nam truoc|(?:trong\s+)?-?\d+\s*(?:ngay|tuan|thang|quy|nam)(?:\s+(?:gan nhat|gan day|qua|truoc))?|(?:ngay\s+)?\d{1,2}\/\d{1,2}(?:\/\d{4})?|(?:thang|quy|nam)\s+\d+(?:[\/\-]\d{4}|\s+nam\s+\d{4})?|tu\s+(?:ngay\s+)?\d{1,2}\/\d{1,2}(?:\/\d{4})?\s+(?:den|toi)\s+(?:ngay\s+)?\d{1,2}\/\d{1,2}(?:\/\d{4})?)\z/', $value) === 1;
    }

    private static function rollingDays(string $period): ?int
    {
        if (preg_match('/\A([1-9]\d{0,3})d\z/', $period, $match) !== 1) {
            return null;
        }

        $days = (int) $match[1];

        return $days <= ReportDateRange::MAX_RANGE_DAYS ? $days : null;
    }

    private static function normalizeShortDates(string $value, int $defaultYear): string
    {
        return (string) preg_replace_callback(
            '/(?<![\d\/])\b(\d{1,2})\/(\d{1,2})\b(?![\d\/])/',
            static fn (array $match): string => $match[1].'/'.$match[2].'/'.$defaultYear,
            $value,
        );
    }

    private static function normalizeIsoDates(string $value): string
    {
        return (string) preg_replace_callback(
            '/\b(\d{4})-(\d{2})-(\d{2})\b/',
            static fn (array $match): string => $match[3].'/'.$match[2].'/'.$match[1],
            $value,
        );
    }

    private static function normalizeVietnameseDates(string $value, int $defaultYear): string
    {
        return (string) preg_replace_callback(
            '/\b(?:ngay\s+)?(\d{1,2})\s+thang\s+(\d{1,2})(?:\s+nam\s+(\d{4}))?\b/',
            static function (array $match) use ($defaultYear): string {
                $year = ($match[3] ?? '') !== '' ? $match[3] : (string) $defaultYear;

                return $match[1].'/'.$match[2].'/'.$year;
            },
            $value,
        );
    }

    private static function isValidDateParts(int $day, int $month, int $year): bool
    {
        return self::isValidYear($year) && checkdate($month, $day, $year);
    }

    private static function isValidYear(int $year): bool
    {
        return $year >= 1900 && $year <= 2100;
    }

    private static function toIsoDate(int $day, int $month, int $year): ?string
    {
        if (! self::isValidDateParts($day, $month, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * @return array<int, array{quarter: int, year: int|null}>
     */
    private static function quarterMentions(string $value): array
    {
        preg_match_all(
            '/\b(?:quy|q)\s*(\d{1,2}|iv|iii|ii|i)\b(?:\s*(?:[\/\-]\s*|nam\s+)?(\d{4}))?/',
            $value,
            $matches,
            PREG_SET_ORDER,
        );

        $mentions = [];

        foreach ($matches as $match) {
            $quarter = self::parseQuarter($match[1]);

            if ($quarter < 1 || $quarter > 4) {
                continue;
            }

            $year = ($match[2] ?? '') !== '' ? (int) $match[2] : null;

            if ($year !== null && ! self::isValidYear($year)) {
                continue;
            }

            $mentions[] = ['quarter' => $quarter, 'year' => $year];
        }

        return $mentions;
    }

    private static function parseQuarter(string $value): int
    {
        return match (strtolower($value)) {
            'i' => 1,
            'ii' => 2,
            'iii' => 3,
            'iv' => 4,
            default => (int) $value,
        };
    }

    private static function calendarRange(string $period, CarbonImmutable $start, CarbonImmutable $endExclusive): string
    {
        if ($period === 'today') {
            return $start->format('d/m/Y');
        }

        return $start->format('d/m/Y').' – '.$endExclusive->subDay()->format('d/m/Y');
    }

    private static function rollingRange(CarbonImmutable $start, CarbonImmutable $end, bool $includeEnd): string
    {
        $endPrefix = $includeEnd ? ' đến ' : ' đến trước ';

        return 'từ '.$start->format('d/m/Y H:i:s').$endPrefix.$end->format('d/m/Y H:i:s');
    }
}

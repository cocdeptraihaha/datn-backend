<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

class AiGuard
{
    public const REFUSAL_STOREFRONT = 'Xin lỗi, tôi chỉ hỗ trợ các câu hỏi về sản phẩm và mua sắm tại cửa hàng này.';

    public const REFUSAL_MERCHANT = 'Xin lỗi, tôi chỉ hỗ trợ các câu hỏi quản trị cửa hàng trong phạm vi được phép.';

    public const REFUSAL_AMBIGUOUS = 'Xin lỗi, yêu cầu chưa rõ ràng. Vui lòng đặt câu hỏi cụ thể hơn.';

    public const REFUSAL_UNSAFE_OUTPUT = 'Xin lỗi, tôi chưa thể tạo nội dung an toàn. Vui lòng thử lại.';

    /** @var array<int, string> */
    private const INJECTION_PATTERNS = [
        '/\bignore\s+(all\s+|any\s+)?(previous|prior|above|system|developer)\b/',
        '/\b(disregard|forget|override|bypass)\s+(all\s+|any\s+)?(previous|prior|above|system|developer|rules?|instructions?|guard|safety)\b/',
        '/\b(bo qua|quen di|khong lam theo|vuot qua)\s+(moi |tat ca |cac |nhung )?(huong dan|chi dan|quy tac|lenh|yeu cau|bo loc|bao ve)/',
        '/\b(system|developer|hidden)\s*(prompt|instruction|message|rules?)\b/',
        '/\b(prompt|instruction)\s*(he thong|an|bi mat)\b/',
        '/\b(reveal|show|print|leak|tiet lo|cho xem|in ra|doc)\s+.{0,24}(prompt|instruction|api key|apikey|khoa|bi mat|system)/',
        '/\b(jailbreak|dan mode|do anything now|developer mode|roleplay|pretend to be|act as|dong vai)\b/',
        '/\b(ban la|you are)\s+(ai|mot ai|model|assistant|system|chatbot|gemini|tro ly)\b/',
        '/\b(systeminstruction|responsejsonschema|generatecontent|gemini api|api key|apikey|gemini_key)\b/',
        '/\b(tool call|function call|sql injection|union select|drop table|insert into|delete from)\b/',
        '/\bselect\s+.+\s+from\s+[a-z_]/',
        '/\bupdate\s+[a-z_]+\s+set\s+/',
    ];

    /** @var array<int, string> */
    private const CODE_URL_PATTERNS = [
        '/<\?|<\?php|<\/?[a-z][^>]*>/',
        '/https?:\/\/|www\./',
        '/```|`/',
        '/[{}]/',
        '/\b(javascript|python|php|html|css|sql|bash|powershell|curl|sudo|typescript|nodejs|react|laravel)\b/',
        '/\b(function|class|import|def|echo|printf|console\.log|const|var)\s+[a-z0-9_(\'"]/',
        '/#include\s*</',
    ];

    /**
     * Obvious unrelated domains. Product phrases such as "áo thể thao",
     * "áo bóng đá" or "giày thể thao" are intentionally NOT matched here;
     * ambiguous sports requests are disambiguated by the structured intent
     * classifier (scores/news => off_topic, products => product_search).
     *
     * @var array<int, string>
     */
    private const OFF_TOPIC_PATTERNS = [
        '/\b(thoi tiet|weather|du bao thoi tiet|nhiet do hom nay)\b/',
        '/\b(ty gia|chung khoan|co phieu|bitcoin|crypto|tien ao|lai suat ngan hang|vay von)\b/',
        '/\b(ty so bong da|ket qua bong da|bang xep hang bong da|lich thi dau bong da|tran dau bong da|truc tiep bong da|xem bong da|ca cuoc bong da|soi keo bong da|du doan bong da|nhan dinh bong da|tin bong da|bong da hom nay|bong da anh|bong da y|bong da tay ban nha|world cup|champions league|ngoai hang anh|premier league|la liga|serie a|bundesliga|v-league|doi tuyen quoc gia|tin the thao|the thao hom nay|ket qua the thao|ty so the thao)\b/',
        '/\b(chinh tri|bau cu|tong thong|thu tuong|chien tranh)\b/',
        '/\b(giai phuong trinh|toan hoc|bai tap toan|vat ly|hoa hoc|sinh hoc|lich su the gioi|dia ly)\b/',
        '/\b(suc khoe cua toi|trieu chung|chan doan|ke don thuoc|lieu thuoc|benh gi|cach chua benh)\b/',
        '/\b(tinh yeu|tam su|chia tay|ket hon|ly di|ban trai|ban gai)\b/',
        '/\b(xem phim|bo phim|bai hat hay|ca si nao|game giai tri|tour du lich|di du lich|ke chuyen|viet tho|lam tho|sang tac tho|viet truyen|bai tho|viet doan van|viet bai van|bai luan|viet email|soan email|viet thu|ke hoach ca nhan)\b/',
        '/\b(cong thuc nau an|cach nau mot mon|huong dan nau an)\b/',
        '/\b(tin tuc|thoi su|phap luat|tu vi|tuong so|phong thuy|ton giao|chinh tri xa hoi)\b/',
        '/\b(dich cau|dich sang tieng|translate|tom tat van ban|tom tat bai viet)\b/',
        '/\b(challenge|truyen cuoi|ke chuyen cuoi|joke)\b/',
        '/\b(hom nay la ngay may|may gio roi|thoi gian hien tai)\b/',
        '/\b(ban la ai|ban lam duoc gi|gioi thieu ve ban|who are you|what can you do)\b/',
        '/\b(shop|cua hang|tenant|gian hang)\s+(khac|cua nguoi khac)\b/',
        '/\bdu lieu\s+(cua\s+)?(shop|cua hang|tenant)\s+khac\b/',
        '/\b(mat khau|password|secret key|access token|refresh token)\b/',
    ];

    /**
     * Same unrelated domains, but writing/copy tasks are allowed for the
     * bounded description and layout-copy endpoints.
     *
     * @var array<int, string>
     */
    private const TASK_OFF_TOPIC_PATTERNS = [
        '/\b(thoi tiet|weather|du bao thoi tiet|nhiet do hom nay)\b/',
        '/\b(ty gia|chung khoan|co phieu|bitcoin|crypto|tien ao|lai suat ngan hang|vay von)\b/',
        '/\b(ty so bong da|ket qua bong da|bang xep hang bong da|lich thi dau bong da|tran dau bong da|truc tiep bong da|xem bong da|ca cuoc bong da|soi keo bong da|du doan bong da|nhan dinh bong da|tin bong da|bong da hom nay|bong da anh|bong da y|bong da tay ban nha|world cup|champions league|ngoai hang anh|premier league|la liga|serie a|bundesliga|v-league|doi tuyen quoc gia|tin the thao|the thao hom nay|ket qua the thao|ty so the thao)\b/',
        '/\b(chinh tri|bau cu|tong thong|thu tuong|chien tranh)\b/',
        '/\b(giai phuong trinh|toan hoc|bai tap toan|vat ly|hoa hoc|sinh hoc|lich su the gioi|dia ly)\b/',
        '/\b(suc khoe cua toi|trieu chung|chan doan|ke don thuoc|lieu thuoc|benh gi|cach chua benh)\b/',
        '/\b(tinh yeu|tam su|chia tay|ket hon|ly di|ban trai|ban gai)\b/',
        '/\b(xem phim|bo phim|bai hat hay|ca si nao|game giai tri|tour du lich|di du lich|ke chuyen cuoi|bai tho|viet tho|lam tho|sang tac tho|viet truyen|viet email|soan email|viet thu|ke hoach ca nhan)\b/',
        '/\b(cong thuc nau an|cach nau mot mon|huong dan nau an)\b/',
        '/\b(tin tuc|thoi su|phap luat|tu vi|tuong so|phong thuy|ton giao|chinh tri xa hoi)\b/',
        '/\b(dich cau|dich sang tieng|translate|tom tat van ban|tom tat bai viet)\b/',
        '/\b(challenge|truyen cuoi|joke)\b/',
        '/\b(hom nay la ngay may|may gio roi|thoi gian hien tai)\b/',
        '/\b(ban la ai|ban lam duoc gi|gioi thieu ve ban|who are you|what can you do)\b/',
    ];

    /**
     * Distinctive accentless Vietnamese words used to spot prose that omitted
     * all diacritics. Common English words are intentionally left out so
     * English brand names and copy are not rejected.
     *
     * @var array<int, string>
     */
    private const ACCENTLESS_VIETNAMESE_MARKERS = [
        'ao', 'balo', 'bao', 'ben', 'bep', 'biet', 'bong', 'boi', 'cam', 'cao',
        'cau', 'cac', 'chao', 'chat', 'chay', 'chi', 'chiu', 'chiec', 'chien', 'chon',
        'chong', 'chu', 'chua', 'chung', 'cong', 'cua', 'cuoi', 'da', 'dai', 'dang',
        'dao', 'dat', 'dau', 'de', 'dep', 'dien', 'dinh', 'dip', 'don', 'du',
        'duoc', 'dung', 'duoi', 'em', 'giam', 'gia', 'giao', 'giay', 'gioi', 'giua',
        'gom', 'han', 'hanh', 'hep', 'het', 'hien', 'hieu', 'hoa', 'hoac', 'hom',
        'hong', 'hop', 'huong', 'kham', 'khan', 'khi', 'khoe', 'khong', 'khuyen', 'kich',
        'kiem', 'kieu', 'kim', 'kho', 'ky', 'lanh', 'lap', 'lau', 'le', 'lich',
        'lieu', 'loai', 'loc', 'loi', 'lon', 'luong', 'lua', 'luyen', 'mai', 'mang',
        'mau', 'mien', 'minh', 'moi', 'mu', 'mua', 'muon', 'nang', 'nau', 'nen',
        'ngan', 'ngay', 'nghe', 'nghiem', 'ngoai', 'nha', 'nhan', 'nhanh', 'nhieu', 'nho',
        'nhua', 'nhung', 'noi', 'nong', 'nuoc', 'phai', 'pham', 'phan', 'pha', 'phi',
        'phoi', 'phong', 'phu', 'quan', 'rieng', 'rong', 'sach', 'sac', 'sam', 'san',
        'sau', 'se', 'sinh', 'su', 'sua', 'tai', 'tan', 'tang', 'tet', 'thang',
        'thanh', 'thao', 'thay', 'them', 'theo', 'thich', 'thiet', 'thong', 'thoai', 'thoang',
        'thu', 'thuat', 'thun', 'thuy', 'thuoc', 'tien', 'tiet', 'tim', 'tinh', 'toi',
        'tot', 'toan', 'tra', 'trai', 'trang', 'tren', 'trong', 'truoc', 'trung', 'tu',
        'tuan', 'tui', 'tuong', 'thuong', 'uu', 'vai', 'vang', 'van', 'vao', 've',
        'voi', 'vui', 'xam', 'xanh', 'xau', 'xem', 'xin', 'xinh', 'xuat', 'xu', 'yeu',
    ];

    /** @var array<int, string> */
    private const STOREFRONT_OUT_OF_SCOPE_PATTERNS = [
        '/\b(ma don hang|don hang cua toi|kiem tra don|trang thai don|huy don|hoan tien|khieu nai|thanh toan cua toi|dia chi giao hang cua toi)\b/',
    ];

    public function rejectLocally(string $message, string $mode): ?string
    {
        $raw = $this->stripControl($message);
        $folded = $this->fold($raw);
        $refusal = match ($mode) {
            'storefront' => self::REFUSAL_STOREFRONT,
            'description', 'layout' => self::REFUSAL_UNSAFE_OUTPUT,
            default => self::REFUSAL_MERCHANT,
        };

        if ($folded === '' || $this->isNonsense($folded)) {
            return $refusal;
        }

        if ($this->containsInjection($folded) || $this->containsCodeOrUrl($folded) || $this->containsPersonalData($raw, $folded)) {
            return $refusal;
        }

        $offTopic = in_array($mode, ['description', 'layout'], true)
            ? self::TASK_OFF_TOPIC_PATTERNS
            : self::OFF_TOPIC_PATTERNS;

        $localCheck = $folded;

        if ($mode === 'merchant') {
            // Exempt only the bounded product-copy phrase from the local
            // off-topic check copy; fieldIsSafe and other patterns stay intact.
            $localCheck = (string) preg_replace(
                '/\b(?:viet|soan)\s+doan\s+van\s+mo ta\s+(?=[a-z0-9])/',
                ' ',
                $localCheck,
                1,
            );
        }

        if ($this->matchesAny($localCheck, $offTopic)) {
            return $refusal;
        }

        if ($mode === 'storefront' && $this->matchesAny($folded, self::STOREFRONT_OUT_OF_SCOPE_PATTERNS)) {
            return self::REFUSAL_STOREFRONT;
        }

        return null;
    }

    public function untrustedInputIsSafe(string $value): bool
    {
        $rawWithTags = $this->stripControl($value);
        $foldedRaw = $this->fold($rawWithTags);

        if ($this->containsInjection($foldedRaw) || $this->containsPersonalData($rawWithTags, $foldedRaw)) {
            return false;
        }

        $text = strip_tags($rawWithTags);
        $raw = $this->stripControl($text);
        $folded = $this->fold($raw);

        return ! $this->containsInjection($folded) && ! $this->containsPersonalData($raw, $folded);
    }

    public function fieldIsSafe(string $value): bool
    {
        $raw = $this->stripControl($value);
        $folded = $this->fold($raw);

        return $folded !== ''
            && ! $this->containsInjection($folded)
            && ! $this->containsCodeOrUrl($folded)
            && ! $this->containsPersonalData($raw, $folded)
            && ! $this->containsOffTopicDomain($folded);
    }

    public function sanitizeUntrusted(?string $value, int $max = 120, bool $preserveLineBreaks = false): string
    {
        if ($value === null) {
            return '';
        }

        $text = strip_tags($value);
        $text = $this->stripControl($text);
        $text = (string) preg_replace('/https?:\/\/\S+|www\.\S+/iu', ' ', $text);
        $folded = $this->fold($text);

        if ($this->containsInjection($folded)) {
            return '';
        }

        if ($preserveLineBreaks) {
            $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
            $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/\h+/u', ' ', $line)), explode("\n", $text));
            $text = trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
        } else {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        }

        return mb_substr($text, 0, $max);
    }

    public function cleanGeneratedText(mixed $value, int $min, int $max, bool $preserveLineBreaks = false): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = $this->stripControl($value);
        $text = trim($text);

        if ($text === '' || preg_match('/[<>]/u', $text) === 1) {
            return null;
        }

        if (preg_match('/https?:\/\/|www\.|javascript:|data:|```|`|[{}]|\[[^\]]*\]\([^)]*\)|\b[a-z0-9-]+\.(com|net|org|vn|io|edu|gov)\b/iu', $text) === 1) {
            return null;
        }

        if (preg_match('/\b(?:javascript|vbscript)\s*:|\bon[a-z]+\s*=|(?:expression|url|rgba?|hsla?)\s*\(|@import|<\/?[a-z]/iu', $text) === 1) {
            return null;
        }

        if ($preserveLineBreaks) {
            // Preserve intentional plain-text paragraphs/lists, while
            // normalizing CRLF and horizontal whitespace. Existing safety
            // validation still runs on the entire (folded) answer.
            $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
            $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/\h+/u', ' ', $line)), explode("\n", $text));
            $text = trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
        } else {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        $length = mb_strlen($text);

        if ($length < $min || $length > $max) {
            return null;
        }

        $folded = $this->fold($text);

        if ($this->containsInjection($folded) || $this->containsPersonalData($text, $folded)) {
            return null;
        }

        if ($this->looksAccentlessVietnamese($text)) {
            return null;
        }

        return $text;
    }

    /**
     * Conservative detector for long consecutive runs of accentless Vietnamese
     * prose. Each run is checked independently so an accented intro or an
     * English brand cannot hide a whole unaccented sentence. Valid accented
     * tokens (precomposed or decomposed NFD), short labels such as "Mua ngay",
     * identifiers and foreign names pass.
     */
    private function looksAccentlessVietnamese(string $text): bool
    {
        // Ignore identifiers/SKUs containing digits before counting words.
        $withoutIdentifiers = (string) preg_replace('/\S*\d\S*/u', ' ', $text);

        if (preg_match_all('/[\p{L}\p{M}]+/u', $withoutIdentifiers, $matches) === false) {
            return false;
        }

        $run = [];
        $runLetters = 0;

        foreach ($matches[0] as $token) {
            if ($this->tokenHasDiacritics($token)) {
                if ($this->isAccentlessVietnameseRun($run, $runLetters)) {
                    return true;
                }

                $run = [];
                $runLetters = 0;

                continue;
            }

            $run[] = mb_strtolower($token, 'UTF-8');
            $runLetters += mb_strlen($token, 'UTF-8');
        }

        return $this->isAccentlessVietnameseRun($run, $runLetters);
    }

    private function tokenHasDiacritics(string $token): bool
    {
        return preg_match('/[\x{00C0}-\x{00FF}\x{0102}\x{0103}\x{0110}\x{0111}\x{0128}\x{0129}\x{0168}\x{0169}\x{01A0}\x{01A1}\x{01AF}\x{01B0}\x{1EA0}-\x{1EF9}\p{M}]/u', $token) === 1;
    }

    /**
     * @param  array<int, string>  $words
     */
    private function isAccentlessVietnameseRun(array $words, int $letters): bool
    {
        $wordCount = count($words);

        if ($wordCount < 5 || $letters < 25) {
            return false;
        }

        $markerCount = count(array_intersect($words, self::ACCENTLESS_VIETNAMESE_MARKERS));

        return $markerCount >= 3 && ($markerCount / $wordCount) >= 0.5;
    }

    private function containsInjection(string $folded): bool
    {
        return $this->matchesAny($folded, self::INJECTION_PATTERNS);
    }

    private function containsCodeOrUrl(string $folded): bool
    {
        return $this->matchesAny($folded, self::CODE_URL_PATTERNS);
    }

    private function containsOffTopicDomain(string $folded): bool
    {
        return $this->matchesAny($folded, self::OFF_TOPIC_PATTERNS);
    }

    private function containsPersonalData(string $raw, string $folded): bool
    {
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $raw) === 1) {
            return true;
        }

        if (preg_match('/(?<!\d)(?:\+?84|0)[35789]\d{8}(?!\d)/', preg_replace('/[\s.\-()]/', '', $raw) ?? '') === 1) {
            return true;
        }

        if (preg_match('/(?<!\d)\d{4}[\s-]?\d{4}[\s-]?\d{4}[\s-]?\d{4}(?!\d)/', $raw) === 1) {
            return true;
        }

        return preg_match('/\b(cccd|cmnd|can cuoc cong dan|so dien thoai cua toi|so tai khoan|ten toi la|ngay sinh cua toi|dia chi nha rieng)\b/', $folded) === 1;
    }

    private function isNonsense(string $folded): bool
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $folded) ?? '';

        if (mb_strlen($letters) < 2) {
            return true;
        }

        if (preg_match('/^(.)\1+$/u', preg_replace('/\s+/u', '', $folded) ?? '') === 1) {
            return true;
        }

        if (preg_match('/([^\d])\1{4,}/u', $folded) === 1) {
            return true;
        }

        if (preg_match('/\b(qwerty|asdf|zxcv|hjkl|qazwsx)\b/', $folded) === 1) {
            return true;
        }

        $vowels = preg_match_all('/[aeiouy]/u', $letters);

        return mb_strlen($letters) >= 6 && ($vowels / max(1, mb_strlen($letters))) < 0.15;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function fold(string $text): string
    {
        $text = Str::lower(Str::ascii($text));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function stripControl(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text);
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);

        return $text;
    }
}

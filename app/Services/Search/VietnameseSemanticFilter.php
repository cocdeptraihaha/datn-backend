<?php

namespace App\Services\Search;

/**
 * A deliberately conservative, local shopping-query classifier.
 *
 * This is not general language detection. Unknown words, including foreign
 * brand/loan words, are a reason to leave semantic candidates unchanged.
 */
final class VietnameseSemanticFilter
{
    public const DEFAULT_THRESHOLD = 0.61;

    private const POLICY_VERSION = 'vi_candidate_v1';

    private const WORDS = <<<'WORDS'
am an anh ao ba balo ban bang banh bao bat be ben beo bep bi bien biet binh bo boi bon bong bot bua buom but
ca cach cai cam can canh cao cap caro cat cham chan chao chat chay che chen cheo chiec chien chieu cho choang
choi chon chong chu chua chuc chuot chup co coc com con cong cu cua cung cuoi cut cuu da dac dai dam dang dao
dap dat dau day de dem den deo dep det di dia dien dieu dinh do doc doi don dong du dua dui dung duoi duong em
eo ga gai gam gan gang gap gau ghe gi gia gian giat giay gio giu giua giuong go goc goi gom gon got gui hai
han hat hiem hien hinh ho hoa hoc hoi hon hong hop huy in inox ke kem keo ket khac khach khan khi khoa khoac
khoang khoet khong khuy khuyet kich kien kieu kim kinh l lam lang lanh lao lech len lich lien lieu lo loa loai
loc lon long lop lot lua lung ly m ma mac mach mai man mang mat mau may me mem meo mi mieng min minh moc moi
mon mong mot mu mua mui muon my nach nam nang nao nau nem neo nep ngan ngang ngay nghe nghi ngoai ngoi ngot
ngu nguc nguoi nha nham nhan nhanh nhe nhiet nhieu nhip nho nhon nhu nhua nhung ni no noi non nu nuoc nut o om
ong panh pha pham phan phao phe phim pho phong phu pin qua quai quan quanh quat quy rac ranh rau re rem ren
ret ro rong ru rua rui rung ruong rut s sac sach san sao sat sau say sinh so soc soi su sua suong tai tam tap
tat tau tay than thanh thao thap thay the thep thia thit tho thoai thoang thong thot thuc thun thuoc thuy tiec
tiet tim tinh to toi tom tot tra trai tran trang tre tren tro troi tron trong trung truoc tu tua tui tuoc tuoi
tuyen ui ung v va vai van vang vay ve vi viec vien vit vo voi vong vu vua vuong xach xam xanh xay xe xep xl
xuong xxl yem yen
WORDS;

    // Words with a meaningful Vietnamese spelling when accented. A single
    // unaccented word is never enough to identify language.
    private const ACCENT_ANCHORS = 'ao quan vay dam giay dep mui non mu tui xach kinh dong ho nhan day lung tat gang khan choang khoac yem bo chan lot ngu mac rong xep ren lua vai lanh trang den xanh hong do nau vang xam tim mau ke soc co vuong nguc ong dui chong nuoc nang mua giu nhiet the thao bien hoc sinh vien nu nam tre tiet cuoi phong thuoc binh coc chen bat dia noi chao bep an com thia dua thot nhua thuy tinh go ban ghe giuong nem goi rem sach dien thoai may tinh sac loa hinh quat dau sua rau cu qua ca thit tom bun my banh keo tra phe choi bong xe dap dung cu thuc an pham';

    // Common Vietnamese shopping phrases whose unaccented spelling is
    // sufficiently distinctive as a whole, unlike e.g. "sale", "ao", "men".
    private const PHRASES = [
        'ao thun', 'ao so', 'ao khoac', 'ao len', 'ao lot', 'ao dai', 'ao trang', 'ao mau', 'ao nam', 'ao nu', 'ao kieu', 'ao giu', 'ao tre', 'ao sat',
        'quan dai', 'quan ngan', 'quan dui', 'quan ong', 'quan yem', 'quan nam', 'quan nu', 'quan suong', 'quan vai', 'quan boi', 'quan lung',
        'vay hoa', 'vay ren', 'vay dai', 'vay ngan', 'vay mau', 'dam mau', 'dam hoa', 'dam dai', 'dam du', 'dam tiec', 'dam co', 'dam ren',
        'do bo', 'do ngu', 'do mac', 'do lien', 'do choi', 'do dung', 'dung cu', 'phu kien',
        'giay the', 'giay nam', 'giay nu', 'giay dep', 'dep quai', 'mui giay', 'tui xach', 'tui deo', 'dong ho', 'kinh mat', 'that lung', 'gang tay', 'khan choang',
        'binh giu', 'binh nuoc', 'chao chong', 'noi com', 'nha bep', 'ban ghe', 'ban an', 'phong khach', 've sinh', 'den hoc',
        'dien thoai', 'may tinh', 'tai nghe', 'ban phim', 'man hinh', 'con chuot', 'may xay', 'may giat', 'dieu hoa',
        'thuc pham', 'thuc an', 'nuoc ngot', 'sua tuoi', 'ca phe', 'rau cu', 'dau goi', 'chong nang', 'rua mat',
        'xe dap', 'the thao', 'banh xe', 'gia re', 'giu nhiet', 'tay dai', 'tay ngan', 'co tron', 'co vuong', 'mau xanh', 'mau den', 'mau trang',
    ];

    public function __construct(private readonly SearchQueryNormalizer $normalizer) {}

    public function appliesTo(string $query): bool
    {
        if (! self::enabled()) {
            return false;
        }

        // Punctuation, whitespace and standalone numbers may surround words.
        // Symbols and non-Vietnamese alphabets/marks make us abstain.
        if (preg_match('/[^\p{L}\p{M}\p{N}\p{P}\s]/u', $query) !== 0
            || ! preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower($query), $matches)) {
            return false;
        }

        $known = array_fill_keys(preg_split('/\s+/', self::WORDS) ?: [], true);
        $anchors = array_fill_keys(explode(' ', self::ACCENT_ANCHORS), true);
        $words = [];
        $accentEvidence = false;

        foreach ($matches[0] as $word) {
            if (ctype_digit($word)) {
                continue;
            }

            // Precomposed Vietnamese vowels/tones and their decomposed
            // combining marks; avoid generic accent folding of other scripts.
            if (preg_match('/\A[a-zàáảãạăằắẳẵặâầấẩẫậèéẻẽẹêềếểễệìíỉĩịòóỏõọôồốổỗộơờớởỡợùúủũụưừứửữựỳýỷỹỵđ\x{0300}\x{0301}\x{0303}\x{0309}\x{0323}\x{0302}\x{0306}\x{031B}]+\z/u', $word) !== 1) {
                return false;
            }

            $folded = $this->normalizer->toAscii($word);

            if (! isset($known[$folded])) {
                return false;
            }

            $words[] = $folded;
            $accentEvidence = $accentEvidence || ($word !== $folded && isset($anchors[$folded]));
        }

        if ($accentEvidence) {
            return true;
        }

        // Matching a complete phrase, rather than a substring, prevents
        // applying the floor to isolated/ambiguous accentless tokens.
        $text = ' '.implode(' ', $words).' ';

        foreach (self::PHRASES as $phrase) {
            if (str_contains($text, ' '.$phrase.' ')) {
                return true;
            }
        }

        return false;
    }

    public static function threshold(): float
    {
        $configured = config('semantic-search.vi_min_similarity', self::DEFAULT_THRESHOLD);

        if (! is_numeric($configured)) {
            return self::DEFAULT_THRESHOLD;
        }

        $value = (float) $configured;

        return is_finite($value) && $value >= 0 && $value <= 1
            ? $value
            : self::DEFAULT_THRESHOLD;
    }

    public static function cacheSignature(): string
    {
        return self::POLICY_VERSION.':'.(self::enabled() ? (string) self::threshold() : 'off');
    }

    private static function enabled(): bool
    {
        return (bool) config('semantic-search.vi_filter_enabled', true)
            && config('semantic-search.model', 'embeddinggemma-300m-q4') === 'embeddinggemma-300m-q4';
    }

    public function filter(string $normalizedQuery, array $rows): array
    {
        if (! $this->appliesTo($normalizedQuery)) {
            return $rows;
        }

        $minimum = self::threshold();

        return array_values(array_filter($rows, static function (array $row) use ($minimum): bool {
            $similarity = $row['similarity'] ?? null;

            return (is_int($similarity) || is_float($similarity))
                && is_finite((float) $similarity)
                && $similarity >= $minimum;
        }));
    }
}

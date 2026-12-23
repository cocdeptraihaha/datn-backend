import path from 'node:path';
import { fileURLToPath } from 'node:url';

const LIB_DIR = path.dirname(fileURLToPath(import.meta.url));

export const SCRIPT_DIR = path.resolve(LIB_DIR, '..');
export const BACKEND_DIR = path.resolve(SCRIPT_DIR, '..', '..');
export const REPO_DIR = path.resolve(BACKEND_DIR, '..');
export const DEFAULT_OUT_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'fashion-demo');
export const SHARP_PATH = path.join(REPO_DIR, 'frontend', 'node_modules', 'sharp');

export const SHOP_SLUGS = ['nep-studio', 'nhip-daily'];
export const BANNER_ROLES = ['hero', 'promo1', 'promo2', 'look1', 'look2', 'look3'];
export const HERO_PORTRAIT_NAME = 'hero-portrait';

export const EXPECTED_TAXONOMY = [
  {
    slug: 'ao-thuong-ngay',
    name: 'Áo thường ngày',
    children: [
      { slug: 'ao-thun-ngan-tay', name: 'Áo thun ngắn tay' },
      { slug: 'ao-thun-dai-tay', name: 'Áo thun dài tay' },
      { slug: 'polo', name: 'Polo' },
    ],
  },
  {
    slug: 'so-mi-va-ao-kieu',
    name: 'Sơ mi và áo kiểu',
    children: [
      { slug: 'so-mi-dai-tay', name: 'Sơ mi dài tay' },
      { slug: 'so-mi-ngan-tay', name: 'Sơ mi ngắn tay' },
      { slug: 'blouse', name: 'Blouse' },
    ],
  },
  {
    slug: 'ao-khoac',
    name: 'Áo khoác',
    children: [
      { slug: 'chong-nang', name: 'Chống nắng' },
      { slug: 'ao-gio', name: 'Áo gió' },
      { slug: 'ao-phao', name: 'Áo phao' },
    ],
  },
  {
    slug: 'quan',
    name: 'Quần',
    children: [
      { slug: 'jeans', name: 'Jeans' },
      { slug: 'quan-dai-vai', name: 'Quần dài vải' },
      { slug: 'shorts', name: 'Shorts' },
    ],
  },
  {
    slug: 'do-mac-nha-va-van-dong',
    name: 'Đồ mặc nhà và vận động',
    children: [
      { slug: 'bo-mac-nha', name: 'Bộ mặc nhà' },
      { slug: 'ao-the-thao', name: 'Áo thể thao' },
      { slug: 'quan-the-thao', name: 'Quần thể thao' },
    ],
  },
];

export const PARENT_CATEGORIES = EXPECTED_TAXONOMY.map((group) => ({
  slug: group.slug,
  name: group.name,
}));
export const CHILD_CATEGORIES = EXPECTED_TAXONOMY.flatMap((group) =>
  group.children.map((child) => ({
    slug: child.slug,
    name: child.name,
    parent: group.slug,
  })),
);

export const IMAGE_SPECS = {
  product: { width: 1000, height: 1250, quality: 82 },
  category: { width: 1200, height: 1500, quality: 84 },
  hero: { width: 1920, height: 900, quality: 86 },
  heroPortrait: { width: 900, height: 1200, quality: 86 },
  promo: { width: 1200, height: 800, quality: 86 },
  look: { width: 1080, height: 1350, quality: 86 },
};

export const MAX_SOURCE_IMAGE_BYTES = 25 * 1024 * 1024;
export const MAX_SOURCE_IMAGE_DIMENSION = 12000;
export const MAX_SOURCE_IMAGE_PIXELS = 80_000_000;
export const MAX_FEED_JSON_BYTES = 5 * 1024 * 1024;
export const MAX_FEED_REDIRECTS_NOTE = 'Remote feed responses must remain on approved hosts.';
export const WEBP_MAX_EDGE = 2048;
export const WEBP_MAX_BYTES = 1024 * 1024;
export const ALLOWED_SOURCE_FORMATS = ['png', 'jpeg', 'webp', 'avif'];

export const SHOP_META = {
  'nep-studio': {
    name: 'NẾP Studio',
    heroBackground: '#F1E7D8',
    aesthetic: 'ivory, warm brown, linen in slanting sunlight',
  },
  'nhip-daily': {
    name: 'NHỊP Daily',
    heroBackground: '#1B1C20',
    aesthetic: 'charcoal, white, cobalt, street to training ground',
  },
};

export const COLORS = {
  TRA: { name: 'Trắng ngà', hex: '#F4EFE6' },
  MIL: { name: 'Trắng sữa', hex: '#F6F0E2' },
  CRM: { name: 'Be sữa', hex: '#E9DEC9' },
  BEI: { name: 'Be cát', hex: '#D8C4A5' },
  KHA: { name: 'Khaki', hex: '#B5A27C' },
  TAU: { name: 'Nâu taupe', hex: '#978574' },
  GRY: { name: 'Xám lông chuột', hex: '#8A8D93' },
  SLV: { name: 'Xám bạc', hex: '#C5C8CD' },
  CHR: { name: 'Xám than', hex: '#3F4248' },
  BLK: { name: 'Đen than', hex: '#1F2023' },
  BRW: { name: 'Nâu đất', hex: '#6D4A36' },
  MOC: { name: 'Nâu cà phê', hex: '#463229' },
  CAM: { name: 'Cam đất', hex: '#C7744B' },
  BRK: { name: 'Đỏ gạch', hex: '#B55C42' },
  WIN: { name: 'Đỏ rượu vang', hex: '#7C2E3A' },
  ROS: { name: 'Hồng phấn', hex: '#E6C1C4' },
  TER: { name: 'Hồng đất', hex: '#BC7B77' },
  MUS: { name: 'Vàng mù tạt', hex: '#C7A232' },
  BUT: { name: 'Vàng bơ', hex: '#E8CF8A' },
  NVY: { name: 'Xanh navy', hex: '#1B2A4A' },
  COB: { name: 'Xanh cobalt', hex: '#1F4FA8' },
  SKY: { name: 'Xanh da trời', hex: '#A9C9E8' },
  BAB: { name: 'Xanh baby', hex: '#C9DFF0' },
  IND: { name: 'Xanh indigo', hex: '#2B3F5C' },
  DJN: { name: 'Xanh jeans đậm', hex: '#35597C' },
  LJN: { name: 'Xanh jeans nhạt', hex: '#86A8C4' },
  OLV: { name: 'Xanh rêu', hex: '#556348' },
  SGE: { name: 'Xanh sage', hex: '#9BAE93' },
  MIN: { name: 'Xanh mint', hex: '#BCD7C8' },
  TEA: { name: 'Xanh trà', hex: '#2A6570' },
  LAV: { name: 'Tím lavender', hex: '#B7A6D6' },
};

export const SIZE_SETS = {
  tops: ['S', 'M', 'L', 'XL', 'XXL'],
  tops6: ['S', 'M', 'L', 'XL', 'XXL', '3XL'],
  waist: ['28', '29', '30', '31', '32'],
  waist6: ['27', '28', '29', '30', '31', '32'],
  alpha: ['S', 'M', 'L', 'XL', 'XXL'],
};

export const GENERATED_SOURCE_META = {
  name: 'Bộ sưu tập minh họa thời trang gốc của DATN',
  license: 'Tác phẩm minh họa gốc tạo cho demo phi thương mại DATN; không dùng logo hay liên kết thương hiệu chính thức.',
  usageScope: 'Demo phi thương mại trong hệ thống DATN và trình chiếu nội bộ.',
  displayScope: 'Storefront demo NẾP Studio và NHỊP Daily.',
  authorized: true,
  authorizationNote: 'Sinh tự động bằng mã nguồn backend/tools/fashion; không thu thập dữ liệu hay ảnh từ bên thứ ba.',
};

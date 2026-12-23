import { CHILD_CATEGORIES } from '../fashion/lib/constants.mjs';

export const PARENT_BY_CHILD = new Map(CHILD_CATEGORIES.map((child) => [child.slug, child.parent]));

export const FALLBACK_NOTES = {
  'ao-thun-dai-tay': 'Mở rộng từ áo thun dài tay sang áo thun giữ nhiệt HEATTECH hoặc áo dài tay mặc hằng ngày cùng nhóm Áo thường ngày.',
  'so-mi-ngan-tay': 'Sơ mi ngắn tay không đủ mẫu khả dụng (2 mẫu tên ngắn tay đang sắp có hàng); mở rộng sang sơ mi tay phồng, áo kiểu tay lửng 3/4 và sơ mi cổ trụ cotton-linen cùng nhóm Sơ mi và áo kiểu.',
  blouse: 'Blouse chỉ có 2 mẫu Áo Kiểu khả dụng; mở rộng sang sơ mi nữ/unisex cùng nhóm Sơ mi và áo kiểu.',
  'ao-gio': 'Mở rộng từ áo gió sang áo khoác nhẹ cùng nhóm Áo khoác.',
  'bo-mac-nha': 'Bộ mặc nhà chỉ có 4 bộ khả dụng; bổ sung 1 mẫu quần nỉ mặc nhà cùng nhóm Đồ mặc nhà và vận động.',
  'quan-the-thao': 'Mở rộng từ quần thể thao sang quần jogger/quần nỉ cùng nhóm Đồ mặc nhà và vận động.',
};

export function foldText(value) {
  return String(value || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
}

const SKIP_WORDS =
  /\b(dam|vay|chan vay|legging|leggings|lot|bikini|do boi|ao bui|ao gile|ao ba lo|ao mua|ao nguc|bra|boxer|trunks|boyshorts?|tui dung|ba lo|o nho gon|mu luoi trai|mu bucket|mu chong|mu rong vanh|kinh chong|kinh the thao|gang tay|that lung|tat|vo|giay|dep)\b/;

const LONG_SLEEVE = /\b(dai tay|tay dai|long sleeve)\b/;
const SHORT_SLEEVE = /\b(ngan tay|tay ngan|short sleeve)\b/;
const HEAT_TEE = /\b(giu nhiet|heattech)\b/;

export function classifyProduct(item) {
  const text = foldText(item.name);
  if (!text || SKIP_WORDS.test(text)) return null;
  const hasAo = /\bao\b/.test(text);
  const hasQuan = /\bquan\b/.test(text);
  const isWomen = item.genderCategory === 'WOMEN' || item.genderName === 'Nữ';
  const isJacket = /\bao khoac\b/.test(text) || /\bao parka\b/.test(text);

  if (text === 'quan ni') {
    return { category: 'bo-mac-nha', tier: 'fallback', note: FALLBACK_NOTES['bo-mac-nha'] };
  }
  if (hasAo && !/\bao gile\b/.test(text) && /\b(phao|long vu|pufftech|chan bong|seamless down|hybrid down|light down|ao down|down jacket)\b/.test(text)) {
    return { category: 'ao-phao', tier: 'primary', note: null };
  }
  if (hasAo && !isJacket && /\b(the thao|chay bo|tap luyen|bong da|tennis|golf|basketball|training|yoga|pilates|dry ex|dryex)\b/.test(text)) {
    return { category: 'ao-the-thao', tier: 'primary', note: null };
  }
  if (hasAo && /\b(chong nang|chong tia uv|chong uv)\b/.test(text)) {
    return { category: 'chong-nang', tier: 'primary', note: null };
  }
  if (hasAo && /\b(ao gio|khoac gio|blouson|bomber|windbreaker|harrington|can gio|parka)\b/.test(text)) {
    return { category: 'ao-gio', tier: 'primary', note: null };
  }
  if (hasAo && isJacket) {
    return { category: 'ao-gio', tier: 'fallback', note: FALLBACK_NOTES['ao-gio'] };
  }
  if (/\b(bo mac nha|bo pyjama|bo pijama|bo do ngu|bo ngu|pijama|pyjama|homewear|loungewear)\b/.test(text) || (/\bbo\b/.test(text) && /\b(mac nha|do ngu)\b/.test(text))) {
    return { category: 'bo-mac-nha', tier: 'primary', note: null };
  }
  if (hasAo && isWomen && /\bao kieu\b/.test(text) && /\b(tay lung|ngan tay|tay ngan)\b/.test(text)) {
    return { category: 'so-mi-ngan-tay', tier: 'fallback', note: FALLBACK_NOTES['so-mi-ngan-tay'] };
  }
  if (hasAo && /\bpolo\b/.test(text)) {
    return { category: 'polo', tier: 'primary', note: null };
  }
  if (hasAo && /\b(ao so mi|so mi)\b/.test(text)) {
    if (SHORT_SLEEVE.test(text)) return { category: 'so-mi-ngan-tay', tier: 'primary', note: null };
    if (/\b(tay phong|tay bong|tay lung|cotton linen co tru)\b/.test(text)) {
      return { category: 'so-mi-ngan-tay', tier: 'fallback', note: FALLBACK_NOTES['so-mi-ngan-tay'] };
    }
    return { category: 'so-mi-dai-tay', tier: 'primary', note: null };
  }
  if (isWomen && hasAo && /\b(ao kieu|blouse|peplum|babydoll|buoc no)\b/.test(text)) {
    return { category: 'blouse', tier: 'primary', note: null };
  }
  if (hasAo && /\bao thun\b/.test(text)) {
    if (LONG_SLEEVE.test(text)) return { category: 'ao-thun-dai-tay', tier: 'primary', note: null };
    if (HEAT_TEE.test(text)) {
      return { category: 'ao-thun-dai-tay', tier: 'fallback', note: FALLBACK_NOTES['ao-thun-dai-tay'] };
    }
    return { category: 'ao-thun-ngan-tay', tier: 'primary', note: null };
  }
  if (hasAo && LONG_SLEEVE.test(text)) {
    return { category: 'ao-thun-dai-tay', tier: 'fallback', note: FALLBACK_NOTES['ao-thun-dai-tay'] };
  }
  if (hasQuan && /\b(shorts?|dui)\b/.test(text)) {
    return { category: 'shorts', tier: 'primary', note: null };
  }
  if (hasQuan && /\blung\b/.test(text) && !/\bjeans?\b/.test(text)) {
    return { category: 'shorts', tier: 'primary', note: null };
  }
  if (hasQuan && /\b(the thao|jogger|chay bo|tap luyen|track|sweatpants?)\b/.test(text)) {
    return { category: 'quan-the-thao', tier: 'primary', note: null };
  }
  if (hasQuan && /\bquan ni\b/.test(text)) {
    return { category: 'quan-the-thao', tier: 'fallback', note: FALLBACK_NOTES['quan-the-thao'] };
  }
  if (hasQuan && /\b(jeans|jean)\b/.test(text)) {
    return { category: 'jeans', tier: 'primary', note: null };
  }
  if (hasQuan && !/\b(short|shorts|dui|lung|jeans|jean|vay|dam|legging|leggings|lot|bikini|boi|the thao|jogger|ni|pajama|pyjama|ngu|home|yem|track|sweatpant|mua)\b/.test(text)) {
    return { category: 'quan-dai-vai', tier: 'primary', note: null };
  }
  return null;
}

export function classifyFallback(item) {
  const text = foldText(item.name);
  if (!text || SKIP_WORDS.test(text)) return null;
  const hasQuan = /\bquan\b/.test(text);
  if (hasQuan && /\bquan ni\b/.test(text)) {
    return { category: 'quan-the-thao', tier: 'fallback', note: FALLBACK_NOTES['quan-the-thao'] };
  }
  return null;
}

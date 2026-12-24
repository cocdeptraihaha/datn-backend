#!/usr/bin/env node
/**
 * Standalone Livostyle 40-product DATN catalog builder.
 * Reads the already-downloaded public dataset in %TEMP%/opencode/womens-fashion-discovery,
 * downloads one suitable Shopify CDN photo per selected product, converts it with sharp,
 * and writes ignored artifacts under backend/storage/app/livo40/ready/.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = path.resolve(TOOL_DIR, '..', '..');
const REPO_DIR = path.resolve(BACKEND_DIR, '..');
const SHARP_PATH = path.join(REPO_DIR, 'frontend', 'node_modules', 'sharp');
const sharp = require(SHARP_PATH);

const SOURCE_DIR = path.join(process.env.TEMP || '', 'opencode', 'womens-fashion-discovery');
const SOURCE_JSON = path.join(SOURCE_DIR, 'data_products.json');
const SOURCE_STATS = path.join(SOURCE_DIR, 'data_stats.json');
const SOURCE_LICENSE = path.join(SOURCE_DIR, 'LICENSE');
const OUT_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'livo40');
const READY_DIR = path.join(OUT_DIR, 'ready');
const SEED = 20261224;
const USD_VND = 25000;
const TARGET_QUOTA = { 3: 10, 4: 10, 5: 11, 6: 9 };
const SNAPSHOT_COMMIT = '0ce98ce4412b0c7b6b76d8fe809c1e78c7e16b5f';

const TAXONOMY = [
  {
    slug: 'dresses-one-pieces', name: 'Váy & Bộ liền thân', quota: null,
    children: [
      { slug: 'dresses', name: 'Váy', quota: 5, types: ['Dress', 'Mini Dress', 'Midi Dress', 'Maxi Dress', 'Sweater Dress'] },
      { slug: 'rompers-jumpsuits', name: 'Romper & Jumpsuit', quota: 2, types: ['Romper', 'Jumpsuit'] },
      { slug: 'overalls', name: 'Overalls', quota: 2, types: ['Overalls', 'Denim Overalls'] },
    ],
  },
  {
    slug: 'tops', name: 'Áo', quota: null,
    children: [
      { slug: 'tshirts-tanks', name: 'Áo thun & áo ba lỗ', quota: 3, types: ['T-Shirt', 'Tank Top', 'Sleeveless Top', 'Camisole', 'Crop Top', 'Halter Top', 'Cami Top', 'Bra Top'] },
      { slug: 'blouses-shirts', name: 'Sơ mi & blouse', quota: 3, types: ['Blouse', 'Shirt', 'Short Sleeve Shirt', 'Short Sleeve Button-Down Shirt', 'Button-Down Shirt', 'Button-Up Shirt', "Women's Shirt", 'Knit Blouse', 'Sleeveless Blouse', 'Long Sleeve Top', 'Henley Top', 'Babydoll Top', 'Crochet Top', "Women's Top"] },
      { slug: 'sweaters-knitwear', name: 'Áo len & cardigan', quota: 3, types: ['Sweater', 'Knit Top', 'Cardigan', 'Sweatshirt', 'Hoodie', 'Pullover Sweater', 'Hooded Sweater', 'Crop Sweater', 'Turtleneck'] },
    ],
  },
  {
    slug: 'outerwear', name: 'Áo khoác', quota: null,
    children: [
      { slug: 'jackets', name: 'Áo khoác & blazer', quota: 2, types: ['Jacket', 'Blazer'] },
      { slug: 'coats', name: 'Áo măng tô & áo khoác dày', quota: 2, types: ['Coat', 'Trench Coat'] },
      { slug: 'vests', name: 'Áo gile', quota: 1, types: ['Vest'] },
    ],
  },
  {
    slug: 'bottoms', name: 'Quần & chân váy', quota: null,
    children: [
      { slug: 'pants', name: 'Quần dài', quota: 3, types: ['Pants', 'Trousers', 'Cargo Pants', 'Faux Leather Pants', "Women's Skinny Pants", 'Casual Pants', 'Lounge Pants', 'Joggers', 'Cropped Joggers', 'Jogger Pants'] },
      { slug: 'shorts', name: 'Quần short', quota: 3, types: ['Shorts', 'Denim Shorts', "Women's Shorts", 'Fleece Shorts', 'Dolphin Shorts', 'Biker Shorts', 'Active Shorts', 'Running Shorts', 'Activewear Shorts'] },
      { slug: 'skirts', name: 'Chân váy', quota: 2, types: ['Skirt', 'Maxi Skirt', 'Mini Skirt', 'Midi Skirt', 'Skort'] },
    ],
  },
  {
    slug: 'lounge-active-swim', name: 'Đồ mặc nhà, vận động & đi biển', quota: null,
    children: [
      { slug: 'lounge-pajama-sets', name: 'Bộ mặc nhà & pajama', quota: 4, types: ['Lounge Set', 'Loungewear Set', 'Pajama Set', 'Nightgown', 'Robe', 'Lounge Dress'] },
      { slug: 'activewear', name: 'Đồ thể thao', quota: 2, types: ['Tracksuit', 'Active Pants', 'Active Shorts', 'Active Leggings', 'Activewear Pants', 'Yoga Pants', 'Leggings', 'Sports Bra', 'Active Set', 'Activewear Set'] },
      { slug: 'swim-coverups', name: 'Đồ bơi & áo choàng biển', quota: 3, types: ['Cover-Up', 'Cover-Up Dress', 'Bikini Set', 'Swimsuit Set', 'One-Piece Swimsuit', 'Swim Cover-Up'] },
    ],
  },
];

const CHILDREN = TAXONOMY.flatMap((parent) => parent.children.map((child) => ({ ...child, parent: parent.slug })));
const CHILD_BY_SLUG = new Map(CHILDREN.map((child) => [child.slug, child]));
const TYPE_TO_CHILD = new Map();
for (const child of CHILDREN) for (const type of child.types) TYPE_TO_CHILD.set(type, child.slug);
const QUOTA_BY_CHILD = new Map(CHILDREN.map((child) => [child.slug, child.quota]));
const PARENT_BY_SLUG = new Map(TAXONOMY.map((parent) => [parent.slug, parent]));

const FIXED_SIX = [
  { child: 'dresses', target: 6 },
  { child: 'dresses', target: 6 },
  { child: 'dresses', target: 6 },
  { child: 'dresses', target: 6 },
  { child: 'dresses', target: 6 },
  { child: 'rompers-jumpsuits', target: 6 },
  { child: 'overalls', target: 6 },
  { child: 'shorts', target: 6 },
  { child: 'lounge-pajama-sets', target: 6 },
];

const COLOR_HEX = {
  'off white': '#F2EFE7', 'off-white': '#F2EFE7', 'warm white': '#F4EFE3',
  black: '#1C1C1C', white: '#F5F5F0', ivory: '#F2EBDD', cream: '#EFE6D2',
  beige: '#D8C3A5', sand: '#D6C3A1', tan: '#C8A57A', camel: '#B6865B',
  brown: '#6E4B3A', chocolate: '#4E342E', coffee: '#5D4037', mocha: '#6B4A3A',
  khaki: '#B5A27C', olive: '#6B7048', green: '#4F7A4B', sage: '#9CAE8E',
  mint: '#BCD7C8', teal: '#2F6F6D', turquoise: '#3FA8A0', aqua: '#76C7C0',
  blue: '#3D6FA3', navy: '#1F2D4D', denim: '#4C6F91', 'light blue': '#9CBBD6',
  'sky blue': '#9CC9E8', 'baby blue': '#B9D6EA', 'dusty blue': '#7D9DB5',
  'royal blue': '#2555A6', 'cobalt blue': '#1F4FA8', cobalt: '#1F4FA8',
  purple: '#6F4C8A', lavender: '#B7A6D6', lilac: '#C8B4D9', plum: '#6D3B5A',
  burgundy: '#6B2637', wine: '#7A2E3A', maroon: '#6E2A34', red: '#B63A3A',
  coral: '#E07A5F', orange: '#D97941', rust: '#A9552F', pink: '#E6A6B5',
  blush: '#E8BFC5', 'pale blush': '#E9C8C9', 'dusty pink': '#D5A0AA',
  rose: '#C97F8F', 'hot pink': '#E05A8A', magenta: '#B23A7A', fuchsia: '#C238A5',
  yellow: '#E3C04B', mustard: '#C7A232', gold: '#C9A64A', champagne: '#DCC9A4',
  silver: '#BFC3C7', gray: '#8A8D93', grey: '#8A8D93', charcoal: '#3F4248',
  multi: '#8B7D8B', multicolor: '#8B7D8B',
};
const COLOR_KEYS = Object.keys(COLOR_HEX).sort((a, b) => b.length - a.length);

function createRng(seed) {
  let state = seed >>> 0;
  return () => {
    state = (state + 0x6d2b79f5) | 0;
    let t = Math.imul(state ^ (state >>> 15), 1 | state);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}
const rng = createRng(SEED);
function shuffle(array) {
  const copy = [...array];
  for (let i = copy.length - 1; i > 0; i -= 1) {
    const j = Math.floor(rng() * (i + 1));
    [copy[i], copy[j]] = [copy[j], copy[i]];
  }
  return copy;
}
function randInt(min, max) { return min + Math.floor(rng() * (max - min + 1)); }
function sha256(data) { return crypto.createHash('sha256').update(data).digest('hex'); }
function sha256File(filePath) { return sha256(fs.readFileSync(filePath)); }
function assert(condition, message) { if (!condition) throw new Error(`VALIDATION: ${message}`); }
function sameQuotaDistribution(value) {
  return value && Object.keys(value).length === 4 && [3, 4, 5, 6].every((k) => value[k] === TARGET_QUOTA[k]);
}
function slugify(value) {
  return String(value || '').toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}
function cleanText(value, max = 2200) {
  const text = String(value || '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/(p|li|div|h[1-6])>/gi, '\n')
    .replace(/<li[^>]*>/gi, '- ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
    .replace(/&quot;/gi, '"')
    .replace(/&#39;|&apos;/gi, "'")
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/\s+/g, ' ')
    .trim();
  return text.length > max ? `${text.slice(0, max - 1).trim()}…` : text;
}
function hslToHex(h, s, l) {
  const a = s * Math.min(l, 1 - l);
  const f = (n) => {
    const k = (n + h / 30) % 12;
    return l - a * Math.max(-1, Math.min(k - 3, 9 - k, 1));
  };
  return `#${[f(0), f(8), f(4)].map((x) => Math.round(x * 255).toString(16).padStart(2, '0')).join('').toUpperCase()}`;
}
function approximateHex(colorName) {
  const norm = String(colorName || '').trim().toLowerCase();
  if (!norm) return '#8A8D93';
  for (const key of COLOR_KEYS) {
    if (norm === key || norm.includes(key)) return COLOR_HEX[key];
  }
  const bytes = crypto.createHash('sha256').update(norm).digest();
  return hslToHex(bytes[0] / 255 * 360, 0.32 + (bytes[1] / 255) * 0.28, 0.34 + (bytes[2] / 255) * 0.30);
}
function demoStockForSku(sku) {
  return 6 + (parseInt(sha256(String(sku)).slice(0, 8), 16) % 15);
}
function priceVnd(usd) { return Math.round((Number(usd) * USD_VND) / 2); }
function compareAtVnd(usd) { return usd === null || usd === undefined ? null : Math.round(Number(usd) * USD_VND); }

async function writeJsonAtomic(filePath, value) {
  await fsp.mkdir(path.dirname(filePath), { recursive: true });
  const tmp = `${filePath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  await fsp.writeFile(tmp, `${JSON.stringify(value, null, 2)}\n`, 'utf8');
  await fsp.rename(tmp, filePath);
}

function makeCandidate(product) {
  if (!['object'].includes(typeof product) || product === null) return null;
  const title = String(product.title || '').trim();
  const handle = String(product.handle || '').trim();
  if (!title || !handle) return null;
  if (/\bmen(?:'s)?\b/i.test(`${title} ${product.product_type || ''}`)) return null;
  const childSlug = TYPE_TO_CHILD.get(product.product_type);
  if (!childSlug) return null;
  const variants = Array.isArray(product.variants) ? product.variants : [];
  if (variants.length === 0) return null;
  const colors = new Set(variants.map((v) => String(v.options?.Color ?? '').trim()).filter(Boolean));
  if (colors.size !== 1) return null;
  const color = [...colors][0];
  const inStock = variants.filter((v) => (
    v && v.in_stock === true && typeof v.sku === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/.test(v.sku)
    && Number.isFinite(Number(v.price_usd)) && Number(v.price_usd) > 0
    && String(v.options?.Color || '').trim() === color
    && String(v.options?.Size || '').trim().length > 0
  ));
  if (inStock.length < 3) return null;
  const inStockColors = new Set(inStock.map((v) => String(v.options.Color).trim()));
  if (inStockColors.size !== 1) return null;
  const bySize = new Map();
  for (const variant of inStock) {
    const sizeKey = String(variant.options.Size).trim().toLowerCase();
    if (!bySize.has(sizeKey)) bySize.set(sizeKey, []);
    bySize.get(sizeKey).push(variant);
  }
  if (bySize.size < 3) return null;

  const description = cleanText(product.description || product.metafields?.ai_summary || product.metafields?.supplier_description || '');
  if (description.length < 20) return null;
  const material = cleanText(product.metafields?.material || product.metafields?.fabric || product.metafields?.product_category || '');
  if (material.length < 2) return null;

  const imageCandidates = [];
  if (typeof product.featured_image_url === 'string' && /^https:\/\/cdn\.shopify\.com\//.test(product.featured_image_url)) {
    const alt = (product.images || []).find((img) => img.url === product.featured_image_url)?.alt || product.title;
    imageCandidates.push({ url: product.featured_image_url, alt });
  }
  for (const img of product.images || []) {
    if (img && typeof img.url === 'string' && /^https:\/\/cdn\.shopify\.com\//.test(img.url) && !imageCandidates.some((x) => x.url === img.url)) {
      imageCandidates.push({ url: img.url, alt: img.alt || product.title });
    }
  }
  if (imageCandidates.length === 0) return null;

  return { product, childSlug, color, title, handle, description, material, bySize, imageCandidates };
}

async function fetchImageBuffer(url) {
  const parsed = new URL(url);
  if (parsed.protocol !== 'https:' || parsed.hostname !== 'cdn.shopify.com') throw new Error('image host not allowed');
  const response = await fetch(url, {
    redirect: 'follow',
    headers: { 'User-Agent': 'datn-fashion-demo/1.0 (public dataset image)', Accept: 'image/webp,image/*;q=0.8' },
    signal: AbortSignal.timeout(45000),
  });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  const finalUrl = new URL(response.url);
  if (finalUrl.protocol !== 'https:' || finalUrl.hostname !== 'cdn.shopify.com') throw new Error('redirect host not allowed');
  const type = response.headers.get('content-type') || '';
  if (type && !type.toLowerCase().startsWith('image/') && !url.toLowerCase().includes('.webp')) throw new Error(`content-type ${type}`);
  const buffer = Buffer.from(await response.arrayBuffer());
  if (buffer.length < 100 || buffer.length > 15 * 1024 * 1024) throw new Error('unexpected image byte size');
  return buffer;
}

async function buildProductImage(candidate, productSlug, imageDir) {
  let lastError = null;
  for (const image of candidate.imageCandidates.slice(0, 4)) {
    try {
      const source = await fetchImageBuffer(image.url);
      const inputMeta = await sharp(source, { failOn: 'error' }).metadata();
      if (!inputMeta.width || !inputMeta.height) throw new Error('invalid source dimensions');
      const webp = await sharp(source, { failOn: 'error' })
        .rotate()
        .resize({ width: 1000, height: 1250, fit: 'inside', withoutEnlargement: true })
        .webp({ quality: 82, effort: 4 })
        .toBuffer();
      if (webp.length < 12 || webp.subarray(0, 4).toString('ascii') !== 'RIFF' || webp.subarray(8, 12).toString('ascii') !== 'WEBP') {
        throw new Error('sharp output is not WebP');
      }
      const outMeta = await sharp(webp, { failOn: 'error' }).metadata();
      if (outMeta.format !== 'webp' || !outMeta.width || !outMeta.height) throw new Error('WebP metadata invalid');
      const relative = `images/products/${productSlug}.webp`;
      const absolute = path.join(imageDir, 'products', `${productSlug}.webp`);
      await fsp.mkdir(path.dirname(absolute), { recursive: true });
      await fsp.writeFile(absolute, webp);
      return {
        relative, absolute, sourceUrl: image.url, alt: image.alt,
        bytes: webp.length, sha256: sha256(webp),
        width: outMeta.width, height: outMeta.height,
        sourceWidth: inputMeta.width, sourceHeight: inputMeta.height,
      };
    } catch (error) {
      lastError = error;
    }
  }
  throw new Error(`Could not download/convert image for ${productSlug}: ${lastError?.message || 'unknown error'}`);
}

async function mapLimit(items, limit, fn) {
  const results = new Array(items.length);
  let next = 0;
  async function worker() {
    while (true) {
      const index = next++;
      if (index >= items.length) return;
      results[index] = await fn(items[index], index);
    }
  }
  await Promise.all(Array.from({ length: Math.min(limit, items.length) }, worker));
  return results;
}

function buildSlots(candidatesByChild) {
  const fixed = FIXED_SIX.map((slot) => ({ ...slot, fixed: true }));
  const nonFixed = [];
  for (const child of CHILDREN) {
    const fixedCount = fixed.filter((s) => s.child === child.slug).length;
    const remaining = child.quota - fixedCount;
    for (let i = 0; i < remaining; i += 1) nonFixed.push({ child: child.slug, target: 3, fixed: false });
  }
  assert(nonFixed.length === 31, `expected 31 non-fixed slots, got ${nonFixed.length}`);
  const capacity = (child, min) => (candidatesByChild.get(child) || []).filter((c) => c.bySize.size >= min).length;
  const used5 = new Map();
  const used45 = new Map();
  let need5 = 11;
  for (const index of shuffle(nonFixed.map((_, i) => i))) {
    if (need5 === 0) break;
    const slot = nonFixed[index];
    if (capacity(slot.child, 5) > (used5.get(slot.child) || 0)) {
      slot.target = 5;
      used5.set(slot.child, (used5.get(slot.child) || 0) + 1);
      used45.set(slot.child, (used45.get(slot.child) || 0) + 1);
      need5 -= 1;
    }
  }
  assert(need5 === 0, `could not allocate 11 target-5 slots (remaining ${need5})`);
  let need4 = 10;
  for (const index of shuffle(nonFixed.map((_, i) => i).filter((i) => nonFixed[i].target === 3))) {
    if (need4 === 0) break;
    const slot = nonFixed[index];
    if (capacity(slot.child, 4) > (used45.get(slot.child) || 0)) {
      slot.target = 4;
      used45.set(slot.child, (used45.get(slot.child) || 0) + 1);
      need4 -= 1;
    }
  }
  assert(need4 === 0, `could not allocate 10 target-4 slots (remaining ${need4})`);
  const slots = [...fixed, ...nonFixed];
  const distribution = {};
  for (const slot of slots) distribution[slot.target] = (distribution[slot.target] || 0) + 1;
  assert(sameQuotaDistribution(distribution), `target distribution mismatch: ${JSON.stringify(distribution)}`);
  return slots;
}

function pickCandidate(slot, candidatesByChild, usedHandles, usedTitles, usedTypesByChild) {
  const pool = (candidatesByChild.get(slot.child) || []).filter((c) => (
    c.bySize.size >= slot.target
    && !usedHandles.has(c.handle)
    && !usedTitles.has(c.title.toLowerCase())
  ));
  assert(pool.length > 0, `no candidate for ${slot.child} target ${slot.target}`);
  const usedTypes = usedTypesByChild.get(slot.child) || new Set();
  const freshType = pool.filter((c) => !usedTypes.has(c.product.product_type));
  const sourcePool = freshType.length > 0 ? freshType : pool;
  return sourcePool[Math.floor(rng() * sourcePool.length)];
}

function pickVariants(candidate, target) {
  const sizeKeys = shuffle([...candidate.bySize.keys()]);
  const selected = [];
  for (const sizeKey of sizeKeys.slice(0, target)) {
    const options = candidate.bySize.get(sizeKey);
    const variant = options[Math.floor(rng() * options.length)];
    selected.push(variant);
  }
  assert(selected.length === target, `variant count mismatch for ${candidate.handle}`);
  const sizes = new Set(selected.map((v) => v.options.Size.trim().toLowerCase()));
  assert(sizes.size === target, `sizes not distinct for ${candidate.handle}`);
  return selected;
}

function validateCatalog(catalog, readyDir, selectedEvidence, datasetProducts, stats, licenseHash) {
  assert(catalog.products.length === 40, 'product count must be 40');
  assert(catalog.categories.filter((c) => c.parent === null).length === 5, 'parent category count must be 5');
  assert(catalog.categories.filter((c) => c.parent !== null).length === 15, 'child category count must be 15');
  const categoryBySlug = new Map(catalog.categories.map((c) => [c.slug, c]));
  for (const child of CHILDREN) {
    const category = categoryBySlug.get(child.slug);
    assert(category && category.parent === child.parent && category.name === child.name, `bad category ${child.slug}`);
    const imagePath = path.join(readyDir, category.image);
    assert(fs.existsSync(imagePath), `missing category image ${category.image}`);
    const buf = fs.readFileSync(imagePath);
    assert(buf.subarray(0, 4).toString('ascii') === 'RIFF' && buf.subarray(8, 12).toString('ascii') === 'WEBP', `category image not WebP ${category.image}`);
  }
  const seenSlugs = new Set();
  const seenNames = new Set();
  const seenSkus = new Set();
  const distribution = {};
  const categoryCounts = {};
  let singleColorProducts = 0;
  let variantCount = 0;
  let imageBytes = 0;
  const sourceByHandle = new Map(datasetProducts.map((p) => [p.handle, p]));
  for (const product of catalog.products) {
    assert(/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(product.slug), `invalid slug ${product.slug}`);
    assert(!seenSlugs.has(product.slug), `duplicate slug ${product.slug}`);
    seenSlugs.add(product.slug);
    assert(!seenNames.has(product.name), `duplicate name ${product.name}`);
    seenNames.add(product.name);
    const child = categoryBySlug.get(product.category);
    assert(child && child.parent !== null, `product ${product.slug} category not child`);
    categoryCounts[product.category] = (categoryCounts[product.category] || 0) + 1;
    assert(Array.isArray(product.variants) && product.variants.length >= 3 && product.variants.length <= 6, `bad variant count ${product.slug}`);
    distribution[product.variants.length] = (distribution[product.variants.length] || 0) + 1;
    assert(typeof product.description === 'string' && product.description.trim().length >= 20, `bad description ${product.slug}`);
    assert(typeof product.material === 'string' && product.material.trim().length >= 2, `bad material ${product.slug}`);
    const productImageAbs = path.join(readyDir, product.image);
    assert(fs.existsSync(productImageAbs), `missing product image ${product.image}`);
    const imageBuf = fs.readFileSync(productImageAbs);
    assert(imageBuf.subarray(0, 4).toString('ascii') === 'RIFF' && imageBuf.subarray(8, 12).toString('ascii') === 'WEBP', `not WebP ${product.image}`);
    imageBytes += imageBuf.length;
    const sourceProduct = sourceByHandle.get(product.source.handle);
    assert(sourceProduct && String(sourceProduct.id) === String(product.source.productId), `source product mismatch ${product.slug}`);
    const colors = new Set();
    const sizes = new Set();
    for (const variant of product.variants) {
      variantCount += 1;
      assert(/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/.test(variant.sku), `bad sku ${variant.sku}`);
      assert(!seenSkus.has(variant.sku), `duplicate sku ${variant.sku}`);
      seenSkus.add(variant.sku);
      assert(variant.sourceSku === variant.sku, `sourceSku mismatch ${variant.sku}`);
      assert(variant.options && typeof variant.options.Color === 'string' && typeof variant.options.Size === 'string', `bad options ${variant.sku}`);
      const sourceVariant = sourceProduct.variants.find((v) => v.sku === variant.sku);
      assert(sourceVariant && sourceVariant.in_stock === true, `source variant missing/not in stock ${variant.sku}`);
      assert(variant.options.Color === sourceVariant.options.Color && variant.options.Size === sourceVariant.options.Size, `options not preserved ${variant.sku}`);
      assert(Number(variant.sourcePriceUsd) === Number(sourceVariant.price_usd), `source price mismatch ${variant.sku}`);
      assert(variant.price === priceVnd(sourceVariant.price_usd), `converted price mismatch ${variant.sku}`);
      assert(Number.isInteger(variant.price) && variant.price > 0, `invalid price ${variant.sku}`);
      assert(variant.compareAtPrice === compareAtVnd(sourceVariant.compare_at_price_usd), `compareAt mismatch ${variant.sku}`);
      assert(variant.compareAtPrice === null || (Number.isInteger(variant.compareAtPrice) && variant.compareAtPrice >= 0), `invalid compareAt ${variant.sku}`);
      assert(/^#[0-9A-F]{6}$/.test(variant.hex), `invalid hex ${variant.hex}`);
      assert(Number.isInteger(variant.stock) && variant.stock > 0, `invalid demo stock ${variant.sku}`);
      assert(variant.size === variant.options.Size.trim(), `size mismatch ${variant.sku}`);
      colors.add(variant.color);
      sizes.add(variant.size);
      assert(variant.image === product.image, `variant image mismatch ${variant.sku}`);
    }
    assert(colors.size === 1, `product not single-color ${product.slug}`);
    singleColorProducts += 1;
    assert(sizes.size === product.variants.length, `sizes not distinct ${product.slug}`);
  }
  assert(singleColorProducts === 40, 'all selected products must be single-color');
  assert(variantCount === 179, `variant total must be 179, got ${variantCount}`);
  assert(sameQuotaDistribution(distribution), `distribution mismatch ${JSON.stringify(distribution)}`);
  assert(Object.keys(categoryCounts).length === 15, 'all 15 categories must be represented');
  for (const child of CHILDREN) {
    assert((categoryCounts[child.slug] || 0) >= 1, `empty category ${child.slug}`);
    assert(categoryCounts[child.slug] === child.quota, `category quota mismatch ${child.slug}`);
  }
  assert(catalog.source.snapshotCommit === SNAPSHOT_COMMIT, 'snapshot commit mismatch');
  assert(catalog.source.datasetProductCount === datasetProducts.length, 'dataset count mismatch');
  assert(stats.total_products === datasetProducts.length, 'stats total mismatch');
  assert(licenseHash && catalog.license.sha256 === licenseHash, 'license hash mismatch');
  assert(fs.existsSync(path.join(readyDir, 'LICENSE')), 'LICENSE missing in ready');
  assert(fs.readFileSync(path.join(readyDir, 'LICENSE'), 'utf8').includes('MIT License'), 'LICENSE is not MIT');
  assert(selectedEvidence.length === 40, 'evidence count mismatch');
  return { distribution, categoryCounts, variantCount, singleColorProducts, imageBytes };
}

async function main() {
  if (fs.existsSync(READY_DIR)) {
    throw new Error(`Output already exists: ${READY_DIR}. Refusing to overwrite an existing package.`);
  }
  assert(fs.existsSync(SOURCE_JSON), `source dataset missing: ${SOURCE_JSON}`);
  assert(fs.existsSync(SOURCE_STATS), `source stats missing: ${SOURCE_STATS}`);
  assert(fs.existsSync(SOURCE_LICENSE), `source LICENSE missing: ${SOURCE_LICENSE}`);
  const dataset = JSON.parse(await fsp.readFile(SOURCE_JSON, 'utf8'));
  const stats = JSON.parse(await fsp.readFile(SOURCE_STATS, 'utf8'));
  assert(Array.isArray(dataset) && dataset.length === 2938, `unexpected dataset count ${dataset.length}`);
  assert(stats.total_products === 2938, `unexpected stats count ${stats.total_products}`);

  const candidatesByChild = new Map(CHILDREN.map((child) => [child.slug, []]));
  for (const product of dataset) {
    const candidate = makeCandidate(product);
    if (candidate) candidatesByChild.get(candidate.childSlug).push(candidate);
  }
  for (const child of CHILDREN) {
    assert((candidatesByChild.get(child.slug) || []).length >= child.quota, `not enough candidates for ${child.slug}`);
  }

  const slots = buildSlots(candidatesByChild);
  const usedHandles = new Set();
  const usedTitles = new Set();
  const usedTypesByChild = new Map();
  const chosen = [];
  for (const slot of slots) {
    const candidate = pickCandidate(slot, candidatesByChild, usedHandles, usedTitles, usedTypesByChild);
    usedHandles.add(candidate.handle);
    usedTitles.add(candidate.title.toLowerCase());
    if (!usedTypesByChild.has(slot.child)) usedTypesByChild.set(slot.child, new Set());
    usedTypesByChild.get(slot.child).add(candidate.product.product_type);
    chosen.push({ slot, candidate });
  }
  assert(chosen.length === 40, 'chosen count mismatch');
  chosen.sort((a, b) => {
    const ai = CHILDREN.findIndex((c) => c.slug === a.slot.child);
    const bi = CHILDREN.findIndex((c) => c.slug === b.slot.child);
    return ai - bi || a.candidate.handle.localeCompare(b.candidate.handle);
  });

  await fsp.mkdir(path.join(READY_DIR, 'images', 'products'), { recursive: true });
  await fsp.mkdir(path.join(READY_DIR, 'images', 'categories'), { recursive: true });

  const evidenceByHandle = new Map();
  const imageResults = await mapLimit(chosen, 5, async ({ slot, candidate }) => {
    const slug = slugify(candidate.handle);
    assert(/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug), `invalid product slug ${candidate.handle}`);
    const image = await buildProductImage(candidate, slug, path.join(READY_DIR, 'images'));
    return { handle: candidate.handle, slug, image, slot };
  });
  for (const r of imageResults) evidenceByHandle.set(r.handle, r);

  const products = [];
  for (const { slot, candidate } of chosen) {
    const source = candidate.product;
    const slug = slugify(candidate.handle);
    const imageEvidence = evidenceByHandle.get(candidate.handle).image;
    const selectedVariants = pickVariants(candidate, slot.target);
    const color = candidate.color;
    const hex = approximateHex(color);
    const variants = selectedVariants.map((v) => {
      const sourceUsd = Number(v.price_usd);
      const sourceCompareUsd = v.compare_at_price_usd === null || v.compare_at_price_usd === undefined ? null : Number(v.compare_at_price_usd);
      const stock = demoStockForSku(v.sku);
      return {
        sku: v.sku,
        sourceSku: v.sku,
        color,
        colorLabel: color,
        hex,
        hexApproximate: true,
        size: String(v.options.Size).trim(),
        options: { Color: v.options.Color, Size: v.options.Size },
        price: priceVnd(sourceUsd),
        compareAtPrice: compareAtVnd(sourceCompareUsd),
        sourcePriceUsd: sourceUsd,
        sourceCompareAtPriceUsd: sourceCompareUsd,
        sourceCurrency: 'USD',
        stock,
        stockNote: 'Demo stock simulated for an in_stock source SKU; not real inventory.',
        image: imageEvidence.relative,
        imageUrl: '',
      };
    });
    const product = {
      slug,
      name: candidate.title,
      category: slot.child,
      description: candidate.description,
      material: candidate.material,
      gallery: [],
      image: imageEvidence.relative,
      imageUrl: '',
      source: {
        dataset: 'arturayupov/womens-fashion-catalog-open-data',
        productId: String(source.id),
        handle: source.handle,
        url: source.url,
        productType: source.product_type,
        category: source.category || null,
        vendor: source.vendor || null,
        sourcePrice: source.price || null,
        sourceImageUrl: imageEvidence.sourceUrl,
        sourceImageAlt: imageEvidence.alt,
      },
      variants,
    };
    products.push(product);
    evidenceByHandle.get(candidate.handle).image = imageEvidence;
  }

  // Category images: copy one real product WebP per child; parent reuses its first child image.
  const representativeByChild = new Map();
  for (const product of products) if (!representativeByChild.has(product.category)) representativeByChild.set(product.category, product);
  const categoryImagePathBySlug = new Map();
  for (const child of CHILDREN) {
    const representative = representativeByChild.get(child.slug);
    assert(representative, `no product for child ${child.slug}`);
    const relative = `images/categories/${child.slug}.webp`;
    const dest = path.join(READY_DIR, relative);
    await fsp.copyFile(path.join(READY_DIR, representative.image), dest);
    categoryImagePathBySlug.set(child.slug, relative);
  }
  const categories = [];
  for (const parent of TAXONOMY) {
    const firstChild = parent.children[0].slug;
    const parentRel = `images/categories/${parent.slug}.webp`;
    await fsp.copyFile(path.join(READY_DIR, categoryImagePathBySlug.get(firstChild)), path.join(READY_DIR, parentRel));
    categories.push({ slug: parent.slug, name: parent.name, parent: null, image: parentRel, imageUrl: '' });
    for (const child of parent.children) {
      categories.push({ slug: child.slug, name: child.name, parent: parent.slug, image: categoryImagePathBySlug.get(child.slug), imageUrl: '' });
    }
  }

  // Copy upstream MIT LICENSE before catalog JSON.
  const licenseText = await fsp.readFile(SOURCE_LICENSE);
  assert(licenseText.toString('utf8').includes('MIT License'), 'upstream LICENSE is not MIT');
  await fsp.writeFile(path.join(READY_DIR, 'LICENSE'), licenseText);
  const licenseHash = sha256(licenseText);

  const targetDistribution = {};
  for (const p of products) targetDistribution[p.variants.length] = (targetDistribution[p.variants.length] || 0) + 1;
  const categoryCounts = {};
  for (const p of products) categoryCounts[p.category] = (categoryCounts[p.category] || 0) + 1;
  const catalog = {
    license: {
      name: 'MIT',
      copyright: 'Copyright (c) 2026 Arcada LLC (d/b/a Livostyle)',
      upstreamDataset: 'https://github.com/arturayupov/womens-fashion-catalog-open-data',
      file: 'LICENSE',
      sha256: licenseHash,
    },
    source: {
      dataset: 'arturayupov/womens-fashion-catalog-open-data',
      repository: 'https://github.com/arturayupov/womens-fashion-catalog-open-data',
      snapshotCommit: SNAPSHOT_COMMIT,
      lastSynced: stats.last_synced || null,
      datasetProductCount: dataset.length,
      datasetCollectionCount: stats.total_collections || null,
      currency: 'USD',
      license: 'MIT',
    },
    meta: {
      name: 'DATN Livostyle 40 fashion demo catalog',
      productCount: products.length,
      variantCount: products.reduce((sum, p) => sum + p.variants.length, 0),
      targetDistribution,
      categoryCounts,
      seed: SEED,
      usdVndRate: USD_VND,
      pricePolicy: {
        formula: 'round(USD * 25000 / 2)',
        compareAtFormula: 'round(sourceCompareAtUsd * 25000)',
        currency: 'VND',
      },
      stockPolicy: 'All selected variants are actual source in_stock SKUs. stock is a deterministic demo value (6..20) and is not real inventory.',
      hexPolicy: 'Source dataset has no HEX values. hex is an approximate #RRGGBB derived from the source Color option name; hexApproximate=true on each variant.',
      imagePolicy: 'One actual source Shopify CDN photo per single-color product, converted to real WebP via sharp; relative image paths plus public URLs after upload.',
      uploadPrefix: '',
      publicBaseUrl: '',
    },
    categories,
    products,
  };

  const validation = validateCatalog(catalog, READY_DIR, chosen, dataset, stats, licenseHash);
  // Local build report outside ready (not uploaded).
  const evidence = {
    generatedAt: new Date().toISOString(),
    seed: SEED,
    source: { json: SOURCE_JSON, stats: SOURCE_STATS, license: SOURCE_LICENSE },
    validation,
    images: [...evidenceByHandle.values()].map((x) => ({
      productSlug: x.slug,
      handle: x.handle,
      relative: x.image.relative,
      sourceUrl: x.image.sourceUrl,
      alt: x.image.alt,
      bytes: x.image.bytes,
      sha256: x.image.sha256,
      width: x.image.width,
      height: x.image.height,
    })),
  };
  await writeJsonAtomic(path.join(OUT_DIR, 'build-report.json'), evidence);
  // JSON last locally.
  await writeJsonAtomic(path.join(READY_DIR, 'catalog.json'), catalog);

  console.log(JSON.stringify({
    ok: true,
    readyDir: READY_DIR,
    products: catalog.products.length,
    variants: catalog.meta.variantCount,
    targetDistribution,
    categoryCounts,
    imageBytes: validation.imageBytes,
    licenseSha256: licenseHash,
  }, null, 2));
}

main().catch((error) => {
  console.error(`BUILD FAILED: ${error.message}`);
  process.exit(1);
});

#!/usr/bin/env node
/**
 * Standalone NHỊP Daily storefront staging step.
 * Reads the storefront template (default tools/fashion-qa/nhip40/storefront.json),
 * removes mediaId:0 placeholders, maps promo/look product image paths to the
 * matching nhip-daily banner paths by product order, replaces __BASE__/ with
 * plain relative asset paths, and writes ONLY ready/storefront.json.
 * Re-runnable for a final template. No upload, no network, no DB, no app boot.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = path.resolve(TOOL_DIR, '..', '..');
const REPO_DIR = path.resolve(BACKEND_DIR, '..');
const READY_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'nhip40', 'ready');
const CATALOG_PATH = path.join(READY_DIR, 'catalog.json');
const DEST_PATH = path.join(READY_DIR, 'storefront.json');
const sourceArg = process.argv[2];
const SOURCE_PATH = sourceArg ? path.resolve(process.cwd(), sourceArg) : path.join(REPO_DIR, 'tools', 'fashion-qa', 'nhip40', 'storefront.json');

const BANNER_MAPPING = [
  { productNumber: 3, banner: 'banners/nhip-daily/promo1.webp' },
  { productNumber: 38, banner: 'banners/nhip-daily/promo2.webp' },
  { productNumber: 20, banner: 'banners/nhip-daily/look1.webp' },
  { productNumber: 24, banner: 'banners/nhip-daily/look2.webp' },
  { productNumber: 40, banner: 'banners/nhip-daily/look3.webp' },
];

function assert(condition, message) {
  if (!condition) throw new Error(`STAGE VALIDATION: ${message}`);
}
function sha256(data) {
  return crypto.createHash('sha256').update(data).digest('hex');
}
function isWebpFile(filePath) {
  const buffer = fs.readFileSync(filePath);
  return buffer.length >= 12
    && buffer.subarray(0, 4).toString('ascii') === 'RIFF'
    && buffer.subarray(8, 12).toString('ascii') === 'WEBP';
}

function countSourcePlaceholders(value) {
  let count = 0;
  if (Array.isArray(value)) {
    for (const item of value) count += countSourcePlaceholders(item);
  } else if (value && typeof value === 'object') {
    if (Object.prototype.hasOwnProperty.call(value, 'mediaId') && value.mediaId === 0) count += 1;
    for (const item of Object.values(value)) count += countSourcePlaceholders(item);
  }
  return count;
}

function countImageObjects(value) {
  let count = 0;
  if (Array.isArray(value)) {
    for (const item of value) count += countImageObjects(item);
  } else if (value && typeof value === 'object') {
    if (value.media && typeof value.media === 'object' && typeof value.media.url === 'string') count += 1;
    for (const item of Object.values(value)) count += countImageObjects(item);
  }
  return count;
}

function rewriteAssetString(value, productImageToBanner, stats) {
  if (typeof value !== 'string') return value;
  let result = value;
  if (result.includes('__BASE__/')) {
    result = result.replaceAll('__BASE__/', '');
    stats.baseReplacements += 1;
  }
  if (productImageToBanner.has(result)) {
    result = productImageToBanner.get(result);
    stats.productToBannerMappings += 1;
  }
  return result;
}

function transform(value, productImageToBanner, stats) {
  if (Array.isArray(value)) {
    return value.map((item) => transform(item, productImageToBanner, stats));
  }
  if (value && typeof value === 'object') {
    const output = {};
    for (const [key, child] of Object.entries(value)) {
      if (key === 'mediaId' && child === 0) {
        stats.removedMediaIdZero += 1;
        continue;
      }
      output[key] = transform(child, productImageToBanner, stats);
    }
    return output;
  }
  return rewriteAssetString(value, productImageToBanner, stats);
}

function validateMediaAndAssets(value, stats, seenUrls) {
  if (Array.isArray(value)) {
    for (const item of value) validateMediaAndAssets(item, stats, seenUrls);
    return;
  }
  if (!value || typeof value !== 'object') return;
  if (Object.prototype.hasOwnProperty.call(value, 'mediaId') && value.mediaId === 0) {
    assert(false, 'mediaId:0 still remains in staged storefront');
  }
  if (value.media && typeof value.media === 'object' && typeof value.media.url === 'string') {
    stats.mediaObjects += 1;
    assert(typeof value.alt === 'string' && value.alt.trim().length > 0, 'image alt was not preserved');
    assert(typeof value.media.alt_text === 'string' && value.media.alt_text.trim().length > 0, 'media.alt_text was not preserved');
    const url = value.media.url;
    assert(!/^https?:\/\//i.test(url), `public/external URL remains in staged media.url: ${url}`);
    assert(!url.startsWith('__BASE__'), `placeholder remains in staged media.url: ${url}`);
    assert(!url.startsWith('/'), `media.url must be plain relative path: ${url}`);
    assert(/^(?:banners|images)\/[A-Za-z0-9._/-]+\.webp$/.test(url), `unexpected relative media.url: ${url}`);
    const absolute = path.join(READY_DIR, url);
    assert(fs.existsSync(absolute) && fs.statSync(absolute).isFile(), `staged media asset missing in ready: ${url}`);
    assert(isWebpFile(absolute), `staged media asset is not WebP: ${url}`);
    seenUrls.push(url);
  }
  for (const child of Object.values(value)) validateMediaAndAssets(child, stats, seenUrls);
}

async function main() {
  assert(fs.existsSync(SOURCE_PATH), `storefront template missing: ${SOURCE_PATH}`);
  assert(fs.existsSync(CATALOG_PATH), `ready/catalog.json missing: ${CATALOG_PATH}`);
  assert(fs.existsSync(READY_DIR), `ready dir missing: ${READY_DIR}`);

  const catalog = JSON.parse(await fsp.readFile(CATALOG_PATH, 'utf8'));
  assert(Array.isArray(catalog.products) && catalog.products.length === 40, 'ready catalog must contain 40 products');
  const productImageToBanner = new Map();
  for (const mapping of BANNER_MAPPING) {
    const product = catalog.products[mapping.productNumber - 1];
    assert(product && typeof product.image === 'string', `missing product #${mapping.productNumber}`);
    assert(!productImageToBanner.has(product.image), `duplicate product image mapping for #${mapping.productNumber}`);
    const bannerAbs = path.join(READY_DIR, mapping.banner);
    assert(fs.existsSync(bannerAbs) && isWebpFile(bannerAbs), `banner asset missing or invalid: ${mapping.banner}`);
    productImageToBanner.set(product.image, mapping.banner);
  }

  const sourceRaw = await fsp.readFile(SOURCE_PATH, 'utf8');
  const source = JSON.parse(sourceRaw);
  const sourcePlaceholders = countSourcePlaceholders(source);
  const sourceImageObjects = countImageObjects(source);
  assert(sourcePlaceholders > 0, 'source template has no mediaId:0 placeholders');

  const stats = {
    removedMediaIdZero: 0,
    baseReplacements: 0,
    productToBannerMappings: 0,
    mediaObjects: 0,
  };
  const staged = transform(source, productImageToBanner, stats);
  assert(stats.removedMediaIdZero === sourcePlaceholders, `removed mediaId placeholders ${stats.removedMediaIdZero} != source ${sourcePlaceholders}`);
  assert(stats.productToBannerMappings === BANNER_MAPPING.length, `expected ${BANNER_MAPPING.length} promo/look product-to-banner mappings, got ${stats.productToBannerMappings}`);

  const seenUrls = [];
  validateMediaAndAssets(staged, stats, seenUrls);
  assert(stats.mediaObjects === sourceImageObjects, `media object count changed: ${stats.mediaObjects} != ${sourceImageObjects}`);
  assert(seenUrls.length === 11, `expected 11 staged media URLs (hero + 5 categories + 2 promos + 3 looks), got ${seenUrls.length}`);
  const expectedBanners = [
    'banners/nhip-daily/hero.webp',
    'banners/nhip-daily/promo1.webp',
    'banners/nhip-daily/promo2.webp',
    'banners/nhip-daily/look1.webp',
    'banners/nhip-daily/look2.webp',
    'banners/nhip-daily/look3.webp',
  ];
  for (const banner of expectedBanners) assert(seenUrls.includes(banner), `staged storefront missing banner URL: ${banner}`);
  for (const staleProductImage of productImageToBanner.keys()) {
    assert(!JSON.stringify(staged).includes(staleProductImage), `unmapped product image remains: ${staleProductImage}`);
  }

  const stagedText = JSON.stringify(staged);
  assert(!stagedText.includes('__BASE__'), '__BASE__ placeholder remains in staged storefront');
  assert(!/https?:\/\/[^"']*\/catalogs\/livo40-/i.test(stagedText), 'old live livo40 URL remains in staged storefront');
  assert(countSourcePlaceholders(staged) === 0, 'mediaId:0 remains in staged storefront');

  const outputJson = `${JSON.stringify(staged, null, 2)}\n`;
  const tmpPath = `${DEST_PATH}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  await fsp.writeFile(tmpPath, outputJson, 'utf8');
  await fsp.rename(tmpPath, DEST_PATH);

  console.log(JSON.stringify({
    ok: true,
    source: SOURCE_PATH,
    staged: DEST_PATH,
    bytes: Buffer.byteLength(outputJson),
    sha256: sha256(outputJson),
    removedMediaIdZero: stats.removedMediaIdZero,
    baseReplacements: stats.baseReplacements,
    productToBannerMappings: stats.productToBannerMappings,
    mediaUrls: seenUrls,
  }, null, 2));
}

main().catch((error) => {
  console.error(`NHIP STAGE FAILED: ${error.message}`);
  process.exit(1);
});

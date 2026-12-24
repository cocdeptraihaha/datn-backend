#!/usr/bin/env node
/**
 * Standalone NHỊP Daily 40-product catalog/media preparation.
 * Copies the approved livo40 product set into a NEW ignored package under
 * backend/storage/app/nhip40/ready, curates category images and NHỊP banners,
 * strips old R2/upload URL metadata, and leaves public URLs for finalization.
 * No network, no R2 upload, no DB, no app boot.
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
const sharp = require(path.join(REPO_DIR, 'frontend', 'node_modules', 'sharp'));
const SOURCE_READY = path.join(BACKEND_DIR, 'storage', 'app', 'livo40', 'ready');
const OUT_ROOT = path.join(BACKEND_DIR, 'storage', 'app', 'nhip40');
const READY_DIR = path.join(OUT_ROOT, 'ready');
const REPORT_PATH = path.join(OUT_ROOT, 'build-report.json');

const CATEGORY_PRODUCT_INDICES = [5, 4, 6, 9, 13, 10, 14, 16, 22, 19, 21, 23, 25, 26, 28, 31, 40, 32, 36, 38];
const BANNER_PRODUCT_INDICES = [18, 3, 38, 20, 24, 40];
const BANNER_ROLES = ['hero', 'promo1', 'promo2', 'look1', 'look2', 'look3'];
const OLD_PUBLIC_HOST = 'pub-9adae20672074810a6136d2c7368d227.r2.dev';
const OLD_PREFIX = 'catalogs/livo40-';

function assert(condition, message) {
  if (!condition) throw new Error(`VALIDATION: ${message}`);
}
function sha256(data) {
  return crypto.createHash('sha256').update(data).digest('hex');
}
function sha256File(filePath) {
  return sha256(fs.readFileSync(filePath));
}
async function writeJsonAtomic(filePath, value) {
  await fsp.mkdir(path.dirname(filePath), { recursive: true });
  const tmp = `${filePath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  await fsp.writeFile(tmp, `${JSON.stringify(value, null, 2)}\n`, 'utf8');
  await fsp.rename(tmp, filePath);
}
function clone(value) {
  return JSON.parse(JSON.stringify(value));
}
function isWebpBytes(buffer) {
  return buffer.length >= 12
    && buffer.subarray(0, 4).toString('ascii') === 'RIFF'
    && buffer.subarray(8, 12).toString('ascii') === 'WEBP';
}

async function main() {
  assert(fs.existsSync(SOURCE_READY), `source ready dir missing: ${SOURCE_READY}`);
  assert(!fs.existsSync(OUT_ROOT), `output already exists and will not be overwritten: ${OUT_ROOT}`);
  const sourceCatalogPath = path.join(SOURCE_READY, 'catalog.json');
  const sourceLicensePath = path.join(SOURCE_READY, 'LICENSE');
  const sourceProductsDir = path.join(SOURCE_READY, 'images', 'products');
  assert(fs.existsSync(sourceCatalogPath), 'livo40 catalog.json missing');
  assert(fs.existsSync(sourceLicensePath), 'livo40 LICENSE missing');
  assert(fs.existsSync(sourceProductsDir), 'livo40 product images directory missing');

  const original = JSON.parse(await fsp.readFile(sourceCatalogPath, 'utf8'));
  assert(original.products.length === 40, 'source must have 40 products');
  assert(original.categories.length === 20, 'source must have 20 categories');
  assert(original.categories.filter((c) => c.parent === null).length === 5, 'source must have 5 parent categories');
  assert(original.categories.filter((c) => c.parent !== null).length === 15, 'source must have 15 child categories');
  const originalVariantCount = original.products.reduce((sum, p) => sum + p.variants.length, 0);
  assert(originalVariantCount === 179, `unexpected source variant count ${originalVariantCount}`);
  const originalProductImages = new Map();
  for (const product of original.products) {
    const relative = product.image;
    assert(/^images\/products\/[a-z0-9-]+\.webp$/.test(relative), `unexpected source product image path ${relative}`);
    const absolute = path.join(SOURCE_READY, relative);
    assert(fs.existsSync(absolute), `missing source product image ${relative}`);
    const bytes = await fsp.readFile(absolute);
    assert(isWebpBytes(bytes), `source product image is not WebP: ${relative}`);
    const meta = await sharp(bytes, { failOn: 'error' }).metadata();
    assert(meta.format === 'webp' && meta.width && meta.height, `invalid source WebP metadata: ${relative}`);
    originalProductImages.set(product.slug, { relative, bytes, sha256: sha256(bytes), width: meta.width, height: meta.height });
  }
  assert(CATEGORY_PRODUCT_INDICES.length === original.categories.length, 'category index list must have 20 entries');
  assert(new Set(CATEGORY_PRODUCT_INDICES).size === 20, 'category product indices must be unique');
  assert(BANNER_PRODUCT_INDICES.length === BANNER_ROLES.length, 'banner index/role count mismatch');
  assert(BANNER_PRODUCT_INDICES.every((n) => Number.isInteger(n) && n >= 1 && n <= 40), 'banner product index out of range');
  assert(CATEGORY_PRODUCT_INDICES.every((n) => Number.isInteger(n) && n >= 1 && n <= 40), 'category product index out of range');

  await fsp.mkdir(OUT_ROOT, { recursive: true });
  await fsp.mkdir(path.join(READY_DIR, 'images', 'products'), { recursive: true });
  await fsp.mkdir(path.join(READY_DIR, 'images', 'categories'), { recursive: true });
  await fsp.mkdir(path.join(READY_DIR, 'banners', 'nhip-daily'), { recursive: true });

  // Copy LICENSE and all 40 product images byte-for-byte.
  const licenseBytes = await fsp.readFile(sourceLicensePath);
  assert(licenseBytes.toString('utf8').includes('MIT License'), 'upstream LICENSE is not MIT');
  await fsp.writeFile(path.join(READY_DIR, 'LICENSE'), licenseBytes);
  for (const product of original.products) {
    const source = originalProductImages.get(product.slug);
    const dest = path.join(READY_DIR, source.relative);
    await fsp.copyFile(path.join(SOURCE_READY, source.relative), dest);
    assert(sha256File(dest) === source.sha256, `copied product image hash mismatch: ${source.relative}`);
  }

  // Curate 20 category images in existing category order.
  const categoryCuration = [];
  for (let i = 0; i < original.categories.length; i += 1) {
    const category = original.categories[i];
    const productIndex = CATEGORY_PRODUCT_INDICES[i];
    const product = original.products[productIndex - 1];
    const image = originalProductImages.get(product.slug);
    const categoryRelative = category.image;
    assert(/^images\/categories\/[a-z0-9-]+\.webp$/.test(categoryRelative), `unexpected category image path ${categoryRelative}`);
    const dest = path.join(READY_DIR, categoryRelative);
    await fsp.copyFile(path.join(SOURCE_READY, image.relative), dest);
    const copied = await fsp.readFile(dest);
    assert(isWebpBytes(copied), `category image is not WebP: ${categoryRelative}`);
    assert(sha256(copied) === image.sha256, `category copy hash mismatch: ${category.slug}`);
    categoryCuration.push({
      order: i + 1,
      categorySlug: category.slug,
      productIndex1Based: productIndex,
      productSlug: product.slug,
      relative: categoryRelative,
      sha256: image.sha256,
      width: image.width,
      height: image.height,
    });
  }

  // Banners: full original product portraits, byte-for-byte WebP copies, no text/crop.
  const bannerRelativePaths = [];
  const bannerCuration = [];
  for (let i = 0; i < BANNER_ROLES.length; i += 1) {
    const role = BANNER_ROLES[i];
    const productIndex = BANNER_PRODUCT_INDICES[i];
    const product = original.products[productIndex - 1];
    const image = originalProductImages.get(product.slug);
    assert(image.height > image.width, `banner source is not a portrait: #${productIndex} ${image.width}x${image.height}`);
    const relative = `banners/nhip-daily/${role}.webp`;
    const dest = path.join(READY_DIR, relative);
    await fsp.copyFile(path.join(SOURCE_READY, image.relative), dest);
    const copied = await fsp.readFile(dest);
    assert(isWebpBytes(copied), `banner is not WebP: ${relative}`);
    assert(sha256(copied) === image.sha256, `banner copy hash mismatch: ${role}`);
    bannerRelativePaths.push(relative);
    bannerCuration.push({
      role,
      productIndex1Based: productIndex,
      productSlug: product.slug,
      relative,
      sha256: image.sha256,
      width: image.width,
      height: image.height,
    });
  }

  // Build cleaned catalog without old public URLs/upload metadata.
  const catalog = clone(original);
  delete catalog.meta.uploadPrefix;
  delete catalog.meta.publicBaseUrl;
  delete catalog.meta.catalogPublicUrl;
  delete catalog.license.publicUrl;
  catalog.meta.name = 'DATN NHỊP Daily Livostyle 40 fashion catalog';
  catalog.meta.channel = 'nhip-daily';
  catalog.meta.imagePolicy = 'All catalog image URLs are relative WebP paths pending upload finalization; imageUrl placeholders are empty until the uploader sets the new R2 base.';
  catalog.meta.categoryImagePolicy = '20 category images follow existing categories order and use these 1-based product photos: ' + CATEGORY_PRODUCT_INDICES.join(',') + '. Photos are copied whole to preserve garment focus.';
  catalog.meta.bannerPolicy = 'Banners only for nhip-daily; roles hero,promo1,promo2,look1,look2,look3 use full original portrait product photos #' + BANNER_PRODUCT_INDICES.join(',') + ' with no text, crop, or overlay.';
  catalog.meta.categoryProductIndices1Based = CATEGORY_PRODUCT_INDICES;
  catalog.meta.bannerProductIndices1Based = BANNER_PRODUCT_INDICES;
  catalog.banners = { 'nhip-daily': bannerRelativePaths };
  for (const category of catalog.categories) {
    category.imageUrl = '';
  }
  for (const product of catalog.products) {
    product.imageUrl = '';
    for (const variant of product.variants) {
      variant.imageUrl = '';
    }
  }

  assert(Object.keys(catalog.banners).length === 1 && Array.isArray(catalog.banners['nhip-daily']), 'banners must contain only nhip-daily array');
  assert(JSON.stringify(catalog.banners['nhip-daily']) === JSON.stringify(BANNER_ROLES.map((r) => `banners/nhip-daily/${r}.webp`)), 'banner paths/order mismatch');
  assert(catalog.meta.uploadPrefix === undefined && catalog.meta.publicBaseUrl === undefined && catalog.meta.catalogPublicUrl === undefined, 'old upload meta not removed');
  assert(catalog.license.publicUrl === undefined, 'old license publicUrl not removed');

  // Validate product parity with livo40 (SKUs/prices/images/options/source preserved).
  for (let i = 0; i < original.products.length; i += 1) {
    const before = original.products[i];
    const after = catalog.products[i];
    assert(after.slug === before.slug && after.name === before.name && after.category === before.category, `product identity changed #${i + 1}`);
    assert(after.image === before.image, `product image path changed #${i + 1}`);
    assert(after.imageUrl === '', `product imageUrl not empty #${i + 1}`);
    assert(after.gallery.length === before.gallery.length, `gallery changed #${i + 1}`);
    assert(JSON.stringify(after.source) === JSON.stringify(before.source), `source metadata changed #${i + 1}`);
    assert(after.variants.length === before.variants.length, `variant count changed #${i + 1}`);
    for (let j = 0; j < before.variants.length; j += 1) {
      const vb = before.variants[j];
      const va = after.variants[j];
      assert(va.sku === vb.sku && va.price === vb.price && va.compareAtPrice === vb.compareAtPrice, `variant price/SKU changed ${vb.sku}`);
      assert(va.image === vb.image && va.imageUrl === '', `variant image placeholder mismatch ${vb.sku}`);
      assert(JSON.stringify(va.options) === JSON.stringify(vb.options) && va.sourcePriceUsd === vb.sourcePriceUsd, `variant source changed ${vb.sku}`);
      assert(va.hex === vb.hex && va.stock === vb.stock, `variant hex/stock changed ${vb.sku}`);
    }
    const productImage = originalProductImages.get(after.slug);
    assert(sha256File(path.join(READY_DIR, after.image)) === productImage.sha256, `product image bytes changed #${i + 1}`);
  }
  // Category order/slugs preserved and curated image equals selected product image bytes.
  for (let i = 0; i < original.categories.length; i += 1) {
    assert(catalog.categories[i].slug === original.categories[i].slug, `category order changed at ${i + 1}`);
    assert(catalog.categories[i].parent === original.categories[i].parent, `category parent changed at ${i + 1}`);
    assert(catalog.categories[i].image === original.categories[i].image, `category image path changed at ${i + 1}`);
    assert(catalog.categories[i].imageUrl === '', `category imageUrl not empty at ${i + 1}`);
    const selectedProduct = catalog.products[CATEGORY_PRODUCT_INDICES[i] - 1];
    const expected = originalProductImages.get(selectedProduct.slug).sha256;
    assert(sha256File(path.join(READY_DIR, catalog.categories[i].image)) === expected, `category image curation mismatch ${catalog.categories[i].slug}`);
  }
  // No stale old R2/upload URLs anywhere in catalog or ready tree.
  const catalogText = JSON.stringify(catalog);
  assert(!catalogText.includes(OLD_PUBLIC_HOST), 'stale old R2 host in catalog');
  assert(!catalogText.includes(OLD_PREFIX), 'stale old livo40 prefix in catalog');
  assert(!catalogText.includes('catalogs/livo40'), 'stale livo40 catalog path in catalog');
  assert(!catalogText.includes('catalogs/nhip40'), 'unexpected nhip40 upload prefix before upload');
  assert(!catalogText.includes('__BASE__'), 'unexpected placeholder in catalog before upload');
  assert(sha256(licenseBytes) === original.license.sha256, 'license hash differs from source catalog metadata');
  assert(catalog.license.sha256 === sha256(licenseBytes), 'license metadata hash mismatch');

  const readyRelativeFiles = [];
  async function walk(dir, base) {
    const entries = await fsp.readdir(dir, { withFileTypes: true });
    for (const entry of entries) {
      const abs = path.join(dir, entry.name);
      const rel = path.posix.join(base, entry.name);
      if (entry.isDirectory()) await walk(abs, rel);
      else readyRelativeFiles.push(rel);
    }
  }
  await walk(READY_DIR, '');
  readyRelativeFiles.sort();
  const allowed = (rel) => rel === 'LICENSE' || rel === 'catalog.json'
    || /^images\/products\/[a-z0-9-]+\.webp$/.test(rel)
    || /^images\/categories\/[a-z0-9-]+\.webp$/.test(rel)
    || /^banners\/nhip-daily\/(?:hero|promo1|promo2|look1|look2|look3)\.webp$/.test(rel);
  for (const rel of readyRelativeFiles) assert(allowed(rel), `unexpected ready file: ${rel}`);
  assert(readyRelativeFiles.length === 67, `expected 67 ready files before catalog write, got ${readyRelativeFiles.length}`);

  const report = {
    ok: true,
    generatedAt: new Date().toISOString(),
    sourceReady: SOURCE_READY,
    readyDir: READY_DIR,
    channel: 'nhip-daily',
    products: 40,
    variants: originalVariantCount,
    categories: 20,
    banners: bannerRelativePaths,
    readyFilesBeforeStorefront: readyRelativeFiles.length,
    categoryCuration,
    bannerCuration,
    licenseSha256: sha256(licenseBytes),
    staleUrlCheck: { oldHostAbsent: true, oldPrefixAbsent: true },
  };
  await writeJsonAtomic(REPORT_PATH, report);
  // Write catalog last locally.
  await writeJsonAtomic(path.join(READY_DIR, 'catalog.json'), catalog);

  console.log(JSON.stringify({
    ok: true,
    readyDir: READY_DIR,
    products: 40,
    variants: originalVariantCount,
    categories: 20,
    banners: bannerRelativePaths.length,
    readyFiles: readyRelativeFiles.length + 1,
    licenseSha256: sha256(licenseBytes),
    report: REPORT_PATH,
  }, null, 2));
}

main().catch((error) => {
  console.error(`NHIP BUILD FAILED: ${error.message}`);
  process.exit(1);
});

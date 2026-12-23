#!/usr/bin/env node
import crypto from 'node:crypto';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BACKEND_DIR, CHILD_CATEGORIES } from '../fashion/lib/constants.mjs';

const DEFAULT_BASE_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'uniqlo-vn');
const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const SKU_RE = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;
const HEX_RE = /^#[0-9A-F]{6}$/;
const EXPECTED_PRODUCTS = 75;
const EXPECTED_PER_CHILD = 5;
const CHILD_SLUGS = new Set(CHILD_CATEGORIES.map((child) => child.slug));
const CHILD_NAME_BY_SLUG = new Map(CHILD_CATEGORIES.map((child) => [child.slug, child.name]));

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

function toPosix(value) {
  return String(value).split(path.sep).join('/').replace(/\\/g, '/');
}

function isPathInside(rootDir, candidatePath) {
  const relative = path.relative(path.resolve(rootDir), path.resolve(candidatePath));
  return relative === '' || (!relative.startsWith('..') && !path.isAbsolute(relative));
}

function displayPath(targetPath) {
  const absolute = path.resolve(targetPath);
  if (isPathInside(BACKEND_DIR, absolute)) {
    const relative = toPosix(path.relative(BACKEND_DIR, absolute));
    return relative ? `backend/${relative}` : 'backend';
  }
  return absolute;
}

async function ensureDir(dirPath) {
  await fsp.mkdir(dirPath, { recursive: true });
}

async function writeFileAtomic(filePath, data) {
  await ensureDir(path.dirname(filePath));
  const tmpPath = `${filePath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  try {
    await fsp.writeFile(tmpPath, data);
    await fsp.rename(tmpPath, filePath);
  } catch (error) {
    await fsp.rm(tmpPath, { force: true }).catch(() => {});
    throw error;
  }
}

async function writeJsonAtomic(filePath, value) {
  await writeFileAtomic(filePath, `${JSON.stringify(value, null, 2)}\n`);
}

async function readJsonFile(filePath, label) {
  let text;
  try {
    text = await fsp.readFile(filePath, 'utf8');
  } catch (error) {
    throw new Error(`Cannot read ${label} at ${displayPath(filePath)}: ${error.message}`);
  }
  try {
    return { value: JSON.parse(text), text };
  } catch (error) {
    throw new Error(`${label} at ${displayPath(filePath)} is not valid JSON: ${error.message}`);
  }
}

function resolvePaths(baseDir) {
  const root = path.resolve(baseDir);
  const readyDir = path.join(root, 'ready');
  return {
    baseDir: root,
    selectionPath: path.join(root, 'selection.json'),
    itemsDir: path.join(root, 'items'),
    manifestPath: path.join(root, 'cache', 'media', 'manifest.json'),
    readyDir,
    catalogPath: path.join(readyDir, 'catalog.json'),
    reportPath: path.join(readyDir, 'enrich-report.json'),
  };
}

function maybeStripProductSlug(label, slug) {
  const suffix = ` · ${slug}`;
  if (typeof label === 'string' && label.endsWith(suffix)) {
    return label.slice(0, -suffix.length).trim();
  }
  return label;
}

function sourceColorLabel(sourceVariant, slug) {
  const labelVi = typeof sourceVariant.colorLabelVi === 'string' ? sourceVariant.colorLabelVi.trim() : '';
  const displayCode = String(sourceVariant.colorDisplayCode ?? '').trim();
  if (labelVi && displayCode) {
    return maybeStripProductSlug(`${labelVi} (${displayCode})`, slug);
  }
  const fallback = typeof sourceVariant.color === 'string' ? sourceVariant.color.trim() : '';
  return maybeStripProductSlug(fallback, slug);
}

function sanitizeMaterial(value) {
  return String(value ?? '')
    .replace(/<br\s*\/?>/gi, '; ')
    .replace(/<[^>]*>/g, ' ')
    .replace(/\u00a0/g, ' ')
    .replace(/\s*\/\s*/g, ' / ')
    .replace(/\s+/g, ' ')
    .replace(/;\s*;/g, ';')
    .replace(/[\s;,]+$/g, '')
    .trim();
}

function orderedSizeLabels(item, variants) {
  const present = new Set();
  for (const variant of variants) {
    if (typeof variant.size === 'string' && variant.size.trim() !== '') {
      present.add(variant.size.trim());
    }
  }
  const ordered = [];
  for (const sourceSize of Array.isArray(item.sourceSizes) ? item.sourceSizes : []) {
    const name = typeof sourceSize?.name === 'string' ? sourceSize.name.trim() : '';
    if (name && present.has(name) && !ordered.includes(name)) {
      ordered.push(name);
    }
  }
  for (const variant of variants) {
    const size = typeof variant.size === 'string' ? variant.size.trim() : '';
    if (size && present.has(size) && !ordered.includes(size)) {
      ordered.push(size);
    }
  }
  return ordered;
}

function buildGeneratedDescription({ product, item, categoryName, slug }) {
  const name = item.name.trim();
  const materialText = sanitizeMaterial(item.material);
  const colorLabels = [];
  const seenColors = new Set();
  for (const variant of product.variants) {
    const label = typeof variant.colorLabel === 'string' ? variant.colorLabel.trim() : '';
    if (label && !seenColors.has(label)) {
      seenColors.add(label);
      colorLabels.push(label);
    }
  }
  const sizes = orderedSizeLabels(item, product.variants);
  const sizeRange = sizes.length > 1 ? `${sizes[0]}–${sizes[sizes.length - 1]}` : (sizes[0] || '');
  const resolvedCategory = categoryName || CHILD_NAME_BY_SLUG.get(item.category) || item.category;
  const parts = [`${resolvedCategory}: ${name}.`];
  if (materialText) {
    parts.push(`Chất liệu theo nguồn: ${materialText}${/[.!?)]$/.test(materialText) ? '' : '.'}`);
  }
  if (colorLabels.length > 0 && sizes.length > 0) {
    parts.push(
      `Dữ liệu nguồn có ${colorLabels.length} màu và ${sizes.length} kích cỡ${sizeRange ? ` (${sizeRange})` : ''}.`,
    );
  }
  return {
    description: parts.join(' '),
    provenance: {
      categoryName: resolvedCategory,
      material: materialText,
      colorCount: colorLabels.length,
      sizeCount: sizes.length,
      sizeRange,
      sourceFields: [
        'item.material',
        'item.variants[].colorLabelVi',
        'item.variants[].colorDisplayCode',
        'item.variants[].size',
        'item.sourceSizes[].name',
      ],
      sourceSlug: slug,
    },
  };
}

function isSubPhotoUrl(rawUrl) {
  try {
    return /\/sub\//i.test(new URL(rawUrl).pathname);
  } catch {
    return false;
  }
}

function normalizeReadyRelative(value, readyDir) {
  if (typeof value !== 'string') return null;
  const normalized = toPosix(value.trim());
  if (normalized === '') return null;
  if (normalized.startsWith('/') || /^[A-Za-z]:/.test(normalized)) return null;
  const segments = normalized.split('/');
  if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) return null;
  if (!normalized.toLowerCase().endsWith('.webp')) return null;
  const absolute = path.resolve(readyDir, ...segments);
  if (!isPathInside(readyDir, absolute)) return null;
  return normalized;
}

function buildProductGallery({ manifestProduct, slug, readyDir, errors, warnings }) {
  const result = {
    paths: [],
    secondaryEntries: 0,
    skipped: 0,
    duplicatesRemoved: 0,
  };
  if (!isPlainObject(manifestProduct)) {
    return result;
  }
  if (!Array.isArray(manifestProduct.gallery)) {
    warnings.push(`Manifest product ${slug} has no gallery array; gallery left empty.`);
    return result;
  }
  const colorUrls = new Set();
  for (const color of Array.isArray(manifestProduct.colors) ? manifestProduct.colors : []) {
    if (color && typeof color.imageUrl === 'string' && color.imageUrl !== '') {
      colorUrls.add(color.imageUrl);
    }
  }
  const seenShas = new Set();
  for (const entry of manifestProduct.gallery) {
    if (!isPlainObject(entry)) {
      result.skipped += 1;
      continue;
    }
    const url = typeof entry.url === 'string' ? entry.url : '';
    if (!isSubPhotoUrl(url)) {
      continue;
    }
    result.secondaryEntries += 1;
    if (colorUrls.has(url)) {
      continue;
    }
    if (entry.status !== 'ok') {
      result.skipped += 1;
      continue;
    }
    const sha = typeof entry.sourceSha256 === 'string' ? entry.sourceSha256.trim() : '';
    if (!sha) {
      result.skipped += 1;
      warnings.push(`Manifest product ${slug} has a /sub/ gallery entry without sourceSha256: ${url}`);
      continue;
    }
    if (seenShas.has(sha)) {
      result.duplicatesRemoved += 1;
      continue;
    }
    const relative = normalizeReadyRelative(entry.webpRelative, readyDir);
    if (!relative) {
      result.skipped += 1;
      errors.push(
        `Manifest product ${slug} has an unsafe or non-WebP gallery path: ${String(entry.webpRelative)}`,
      );
      continue;
    }
    seenShas.add(sha);
    result.paths.push(relative);
  }
  return result;
}

function catalogColorMatchesSource(catalogColor, sourceColor) {
  return catalogColor === sourceColor || catalogColor.startsWith(`${sourceColor} · `);
}

async function loadSelection(paths, errors) {
  let parsed;
  try {
    parsed = await readJsonFile(paths.selectionPath, 'selection.json');
  } catch (error) {
    errors.push(error.message);
    return null;
  }
  const raw = parsed.value;
  if (!Array.isArray(raw) || raw.length === 0) {
    errors.push('selection.json must be a non-empty JSON array.');
    return null;
  }
  const rows = [];
  const seen = new Set();
  const perChild = new Map(CHILD_CATEGORIES.map((child) => [child.slug, 0]));
  raw.forEach((row, index) => {
    const label = `selection[${index}]`;
    if (!isPlainObject(row)) {
      errors.push(`${label} must be an object.`);
      return;
    }
    const slug = typeof row.slug === 'string' ? row.slug.trim() : '';
    const name = typeof row.name === 'string' ? row.name.trim() : '';
    const category = typeof row.category === 'string' ? row.category.trim() : '';
    const url = typeof row.url === 'string' ? row.url.trim() : '';
    if (!SLUG_RE.test(slug)) {
      errors.push(`${label}.slug is not a lowercase ASCII slug: ${String(row.slug)}`);
    } else if (seen.has(slug)) {
      errors.push(`${label} reuses product slug "${slug}".`);
    } else {
      seen.add(slug);
    }
    if (!name) errors.push(`${label}.name must be a non-empty string.`);
    if (!CHILD_SLUGS.has(category)) {
      errors.push(`${label}.category is not an exact child category slug: ${String(row.category)}`);
    } else {
      perChild.set(category, (perChild.get(category) || 0) + 1);
    }
    if (!url) errors.push(`${label}.url must be a non-empty string.`);
    if (SLUG_RE.test(slug) && name && CHILD_SLUGS.has(category) && url) {
      rows.push({ slug, name, category, url });
    }
  });
  if (raw.length !== EXPECTED_PRODUCTS) {
    errors.push(`selection.json must contain exactly ${EXPECTED_PRODUCTS} rows, got ${raw.length}.`);
  }
  for (const [childSlug, count] of perChild) {
    if (count !== EXPECTED_PER_CHILD) {
      errors.push(`selection.json category "${childSlug}" must have exactly ${EXPECTED_PER_CHILD} products, got ${count}.`);
    }
  }
  return rows;
}

async function loadItems(paths, selectionRows, errors) {
  const items = new Map();
  const modelIds = new Map();
  const skuOwners = new Map();
  for (const row of selectionRows) {
    const itemPath = path.join(paths.itemsDir, `${row.slug}.json`);
    const label = `items/${row.slug}.json`;
    let parsed;
    try {
      parsed = await readJsonFile(itemPath, label);
    } catch (error) {
      errors.push(error.message);
      continue;
    }
    const item = parsed.value;
    if (!isPlainObject(item)) {
      errors.push(`${label} must be a JSON object.`);
      continue;
    }
    if (typeof item.slug !== 'string' || item.slug.trim() !== row.slug) {
      errors.push(`${label}.slug must match selection slug "${row.slug}".`);
      continue;
    }
    if (typeof item.category !== 'string' || item.category.trim() !== row.category) {
      errors.push(`${label}.category "${String(item.category)}" must match selection category "${row.category}".`);
    }
    if (typeof item.name !== 'string' || item.name.trim() === '') {
      errors.push(`${label}.name must be a non-empty string.`);
    }
    if (typeof item.description !== 'string') {
      errors.push(`${label}.description must be a string.`);
    }
    if (typeof item.material !== 'string') {
      errors.push(`${label}.material must be a string.`);
    }
    const sourceId = typeof item.sourceId === 'string' ? item.sourceId.trim() : '';
    if (!sourceId) {
      errors.push(`${label}.sourceId must be a non-empty model ID.`);
    } else if (modelIds.has(sourceId)) {
      errors.push(`${label}.sourceId "${sourceId}" duplicates model ID from items/${modelIds.get(sourceId)}.json.`);
    } else {
      modelIds.set(sourceId, row.slug);
    }
    if (!Array.isArray(item.variants) || item.variants.length === 0) {
      errors.push(`${label}.variants must be a non-empty array.`);
      continue;
    }
    const localSkus = new Set();
    item.variants.forEach((variant, index) => {
      const variantLabel = `${label}.variants[${index}]`;
      if (!isPlainObject(variant)) {
        errors.push(`${variantLabel} must be an object.`);
        return;
      }
      const sku = typeof variant.sku === 'string' ? variant.sku.trim() : '';
      if (!SKU_RE.test(sku)) {
        errors.push(`${variantLabel}.sku is invalid: ${String(variant.sku)}`);
      } else if (localSkus.has(sku)) {
        errors.push(`${variantLabel}.sku is duplicated inside the item: ${sku}`);
      } else if (skuOwners.has(sku)) {
        errors.push(`${variantLabel}.sku duplicates SKU from items/${skuOwners.get(sku)}.json: ${sku}`);
      } else {
        localSkus.add(sku);
        skuOwners.set(sku, row.slug);
      }
      if (typeof variant.color !== 'string' || variant.color.trim() === '') {
        errors.push(`${variantLabel}.color must be a non-empty string.`);
      }
      if (typeof variant.hex !== 'string' || !HEX_RE.test(variant.hex)) {
        errors.push(`${variantLabel}.hex must be uppercase #RRGGBB: ${String(variant.hex)}`);
      }
      if (typeof variant.size !== 'string' || variant.size.trim() === '') {
        errors.push(`${variantLabel}.size must be a non-empty string.`);
      }
      if (!Number.isInteger(variant.price) || variant.price <= 0) {
        errors.push(`${variantLabel}.price must be a positive integer VND.`);
      }
      if (!Number.isInteger(variant.stock) || variant.stock < 0) {
        errors.push(`${variantLabel}.stock must be a non-negative integer.`);
      }
      if (!Number.isInteger(variant.basePrice) || variant.basePrice <= 0) {
        errors.push(`${variantLabel}.basePrice must be a positive integer VND.`);
      }
    });
    items.set(row.slug, item);
  }
  return { items, modelIds };
}

async function loadManifest(paths, selectionRows, errors) {
  let parsed;
  try {
    parsed = await readJsonFile(paths.manifestPath, 'cache/media/manifest.json');
  } catch (error) {
    errors.push(`${error.message} Run "node tools/uniqlo/media.mjs all" from backend/ first.`);
    return null;
  }
  const manifest = parsed.value;
  if (!isPlainObject(manifest) || !isPlainObject(manifest.products)) {
    errors.push('cache/media/manifest.json must contain a products object.');
    return null;
  }
  const pending = Array.isArray(manifest.pendingItems) ? manifest.pendingItems : [];
  const itemErrors = Array.isArray(manifest.itemErrors) ? manifest.itemErrors : [];
  if (manifest.complete === false || pending.length > 0 || itemErrors.length > 0) {
    errors.push(
      `Media manifest is incomplete (complete=${String(manifest.complete)}, pending=${pending.length}, itemErrors=${itemErrors.length}); finish media.mjs all before enriching.`,
    );
  }
  for (const row of selectionRows) {
    if (!isPlainObject(manifest.products[row.slug])) {
      errors.push(`Media manifest is missing product "${row.slug}".`);
    }
  }
  return manifest;
}

async function loadCatalog(paths, errors) {
  let parsed;
  try {
    parsed = await readJsonFile(paths.catalogPath, 'ready/catalog.json');
  } catch (error) {
    errors.push(`${error.message} Run "node tools/uniqlo/media.mjs all" from backend/ first.`);
    return null;
  }
  const catalog = parsed.value;
  if (!isPlainObject(catalog)) {
    errors.push('ready/catalog.json must be a JSON object.');
    return null;
  }
  if (!Array.isArray(catalog.categories)) {
    errors.push('ready/catalog.json.categories must be an array.');
  }
  if (!Array.isArray(catalog.products)) {
    errors.push('ready/catalog.json.products must be an array.');
    return null;
  }
  if (!isPlainObject(catalog.banners)) {
    errors.push('ready/catalog.json.banners must be an object.');
  }
  if (catalog.products.length !== EXPECTED_PRODUCTS) {
    errors.push(`ready/catalog.json must contain exactly ${EXPECTED_PRODUCTS} products, got ${catalog.products.length}.`);
  }
  return { catalog, text: parsed.text };
}

function enrichCatalog({ catalog, selectionRows, items, manifest, paths, errors, warnings }) {
  const stats = {
    selectionRows: selectionRows.length,
    items: items.size,
    catalogProducts: Array.isArray(catalog.products) ? catalog.products.length : 0,
    catalogVariants: 0,
    uniqueSkus: 0,
    uniqueModelIds: 0,
    perChild: Object.fromEntries(CHILD_CATEGORIES.map((child) => [child.slug, 0])),
    gallery: {
      productsWithGallery: 0,
      productsWithoutGallery: 0,
      totalPaths: 0,
      secondaryEntries: 0,
      skippedEntries: 0,
      duplicatesRemoved: 0,
      byProduct: {},
    },
    compareAtPriceVariants: 0,
    colorLabelVariants: 0,
    descriptionsFilled: [],
  };

  const categoryNameBySlug = new Map();
  for (const category of Array.isArray(catalog.categories) ? catalog.categories : []) {
    if (isPlainObject(category) && typeof category.slug === 'string' && typeof category.name === 'string') {
      categoryNameBySlug.set(category.slug, category.name);
    }
  }

  const selectionSlugs = new Set(selectionRows.map((row) => row.slug));
  const catalogSlugs = new Set();
  const globalSkus = new Map();

  for (let productIndex = 0; productIndex < catalog.products.length; productIndex += 1) {
    const product = catalog.products[productIndex];
    const productLabel = `catalog.products[${productIndex}]`;
    if (!isPlainObject(product)) {
      errors.push(`${productLabel} must be an object.`);
      continue;
    }
    const slug = typeof product.slug === 'string' ? product.slug.trim() : '';
    if (!SLUG_RE.test(slug)) {
      errors.push(`${productLabel}.slug is not a lowercase ASCII slug: ${String(product.slug)}`);
      continue;
    }
    if (catalogSlugs.has(slug)) {
      errors.push(`${productLabel} reuses product slug "${slug}".`);
    }
    catalogSlugs.add(slug);
    if (!selectionSlugs.has(slug)) {
      errors.push(`${productLabel} slug "${slug}" is not present in selection.json.`);
    }
    const item = items.get(slug);
    if (!item) {
      errors.push(`${productLabel} has no loaded items/${slug}.json contract.`);
      continue;
    }
    if (typeof product.name !== 'string' || product.name.trim() === '') {
      errors.push(`${productLabel}.name must be a non-empty string.`);
    } else if (product.name.trim() !== item.name.trim()) {
      errors.push(`${productLabel}.name does not match items/${slug}.json.`);
    }
    if (typeof product.category !== 'string' || !CHILD_SLUGS.has(product.category)) {
      errors.push(`${productLabel}.category is not an exact child category slug: ${String(product.category)}`);
    } else {
      if (product.category !== item.category) {
        errors.push(`${productLabel}.category does not match items/${slug}.json.`);
      }
      stats.perChild[product.category] = (stats.perChild[product.category] || 0) + 1;
    }
    if (typeof product.description !== 'string') {
      errors.push(`${productLabel}.description must be a string.`);
    } else if (item.description.trim() !== '' && product.description !== item.description) {
      errors.push(`${productLabel}.description does not match items/${slug}.json.`);
    }
    if (typeof product.material !== 'string') {
      errors.push(`${productLabel}.material must be a string.`);
    } else if (product.material !== item.material) {
      errors.push(`${productLabel}.material does not match items/${slug}.json.`);
    }
    if (!Array.isArray(product.variants) || product.variants.length === 0) {
      errors.push(`${productLabel}.variants must be a non-empty array.`);
      continue;
    }

    const gallery = buildProductGallery({
      manifestProduct: manifest.products[slug],
      slug,
      readyDir: paths.readyDir,
      errors,
      warnings,
    });
    product.gallery = gallery.paths;
    stats.gallery.totalPaths += gallery.paths.length;
    stats.gallery.secondaryEntries += gallery.secondaryEntries;
    stats.gallery.skippedEntries += gallery.skipped;
    stats.gallery.duplicatesRemoved += gallery.duplicatesRemoved;
    stats.gallery.byProduct[slug] = gallery.paths.length;
    if (gallery.paths.length > 0) {
      stats.gallery.productsWithGallery += 1;
    } else {
      stats.gallery.productsWithoutGallery += 1;
    }

    const sourceBySku = new Map();
    for (const sourceVariant of item.variants) {
      if (isPlainObject(sourceVariant) && typeof sourceVariant.sku === 'string') {
        const sku = sourceVariant.sku.trim();
        if (sku && !sourceBySku.has(sku)) sourceBySku.set(sku, sourceVariant);
      }
    }
    const productSkus = new Set();
    const colorHexByLabel = new Map();

    for (let variantIndex = 0; variantIndex < product.variants.length; variantIndex += 1) {
      const variant = product.variants[variantIndex];
      const variantLabel = `${productLabel}.variants[${variantIndex}]`;
      if (!isPlainObject(variant)) {
        errors.push(`${variantLabel} must be an object.`);
        continue;
      }
      stats.catalogVariants += 1;
      const sku = typeof variant.sku === 'string' ? variant.sku.trim() : '';
      if (!SKU_RE.test(sku)) {
        errors.push(`${variantLabel}.sku is invalid: ${String(variant.sku)}`);
      } else if (productSkus.has(sku)) {
        errors.push(`${variantLabel}.sku is duplicated inside product "${slug}": ${sku}`);
      } else if (globalSkus.has(sku)) {
        errors.push(`${variantLabel}.sku duplicates product "${globalSkus.get(sku)}": ${sku}`);
      } else {
        productSkus.add(sku);
        globalSkus.set(sku, slug);
      }
      if (typeof variant.color !== 'string' || variant.color.trim() === '') {
        errors.push(`${variantLabel}.color must be a non-empty string.`);
      }
      if (typeof variant.hex !== 'string' || !HEX_RE.test(variant.hex)) {
        errors.push(`${variantLabel}.hex must be uppercase #RRGGBB: ${String(variant.hex)}`);
      }
      if (typeof variant.size !== 'string' || variant.size.trim() === '') {
        errors.push(`${variantLabel}.size must be a non-empty string.`);
      }
      if (!Number.isInteger(variant.price) || variant.price <= 0) {
        errors.push(`${variantLabel}.price must be a positive integer VND.`);
      }
      if (!Number.isInteger(variant.stock) || variant.stock < 0) {
        errors.push(`${variantLabel}.stock must be a non-negative integer.`);
      }
      if (variant.image !== undefined) {
        const normalizedImage = normalizeReadyRelative(variant.image, paths.readyDir);
        if (!normalizedImage) {
          errors.push(`${variantLabel}.image must be a ready-relative .webp path: ${String(variant.image)}`);
        }
      }
      const sourceVariant = sku ? sourceBySku.get(sku) : null;
      if (!sourceVariant) {
        if (sku) {
          errors.push(`${variantLabel}.sku has no matching variant in items/${slug}.json: ${sku}`);
        }
        continue;
      }
      if (variant.size !== sourceVariant.size) {
        errors.push(`${variantLabel}.size "${variant.size}" does not match source "${sourceVariant.size}".`);
      }
      if (variant.price !== sourceVariant.price) {
        errors.push(`${variantLabel}.price ${variant.price} does not match source ${sourceVariant.price}.`);
      }
      if (variant.stock !== sourceVariant.stock) {
        errors.push(`${variantLabel}.stock ${variant.stock} does not match source ${sourceVariant.stock}.`);
      }
      if (variant.hex !== sourceVariant.hex) {
        errors.push(`${variantLabel}.hex ${variant.hex} does not match source ${sourceVariant.hex}.`);
      }
      const sourceColor = typeof sourceVariant.color === 'string' ? sourceVariant.color.trim() : '';
      if (sourceColor && typeof variant.color === 'string' && !catalogColorMatchesSource(variant.color, sourceColor)) {
        errors.push(
          `${variantLabel}.color "${variant.color}" does not match source color "${sourceColor}" (only a " · <slug>" suffix is allowed).`,
        );
      }
      const compareAtPrice = Number.isInteger(sourceVariant.basePrice)
        && Number.isInteger(sourceVariant.price)
        && sourceVariant.basePrice > sourceVariant.price
        ? sourceVariant.basePrice
        : null;
      variant.compareAtPrice = compareAtPrice;
      if (compareAtPrice !== null) stats.compareAtPriceVariants += 1;
      const colorLabel = sourceColorLabel(sourceVariant, slug);
      if (!colorLabel) {
        errors.push(`${variantLabel} has no usable source color label.`);
      } else {
        variant.colorLabel = colorLabel;
        stats.colorLabelVariants += 1;
        const previousHex = colorHexByLabel.get(colorLabel);
        if (previousHex && previousHex !== variant.hex) {
          errors.push(
            `${variantLabel}.colorLabel "${colorLabel}" maps to conflicting hex values ${previousHex} and ${variant.hex}.`,
          );
        } else {
          colorHexByLabel.set(colorLabel, variant.hex);
        }
      }
    }

    for (const sourceSku of sourceBySku.keys()) {
      if (!productSkus.has(sourceSku)) {
        errors.push(`catalog product "${slug}" is missing source SKU ${sourceSku}.`);
      }
    }

    if (item.description.trim() === '') {
      const generated = buildGeneratedDescription({
        product,
        item,
        categoryName: categoryNameBySlug.get(item.category),
        slug,
      });
      product.description = generated.description;
      stats.descriptionsFilled.push({
        slug,
        name: product.name,
        description: generated.description,
        provenance: generated.provenance,
      });
    }
  }

  for (const row of selectionRows) {
    if (!catalogSlugs.has(row.slug)) {
      errors.push(`ready/catalog.json is missing selected product "${row.slug}".`);
    }
  }
  for (const [childSlug, count] of Object.entries(stats.perChild)) {
    if (count !== EXPECTED_PER_CHILD) {
      errors.push(`ready/catalog.json category "${childSlug}" must have exactly ${EXPECTED_PER_CHILD} products, got ${count}.`);
    }
  }
  stats.uniqueSkus = globalSkus.size;
  stats.uniqueModelIds = items.size > 0
    ? new Set([...items.values()].map((item) => item.sourceId)).size
    : 0;

  return stats;
}

function buildReport({ paths, stats, errors, warnings, catalogChanged, dryRun }) {
  return {
    tool: 'tools/uniqlo/enrich.mjs',
    generatedAt: new Date().toISOString(),
    baseDir: displayPath(paths.baseDir),
    dryRun,
    ok: errors.length === 0,
    sourceMutated: false,
    sourceNote: 'Reads selection.json, items/*.json and cache/media/manifest.json; writes only ready/catalog.json and this report.',
    inputs: {
      selection: displayPath(paths.selectionPath),
      itemsDirectory: displayPath(paths.itemsDir),
      manifest: displayPath(paths.manifestPath),
      catalog: displayPath(paths.catalogPath),
    },
    output: {
      catalogChanged,
      report: displayPath(paths.reportPath),
    },
    counts: stats,
    errors,
    warnings,
  };
}

function printUsage() {
  process.stdout.write(
    [
      'Usage: node tools/uniqlo/enrich.mjs [options]',
      '',
      'Enriches an existing storage/app/uniqlo-vn/ready/catalog.json in place, after',
      'node tools/uniqlo/media.mjs all has produced the catalog and media manifest.',
      '',
      'Options:',
      '  --base-dir <dir>   Base directory (default: backend/storage/app/uniqlo-vn)',
      '  --dry-run          Validate and compute changes without writing files',
      '  --quiet            Suppress the human-readable summary',
      '  --json             Print a JSON summary instead of human-readable lines',
      '  --help, -h         Show this help',
      '',
      'Adds:',
      '  product.gallery[]            secondary /sub/ photos, ready-relative, deduped by SHA-256',
      '  variant.compareAtPrice       source basePrice when higher than price, otherwise null',
      '  variant.colorLabel           source Vietnamese color label such as "Xám đậm (08)"',
      '  product.description          generated Vietnamese copy only when the source is blank',
      '',
      'Validates 75 products, 5 per child category, matching SKU sets, unique model IDs/SKUs,',
      'and price/stock/color/size equality against items/<slug>.json. No network access.',
      '',
    ].join('\n'),
  );
}

function parseArgs(argv) {
  const options = {
    baseDir: null,
    dryRun: false,
    quiet: false,
    json: false,
    help: false,
  };
  for (let index = 0; index < argv.length; index += 1) {
    const arg = argv[index];
    if (arg === '--help' || arg === '-h') {
      options.help = true;
    } else if (arg === '--dry-run') {
      options.dryRun = true;
    } else if (arg === '--quiet') {
      options.quiet = true;
    } else if (arg === '--json') {
      options.json = true;
    } else if (arg.startsWith('--base-dir=')) {
      options.baseDir = arg.slice('--base-dir='.length);
    } else if (arg === '--base-dir') {
      index += 1;
      if (index >= argv.length) throw new Error('--base-dir requires a value.');
      options.baseDir = argv[index];
    } else {
      throw new Error(`Unknown argument: ${arg}`);
    }
  }
  if (options.baseDir !== null && options.baseDir.trim() === '') {
    throw new Error('--base-dir must be a non-empty path.');
  }
  return options;
}

function printSummary({ paths, stats, errors, warnings, catalogChanged, dryRun }) {
  process.stdout.write('[enrich] summary\n');
  process.stdout.write(
    `  inputs: selection ${stats.selectionRows}; items ${stats.items}; catalog ${stats.catalogProducts} products; ${stats.catalogVariants} variants\n`,
  );
  process.stdout.write(
    `  integrity: ${stats.uniqueSkus} unique SKUs; ${stats.uniqueModelIds} unique model IDs; ${Object.keys(stats.perChild).length} child categories at ${EXPECTED_PER_CHILD} products each\n`,
  );
  process.stdout.write(
    `  gallery: ${stats.gallery.productsWithGallery} products with /sub/ photos; ${stats.gallery.totalPaths} paths; ${stats.gallery.productsWithoutGallery} without; ${stats.gallery.duplicatesRemoved} SHA duplicates removed; ${stats.gallery.skippedEntries} entries skipped\n`,
  );
  process.stdout.write(
    `  fields: compareAtPrice ${stats.compareAtPriceVariants} variants; colorLabel ${stats.colorLabelVariants} variants; descriptions filled ${stats.descriptionsFilled.length}\n`,
  );
  if (errors.length === 0) {
    process.stdout.write(`  validation: PASS (${warnings.length} warning${warnings.length === 1 ? '' : 's'})\n`);
  } else {
    process.stdout.write(`  validation: FAIL (${errors.length} error${errors.length === 1 ? '' : 's'}, ${warnings.length} warnings)\n`);
    for (const error of errors.slice(0, 20)) {
      process.stdout.write(`    - ${error}\n`);
    }
    if (errors.length > 20) {
      process.stdout.write(`    ... and ${errors.length - 20} more\n`);
    }
  }
  if (dryRun) {
    process.stdout.write('  dry run: no files written\n');
  } else if (errors.length === 0) {
    process.stdout.write(`  catalog: ${displayPath(paths.catalogPath)} (${catalogChanged ? 'updated' : 'unchanged'})\n`);
    process.stdout.write(`  report: ${displayPath(paths.reportPath)}\n`);
  } else {
    process.stdout.write(`  catalog: not modified\n`);
    process.stdout.write(`  report: ${displayPath(paths.reportPath)}\n`);
  }
}

async function run(options) {
  const paths = resolvePaths(options.baseDir || DEFAULT_BASE_DIR);
  const errors = [];
  const warnings = [];

  const writeFailureReport = async () => {
    if (options.dryRun) return;
    try {
      await writeJsonAtomic(
        paths.reportPath,
        buildReport({ paths, stats: null, errors, warnings, catalogChanged: false, dryRun: false }),
      );
    } catch (error) {
      warnings.push(`Could not write enrich report: ${error.message}`);
    }
  };

  const selectionRows = await loadSelection(paths, errors);
  const catalogResult = await loadCatalog(paths, errors);
  if (!selectionRows || !catalogResult) {
    await writeFailureReport();
    return { paths, errors, warnings, stats: null, catalogChanged: false };
  }
  const { catalog, text: originalText } = catalogResult;
  const manifest = await loadManifest(paths, selectionRows, errors);
  if (!manifest) {
    await writeFailureReport();
    return { paths, errors, warnings, stats: null, catalogChanged: false };
  }
  const { items } = await loadItems(paths, selectionRows, errors);
  if (errors.length > 0) {
    await writeFailureReport();
    return { paths, errors, warnings, stats: null, catalogChanged: false };
  }

  const stats = enrichCatalog({
    catalog,
    selectionRows,
    items,
    manifest,
    paths,
    errors,
    warnings,
  });

  const nextText = `${JSON.stringify(catalog, null, 2)}\n`;
  const catalogChanged = nextText !== originalText;
  if (errors.length === 0 && !options.dryRun) {
    if (catalogChanged) {
      await writeFileAtomic(paths.catalogPath, nextText);
    }
    await writeJsonAtomic(
      paths.reportPath,
      buildReport({ paths, stats, errors, warnings, catalogChanged, dryRun: false }),
    );
  } else if (errors.length > 0 && !options.dryRun) {
    await writeJsonAtomic(
      paths.reportPath,
      buildReport({ paths, stats, errors, warnings, catalogChanged: false, dryRun: false }),
    );
  }

  return { paths, errors, warnings, stats, catalogChanged };
}

async function main() {
  let options;
  try {
    options = parseArgs(process.argv.slice(2));
  } catch (error) {
    process.stderr.write(`[enrich] ${error.message}\n`);
    process.exitCode = 1;
    return;
  }
  if (options.help) {
    printUsage();
    return;
  }
  try {
    const result = await run(options);
    const stats = result.stats || {
      selectionRows: 0,
      items: 0,
      catalogProducts: 0,
      catalogVariants: 0,
      uniqueSkus: 0,
      uniqueModelIds: 0,
      perChild: {},
      gallery: {
        productsWithGallery: 0,
        productsWithoutGallery: 0,
        totalPaths: 0,
        secondaryEntries: 0,
        skippedEntries: 0,
        duplicatesRemoved: 0,
        byProduct: {},
      },
      compareAtPriceVariants: 0,
      colorLabelVariants: 0,
      descriptionsFilled: [],
    };
    const payload = {
      ok: result.errors.length === 0,
      dryRun: options.dryRun,
      catalog: displayPath(result.paths.catalogPath),
      report: displayPath(result.paths.reportPath),
      catalogChanged: result.catalogChanged,
      counts: stats,
      errors: result.errors,
      warnings: result.warnings,
    };
    if (options.json) {
      process.stdout.write(`${JSON.stringify(payload, null, 2)}\n`);
    } else if (!options.quiet) {
      printSummary({
        paths: result.paths,
        stats,
        errors: result.errors,
        warnings: result.warnings,
        catalogChanged: result.catalogChanged,
        dryRun: options.dryRun,
      });
    }
    if (result.errors.length > 0) {
      process.exitCode = 1;
    }
  } catch (error) {
    process.stderr.write(`[enrich] ${error.stack || error.message}\n`);
    process.exitCode = 1;
  }
}

const invokedPath = process.argv[1] ? path.resolve(process.argv[1]) : '';
const selfPath = path.resolve(fileURLToPath(import.meta.url));
const isMain = process.platform === 'win32'
  ? invokedPath.toLowerCase() === selfPath.toLowerCase()
  : invokedPath === selfPath;

if (isMain) {
  await main();
}

export {
  buildGeneratedDescription,
  enrichCatalog,
  normalizeReadyRelative,
  sourceColorLabel,
};

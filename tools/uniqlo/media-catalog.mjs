#!/usr/bin/env node
import fsp from 'node:fs/promises';
import path from 'node:path';
import {
  DEFAULT_BASE_DIR,
  BACKEND_ROOT,
  WEBP_SPECS,
  HEX_RE,
  resolvePaths,
  displayPath,
  loadSelectionAndItems,
  colorGroupsForItem,
  readJsonIfExists,
  readJsonOrNull,
  writeJsonAtomic,
  writeWebp,
  isWebpFile,
  isPathInside,
  resolveReadyWebpFile,
  validateCatalogLikeFashionImport,
  relativeFromBase,
  redactUrlForReport,
  nowIso,
  parseArgs,
  isMainModule,
} from './media-lib.mjs';
import {
  EXPECTED_TAXONOMY,
  PARENT_CATEGORIES,
  CHILD_CATEGORIES,
  SHOP_SLUGS,
  BANNER_ROLES,
} from '../fashion/lib/constants.mjs';
import { validateCatalogContract } from '../fashion/lib/validate.mjs';

const CATEGORY_LABEL_OVERRIDES = Object.freeze({
  'ao-thun-ngan-tay': 'Áo thun thường ngày',
  'ao-thun-dai-tay': 'Áo dài tay và giữ nhiệt',
  'so-mi-ngan-tay': 'Sơ mi và áo kiểu cách điệu',
  blouse: 'Áo kiểu và sơ mi',
  'bo-mac-nha': 'Đồ mặc nhà',
  'quan-the-thao': 'Quần jogger và thể thao',
});

export const CURATED_BANNER_PREFIXES = Object.freeze({
  'nep-studio': Object.freeze({
    promo1: 'e964b67c',
    promo2: 'da88b980',
    look1: '4d7c8aba',
    look2: '64a38497',
    look3: 'c854a144',
  }),
  'nhip-daily': Object.freeze({
    promo1: '626581b6',
    promo2: '45f6cfc2',
    look1: '2ecf050e',
    look2: '88990418',
    look3: 'cf0cdc89',
  }),
});

export const CURATED_HERO_SPEC = Object.freeze({
  width: 1600,
  height: 1200,
  aspect: '4:3',
  quality: 86,
  cropPosition: 'right',
});

export function bannerCropPosition(candidate) {
  if (!candidate) return 'attention';
  const peopleRole = candidate.role === 'model' || candidate.role === 'lookbook' || candidate.role === 'gallery';
  return peopleRole && Number(candidate.aspect) < 1 ? 'top' : 'attention';
}

export function normalizeBannerRole(kind) {
  const value = String(kind ?? '').toLowerCase();
  if (value.includes('model') || value.includes('sub')) return 'model';
  if (value.includes('look') || value.includes('styl')) return 'lookbook';
  if (value.includes('feature')) return 'feature';
  if (value.includes('chip') || value.includes('thumb')) return 'chip';
  if (value.includes('main')) return 'main';
  return 'gallery';
}

async function writeFailureReports(paths, payload) {
  await fsp.rm(paths.catalogPath, { force: true }).catch(() => {});
  await writeJsonAtomic(paths.assemblyReportPath, payload);
  await writeJsonAtomic(paths.readyReportPath, payload);
}

export async function runCatalog(options = {}) {
  const baseDir = path.resolve(options.baseDir || DEFAULT_BASE_DIR);
  const quiet = Boolean(options.quiet);
  const log = quiet ? () => {} : (message) => console.log(`[catalog] ${message}`);
  const startedAt = Date.now();
  const paths = resolvePaths(baseDir);

  const data = await loadSelectionAndItems(baseDir);
  const { selected, selectedRows, skippedRows, rows } = data;
  const manifest = await readJsonIfExists(paths.manifestPath, 'media manifest');
  if (!manifest || typeof manifest !== 'object' || !manifest.products || typeof manifest.products !== 'object') {
    throw new Error(`Media manifest is missing or invalid at ${displayPath(paths.manifestPath)}. Run media-download.mjs first.`);
  }
  const manifestPendingItems = Array.isArray(manifest.pendingItems) ? manifest.pendingItems : [];
  const manifestItemErrors = Array.isArray(manifest.itemErrors) ? manifest.itemErrors : [];
  const manifestProductCount = Object.keys(manifest.products).length;
  if (manifestPendingItems.length > 0 || manifestItemErrors.length > 0 || manifest.complete === false) {
    throw new Error(
      `Media manifest is incomplete: ${manifestPendingItems.length} pending item(s), ${manifestItemErrors.length} item error(s). Run media-download.mjs --partial until all 75 items are ready.`,
    );
  }
  if (manifestProductCount < 75) {
    throw new Error(`Media manifest contains only ${manifestProductCount} product(s); 75 are required. Run media-download.mjs --partial until all items are ready.`);
  }
  const downloadReport = await readJsonOrNull(paths.downloadReportPath);
  const errors = [];
  const missingMainImages = [];
  const sourceWarnings = [];
  const colorConflictResolutions = [];
  const products = [];
  const productSources = new Map();
  const productsByChild = new Map(CHILD_CATEGORIES.map((child) => [child.slug, []]));
  const colorHexByColor = new Map();
  const seenSkus = new Set();
  let sparseVariantProducts = 0;

  for (const { row, item } of selected) {
    const manifestProduct = manifest.products[row.slug];
    if (!manifestProduct || typeof manifestProduct !== 'object') {
      errors.push(`Product ${row.slug}: missing from media manifest.`);
      continue;
    }
    const groups = colorGroupsForItem(item);
    const manifestColors = Array.isArray(manifestProduct.colors) ? manifestProduct.colors : [];
    const manifestColorBySlug = new Map(
      manifestColors
        .filter((entry) => entry && entry.status === 'ok' && typeof entry.colorSlug === 'string')
        .map((entry) => [entry.colorSlug, entry]),
    );
    const variants = [];
    const colorSources = [];
    const combos = new Set();

    for (const group of groups) {
      const manifestColor = manifestColorBySlug.get(group.colorSlug)
        || manifestColors.find((entry) => entry && entry.color === group.color && entry.status === 'ok');
      if (!manifestColor || manifestColor.status !== 'ok' || typeof manifestColor.webpRelative !== 'string') {
        missingMainImages.push({
          product: row.slug,
          category: row.category,
          color: group.color,
          variants: group.variantCount,
          status: manifestColor ? manifestColor.status || 'missing' : 'missing-manifest-color',
        });
        continue;
      }
      let resolved;
      try {
        resolved = await resolveReadyWebpFile(
          paths.readyDir,
          manifestColor.webpRelative,
          `Product ${row.slug} / ${group.color}`,
        );
      } catch (error) {
        missingMainImages.push({
          product: row.slug,
          category: row.category,
          color: group.color,
          variants: group.variantCount,
          status: 'missing-file',
          error: error.message,
        });
        continue;
      }
      colorSources.push({
        color: group.color,
        colorSlug: group.colorSlug,
        webpRelative: manifestColor.webpRelative,
        absolute: resolved.absolute,
        bytes: resolved.size,
        sourceUrl: manifestColor.imageUrl || null,
      });
      const hex = group.hex.toUpperCase();
      if (!HEX_RE.test(hex)) {
        errors.push(`Product ${row.slug}: color "${group.color}" has invalid hex "${group.hex}".`);
        continue;
      }
      let displayColor = group.color;
      const previousHex = colorHexByColor.get(displayColor);
      if (previousHex && previousHex !== hex) {
        displayColor = `${group.color} · ${row.slug}`;
        if (colorHexByColor.has(displayColor) && colorHexByColor.get(displayColor) !== hex) {
          displayColor = `${displayColor} · ${hex}`;
        }
        colorConflictResolutions.push({
          product: row.slug,
          originalColor: group.color,
          hex,
          existingHex: previousHex,
          resolvedColor: displayColor,
        });
      }
      colorHexByColor.set(displayColor, hex);

      for (const variant of group.variants) {
        const label = `Product ${row.slug} / ${displayColor}`;
        const sku = typeof variant.sku === 'string' ? variant.sku.trim() : '';
        if (!sku) {
          errors.push(`${label}: variant is missing sku.`);
          continue;
        }
        if (seenSkus.has(sku)) {
          errors.push(`${label}: duplicate SKU [${sku}].`);
          continue;
        }
        const size = typeof variant.size === 'string' ? variant.size.trim() : '';
        if (!size) {
          errors.push(`${label} (${sku}): variant is missing size.`);
          continue;
        }
        if (!Number.isInteger(variant.price) || variant.price <= 0) {
          errors.push(`${label} (${sku}): price must be a positive integer VND, got ${JSON.stringify(variant.price)}.`);
          continue;
        }
        if (!Number.isInteger(variant.stock) || variant.stock < 0) {
          errors.push(`${label} (${sku}): stock must be a non-negative integer, got ${JSON.stringify(variant.stock)}.`);
          continue;
        }
        const comboKey = `${displayColor}__${size}`;
        if (combos.has(comboKey)) {
          errors.push(`${label} (${sku}): duplicate color+size combination [${displayColor} / ${size}].`);
          continue;
        }
        combos.add(comboKey);
        seenSkus.add(sku);
        variants.push({
          sku,
          color: displayColor,
          hex,
          size,
          price: variant.price,
          stock: variant.stock,
          image: manifestColor.webpRelative,
        });
      }
    }

    if (variants.length === 0) {
      errors.push(`Product ${row.slug}: no usable variants remain after image resolution.`);
      continue;
    }
    const descriptionLength = typeof item.description === 'string' ? item.description.trim().length : 0;
    if (descriptionLength < 20) {
      sourceWarnings.push({ type: 'short-description', product: row.slug, length: descriptionLength });
    }
    const materialLength = typeof item.material === 'string' ? item.material.trim().length : 0;
    if (materialLength < 5) {
      sourceWarnings.push({ type: 'short-material', product: row.slug, length: materialLength });
    }
    const colorCount = new Set(variants.map((variant) => variant.color)).size;
    if (colorCount < 3) {
      sourceWarnings.push({ type: 'few-colors', product: row.slug, colors: colorCount });
    }
    const sizeCount = new Set(variants.map((variant) => variant.size)).size;
    if (sizeCount < 5) {
      sourceWarnings.push({ type: 'few-sizes', product: row.slug, sizes: sizeCount });
    }
    if (variants.length < colorCount * sizeCount) sparseVariantProducts += 1;
    products.push({
      slug: row.slug,
      name: item.name.trim(),
      category: row.category,
      description: item.description,
      material: item.material,
      variants,
    });
    productsByChild.get(row.category).push(row.slug);
    productSources.set(row.slug, colorSources);
  }

  if (products.length > 0 && sparseVariantProducts === 0) {
    sourceWarnings.push({
      type: 'no-sparse-variants',
      detail: 'Every product has a complete color x size grid; the old tools/fashion JS demo contract expects at least one sparse product. PHP FashionCatalogValidator does not require it.',
    });
  }

  if (products.length !== 75) {
    errors.push(`Catalog must contain exactly 75 products, got ${products.length}.`);
  }
  for (const child of CHILD_CATEGORIES) {
    const count = (productsByChild.get(child.slug) || []).length;
    if (count < 5) {
      errors.push(`Child category [${child.slug}] must have at least five products, got ${count}.`);
    }
  }

  if (missingMainImages.length > 0 || errors.length > 0) {
    const payload = {
      phase: 'catalog',
      ok: false,
      generatedAt: nowIso(),
      selection: {
        selectionRows: rows.length,
        selectedProducts: selectedRows.length,
        skippedRows: skippedRows.length,
      },
      download: downloadReport
        ? {
          stats: downloadReport.stats,
          stopped: downloadReport.stopped,
          missing: downloadReport.missing,
          warnings: downloadReport.warnings,
        }
        : null,
      errors,
      missingMainImages,
      sourceWarnings,
      colorConflictResolutions,
      jsContract: null,
    };
    await writeFailureReports(paths, payload);
    const total = errors.length + missingMainImages.length;
    const firstLines = [
      ...errors.slice(0, 12),
      ...missingMainImages.slice(0, 12).map((entry) => `Missing main photo for ${entry.product} / ${entry.color} (${entry.status}).`),
    ];
    throw new Error(`Catalog assembly failed with ${total} issue(s):\n${firstLines.join('\n')}`);
  }

  const generatedAt = nowIso();
  const categorySources = [];
  const childRepresentative = new Map();

  for (const child of CHILD_CATEGORIES) {
    const slugs = productsByChild.get(child.slug) || [];
    let chosen = null;
    for (const slug of slugs) {
      const sources = productSources.get(slug) || [];
      if (sources.length > 0) {
        chosen = { productSlug: slug, ...sources[0] };
        break;
      }
    }
    if (!chosen) {
      throw new Error(`No downloaded product photo available for child category ${child.slug}.`);
    }
    const rel = `categories/${child.slug}.webp`;
    const outAbs = path.join(paths.readyDir, ...rel.split('/'));
    const written = await writeWebp({
      source: chosen.absolute,
      outputPath: outAbs,
      width: WEBP_SPECS.category.width,
      height: WEBP_SPECS.category.height,
      fit: 'cover',
      quality: WEBP_SPECS.category.quality,
      position: 'attention',
      withoutEnlargement: false,
    });
    childRepresentative.set(child.slug, { ...chosen, webpRelative: rel });
    categorySources.push({
      slug: child.slug,
      name: CATEGORY_LABEL_OVERRIDES[child.slug] || child.name,
      parent: child.parent,
      image: rel,
      sourceType: 'product-photo',
      productSlug: chosen.productSlug,
      color: chosen.color,
      sourceWebpRelative: chosen.webpRelative,
      width: written.width,
      height: written.height,
      bytes: written.bytes,
    });
  }

  for (const parent of PARENT_CATEGORIES) {
    const group = EXPECTED_TAXONOMY.find((entry) => entry.slug === parent.slug);
    let chosen = null;
    for (const child of group.children) {
      const slugs = productsByChild.get(child.slug) || [];
      for (const index of [1, 0, 2, 3, 4]) {
        const slug = slugs[index];
        if (!slug) continue;
        const sources = productSources.get(slug) || [];
        if (sources.length > 0) {
          chosen = { productSlug: slug, childSlug: child.slug, ...sources[0] };
          break;
        }
      }
      if (chosen) break;
    }
    if (!chosen) {
      throw new Error(`No downloaded product photo available for parent category ${parent.slug}.`);
    }
    const rel = `categories/${parent.slug}.webp`;
    const outAbs = path.join(paths.readyDir, ...rel.split('/'));
    const written = await writeWebp({
      source: chosen.absolute,
      outputPath: outAbs,
      width: WEBP_SPECS.category.width,
      height: WEBP_SPECS.category.height,
      fit: 'cover',
      quality: WEBP_SPECS.category.quality,
      position: 'attention',
      withoutEnlargement: false,
    });
    categorySources.push({
      slug: parent.slug,
      name: parent.name,
      parent: null,
      image: rel,
      sourceType: 'product-photo',
      productSlug: chosen.productSlug,
      childSlug: chosen.childSlug,
      color: chosen.color,
      sourceWebpRelative: chosen.webpRelative,
      width: written.width,
      height: written.height,
      bytes: written.bytes,
    });
  }

  const bannerCandidates = [];
  const seenCandidateShas = new Set();
  const galleryInfoBySha = new Map();
  for (const { row } of selected) {
    const manifestProduct = manifest.products[row.slug];
    const gallery = manifestProduct && Array.isArray(manifestProduct.gallery)
      ? manifestProduct.gallery
      : [];
    for (const entry of gallery) {
      if (!entry || entry.status !== 'ok' || !entry.sourceSha256) continue;
      if (!galleryInfoBySha.has(entry.sourceSha256)) {
        galleryInfoBySha.set(entry.sourceSha256, {
          productSlug: row.slug,
          productCategory: row.category,
          entry,
        });
      }
      if (!entry.webpRelative) continue;
      if (seenCandidateShas.has(entry.sourceSha256)) continue;
      const abs = path.resolve(paths.readyDir, ...entry.webpRelative.split('/'));
      if (!isPathInside(paths.readyDir, abs) || !(await isWebpFile(abs))) continue;
      const role = normalizeBannerRole(entry.kind);
      if (role === 'chip') continue;
      const width = Number(entry.width) || 0;
      const height = Number(entry.height) || 0;
      if (width < 200 || height < 200) continue;
      const stat = await fsp.stat(abs);
      seenCandidateShas.add(entry.sourceSha256);
      bannerCandidates.push({
        sha: entry.sourceSha256,
        productSlug: row.slug,
        productCategory: row.category,
        role,
        explicit: Boolean(entry.explicit),
        width,
        height,
        aspect: width > 0 && height > 0 ? width / height : 1,
        bytes: stat.size,
        webpRelative: entry.webpRelative,
        absolute: abs,
        sourceUrl: entry.url || null,
      });
    }
  }

  const curatedResolutions = {};
  const curatedSelections = [];
  const curatedWarnings = [];
  const galleryDir = path.join(paths.readyDir, 'gallery');
  const galleryDirFiles = (await fsp.readdir(galleryDir).catch(() => []))
    .filter((name) => name.toLowerCase().endsWith('.webp'));
  for (const shop of SHOP_SLUGS) {
    curatedResolutions[shop] = {};
    for (const [slot, prefix] of Object.entries(CURATED_BANNER_PREFIXES[shop] || {})) {
      const matches = galleryDirFiles.filter((name) => name.toLowerCase().startsWith(prefix.toLowerCase()));
      if (matches.length !== 1) {
        curatedResolutions[shop][slot] = {
          status: matches.length === 0 ? 'not-found' : 'ambiguous',
          prefix,
          matches,
        };
        curatedWarnings.push({
          type: 'curated-banner-unavailable',
          shop,
          slot,
          prefix,
          matches,
        });
        continue;
      }
      const filename = matches[0];
      const sha = filename.slice(0, -5);
      const info = galleryInfoBySha.get(sha);
      const abs = path.join(galleryDir, filename);
      if (!info) {
        curatedResolutions[shop][slot] = { status: 'not-in-manifest', prefix, filename };
        curatedWarnings.push({
          type: 'curated-banner-not-in-manifest',
          shop,
          slot,
          prefix,
          filename,
        });
        continue;
      }
      if (!(await isWebpFile(abs))) {
        curatedResolutions[shop][slot] = { status: 'invalid-webp', prefix, filename };
        curatedWarnings.push({
          type: 'curated-banner-invalid-webp',
          shop,
          slot,
          prefix,
          filename,
        });
        continue;
      }
      const entry = info.entry;
      const width = Number(entry.width) || 0;
      const height = Number(entry.height) || 0;
      const stat = await fsp.stat(abs);
      const candidate = {
        sha,
        productSlug: info.productSlug,
        productCategory: info.productCategory,
        role: normalizeBannerRole(entry.kind),
        explicit: Boolean(entry.explicit),
        width,
        height,
        aspect: width > 0 && height > 0 ? width / height : 1,
        bytes: stat.size,
        webpRelative: `gallery/${filename}`,
        absolute: abs,
        sourceUrl: entry.url || null,
        curated: true,
        curatedPrefix: prefix,
        curatedFilename: filename,
      };
      curatedResolutions[shop][slot] = { status: 'ok', prefix, filename, sha256: sha, candidate };
      curatedSelections.push({
        shop,
        slot,
        prefix,
        file: `gallery/${filename}`,
        sha256: sha,
        productSlug: candidate.productSlug,
        productCategory: candidate.productCategory,
        role: candidate.role,
        width,
        height,
        aspect: Number(candidate.aspect.toFixed(4)),
      });
    }
  }
  const bannerCandidateSummary = {
    total: bannerCandidates.length,
    model: bannerCandidates.filter((candidate) => candidate.role === 'model').length,
    lookbook: bannerCandidates.filter((candidate) => candidate.role === 'lookbook').length,
    gallery: bannerCandidates.filter((candidate) => candidate.role === 'gallery').length,
    flatMain: bannerCandidates.filter((candidate) => candidate.role === 'main').length,
    feature: bannerCandidates.filter((candidate) => candidate.role === 'feature').length,
    wideGallery: bannerCandidates.filter((candidate) => (
      ['model', 'lookbook', 'gallery'].includes(candidate.role) && candidate.aspect >= 1.15
    )).length,
  };
  if (bannerCandidates.length < 5) {
    throw new Error(`Not enough downloaded product/gallery images for banners (need at least 5 unique candidates, got ${bannerCandidates.length}).`);
  }

  const isModelish = (candidate) => candidate.role === 'model' || candidate.role === 'lookbook';
  const isGalleryPhoto = (candidate) => (
    candidate.role === 'model' || candidate.role === 'lookbook' || candidate.role === 'gallery'
  );
  const isWide = (candidate) => candidate.aspect >= 1.15;
  const isWideGallery = (candidate) => isGalleryPhoto(candidate) && isWide(candidate);
  const scorePromo = (candidate) => (
    (isWideGallery(candidate) ? 120 : 0)
    + (isModelish(candidate) ? 60 : 0)
    + (isGalleryPhoto(candidate) ? 15 : 0)
    + (candidate.explicit && candidate.role !== 'main' ? 10 : 0)
    + (candidate.role === 'main' ? -40 : 0)
    + (candidate.role === 'feature' ? -60 : 0)
    + Math.min(candidate.width, 1600) / 1600
  );
  const scoreLook = (candidate) => (
    (isModelish(candidate) ? 100 : 0)
    + (isGalleryPhoto(candidate) ? 20 : 0)
    + (!isWide(candidate) ? 10 : 0)
    + (candidate.explicit && candidate.role !== 'main' ? 10 : 0)
    + (candidate.role === 'main' ? -40 : 0)
    + (candidate.role === 'feature' ? -60 : 0)
    + Math.min(candidate.height, 1600) / 1600
  );
  const compareBy = (scorer) => (a, b) => scorer(b) - scorer(a) || a.sha.localeCompare(b.sha);
  const promoOrdered = [...bannerCandidates].sort(compareBy(scorePromo));
  const lookOrdered = [...bannerCandidates].sort(compareBy(scoreLook));

  const banners = {};
  const bannerSources = {};
  const bannerWarnings = [];
  const usedGlobal = new Set();

  for (const shop of SHOP_SLUGS) {
    const usedShop = new Set();
    const pick = (profile) => {
      const ordered = profile === 'promo' ? promoOrdered : lookOrdered;
      const unusedShop = ordered.filter((candidate) => !usedShop.has(candidate.sha));
      if (unusedShop.length === 0) return null;
      const preferred = unusedShop.filter((candidate) => (
        profile === 'promo'
          ? isModelish(candidate) || isWideGallery(candidate)
          : isModelish(candidate)
      ));
      const candidates = preferred.length > 0 ? preferred : unusedShop;
      const choice = candidates.find((candidate) => !usedGlobal.has(candidate.sha)) || candidates[0];
      usedShop.add(choice.sha);
      usedGlobal.add(choice.sha);
      return choice;
    };

    const heroSource = path.join(paths.heroDir, `${shop}.png`);
    const heroStat = await fsp.stat(heroSource).catch(() => null);
    if (!heroStat || !heroStat.isFile()) {
      throw new Error(`Approved hero original is missing: ${displayPath(heroSource)}`);
    }
    const heroRel = `banners/${shop}/hero.webp`;
    const heroOut = path.join(paths.readyDir, ...heroRel.split('/'));
    const heroWritten = await writeWebp({
      source: heroSource,
      outputPath: heroOut,
      width: CURATED_HERO_SPEC.width,
      height: CURATED_HERO_SPEC.height,
      fit: 'cover',
      quality: CURATED_HERO_SPEC.quality,
      position: CURATED_HERO_SPEC.cropPosition,
      withoutEnlargement: false,
    });
    const slotImages = { hero: heroRel };
    bannerSources[shop] = [{
      label: 'hero',
      image: heroRel,
      sourceType: 'approved-original-png',
      source: relativeFromBase(BACKEND_ROOT, heroSource),
      productSlug: null,
      productCategory: null,
      role: 'approved-hero',
      sourceUrl: null,
      sourceWebpRelative: null,
      cropPosition: CURATED_HERO_SPEC.cropPosition,
      cropAspect: CURATED_HERO_SPEC.aspect,
      width: heroWritten.width,
      height: heroWritten.height,
      bytes: heroWritten.bytes,
      fallback: false,
    }];

    for (const slot of BANNER_ROLES.filter((role) => role !== 'hero')) {
      const profile = slot.startsWith('promo') ? 'promo' : 'look';
      const curated = curatedResolutions[shop] && curatedResolutions[shop][slot];
      const curatedAvailable = Boolean(curated && curated.status === 'ok' && curated.candidate);
      const chosen = curatedAvailable ? curated.candidate : pick(profile);
      if (!chosen) {
        throw new Error(`Not enough distinct images to build banners for ${shop}.`);
      }
      const spec = profile === 'promo' ? WEBP_SPECS.promo : WEBP_SPECS.look;
      const rel = `banners/${shop}/${slot}.webp`;
      const outAbs = path.join(paths.readyDir, ...rel.split('/'));
      const cropPosition = bannerCropPosition(chosen);
      const written = await writeWebp({
        source: chosen.absolute,
        outputPath: outAbs,
        width: spec.width,
        height: spec.height,
        fit: 'cover',
        quality: spec.quality,
        position: cropPosition,
        withoutEnlargement: false,
      });
      slotImages[slot] = rel;
      const fallback = curatedAvailable
        ? false
        : (profile === 'promo'
          ? !(isModelish(chosen) || isWideGallery(chosen))
          : !isModelish(chosen));
      const sourceType = curatedAvailable
        ? 'curated-product-gallery'
        : (fallback
          ? 'product-image-fallback'
          : (isModelish(chosen) ? 'product-gallery-model-lookbook' : 'product-gallery-wide'));
      bannerSources[shop].push({
        label: slot,
        image: rel,
        sourceType,
        productSlug: chosen.productSlug,
        productCategory: chosen.productCategory,
        role: chosen.role,
        galleryPhoto: isGalleryPhoto(chosen),
        curated: curatedAvailable,
        curatedPrefix: curatedAvailable ? curated.prefix : null,
        sourceSha256: chosen.sha,
        sourceUrl: chosen.sourceUrl ? redactUrlForReport(chosen.sourceUrl) : null,
        sourceWebpRelative: chosen.webpRelative,
        sourceAspect: Number(chosen.aspect.toFixed(4)),
        cropPosition,
        width: written.width,
        height: written.height,
        bytes: written.bytes,
        fallback,
      });
      if (fallback) {
        bannerWarnings.push({
          type: 'banner-fallback',
          shop,
          slot,
          product: chosen.productSlug,
          role: chosen.role,
          reason: 'No model/lookbook gallery image (or wide gallery image for promo) matched the slot preference; fell back to another actual product image.',
        });
      }
    }
    banners[shop] = BANNER_ROLES.map((role) => slotImages[role]);
  }

  const bannerAssetChecks = [];
  for (const shop of SHOP_SLUGS) {
    const bannerDir = path.join(paths.readyDir, 'banners', shop);
    const dirNames = await fsp.readdir(bannerDir).catch(() => []);
    const webpFiles = dirNames.filter((name) => name.toLowerCase().endsWith('.webp')).sort();
    const expectedFiles = BANNER_ROLES.map((role) => `${role}.webp`).sort();
    const missingFiles = expectedFiles.filter((name) => !webpFiles.includes(name));
    if (
      !Array.isArray(banners[shop])
      || banners[shop].length !== BANNER_ROLES.length
      || missingFiles.length > 0
    ) {
      throw new Error(`Banner asset verification failed for ${shop}: expected six WebP files (${expectedFiles.join(', ')}); missing: ${missingFiles.join(', ') || 'none'}.`);
    }
    bannerAssetChecks.push({
      shop,
      expected: BANNER_ROLES.length,
      verified: banners[shop].length,
      directoryWebpFiles: webpFiles,
    });
  }

  const categories = [
    ...PARENT_CATEGORIES.map((parent) => ({
      slug: parent.slug,
      name: parent.name,
      parent: null,
      image: `categories/${parent.slug}.webp`,
    })),
    ...CHILD_CATEGORIES.map((child) => ({
      slug: child.slug,
      name: CATEGORY_LABEL_OVERRIDES[child.slug] || child.name,
      parent: child.parent,
      image: `categories/${child.slug}.webp`,
    })),
  ];
  const catalog = { categories, products, banners };

  const phpErrors = await validateCatalogLikeFashionImport(catalog, paths.readyDir);
  if (phpErrors.length > 0) {
    const payload = {
      phase: 'catalog',
      ok: false,
      generatedAt,
      selection: {
        selectionRows: rows.length,
        selectedProducts: selectedRows.length,
        skippedRows: skippedRows.length,
      },
      errors: phpErrors,
      missingMainImages,
      jsContract: null,
    };
    await writeFailureReports(paths, payload);
    throw new Error(`Catalog failed FashionCatalogValidator-compatible checks with ${phpErrors.length} issue(s):\n${phpErrors.slice(0, 12).join('\n')}`);
  }

  let jsContract = {
    ok: true,
    errors: [],
    expectedLabelNotices: [],
    labelOverrides: CATEGORY_LABEL_OVERRIDES,
  };
  try {
    const rawJsErrors = validateCatalogContract(catalog, {
      assetPathKind: 'webp',
      enforceTaxonomy: true,
      requireFullDemo: true,
      allowItemExtras: false,
      allowTopLevelExtras: false,
      requireSingleSizeColor: false,
      label: 'catalog',
    });
    const expectedLabelNotices = [];
    const jsErrors = rawJsErrors.filter((message) => {
      const isExpectedLabelNotice = Object.keys(CATEGORY_LABEL_OVERRIDES).some((slug) => (
        message.includes(`tên danh mục "${slug}" phải là`)
      ));
      if (isExpectedLabelNotice) {
        expectedLabelNotices.push(message);
        return false;
      }
      return true;
    });
    jsContract = {
      ok: jsErrors.length === 0,
      errors: jsErrors,
      expectedLabelNotices,
      labelOverrides: CATEGORY_LABEL_OVERRIDES,
    };
  } catch (error) {
    jsContract = {
      ok: false,
      errors: [`validateCatalogContract threw: ${error.message}`],
      expectedLabelNotices: [],
      labelOverrides: CATEGORY_LABEL_OVERRIDES,
    };
  }

  const referenced = new Set();
  for (const category of categories) referenced.add(category.image);
  for (const product of products) {
    for (const variant of product.variants) referenced.add(variant.image);
  }
  for (const shop of SHOP_SLUGS) {
    for (const image of banners[shop]) referenced.add(image);
  }
  const referencedFileDetails = [];
  let referencedBytes = 0;
  for (const relative of referenced) {
    const abs = path.resolve(paths.readyDir, ...relative.split('/'));
    const stat = await fsp.stat(abs);
    referencedBytes += stat.size;
    referencedFileDetails.push({ relative, bytes: stat.size });
  }
  const variantTotal = products.reduce((sum, product) => sum + product.variants.length, 0);
  const uniqueVariantImages = new Set(
    products.flatMap((product) => product.variants.map((variant) => variant.image)),
  ).size;
  const catalogStats = {
    categories: categories.length,
    parentCategories: PARENT_CATEGORIES.length,
    childCategories: CHILD_CATEGORIES.length,
    products: products.length,
    variants: variantTotal,
    variantImages: uniqueVariantImages,
    categoryImages: categories.length,
    bannerImagesPerShop: BANNER_ROLES.length,
    bannerImagesTotal: SHOP_SLUGS.length * BANNER_ROLES.length,
    bannerAssetsVerifiedPerShop: Object.fromEntries(bannerAssetChecks.map((entry) => [entry.shop, entry.verified])),
    referencedFiles: referenced.size,
    referencedBytes,
    galleryUniqueWebps: manifest.stats ? manifest.stats.galleryUniqueWebps ?? null : null,
    productsWithoutExplicitGallery: manifest.stats ? manifest.stats.productsWithoutExplicitGallery ?? null : null,
  };

  const downloadSummary = downloadReport
    ? {
      phase: downloadReport.phase,
      generatedAt: downloadReport.generatedAt,
      stats: downloadReport.stats,
      stopped: downloadReport.stopped,
      robots: downloadReport.robots,
      missing: downloadReport.missing,
      warnings: downloadReport.warnings,
    }
    : null;

  const assemblyPayload = {
    phase: 'catalog',
    ok: true,
    generatedAt,
    elapsedMs: Date.now() - startedAt,
    policy: manifest.policy || null,
    selection: {
      selectionFile: 'selection.json',
      itemsDirectory: 'items/',
      selectionRows: rows.length,
      selectedProducts: selectedRows.length,
      skippedRows: skippedRows.length,
      productOrder: products.map((product) => product.slug),
    },
    catalogFile: 'ready/catalog.json',
    catalogStats,
    referencedFiles: referencedFileDetails,
    colorConflictResolutionNote: 'When the same item color display appeared on multiple products with different hex values, catalog assembly appended " · <product-slug>" to keep FashionCatalogValidator global color-hex consistency.',
    categoryLabelOverrides: CATEGORY_LABEL_OVERRIDES,
    colorConflictResolutions,
    sourceWarnings,
    jsContract,
    categorySources,
    bannerCandidateSummary,
    bannerAssetChecks,
    bannerSources,
    bannerWarnings,
    curatedBannerPrefixes: CURATED_BANNER_PREFIXES,
    curatedBannerSelections: curatedSelections,
    curatedBannerWarnings: curatedWarnings,
    curatedHeroSpec: CURATED_HERO_SPEC,
    download: downloadSummary,
    downloadStopped: downloadReport && downloadReport.stopped
      ? downloadReport.stopped
      : manifest.stopped ?? null,
    missing: downloadReport ? downloadReport.missing : null,
    errors: [],
  };
  await writeJsonAtomic(paths.catalogPath, catalog);
  await writeJsonAtomic(paths.assemblyReportPath, assemblyPayload);
  await writeJsonAtomic(paths.readyReportPath, assemblyPayload);

  return {
    catalog,
    report: assemblyPayload,
    jsContract,
    paths,
    log,
  };
}

function printHelp() {
  console.log(`Usage: node tools/uniqlo/media-catalog.mjs [options]

Assembles storage/app/uniqlo-vn/ready/catalog.json from the shared selection/items
contracts and the downloaded media manifest (cache/media/manifest.json).

Options:
  --base-dir <dir>   Base directory (default: backend/storage/app/uniqlo-vn)
  --help             Show this help

Outputs:
  ready/catalog.json             FashionCatalogValidator-compatible catalog
  ready/categories/<slug>.webp   20 category representatives from actual product photos
  ready/banners/<shop>/<role>.webp
                               2 approved hero PNG 4:3 conversions (crop right) + 10
                               curated/product-gallery banners (portrait people crop top)
  ready/media-report.json       Counts, sources, missing items, warnings, JS contract status

Curated gallery SHA prefixes are used for the 10 secondary banners when each resolves uniquely.
The approved hero PNGs are preserved; rendered hero WebP is 1600x1200 (4:3, right crop).

Category display labels for six child slugs are adjusted for accuracy (slugs unchanged):
  ao-thun-ngan-tay, ao-thun-dai-tay, so-mi-ngan-tay, blouse, bo-mac-nha, quan-the-thao`);
}

function printSummary(result) {
  const { report, catalog, jsContract, paths } = result;
  const s = report.catalogStats;
  console.log('[catalog] summary');
  console.log(`  selected products: ${s.products}; variants: ${s.variants}; categories: ${s.categories} (${s.parentCategories} parents, ${s.childCategories} children)`);
  console.log(`  variant images: ${s.variantImages}; category images: ${s.categoryImages}; banner images: ${s.bannerImagesTotal} (${s.bannerImagesPerShop} per shop)`);
  console.log(`  verified banner assets per shop: ${JSON.stringify(s.bannerAssetsVerifiedPerShop)}`);
  console.log(`  category label overrides applied: ${Object.keys(CATEGORY_LABEL_OVERRIDES).length}; color hex conflicts disambiguated: ${report.colorConflictResolutions.length}`);
  console.log(`  referenced WebP files: ${s.referencedFiles} (${s.referencedBytes} bytes)`);
  console.log(`  missing (from downloader): main ${report.missing?.main?.length ?? 0}, gallery ${report.missing?.gallery?.length ?? 0}`);
  console.log(`  banner candidates: ${JSON.stringify(report.bannerCandidateSummary)}; banner fallbacks: ${report.bannerWarnings.length}`);
  console.log(`  curated banners selected: ${report.curatedBannerSelections.length}; curated warnings: ${report.curatedBannerWarnings.length}`);
  console.log(`  hero render spec: ${CURATED_HERO_SPEC.width}x${CURATED_HERO_SPEC.height} (${CURATED_HERO_SPEC.aspect}, crop ${CURATED_HERO_SPEC.cropPosition})`);
  console.log(`  source compatibility warnings: ${report.sourceWarnings.length}`);
  if (jsContract.ok) {
    console.log(`  JS catalog contract (tools/fashion/lib/validate.mjs): PASS${jsContract.expectedLabelNotices.length > 0 ? ` (${jsContract.expectedLabelNotices.length} approved label notices)` : ''}`);
  } else {
    console.log(`  JS catalog contract warnings: ${jsContract.errors.length}`);
    for (const message of jsContract.errors.slice(0, 10)) console.log(`    - ${message}`);
  }
  console.log(`  catalog: ${displayPath(paths.catalogPath)} (${catalog.products.length} products, ${catalog.categories.length} categories)`);
  console.log(`  ready report: ${displayPath(paths.readyReportPath)}`);
}

async function main() {
  let options;
  try {
    options = parseArgs(process.argv.slice(2), {
      booleans: ['help', 'quiet'],
      strings: ['base-dir'],
      defaults: {},
    });
  } catch (error) {
    console.error(`[catalog] ${error.message}`);
    process.exitCode = 1;
    return;
  }
  if (options.help) {
    printHelp();
    return;
  }
  try {
    const result = await runCatalog({
      baseDir: options.baseDir,
      quiet: Boolean(options.quiet),
    });
    if (!options.quiet) printSummary(result);
    if (!result.jsContract.ok) {
      console.error(`[catalog] note: PHP-compatible validation passed, but tools/fashion/lib/validate.mjs reported ${result.jsContract.errors.length} warning(s).`);
    }
  } catch (error) {
    console.error(`[catalog] ${error.message}`);
    process.exitCode = 1;
  }
}

if (isMainModule(import.meta.url)) {
  await main();
}

#!/usr/bin/env node
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import {
  DEFAULT_BASE_DIR,
  BACKEND_ROOT,
  WEBP_SPECS,
  resolvePaths,
  displayPath,
  readJsonOrNull,
  writeJsonAtomic,
  writeWebp,
  isWebpFile,
  sha256,
  nowIso,
  parseArgs,
  isMainModule,
  relativeFromBase,
  redactUrlForReport,
  sharp,
} from './media-lib.mjs';
import {
  CURATED_BANNER_PREFIXES,
  CURATED_HERO_SPEC,
  bannerCropPosition,
  normalizeBannerRole,
} from './media-catalog.mjs';
import {
  BANNER_ROLES,
  SHOP_SLUGS,
} from '../fashion/lib/constants.mjs';

function buildGalleryInfoMap(manifest) {
  const map = new Map();
  for (const [productSlug, product] of Object.entries(manifest.products || {})) {
    const gallery = product && Array.isArray(product.gallery) ? product.gallery : [];
    for (const entry of gallery) {
      if (!entry || entry.status !== 'ok' || !entry.sourceSha256) continue;
      if (!map.has(entry.sourceSha256)) {
        map.set(entry.sourceSha256, {
          productSlug,
          productCategory: product.category || null,
          entry,
        });
      }
    }
  }
  return map;
}

async function resolveCuratedBanners(paths, manifest) {
  const galleryDir = path.join(paths.readyDir, 'gallery');
  const galleryFiles = (await fsp.readdir(galleryDir).catch(() => []))
    .filter((name) => name.toLowerCase().endsWith('.webp'));
  const infoBySha = buildGalleryInfoMap(manifest);
  const selections = {};
  const resolvedList = [];
  const errors = [];

  for (const shop of SHOP_SLUGS) {
    selections[shop] = {};
    const prefixMap = CURATED_BANNER_PREFIXES[shop] || {};
    for (const slot of BANNER_ROLES.filter((role) => role !== 'hero')) {
      const prefix = prefixMap[slot];
      if (!prefix) {
        errors.push(`${shop}/${slot}: no curated prefix configured.`);
        continue;
      }
      const matches = galleryFiles.filter((name) => name.toLowerCase().startsWith(prefix.toLowerCase()));
      if (matches.length !== 1) {
        errors.push(`${shop}/${slot}: curated prefix "${prefix}" matched ${matches.length} gallery file(s), expected exactly 1.`);
        continue;
      }
      const filename = matches[0];
      const sha = filename.slice(0, -5);
      const info = infoBySha.get(sha);
      if (!info) {
        errors.push(`${shop}/${slot}: curated gallery/${filename} is not present in the media manifest gallery entries.`);
        continue;
      }
      const abs = path.join(galleryDir, filename);
      if (!isPathInside(paths.readyDir, abs) || !(await isWebpFile(abs))) {
        errors.push(`${shop}/${slot}: curated gallery/${filename} is not a valid WebP inside ready/.`);
        continue;
      }
      const entry = info.entry;
      const width = Number(entry.width) || 0;
      const height = Number(entry.height) || 0;
      const aspect = width > 0 && height > 0 ? width / height : 1;
      const role = normalizeBannerRole(entry.kind);
      const stat = await fsp.stat(abs);
      const selection = {
        shop,
        slot,
        prefix,
        filename,
        sha256: sha,
        absolute: abs,
        webpRelative: `gallery/${filename}`,
        bytes: stat.size,
        productSlug: info.productSlug,
        productCategory: info.productCategory,
        role,
        galleryPhoto: ['model', 'lookbook', 'gallery'].includes(role),
        width,
        height,
        aspect,
        sourceUrl: entry.url || null,
        explicit: Boolean(entry.explicit),
        cropPosition: bannerCropPosition({ role, aspect }),
      };
      selections[shop][slot] = selection;
      resolvedList.push({
        shop,
        slot,
        prefix,
        file: `gallery/${filename}`,
        sha256: sha,
        productSlug: info.productSlug,
        productCategory: info.productCategory,
        role,
        width,
        height,
        aspect: Number(aspect.toFixed(4)),
      });
    }
  }

  if (errors.length > 0) {
    throw new Error(`Cannot resolve curated banner assets:\n- ${errors.join('\n- ')}`);
  }
  return { selections, resolvedList };
}

function isPathInside(rootDir, candidatePath) {
  const relative = path.relative(path.resolve(rootDir), path.resolve(candidatePath));
  return relative === '' || (!relative.startsWith('..') && !path.isAbsolute(relative));
}

async function checkHeroSubjectCrop(heroSource, spec) {
  const meta = await sharp(heroSource, { failOn: 'error' }).metadata();
  const sourceWidth = meta.width;
  const sourceHeight = meta.height;
  const targetAspect = spec.width / spec.height;
  const sourceAspect = sourceWidth / sourceHeight;
  let crop;
  if (sourceAspect > targetAspect) {
    const cropHeight = sourceHeight;
    const cropWidth = sourceHeight * targetAspect;
    const cropX = spec.cropPosition === 'right'
      ? sourceWidth - cropWidth
      : spec.cropPosition === 'left'
        ? 0
        : (sourceWidth - cropWidth) / 2;
    crop = { x: cropX, y: 0, width: cropWidth, height: cropHeight };
  } else {
    const cropWidth = sourceWidth;
    const cropHeight = sourceWidth / targetAspect;
    const cropY = spec.cropPosition === 'top'
      ? 0
      : spec.cropPosition === 'bottom'
        ? sourceHeight - cropHeight
        : (sourceHeight - cropHeight) / 2;
    crop = { x: 0, y: cropY, width: cropWidth, height: cropHeight };
  }

  const W = 240;
  const H = Math.max(1, Math.round(sourceHeight / sourceWidth * W));
  const { data, info } = await sharp(heroSource, { failOn: 'error' })
    .removeAlpha()
    .resize({ width: W, height: H, fit: 'fill' })
    .raw()
    .toBuffer({ resolveWithObject: true });
  const w = info.width;
  const h = info.height;
  const channels = info.channels;
  const pixel = (x, y) => {
    const index = (y * w + x) * channels;
    return [data[index], data[index + 1], data[index + 2]];
  };
  const borderCols = Math.max(1, Math.floor(w / 10));
  const background = [];
  for (let y = 0; y < h; y += 1) {
    const samples = [];
    for (let x = 0; x < borderCols; x += 1) samples.push(pixel(x, y));
    for (let x = w - borderCols; x < w; x += 1) samples.push(pixel(x, y));
    const median = [0, 1, 2].map((channel) => {
      const values = samples.map((sample) => sample[channel]).sort((a, b) => a - b);
      return values[Math.floor(values.length / 2)];
    });
    background.push(median);
  }
  const threshold = 90;
  const mask = new Uint8Array(w * h);
  for (let y = 0; y < h; y += 1) {
    for (let x = 0; x < w; x += 1) {
      if (x < 3 || x >= w - 3) continue;
      const [r, g, b] = pixel(x, y);
      const bg = background[y];
      const distance = Math.hypot(r - bg[0], g - bg[1], b - bg[2]);
      if (distance > threshold) mask[y * w + x] = 1;
    }
  }
  const colCounts = new Array(w).fill(0);
  const rowCounts = new Array(h).fill(0);
  for (let y = 0; y < h; y += 1) {
    for (let x = 0; x < w; x += 1) {
      if (mask[y * w + x]) {
        colCounts[x] += 1;
        rowCounts[y] += 1;
      }
    }
  }
  const xs = [];
  colCounts.forEach((value, x) => {
    if (value > h * 0.03) xs.push(x);
  });
  const ys = [];
  rowCounts.forEach((value, y) => {
    if (value > w * 0.015) ys.push(y);
  });
  const scaleX = sourceWidth / w;
  const scaleY = sourceHeight / h;
  const result = {
    source: { width: sourceWidth, height: sourceHeight },
    targetAspect: spec.aspect,
    cropPosition: spec.cropPosition,
    crop: {
      x: Math.round(crop.x),
      y: Math.round(crop.y),
      width: Math.round(crop.width),
      height: Math.round(crop.height),
    },
    heuristic: 'per-row border-background color difference (threshold 90 of 255 at 240px width); head band = top 22% of detected subject vertical extent',
  };
  if (xs.length === 0 || ys.length === 0) {
    return {
      ...result,
      subjectBounds: null,
      subjectMargins: null,
      headBandBounds: null,
      headBandMargins: null,
      faceNotClipped: null,
      reason: 'no-subject-detected',
    };
  }
  const x0 = Math.min(...xs);
  const x1 = Math.max(...xs);
  const y0 = Math.min(...ys);
  const y1 = Math.max(...ys);
  const headEnd = y0 + Math.max(1, Math.round((y1 - y0) * 0.22));
  const headXs = [];
  for (let x = 0; x < w; x += 1) {
    for (let y = y0; y <= headEnd; y += 1) {
      if (mask[y * w + x]) {
        headXs.push(x);
        break;
      }
    }
  }
  const subject = { left: x0 * scaleX, right: x1 * scaleX, top: y0 * scaleY, bottom: y1 * scaleY };
  const headBand = headXs.length > 0
    ? {
      left: Math.min(...headXs) * scaleX,
      right: Math.max(...headXs) * scaleX,
      top: y0 * scaleY,
      bottom: headEnd * scaleY,
    }
    : null;
  const marginsFor = (box) => ({
    left: Math.round(box.left - crop.x),
    right: Math.round(crop.x + crop.width - box.right),
    top: Math.round(box.top - crop.y),
    bottom: Math.round(crop.y + crop.height - box.bottom),
  });
  const subjectMargins = marginsFor(subject);
  const headBandMargins = headBand ? marginsFor(headBand) : null;
  const faceNotClipped = Boolean(headBandMargins
    && headBandMargins.left > 0
    && headBandMargins.right > 0
    && headBandMargins.top >= 0
    && headBandMargins.bottom >= 0);
  return {
    ...result,
    subjectBounds: {
      left: Math.round(subject.left),
      right: Math.round(subject.right),
      top: Math.round(subject.top),
      bottom: Math.round(subject.bottom),
    },
    subjectMargins,
    headBandBounds: headBand
      ? {
        left: Math.round(headBand.left),
        right: Math.round(headBand.right),
        top: Math.round(headBand.top),
        bottom: Math.round(headBand.bottom),
      }
      : null,
    headBandMargins,
    faceNotClipped,
  };
}

export async function runCurate(options = {}) {
  const baseDir = path.resolve(options.baseDir || DEFAULT_BASE_DIR);
  const dryRun = Boolean(options.dryRun);
  const quiet = Boolean(options.quiet);
  const log = quiet ? () => {} : (message) => console.log(`[curate] ${message}`);
  const startedAt = Date.now();
  const paths = resolvePaths(baseDir);

  if (!fs.existsSync(paths.catalogPath)) {
    throw new Error(`Enriched catalog not found at ${displayPath(paths.catalogPath)}. This tool never creates or overwrites ready/catalog.json.`);
  }
  const reportRaw = await readJsonOrNull(paths.readyReportPath);
  if (!reportRaw || typeof reportRaw !== 'object') {
    throw new Error(`Existing report not found at ${displayPath(paths.readyReportPath)}. Run media-catalog.mjs first.`);
  }
  const report = JSON.parse(JSON.stringify(reportRaw));
  const previousReportGeneratedAt = report.generatedAt || null;
  const manifest = await readJsonOrNull(paths.manifestPath);
  if (!manifest || typeof manifest !== 'object' || !manifest.products) {
    throw new Error(`Media manifest is missing or invalid at ${displayPath(paths.manifestPath)}.`);
  }

  const catalogBytesBefore = await fsp.readFile(paths.catalogPath);
  const catalogShaBefore = sha256(catalogBytesBefore);
  const heroOriginalsBefore = {};
  for (const shop of SHOP_SLUGS) {
    const heroSource = path.join(paths.heroDir, `${shop}.png`);
    if (!fs.existsSync(heroSource)) {
      throw new Error(`Approved hero original PNG is missing: ${displayPath(heroSource)}`);
    }
    const bytes = await fsp.readFile(heroSource);
    const meta = await sharp(bytes, { failOn: 'error' }).metadata();
    heroOriginalsBefore[shop] = {
      source: relativeFromBase(BACKEND_ROOT, heroSource),
      absolute: heroSource,
      sha256: sha256(bytes),
      width: meta.width,
      height: meta.height,
    };
  }

  const { selections, resolvedList } = await resolveCuratedBanners(paths, manifest);
  const generatedAt = nowIso();
  const bannerSources = {};
  const banners = {};
  const bannerAssetChecks = [];
  const curatedBannerOutputs = [];
  const heroFaceChecks = {};
  const heroOutputs = {};

  for (const shop of SHOP_SLUGS) {
    const heroOriginal = heroOriginalsBefore[shop];
    const heroSource = heroOriginal.absolute;
    const heroRel = `banners/${shop}/hero.webp`;
    const heroOut = path.join(paths.readyDir, ...heroRel.split('/'));
    const heroCheck = await checkHeroSubjectCrop(heroSource, CURATED_HERO_SPEC);
    heroFaceChecks[shop] = heroCheck;
    let heroWritten = {
      width: CURATED_HERO_SPEC.width,
      height: CURATED_HERO_SPEC.height,
      bytes: null,
      sha256: null,
    };
    if (!dryRun) {
      const written = await writeWebp({
        source: heroSource,
        outputPath: heroOut,
        width: CURATED_HERO_SPEC.width,
        height: CURATED_HERO_SPEC.height,
        fit: 'cover',
        quality: CURATED_HERO_SPEC.quality,
        position: CURATED_HERO_SPEC.cropPosition,
        withoutEnlargement: false,
      });
      if (!(await isWebpFile(heroOut))) {
        throw new Error(`Hero banner output is not a valid WebP: ${heroRel}`);
      }
      const outMeta = await sharp(heroOut, { failOn: 'error' }).metadata();
      const outData = await fsp.readFile(heroOut);
      heroWritten = {
        width: outMeta.width,
        height: outMeta.height,
        bytes: written.bytes,
        sha256: sha256(outData),
      };
      if (heroWritten.width * 3 !== heroWritten.height * 4) {
        throw new Error(`Hero banner output is not 4:3: ${heroWritten.width}x${heroWritten.height}`);
      }
    }
    heroOutputs[shop] = {
      image: heroRel,
      width: heroWritten.width,
      height: heroWritten.height,
      aspect: CURATED_HERO_SPEC.aspect,
      cropPosition: CURATED_HERO_SPEC.cropPosition,
      bytes: heroWritten.bytes,
      sha256: heroWritten.sha256,
      faceNotClipped: heroCheck.faceNotClipped,
    };

    const sources = [{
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
      outputSha256: heroWritten.sha256,
      fallback: false,
      curated: false,
      faceNotClipped: heroCheck.faceNotClipped,
    }];

    for (const slot of BANNER_ROLES.filter((role) => role !== 'hero')) {
      const selection = selections[shop][slot];
      if (!selection) {
        throw new Error(`Missing curated selection for ${shop}/${slot}.`);
      }
      const profile = slot.startsWith('promo') ? 'promo' : 'look';
      const spec = profile === 'promo' ? WEBP_SPECS.promo : WEBP_SPECS.look;
      const rel = `banners/${shop}/${slot}.webp`;
      const outAbs = path.join(paths.readyDir, ...rel.split('/'));
      let written = {
        width: spec.width,
        height: spec.height,
        bytes: null,
        sha256: null,
      };
      if (!dryRun) {
        const result = await writeWebp({
          source: selection.absolute,
          outputPath: outAbs,
          width: spec.width,
          height: spec.height,
          fit: 'cover',
          quality: spec.quality,
          position: selection.cropPosition,
          withoutEnlargement: false,
        });
        if (!(await isWebpFile(outAbs))) {
          throw new Error(`Curated banner output is not a valid WebP: ${rel}`);
        }
        const outMeta = await sharp(outAbs, { failOn: 'error' }).metadata();
        const outData = await fsp.readFile(outAbs);
        written = {
          width: outMeta.width,
          height: outMeta.height,
          bytes: result.bytes,
          sha256: sha256(outData),
        };
      }
      const sourceUrlRedacted = selection.sourceUrl ? redactUrlForReport(selection.sourceUrl) : null;
      sources.push({
        label: slot,
        image: rel,
        sourceType: 'curated-product-gallery',
        productSlug: selection.productSlug,
        productCategory: selection.productCategory,
        role: selection.role,
        galleryPhoto: selection.galleryPhoto,
        curated: true,
        curatedPrefix: selection.prefix,
        sourceSha256: selection.sha256,
        sourceUrl: sourceUrlRedacted,
        sourceWebpRelative: selection.webpRelative,
        sourceDimensions: { width: selection.width, height: selection.height },
        sourceAspect: Number(selection.aspect.toFixed(4)),
        cropPosition: selection.cropPosition,
        width: written.width,
        height: written.height,
        bytes: written.bytes,
        outputSha256: written.sha256,
        fallback: false,
      });
      curatedBannerOutputs.push({
        shop,
        slot,
        prefix: selection.prefix,
        sourceFile: `gallery/${selection.filename}`,
        sourceSha256: selection.sha256,
        sourceUrl: sourceUrlRedacted,
        productSlug: selection.productSlug,
        productCategory: selection.productCategory,
        role: selection.role,
        sourceWidth: selection.width,
        sourceHeight: selection.height,
        cropPosition: selection.cropPosition,
        output: rel,
        width: written.width,
        height: written.height,
        bytes: written.bytes,
        outputSha256: written.sha256,
      });
    }

    const orderedSources = BANNER_ROLES.map((role) => sources.find((entry) => entry.label === role));
    bannerSources[shop] = orderedSources;
    banners[shop] = orderedSources.map((entry) => entry.image);

    if (!dryRun) {
      const bannerDir = path.join(paths.readyDir, 'banners', shop);
      const directoryNames = await fsp.readdir(bannerDir).catch(() => []);
      const webpFiles = directoryNames.filter((name) => name.toLowerCase().endsWith('.webp')).sort();
      const expectedFiles = BANNER_ROLES.map((role) => `${role}.webp`).sort();
      const missingFiles = expectedFiles.filter((name) => !webpFiles.includes(name));
      if (banners[shop].length !== BANNER_ROLES.length || missingFiles.length > 0) {
        throw new Error(`Banner asset verification failed for ${shop}: expected six WebP files (${expectedFiles.join(', ')}); missing: ${missingFiles.join(', ') || 'none'}.`);
      }
      const files = [];
      for (const source of orderedSources) {
        const abs = path.join(paths.readyDir, ...source.image.split('/'));
        const meta = await sharp(abs, { failOn: 'error' }).metadata();
        const stat = await fsp.stat(abs);
        files.push({
          file: source.image,
          format: meta.format,
          width: meta.width,
          height: meta.height,
          bytes: stat.size,
        });
      }
      bannerAssetChecks.push({
        shop,
        expected: BANNER_ROLES.length,
        verified: banners[shop].length,
        directoryWebpFiles: webpFiles,
        files,
      });
    } else {
      bannerAssetChecks.push({
        shop,
        expected: BANNER_ROLES.length,
        verified: banners[shop].length,
        directoryWebpFiles: BANNER_ROLES.map((role) => `${role}.webp`).sort(),
        files: [],
      });
    }
  }

  const heroOriginalsAfter = {};
  for (const shop of SHOP_SLUGS) {
    const heroSource = heroOriginalsBefore[shop].absolute;
    const bytes = await fsp.readFile(heroSource);
    heroOriginalsAfter[shop] = sha256(bytes);
  }
  for (const shop of SHOP_SLUGS) {
    if (heroOriginalsAfter[shop] !== heroOriginalsBefore[shop].sha256) {
      throw new Error(`Approved hero original PNG changed unexpectedly for ${shop}.`);
    }
  }

  const catalogBytesAfter = await fsp.readFile(paths.catalogPath);
  const catalogShaAfter = sha256(catalogBytesAfter);
  if (catalogShaAfter !== catalogShaBefore) {
    throw new Error('ready/catalog.json changed unexpectedly; enrichment must remain untouched.');
  }

  if (!dryRun) {
    report.bannerSources = bannerSources;
    report.bannerWarnings = [];
    report.bannerAssetChecks = bannerAssetChecks;
    report.curatedBannerSelections = resolvedList;
    report.curatedBannerPrefixes = CURATED_BANNER_PREFIXES;
    report.curatedHeroSpec = CURATED_HERO_SPEC;
    report.generatedAt = generatedAt;
    report.updatedAt = generatedAt;

    const referencedFiles = Array.isArray(report.referencedFiles) ? report.referencedFiles : [];
    let referencedBytes = 0;
    for (const entry of referencedFiles) {
      if (!entry || typeof entry.relative !== 'string') continue;
      const abs = path.resolve(paths.readyDir, ...entry.relative.split('/'));
      const stat = await fsp.stat(abs).catch(() => null);
      if (stat && stat.isFile()) {
        entry.bytes = stat.size;
        referencedBytes += stat.size;
      }
    }
    if (report.catalogStats && typeof report.catalogStats === 'object') {
      if (referencedFiles.length > 0) {
        report.catalogStats.referencedFiles = referencedFiles.length;
        report.catalogStats.referencedBytes = referencedBytes;
      }
      report.catalogStats.bannerAssetsVerifiedPerShop = Object.fromEntries(
        SHOP_SLUGS.map((shop) => [shop, banners[shop].length]),
      );
    }

    report.curation = {
      tool: 'tools/uniqlo/media-curate.mjs',
      generatedAt,
      elapsedMs: Date.now() - startedAt,
      dryRun: false,
      catalogFile: 'ready/catalog.json',
      catalogUntouched: true,
      catalogSha256Before: catalogShaBefore,
      catalogSha256After: catalogShaAfter,
      catalogBytes: catalogBytesBefore.length,
      previousReportGeneratedAt,
      heroOriginalPngs: Object.fromEntries(SHOP_SLUGS.map((shop) => [shop, {
        source: heroOriginalsBefore[shop].source,
        width: heroOriginalsBefore[shop].width,
        height: heroOriginalsBefore[shop].height,
        sha256: heroOriginalsBefore[shop].sha256,
        modified: false,
      }])),
      heroOriginalPngsUnmodified: true,
      heroSpec: CURATED_HERO_SPEC,
      heroOutputs,
      heroFaceChecks,
      curatedBannerPrefixes: CURATED_BANNER_PREFIXES,
      curatedBanners: curatedBannerOutputs,
      curatedBannerWarnings: [],
      reportFilesUpdated: [
        'ready/media-report.json',
        fs.existsSync(paths.assemblyReportPath) ? 'cache/media/assembly-report.json' : null,
      ].filter(Boolean),
      noNetwork: true,
      noCatalogRegeneration: true,
    };

    await writeJsonAtomic(paths.readyReportPath, report);
    if (fs.existsSync(paths.assemblyReportPath)) {
      await writeJsonAtomic(paths.assemblyReportPath, report);
    }
  }

  return {
    dryRun,
    generatedAt,
    bannerSources,
    banners,
    bannerAssetChecks,
    curatedBannerSelections: resolvedList,
    curatedBannerOutputs,
    heroOutputs,
    heroFaceChecks,
    catalogSha256Before: catalogShaBefore,
    catalogSha256After: catalogShaAfter,
    catalogUntouched: catalogShaBefore === catalogShaAfter,
    heroOriginalsUnmodified: true,
    report,
    paths,
    log,
  };
}

function printHelp() {
  console.log(`Usage: node tools/uniqlo/media-curate.mjs [options]

Applies curated gallery banner selections and the 4:3 hero render crop to an
existing ready/ output WITHOUT modifying ready/catalog.json, enrich-report.json,
items/, originals/, or gallery/.

Options:
  --base-dir <dir>   Base directory (default: backend/storage/app/uniqlo-vn)
  --dry-run          Resolve curated assets and run checks without writing files
  --quiet            Suppress progress logs
  --help             Show this help

Curated gallery SHA prefixes:
  nep-studio: promo1 e964b67c, promo2 da88b980, look1 4d7c8aba, look2 64a38497, look3 c854a144
  nhip-daily: promo1 626581b6, promo2 45f6cfc2, look1 2ecf050e, look2 88990418, look3 cf0cdc89

Outputs:
  ready/banners/<shop>/<slot>.webp   curated banners (portrait people cropped top)
  ready/banners/<shop>/hero.webp     1600x1200 (4:3) crop right from approved PNG
  ready/media-report.json            updated banner sources, checks, shortcuts
  cache/media/assembly-report.json   mirrored report when present
No network access. Original approved hero PNGs are only read.`);
}

function printSummary(result) {
  console.log('[curate] summary');
  console.log(`  dry run: ${result.dryRun ? 'yes' : 'no'}; curated banners: ${result.curatedBannerSelections.length}; hero recrops: 2`);
  for (const entry of result.curatedBannerSelections) {
    console.log(`  ${entry.shop} ${entry.slot}: ${entry.prefix} -> ${entry.file} (${entry.role}, ${entry.width}x${entry.height})`);
  }
  for (const shop of SHOP_SLUGS) {
    const hero = result.heroOutputs[shop];
    const check = result.heroFaceChecks[shop];
    console.log(`  ${shop} hero: ${hero.width}x${hero.height} crop=${hero.cropPosition}; faceNotClipped=${hero.faceNotClipped}; headBandMargins=${JSON.stringify(check.headBandMargins)}`);
  }
  console.log(`  catalog untouched: ${result.catalogUntouched ? 'yes' : 'no'} (sha256 ${result.catalogSha256Before.slice(0, 12)}...)`);
  console.log(`  ready report: ${displayPath(result.paths.readyReportPath)}`);
}

async function main() {
  let options;
  try {
    options = parseArgs(process.argv.slice(2), {
      booleans: ['help', 'quiet', 'dry-run'],
      strings: ['base-dir'],
      defaults: {},
    });
  } catch (error) {
    console.error(`[curate] ${error.message}`);
    process.exitCode = 1;
    return;
  }
  if (options.help) {
    printHelp();
    return;
  }
  try {
    const result = await runCurate({
      baseDir: options.baseDir,
      dryRun: Boolean(options.dryRun),
      quiet: Boolean(options.quiet),
    });
    if (!options.quiet) printSummary(result);
    if (!result.catalogUntouched) {
      console.error('[curate] ready/catalog.json changed unexpectedly.');
      process.exitCode = 1;
    }
  } catch (error) {
    console.error(`[curate] ${error.message}`);
    process.exitCode = 1;
  }
}

if (isMainModule(import.meta.url)) {
  await main();
}

#!/usr/bin/env node
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import {
  DEFAULT_BASE_DIR,
  ALLOWED_IMAGE_HOSTS,
  ALLOWED_IMAGE_PATH_PREFIXES,
  USER_AGENT,
  ROBOTS_TOKEN,
  WEBP_SPECS,
  PolicyError,
  resolvePaths,
  displayPath,
  loadSelectionAndItems,
  colorGroupsForItem,
  extractGalleryEntries,
  buildGalleryCandidates,
  normalizeAllowedImageUrl,
  isRobotsAllowed,
  createRateLimiter,
  fetchImageResource,
  fetchRobotsPolicy,
  robotsSummary,
  extensionForFormat,
  writeFileAtomic,
  writeJsonAtomic,
  readJsonOrNull,
  ensureDir,
  isPathInside,
  isWebpFile,
  writeWebp,
  nowIso,
  parseArgs,
  isMainModule,
  redactUrlForReport,
} from './media-lib.mjs';

async function loadCacheState(paths) {
  await ensureDir(paths.originalsDir);
  await ensureDir(paths.readyDir);
  const urlsRaw = await readJsonOrNull(paths.urlsPath);
  const originalsRaw = await readJsonOrNull(paths.originalsIndexPath);
  const previousManifest = await readJsonOrNull(paths.manifestPath);
  return {
    urls: urlsRaw && typeof urlsRaw === 'object' && !Array.isArray(urlsRaw) ? urlsRaw : {},
    originals: originalsRaw && typeof originalsRaw === 'object' && !Array.isArray(originalsRaw) ? originalsRaw : {},
    previousManifest: previousManifest && typeof previousManifest === 'object' ? previousManifest : null,
  };
}

async function cachedOriginal(paths, originals, sha) {
  if (typeof sha !== 'string') return null;
  const entry = originals[sha];
  if (!entry || typeof entry.relativePath !== 'string') return null;
  const absolute = path.resolve(paths.baseDir, ...entry.relativePath.split('/'));
  if (!isPathInside(paths.baseDir, absolute)) return null;
  const stat = await fsp.stat(absolute).catch(() => null);
  if (!stat || !stat.isFile() || stat.size < 1) return null;
  return { entry, absolute };
}

export async function runDownload(options = {}) {
  const baseDir = path.resolve(options.baseDir || DEFAULT_BASE_DIR);
  const delayMs = Number.isFinite(Number(options.delayMs)) ? Math.max(0, Number(options.delayMs)) : 750;
  const maxAttempts = Number.isFinite(Number(options.maxAttempts))
    ? Math.max(1, Math.min(5, Number(options.maxAttempts)))
    : 3;
  const partial = Boolean(options.partial);
  const quiet = Boolean(options.quiet);
  const log = quiet ? () => {} : (message) => console.log(`[download] ${message}`);
  const startedAt = Date.now();
  const paths = resolvePaths(baseDir);

  const data = await loadSelectionAndItems(baseDir, { partial });
  const {
    selected,
    selectedRows,
    skippedRows,
    rows,
    pendingRows = [],
    itemErrors = [],
  } = data;

  const plans = [];
  const invalidUrls = [];
  const taskUrls = new Map();
  const addUrl = (raw, context) => {
    try {
      const normalized = normalizeAllowedImageUrl(raw);
      if (!taskUrls.has(normalized.url)) {
        taskUrls.set(normalized.url, {
          url: normalized.url,
          sanitized: normalized.sanitized,
          hostname: normalized.hostname,
        });
      }
      return normalized.url;
    } catch (error) {
      invalidUrls.push({
        ...context,
        url: typeof raw === 'string' ? raw : String(raw ?? ''),
        error: error.message,
      });
      return null;
    }
  };

  for (const { row, item } of selected) {
    const groups = colorGroupsForItem(item);
    const explicitEntries = extractGalleryEntries(item);
    const { explicitCount, combined } = buildGalleryCandidates(item, groups, explicitEntries);
    const colors = groups.map((group) => ({
      color: group.color,
      colorSlug: group.colorSlug,
      hex: group.hex,
      imageUrl: group.imageUrl || null,
      normalizedUrl: group.imageUrl
        ? addUrl(group.imageUrl, { product: row.slug, color: group.color, field: 'imageUrl' })
        : null,
      variants: group.variantCount,
      skus: group.variants
        .map((variant) => (typeof variant.sku === 'string' ? variant.sku.trim() : ''))
        .filter(Boolean),
      imageUrlMismatch: group.imageUrlMismatch,
    }));
    const gallery = combined.map((entry) => ({
      rawUrl: entry.url,
      normalizedUrl: addUrl(entry.url, {
        product: row.slug,
        field: 'gallery',
        kind: entry.kind,
      }),
      explicit: entry.explicit,
      hint: entry.hint,
      kind: entry.kind,
    }));
    plans.push({
      slug: row.slug,
      name: item.name,
      category: row.category,
      colors,
      gallery,
      explicitGalleryCount: explicitCount,
      variantsPlanned: item.variants.length,
    });
  }

  if (invalidUrls.length > 0) {
    const lines = invalidUrls
      .slice(0, 50)
      .map((entry) => `- ${entry.product ?? '?'}${entry.color ? ` / ${entry.color}` : ''} (${entry.field ?? 'url'}): ${redactUrlForReport(entry.url)} -> ${entry.error}`);
    const suffix = invalidUrls.length > 50 ? `\n... and ${invalidUrls.length - 50} more` : '';
    throw new PolicyError(
      `Refusing to fetch ${invalidUrls.length} image URL(s) outside the UNIQLO official image allowlist (${ALLOWED_IMAGE_HOSTS.join(', ')} ${ALLOWED_IMAGE_PATH_PREFIXES.join(', ')}):\n${lines.join('\n')}${suffix}`,
      invalidUrls.slice(0, 100),
    );
  }

  const cache = await loadCacheState(paths);
  const { urls, originals } = cache;
  const rateLimiter = createRateLimiter(delayMs);
  const counts = {
    plannedUrls: taskUrls.size,
    fetched: 0,
    cached: 0,
    missing: 0,
    failed: 0,
    denied: 0,
    unprocessed: 0,
  };
  const results = new Map();
  const robotsEntries = [];
  let stop = null;
  let successesSinceFlush = 0;
  let progressPhase = 'download';
  let progressLastEvent = 'init';
  let progressCurrentUrl = null;

  const flushCache = async () => {
    await writeJsonAtomic(paths.originalsIndexPath, originals);
    await writeJsonAtomic(paths.urlsPath, urls);
    successesSinceFlush = 0;
  };

  const buildProgress = (extra = {}) => ({
    phase: extra.phase || progressPhase,
    updatedAt: nowIso(),
    startedAt: new Date(startedAt).toISOString(),
    elapsedMs: Date.now() - startedAt,
    partial,
    complete: Boolean(extra.complete),
    selection: {
      selectionRows: rows.length,
      selectedProducts: selectedRows.length,
      skippedRows: skippedRows.length,
      itemsReady: selected.length,
      pendingItems: pendingRows.length,
      itemErrors: itemErrors.length,
    },
    pendingItems: pendingRows.map((row) => row.slug),
    itemErrors,
    urls: {
      planned: taskUrls.size,
      processed: results.size,
      fetched: counts.fetched,
      cached: counts.cached,
      missing: counts.missing,
      failed: counts.failed,
      denied: counts.denied,
      unprocessed: counts.unprocessed,
      currentUrl: progressCurrentUrl,
    },
    lastEvent: extra.lastEvent || progressLastEvent,
    products: {
      planned: plans.length,
      processed: Number.isInteger(extra.productsProcessed) ? extra.productsProcessed : 0,
      mainImagesOk: extra.mainImagesOk ?? 0,
      mainImagesMissing: extra.mainImagesMissing ?? 0,
      galleryEntriesOk: extra.galleryEntriesOk ?? 0,
      galleryEntriesMissing: extra.galleryEntriesMissing ?? 0,
      galleryWebpsWritten: extra.galleryWebpsWritten ?? 0,
    },
    stopped: stop,
  });

  const writeProgress = async (extra = {}) => {
    const payload = buildProgress(extra);
    await writeJsonAtomic(paths.progressPath, payload);
    await writeJsonAtomic(paths.readyProgressPath, payload);
  };

  const allTasksCached = taskUrls.size > 0 && [...taskUrls.keys()].every((url) => {
    const entry = urls[url];
    if (!entry || entry.status !== 'ok' || typeof entry.sha256 !== 'string') return false;
    const original = originals[entry.sha256];
    if (!original || typeof original.relativePath !== 'string') return false;
    const absolute = path.resolve(paths.baseDir, ...original.relativePath.split('/'));
    return isPathInside(paths.baseDir, absolute) && fs.existsSync(absolute);
  });

  if (taskUrls.size > 0 && !allTasksCached) {
    for (const host of ALLOWED_IMAGE_HOSTS) {
      const robotsEntry = await fetchRobotsPolicy(host, { rateLimiter, maxAttempts, log });
      robotsEntries.push(robotsEntry);
      if (!robotsEntry.allowed) {
        stop = {
          phase: 'robots',
          reason: robotsEntry.reason,
          host,
          httpStatus: robotsEntry.status,
          error: robotsEntry.error ?? null,
        };
        break;
      }
    }
  }
  const allowedHostEntry = robotsEntries.find((entry) => entry.allowed) || null;
  const robotsGuard = (url) => {
    const normalized = normalizeAllowedImageUrl(url);
    const entry = robotsEntries.find((item) => item.host === normalized.hostname);
    if (!entry) return { allowed: false, rule: null };
    if (!entry.allowed) return { allowed: false, rule: entry.reason };
    if (!entry.parsed) return { allowed: true, rule: null };
    const check = isRobotsAllowed(entry.parsed, normalized.pathAndQuery, USER_AGENT);
    return { allowed: check.allowed, rule: check.rule };
  };

  progressLastEvent = stop ? 'robots-stopped' : (allTasksCached && taskUrls.size > 0 ? 'all-cached' : 'robots-ready');
  await writeProgress({ lastEvent: progressLastEvent });

  const processTask = async (task) => {
    const cachedUrl = urls[task.url];
    if (cachedUrl && cachedUrl.status === 'ok' && typeof cachedUrl.sha256 === 'string') {
      const cached = await cachedOriginal(paths, originals, cachedUrl.sha256);
      if (cached) {
        results.set(task.url, {
          status: 'ok',
          cached: true,
          sha256: cachedUrl.sha256,
          original: cached.entry,
          originalAbsolute: cached.absolute,
          url: task.url,
        });
        counts.cached += 1;
        progressLastEvent = 'cached';
        return;
      }
    }
    const normalized = normalizeAllowedImageUrl(task.url);
    if (allowedHostEntry && allowedHostEntry.parsed) {
      const check = isRobotsAllowed(allowedHostEntry.parsed, normalized.pathAndQuery, USER_AGENT);
      if (!check.allowed) {
        results.set(task.url, {
          status: 'blocked',
          reason: 'robots-disallow',
          rule: check.rule,
          url: task.url,
        });
        counts.denied += 1;
        stop = {
          phase: 'robots',
          reason: 'robots-disallow',
          url: task.url,
          rule: check.rule,
        };
        progressLastEvent = 'robots-disallow';
        return;
      }
    }
    const response = await fetchImageResource(task.url, {
      rateLimiter,
      maxAttempts,
      robotsGuard,
      log,
    });
    if (response.status === 'ok') {
      const ext = extensionForFormat(response.format);
      const relativePath = `cache/media/originals/${response.sha256}.${ext}`;
      const absolutePath = path.join(paths.originalsDir, `${response.sha256}.${ext}`);
      const existing = await fsp.stat(absolutePath).catch(() => null);
      if (!existing || !existing.isFile() || existing.size !== response.bytes) {
        await writeFileAtomic(absolutePath, response.buffer);
      }
      if (!originals[response.sha256]) {
        originals[response.sha256] = {
          sha256: response.sha256,
          format: response.format,
          ext,
          width: response.width,
          height: response.height,
          bytes: response.bytes,
          contentType: response.contentType,
          relativePath,
          fetchedAt: nowIso(),
        };
      }
      urls[task.url] = {
        status: 'ok',
        sha256: response.sha256,
        httpStatus: response.httpStatus,
        contentType: response.contentType,
        fetchedAt: nowIso(),
      };
      results.set(task.url, {
        status: 'ok',
        cached: false,
        sha256: response.sha256,
        original: originals[response.sha256],
        originalAbsolute: absolutePath,
        url: task.url,
        finalUrl: response.url,
      });
      counts.fetched += 1;
      successesSinceFlush += 1;
      if (successesSinceFlush >= 5) await flushCache();
      progressLastEvent = 'fetched';
      return;
    }
    if (response.status === 'missing') {
      results.set(task.url, {
        status: 'missing',
        httpStatus: response.httpStatus,
        reason: response.reason,
        url: task.url,
      });
      counts.missing += 1;
      progressLastEvent = 'missing';
      return;
    }
    if (response.status === 'denied' || response.status === 'blocked') {
      results.set(task.url, {
        status: response.status,
        reason: response.reason,
        httpStatus: response.httpStatus ?? null,
        error: response.error ?? null,
        url: task.url,
      });
      counts.denied += 1;
      stop = {
        phase: 'fetch',
        reason: response.reason || response.status,
        status: response.status,
        url: task.url,
        httpStatus: response.httpStatus ?? null,
        error: response.error ?? null,
      };
      progressLastEvent = 'stopped';
      return;
    }
    results.set(task.url, {
      status: 'failed',
      reason: response.reason,
      httpStatus: response.httpStatus ?? null,
      error: response.error ?? null,
      url: task.url,
    });
    counts.failed += 1;
    progressLastEvent = 'failed';
  };

  if (!stop) {
    for (const task of taskUrls.values()) {
      if (stop) {
        results.set(task.url, { status: 'unprocessed', url: task.url });
        counts.unprocessed += 1;
        progressLastEvent = 'unprocessed';
        await writeProgress({ lastEvent: progressLastEvent });
        continue;
      }
      progressCurrentUrl = task.sanitized;
      await processTask(task);
      await writeProgress({ lastEvent: progressLastEvent });
    }
    await flushCache();
  } else {
    for (const task of taskUrls.values()) {
      results.set(task.url, { status: 'unprocessed', url: task.url });
      counts.unprocessed += 1;
    }
  }
  progressPhase = 'convert';
  await writeProgress({ phase: progressPhase, lastEvent: stop ? 'urls-stopped' : 'urls-done' });

  const prevManifest = cache.previousManifest;
  const prevColorByKey = new Map();
  const prevGalleryBySha = new Map();
  if (prevManifest && prevManifest.products && typeof prevManifest.products === 'object') {
    for (const product of Object.values(prevManifest.products)) {
      if (!product || typeof product !== 'object') continue;
      for (const color of Array.isArray(product.colors) ? product.colors : []) {
        if (color && color.status === 'ok' && typeof color.colorSlug === 'string') {
          prevColorByKey.set(`${product.slug}:${color.colorSlug}`, color);
        }
      }
      for (const gallery of Array.isArray(product.gallery) ? product.gallery : []) {
        if (gallery && gallery.status === 'ok' && typeof gallery.sourceSha256 === 'string') {
          prevGalleryBySha.set(gallery.sourceSha256, gallery);
        }
      }
    }
  }

  const processedGallery = new Map();
  const productEntries = {};
  const missingMain = [];
  const missingGallery = [];
  const warnings = [];
  const productsWithoutExplicitGallery = [];
  let productImagesOk = 0;
  let productImagesReused = 0;
  let productImagesBytes = 0;
  let galleryWebpsWritten = 0;
  let galleryEntriesOk = 0;
  let variantsPlanned = 0;
  let plansProcessed = 0;

  for (const plan of plans) {
    variantsPlanned += plan.variantsPlanned;
    if (plan.colors.some((color) => color.imageUrlMismatch)) {
      const colorNames = plan.colors.filter((color) => color.imageUrlMismatch).map((color) => color.color);
      warnings.push({
        type: 'color-image-url-mismatch',
        product: plan.slug,
        colors: colorNames,
        detail: 'Variants sharing a color carried different imageUrl values; the first imageUrl was used as the color main photo.',
      });
    }
    if (plan.explicitGalleryCount === 0) {
      productsWithoutExplicitGallery.push(plan.slug);
    }
    const colors = [];
    for (const group of plan.colors) {
      if (!group.normalizedUrl) {
        missingMain.push({
          product: plan.slug,
          category: plan.category,
          color: group.color,
          variants: group.variants,
          url: null,
          status: 'missing',
          reason: group.imageUrl ? 'disallowed-or-invalid-url' : 'missing imageUrl',
        });
        colors.push({
          color: group.color,
          colorSlug: group.colorSlug,
          hex: group.hex,
          imageUrl: group.imageUrl || null,
          variants: group.variants,
          status: 'missing',
          reason: group.imageUrl ? 'disallowed-or-invalid-url' : 'missing imageUrl',
        });
        continue;
      }
      const result = results.get(group.normalizedUrl);
      if (!result || result.status !== 'ok') {
        const status = result ? result.status : 'unprocessed';
        missingMain.push({
          product: plan.slug,
          category: plan.category,
          color: group.color,
          variants: group.variants,
          url: group.normalizedUrl,
          status,
          httpStatus: result ? result.httpStatus ?? null : null,
          reason: result ? result.reason ?? null : null,
          error: result ? result.error ?? null : null,
        });
        colors.push({
          color: group.color,
          colorSlug: group.colorSlug,
          hex: group.hex,
          imageUrl: group.normalizedUrl,
          variants: group.variants,
          status,
        });
        continue;
      }
      const sha = result.sha256;
      const originalEntry = originals[sha];
      if (!originalEntry || typeof originalEntry.relativePath !== 'string') {
        missingMain.push({
          product: plan.slug,
          category: plan.category,
          color: group.color,
          variants: group.variants,
          url: group.normalizedUrl,
          status: 'failed',
          reason: 'original-cache-missing',
        });
        colors.push({
          color: group.color,
          colorSlug: group.colorSlug,
          hex: group.hex,
          imageUrl: group.normalizedUrl,
          variants: group.variants,
          status: 'failed',
          reason: 'original-cache-missing',
        });
        continue;
      }
      const origAbs = path.resolve(paths.baseDir, ...originalEntry.relativePath.split('/'));
      const relWebp = `products/${plan.slug}/${group.colorSlug}.webp`;
      const outAbs = path.resolve(paths.readyDir, ...relWebp.split('/'));
      const prev = prevColorByKey.get(`${plan.slug}:${group.colorSlug}`);
      let reused = false;
      let meta;
      if (
        prev
        && prev.sourceSha256 === sha
        && prev.webpRelative === relWebp
        && (await isWebpFile(outAbs))
      ) {
        const stat = await fsp.stat(outAbs);
        meta = { width: prev.width, height: prev.height, bytes: stat.size };
        reused = true;
      } else {
        try {
          const written = await writeWebp({
            source: origAbs,
            outputPath: outAbs,
            width: WEBP_SPECS.product.width,
            height: WEBP_SPECS.product.height,
            fit: 'inside',
            quality: WEBP_SPECS.product.quality,
            withoutEnlargement: true,
          });
          meta = { width: written.width, height: written.height, bytes: written.bytes };
        } catch (error) {
          warnings.push({
            type: 'product-webp-conversion-error',
            product: plan.slug,
            color: group.color,
            error: error.message,
          });
          missingMain.push({
            product: plan.slug,
            category: plan.category,
            color: group.color,
            variants: group.variants,
            url: group.normalizedUrl,
            status: 'failed',
            reason: 'conversion-error',
            error: error.message,
          });
          colors.push({
            color: group.color,
            colorSlug: group.colorSlug,
            hex: group.hex,
            imageUrl: group.normalizedUrl,
            variants: group.variants,
            status: 'failed',
            reason: 'conversion-error',
          });
          continue;
        }
      }
      const stat = await fsp.stat(outAbs);
      colors.push({
        color: group.color,
        colorSlug: group.colorSlug,
        hex: group.hex,
        imageUrl: group.normalizedUrl,
        variants: group.variants,
        skus: group.skus,
        status: 'ok',
        sourceSha256: sha,
        originalRelative: originalEntry.relativePath,
        webpRelative: relWebp,
        width: meta.width,
        height: meta.height,
        bytes: stat.size,
      });
      productImagesOk += 1;
      productImagesBytes += stat.size;
      if (reused) productImagesReused += 1;
    }

    const gallery = [];
    const seenShas = new Set();
    const seenUrls = new Set();
    for (const entry of plan.gallery) {
      if (!entry.normalizedUrl) {
        missingGallery.push({
          product: plan.slug,
          url: entry.rawUrl ?? null,
          kind: entry.kind,
          explicit: entry.explicit,
          status: 'invalid',
        });
        continue;
      }
      if (seenUrls.has(entry.normalizedUrl)) continue;
      seenUrls.add(entry.normalizedUrl);
      const result = results.get(entry.normalizedUrl);
      if (!result || result.status !== 'ok') {
        const status = result ? result.status : 'unprocessed';
        missingGallery.push({
          product: plan.slug,
          url: entry.normalizedUrl,
          kind: entry.kind,
          explicit: entry.explicit,
          status,
          httpStatus: result ? result.httpStatus ?? null : null,
          reason: result ? result.reason ?? null : null,
          error: result ? result.error ?? null : null,
        });
        gallery.push({
          url: entry.normalizedUrl,
          kind: entry.kind,
          explicit: entry.explicit,
          status,
        });
        continue;
      }
      const sha = result.sha256;
      if (seenShas.has(sha)) continue;
      seenShas.add(sha);
      const originalEntry = originals[sha];
      if (!originalEntry || typeof originalEntry.relativePath !== 'string') {
        missingGallery.push({
          product: plan.slug,
          url: entry.normalizedUrl,
          kind: entry.kind,
          explicit: entry.explicit,
          status: 'failed',
          reason: 'original-cache-missing',
        });
        continue;
      }
      const origAbs = path.resolve(paths.baseDir, ...originalEntry.relativePath.split('/'));
      const relWebp = `gallery/${sha}.webp`;
      const outAbs = path.resolve(paths.readyDir, ...relWebp.split('/'));
      let meta = processedGallery.get(sha);
      if (!meta) {
        const prevGallery = prevGalleryBySha.get(sha);
        if (
          prevGallery
          && prevGallery.webpRelative === relWebp
          && (await isWebpFile(outAbs))
        ) {
          const stat = await fsp.stat(outAbs);
          meta = {
            webpRelative: relWebp,
            width: prevGallery.width,
            height: prevGallery.height,
            bytes: stat.size,
            sourceSha256: sha,
          };
        } else {
          try {
            const written = await writeWebp({
              source: origAbs,
              outputPath: outAbs,
              width: WEBP_SPECS.gallery.width,
              height: WEBP_SPECS.gallery.height,
              fit: 'inside',
              quality: WEBP_SPECS.gallery.quality,
              withoutEnlargement: true,
            });
            meta = {
              webpRelative: relWebp,
              width: written.width,
              height: written.height,
              bytes: written.bytes,
              sourceSha256: sha,
            };
            galleryWebpsWritten += 1;
          } catch (error) {
            warnings.push({
              type: 'gallery-webp-conversion-error',
              product: plan.slug,
              url: entry.normalizedUrl,
              error: error.message,
            });
            missingGallery.push({
              product: plan.slug,
              url: entry.normalizedUrl,
              kind: entry.kind,
              explicit: entry.explicit,
              status: 'failed',
              reason: 'conversion-error',
              error: error.message,
            });
            continue;
          }
        }
        processedGallery.set(sha, meta);
      }
      galleryEntriesOk += 1;
      gallery.push({
        url: entry.normalizedUrl,
        kind: entry.kind,
        explicit: entry.explicit,
        status: 'ok',
        sourceSha256: sha,
        originalRelative: originalEntry.relativePath,
        webpRelative: meta.webpRelative,
        width: meta.width,
        height: meta.height,
        bytes: meta.bytes,
        aspect: Number((meta.width / meta.height).toFixed(4)),
      });
    }

    productEntries[plan.slug] = {
      slug: plan.slug,
      name: plan.name,
      category: plan.category,
      explicitGalleryCount: plan.explicitGalleryCount,
      colors,
      gallery,
    };
    plansProcessed += 1;
    await writeProgress({
      phase: 'convert',
      lastEvent: 'product-converted',
      productsProcessed: plansProcessed,
      mainImagesOk: productImagesOk,
      mainImagesMissing: missingMain.length,
      galleryEntriesOk,
      galleryEntriesMissing: missingGallery.length,
      galleryWebpsWritten,
    });
  }

  const prevProducts = prevManifest && prevManifest.products && typeof prevManifest.products === 'object'
    ? prevManifest.products
    : {};
  const mergedProducts = {};
  const productOrder = [];
  for (const row of selectedRows) {
    if (productEntries[row.slug]) {
      mergedProducts[row.slug] = productEntries[row.slug];
      productOrder.push(row.slug);
    } else if (prevProducts[row.slug]) {
      mergedProducts[row.slug] = prevProducts[row.slug];
      productOrder.push(row.slug);
    }
  }

  const originalsCount = Object.keys(originals).length;
  const originalsBytes = Object.values(originals).reduce(
    (sum, entry) => sum + (Number.isFinite(entry.bytes) ? entry.bytes : 0),
    0,
  );
  const galleryUniqueBytes = [...processedGallery.values()].reduce(
    (sum, entry) => sum + (Number.isFinite(entry.bytes) ? entry.bytes : 0),
    0,
  );
  const generatedAt = nowIso();
  const elapsedMs = Date.now() - startedAt;
  const policy = {
    allowedImageHosts: [...ALLOWED_IMAGE_HOSTS],
    allowedImagePathPrefixes: [...ALLOWED_IMAGE_PATH_PREFIXES],
    httpsOnly: true,
    blur: false,
    serial: true,
    delayMs,
    maxAttempts,
    userAgent: USER_AGENT,
    robotsUserAgentToken: ROBOTS_TOKEN,
    redirectPolicy: 'manual; allowlisted host/path only; max 3 redirects',
    cookiePolicy: 'none (credentials omitted)',
  };
  const complete = pendingRows.length === 0 && itemErrors.length === 0 && !stop;
  const stats = {
    selectionRows: rows.length,
    selectedProducts: selectedRows.length,
    skippedSelectionRows: skippedRows.length,
    itemsReady: selected.length,
    pendingItems: pendingRows.length,
    itemErrors: itemErrors.length,
    products: plans.length,
    productsInManifest: productOrder.length,
    complete,
    variantsPlanned,
    colorsPlanned: plans.reduce((sum, plan) => sum + plan.colors.length, 0),
    galleryCandidatesPlanned: plans.reduce((sum, plan) => sum + plan.gallery.length, 0),
    uniqueUrlsPlanned: counts.plannedUrls,
    urlsFetched: counts.fetched,
    urlsFromCache: counts.cached,
    urlsMissing: counts.missing,
    urlsFailed: counts.failed,
    urlsDeniedOrBlocked: counts.denied,
    urlsUnprocessed: counts.unprocessed,
    originalsStored: originalsCount,
    originalsBytes,
    productMainImagesOk: productImagesOk,
    productMainImagesReusedFromCache: productImagesReused,
    productMainImagesMissing: missingMain.length,
    productMainImagesBytes: productImagesBytes,
    galleryUniqueWebps: processedGallery.size,
    galleryUniqueBytes,
    galleryWebpsWrittenThisRun: galleryWebpsWritten,
    galleryEntriesOk,
    galleryEntriesMissing: missingGallery.length,
    productsWithoutExplicitGallery: productsWithoutExplicitGallery.length,
  };
  const robots = robotsEntries.map(robotsSummary);
  const manifestSelection = {
    selectionFile: 'selection.json',
    itemsDirectory: 'items/',
    selectionRows: rows.length,
    selectedProducts: selectedRows.length,
    skippedRows: skippedRows.length,
    itemsReady: selected.length,
    pendingItems: pendingRows.length,
    itemErrors: itemErrors.length,
    productOrder,
  };

  const manifest = {
    version: 1,
    phase: 'download',
    generatedAt,
    partial,
    complete,
    policy,
    pathRoots: {
      originalRelative: 'baseDir (e.g. cache/media/originals/<sha256>.<ext>)',
      webpRelative: 'ready/ (e.g. products/<slug>/<color>.webp)',
    },
    selection: manifestSelection,
    pendingItems: pendingRows.map((row) => row.slug),
    itemErrors,
    stats,
    stopped: stop,
    robots,
    products: mergedProducts,
  };
  const report = {
    phase: 'download',
    generatedAt,
    elapsedMs,
    partial,
    complete,
    policy,
    selection: manifestSelection,
    pendingItems: pendingRows.map((row) => row.slug),
    itemErrors,
    stats,
    robots,
    stopped: stop,
    missing: {
      main: missingMain,
      gallery: missingGallery,
      productsWithoutExplicitGallery,
    },
    warnings,
    files: {
      manifest: 'cache/media/manifest.json',
      downloadReport: 'cache/media/report.json',
      readyReport: 'ready/media-report.json',
      progress: 'cache/media/progress.json',
      readyProgress: 'ready/media-progress.json',
      originalsIndex: 'cache/media/originals.json',
      urlCache: 'cache/media/urls.json',
    },
  };

  await writeJsonAtomic(paths.manifestPath, manifest);
  await writeJsonAtomic(paths.downloadReportPath, report);
  await writeJsonAtomic(paths.readyReportPath, report);
  await writeProgress({
    phase: 'download',
    lastEvent: stop ? 'stopped' : 'finished',
    complete,
    productsProcessed: plansProcessed,
    mainImagesOk: productImagesOk,
    mainImagesMissing: missingMain.length,
    galleryEntriesOk,
    galleryEntriesMissing: missingGallery.length,
    galleryWebpsWritten,
  });

  return {
    manifest,
    report,
    stopped: stop,
    paths,
    pendingItems: pendingRows.length,
    itemErrors,
    complete,
  };
}

function printHelp() {
  console.log(`Usage: node tools/uniqlo/media-download.mjs [options]

Downloads UNIQLO VN product images referenced by the shared selection/items contracts
(storage/app/uniqlo-vn/selection.json + storage/app/uniqlo-vn/items/<slug>.json).

Options:
  --base-dir <dir>      Base directory (default: backend/storage/app/uniqlo-vn)
  --delay-ms <ms>       Serial delay between network requests (default: 750)
  --max-attempts <n>    Retry attempts for transient network/5xx errors, 1-5 (default: 3)
  --partial             Process only items/<slug>.json files that exist; preserve previous
                        manifest entries and report pending items instead of failing
  --help                Show this help

Policy:
  Only HTTPS URLs on image.uniqlo.com under /UQ/ST3/ are allowed. Redirects are
  checked against the same allowlist. Requests are serial, no cookies/credentials,
  robots.txt is checked, and 401/403/429, robots disallow, or HTML responses stop
  the run immediately. Originals are cached under cache/media so reruns resume.
  Progress is written during runs to cache/media/progress.json and
  ready/media-progress.json.`);
}

function printSummary(result) {
  const { report, manifest, stopped } = result;
  const s = report.stats;
  console.log('[download] summary');
  console.log(`  selection rows: ${s.selectionRows}; selected: ${s.selectedProducts}; items ready: ${s.itemsReady}; pending: ${s.pendingItems}; item errors: ${s.itemErrors}; products in manifest: ${s.productsInManifest}`);
  console.log(`  partial run: ${report.partial ? 'yes' : 'no'}; complete items: ${report.complete ? 'yes' : 'no'}; skipped selection rows: ${s.skippedSelectionRows}`);
  console.log(`  colors planned: ${s.colorsPlanned}; variants planned: ${s.variantsPlanned}; unique image URLs: ${s.uniqueUrlsPlanned}`);
  console.log(`  URLs fetched: ${s.urlsFetched}; cached: ${s.urlsFromCache}; missing: ${s.urlsMissing}; failed: ${s.urlsFailed}; denied/blocked: ${s.urlsDeniedOrBlocked}; unprocessed: ${s.urlsUnprocessed}`);
  console.log(`  originals stored: ${s.originalsStored} (${s.originalsBytes} bytes)`);
  console.log(`  product main images ok: ${s.productMainImagesOk} (reused: ${s.productMainImagesReusedFromCache}); missing: ${s.productMainImagesMissing}; bytes: ${s.productMainImagesBytes}`);
  console.log(`  gallery unique webps: ${s.galleryUniqueWebps} (${s.galleryUniqueBytes} bytes; written this run: ${s.galleryWebpsWrittenThisRun}); entries ok: ${s.galleryEntriesOk}; missing entries: ${s.galleryEntriesMissing}`);
  console.log(`  products without explicit gallery URLs: ${s.productsWithoutExplicitGallery}`);
  if (result.itemErrors && result.itemErrors.length > 0) {
    console.log(`  item contract errors: ${result.itemErrors.length}`);
    for (const entry of result.itemErrors.slice(0, 10)) {
      console.log(`    - ${entry.slug}: ${entry.error}`);
    }
  }
  if (stopped) {
    console.log(`  STOPPED: ${stopped.phase} / ${stopped.reason}${stopped.url ? ` -> ${redactUrlForReport(stopped.url)}` : ''}${stopped.httpStatus ? ` (HTTP ${stopped.httpStatus})` : ''}`);
  }
  if (report.missing.main.length > 0) {
    console.log(`  missing main photos: ${report.missing.main.length}`);
    for (const entry of report.missing.main.slice(0, 10)) {
      console.log(`    - ${entry.product} / ${entry.color} [${entry.status}]${entry.httpStatus ? ` HTTP ${entry.httpStatus}` : ''}`);
    }
  }
  if (report.missing.gallery.length > 0) {
    console.log(`  missing gallery images: ${report.missing.gallery.length}`);
    for (const entry of report.missing.gallery.slice(0, 10)) {
      console.log(`    - ${entry.product} [${entry.status}] ${redactUrlForReport(entry.url || '')}`);
    }
  }
  console.log(`  manifest: ${displayPath(result.paths.manifestPath)}`);
  console.log(`  ready report: ${displayPath(result.paths.readyReportPath)}`);
  console.log(`  progress: ${displayPath(result.paths.progressPath)}`);
}

async function main() {
  let options;
  try {
    options = parseArgs(process.argv.slice(2), {
      booleans: ['help', 'quiet', 'partial'],
      strings: ['base-dir', 'delay-ms', 'max-attempts'],
      defaults: {},
    });
  } catch (error) {
    console.error(`[download] ${error.message}`);
    process.exitCode = 1;
    return;
  }
  if (options.help) {
    printHelp();
    return;
  }
  try {
    const result = await runDownload({
      baseDir: options.baseDir,
      delayMs: options.delayMs,
      maxAttempts: options.maxAttempts,
      partial: Boolean(options.partial),
      quiet: Boolean(options.quiet),
    });
    if (!options.quiet) printSummary(result);
    if (result.stopped) {
      console.error('[download] run stopped on access/policy block; remaining URLs were left unprocessed.');
      process.exitCode = 2;
    } else if (result.itemErrors && result.itemErrors.length > 0) {
      console.error(`[download] ${result.itemErrors.length} item contract file(s) could not be processed; see report.`);
      process.exitCode = 1;
    } else if (result.pendingItems > 0) {
      console.log(`[download] partial run: ${result.pendingItems} selected item(s) are not ready yet; rerun --partial when items appear.`);
    }
  } catch (error) {
    console.error(`[download] ${error.message}`);
    if (error instanceof PolicyError && Array.isArray(error.details)) {
      console.error(`[download] rejected URLs: ${error.details.length}`);
    }
    process.exitCode = 1;
  }
}

if (isMainModule(import.meta.url)) {
  await main();
}

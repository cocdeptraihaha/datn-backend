#!/usr/bin/env node
import {
  DEFAULT_BASE_DIR,
  parseArgs,
  resolvePaths,
  displayPath,
  redactUrlForReport,
} from './media-lib.mjs';
import { runDownload } from './media-download.mjs';
import { runCatalog } from './media-catalog.mjs';

function printUsage() {
  console.log(`Usage: node tools/uniqlo/media.mjs <download|catalog|all> [options]

Commands:
  download   Download UNIQLO VN images (selection.json + items/*.json) into
             cache/media/originals and optimized ready/products + ready/gallery
  catalog    Assemble ready/catalog.json, categories, and banners from the
             downloaded manifest (no network access)
  all        Run download, then catalog when the download was not stopped

Options:
  --base-dir <dir>      Base directory (default: backend/storage/app/uniqlo-vn)
  --delay-ms <ms>       Serial delay between image requests (download only; default 750)
  --max-attempts <n>    Transient retry attempts, 1-5 (download only; default 3)
  --partial             Download only items/<slug>.json files that exist; preserve manifest
                        entries and report pending items (catalog runs only once all 75 are ready)
  --quiet               Suppress progress logs
  --help                Show this help

Policy:
  Only public UNIQLO VN image URLs on https://image.uniqlo.com/UQ/ST3/ are
  accepted. Requests are serial, cached, and honor robots.txt; 401/403/429,
  robots disallow, or HTML responses stop the run immediately. No cookies,
  credentials, secrets, or non-official hosts are used. Progress is written to
  cache/media/progress.json and ready/media-progress.json during downloads.`);
}

function printDownloadSummary(result) {
  const s = result.report.stats;
  console.log(`[media] download: items ready=${s.itemsReady}/${s.selectedProducts}, pending=${s.pendingItems}, itemErrors=${s.itemErrors}, complete=${result.complete ? 'yes' : 'no'}`);
  console.log(`[media] download: ${s.products} products processed, ${s.colorsPlanned} colors, ${s.uniqueUrlsPlanned} unique URLs; fetched=${s.urlsFetched}, cached=${s.urlsFromCache}, missing=${s.urlsMissing}, failed=${s.urlsFailed}, denied=${s.urlsDeniedOrBlocked}, unprocessed=${s.urlsUnprocessed}`);
  console.log(`[media] origins: ${s.originalsStored} originals (${s.originalsBytes} bytes); product webps ok=${s.productMainImagesOk}, missing=${s.productMainImagesMissing}; gallery webps=${s.galleryUniqueWebps} (${s.galleryUniqueBytes} bytes)`);
  console.log(`[media] progress file: ${displayPath(result.paths.progressPath)}`);
  if (result.itemErrors && result.itemErrors.length > 0) {
    console.log(`[media] item contract errors: ${result.itemErrors.length}`);
    for (const entry of result.itemErrors.slice(0, 10)) {
      console.log(`  - ${entry.slug}: ${entry.error}`);
    }
  }
  if (result.stopped) {
    const { phase, reason, url, httpStatus } = result.stopped;
    console.log(`[media] STOPPED (${phase}/${reason})${url ? ` at ${redactUrlForReport(url)}` : ''}${httpStatus ? ` HTTP ${httpStatus}` : ''}`);
  }
}

function printCatalogSummary(result) {
  const s = result.report.catalogStats;
  console.log(`[media] catalog: ${s.products} products, ${s.variants} variants, ${s.categories} categories, ${s.referencedFiles} referenced WebP files (${s.referencedBytes} bytes)`);
  console.log(`[media] JS contract: ${result.jsContract.ok ? 'PASS' : `WARN (${result.jsContract.errors.length})`}; banner fallbacks=${result.report.bannerWarnings.length}`);
  console.log(`[media] catalog file: ${displayPath(result.paths.catalogPath)}`);
}

async function main() {
  const argv = process.argv.slice(2);
  if (argv.length === 0 || argv[0] === '--help' || argv[0] === '-h' || argv[0] === 'help') {
    printUsage();
    return;
  }
  const command = argv[0];
  if (!['download', 'catalog', 'all'].includes(command)) {
    console.error(`[media] Unknown command "${command}". Use download, catalog, or all.`);
    process.exitCode = 1;
    return;
  }
  let options;
  try {
    options = parseArgs(argv.slice(1), {
      booleans: ['help', 'quiet', 'partial'],
      strings: ['base-dir', 'delay-ms', 'max-attempts'],
      defaults: {},
    });
  } catch (error) {
    console.error(`[media] ${error.message}`);
    process.exitCode = 1;
    return;
  }
  if (options.help) {
    printUsage();
    return;
  }
  const baseDir = options.baseDir || DEFAULT_BASE_DIR;
  const quiet = Boolean(options.quiet);
  try {
    if (command === 'download' || command === 'all') {
      const downloadResult = await runDownload({
        baseDir,
        delayMs: options.delayMs,
        maxAttempts: options.maxAttempts,
        partial: Boolean(options.partial),
        quiet,
      });
      if (!quiet) printDownloadSummary(downloadResult);
      if (downloadResult.stopped) {
        console.error('[media] download stopped on access/policy block; not running catalog.');
        process.exitCode = 2;
        return;
      }
      if (downloadResult.itemErrors && downloadResult.itemErrors.length > 0) {
        console.error(`[media] ${downloadResult.itemErrors.length} item contract file(s) could not be processed; not running catalog.`);
        process.exitCode = 1;
        return;
      }
      if (downloadResult.pendingItems > 0) {
        if (!quiet) {
          console.log(`[media] partial download: ${downloadResult.pendingItems} selected item(s) are not ready yet; catalog skipped.`);
        }
        return;
      }
      if (command === 'download') return;
    }
    const catalogResult = await runCatalog({ baseDir, quiet });
    if (!quiet) printCatalogSummary(catalogResult);
    if (!catalogResult.jsContract.ok) {
      console.error(`[media] warning: tools/fashion/lib/validate.mjs reported ${catalogResult.jsContract.errors.length} item(s); see ready/media-report.json.`);
    }
    if (!quiet) {
      const paths = resolvePaths(baseDir);
      console.log(`[media] report: ${displayPath(paths.readyReportPath)}`);
    }
  } catch (error) {
    console.error(`[media] ${error.message}`);
    process.exitCode = 1;
  }
}

await main();

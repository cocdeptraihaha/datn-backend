import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import crypto from 'node:crypto';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import {
  BACKEND_DIR,
  SHARP_PATH,
  EXPECTED_TAXONOMY,
  PARENT_CATEGORIES,
  CHILD_CATEGORIES,
  SHOP_SLUGS,
  BANNER_ROLES,
  IMAGE_SPECS,
  MAX_SOURCE_IMAGE_BYTES,
  MAX_SOURCE_IMAGE_DIMENSION,
  MAX_SOURCE_IMAGE_PIXELS,
  ALLOWED_SOURCE_FORMATS,
} from '../fashion/lib/constants.mjs';

const require = createRequire(import.meta.url);
export const sharp = require(SHARP_PATH);

export const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
export const BACKEND_ROOT = path.resolve(BACKEND_DIR);
export const DEFAULT_BASE_DIR = path.join(BACKEND_ROOT, 'storage', 'app', 'uniqlo-vn');
export const DEFAULT_HERO_DIR = path.join(BACKEND_ROOT, 'storage', 'app', 'fashion-demo', 'originals');

export const ALLOWED_IMAGE_HOSTS = Object.freeze(['image.uniqlo.com']);
export const ALLOWED_IMAGE_PATH_PREFIXES = Object.freeze(['/UQ/ST3/']);
export const USER_AGENT = 'DATN-FashionDemo/1.0 (non-commercial academic demo; UNIQLO VN public image fetcher)';
export const ROBOTS_TOKEN = 'datn-fashiondemo';

export const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
export const HEX_RE = /^#[0-9A-Fa-f]{6}$/;
export const SKU_RE = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;

export const CHILD_CATEGORY_MAP = new Map(CHILD_CATEGORIES.map((child) => [child.slug, child]));
export const PARENT_CATEGORY_MAP = new Map(PARENT_CATEGORIES.map((parent) => [parent.slug, parent]));

export const WEBP_SPECS = Object.freeze({
  product: { width: IMAGE_SPECS.product.width, height: IMAGE_SPECS.product.height, quality: IMAGE_SPECS.product.quality },
  category: { width: IMAGE_SPECS.category.width, height: IMAGE_SPECS.category.height, quality: IMAGE_SPECS.category.quality },
  gallery: { width: 1600, height: 1600, quality: 82 },
  hero: { width: IMAGE_SPECS.hero.width, height: IMAGE_SPECS.hero.height, quality: IMAGE_SPECS.hero.quality },
  promo: { width: IMAGE_SPECS.promo.width, height: IMAGE_SPECS.promo.height, quality: IMAGE_SPECS.promo.quality },
  look: { width: IMAGE_SPECS.look.width, height: IMAGE_SPECS.look.height, quality: IMAGE_SPECS.look.quality },
});

export class PolicyError extends Error {
  constructor(message, details = undefined) {
    super(message);
    this.name = 'PolicyError';
    this.details = details;
  }
}

export function nowIso() {
  return new Date().toISOString();
}

export function sha256(data) {
  return crypto.createHash('sha256').update(data).digest('hex');
}

export function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

export function ensureDir(dir) {
  return fsp.mkdir(dir, { recursive: true });
}

export async function writeFileAtomic(filePath, data) {
  await ensureDir(path.dirname(filePath));
  const tmp = `${filePath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  try {
    await fsp.writeFile(tmp, data);
    await fsp.rename(tmp, filePath);
  } catch (error) {
    await fsp.rm(tmp, { force: true }).catch(() => {});
    throw error;
  }
}

export function writeJsonAtomic(filePath, value) {
  return writeFileAtomic(filePath, `${JSON.stringify(value, null, 2)}\n`);
}

export async function readJson(filePath, label = 'JSON') {
  let text;
  try {
    text = await fsp.readFile(filePath, 'utf8');
  } catch (error) {
    throw new Error(`Cannot read ${label} at ${displayPath(filePath)}: ${error.message}`);
  }
  try {
    return JSON.parse(text);
  } catch (error) {
    throw new Error(`${label} at ${displayPath(filePath)} is not valid JSON: ${error.message}`);
  }
}

export async function readJsonIfExists(filePath, label = 'JSON') {
  try {
    return await readJson(filePath, label);
  } catch (error) {
    if (error && error.code === 'ENOENT') return null;
    const message = String(error && error.message ? error.message : error);
    if (message.includes('ENOENT')) return null;
    throw error;
  }
}

export async function readJsonOrNull(filePath) {
  try {
    const text = await fsp.readFile(filePath, 'utf8');
    return JSON.parse(text);
  } catch {
    return null;
  }
}

export function toPosix(value) {
  return String(value).split(path.sep).join('/').replace(/\\/g, '/');
}

export function relativeFromBase(baseDir, targetPath) {
  return toPosix(path.relative(baseDir, targetPath));
}

export function isPathInside(rootDir, candidatePath) {
  const relative = path.relative(path.resolve(rootDir), path.resolve(candidatePath));
  return relative === '' || (!relative.startsWith('..') && !path.isAbsolute(relative));
}

export function displayPath(targetPath) {
  const absolute = path.resolve(targetPath);
  if (isPathInside(BACKEND_ROOT, absolute)) {
    const relative = toPosix(path.relative(BACKEND_ROOT, absolute));
    return relative ? `backend/${relative}` : 'backend';
  }
  return absolute;
}

export function resolvePaths(baseDir = DEFAULT_BASE_DIR) {
  const root = path.resolve(baseDir);
  const cacheMediaDir = path.join(root, 'cache', 'media');
  const readyDir = path.join(root, 'ready');
  return {
    baseDir: root,
    selectionPath: path.join(root, 'selection.json'),
    itemsDir: path.join(root, 'items'),
    cacheMediaDir,
    originalsDir: path.join(cacheMediaDir, 'originals'),
    urlsPath: path.join(cacheMediaDir, 'urls.json'),
    originalsIndexPath: path.join(cacheMediaDir, 'originals.json'),
    manifestPath: path.join(cacheMediaDir, 'manifest.json'),
    downloadReportPath: path.join(cacheMediaDir, 'report.json'),
    assemblyReportPath: path.join(cacheMediaDir, 'assembly-report.json'),
    progressPath: path.join(cacheMediaDir, 'progress.json'),
    readyDir,
    readyReportPath: path.join(readyDir, 'media-report.json'),
    readyProgressPath: path.join(readyDir, 'media-progress.json'),
    catalogPath: path.join(readyDir, 'catalog.json'),
    heroDir: DEFAULT_HERO_DIR,
  };
}

export function displayPathsObject(paths) {
  return {
    baseDir: displayPath(paths.baseDir),
    selection: displayPath(paths.selectionPath),
    items: displayPath(paths.itemsDir),
    cacheMedia: displayPath(paths.cacheMediaDir),
    ready: displayPath(paths.readyDir),
    catalog: displayPath(paths.catalogPath),
  };
}

export function normalizeAllowedImageUrl(raw) {
  if (typeof raw !== 'string' || raw.trim() === '') {
    throw new PolicyError('Image URL must be a non-empty string.');
  }
  const value = raw.trim();
  let parsed;
  try {
    parsed = new URL(value);
  } catch {
    throw new PolicyError(`Invalid image URL: ${value}`);
  }
  if (parsed.username !== '' || parsed.password !== '') {
    throw new PolicyError(`Image URL must not contain credentials: ${value}`);
  }
  if (parsed.protocol !== 'https:') {
    throw new PolicyError(`Image URL must use HTTPS: ${value}`);
  }
  if (parsed.port !== '' && parsed.port !== '443') {
    throw new PolicyError(`Image URL must use the default HTTPS port: ${value}`);
  }
  const host = parsed.hostname.toLowerCase();
  if (!ALLOWED_IMAGE_HOSTS.includes(host)) {
    throw new PolicyError(`Image host is not allowlisted: ${host}`);
  }
  const pathname = parsed.pathname;
  if (!ALLOWED_IMAGE_PATH_PREFIXES.some((prefix) => pathname.startsWith(prefix))) {
    throw new PolicyError(`Image URL path is not allowlisted: ${pathname}`);
  }
  if (/(^|\/)logotype/i.test(pathname) || /(^|\/)logo/i.test(pathname)) {
    throw new PolicyError(`Logo assets are out of scope: ${value}`);
  }
  return {
    url: parsed.href,
    hostname: host,
    pathname,
    pathAndQuery: `${parsed.pathname}${parsed.search}`,
    sanitized: `${parsed.origin}${parsed.pathname}`,
  };
}

export function normalizeRobotsUrl(raw) {
  let parsed;
  try {
    parsed = new URL(raw);
  } catch {
    throw new PolicyError(`Invalid robots.txt URL: ${raw}`);
  }
  if (parsed.protocol !== 'https:' || parsed.pathname !== '/robots.txt') {
    throw new PolicyError(`Invalid robots.txt URL: ${raw}`);
  }
  if (!ALLOWED_IMAGE_HOSTS.includes(parsed.hostname.toLowerCase())) {
    throw new PolicyError(`Robots host is not allowlisted: ${parsed.hostname}`);
  }
  return parsed.href;
}

function robotsPatternToRegExp(pattern) {
  let source = pattern;
  let anchoredEnd = false;
  if (source.endsWith('$')) {
    anchoredEnd = true;
    source = source.slice(0, -1);
  }
  const escaped = source
    .replace(/[.+?^${}()|[\]\\]/g, '\\$&')
    .replace(/\*/g, '.*');
  return new RegExp(`^${escaped}${anchoredEnd ? '$' : ''}`);
}

export function parseRobotsTxt(text) {
  const groups = [];
  let current = null;
  let expectingAgents = false;
  for (const rawLine of String(text).split(/\r?\n/)) {
    const line = rawLine.replace(/#.*$/, '').trim();
    if (!line) continue;
    const colon = line.indexOf(':');
    if (colon < 0) continue;
    const key = line.slice(0, colon).trim().toLowerCase();
    const value = line.slice(colon + 1).trim();
    if (key === 'user-agent') {
      if (!current || !expectingAgents) {
        current = { agents: [], rules: [] };
        groups.push(current);
      }
      current.agents.push(value.toLowerCase());
      expectingAgents = true;
      continue;
    }
    expectingAgents = false;
    if (key !== 'allow' && key !== 'disallow') continue;
    if (!current) {
      current = { agents: [], rules: [] };
      groups.push(current);
    }
    if (value === '') continue;
    current.rules.push({
      allow: key === 'allow',
      pattern: value,
      regex: robotsPatternToRegExp(value),
    });
  }
  return { groups };
}

export function isRobotsAllowed(parsed, pathAndQuery, userAgent = USER_AGENT) {
  const ua = String(userAgent).toLowerCase();
  const specific = parsed.groups.filter((group) =>
    group.agents.some((agent) => agent !== '*' && agent !== '' && ua.includes(agent)),
  );
  const selected = specific.length > 0
    ? specific
    : parsed.groups.filter((group) => group.agents.includes('*'));
  let best = null;
  for (const group of selected) {
    for (const rule of group.rules) {
      const match = pathAndQuery.match(rule.regex);
      if (!match) continue;
      const length = match[0].length;
      if (
        best === null
        || length > best.length
        || (length === best.length && rule.allow && !best.allow)
      ) {
        best = { length, allow: rule.allow, pattern: rule.pattern };
      }
    }
  }
  return best === null
    ? { allowed: true, rule: null }
    : { allowed: best.allow, rule: best.pattern };
}

export function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

export function createRateLimiter(delayMs = 0) {
  const delay = Math.max(0, Number(delayMs) || 0);
  let lastStart = 0;
  return {
    delayMs: delay,
    async wait() {
      if (delay <= 0) {
        lastStart = Date.now();
        return;
      }
      const elapsed = Date.now() - lastStart;
      const remaining = delay - elapsed;
      if (remaining > 0) await sleep(remaining);
      lastStart = Date.now();
    },
  };
}

export function slugify(value) {
  const normalized = String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'D')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 64)
    .replace(/-+$/g, '');
  return normalized;
}

export function classifyImageRole({ url, hint = null } = {}) {
  let rawHint = String(hint ?? '').trim().toLowerCase();
  if (/^image\//.test(rawHint) || ['jpeg', 'jpg', 'png', 'webp', 'avif', 'gif', 'image', 'photo'].includes(rawHint)) {
    rawHint = '';
  }
  let urlRole = 'gallery';
  try {
    const pathname = new URL(url).pathname.toLowerCase();
    if (/\/sub\/|_sub\d*_/.test(pathname)) urlRole = 'model';
    else if (/\/feature\//.test(pathname)) urlRole = 'feature';
    else if (/\/chip\//.test(pathname) || /_chip\./.test(pathname)) urlRole = 'chip';
    else if (/lookbook|styling|stylehint|\/style\//.test(pathname)) urlRole = 'lookbook';
    else if (/\/item\//.test(pathname)) urlRole = 'main';
  } catch {
    urlRole = 'gallery';
  }
  if (rawHint) {
    if (/lookbook|look|styl|coord/.test(rawHint)) return 'lookbook';
    if (/model|sub|onbody|on-body/.test(rawHint)) return 'model';
    if (/feature/.test(rawHint)) return 'feature';
    if (/chip|thumb/.test(rawHint)) return 'chip';
    if (/main|item|flat|front/.test(rawHint)) return 'main';
  }
  return urlRole;
}

const GALLERY_ROOT_KEYS = Object.freeze([
  'gallery',
  'galleries',
  'galleryUrls',
  'galleryImages',
  'images',
  'imageUrls',
  'lookbook',
  'lookbookImages',
  'photos',
  'pictures',
  'productImages',
  'subImages',
  'subImageUrls',
  'modelImages',
  'modelImageUrls',
  'styleImages',
  'styleImageUrls',
  'media',
]);
const URL_KEYS = new Set([
  'url',
  'imageurl',
  'image_url',
  'src',
  'href',
  'image',
  'full',
  'original',
  'file',
  'link',
]);
const CONTAINER_KEYS = new Set([
  'urls',
  'images',
  'gallery',
  'galleries',
  'galleryurls',
  'galleryimages',
  'items',
  'photos',
  'pictures',
  'lookbook',
  'entries',
  'media',
]);
const META_KEYS = new Set([
  'alt',
  'title',
  'name',
  'label',
  'caption',
  'description',
  'text',
  'color',
  'size',
  'sku',
  'type',
  'kind',
  'role',
  'width',
  'height',
  'code',
  'colorcode',
  'sizecode',
  'id',
  'index',
  'order',
]);
const HINT_KEYS = ['kind', 'role', 'type', 'label', 'view', 'category'];

function hintFromGalleryObject(value) {
  for (const key of HINT_KEYS) {
    if (typeof value[key] === 'string' && value[key].trim() !== '') {
      return value[key].trim();
    }
  }
  return null;
}

function looksLikeImageUrl(value) {
  if (!/^(?:https?:)?\/\//i.test(value)) return false;
  return /\.(?:jpe?g|png|webp|avif|gif)(?:[?#]|$)/i.test(value) || /\/imagesgoods\//i.test(value);
}

function visitGalleryNode(node, hint, depth, out) {
  if (node === null || node === undefined || depth > 6) return;
  if (typeof node === 'string') {
    const trimmed = node.trim();
    if (looksLikeImageUrl(trimmed)) {
      out.push({ url: trimmed, hint });
    }
    return;
  }
  if (Array.isArray(node)) {
    for (const item of node) visitGalleryNode(item, hint, depth + 1, out);
    return;
  }
  if (typeof node !== 'object') return;
  const localHint = hintFromGalleryObject(node) ?? hint;
  for (const [key, value] of Object.entries(node)) {
    const lower = key.toLowerCase();
    if (URL_KEYS.has(lower)) {
      if (typeof value === 'string') {
        visitGalleryNode(value, localHint, depth + 1, out);
      } else if (value !== null && typeof value === 'object') {
        visitGalleryNode(value, localHint, depth + 1, out);
      }
      continue;
    }
    if (CONTAINER_KEYS.has(lower)) {
      visitGalleryNode(value, localHint, depth + 1, out);
      continue;
    }
    if (META_KEYS.has(lower)) continue;
    if (typeof value === 'string') {
      const trimmed = value.trim();
      if (looksLikeImageUrl(trimmed)) {
        out.push({ url: trimmed, hint: localHint });
      }
      continue;
    }
    if (value !== null && typeof value === 'object' && depth < 4) {
      visitGalleryNode(value, localHint, depth + 1, out);
    }
  }
}

export function extractGalleryEntries(item) {
  const out = [];
  if (!isPlainObject(item)) return out;
  for (const key of GALLERY_ROOT_KEYS) {
    if (key in item) visitGalleryNode(item[key], null, 0, out);
  }
  if (Array.isArray(item.variants)) {
    for (const variant of item.variants) {
      if (!isPlainObject(variant)) continue;
      for (const key of GALLERY_ROOT_KEYS) {
        if (key in variant) visitGalleryNode(variant[key], null, 0, out);
      }
    }
  }
  const byUrl = new Map();
  for (const entry of out) {
    if (!byUrl.has(entry.url)) byUrl.set(entry.url, entry);
  }
  return [...byUrl.values()].map((entry) => ({
    ...entry,
    kind: classifyImageRole({ url: entry.url, hint: entry.hint }),
  }));
}

export function colorGroupsForItem(item) {
  if (!isPlainObject(item)) {
    throw new Error('Item must be an object.');
  }
  const slug = String(item.slug ?? '?');
  if (!Array.isArray(item.variants) || item.variants.length === 0) {
    throw new Error(`Item ${slug} must contain a non-empty variants array.`);
  }
  const groups = [];
  const byColor = new Map();
  const usedSlugs = new Set();
  for (const variant of item.variants) {
    if (!isPlainObject(variant)) {
      throw new Error(`Item ${slug} contains a variant that is not an object.`);
    }
    const color = typeof variant.color === 'string' ? variant.color.trim() : '';
    if (!color) {
      throw new Error(`Item ${slug} has a variant without color.`);
    }
    const hexRaw = typeof variant.hex === 'string' ? variant.hex.trim() : '';
    if (!HEX_RE.test(hexRaw)) {
      throw new Error(`Item ${slug}: color "${color}" has an invalid hex value "${hexRaw}".`);
    }
    const hex = hexRaw.toUpperCase();
    let group = byColor.get(color);
    if (!group) {
      let colorSlug = slugify(color) || 'color';
      if (usedSlugs.has(colorSlug)) {
        let suffix = 2;
        while (usedSlugs.has(`${colorSlug}-${suffix}`)) suffix += 1;
        colorSlug = `${colorSlug}-${suffix}`;
      }
      usedSlugs.add(colorSlug);
      group = {
        color,
        colorSlug,
        hex,
        imageUrl: null,
        imageUrls: [],
        variants: [],
        variantCount: 0,
        imageUrlMismatch: false,
      };
      byColor.set(color, group);
      groups.push(group);
    } else if (group.hex !== hex) {
      throw new Error(`Item ${slug}: color "${color}" uses conflicting hex values ${group.hex} and ${hex}.`);
    }
    const imageUrl = typeof variant.imageUrl === 'string' ? variant.imageUrl.trim() : '';
    if (imageUrl !== '') {
      if (!group.imageUrls.includes(imageUrl)) group.imageUrls.push(imageUrl);
      if (!group.imageUrl) group.imageUrl = imageUrl;
    }
    group.variants.push(variant);
    group.variantCount += 1;
  }
  for (const group of groups) {
    group.imageUrlMismatch = group.imageUrls.length > 1;
  }
  return groups;
}

export function buildGalleryCandidates(item, groups, explicitEntries = extractGalleryEntries(item)) {
  const combined = [];
  const seen = new Set();
  for (const entry of explicitEntries) {
    if (seen.has(entry.url)) continue;
    seen.add(entry.url);
    combined.push({
      url: entry.url,
      hint: entry.hint ?? null,
      explicit: true,
      kind: entry.kind || classifyImageRole({ url: entry.url, hint: entry.hint }),
    });
  }
  for (const group of groups) {
    if (!group.imageUrl || seen.has(group.imageUrl)) continue;
    seen.add(group.imageUrl);
    combined.push({
      url: group.imageUrl,
      hint: 'main',
      explicit: false,
      kind: 'main',
    });
  }
  return {
    explicitCount: explicitEntries.length,
    combined,
  };
}

export function parseArgs(argv, { booleans = [], strings = [], defaults = {} } = {}) {
  const output = { ...defaults };
  const camel = (name) => name.replace(/-([a-z])/g, (_, c) => c.toUpperCase());
  for (let index = 0; index < argv.length; index += 1) {
    const arg = argv[index];
    if (arg === '--help' || arg === '-h') {
      output.help = true;
      continue;
    }
    if (!arg.startsWith('--')) {
      throw new Error(`Unexpected argument: ${arg}`);
    }
    const equal = arg.indexOf('=');
    const name = equal >= 0 ? arg.slice(2, equal) : arg.slice(2);
    let value = equal >= 0 ? arg.slice(equal + 1) : undefined;
    if (booleans.includes(name)) {
      if (value !== undefined) throw new Error(`Option --${name} does not take a value.`);
      output[camel(name)] = true;
      continue;
    }
    if (strings.includes(name)) {
      if (value === undefined) {
        index += 1;
        if (index >= argv.length) throw new Error(`Option --${name} requires a value.`);
        value = argv[index];
      }
      output[camel(name)] = value;
      continue;
    }
    throw new Error(`Unsupported option: --${name}`);
  }
  return output;
}

export function isMainModule(metaUrl) {
  if (!process.argv[1]) return false;
  const invoked = path.resolve(process.argv[1]);
  const self = path.resolve(fileURLToPath(metaUrl));
  return process.platform === 'win32'
    ? invoked.toLowerCase() === self.toLowerCase()
    : invoked === self;
}

export async function isWebpFile(filePath) {
  try {
    const stat = await fsp.stat(filePath);
    if (!stat.isFile() || stat.size < 1) return false;
    const handle = await fsp.open(filePath, 'r');
    try {
      const buffer = Buffer.alloc(12);
      const { bytesRead } = await handle.read(buffer, 0, 12, 0);
      if (bytesRead < 12) return false;
      return buffer.subarray(0, 4).toString('ascii') === 'RIFF'
        && buffer.subarray(8, 12).toString('ascii') === 'WEBP';
    } finally {
      await handle.close();
    }
  } catch {
    return false;
  }
}

export async function writeWebp({
  source,
  outputPath,
  width,
  height,
  fit = 'inside',
  quality = 82,
  position = 'attention',
  withoutEnlargement = fit === 'inside',
}) {
  await ensureDir(path.dirname(outputPath));
  const tmp = `${outputPath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  let pipeline = sharp(source, { failOn: 'error', limitInputPixels: MAX_SOURCE_IMAGE_PIXELS }).rotate();
  if (fit === 'inside') {
    pipeline = pipeline.resize({
      width,
      height,
      fit: 'inside',
      withoutEnlargement,
      kernel: sharp.kernel.lanczos3,
    });
  } else {
    pipeline = pipeline.resize({
      width,
      height,
      fit: 'cover',
      position,
      withoutEnlargement,
      kernel: sharp.kernel.lanczos3,
    });
  }
  try {
    const info = await pipeline.webp({ quality }).toFile(tmp);
    const data = await fsp.readFile(tmp);
    await fsp.rename(tmp, outputPath);
    return {
      width: info.width,
      height: info.height,
      bytes: info.size,
      sha256: sha256(data),
      format: 'webp',
    };
  } catch (error) {
    await fsp.rm(tmp, { force: true }).catch(() => {});
    throw error;
  }
}

export function extensionForFormat(format) {
  if (format === 'jpeg' || format === 'jpg') return 'jpg';
  if (format === 'png') return 'png';
  if (format === 'webp') return 'webp';
  if (format === 'avif') return 'avif';
  return null;
}

export async function inspectImageBuffer(buffer, { contentType = '', maximumBytes = null } = {}) {
  const limitBytes = maximumBytes ?? MAX_SOURCE_IMAGE_BYTES;
  if (!Buffer.isBuffer(buffer) || buffer.length === 0) {
    throw new Error('Image response is empty.');
  }
  if (buffer.length > limitBytes) {
    throw new Error(`Image exceeds maximum allowed size (${buffer.length} bytes).`);
  }
  const type = String(contentType || '').toLowerCase();
  if (type !== '' && !type.startsWith('image/')) {
    throw new Error(`Unexpected content-type for image: ${type}`);
  }
  const metadata = await sharp(buffer, {
    failOn: 'error',
    limitInputPixels: MAX_SOURCE_IMAGE_PIXELS,
  }).metadata();
  const rawFormat = String(metadata.format || '').toLowerCase();
  const format = rawFormat === 'heif' && String(metadata.compression || '').toLowerCase() === 'av1'
    ? 'avif'
    : rawFormat;
  if (!ALLOWED_SOURCE_FORMATS.includes(format)) {
    throw new Error(`Unsupported image format: ${rawFormat || 'unknown'}`);
  }
  if (!metadata.width || !metadata.height) {
    throw new Error('Image has no dimensions.');
  }
  if (
    metadata.width > MAX_SOURCE_IMAGE_DIMENSION
    || metadata.height > MAX_SOURCE_IMAGE_DIMENSION
    || metadata.width * metadata.height > MAX_SOURCE_IMAGE_PIXELS
  ) {
    throw new Error(`Image dimensions are too large: ${metadata.width}x${metadata.height}`);
  }
  const ext = extensionForFormat(format);
  if (!ext) throw new Error(`Unsupported image format: ${format}`);
  return {
    format,
    ext,
    width: metadata.width,
    height: metadata.height,
    bytes: buffer.length,
    sha256: sha256(buffer),
  };
}

async function readStreamLimited(response, maxBytes) {
  if (!response.body) {
    return Buffer.alloc(0);
  }
  const reader = response.body.getReader();
  const chunks = [];
  let total = 0;
  while (true) {
    const { done, value } = await reader.read();
    if (done) break;
    const chunk = Buffer.from(value);
    total += chunk.length;
    if (total > maxBytes) {
      await reader.cancel().catch(() => {});
      throw new Error(`Response exceeds maximum allowed size (${maxBytes} bytes).`);
    }
    chunks.push(chunk);
  }
  return Buffer.concat(chunks);
}

export function redactUrlForReport(rawUrl) {
  try {
    const parsed = new URL(rawUrl);
    return `${parsed.origin}${parsed.pathname}`;
  } catch {
    return String(rawUrl ?? '');
  }
}

export async function fetchImageResource(rawUrl, {
  rateLimiter,
  maxAttempts = 3,
  robotsGuard = null,
  log = () => {},
} = {}) {
  const normalized = normalizeAllowedImageUrl(rawUrl);
  const attempts = Math.max(1, Math.min(5, Number(maxAttempts) || 3));
  let currentUrl = normalized.url;
  let redirects = 0;
  let lastError = null;
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    if (robotsGuard) {
      const robotsCheck = robotsGuard(currentUrl);
      if (robotsCheck && !robotsCheck.allowed) {
        return {
          status: 'blocked',
          reason: 'robots-disallow',
          rule: robotsCheck.rule,
          url: currentUrl,
          httpStatus: null,
          attempts: attempt,
        };
      }
    }
    await rateLimiter.wait();
    let response;
    try {
      response = await fetch(currentUrl, {
        method: 'GET',
        redirect: 'manual',
        credentials: 'omit',
        headers: {
          'User-Agent': USER_AGENT,
          Accept: 'image/webp,image/jpeg,image/png;q=0.9,*/*;q=0.1',
        },
        signal: AbortSignal.timeout(30000),
      });
    } catch (error) {
      lastError = `${error.name || 'Error'}: ${error.message || error}`;
      log(`network error (${attempt}/${attempts}) ${redactUrlForReport(currentUrl)}: ${lastError}`);
      if (attempt < attempts) {
        await sleep(1200 * attempt);
        continue;
      }
      return {
        status: 'failed',
        reason: 'network-error',
        error: lastError,
        url: currentUrl,
        httpStatus: null,
        attempts: attempt,
      };
    }

    const status = response.status;
    if ([301, 302, 303, 307, 308].includes(status)) {
      const location = response.headers.get('location');
      if (!location) {
        await response.body?.cancel?.().catch(() => {});
        return {
          status: 'failed',
          reason: 'redirect-without-location',
          url: currentUrl,
          httpStatus: status,
          attempts: attempt,
        };
      }
      let next;
      try {
        next = new URL(location, currentUrl);
      } catch {
        await response.body?.cancel?.().catch(() => {});
        return {
          status: 'failed',
          reason: 'invalid-redirect',
          url: currentUrl,
          httpStatus: status,
          attempts: attempt,
        };
      }
      let normalizedNext;
      try {
        normalizedNext = normalizeAllowedImageUrl(next.href);
      } catch (error) {
        await response.body?.cancel?.().catch(() => {});
        return {
          status: 'failed',
          reason: 'disallowed-redirect',
          error: error.message,
          url: currentUrl,
          redirectTargetHost: next.hostname,
          httpStatus: status,
          attempts: attempt,
        };
      }
      await response.body?.cancel?.().catch(() => {});
      if (redirects >= 3) {
        return {
          status: 'failed',
          reason: 'redirect-limit',
          url: currentUrl,
          httpStatus: status,
          attempts: attempt,
        };
      }
      redirects += 1;
      currentUrl = normalizedNext.url;
      attempt -= 1;
      continue;
    }

    if (status === 401 || status === 403 || status === 429 || status === 451) {
      await response.body?.cancel?.().catch(() => {});
      return {
        status: 'denied',
        reason: status === 429 ? 'rate-limited' : status === 451 ? 'unavailable-for-legal-reasons' : 'access-denied',
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    if (status === 404 || status === 410) {
      await response.body?.cancel?.().catch(() => {});
      return {
        status: 'missing',
        reason: 'not-found',
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    if (status >= 500 || status === 408) {
      await response.body?.cancel?.().catch(() => {});
      lastError = `HTTP ${status}`;
      log(`transient HTTP ${status} (${attempt}/${attempts}) ${redactUrlForReport(currentUrl)}`);
      if (attempt < attempts) {
        await sleep(1500 * attempt);
        continue;
      }
      return {
        status: 'failed',
        reason: 'http-error',
        error: lastError,
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    if (status !== 200) {
      await response.body?.cancel?.().catch(() => {});
      if (status >= 400) {
        return {
          status: 'failed',
          reason: 'http-error',
          error: `HTTP ${status}`,
          url: currentUrl,
          httpStatus: status,
          attempts: attempt,
        };
      }
      lastError = `HTTP ${status}`;
      if (attempt < attempts) {
        await sleep(1000 * attempt);
        continue;
      }
      return {
        status: 'failed',
        reason: 'http-error',
        error: lastError,
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }

    const contentType = response.headers.get('content-type') || '';
    const lowered = contentType.toLowerCase();
    if (lowered.includes('text/html') || (lowered !== '' && !lowered.startsWith('image/'))) {
      await response.body?.cancel?.().catch(() => {});
      return {
        status: 'blocked',
        reason: 'unexpected-content-type',
        error: contentType,
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    let buffer;
    try {
      buffer = await readStreamLimited(response, MAX_SOURCE_IMAGE_BYTES);
    } catch (error) {
      lastError = error.message;
      return {
        status: 'failed',
        reason: 'body-error',
        error: lastError,
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    let imageInfo;
    try {
      imageInfo = await inspectImageBuffer(buffer, { contentType });
    } catch (error) {
      return {
        status: 'failed',
        reason: 'invalid-image',
        error: error.message,
        url: currentUrl,
        httpStatus: status,
        attempts: attempt,
      };
    }
    return {
      status: 'ok',
      url: currentUrl,
      requestedUrl: normalized.url,
      httpStatus: status,
      contentType,
      buffer,
      ...imageInfo,
      attempts: attempt,
    };
  }
  return {
    status: 'failed',
    reason: 'exhausted',
    error: lastError || 'Unknown fetch failure',
    url: currentUrl,
    httpStatus: null,
    attempts,
  };
}

export async function fetchRobotsPolicy(host, {
  rateLimiter,
  maxAttempts = 3,
  log = () => {},
} = {}) {
  if (!ALLOWED_IMAGE_HOSTS.includes(host)) {
    return {
      host,
      url: null,
      status: 'blocked',
      allowed: false,
      reason: 'disallowed-host',
      parsed: null,
    };
  }
  const robotsUrl = normalizeRobotsUrl(`https://${host}/robots.txt`);
  const attempts = Math.max(1, Math.min(5, Number(maxAttempts) || 3));
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    await rateLimiter.wait();
    try {
      const response = await fetch(robotsUrl, {
        method: 'GET',
        redirect: 'manual',
        credentials: 'omit',
        headers: {
          'User-Agent': USER_AGENT,
          Accept: 'text/plain,*/*;q=0.5',
        },
        signal: AbortSignal.timeout(20000),
      });
      const status = response.status;
      if (status === 404 || status === 410) {
        await response.body?.cancel?.().catch(() => {});
        return {
          host,
          url: robotsUrl,
          status,
          allowed: true,
          reason: 'robots-not-present',
          parsed: null,
        };
      }
      if (status === 401 || status === 403 || status === 429 || status === 451) {
        await response.body?.cancel?.().catch(() => {});
        return {
          host,
          url: robotsUrl,
          status,
          allowed: false,
          reason: 'access-denied',
          parsed: null,
        };
      }
      if (status >= 500 || status === 408) {
        await response.body?.cancel?.().catch(() => {});
        log(`robots transient HTTP ${status} (${attempt}/${attempts})`);
        if (attempt < attempts) {
          await sleep(1200 * attempt);
          continue;
        }
        return {
          host,
          url: robotsUrl,
          status,
          allowed: false,
          reason: 'robots-unavailable',
          parsed: null,
        };
      }
      if (status !== 200) {
        await response.body?.cancel?.().catch(() => {});
        return {
          host,
          url: robotsUrl,
          status,
          allowed: false,
          reason: 'robots-unavailable',
          parsed: null,
        };
      }
      const text = await response.text();
      return {
        host,
        url: robotsUrl,
        status,
        allowed: true,
        reason: 'robots-loaded',
        parsed: parseRobotsTxt(text),
      };
    } catch (error) {
      log(`robots network error (${attempt}/${attempts}): ${error.message}`);
      if (attempt < attempts) {
        await sleep(1200 * attempt);
        continue;
      }
      return {
        host,
        url: robotsUrl,
        status: null,
        allowed: false,
        reason: 'robots-unavailable',
        error: `${error.name || 'Error'}: ${error.message || error}`,
        parsed: null,
      };
    }
  }
  return {
    host,
    url: robotsUrl,
    status: null,
    allowed: false,
    reason: 'robots-unavailable',
    parsed: null,
  };
}

export function robotsSummary(entry) {
  if (!entry) return null;
  const rules = entry.parsed
    ? entry.parsed.groups.map((group) => ({
      agents: group.agents,
      rules: group.rules.map((rule) => `${rule.allow ? 'Allow' : 'Disallow'}: ${rule.pattern}`),
    }))
    : null;
  return {
    host: entry.host,
    url: entry.url,
    status: entry.status,
    allowed: entry.allowed,
    reason: entry.reason,
    rules,
  };
}

export async function loadSelectionAndItems(baseDir = DEFAULT_BASE_DIR, { partial = false } = {}) {
  const paths = resolvePaths(baseDir);
  const selection = await readJson(paths.selectionPath, 'selection.json');
  if (!Array.isArray(selection) || selection.length === 0) {
    throw new Error('selection.json must be a non-empty JSON array.');
  }
  const seenSlugs = new Set();
  const rows = [];
  for (let index = 0; index < selection.length; index += 1) {
    const row = selection[index];
    const label = `selection[${index}]`;
    if (!isPlainObject(row)) throw new Error(`${label} must be an object.`);
    const slug = typeof row.slug === 'string' ? row.slug.trim() : '';
    if (!SLUG_RE.test(slug)) throw new Error(`${label}.slug must be a lowercase ASCII slug, got "${String(row.slug)}".`);
    if (seenSlugs.has(slug)) throw new Error(`${label} reuses product slug "${slug}".`);
    seenSlugs.add(slug);
    const name = typeof row.name === 'string' ? row.name.trim() : '';
    if (!name) throw new Error(`${label}.name must be a non-empty string.`);
    const category = typeof row.category === 'string' ? row.category.trim() : '';
    if (!CHILD_CATEGORY_MAP.has(category)) {
      throw new Error(`${label}.category "${category}" is not a known child category slug.`);
    }
    const url = typeof row.url === 'string' ? row.url.trim() : '';
    if (!url) throw new Error(`${label}.url must be a non-empty string.`);
    rows.push({ slug, name, category, url });
  }
  const byChild = new Map(CHILD_CATEGORIES.map((child) => [child.slug, []]));
  for (const row of rows) byChild.get(row.category).push(row);
  const deficits = [];
  const selectedRows = [];
  const skippedRows = [];
  for (const child of CHILD_CATEGORIES) {
    const list = byChild.get(child.slug);
    if (list.length < 5) {
      deficits.push(`${child.slug}: ${list.length}/5`);
      continue;
    }
    selectedRows.push(...list.slice(0, 5));
    if (list.length > 5) skippedRows.push(...list.slice(5));
  }
  if (deficits.length > 0) {
    throw new Error(`selection.json must provide at least 5 products per child category (${deficits.join(', ')}).`);
  }
  if (selectedRows.length !== 75) {
    throw new Error(`Expected 75 selected products (5 per child category), got ${selectedRows.length}.`);
  }
  const itemsBySlug = new Map();
  const selected = [];
  const pendingRows = [];
  const itemErrors = [];
  for (const row of selectedRows) {
    const itemPath = path.join(paths.itemsDir, `${row.slug}.json`);
    if (!fs.existsSync(itemPath)) {
      if (partial) {
        pendingRows.push(row);
        continue;
      }
      throw new Error(`Missing item contract file for slug "${row.slug}": ${displayPath(itemPath)}`);
    }
    try {
      const item = await readJson(itemPath, `items/${row.slug}.json`);
      if (!isPlainObject(item)) throw new Error(`Item ${row.slug} must be a JSON object.`);
      if (typeof item.slug !== 'string' || item.slug.trim() !== row.slug) {
        throw new Error(`Item ${row.slug}.slug must match selection slug "${row.slug}".`);
      }
      if (typeof item.category !== 'string' || item.category.trim() !== row.category) {
        throw new Error(`Item ${row.slug}.category "${String(item.category)}" must match selection category "${row.category}".`);
      }
      if (typeof item.name !== 'string' || item.name.trim() === '') {
        throw new Error(`Item ${row.slug}.name must be a non-empty string.`);
      }
      if (typeof item.description !== 'string') {
        throw new Error(`Item ${row.slug}.description must be a string.`);
      }
      if (typeof item.material !== 'string') {
        throw new Error(`Item ${row.slug}.material must be a string.`);
      }
      if ('url' in item && (typeof item.url !== 'string' || item.url.trim() === '')) {
        throw new Error(`Item ${row.slug}.url must be a non-empty string when present.`);
      }
      if (!Array.isArray(item.variants) || item.variants.length === 0) {
        throw new Error(`Item ${row.slug} must contain a non-empty variants array.`);
      }
      itemsBySlug.set(row.slug, item);
      selected.push({ row, item });
    } catch (error) {
      if (!partial) throw error;
      itemErrors.push({ slug: row.slug, error: error.message });
    }
  }
  return {
    paths,
    selection,
    rows,
    selectedRows,
    skippedRows,
    pendingRows,
    itemErrors,
    itemsBySlug,
    selected,
  };
}

export async function resolveReadyWebpFile(readyDir, relativePath, label = 'image') {
  if (typeof relativePath !== 'string' || relativePath.trim() === '') {
    throw new Error(`${label} must be a non-empty string.`);
  }
  const normalized = toPosix(relativePath.trim());
  if (normalized.startsWith('/') || /^[A-Za-z]:/.test(normalized)) {
    throw new Error(`${label} must be relative to the ready directory: ${relativePath}`);
  }
  const segments = normalized.split('/');
  for (const segment of segments) {
    if (segment === '' || segment === '.' || segment === '..') {
      throw new Error(`${label} contains an invalid path segment: ${relativePath}`);
    }
  }
  if (path.extname(normalized).toLowerCase() !== '.webp') {
    throw new Error(`${label} must reference a WebP file: ${relativePath}`);
  }
  const absolute = path.resolve(readyDir, ...segments);
  if (!isPathInside(readyDir, absolute)) {
    throw new Error(`${label} resolves outside the ready directory: ${relativePath}`);
  }
  const stat = await fsp.stat(absolute).catch(() => null);
  if (!stat || !stat.isFile() || stat.size < 1) {
    throw new Error(`${label} file is missing or empty: ${relativePath}`);
  }
  if (!(await isWebpFile(absolute))) {
    throw new Error(`${label} is not a WebP image: ${relativePath}`);
  }
  return { absolute, size: stat.size };
}

export async function validateCatalogLikeFashionImport(catalog, readyDir) {
  const messages = [];
  if (!isPlainObject(catalog)) return ['Catalog must be a JSON object.'];
  if (!Array.isArray(catalog.categories) || catalog.categories.length === 0) {
    messages.push('catalog.categories must be a non-empty array.');
  }
  if (!Array.isArray(catalog.products)) {
    messages.push('catalog.products must be an array.');
  }
  if (!isPlainObject(catalog.banners)) {
    messages.push('catalog.banners must be an object.');
  }
  if (messages.length > 0) return messages;

  const categories = catalog.categories;
  const categoryBySlug = new Map();
  for (let index = 0; index < categories.length; index += 1) {
    const row = categories[index];
    const label = `Catalog category ${index + 1}`;
    if (!isPlainObject(row)) {
      messages.push(`${label} must be an object.`);
      continue;
    }
    const slug = typeof row.slug === 'string' ? row.slug.trim() : '';
    if (!SLUG_RE.test(slug)) messages.push(`${label} slug must be a lowercase ASCII slug.`);
    if (categoryBySlug.has(slug)) messages.push(`${label} reuses category slug [${slug}].`);
    if (typeof row.name !== 'string' || row.name.trim() === '') messages.push(`${label} name must be a non-empty string.`);
    if (row.parent !== null && (typeof row.parent !== 'string' || row.parent.trim() === '')) {
      messages.push(`${label} parent must be null or a category slug.`);
    }
    const parent = row.parent === null ? null : String(row.parent).trim();
    try {
      await resolveReadyWebpFile(readyDir, row.image, `${label} image`);
    } catch (error) {
      messages.push(error.message);
    }
    categoryBySlug.set(slug, { slug, parent });
  }
  for (const [slug, category] of categoryBySlug) {
    if (category.parent === null) continue;
    if (category.parent === slug) messages.push(`Category [${slug}] cannot be its own parent.`);
    const parent = categoryBySlug.get(category.parent);
    if (!parent) messages.push(`Category [${slug}] references missing parent [${category.parent}].`);
    else if (parent.parent !== null) messages.push(`Category [${slug}] must reference a top-level parent category.`);
  }
  const roots = [...categoryBySlug.values()].filter((category) => category.parent === null);
  const children = [...categoryBySlug.values()].filter((category) => category.parent !== null);
  if (roots.length !== 5) messages.push(`Catalog must contain exactly 5 parent categories, got ${roots.length}.`);
  if (children.length !== 15) messages.push(`Catalog must contain exactly 15 child categories, got ${children.length}.`);
  for (const root of roots) {
    const count = children.filter((child) => child.parent === root.slug).length;
    if (count !== 3) messages.push(`Parent category [${root.slug}] must contain exactly three child categories.`);
  }

  const products = catalog.products;
  if (products.length !== 75) {
    messages.push(`Catalog must contain exactly 75 products, got ${products.length}.`);
  }
  const seenProductSlugs = new Set();
  const seenSkus = new Set();
  const colorHex = new Map();
  const childCounts = new Map(children.map((child) => [child.slug, 0]));
  for (let index = 0; index < products.length; index += 1) {
    const row = products[index];
    const label = `Catalog product ${index + 1}`;
    if (!isPlainObject(row)) {
      messages.push(`${label} must be an object.`);
      continue;
    }
    const slug = typeof row.slug === 'string' ? row.slug.trim() : '';
    if (!SLUG_RE.test(slug)) messages.push(`${label} slug must be a lowercase ASCII slug.`);
    if (seenProductSlugs.has(slug)) messages.push(`${label} reuses product slug [${slug}].`);
    seenProductSlugs.add(slug);
    if (typeof row.name !== 'string' || row.name.trim() === '') messages.push(`${label} name must be a non-empty string.`);
    const category = typeof row.category === 'string' ? row.category.trim() : '';
    const categoryEntry = categoryBySlug.get(category);
    if (!categoryEntry) messages.push(`${label} references missing category [${category}].`);
    else if (categoryEntry.parent === null) messages.push(`${label} category [${category}] must be a child category.`);
    else childCounts.set(category, (childCounts.get(category) || 0) + 1);
    for (const field of ['description', 'material']) {
      if (typeof row[field] !== 'string') messages.push(`${label} [${field}] must be a string.`);
    }
    if (!Array.isArray(row.variants) || row.variants.length === 0) {
      messages.push(`${label} must contain at least one variant.`);
      continue;
    }
    for (let vIndex = 0; vIndex < row.variants.length; vIndex += 1) {
      const variant = row.variants[vIndex];
      const vLabel = `${label} variant ${vIndex + 1}`;
      if (!isPlainObject(variant)) {
        messages.push(`${vLabel} must be an object.`);
        continue;
      }
      const sku = typeof variant.sku === 'string' ? variant.sku.trim() : '';
      if (!sku) messages.push(`${vLabel} sku must be a non-empty string.`);
      else if (seenSkus.has(sku)) messages.push(`${vLabel} reuses SKU [${sku}].`);
      seenSkus.add(sku);
      const color = typeof variant.color === 'string' ? variant.color.trim() : '';
      if (!color) messages.push(`${vLabel} color must be a non-empty string.`);
      const size = typeof variant.size === 'string' ? variant.size.trim() : '';
      if (!size) messages.push(`${vLabel} size must be a non-empty string.`);
      const hexRaw = typeof variant.hex === 'string' ? variant.hex.trim() : '';
      if (!/^#[0-9A-Fa-f]{6}$/.test(hexRaw)) messages.push(`${vLabel} hex must be a #RRGGBB color.`);
      const hex = hexRaw.toUpperCase();
      if (color) {
        if (colorHex.has(color) && colorHex.get(color) !== hex) {
          messages.push(`Color [${color}] uses conflicting hex values [${colorHex.get(color)}] and [${hex}].`);
        }
        colorHex.set(color, hex);
      }
      if (!Number.isInteger(variant.price) || variant.price < 0) messages.push(`${vLabel} price must be a non-negative integer.`);
      if (!Number.isInteger(variant.stock) || variant.stock < 0) messages.push(`${vLabel} stock must be a non-negative integer.`);
      try {
        await resolveReadyWebpFile(readyDir, variant.image, `${vLabel} image`);
      } catch (error) {
        messages.push(error.message);
      }
    }
  }
  for (const [childSlug, count] of childCounts) {
    if (count < 5) messages.push(`Child category [${childSlug}] must have at least five products, got ${count}.`);
  }

  const banners = catalog.banners;
  if (isPlainObject(banners)) {
    const keys = Object.keys(banners).sort();
    const expected = [...SHOP_SLUGS].sort();
    if (keys.length !== expected.length || keys.some((key, index) => key !== expected[index])) {
      messages.push(`Catalog banners must contain exactly the shop keys: ${SHOP_SLUGS.join(', ')}.`);
    }
    for (const shop of SHOP_SLUGS) {
      const list = banners[shop];
      if (!Array.isArray(list) || list.length !== BANNER_ROLES.length) {
        messages.push(`Banners [${shop}] must contain exactly ${BANNER_ROLES.length} images.`);
        continue;
      }
      for (let index = 0; index < list.length; index += 1) {
        try {
          await resolveReadyWebpFile(readyDir, list[index], `Banners [${shop}] [${BANNER_ROLES[index]}]`);
        } catch (error) {
          messages.push(error.message);
        }
      }
    }
  }
  return messages;
}

export function summarizeCategories() {
  return EXPECTED_TAXONOMY.map((group) => ({
    slug: group.slug,
    name: group.name,
    children: group.children.map((child) => ({ slug: child.slug, name: child.name })),
  }));
}

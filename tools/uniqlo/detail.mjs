#!/usr/bin/env node
import crypto from 'node:crypto';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { CHILD_CATEGORIES } from '../fashion/lib/constants.mjs';

const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = path.resolve(TOOL_DIR, '..', '..');
const REPO_DIR = path.resolve(BACKEND_DIR, '..');
const DATA_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'uniqlo-vn');
const ITEMS_DIR = path.join(DATA_DIR, 'items');
const CACHE_ROOT = path.join(DATA_DIR, 'cache', 'detail');
const PILOT_CACHE_ROOT = path.join(CACHE_ROOT, 'pilot');
const SELECTION_FILE = path.join(DATA_DIR, 'selection.json');
const PILOT_FILE = path.join(DATA_DIR, 'pilot.json');
const SHARP_PATH = path.join(REPO_DIR, 'frontend', 'node_modules', 'sharp');

const HOST_SITE = 'www.uniqlo.com';
const HOST_IMAGE = 'image.uniqlo.com';
const ORIGIN = `https://${HOST_SITE}`;
const USER_AGENT = 'DATN-demo-research/1.0';
const CLIENT_ID = 'uq.vn.web-spa';
const DEFAULT_DELAY_MS = 2000;
const MIN_DELAY_MS = 1000;
const MAX_REDIRECTS = 3;
const HTML_MAX_BYTES = 5 * 1024 * 1024;
const JSON_MAX_BYTES = 2 * 1024 * 1024;
const CHIP_MAX_BYTES = 256 * 1024;
const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const PRODUCT_ID_RE = /^[A-Z][A-Z0-9]*-\d{3}$/;
const PRICE_GROUP_RE = /^\d{2}$/;
const SKU_RE = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;
const HEX_RE = /^#[0-9A-F]{6}$/;
const CHILD_SLUGS = new Set(CHILD_CATEGORIES.map((category) => category.slug));
const ALLOWED_HOSTS = new Set([HOST_SITE, HOST_IMAGE]);

const FALLBACK_PILOT_ROWS = [
  {
    slug: 'e465755-000',
    name: 'AIRism Cotton Áo Thun',
    category: 'ao-thun-ngan-tay',
    url: 'https://www.uniqlo.com/vn/vi/products/E465755-000/00',
  },
  {
    slug: 'e475585-000',
    name: 'Quần Smart Pants Dài Đến Mắt Cá',
    category: 'quan-dai-vai',
    url: 'https://www.uniqlo.com/vn/vi/products/E475585-000/00',
  },
  {
    slug: 'e467803-000',
    name: 'Áo Kiểu Ren Dài Tay',
    category: 'blouse',
    url: 'https://www.uniqlo.com/vn/vi/products/E467803-000/00',
  },
  {
    slug: 'e489061-000',
    name: 'Áo Polo | Kẻ Sọc',
    category: 'polo',
    url: 'https://www.uniqlo.com/vn/vi/products/E489061-000/00',
  },
  {
    slug: 'e479816-000',
    name: 'Quần Jeans Ống Suông',
    category: 'jeans',
    url: 'https://www.uniqlo.com/vn/vi/products/E479816-000/00',
  },
];

const COLOR_NAME_VI = {
  WHITE: 'Trắng',
  'OFF WHITE': 'Trắng ngà',
  CREAM: 'Kem',
  NATURAL: 'Tự nhiên',
  BEIGE: 'Be',
  'LIGHT BEIGE': 'Be nhạt',
  'DARK BEIGE': 'Be đậm',
  BROWN: 'Nâu',
  'DARK BROWN': 'Nâu đậm',
  'LIGHT BROWN': 'Nâu nhạt',
  BLACK: 'Đen',
  CHARCOAL: 'Xám than',
  'DARK GRAY': 'Xám đậm',
  GRAY: 'Xám',
  'LIGHT GRAY': 'Xám nhạt',
  SILVER: 'Bạc',
  NAVY: 'Xanh navy',
  'DARK NAVY': 'Xanh navy đậm',
  BLUE: 'Xanh dương',
  'LIGHT BLUE': 'Xanh dương nhạt',
  'DARK BLUE': 'Xanh dương đậm',
  'SKY BLUE': 'Xanh da trời',
  INDIGO: 'Xanh indigo',
  GREEN: 'Xanh lá',
  'DARK GREEN': 'Xanh lá đậm',
  'LIGHT GREEN': 'Xanh lá nhạt',
  OLIVE: 'Xanh rêu',
  KHAKI: 'Khaki',
  YELLOW: 'Vàng',
  MUSTARD: 'Vàng mù tạt',
  ORANGE: 'Cam',
  RED: 'Đỏ',
  'DARK RED': 'Đỏ đậm',
  BURGUNDY: 'Đỏ rượu vang',
  WINE: 'Đỏ rượu vang',
  PINK: 'Hồng',
  'LIGHT PINK': 'Hồng nhạt',
  'HOT PINK': 'Hồng đậm',
  PURPLE: 'Tím',
  'LIGHT PURPLE': 'Tím nhạt',
  LAVENDER: 'Tím lavender',
  'DARK PURPLE': 'Tím đậm',
  TEAL: 'Xanh trà',
  MINT: 'Xanh mint',
  CORAL: 'San hô',
  TURQUOISE: 'Xanh ngọc',
  GOLD: 'Vàng kim',
  MULTICOLOR: 'Nhiều màu',
};

const FALLBACK_HEX_BY_NAME = {
  WHITE: '#F5F5F3',
  'OFF WHITE': '#F1EDE2',
  CREAM: '#EFE6D2',
  NATURAL: '#D8CBB4',
  BEIGE: '#D6C3A1',
  'LIGHT BEIGE': '#E4D8BF',
  'DARK BEIGE': '#B7A17D',
  BROWN: '#6F4A34',
  'DARK BROWN': '#4B3226',
  'LIGHT BROWN': '#A57A5B',
  BLACK: '#1C1C1E',
  CHARCOAL: '#3D4045',
  'DARK GRAY': '#535851',
  GRAY: '#8A8D93',
  'LIGHT GRAY': '#C5C8CD',
  SILVER: '#B9BDC3',
  NAVY: '#1B2A4A',
  'DARK NAVY': '#14203A',
  BLUE: '#2E5E92',
  'LIGHT BLUE': '#A9C9E8',
  'DARK BLUE': '#1D3F6B',
  'SKY BLUE': '#87BEE7',
  INDIGO: '#2B3F5C',
  GREEN: '#4E7B56',
  'DARK GREEN': '#2F5138',
  'LIGHT GREEN': '#A8C9A2',
  OLIVE: '#5B6245',
  KHAKI: '#B5A27C',
  YELLOW: '#E8CF5A',
  MUSTARD: '#C7A232',
  ORANGE: '#E1864A',
  RED: '#C7353C',
  'DARK RED': '#8C2229',
  BURGUNDY: '#6E2430',
  WINE: '#6E2430',
  PINK: '#E8A7B0',
  'LIGHT PINK': '#F2CCD2',
  'HOT PINK': '#D9518A',
  PURPLE: '#8B6FB0',
  'LIGHT PURPLE': '#C3B0DD',
  LAVENDER: '#B7A6D6',
  TEAL: '#2A6570',
  MINT: '#BCD7C8',
  CORAL: '#E88272',
  TURQUOISE: '#4FB7B3',
  GOLD: '#C9A44C',
  MULTICOLOR: '#7D7D7D',
};

const FALLBACK_HEX_BY_FAMILY = {
  WHITE: '#F5F5F3',
  BLACK: '#1C1C1E',
  GRAY: '#8A8D93',
  BEIGE: '#D6C3A1',
  BROWN: '#6F4A34',
  RED: '#C7353C',
  ORANGE: '#E1864A',
  YELLOW: '#E8CF5A',
  GREEN: '#4E7B56',
  BLUE: '#2E5E92',
  PURPLE: '#8B6FB0',
  PINK: '#E8A7B0',
  OTHER: '#808080',
};

const runtime = {
  delayMs: DEFAULT_DELAY_MS,
  lastRequestAt: 0,
  robots: new Map(),
  sharp: null,
};

class AccessDeniedError extends Error {
  constructor(status, rawUrl) {
    const parsed = new URL(rawUrl);
    super(`Access denied (HTTP ${status}) at ${parsed.origin}${parsed.pathname}; collection stopped without bypass`);
    this.name = 'AccessDeniedError';
    this.status = status;
    this.url = `${parsed.origin}${parsed.pathname}`;
  }
}

class HttpError extends Error {
  constructor(status, rawUrl) {
    const parsed = new URL(rawUrl);
    super(`HTTP ${status} at ${parsed.origin}${parsed.pathname}`);
    this.name = 'HttpError';
    this.status = status;
    this.url = `${parsed.origin}${parsed.pathname}`;
  }
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function getSharp() {
  if (!runtime.sharp) {
    const require = createRequire(import.meta.url);
    runtime.sharp = require(SHARP_PATH);
  }
  return runtime.sharp;
}

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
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
    throw new Error(`Cannot read ${label} at ${filePath}: ${error.message}`);
  }
  try {
    return JSON.parse(text);
  } catch (error) {
    throw new Error(`${label} is not valid JSON at ${filePath}: ${error.message}`);
  }
}

async function readJsonMaybe(filePath) {
  try {
    const text = await fsp.readFile(filePath, 'utf8');
    return JSON.parse(text);
  } catch {
    return null;
  }
}

async function readCacheFile(filePath, maxBytes) {
  try {
    const stat = await fsp.stat(filePath);
    if (!stat.isFile() || stat.size <= 0 || stat.size > maxBytes) {
      return null;
    }
    return await fsp.readFile(filePath);
  } catch (error) {
    if (error.code === 'ENOENT') {
      return null;
    }
    throw error;
  }
}

function demoStockFor(sku, available, lowStock) {
  if (!available) {
    return 0;
  }
  if (lowStock) {
    return 2;
  }
  const digest = crypto.createHash('sha256').update(sku).digest();
  return 5 + (digest[0] % 12);
}

function rgbToHex(r, g, b) {
  const clamp = (value) => Math.max(0, Math.min(255, Math.round(value)));
  return `#${[r, g, b]
    .map((value) => clamp(value).toString(16).padStart(2, '0'))
    .join('')
    .toUpperCase()}`;
}

function decodeHtmlEntities(value) {
  const named = {
    amp: '&',
    lt: '<',
    gt: '>',
    quot: '"',
    apos: "'",
    nbsp: ' ',
  };
  return String(value).replace(/&(#x[0-9a-f]+|#\d+|amp|lt|gt|quot|apos|nbsp);/gi, (match, entity) => {
    const lower = entity.toLowerCase();
    if (lower.startsWith('#x')) {
      const code = Number.parseInt(lower.slice(2), 16);
      return Number.isFinite(code) ? String.fromCodePoint(code) : match;
    }
    if (lower.startsWith('#')) {
      const code = Number.parseInt(lower.slice(1), 10);
      return Number.isFinite(code) ? String.fromCodePoint(code) : match;
    }
    return named[lower] ?? match;
  });
}

function htmlToText(rawHtml) {
  if (typeof rawHtml !== 'string') {
    return '';
  }
  let text = rawHtml
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/(p|li|div)>/gi, '\n')
    .replace(/<li[^>]*>/gi, '- ')
    .replace(/<[^>]+>/g, '');
  text = decodeHtmlEntities(text).replace(/\u00a0/g, ' ');
  return text
    .split('\n')
    .map((line) => line.replace(/[ \t]+/g, ' ').trim())
    .join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

function parseRobotsRules(text) {
  const groups = [];
  let current = null;
  for (const rawLine of String(text || '').split(/\r?\n/)) {
    const line = rawLine.replace(/#.*$/, '').trim();
    if (!line) {
      continue;
    }
    const colon = line.indexOf(':');
    if (colon < 0) {
      continue;
    }
    const field = line.slice(0, colon).trim().toLowerCase();
    const value = line.slice(colon + 1).trim();
    if (field === 'user-agent') {
      if (!current || current.hasRules) {
        current = { agents: [], rules: [], hasRules: false };
        groups.push(current);
      }
      current.agents.push(value.toLowerCase());
    } else if (field === 'allow' || field === 'disallow') {
      if (!current) {
        continue;
      }
      current.hasRules = true;
      if (field === 'disallow' && value === '') {
        continue;
      }
      current.rules.push({ allow: field === 'allow', pattern: value });
    }
  }
  return groups;
}

function robotsPatternToRegex(pattern) {
  const anchoredEnd = pattern.endsWith('$');
  const body = anchoredEnd ? pattern.slice(0, -1) : pattern;
  const escaped = body
    .split('*')
    .map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&'))
    .join('.*');
  return new RegExp(`^${escaped}${anchoredEnd ? '$' : ''}`);
}

function compileRobotsRules(text) {
  const groups = parseRobotsRules(text);
  const productToken = USER_AGENT.split('/')[0].toLowerCase();
  const specific = groups.filter((group) =>
    group.agents.some((agent) => agent !== '*' && agent.includes(productToken)),
  );
  const selected = specific.length > 0 ? specific : groups.filter((group) => group.agents.includes('*'));
  const rules = [];
  for (const group of selected) {
    for (const rule of group.rules) {
      if (!rule.pattern) {
        continue;
      }
      rules.push({
        allow: rule.allow,
        pattern: rule.pattern,
        length: rule.pattern.replace(/\$$/, '').length,
        regex: robotsPatternToRegex(rule.pattern),
      });
    }
  }
  return rules;
}

function robotsAllows(rules, pathAndQuery) {
  let best = null;
  for (const rule of rules) {
    if (!rule.regex.test(pathAndQuery)) {
      continue;
    }
    if (
      !best ||
      rule.length > best.length ||
      (rule.length === best.length && rule.allow && !best.allow)
    ) {
      best = rule;
    }
  }
  return best ? best.allow : true;
}

async function throttle() {
  const elapsed = Date.now() - runtime.lastRequestAt;
  const waitMs = runtime.delayMs - elapsed;
  if (waitMs > 0) {
    await sleep(waitMs);
  }
}

function assertApprovedUrl(rawUrl, allowedHosts) {
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    throw new Error(`Invalid URL: ${rawUrl}`);
  }
  if (parsed.protocol !== 'https:') {
    throw new Error(`Only HTTPS is allowed: ${parsed.origin}${parsed.pathname}`);
  }
  if (parsed.username || parsed.password) {
    throw new Error('URL credentials are not allowed');
  }
  const host = parsed.hostname.toLowerCase();
  if (!allowedHosts.has(host)) {
    throw new Error(`Host not approved: ${host}`);
  }
  return parsed;
}

async function loadRobotsForHost(host) {
  if (runtime.robots.has(host)) {
    return runtime.robots.get(host);
  }
  const robotsUrl = `https://${host}/robots.txt`;
  let current = assertApprovedUrl(robotsUrl, new Set([host]));
  let text = '';
  for (let hop = 0; hop <= MAX_REDIRECTS; hop += 1) {
    await throttle();
    runtime.lastRequestAt = Date.now();
    let response;
    try {
      response = await fetch(current, {
        method: 'GET',
        headers: {
          'user-agent': USER_AGENT,
          accept: 'text/plain',
        },
        redirect: 'manual',
      });
    } catch (error) {
      throw new Error(`Network error while reading robots.txt for ${host}: ${error.message}`);
    }
    if ([401, 403, 429, 451].includes(response.status)) {
      await response.body?.cancel().catch(() => {});
      throw new AccessDeniedError(response.status, current.href);
    }
    if (response.status >= 300 && response.status < 400) {
      const location = response.headers.get('location');
      await response.body?.cancel().catch(() => {});
      if (!location) {
        throw new Error(`Redirect without Location for ${robotsUrl}`);
      }
      const next = new URL(location, current);
      if (next.protocol !== 'https:' || next.hostname.toLowerCase() !== host) {
        throw new Error(`robots.txt redirect leaves approved host: ${next.hostname}`);
      }
      current = next;
      continue;
    }
    if (response.status === 404) {
      await response.body?.cancel().catch(() => {});
      text = '';
      break;
    }
    if (response.status !== 200) {
      await response.body?.cancel().catch(() => {});
      throw new HttpError(response.status, current.href);
    }
    text = await response.text();
    break;
  }
  const rules = compileRobotsRules(text);
  runtime.robots.set(host, rules);
  return rules;
}

async function ensureRobotsAllows(parsedUrl) {
  const rules = await loadRobotsForHost(parsedUrl.hostname.toLowerCase());
  if (!robotsAllows(rules, `${parsedUrl.pathname}${parsedUrl.search}`)) {
    throw new Error(`robots.txt disallows ${parsedUrl.origin}${parsedUrl.pathname}`);
  }
}

async function fetchResource({
  url,
  allowedHosts,
  accept,
  extraHeaders,
  cachePath,
  maxBytes,
  contentTypePrefix,
  force,
}) {
  const initial = assertApprovedUrl(url, allowedHosts);
  if (cachePath && !force) {
    const cached = await readCacheFile(cachePath, maxBytes);
    if (cached) {
      return { buffer: cached, fromCache: true };
    }
  }
  let current = initial;
  for (let hop = 0; hop <= MAX_REDIRECTS; hop += 1) {
    assertApprovedUrl(current.href, allowedHosts);
    await ensureRobotsAllows(current);
    await throttle();
    runtime.lastRequestAt = Date.now();
    let response;
    try {
      response = await fetch(current, {
        method: 'GET',
        headers: {
          'user-agent': USER_AGENT,
          accept,
          ...(extraHeaders || {}),
        },
        redirect: 'manual',
      });
    } catch (error) {
      throw new Error(`Network error for ${current.origin}${current.pathname}: ${error.message}`);
    }
    if ([401, 403, 429, 451].includes(response.status)) {
      await response.body?.cancel().catch(() => {});
      throw new AccessDeniedError(response.status, current.href);
    }
    if (response.status >= 300 && response.status < 400) {
      const location = response.headers.get('location');
      await response.body?.cancel().catch(() => {});
      if (!location) {
        throw new Error(`Redirect without Location for ${current.origin}${current.pathname}`);
      }
      const next = new URL(location, current);
      assertApprovedUrl(next.href, allowedHosts);
      current = next;
      continue;
    }
    if (response.status !== 200) {
      await response.body?.cancel().catch(() => {});
      throw new HttpError(response.status, current.href);
    }
    const contentType = (response.headers.get('content-type') || '').toLowerCase();
    if (contentTypePrefix && !contentType.startsWith(contentTypePrefix)) {
      await response.body?.cancel().catch(() => {});
      throw new Error(
        `Unexpected content-type "${contentType}" for ${current.origin}${current.pathname}`,
      );
    }
    const contentLength = Number(response.headers.get('content-length'));
    if (Number.isFinite(contentLength) && contentLength > maxBytes) {
      await response.body?.cancel().catch(() => {});
      throw new Error(`Response exceeds size limit at ${current.origin}${current.pathname}`);
    }
    const buffer = Buffer.from(await response.arrayBuffer());
    if (buffer.length === 0) {
      throw new Error(`Empty response at ${current.origin}${current.pathname}`);
    }
    if (buffer.length > maxBytes) {
      throw new Error(`Response exceeds size limit at ${current.origin}${current.pathname}`);
    }
    if (cachePath) {
      await writeFileAtomic(cachePath, buffer);
    }
    return { buffer, fromCache: false };
  }
  throw new Error(`Too many redirects for ${initial.origin}${initial.pathname}`);
}

function extractPreloadedState(html) {
  const marker = 'window.__PRELOADED_STATE__';
  const markerIndex = html.indexOf(marker);
  if (markerIndex < 0) {
    throw new Error('SSR preloaded state not found');
  }
  const equalsIndex = html.indexOf('=', markerIndex + marker.length);
  if (equalsIndex < 0) {
    throw new Error('SSR preloaded state assignment not found');
  }
  let start = equalsIndex + 1;
  while (start < html.length && /\s/.test(html[start])) {
    start += 1;
  }
  if (html[start] !== '{') {
    throw new Error('SSR preloaded state does not start with an object');
  }
  let depth = 0;
  let inString = false;
  let escaped = false;
  let end = -1;
  for (let index = start; index < html.length; index += 1) {
    const char = html[index];
    if (inString) {
      if (escaped) {
        escaped = false;
      } else if (char === '\\') {
        escaped = true;
      } else if (char === '"') {
        inString = false;
      }
      continue;
    }
    if (char === '"') {
      inString = true;
    } else if (char === '{') {
      depth += 1;
    } else if (char === '}') {
      depth -= 1;
      if (depth === 0) {
        end = index;
        break;
      }
    }
  }
  if (end < 0) {
    throw new Error('SSR preloaded state is unbalanced');
  }
  try {
    return JSON.parse(html.slice(start, end + 1));
  } catch (error) {
    throw new Error(`SSR preloaded state is not valid JSON: ${error.message}`);
  }
}

function extractCanonicalUrl(html) {
  const tags = html.match(/<link\b[^>]*>/gi) || [];
  for (const tag of tags) {
    if (!/rel=["']canonical["']/i.test(tag)) {
      continue;
    }
    const hrefMatch = tag.match(/href=["']([^"']+)["']/i);
    if (!hrefMatch) {
      continue;
    }
    try {
      const parsed = new URL(hrefMatch[1]);
      if (
        parsed.protocol === 'https:' &&
        parsed.hostname.toLowerCase() === HOST_SITE &&
        /\/vn\/vi\/products\/[A-Z][A-Z0-9]*-\d{3}\/\d{2}$/.test(parsed.pathname)
      ) {
        return `${parsed.origin}${parsed.pathname}`;
      }
    } catch {
      continue;
    }
  }
  return null;
}

function parseProductUrl(rawUrl) {
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    throw new Error(`Invalid product URL: ${rawUrl}`);
  }
  if (parsed.protocol !== 'https:' || parsed.hostname.toLowerCase() !== HOST_SITE) {
    throw new Error(`Product URL must be on https://${HOST_SITE}: ${rawUrl}`);
  }
  const match = parsed.pathname.match(/^\/vn\/vi\/products\/([^/]+)(?:\/([^/]+))?\/?$/);
  if (!match) {
    throw new Error(`Unrecognized product URL path: ${parsed.pathname}`);
  }
  const productId = match[1];
  const priceGroup = match[2] || '00';
  if (!PRODUCT_ID_RE.test(productId)) {
    throw new Error(`Invalid product id: ${productId}`);
  }
  if (!PRICE_GROUP_RE.test(priceGroup)) {
    throw new Error(`Invalid price group: ${priceGroup}`);
  }
  return {
    productId,
    priceGroup,
    canonicalUrl: `${ORIGIN}/vn/vi/products/${productId}/${priceGroup}`,
  };
}

function validateSelectionRow(row, index, options = {}) {
  const label = `selection[${index}]`;
  if (!isPlainObject(row)) {
    throw new Error(`${label} must be an object`);
  }
  for (const field of ['slug', 'name', 'category', 'url']) {
    if (typeof row[field] !== 'string' || row[field].trim().length === 0) {
      throw new Error(`${label}.${field} must be a non-empty string`);
    }
  }
  const slug = row.slug.trim();
  if (!SLUG_RE.test(slug)) {
    throw new Error(`${label}.slug is not a lowercase slug: ${slug}`);
  }
  if (!CHILD_SLUGS.has(row.category.trim())) {
    throw new Error(`${label}.category is not an exact child category slug: ${row.category}`);
  }
  if (options.seenSlugs && options.seenSlugs.has(slug)) {
    throw new Error(`${label}.slug is duplicated: ${slug}`);
  }
  const ref = parseProductUrl(row.url.trim());
  return {
    slug,
    rowName: row.name.trim(),
    category: row.category.trim(),
    url: ref.canonicalUrl,
    productId: ref.productId,
    priceGroup: ref.priceGroup,
  };
}

async function loadSelectionRowsFromFile(filePath) {
  const raw = await readJsonFile(filePath, 'selection.json');
  if (!Array.isArray(raw) || raw.length === 0) {
    throw new Error('selection.json must be a non-empty array');
  }
  const seenSlugs = new Set();
  return raw.map((row, index) => {
    const normalized = validateSelectionRow(row, index, { seenSlugs });
    seenSlugs.add(normalized.slug);
    return normalized;
  });
}

function findProductInState(state, productId, priceGroup) {
  const pdpEntity = state?.entity?.pdpEntity;
  if (!isPlainObject(pdpEntity)) {
    throw new Error('SSR state has no entity.pdpEntity');
  }
  const directKey = `${productId}-${priceGroup}`;
  if (pdpEntity[directKey]?.product) {
    return pdpEntity[directKey].product;
  }
  for (const entry of Object.values(pdpEntity)) {
    const product = entry?.product;
    if (product && product.productId === productId && product.priceGroup === priceGroup) {
      return product;
    }
  }
  for (const entry of Object.values(pdpEntity)) {
    const product = entry?.product;
    if (product && product.productId === productId) {
      return product;
    }
  }
  throw new Error(`SSR state does not contain product ${productId}/${priceGroup}`);
}

function parseProductFromHtml(html, ref) {
  const state = extractPreloadedState(html);
  const product = findProductInState(state, ref.productId, ref.priceGroup);
  if (product.productId !== ref.productId) {
    throw new Error(`SSR productId ${product.productId} does not match ${ref.productId}`);
  }
  const canonicalFromPage = extractCanonicalUrl(html);
  const canonicalUrl =
    canonicalFromPage || `${ORIGIN}/vn/vi/products/${product.productId}/${product.priceGroup}`;
  if (canonicalUrl !== ref.canonicalUrl) {
    throw new Error(`SSR canonical URL ${canonicalUrl} does not match requested ${ref.canonicalUrl}`);
  }
  const colors = Array.isArray(product.colors) ? product.colors : [];
  const sizes = Array.isArray(product.sizes) ? product.sizes : [];
  if (colors.length === 0) {
    throw new Error(`Product ${product.productId} has no colors in SSR data`);
  }
  if (sizes.length === 0) {
    throw new Error(`Product ${product.productId} has no sizes in SSR data`);
  }
  return {
    state,
    product,
    canonicalUrl,
    colors: colors.map((color) => ({
      code: String(color.code || ''),
      displayCode: String(color.displayCode ?? ''),
      label: String(color.name || '').trim(),
      filterCode: String(color.filterCode || '').trim(),
      showFlag: color.display?.showFlag !== false,
    })),
    sizes: sizes.map((size) => ({
      code: String(size.code || ''),
      displayCode: String(size.displayCode ?? ''),
      name: String(size.name || '').trim(),
    })),
    translations: state?.i18n?.translations || {},
  };
}

function urlLooksLikeChip(rawUrl) {
  try {
    const parsed = new URL(rawUrl);
    return (
      parsed.protocol === 'https:' &&
      parsed.hostname.toLowerCase() === HOST_IMAGE &&
      /\/chip\//i.test(parsed.pathname) &&
      /_chip\.(jpe?g|png|webp)$/i.test(parsed.pathname)
    );
  } catch {
    return false;
  }
}

function officialImageUrl(rawUrl, label) {
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    throw new Error(`Invalid ${label} URL: ${rawUrl}`);
  }
  if (parsed.protocol !== 'https:' || parsed.hostname.toLowerCase() !== HOST_IMAGE) {
    throw new Error(`${label} must be an HTTPS URL on ${HOST_IMAGE}: ${parsed.origin}${parsed.pathname}`);
  }
  return `${parsed.origin}${parsed.pathname}`;
}

function getMainImageEntry(images, displayCode) {
  const main = images?.main;
  if (!isPlainObject(main)) {
    return null;
  }
  const direct = main[displayCode];
  if (direct !== undefined) {
    return direct;
  }
  for (const [key, value] of Object.entries(main)) {
    if (String(key) === String(displayCode)) {
      return value;
    }
  }
  return null;
}

function getMainImageUrl(images, displayCode, label) {
  const entry = getMainImageEntry(images, displayCode);
  if (!entry) {
    throw new Error(`Missing main image for ${label} (${displayCode})`);
  }
  const raw = typeof entry === 'string' ? entry : entry.image;
  if (typeof raw !== 'string' || raw.trim().length === 0) {
    throw new Error(`Empty main image URL for ${label} (${displayCode})`);
  }
  return officialImageUrl(raw.trim(), `main image for ${label}`);
}

function getChipUrl(images, displayCode) {
  const chipMap = images?.chip;
  if (!isPlainObject(chipMap)) {
    return null;
  }
  const raw = chipMap[displayCode];
  if (typeof raw !== 'string' || raw.trim().length === 0) {
    return null;
  }
  return urlLooksLikeChip(raw.trim()) ? raw.trim() : null;
}

function translateColorName(label, filterCode, translations) {
  const normalized = String(label || '').trim().toUpperCase();
  if (COLOR_NAME_VI[normalized]) {
    return COLOR_NAME_VI[normalized];
  }
  const familyKey = `text_color_${String(filterCode || '').trim().toLowerCase()}`;
  const familyTranslation = translations?.[familyKey];
  if (
    typeof familyTranslation === 'string' &&
    familyTranslation.trim().length > 0 &&
    !familyTranslation.trim().startsWith('text_')
  ) {
    return familyTranslation.trim();
  }
  return 'Màu khác';
}

function fallbackHexForColor(label, filterCode) {
  const normalized = String(label || '').trim().toUpperCase();
  if (FALLBACK_HEX_BY_NAME[normalized]) {
    return FALLBACK_HEX_BY_NAME[normalized];
  }
  const family = String(filterCode || '').trim().toUpperCase();
  return FALLBACK_HEX_BY_FAMILY[family] || FALLBACK_HEX_BY_FAMILY.OTHER;
}

async function deriveHexFromChipBuffer(buffer) {
  const sharp = getSharp();
  const metadata = await sharp(buffer).metadata();
  if (!metadata.width || !metadata.height) {
    throw new Error('Chip image has no dimensions');
  }
  if (metadata.width > 512 || metadata.height > 512) {
    throw new Error(`Chip image too large: ${metadata.width}x${metadata.height}`);
  }
  const supportedFormats = ['jpeg', 'png', 'webp', 'heif', 'avif'];
  if (!supportedFormats.includes(metadata.format) && metadata.mediaType !== 'image/avif') {
    throw new Error(`Unsupported chip image format: ${metadata.format}`);
  }
  const { data, info } = await sharp(buffer).raw().toBuffer({ resolveWithObject: true });
  const channels = info.channels;
  const x0 = Math.floor(info.width * 0.2);
  const x1 = Math.ceil(info.width * 0.8);
  const y0 = Math.floor(info.height * 0.2);
  const y1 = Math.ceil(info.height * 0.8);
  let r = 0;
  let g = 0;
  let b = 0;
  let weight = 0;
  for (let y = y0; y < y1; y += 1) {
    for (let x = x0; x < x1; x += 1) {
      const offset = (y * info.width + x) * channels;
      if (channels === 4 && data[offset + 3] < 16) {
        continue;
      }
      if (channels === 2 && data[offset + 1] < 16) {
        continue;
      }
      if (channels >= 3) {
        r += data[offset];
        g += data[offset + 1];
        b += data[offset + 2];
      } else {
        const gray = data[offset];
        r += gray;
        g += gray;
        b += gray;
      }
      weight += 1;
    }
  }
  if (weight === 0) {
    throw new Error('Chip image has no visible pixels');
  }
  return rgbToHex(r / weight, g / weight, b / weight);
}

async function resolveColorInfo({
  bundle,
  l2s,
  cacheDir,
  force,
}) {
  const usedCodes = new Set(l2s.map((l2) => String(l2.color?.code || '')));
  const infoByCode = new Map();
  for (const color of bundle.colors) {
    if (!usedCodes.has(color.code)) {
      continue;
    }
    if (!color.code || !color.displayCode) {
      throw new Error(`Incomplete color definition in SSR for ${bundle.product.productId}`);
    }
    const labelVi = translateColorName(color.label, color.filterCode, bundle.translations);
    const display = `${labelVi} (${color.code})`;
    const chipUrl = getChipUrl(bundle.product.images, color.displayCode);
    let hex = null;
    let hexSource = null;
    if (chipUrl) {
      const safeFile = `${bundle.product.productId}-${color.code}`.replace(/[^A-Za-z0-9._-]/g, '_');
      const cachePath = path.join(cacheDir, 'chips', `${safeFile}.chip`);
      try {
        const chipResponse = await fetchResource({
          url: chipUrl,
          allowedHosts: new Set([HOST_IMAGE]),
          accept: 'image/avif,image/webp,image/jpeg,image/png,*/*;q=0.5',
          cachePath,
          maxBytes: CHIP_MAX_BYTES,
          contentTypePrefix: 'image/',
          force,
        });
        hex = await deriveHexFromChipBuffer(chipResponse.buffer);
        hexSource = 'chip';
      } catch (error) {
        if (error instanceof AccessDeniedError) {
          throw error;
        }
        if (error instanceof HttpError && error.status === 404) {
          hex = null;
        } else if (error.name === 'Error' && /Unsupported chip image|Chip image|Empty response|Unexpected content-type/i.test(error.message)) {
          hex = null;
        } else {
          throw error;
        }
      }
    }
    if (!hex) {
      hex = fallbackHexForColor(color.label, color.filterCode);
      hexSource = 'fallback-name';
    }
    if (!HEX_RE.test(hex)) {
      throw new Error(`Derived invalid HEX ${hex} for ${color.code}`);
    }
    infoByCode.set(color.code, {
      colorCode: color.code,
      colorDisplayCode: color.displayCode,
      colorLabel: color.label,
      colorLabelVi: labelVi,
      color: display,
      filterCode: color.filterCode,
      chipUrl,
      hex,
      hexSource,
    });
  }
  for (const l2 of l2s) {
    const code = String(l2.color?.code || '');
    if (!infoByCode.has(code)) {
      throw new Error(`L2S color ${code} is missing from SSR color definitions`);
    }
  }
  return infoByCode;
}

function parsePriceEntry(entry, context) {
  if (!isPlainObject(entry)) {
    throw new Error(`${context}: missing price entry`);
  }
  const readAmount = (node, label, { allowEmpty = false } = {}) => {
    if (node === null || node === undefined) {
      if (allowEmpty) {
        return null;
      }
      throw new Error(`${context}: missing ${label} price`);
    }
    if (!isPlainObject(node)) {
      throw new Error(`${context}: invalid ${label} price object`);
    }
    const currency = node.currency?.code;
    if (currency !== 'VND') {
      throw new Error(`${context}: expected VND currency for ${label}, got ${currency}`);
    }
    if (node.value === null || node.value === undefined || node.value === 0) {
      if (allowEmpty) {
        return null;
      }
      throw new Error(`${context}: invalid ${label} price value ${node.value}`);
    }
    if (!Number.isInteger(node.value) || node.value <= 0) {
      throw new Error(`${context}: ${label} price must be a positive VND integer, got ${node.value}`);
    }
    return node.value;
  };
  const base = readAmount(entry.base, 'base');
  const promo = readAmount(entry.promo, 'promo', { allowEmpty: true });
  const isDualPrice = Boolean(entry.isDualPrice);
  const price = promo !== null ? promo : base;
  return {
    price,
    basePrice: base,
    promoPrice: promo,
    isDualPrice,
    currency: 'VND',
  };
}

function parseL2SResponse(json) {
  if (!isPlainObject(json) || json.status !== 'ok') {
    const detail = json?.error?.details?.[0]?.message || 'unknown error';
    throw new Error(`L2S API returned non-ok status: ${detail}`);
  }
  const result = json.result;
  if (!isPlainObject(result) || !Array.isArray(result.l2s) || result.l2s.length === 0) {
    throw new Error('L2S API returned no variants');
  }
  if (!isPlainObject(result.stocks)) {
    throw new Error('L2S API response has no stocks map');
  }
  if (!isPlainObject(result.prices)) {
    throw new Error('L2S API response has no prices map');
  }
  return result;
}

function isVariantAvailable(l2, stock) {
  return (
    l2.sales === true &&
    stock.disableSizeChip !== true &&
    ['IN_STOCK', 'LOW_STOCK'].includes(stock.statusCode) &&
    Number(stock.quantity) > 0
  );
}

function assembleItem({
  row,
  bundle,
  l2Result,
  colorInfoByCode,
  retrievedAt,
}) {
  const { product } = bundle;
  const productId = product.productId;
  const priceGroup = product.priceGroup;
  const name = String(product.name || '').trim();
  if (!name) {
    throw new Error(`Product ${productId} has no name in SSR data`);
  }
  const description = htmlToText(product.longDescription || product.shortDescription || product.designDetail);
  const material = String(product.composition || '').trim();
  const missingFieldsWarnings = [];
  if (!description) {
    missingFieldsWarnings.push(`Product ${productId} has no description in SSR data`);
  }
  if (!material) {
    missingFieldsWarnings.push(`Product ${productId} has no material/composition in SSR data`);
  }
  if (!CHILD_SLUGS.has(row.category)) {
    throw new Error(`Category ${row.category} is not an allowed child category`);
  }

  const colorByCode = new Map(bundle.colors.map((color) => [color.code, color]));
  const colorDisplayByCode = new Map(bundle.colors.map((color) => [color.displayCode, color]));
  const sizeByCode = new Map(bundle.sizes.map((size) => [size.code, size]));
  const colorOrder = new Map(bundle.colors.map((color, index) => [color.code, index]));
  const sizeOrder = new Map(bundle.sizes.map((size, index) => [size.code, index]));

  const l2s = l2Result.l2s;
  const stocks = l2Result.stocks;
  const prices = l2Result.prices;
  const warnings = [...missingFieldsWarnings];
  let ssrPrice = null;
  try {
    ssrPrice = parsePriceEntry(product.prices, `SSR ${productId}`);
  } catch (error) {
    warnings.push(`SSR product price unusable: ${error.message}`);
  }

  const variants = [];
  const seenCombo = new Set();
  const seenSku = new Set();
  for (const l2 of l2s) {
    const colorCode = String(l2.color?.code || '');
    const colorDisplayCode = String(l2.color?.displayCode ?? '');
    const sizeCode = String(l2.size?.code || '');
    const sizeDisplayCode = String(l2.size?.displayCode ?? '');
    const colorDef = colorByCode.get(colorCode);
    if (!colorDef) {
      throw new Error(`Variant color ${colorCode} is not defined in SSR colors`);
    }
    if (colorDef.displayCode !== colorDisplayCode) {
      throw new Error(`Color display code mismatch for ${colorCode}: ${colorDisplayCode} vs ${colorDef.displayCode}`);
    }
    const sizeDef = sizeByCode.get(sizeCode);
    if (!sizeDef) {
      throw new Error(`Variant size ${sizeCode} is not defined in SSR sizes`);
    }
    if (sizeDef.displayCode !== sizeDisplayCode) {
      throw new Error(`Size display code mismatch for ${sizeCode}: ${sizeDisplayCode} vs ${sizeDef.displayCode}`);
    }
    if (!sizeDef.name) {
      throw new Error(`Missing size label for ${sizeCode}`);
    }
    const comboKey = `${colorCode}|${sizeCode}`;
    if (seenCombo.has(comboKey)) {
      throw new Error(`Duplicate combination from L2S: ${comboKey}`);
    }
    seenCombo.add(comboKey);

    const colorInfo = colorInfoByCode.get(colorCode);
    if (!colorInfo) {
      throw new Error(`No resolved color info for ${colorCode}`);
    }
    const mainImageUrl = getMainImageUrl(product.images, colorDef.displayCode, colorCode);
    const stock = stocks[l2.l2Id];
    if (!isPlainObject(stock)) {
      throw new Error(`No stock record for l2Id ${l2.l2Id}`);
    }
    const stockStatus = String(stock.statusCode || '');
    if (!stockStatus) {
      throw new Error(`Empty stock status for l2Id ${l2.l2Id}`);
    }
    const available = isVariantAvailable(l2, stock);
    const priceInfo = parsePriceEntry(prices[l2.l2Id], `Variant ${l2.l2Id}`);
    if (ssrPrice) {
      if (priceInfo.basePrice !== ssrPrice.basePrice) {
        warnings.push(
          `${productId}: variant ${l2.l2Id} base price ${priceInfo.basePrice} differs from SSR ${ssrPrice.basePrice}`,
        );
      }
      if (priceInfo.promoPrice !== ssrPrice.promoPrice) {
        warnings.push(
          `${productId}: variant ${l2.l2Id} promo price ${priceInfo.promoPrice} differs from SSR ${ssrPrice.promoPrice}`,
        );
      }
    }

    const sku = `${productId}-${colorCode}-${sizeCode}`;
    if (!SKU_RE.test(sku)) {
      throw new Error(`Generated invalid SKU: ${sku}`);
    }
    if (seenSku.has(sku)) {
      throw new Error(`Generated duplicate SKU: ${sku}`);
    }
    seenSku.add(sku);
    const lowStock = stockStatus === 'LOW_STOCK';
    const stockDemo = demoStockFor(sku, available, lowStock);

    variants.push({
      sku,
      color: colorInfo.color,
      hex: colorInfo.hex,
      size: sizeDef.name,
      price: priceInfo.price,
      stock: stockDemo,
      imageUrl: mainImageUrl,
      colorCode,
      colorDisplayCode,
      colorLabel: colorDef.label,
      colorLabelVi: colorInfo.colorLabelVi,
      sizeCode,
      sizeDisplayCode,
      l2Id: String(l2.l2Id || ''),
      communicationCode: String(l2.communicationCode || ''),
      stockStatus,
      stockStatusLabel: String(stock.statusLocalized || ''),
      stockStatusCode: stockStatus,
      sales: l2.sales === true,
      salesType: String(l2.salesType || ''),
      basePrice: priceInfo.basePrice,
      promoPrice: priceInfo.promoPrice,
      currency: priceInfo.currency,
      hexSource: colorInfo.hexSource,
    });
  }

  if (variants.length !== l2s.length) {
    throw new Error(`Variant count ${variants.length} does not match L2S count ${l2s.length}`);
  }

  variants.sort((left, right) => {
    const leftColor = colorOrder.get(left.colorCode) ?? Number.MAX_SAFE_INTEGER;
    const rightColor = colorOrder.get(right.colorCode) ?? Number.MAX_SAFE_INTEGER;
    if (leftColor !== rightColor) {
      return leftColor - rightColor;
    }
    const leftSize = sizeOrder.get(left.sizeCode) ?? Number.MAX_SAFE_INTEGER;
    const rightSize = sizeOrder.get(right.sizeCode) ?? Number.MAX_SAFE_INTEGER;
    if (leftSize !== rightSize) {
      return leftSize - rightSize;
    }
    return left.sku.localeCompare(right.sku);
  });

  const galleryImages = [];
  const addGallery = (url) => {
    if (!galleryImages.includes(url)) {
      galleryImages.push(url);
    }
  };
  for (const color of bundle.colors) {
    const entry = getMainImageEntry(product.images, color.displayCode);
    if (!entry) {
      continue;
    }
    try {
      const raw = typeof entry === 'string' ? entry : entry.image;
      if (typeof raw === 'string' && raw.trim().length > 0) {
        addGallery(officialImageUrl(raw.trim(), `gallery image for ${color.code}`));
      }
    } catch {
      continue;
    }
  }
  for (const sub of product.images?.sub || []) {
    const raw = typeof sub === 'string' ? sub : sub?.image;
    if (typeof raw === 'string' && raw.trim().length > 0) {
      addGallery(officialImageUrl(raw.trim(), 'sub gallery image'));
    }
  }

  const sourceColors = bundle.colors
    .filter((color) => colorInfoByCode.has(color.code))
    .map((color) => {
      const info = colorInfoByCode.get(color.code);
      const entry = getMainImageEntry(product.images, color.displayCode);
      const rawMain = typeof entry === 'string' ? entry : entry?.image;
      let mainImageUrl = null;
      if (typeof rawMain === 'string' && rawMain.trim().length > 0) {
        try {
          mainImageUrl = officialImageUrl(rawMain.trim(), `main image for ${color.code}`);
        } catch {
          mainImageUrl = null;
        }
      }
      return {
        code: color.code,
        displayCode: color.displayCode,
        label: color.label,
        labelVi: info.colorLabelVi,
        filterCode: color.filterCode,
        chipUrl: info.chipUrl,
        hex: info.hex,
        hexSource: info.hexSource,
        mainImageUrl,
      };
    });

  return {
    item: {
      slug: row.slug,
      name,
      category: row.category,
      url: bundle.canonicalUrl,
      description,
      material,
      variants,
      sourceId: productId,
      sourcePriceGroup: priceGroup,
      sourceSite: 'uniqlo-vn',
      sourceUrl: bundle.canonicalUrl,
      retrievedAt,
      gender: String(product.genderName || ''),
      genderCategory: String(product.genderCategory || ''),
      sourceColors,
      sourceSizes: bundle.sizes.map((size) => ({
        code: size.code,
        displayCode: size.displayCode,
        name: size.name,
      })),
      galleryImages,
      sourceL2Count: l2s.length,
      stockIsDemo: true,
      stockDemoNote: 'Demo stock values are synthetic; stockStatus and stock zero/positive availability mirror source data.',
    },
    warnings,
  };
}

function buildL2SUrl(productId, priceGroup) {
  const params = new URLSearchParams({
    withPrices: 'true',
    withStocks: 'true',
    includePreviousPrice: 'false',
    httpFailure: 'true',
  });
  return `${ORIGIN}/vn/api/commerce/v5/vi/products/${encodeURIComponent(productId)}/price-groups/${encodeURIComponent(priceGroup)}/l2s?${params.toString()}`;
}

function buildPdpUrl(productId, priceGroup) {
  return `${ORIGIN}/vn/vi/products/${encodeURIComponent(productId)}/${encodeURIComponent(priceGroup)}`;
}

async function extractRow(row, { cacheDir, force }) {
  const htmlCachePath = path.join(cacheDir, 'html', `${row.slug}.html`);
  const l2sCachePath = path.join(cacheDir, 'l2s', `${row.slug}.json`);

  const htmlResponse = await fetchResource({
    url: buildPdpUrl(row.productId, row.priceGroup),
    allowedHosts: new Set([HOST_SITE]),
    accept: 'text/html,application/xhtml+xml',
    cachePath: htmlCachePath,
    maxBytes: HTML_MAX_BYTES,
    contentTypePrefix: 'text/html',
    force,
  });
  const html = htmlResponse.buffer.toString('utf8');
  const rowRef = {
    productId: row.productId,
    priceGroup: row.priceGroup,
    canonicalUrl: row.url,
  };
  const bundle = parseProductFromHtml(html, rowRef);

  const l2sResponse = await fetchResource({
    url: buildL2SUrl(row.productId, row.priceGroup),
    allowedHosts: new Set([HOST_SITE]),
    accept: 'application/json',
    extraHeaders: { 'x-fr-clientid': CLIENT_ID },
    cachePath: l2sCachePath,
    maxBytes: JSON_MAX_BYTES,
    contentTypePrefix: 'application/json',
    force,
  });
  let l2sJson;
  try {
    l2sJson = JSON.parse(l2sResponse.buffer.toString('utf8'));
  } catch (error) {
    throw new Error(`L2S response is not valid JSON: ${error.message}`);
  }
  const l2Result = parseL2SResponse(l2sJson);
  const colorInfoByCode = await resolveColorInfo({
    bundle,
    l2s: l2Result.l2s,
    cacheDir,
    force,
  });
  const { item, warnings } = assembleItem({
    row,
    bundle,
    l2Result,
    colorInfoByCode,
    retrievedAt: new Date().toISOString(),
  });
  return { item, warnings };
}

function validateItemContract(item, options = {}) {
  const errors = [];
  if (!isPlainObject(item)) {
    return ['Item must be an object'];
  }
  for (const field of ['slug', 'name', 'category', 'url', 'description', 'material']) {
    if (typeof item[field] !== 'string') {
      errors.push(`item.${field} must be a string`);
    }
  }
  if (typeof item.slug === 'string' && !SLUG_RE.test(item.slug)) {
    errors.push(`item.slug is not a lowercase slug: ${item.slug}`);
  }
  if (options.expectedSlug && item.slug !== options.expectedSlug) {
    errors.push(`item.slug ${item.slug} does not match expected ${options.expectedSlug}`);
  }
  if (typeof item.name === 'string' && item.name.trim().length === 0) {
    errors.push('item.name must be non-empty');
  }
  if (typeof item.category === 'string' && !CHILD_SLUGS.has(item.category)) {
    errors.push(`item.category is not an allowed child category slug: ${item.category}`);
  }
  if (options.expectedCategory && item.category !== options.expectedCategory) {
    errors.push(`item.category ${item.category} does not match expected ${options.expectedCategory}`);
  }
  if (typeof item.url === 'string') {
    try {
      const parsed = new URL(item.url);
      if (
        parsed.protocol !== 'https:' ||
        parsed.hostname.toLowerCase() !== HOST_SITE ||
        !/^\/vn\/vi\/products\/[A-Z][A-Z0-9]*-\d{3}\/\d{2}$/.test(parsed.pathname)
      ) {
        errors.push(`item.url is not a canonical UNIQLO VN PDP URL: ${item.url}`);
      }
    } catch {
      errors.push(`item.url is invalid: ${item.url}`);
    }
  }
  if (typeof item.description !== 'string') {
    errors.push('item.description must be a string');
  }
  if (typeof item.material !== 'string') {
    errors.push('item.material must be a string');
  }
  if (!Array.isArray(item.variants) || item.variants.length === 0) {
    errors.push('item.variants must be a non-empty array');
    return errors;
  }
  const seenSkus = new Set();
  const seenCombos = new Set();
  const colorMap = new Map();
  item.variants.forEach((variant, index) => {
    const label = `item.variants[${index}]`;
    if (!isPlainObject(variant)) {
      errors.push(`${label} must be an object`);
      return;
    }
    if (typeof variant.sku !== 'string' || !SKU_RE.test(variant.sku)) {
      errors.push(`${label}.sku is invalid: ${variant.sku}`);
    } else if (seenSkus.has(variant.sku)) {
      errors.push(`${label}.sku is duplicate: ${variant.sku}`);
    } else {
      seenSkus.add(variant.sku);
    }
    if (typeof variant.color !== 'string' || variant.color.trim().length === 0) {
      errors.push(`${label}.color must be non-empty`);
    }
    if (typeof variant.hex !== 'string' || !HEX_RE.test(variant.hex)) {
      errors.push(`${label}.hex must be #RRGGBB uppercase: ${variant.hex}`);
    }
    if (typeof variant.size !== 'string' || variant.size.trim().length === 0) {
      errors.push(`${label}.size must be non-empty`);
    }
    if (!Number.isInteger(variant.price) || variant.price <= 0) {
      errors.push(`${label}.price must be a positive integer VND`);
    }
    if (!Number.isInteger(variant.stock) || variant.stock < 0) {
      errors.push(`${label}.stock must be a non-negative integer`);
    }
    if (typeof variant.imageUrl !== 'string') {
      errors.push(`${label}.imageUrl must be a string`);
    } else {
      try {
        const parsed = new URL(variant.imageUrl);
        if (parsed.protocol !== 'https:' || parsed.hostname.toLowerCase() !== HOST_IMAGE) {
          errors.push(`${label}.imageUrl must be HTTPS on ${HOST_IMAGE}`);
        }
      } catch {
        errors.push(`${label}.imageUrl is invalid: ${variant.imageUrl}`);
      }
    }
    if (typeof variant.colorCode === 'string' && typeof variant.color === 'string') {
      if (!variant.color.includes(variant.colorCode)) {
        errors.push(`${label}.color must include source color code ${variant.colorCode}`);
      }
    }
    if (typeof variant.sizeCode === 'string' && typeof variant.colorCode === 'string') {
      const comboKey = `${variant.colorCode}|${variant.sizeCode}`;
      if (seenCombos.has(comboKey)) {
        errors.push(`${label} duplicates color+size combination ${comboKey}`);
      }
      seenCombos.add(comboKey);
    }
    if (typeof variant.colorCode === 'string') {
      if (colorMap.has(variant.colorCode)) {
        const previous = colorMap.get(variant.colorCode);
        if (previous.color !== variant.color) {
          errors.push(`${label}.color differs from other sizes of ${variant.colorCode}`);
        }
        if (previous.hex !== variant.hex) {
          errors.push(`${label}.hex differs from other sizes of ${variant.colorCode}`);
        }
        if (previous.imageUrl !== variant.imageUrl) {
          errors.push(`${label}.imageUrl differs from other sizes of ${variant.colorCode}`);
        }
      } else {
        colorMap.set(variant.colorCode, variant);
      }
    }
  });
  return errors;
}

function summarizeItems(items) {
  const categories = {};
  const stockStatuses = {};
  const stockStatusLabels = {};
  let variants = 0;
  let inStock = 0;
  let outOfStock = 0;
  let distinctColors = 0;
  let minPrice = null;
  let maxPrice = null;
  let productsWithOutOfStock = 0;
  for (const item of items) {
    categories[item.category] = (categories[item.category] || 0) + 1;
    const itemColors = new Set();
    let hasZero = false;
    for (const variant of item.variants) {
      variants += 1;
      itemColors.add(variant.colorCode || variant.color);
      if (variant.stock === 0) {
        outOfStock += 1;
        hasZero = true;
      } else {
        inStock += 1;
      }
      if (variant.stockStatus) {
        stockStatuses[variant.stockStatus] = (stockStatuses[variant.stockStatus] || 0) + 1;
      }
      if (variant.stockStatusLabel) {
        stockStatusLabels[variant.stockStatusLabel] = (stockStatusLabels[variant.stockStatusLabel] || 0) + 1;
      }
      if (Number.isInteger(variant.price)) {
        minPrice = minPrice === null ? variant.price : Math.min(minPrice, variant.price);
        maxPrice = maxPrice === null ? variant.price : Math.max(maxPrice, variant.price);
      }
    }
    distinctColors += itemColors.size;
    if (hasZero) {
      productsWithOutOfStock += 1;
    }
  }
  return {
    items: items.length,
    variants,
    inStockVariants: inStock,
    outOfStockVariants: outOfStock,
    productsWithOutOfStock,
    distinctColors,
    categories,
    stockStatuses,
    stockStatusLabels,
    minPrice,
    maxPrice,
  };
}

async function loadPilotRows() {
  try {
    await fsp.access(SELECTION_FILE);
  } catch {
    return {
      rows: FALLBACK_PILOT_ROWS.map((row, index) => validateSelectionRow(row, index, { seenSlugs: new Set() })),
      selectionSource: 'fallback-pilot-list',
    };
  }
  const rows = await loadSelectionRowsFromFile(SELECTION_FILE);
  if (rows.length < 5) {
    throw new Error(`selection.json has ${rows.length} rows; pilot needs first 5 rows`);
  }
  return {
    rows: rows.slice(0, 5),
    selectionSource: 'selection.json (first 5 rows)',
  };
}

function printJson(value) {
  process.stdout.write(`${JSON.stringify(value, null, 2)}\n`);
}

async function runPilot(options) {
  const { rows, selectionSource } = await loadPilotRows();
  const items = [];
  const warnings = [];
  const failures = [];
  for (const row of rows) {
    try {
      const result = await extractRow(row, {
        cacheDir: PILOT_CACHE_ROOT,
        force: options.force,
      });
      const errors = validateItemContract(result.item, {
        expectedSlug: row.slug,
        expectedCategory: row.category,
      });
      if (errors.length > 0) {
        throw new Error(`Pilot contract validation failed: ${errors.join('; ')}`);
      }
      items.push(result.item);
      for (const warning of result.warnings) {
        warnings.push(`${row.slug}: ${warning}`);
      }
    } catch (error) {
      if (error instanceof AccessDeniedError) {
        throw error;
      }
      failures.push({ slug: row.slug, error: error.message });
    }
  }
  if (failures.length > 0) {
    printJson({ ok: false, stage: 'pilot', failures, cacheDir: path.relative(BACKEND_DIR, PILOT_CACHE_ROOT) });
    return 1;
  }
  const payload = {
    meta: {
      kind: 'uniqlo-vn-detail-pilot',
      generatedAt: new Date().toISOString(),
      source: 'UNIQLO Vietnam public PDP SSR HTML and page product API (l2s), with color chip thumbnails for HEX',
      sourceHosts: [HOST_SITE, HOST_IMAGE],
      robotsUrl: `${ORIGIN}/robots.txt`,
      authorization: {
        confirmedBy: 'Product Owner',
        scope: 'Automatic collection and reuse of UNIQLO VN public product data and official images for the non-commercial DATN demo',
      },
      requestPolicy: {
        mode: 'serial',
        delayMs: runtime.delayMs,
        userAgent: USER_AGENT,
        cache: path.relative(BACKEND_DIR, PILOT_CACHE_ROOT).split(path.sep).join('/'),
        fullProductImagesDownloaded: false,
      },
      selectionSource,
      counts: summarizeItems(items),
      warnings,
    },
    items,
  };
  await writeJsonAtomic(PILOT_FILE, payload);
  printJson({
    ok: true,
    stage: 'pilot',
    file: path.relative(BACKEND_DIR, PILOT_FILE).split(path.sep).join('/'),
    selectionSource,
    counts: payload.meta.counts,
    warnings: warnings.length,
  });
  return 0;
}

async function runSelection(options) {
  let rows;
  try {
    rows = await loadSelectionRowsFromFile(SELECTION_FILE);
  } catch (error) {
    printJson({ ok: false, stage: 'run', error: error.message, file: path.relative(BACKEND_DIR, SELECTION_FILE).split(path.sep).join('/') });
    return 1;
  }
  if (options.limit !== null) {
    rows = rows.slice(0, options.limit);
  }
  const summary = {
    ok: true,
    stage: 'run',
    selectionRows: rows.length,
    processed: 0,
    succeeded: 0,
    skippedExisting: 0,
    failed: [],
    warnings: 0,
  };
  const collected = [];
  for (const row of rows) {
    const itemPath = path.join(ITEMS_DIR, `${row.slug}.json`);
    if (!options.force) {
      const existing = await readJsonMaybe(itemPath);
      if (existing) {
        const errors = validateItemContract(existing, {
          expectedSlug: row.slug,
          expectedCategory: row.category,
        });
        if (errors.length === 0) {
          summary.skippedExisting += 1;
          collected.push(existing);
          continue;
        }
      }
    }
    try {
      summary.processed += 1;
      const result = await extractRow(row, {
        cacheDir: CACHE_ROOT,
        force: options.force,
      });
      const errors = validateItemContract(result.item, {
        expectedSlug: row.slug,
        expectedCategory: row.category,
      });
      if (errors.length > 0) {
        throw new Error(`Contract validation failed: ${errors.join('; ')}`);
      }
      await writeJsonAtomic(itemPath, result.item);
      summary.succeeded += 1;
      summary.warnings += result.warnings.length;
      collected.push(result.item);
    } catch (error) {
      if (error instanceof AccessDeniedError) {
        summary.ok = false;
        summary.aborted = {
          reason: 'access_denied',
          status: error.status,
          url: error.url,
          slug: row.slug,
        };
        summary.counts = summarizeItems(collected);
        printJson(summary);
        return 2;
      }
      summary.failed.push({ slug: row.slug, error: error.message });
    }
  }
  if (summary.failed.length > 0) {
    summary.ok = false;
  }
  summary.counts = summarizeItems(collected);
  printJson(summary);
  return summary.ok ? 0 : 1;
}

async function verifyItemAgainstCache(item, cacheDir) {
  const errors = [];
  const warnings = [];
  const htmlPath = path.join(cacheDir, 'html', `${item.slug}.html`);
  const l2sPath = path.join(cacheDir, 'l2s', `${item.slug}.json`);
  let html;
  let l2sRaw;
  try {
    html = await fsp.readFile(htmlPath, 'utf8');
  } catch {
    return { errors: [`Missing cached SSR HTML for ${item.slug}`], warnings };
  }
  try {
    l2sRaw = JSON.parse(await fsp.readFile(l2sPath, 'utf8'));
  } catch {
    return { errors: [`Missing cached L2S JSON for ${item.slug}`], warnings };
  }
  const ref = parseProductUrl(item.url);
  const bundle = parseProductFromHtml(html, ref);
  const l2Result = parseL2SResponse(l2sRaw);
  const product = bundle.product;
  if (item.sourceId !== product.productId || item.sourcePriceGroup !== product.priceGroup) {
    errors.push(`${item.slug}: source id/price group mismatch`);
  }
  if (item.name !== String(product.name || '').trim()) {
    errors.push(`${item.slug}: name differs from SSR`);
  }
  const expectedDescription = htmlToText(product.longDescription || product.shortDescription || product.designDetail);
  if (item.description !== expectedDescription) {
    errors.push(`${item.slug}: description differs from SSR`);
  }
  if (item.material !== String(product.composition || '').trim()) {
    errors.push(`${item.slug}: material differs from SSR`);
  }
  if (!Array.isArray(item.galleryImages) || item.galleryImages.length === 0) {
    errors.push(`${item.slug}: galleryImages missing`);
  }
  const l2s = l2Result.l2s;
  if (item.variants.length !== l2s.length) {
    errors.push(`${item.slug}: variants ${item.variants.length} != source l2s ${l2s.length}`);
  }
  const sourceByCombo = new Map(l2s.map((l2) => [`${l2.color.code}|${l2.size.code}`, l2]));
  const colorByCode = new Map(bundle.colors.map((color) => [color.code, color]));
  const sizeByCode = new Map(bundle.sizes.map((size) => [size.code, size]));
  const seen = new Set();
  const chipHexCache = new Map();
  for (const variant of item.variants) {
    const comboKey = `${variant.colorCode}|${variant.sizeCode}`;
    if (seen.has(comboKey)) {
      errors.push(`${item.slug}: duplicate variant combo ${comboKey}`);
      continue;
    }
    seen.add(comboKey);
    const l2 = sourceByCombo.get(comboKey);
    if (!l2) {
      errors.push(`${item.slug}: variant ${comboKey} is not present in source L2S data`);
      continue;
    }
    const l2Id = String(l2.l2Id || '');
    if (variant.l2Id !== l2Id) {
      errors.push(`${item.slug}: variant ${comboKey} l2Id mismatch`);
    }
    if (variant.communicationCode !== String(l2.communicationCode || '')) {
      errors.push(`${item.slug}: variant ${comboKey} communicationCode mismatch`);
    }
    const colorDef = colorByCode.get(variant.colorCode);
    const sizeDef = sizeByCode.get(variant.sizeCode);
    if (!colorDef || colorDef.label !== variant.colorLabel) {
      errors.push(`${item.slug}: variant ${comboKey} color label mismatch`);
    }
    if (!sizeDef || sizeDef.name !== variant.size) {
      errors.push(`${item.slug}: variant ${comboKey} size label mismatch`);
    }
    const stock = l2Result.stocks[l2Id];
    if (!stock) {
      errors.push(`${item.slug}: variant ${comboKey} missing stock record`);
    } else {
      if (variant.stockStatus !== stock.statusCode) {
        errors.push(`${item.slug}: variant ${comboKey} stockStatus mismatch`);
      }
      const available = isVariantAvailable(l2, stock);
      if ((variant.stock > 0) !== available) {
        errors.push(`${item.slug}: variant ${comboKey} stock positivity (${variant.stock}) != availability (${available})`);
      }
      const statusLabel = String(stock.statusLocalized || '');
      if (variant.stockStatusLabel !== statusLabel) {
        errors.push(`${item.slug}: variant ${comboKey} stockStatusLabel mismatch`);
      }
    }
    const priceInfo = parsePriceEntry(l2Result.prices[l2Id], `verify ${l2Id}`);
    if (variant.price !== priceInfo.price) {
      errors.push(`${item.slug}: variant ${comboKey} price ${variant.price} != ${priceInfo.price}`);
    }
    if (variant.basePrice !== priceInfo.basePrice || variant.promoPrice !== priceInfo.promoPrice) {
      errors.push(`${item.slug}: variant ${comboKey} base/promo price mismatch`);
    }
    const mainImageUrl = getMainImageUrl(product.images, colorDef.displayCode, variant.colorCode);
    if (variant.imageUrl !== mainImageUrl) {
      errors.push(`${item.slug}: variant ${comboKey} imageUrl mismatch`);
    }
    if (variant.hexSource === 'chip') {
      const safeFile = `${product.productId}-${variant.colorCode}`.replace(/[^A-Za-z0-9._-]/g, '_');
      const chipPath = path.join(cacheDir, 'chips', `${safeFile}.chip`);
      if (!chipHexCache.has(variant.colorCode)) {
        try {
          const chipBuffer = await fsp.readFile(chipPath);
          chipHexCache.set(variant.colorCode, await deriveHexFromChipBuffer(chipBuffer));
        } catch {
          chipHexCache.set(variant.colorCode, null);
        }
      }
      const expectedHex = chipHexCache.get(variant.colorCode);
      if (expectedHex && expectedHex !== variant.hex) {
        errors.push(`${item.slug}: variant ${comboKey} hex ${variant.hex} != chip ${expectedHex}`);
      }
      if (!expectedHex) {
        warnings.push(`${item.slug}: cached chip image missing for ${variant.colorCode}`);
      }
    }
  }
  for (const comboKey of sourceByCombo.keys()) {
    if (!seen.has(comboKey)) {
      errors.push(`${item.slug}: source combination ${comboKey} missing from item`);
    }
  }
  return { errors, warnings };
}

async function verifyOutputs() {
  const errors = [];
  const warnings = [];
  const pendingPilotChecks = [];
  const report = {
    ok: true,
    pilot: null,
    items: { count: 0, slugs: [] },
    selection: null,
    errors,
    warnings,
  };

  try {
    await fsp.access(SELECTION_FILE);
    const rows = await loadSelectionRowsFromFile(SELECTION_FILE);
    report.selection = { rows: rows.length, categories: [...new Set(rows.map((row) => row.category))].length };
  } catch (error) {
    if (error.code !== 'ENOENT') {
      errors.push(`selection.json: ${error.message}`);
    } else {
      report.selection = { present: false };
    }
  }

  try {
    await fsp.access(PILOT_FILE);
    const pilot = await readJsonFile(PILOT_FILE, 'pilot.json');
    if (!isPlainObject(pilot) || !Array.isArray(pilot.items)) {
      errors.push('pilot.json must be an object with an items array');
    } else {
      const pilotItems = pilot.items;
      pilotItems.forEach((item, index) => {
        const contractErrors = validateItemContract(item);
        for (const error of contractErrors) {
          errors.push(`pilot.items[${index}]: ${error}`);
        }
        if (item && typeof item === 'object' && typeof item.slug === 'string' && SLUG_RE.test(item.slug)) {
          pendingPilotChecks.push(verifyItemAgainstCache(item, PILOT_CACHE_ROOT));
        }
      });
      report.pilot = {
        items: pilotItems.length,
        counts: summarizeItems(pilotItems),
        selectionSource: pilot.meta?.selectionSource || null,
      };
    }
  } catch (error) {
    if (error.code === 'ENOENT') {
      report.pilot = { present: false };
    } else {
      errors.push(`pilot.json: ${error.message}`);
    }
  }

  try {
    const entries = await fsp.readdir(ITEMS_DIR, { withFileTypes: true });
    const files = entries.filter((entry) => entry.isFile() && entry.name.endsWith('.json')).map((entry) => entry.name);
    for (const file of files) {
      const item = await readJsonFile(path.join(ITEMS_DIR, file), `items/${file}`);
      const contractErrors = validateItemContract(item, { expectedSlug: path.basename(file, '.json') });
      for (const error of contractErrors) {
        errors.push(`items/${file}: ${error}`);
      }
      if (isPlainObject(item) && typeof item.slug === 'string') {
        const result = await verifyItemAgainstCache(item, CACHE_ROOT);
        errors.push(...result.errors);
        warnings.push(...result.warnings);
      }
      report.items.count += 1;
      report.items.slugs.push(item.slug);
    }
  } catch (error) {
    if (error.code !== 'ENOENT') {
      throw error;
    }
  }

  if (pendingPilotChecks.length > 0) {
    const results = await Promise.all(pendingPilotChecks);
    for (const result of results) {
      errors.push(...result.errors);
      warnings.push(...result.warnings);
    }
  }
  report.items.slugs.sort();
  report.ok = errors.length === 0;
  printJson(report);
  return report.ok ? 0 : 1;
}

function parseArgs(argv) {
  const command = argv[0] || 'help';
  const options = {
    command,
    force: false,
    limit: null,
    delayMs: null,
    help: false,
  };
  for (const arg of argv.slice(1)) {
    if (arg === '--force') {
      options.force = true;
    } else if (arg === '--help' || arg === '-h') {
      options.help = true;
    } else if (arg.startsWith('--limit=')) {
      const value = Number.parseInt(arg.slice('--limit='.length), 10);
      if (!Number.isInteger(value) || value < 1) {
        throw new Error('--limit must be a positive integer');
      }
      options.limit = value;
    } else if (arg.startsWith('--delay-ms=')) {
      const value = Number.parseInt(arg.slice('--delay-ms='.length), 10);
      if (!Number.isInteger(value) || value <= 0) {
        throw new Error('--delay-ms must be a positive integer');
      }
      options.delayMs = value;
    } else {
      throw new Error(`Unknown argument: ${arg}`);
    }
  }
  return options;
}

function printUsage() {
  process.stdout.write(
    [
      'Usage:',
      '  node tools/uniqlo/detail.mjs pilot [--force] [--delay-ms=2000]',
      '  node tools/uniqlo/detail.mjs run [--force] [--limit=N] [--delay-ms=2000]',
      '  node tools/uniqlo/detail.mjs verify',
      '',
      'pilot reads the first 5 rows of storage/app/uniqlo-vn/selection.json when present, otherwise uses 5 fallback PDPs.',
      'pilot writes storage/app/uniqlo-vn/pilot.json and caches under storage/app/uniqlo-vn/cache/detail/pilot/.',
      'run reads storage/app/uniqlo-vn/selection.json and writes storage/app/uniqlo-vn/items/<slug>.json with resume.',
      'verify checks contracts and compares outputs with cached source SSR and L2S data.',
      '',
    ].join('\n'),
  );
}

async function main() {
  const options = parseArgs(process.argv.slice(2));
  if (options.help || options.command === 'help') {
    printUsage();
    return 0;
  }
  if (options.delayMs !== null) {
    runtime.delayMs = Math.max(MIN_DELAY_MS, options.delayMs);
  }
  if (options.command === 'pilot') {
    return runPilot(options);
  }
  if (options.command === 'run') {
    return runSelection(options);
  }
  if (options.command === 'verify') {
    return verifyOutputs();
  }
  throw new Error(`Unknown command: ${options.command}`);
}

const isMain =
  process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isMain) {
  main()
    .then((code) => {
      process.exitCode = code;
    })
    .catch((error) => {
      if (error instanceof AccessDeniedError) {
        console.error(JSON.stringify({ ok: false, accessDenied: true, status: error.status, url: error.url, message: error.message }, null, 2));
        process.exitCode = 2;
        return;
      }
      console.error(error.stack || error.message);
      process.exitCode = 1;
    });
}

export {
  AccessDeniedError,
  assembleItem,
  buildL2SUrl,
  compileRobotsRules,
  extractPreloadedState,
  parseProductFromHtml,
  parseProductUrl,
  robotsAllows,
  validateItemContract,
  validateSelectionRow,
};

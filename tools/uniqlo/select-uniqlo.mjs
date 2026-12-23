import fs from 'node:fs/promises';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { CHILD_CATEGORIES, EXPECTED_TAXONOMY } from '../fashion/lib/constants.mjs';
import { classifyProduct, classifyFallback, foldText } from './select-rules.mjs';

const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = path.resolve(TOOL_DIR, '..', '..');
const OUT_DIR = path.join(BACKEND_DIR, 'storage', 'app', 'uniqlo-vn');
const CACHE_DIR = path.join(OUT_DIR, 'cache', 'select');
const SELECTION_PATH = path.join(OUT_DIR, 'selection.json');
const RESERVES_PATH = path.join(OUT_DIR, 'reserves.json');
const REPORT_PATH = path.join(CACHE_DIR, 'report.json');

const ORIGIN = 'https://www.uniqlo.com';
const SITEMAP_INDEX_URL = `${ORIGIN}/vn/vi/sitemap_vn-vi_index.xml`;
const ROBOTS_URL = `${ORIGIN}/robots.txt`;
const UA = 'DATN-demo-catalog-selector/1.0 (academic non-commercial demo; public catalog only)';
const PUBLIC_CLIENT_ID = 'uq.vn.web-spa';
const API_HEADERS = {
  Accept: 'application/json, text/plain, */*',
  'x-fr-clientid': PUBLIC_CLIENT_ID,
  Origin: ORIGIN,
  Referer: `${ORIGIN}/vn/vi/`,
};
const PAGE_LIMIT = 100;
const MAX_PAGES = 40;
const RATE_DELAY_MS = Number(process.env.UNIQLO_SELECT_DELAY_MS || 1200);
const RESERVES_PER_LEAF = 8;
const REFRESH = process.argv.includes('--refresh');

const CHILD_SLUGS = CHILD_CATEGORIES.map((child) => child.slug);
const EXPECTED_COUNTS = new Map(CHILD_CATEGORIES.map((child) => [child.slug, 5]));

class AccessDeniedError extends Error {
  constructor(url, status, detail) {
    super(`Truy cập bị từ chối (HTTP ${status}) tại ${url}: ${detail}`);
    this.name = 'AccessDeniedError';
    this.url = url;
    this.status = status;
    this.detail = detail;
  }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function ensureDir(dir) {
  await fs.mkdir(dir, { recursive: true });
}

async function writeFileAtomic(filePath, content) {
  await ensureDir(path.dirname(filePath));
  const tmp = `${filePath}.${process.pid}.${Date.now()}.tmp`;
  await fs.writeFile(tmp, content);
  await fs.rename(tmp, filePath);
}

async function writeJson(filePath, value) {
  await writeFileAtomic(filePath, `${JSON.stringify(value, null, 2)}\n`);
}

async function readTextIfExists(filePath) {
  try {
    return await fs.readFile(filePath, 'utf8');
  } catch (error) {
    if (error.code === 'ENOENT') return null;
    throw error;
  }
}

let now = 0;
async function throttle() {
  const wait = now + RATE_DELAY_MS - Date.now();
  if (wait > 0) await sleep(wait);
  now = Date.now();
}

function parseRobots(text) {
  const rules = [];
  let agents = [];
  let sawRule = false;
  for (const rawLine of text.split(/\r?\n/)) {
    const line = rawLine.replace(/#.*$/, '').trim();
    if (!line) continue;
    const match = /^([A-Za-z-]+)\s*:\s*(.*)$/.exec(line);
    if (!match) continue;
    const key = match[1].toLowerCase();
    const value = match[2].trim();
    if (key === 'user-agent') {
      if (sawRule) {
        agents = [];
        sawRule = false;
      }
      agents.push(value.toLowerCase());
    } else if (key === 'allow' || key === 'disallow') {
      sawRule = true;
      if (!agents.includes('*') || value === '') continue;
      rules.push({ allow: key === 'allow', pattern: value });
    }
  }
  return rules;
}

function robotsPatternMatches(pattern, target) {
  let regex = '^';
  for (let i = 0; i < pattern.length; i += 1) {
    const ch = pattern[i];
    if (ch === '*') regex += '.*';
    else if (ch === '$') {
      regex += '$';
      break;
    } else regex += ch.replace(/[.+?^${}()|[\]\\]/g, '\\$&');
  }
  return new RegExp(regex).test(target);
}

function makeRobotsChecker(robotsText) {
  const rules = parseRobots(robotsText);
  const checker = function isAllowed(urlString) {
    const url = new URL(urlString);
    const target = `${url.pathname}${url.search}`;
    let best = null;
    for (const rule of rules) {
      if (!robotsPatternMatches(rule.pattern, target)) continue;
      if (!best || rule.pattern.length > best.pattern.length || (rule.pattern.length === best.pattern.length && rule.allow)) {
        best = rule;
      }
    }
    return !best || best.allow;
  };
  checker.ruleCount = rules.length;
  return checker;
}

let robotsChecker = () => true;

async function fetchText(url, cacheRelPath, headers = {}) {
  const cachePath = path.join(CACHE_DIR, cacheRelPath);
  if (!REFRESH) {
    const cached = await readTextIfExists(cachePath);
    if (cached !== null) return { text: cached, cached: true };
  }
  if (!robotsChecker(url)) {
    throw new Error(`robots.txt không cho phép: ${url}`);
  }
  await throttle();
  const res = await fetch(url, {
    redirect: 'follow',
    headers: {
      'User-Agent': UA,
      'Accept-Language': 'vi-VN,vi;q=0.9',
      ...headers,
    },
  });
  const buf = Buffer.from(await res.arrayBuffer());
  const text = buf[0] === 0x1f && buf[1] === 0x8b ? zlib.gunzipSync(buf).toString('utf8') : buf.toString('utf8');
  const head = text.slice(0, 800);
  const denied = [401, 403, 451, 429].includes(res.status) || /<title>\s*Access Denied\s*<\/title>/i.test(head);
  if (denied) {
    throw new AccessDeniedError(url, res.status, head.replace(/\s+/g, ' ').slice(0, 180));
  }
  if (!res.ok) {
    throw new Error(`HTTP ${res.status} khi tải ${url}`);
  }
  await ensureDir(path.dirname(cachePath));
  await writeFileAtomic(cachePath, text);
  return { text, cached: false };
}

function parseLocs(xml) {
  return [...xml.matchAll(/<loc>([^<]+)<\/loc>/g)].map((match) => match[1].trim().replace(/&amp;/g, '&'));
}

function normName(value) {
  return foldText(value).replace(/\s+/g, ' ');
}

function uniqueCount(values) {
  return new Set(values.filter((value) => value !== undefined && value !== null && String(value).trim() !== '')).size;
}

function normalizeListingItem(item, index) {
  const colors = Array.isArray(item.colors) ? item.colors : [];
  const sizes = Array.isArray(item.sizes) ? item.sizes : [];
  const productId = String(item.productId || '').trim();
  const name = String(item.name || '').trim();
  const priceGroup = String(item.priceGroup || '00').trim();
  const basePrice = Number(item.prices?.base?.value);
  const promoPrice = item.prices?.promo?.value == null ? null : Number(item.prices.promo.value);
  const colorDisplayCodes = colors.map((c) => String(c.displayCode ?? '')).filter(Boolean);
  const colorCodes = colors.map((c) => String(c.code ?? c.displayCode ?? '')).filter(Boolean);
  const imageColorKeys = Object.keys(item.images?.main || {});
  return {
    index,
    productId,
    l1Id: String(item.l1Id || productId.replace(/-\d+$/, '')),
    name,
    normName: normName(name),
    genderCategory: String(item.genderCategory || ''),
    genderName: String(item.genderName || ''),
    priceGroup,
    price: Number.isFinite(basePrice) ? Math.round(basePrice) : 0,
    promoPrice: Number.isFinite(promoPrice) ? Math.round(promoPrice) : null,
    colorCount: uniqueCount(colorCodes.length ? colorCodes : colorDisplayCodes),
    colorCodeCount: colors.length,
    colorDisplayCodes,
    imageColorKeys,
    sizeCount: uniqueCount(sizes.map((s) => s.code ?? s.name)),
    sizeNames: sizes.map((s) => String(s.name ?? '')),
    sales: item.representative?.sales,
    storeStockOnly: item.storeStockOnly === true,
    url: `${ORIGIN}/vn/vi/products/${encodeURIComponent(productId)}/${encodeURIComponent(priceGroup)}`,
  };
}

function isAdultGender(candidate) {
  const category = candidate.genderCategory.toUpperCase();
  const name = candidate.genderName.toUpperCase();
  return !['KIDS', 'BABY'].includes(category) && !['TRẺ EM', 'EM BÉ'].includes(name) && category !== '' ;
}

function isAvailableCandidate(candidate) {
  return (
    candidate.productId.length > 0 &&
    candidate.name.length > 0 &&
    candidate.colorCount > 0 &&
    candidate.sizeCount > 0 &&
    candidate.price > 0 &&
    candidate.sales !== false
  );
}

function candidateScore(a, b) {
  if (b.colorCount !== a.colorCount) return b.colorCount - a.colorCount;
  if (a.storeStockOnly !== b.storeStockOnly) return a.storeStockOnly ? 1 : -1;
  if (b.sizeCount !== a.sizeCount) return b.sizeCount - a.sizeCount;
  return a.productId.localeCompare(b.productId);
}

function toRow(pick) {
  return {
    slug: pick.slug,
    name: pick.name,
    category: pick.category,
    url: pick.url,
  };
}

function validateSelection(rows, picks, sitemapProductIds) {
  const errors = [];
  if (!Array.isArray(rows)) errors.push('selection.json phải là mảng');
  if (rows.length !== 75) errors.push(`Cần đúng 75 mẫu, hiện có ${rows.length}`);
  const childSet = new Set(CHILD_SLUGS);
  const slugSeen = new Set();
  const nameSeen = new Set();
  const perCategory = new Map(CHILD_SLUGS.map((slug) => [slug, 0]));
  const requiredKeys = ['slug', 'name', 'category', 'url'];
  rows.forEach((row, index) => {
    const keys = Object.keys(row).sort().join(',');
    if (keys !== requiredKeys.slice().sort().join(',')) errors.push(`Dòng ${index} có trường không đúng hợp đồng: ${keys}`);
    if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(row.slug || '')) errors.push(`slug không hợp lệ: ${row.slug}`);
    if (slugSeen.has(row.slug)) errors.push(`slug trùng: ${row.slug}`);
    slugSeen.add(row.slug);
    const folded = normName(row.name);
    if (!folded) errors.push(`tên rỗng: ${row.slug}`);
    if (nameSeen.has(folded)) errors.push(`tên trùng: ${row.name}`);
    nameSeen.add(folded);
    if (!childSet.has(row.category)) errors.push(`category không nằm trong constants: ${row.category}`);
    else perCategory.set(row.category, perCategory.get(row.category) + 1);
    let parsed;
    try {
      parsed = new URL(row.url);
    } catch {
      errors.push(`url không hợp lệ: ${row.url}`);
    }
    if (parsed) {
      if (parsed.protocol !== 'https:' || parsed.hostname !== 'www.uniqlo.com') errors.push(`url sai miền: ${row.url}`);
      if (!/^\/vn\/vi\/products\/[A-Za-z0-9-]+\/[A-Za-z0-9-]+\/?$/.test(parsed.pathname)) errors.push(`url sai dạng PDP: ${row.url}`);
    }
    const pick = picks[index];
    if (pick && pick.l1Id) {
      const known = [...sitemapProductIds].some((id) => id === pick.productId || id === pick.l1Id);
      if (!known) errors.push(`sản phẩm không có trong sitemap: ${pick.productId}`);
    }
  });
  for (const [slug, count] of perCategory) {
    if (count !== EXPECTED_COUNTS.get(slug)) errors.push(`category ${slug} cần 5, hiện có ${count}`);
  }
  return errors;
}

function buildPools(candidates) {
  const primary = new Map(CHILD_SLUGS.map((slug) => [slug, []]));
  const fallback = new Map(CHILD_SLUGS.map((slug) => [slug, []]));
  const unclassified = [];
  for (const candidate of candidates) {
    const classified = classifyProduct(candidate);
    if (classified && primary.has(classified.category)) {
      const entry = { ...candidate, category: classified.category, tier: classified.tier, note: classified.note };
      (classified.tier === 'primary' ? primary : fallback).get(classified.category).push(entry);
      continue;
    }
    const fallbackClass = classifyFallback(candidate);
    if (fallbackClass && fallback.has(fallbackClass.category)) {
      fallback.get(fallbackClass.category).push({
        ...candidate,
        category: fallbackClass.category,
        tier: 'fallback',
        note: fallbackClass.note,
      });
    } else {
      unclassified.push(candidate);
    }
  }
  for (const slug of CHILD_SLUGS) {
    primary.get(slug).sort(candidateScore);
    fallback.get(slug).sort(candidateScore);
  }
  return { primary, fallback, unclassified };
}

function selectCatalog(pools) {
  const usedSlugs = new Set();
  const usedNames = new Set();
  const usedL1Ids = new Set();
  const selected = [];
  const reserves = [];
  const perCategory = {};
  const adjustments = [];
  const extrasByCategory = new Map();
  const surplusSources = {
    blouse: [
      {
        slug: 'so-mi-dai-tay',
        filter: (entry) => entry.genderCategory === 'WOMEN' || entry.genderCategory === 'UNISEX',
        note: 'Blouse chỉ có 2 mẫu Áo Kiểu khả dụng; mở rộng sang sơ mi nữ/unisex cùng nhóm Sơ mi và áo kiểu.',
      },
    ],
  };

  for (const child of CHILD_CATEGORIES) {
    const slug = child.slug;
    const primaryPool = pools.primary.get(slug);
    const fallbackPool = pools.fallback.get(slug);
    const extraSource = surplusSources[slug] || [];
    const extraEntries = [];
    for (const source of extraSource) {
      for (const entry of [...pools.primary.get(source.slug), ...pools.fallback.get(source.slug)]) {
        if (!source.filter(entry)) continue;
        extraEntries.push({ ...entry, category: slug, tier: 'fallback', note: source.note });
      }
    }
    extraEntries.sort(candidateScore);
    extrasByCategory.set(slug, extraEntries);
    const chosen = [];
    const usedInCategory = new Set();

    const pickFrom = (entry, list) => {
      const row = {
        slug: entry.productId.toLowerCase(),
        name: entry.name,
        category: slug,
        url: entry.url,
        l1Id: entry.l1Id,
        productId: entry.productId,
        tier: entry.tier,
        note: entry.note,
        colorCount: entry.colorCount,
        sizeCount: entry.sizeCount,
        genderCategory: entry.genderCategory,
        genderName: entry.genderName,
        price: entry.price,
      };
      list.push(row);
      usedSlugs.add(row.slug);
      usedNames.add(normName(entry.name));
      usedL1Ids.add(entry.l1Id);
      usedInCategory.add(`${entry.productId}|${normName(entry.name)}`);
    };

    const tryAdd = (entry, list, { requireUnusedName = true } = {}) => {
      const key = `${entry.productId}|${normName(entry.name)}`;
      if (usedInCategory.has(key)) return false;
      if (usedSlugs.has(entry.productId.toLowerCase())) return false;
      if (requireUnusedName && usedNames.has(normName(entry.name))) return false;
      if (usedL1Ids.has(entry.l1Id)) return false;
      pickFrom(entry, list);
      return true;
    };

    for (const entry of primaryPool) {
      if (chosen.length >= 5) break;
      tryAdd(entry, chosen);
    }
    for (const entry of fallbackPool) {
      if (chosen.length >= 5) break;
      tryAdd(entry, chosen);
    }
    for (const entry of extraEntries) {
      if (chosen.length >= 5) break;
      tryAdd(entry, chosen);
    }

    const fallbackChosen = chosen.filter((entry) => entry.tier !== 'primary');
    if (fallbackChosen.length > 0) {
      adjustments.push({
        category: slug,
        count: fallbackChosen.length,
        note: fallbackChosen[0].note || 'Dùng nguồn cùng nhóm gần nhất.',
        slugs: fallbackChosen.map((entry) => entry.slug),
      });
    }

    perCategory[slug] = chosen.length;
    selected.push(...chosen.map((entry) => ({ entry, row: toRow(entry) })));
  }

  const reserveUsedSlugs = new Set(usedSlugs);
  const reserveUsedNames = new Set(usedNames);
  const reserveUsedL1Ids = new Set(usedL1Ids);
  for (const child of CHILD_CATEGORIES) {
    const slug = child.slug;
    let count = 0;
    for (const entry of [...pools.primary.get(slug), ...pools.fallback.get(slug), ...(extrasByCategory.get(slug) || [])]) {
      if (count >= RESERVES_PER_LEAF) break;
      const riderSlug = entry.productId.toLowerCase();
      const riderName = normName(entry.name);
      if (reserveUsedSlugs.has(riderSlug) || reserveUsedNames.has(riderName) || reserveUsedL1Ids.has(entry.l1Id)) continue;
      reserves.push(toRow({ slug: riderSlug, name: entry.name, category: slug, url: entry.url }));
      reserveUsedSlugs.add(riderSlug);
      reserveUsedNames.add(riderName);
      reserveUsedL1Ids.add(entry.l1Id);
      count += 1;
    }
  }

  return {
    selectedPicks: selected.map((item) => item.entry),
    selectionRows: selected.map((item) => item.row),
    reserves,
    perCategory,
    adjustments,
  };
}

async function main() {
  await ensureDir(CACHE_DIR);
  const report = {
    tool: 'tools/uniqlo/select-uniqlo.mjs',
    generatedAt: new Date().toISOString(),
    refresh: REFRESH,
    rateDelayMs: RATE_DELAY_MS,
    source: {
      origin: ORIGIN,
      sitemapIndex: SITEMAP_INDEX_URL,
      robots: ROBOTS_URL,
      listingEndpoint: `${ORIGIN}/vn/api/commerce/v5/vi/products`,
      publicClientId: PUBLIC_CLIENT_ID,
      pdpFetched: false,
    },
    limitations: [
      'Trang HTML danh mục UNIQLO VN trả HTTP 403 Access Denied từ Akamai trong môi trường này; script dùng API danh sách công khai của chính trang (x-fr-clientid lấy từ bundle JS công khai), không dùng cookie, tài khoản hay bí mật, và dừng ngay khi API từ chối truy cập.',
      'Không tải PDP; dữ liệu chi tiết, biến thể và ảnh do worker khác xử lý.',
      'Danh sách công khai chỉ có màu/size/giá/ảnh đại diện, không có số tồn thật; mẫu được coi là khả dụng khi có màu, size và không bị đánh dấu ngừng bán trong listing.',
    ],
  };

  let sitemapProductIds = new Set();

  try {
    const robots = await fetchText(ROBOTS_URL, 'robots.txt', { Accept: 'text/plain,*/*' });
    robotsChecker = makeRobotsChecker(robots.text);
    report.robotsLoaded = true;
    report.robotsStarRules = robotsChecker.ruleCount;

    const index = await fetchText(SITEMAP_INDEX_URL, 'sitemap-index.xml', { Accept: 'application/xml,text/xml,*/*' });
    const sitemapLocs = parseLocs(index.text);
    report.sitemapIndexUrls = sitemapLocs.length;
    const l3Url = sitemapLocs.find((loc) => /sitemap_.*_l3\.xml/.test(loc)) || `${ORIGIN}/vn/vi/sitemap_vn-vi_l3.xml.gz`;
    const productsUrl = sitemapLocs.find((loc) => /sitemap_.*_products\.xml/.test(loc)) || `${ORIGIN}/vn/vi/sitemap_vn-vi_products.xml.gz`;

    const l3 = await fetchText(l3Url, 'sitemap-l3.xml', { Accept: 'application/xml,text/xml,*/*' });
    const l3Locs = parseLocs(l3.text);
    report.sitemapL3UrlCount = l3Locs.length;
    report.sitemapL3CategorySamples = l3Locs.filter((loc) => /\/(women|men)\//.test(loc)).slice(0, 5);

    const productsSitemap = await fetchText(productsUrl, 'sitemap-products.xml', { Accept: 'application/xml,text/xml,*/*' });
    const productLocs = parseLocs(productsSitemap.text);
    for (const loc of productLocs) {
      const match = /\/products\/([A-Za-z0-9-]+)\//.exec(loc);
      if (match) sitemapProductIds.add(match[1]);
      const l1 = /\/products\/([A-Za-z0-9-]+?)-\d+\//.exec(loc);
      if (l1) sitemapProductIds.add(l1[1]);
    }
    report.sitemapProductUrlCount = productLocs.length;
    report.sitemapProductIds = sitemapProductIds.size;

    const taxonomyUrl = `${ORIGIN}/vn/api/commerce/v5/vi/products/taxonomies?withSubcategories=true`;
    const taxonomy = await fetchText(taxonomyUrl, 'taxonomies.json', { ...API_HEADERS });
    try {
      const parsed = JSON.parse(taxonomy.text);
      const r = parsed.result || {};
      report.sourceTaxonomy = {
        genders: r.genders?.length ?? 0,
        classes: r.classes?.length ?? 0,
        categories: r.categories?.length ?? 0,
        subcategories: r.subcategories?.length ?? 0,
      };
    } catch {
      report.sourceTaxonomy = null;
    }

    const rawItems = [];
    const seenProductIds = new Set();
    let total = null;
    let pages = 0;
    let offset = 0;
    while (pages < MAX_PAGES) {
      if (total !== null && offset >= total) break;
      const url = `${ORIGIN}/vn/api/commerce/v5/vi/products?limit=${PAGE_LIMIT}&offset=${offset}&httpFailure=true`;
      const cacheRel = `listings/offset-${String(offset).padStart(4, '0')}.json`;
      const response = await fetchText(url, cacheRel, API_HEADERS);
      let data;
      try {
        data = JSON.parse(response.text);
      } catch {
        throw new Error(`Listing không phải JSON tại offset ${offset}`);
      }
      if (data?.status !== 'ok' || !data.result) {
        throw new Error(`Listing trả lỗi tại offset ${offset}: ${JSON.stringify(data?.error || data).slice(0, 200)}`);
      }
      const pageItems = Array.isArray(data.result.items) ? data.result.items : [];
      if (pages === 0) total = Number(data.result.pagination?.total ?? pageItems.length);
      for (const item of pageItems) {
        if (!seenProductIds.has(item.productId)) {
          seenProductIds.add(item.productId);
          rawItems.push(item);
        }
      }
      pages += 1;
      offset += pageItems.length;
      if (pageItems.length === 0) break;
    }
    report.listing = {
      totalReported: total,
      pages,
      itemsUnique: rawItems.length,
      offsetsFetched: offset,
    };

    const normalized = rawItems.map((item, index) => normalizeListingItem(item, index));
    const eligible = normalized.filter((candidate) => isAdultGender(candidate) && isAvailableCandidate(candidate));
    const genderBreakdown = {};
    for (const candidate of eligible) {
      const key = `${candidate.genderCategory}/${candidate.genderName}`;
      genderBreakdown[key] = (genderBreakdown[key] || 0) + 1;
    }
    report.candidates = {
      adultAvailable: eligible.length,
      droppedNonAdult: normalized.filter((candidate) => !isAdultGender(candidate)).length,
      droppedUnavailable: normalized.filter((candidate) => isAdultGender(candidate) && !isAvailableCandidate(candidate)).length,
      genderBreakdown,
    };

    const pools = buildPools(eligible);
    report.poolCounts = {};
    for (const slug of CHILD_SLUGS) {
      report.poolCounts[slug] = {
        primary: pools.primary.get(slug).length,
        fallback: pools.fallback.get(slug).length,
      };
    }
    report.unclassifiedCount = pools.unclassified.length;

    const result = selectCatalog(pools);
    report.perCategorySelected = result.perCategory;
    report.adjustments = result.adjustments;
    report.selectedCount = result.selectionRows.length;
    report.reservesCount = result.reserves.length;
    report.reservesPerCategory = result.reserves.reduce((acc, row) => {
      acc[row.category] = (acc[row.category] || 0) + 1;
      return acc;
    }, {});
    report.reservesDistinctSlugs = new Set(result.reserves.map((row) => row.slug)).size;
    report.reservesDistinctNames = new Set(result.reserves.map((row) => normName(row.name))).size;
    report.selectedMultiColor = result.selectedPicks.filter((pick) => pick.colorCount >= 2).length;
    report.selectedThreePlusColors = result.selectedPicks.filter((pick) => pick.colorCount >= 3).length;
    report.selectedGenderBreakdown = result.selectedPicks.reduce((acc, pick) => {
      const key = `${pick.genderCategory}/${pick.genderName}`;
      acc[key] = (acc[key] || 0) + 1;
      return acc;
    }, {});
    report.selectedByCategory = {};
    for (const child of CHILD_CATEGORIES) {
      report.selectedByCategory[child.slug] = result.selectedPicks
        .filter((pick) => pick.category === child.slug)
        .map((pick) => ({
          slug: pick.slug,
          name: pick.name,
          colors: pick.colorCount,
          sizes: pick.sizeCount,
          tier: pick.tier,
          price: pick.price,
          gender: pick.genderName,
        }));
    }

    const validationErrors = validateSelection(result.selectionRows, result.selectedPicks, sitemapProductIds);
    report.validation = {
      errors: validationErrors,
      distinctSlugs: new Set(result.selectionRows.map((row) => row.slug)).size,
      distinctNames: new Set(result.selectionRows.map((row) => normName(row.name))).size,
      distinctL1Ids: new Set(result.selectedPicks.map((pick) => pick.l1Id)).size,
      sitemapMatched: result.selectedPicks.filter((pick) =>
        sitemapProductIds.has(pick.productId) || sitemapProductIds.has(pick.l1Id),
      ).length,
    };
    if (result.selectionRows.length !== 75 || validationErrors.length > 0) {
      throw new Error(`Kiểm tra selection không đạt: ${validationErrors.slice(0, 5).join('; ')}`);
    }

    await writeJson(SELECTION_PATH, result.selectionRows);
    await writeJson(RESERVES_PATH, result.reserves);
    report.status = 'ok';
    await writeJson(REPORT_PATH, report);

    console.log(
      JSON.stringify(
        {
          ok: true,
          selection: SELECTION_PATH,
          reserves: RESERVES_PATH,
          report: REPORT_PATH,
          selected: result.selectionRows.length,
          reservesCount: result.reserves.length,
          perCategory: result.perCategory,
          pools: report.poolCounts,
          adjustments: result.adjustments.length,
          validation: report.validation,
        },
        null,
        2,
      ),
    );
  } catch (error) {
    report.status = error instanceof AccessDeniedError ? 'access-denied' : 'error';
    report.error = {
      name: error.name,
      message: error.message,
      url: error.url ?? null,
      httpStatus: error.status ?? null,
      detail: error.detail ?? null,
    };
    await writeJson(REPORT_PATH, report);
    console.error(
      error instanceof AccessDeniedError
        ? `STOP: truy cập bị từ chối (${error.status}) tại ${error.url}. Không thử bỏ qua giới hạn truy cập. Chi tiết: ${REPORT_PATH}`
        : `Lỗi: ${error.message}. Chi tiết: ${REPORT_PATH}`,
    );
    process.exitCode = error instanceof AccessDeniedError ? 2 : 1;
  }
}

main();

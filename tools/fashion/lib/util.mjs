import crypto from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';

export function sha256(data) {
  return crypto.createHash('sha256').update(data).digest('hex');
}

export function sha256File(filePath) {
  const buffer = fs.readFileSync(filePath);
  return sha256(buffer);
}

export function canonicalize(value) {
  if (Array.isArray(value)) {
    return value.map(canonicalize);
  }
  if (value && typeof value === 'object') {
    const sorted = {};
    for (const key of Object.keys(value).sort()) {
      sorted[key] = canonicalize(value[key]);
    }
    return sorted;
  }
  return value;
}

export function canonicalJson(value) {
  return JSON.stringify(canonicalize(value));
}

export function stableHash(value) {
  return sha256(canonicalJson(value));
}

export async function ensureDir(dir) {
  await fsp.mkdir(dir, { recursive: true });
}

export async function writeFileAtomic(filePath, data) {
  await ensureDir(path.dirname(filePath));
  const tmpPath = `${filePath}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
  await fsp.writeFile(tmpPath, data);
  await fsp.rename(tmpPath, filePath);
}

export async function writeJsonAtomic(filePath, value) {
  await writeFileAtomic(filePath, `${JSON.stringify(value, null, 2)}\n`);
}

export async function readJson(filePath, label = 'JSON') {
  let text;
  try {
    text = await fsp.readFile(filePath, 'utf8');
  } catch (error) {
    throw new Error(`Không đọc được ${label} tại ${filePath}: ${error.message}`);
  }
  try {
    return JSON.parse(text);
  } catch (error) {
    throw new Error(`${label} không phải JSON hợp lệ tại ${filePath}: ${error.message}`);
  }
}

export function toPosixRelative(root, target) {
  return path.relative(root, target).split(path.sep).join('/');
}

export function isPathInside(root, candidate) {
  const relative = path.relative(root, candidate);
  return relative === '' || (!relative.startsWith('..') && !path.isAbsolute(relative));
}

export function assertSafeRelativePath(value) {
  if (typeof value !== 'string' || value.length === 0) {
    return 'đường dẫn rỗng';
  }
  if (value.length > 240) {
    return 'đường dẫn quá dài';
  }
  if (value.includes('\\')) {
    return 'không dùng dấu gạch chéo ngược';
  }
  if (value.startsWith('/') || /^[A-Za-z]:/.test(value)) {
    return 'phải là đường dẫn tương đối';
  }
  const segments = value.split('/');
  if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
    return 'không được chứa đoạn rỗng, "." hoặc ".."';
  }
  if (!/^[A-Za-z0-9._/-]+$/.test(value)) {
    return 'chứa ký tự không cho phép';
  }
  return null;
}

export function parseHex(hex) {
  if (typeof hex !== 'string' || !/^#[0-9A-Fa-f]{6}$/.test(hex)) {
    return null;
  }
  return {
    r: parseInt(hex.slice(1, 3), 16),
    g: parseInt(hex.slice(3, 5), 16),
    b: parseInt(hex.slice(5, 7), 16),
  };
}

export function normalizeHex(hex) {
  const rgb = parseHex(hex);
  if (!rgb) {
    throw new Error(`Mã màu HEX không hợp lệ: ${hex}`);
  }
  return `#${[rgb.r, rgb.g, rgb.b].map((part) => part.toString(16).padStart(2, '0')).join('').toUpperCase()}`;
}

export function rgbToHex({ r, g, b }) {
  const clamp = (n) => Math.max(0, Math.min(255, Math.round(n)));
  return `#${[r, g, b].map((part) => clamp(part).toString(16).padStart(2, '0')).join('').toUpperCase()}`;
}

export function mixHex(hexA, hexB, ratio) {
  const a = parseHex(hexA);
  const b = parseHex(hexB);
  if (!a || !b) {
    throw new Error(`Không pha được màu ${hexA} / ${hexB}`);
  }
  const t = Math.max(0, Math.min(1, ratio));
  return rgbToHex({
    r: a.r + (b.r - a.r) * t,
    g: a.g + (b.g - a.g) * t,
    b: a.b + (b.b - a.b) * t,
  });
}

export function lighten(hex, amount) {
  return mixHex(hex, '#FFFFFF', amount);
}

export function darken(hex, amount) {
  return mixHex(hex, '#000000', amount);
}

export function relativeLuminance(hex) {
  const rgb = parseHex(hex);
  if (!rgb) {
    return 0.5;
  }
  const channel = (value) => {
    const s = value / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(rgb.r) + 0.7152 * channel(rgb.g) + 0.0722 * channel(rgb.b);
}

export function isLightColor(hex) {
  return relativeLuminance(hex) > 0.55;
}

export function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

export function formatBytes(bytes) {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KiB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MiB`;
}

export function shortUrlForLog(rawUrl) {
  try {
    const parsed = new URL(rawUrl);
    return `${parsed.origin}${parsed.pathname}`;
  } catch {
    return '[url không hợp lệ]';
  }
}

export function escapeXml(value) {
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

export function round(value, digits = 2) {
  const factor = 10 ** digits;
  return Math.round(value * factor) / factor;
}

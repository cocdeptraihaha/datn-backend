#!/usr/bin/env node
/**
 * UTF-8 safe repair for the eight new NHỊP copy strings.
 * Source file contains only ASCII escape sequences; decoded values are written as real UTF-8 JSON.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const TOOL_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = path.resolve(TOOL_DIR, '..', '..');
const FILE_PATH = path.join(BACKEND_DIR, 'tools', 'fashion', 'nhip-home.json');

const VALUES = [
  '\u00c1o m\u1ec1m cho s\u00e1ng xu\u1ed1ng ph\u1ed1, v\u00e1y hoa cho chi\u1ec1u h\u1eb9n b\u1ea1n. Ch\u1ecdn m\u1ed9t b\u1ed9 theo c\u00e1ch b\u1ea1n th\u00edch.',
  'B\u1ed8 S\u01afU T\u1eacP',
  'Ch\u1ecdn theo danh m\u1ee5c',
  'V\u00e1y hoa l\u1ec7ch vai',
  'D\u00e1ng maxi m\u1ec1m r\u1ee7, h\u1ecda ti\u1ebft hoa n\u1ed5i b\u1eadt tr\u00ean n\u1ec1n satin.',
  'H\u1eb9n nhau b\u00ean bi\u1ec3n',
  'Kho\u00e1c nh\u1eb9 m\u1ed9t l\u1edbp \u0111an tho\u00e1ng b\u00ean ngo\u00e0i \u0111\u1ed3 b\u01a1i.',
  'V\u00e1y cho ng\u00e0y h\u1eb9n',
];

const EXPECTED_PATHS = [
  'content[0].props.description',
  'content[1].props.eyebrow',
  'content[1].props.title',
  'content[2].props.column1[0].props.title',
  'content[2].props.column1[0].props.description',
  'content[2].props.column2[0].props.title',
  'content[2].props.column2[0].props.description',
  'content[3].props.title',
];

function assert(condition, message) {
  if (!condition) throw new Error(`ENCODING FIX FAILED: ${message}`);
}
function asciiSafe(value) {
  return String(value).replace(/[^\x00-\x7F]/g, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`);
}

const originalText = fs.readFileSync(FILE_PATH, 'utf8');
assert(!originalText.startsWith('\uFEFF'), 'unexpected BOM before fix');
const data = JSON.parse(originalText);
const hits = [];
let index = 0;

function replaceInOrder(value, parent, key, pathLabel) {
  if (typeof value === 'string') {
    if (value.includes('?')) {
      assert(index < VALUES.length, `more than ${VALUES.length} question-mark strings at ${pathLabel}`);
      const oldValue = value;
      const newValue = VALUES[index];
      parent[key] = newValue;
      hits.push({ path: pathLabel, oldValue, newValue });
      index += 1;
    }
    return;
  }
  if (Array.isArray(value)) {
    for (let i = 0; i < value.length; i += 1) {
      replaceInOrder(value[i], value, i, `${pathLabel}[${i}]`);
    }
    return;
  }
  if (value && typeof value === 'object') {
    for (const childKey of Object.keys(value)) {
      replaceInOrder(value[childKey], value, childKey, pathLabel ? `${pathLabel}.${childKey}` : childKey);
    }
  }
}
replaceInOrder(data, null, null, '');
assert(index === VALUES.length, `expected ${VALUES.length} question-mark strings, found ${index}`);
assert(JSON.stringify(hits.map((h) => h.path)) === JSON.stringify(EXPECTED_PATHS), `unexpected paths: ${JSON.stringify(hits.map((h) => h.path))}`);

// Validate exact decoded equality by path, recursively zero ? and U+FFFD, and well-formed Unicode.
function getByPath(root, pathLabel) {
  const tokens = [];
  const re = /([A-Za-z_][A-Za-z0-9_]*)|\[(\d+)\]/g;
  let match;
  while ((match = re.exec(pathLabel)) !== null) tokens.push(match[1] !== undefined ? match[1] : Number(match[2]));
  let current = root;
  for (const token of tokens) current = current[token];
  return current;
}
for (let i = 0; i < EXPECTED_PATHS.length; i += 1) {
  assert(getByPath(data, EXPECTED_PATHS[i]) === VALUES[i], `decoded equality mismatch at ${EXPECTED_PATHS[i]}`);
}
let stringCount = 0;
function validateRecursive(value, pathLabel) {
  if (typeof value === 'string') {
    stringCount += 1;
    assert(!value.includes('?'), `literal ? remains at ${pathLabel}`);
    assert(!value.includes('\uFFFD'), `replacement char remains at ${pathLabel}`);
    assert(typeof value.isWellFormed !== 'function' || value.isWellFormed(), `malformed Unicode at ${pathLabel}`);
    return;
  }
  if (Array.isArray(value)) {
    value.forEach((item, i) => validateRecursive(item, `${pathLabel}[${i}]`));
    return;
  }
  if (value && typeof value === 'object') {
    for (const [key, child] of Object.entries(value)) {
      validateRecursive(child, pathLabel ? `${pathLabel}.${key}` : key);
    }
  }
}
validateRecursive(data, '');

const outputText = `${JSON.stringify(data, null, 2)}\n`;
assert(!outputText.includes('?'), 'literal ? remains in serialized JSON text');
assert(!outputText.includes('\uFFFD'), 'replacement char remains in serialized JSON text');
assert(outputText.isWellFormed(), 'serialized JSON is not well-formed UTF-16');
const tmpPath = `${FILE_PATH}.${process.pid}.tmp`;
fs.writeFileSync(tmpPath, outputText, 'utf8');
fs.renameSync(tmpPath, FILE_PATH);

const reread = JSON.parse(fs.readFileSync(FILE_PATH, 'utf8'));
for (let i = 0; i < EXPECTED_PATHS.length; i += 1) {
  assert(getByPath(reread, EXPECTED_PATHS[i]) === VALUES[i], `reread equality mismatch at ${EXPECTED_PATHS[i]}`);
}
console.log(JSON.stringify({
  ok: true,
  file: FILE_PATH,
  replaced: hits.length,
  expectedPaths: EXPECTED_PATHS,
  exactDecodedEquality: true,
  zeroQuestionMarksRecursive: true,
  zeroReplacementCharsRecursive: true,
  stringCount,
  serializedBytes: Buffer.byteLength(outputText, 'utf8'),
  valuesAsciiSafe: VALUES.map(asciiSafe),
}, null, 2));

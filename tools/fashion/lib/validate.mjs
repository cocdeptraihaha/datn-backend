import { BANNER_ROLES, CHILD_CATEGORIES, EXPECTED_TAXONOMY, PARENT_CATEGORIES, SHOP_SLUGS } from './constants.mjs';
import { normalizeHex, parseHex } from './util.mjs';

const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const SKU_RE = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;
const WEBP_REL_RE = /^(?!\/)(?!.*\\|.*(?:^|\/)\.\.(?:\/|$))[A-Za-z0-9._/-]+\.webp$/;

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

function checkExactKeys(object, requiredKeys, label, errors, { allowExtras = false } = {}) {
  if (!isPlainObject(object)) {
    errors.push(`${label} phải là object`);
    return false;
  }
  for (const key of requiredKeys) {
    if (!(key in object)) {
      errors.push(`${label} thiếu trường "${key}"`);
    }
  }
  if (!allowExtras) {
    for (const key of Object.keys(object)) {
      if (!requiredKeys.includes(key)) {
        errors.push(`${label} có trường thừa "${key}"`);
      }
    }
  }
  return true;
}

function checkWebpRelativePath(value, label, errors) {
  if (typeof value !== 'string' || value.length === 0) {
    errors.push(`${label} phải là đường dẫn ảnh không rỗng`);
    return;
  }
  if (value.includes('\\')) {
    errors.push(`${label} không được dùng dấu gạch chéo ngược: ${value}`);
    return;
  }
  if (value.startsWith('/') || /^[A-Za-z]:/.test(value)) {
    errors.push(`${label} phải là đường dẫn tương đối trong fashion-demo: ${value}`);
    return;
  }
  const segments = value.split('/');
  if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
    errors.push(`${label} chứa đoạn đường dẫn không hợp lệ: ${value}`);
    return;
  }
  if (!value.endsWith('.webp')) {
    errors.push(`${label} phải trỏ tới tệp .webp: ${value}`);
    return;
  }
  if (!WEBP_REL_RE.test(value)) {
    errors.push(`${label} chứa ký tự không hợp lệ: ${value}`);
  }
}

function checkSourceImageReference(value, label, errors) {
  if (typeof value !== 'string' || value.trim().length === 0) {
    errors.push(`${label} phải là đường dẫn hoặc URL ảnh không rỗng`);
    return;
  }
  if (value.includes('\\')) {
    errors.push(`${label} không được dùng dấu gạch chéo ngược`);
  }
}

function checkImagePath(value, label, errors, assetPathKind) {
  if (assetPathKind === 'webp') {
    checkWebpRelativePath(value, label, errors);
  } else {
    checkSourceImageReference(value, label, errors);
  }
}

export function validateCatalogContract(catalog, options = {}) {
  const {
    assetPathKind = 'webp',
    enforceTaxonomy = true,
    requireFullDemo = true,
    allowItemExtras = false,
    allowTopLevelExtras = false,
    requireSingleSizeColor = false,
    label = 'catalog',
  } = options;
  const errors = [];

  if (!isPlainObject(catalog)) {
    return [`${label} phải là object JSON`];
  }

  const requiredTop = ['categories', 'products', 'banners'];
  for (const key of requiredTop) {
    if (!(key in catalog)) errors.push(`${label} thiếu trường "${key}"`);
  }
  if (!allowTopLevelExtras) {
    for (const key of Object.keys(catalog)) {
      if (!requiredTop.includes(key)) errors.push(`${label} có trường thừa "${key}"`);
    }
  }

  const categories = Array.isArray(catalog.categories) ? catalog.categories : [];
  if (!Array.isArray(catalog.categories)) errors.push(`${label}.categories phải là mảng`);

  const categoryBySlug = new Map();
  categories.forEach((category, index) => {
    const itemLabel = `${label}.categories[${index}]`;
    if (!checkExactKeys(category, ['slug', 'name', 'parent', 'image'], itemLabel, errors, { allowExtras: allowItemExtras })) {
      return;
    }
    const slug = category.slug;
    if (typeof slug !== 'string' || !SLUG_RE.test(slug)) {
      errors.push(`${itemLabel}.slug không hợp lệ: ${String(slug)}`);
    } else if (categoryBySlug.has(slug)) {
      errors.push(`${itemLabel}.slug bị trùng: ${slug}`);
    } else {
      categoryBySlug.set(slug, category);
    }
    if (typeof category.name !== 'string' || category.name.trim().length === 0) {
      errors.push(`${itemLabel}.name phải là chuỗi không rỗng`);
    }
    if (category.parent !== null && (typeof category.parent !== 'string' || category.parent.length === 0)) {
      errors.push(`${itemLabel}.parent phải là null hoặc slug danh mục cha`);
    }
    checkImagePath(category.image, `${itemLabel}.image`, errors, assetPathKind);
  });

  categories.forEach((category, index) => {
    if (category && typeof category.parent === 'string' && !categoryBySlug.has(category.parent)) {
      errors.push(`${label}.categories[${index}].parent trỏ tới danh mục không tồn tại: ${category.parent}`);
    }
    if (category && category.parent === category.slug) {
      errors.push(`${label}.categories[${index}] không thể là cha của chính nó`);
    }
  });

  if (enforceTaxonomy) {
    const expectedParents = new Map(PARENT_CATEGORIES.map((parent) => [parent.slug, parent.name]));
    const expectedChildren = new Map(CHILD_CATEGORIES.map((child) => [child.slug, child]));
    const actualParents = categories.filter((category) => category.parent === null);
    const actualChildren = categories.filter((category) => category.parent !== null);
    if (actualParents.length !== expectedParents.size) {
      errors.push(`${label}: cần ${expectedParents.size} danh mục cha, hiện có ${actualParents.length}`);
    }
    if (actualChildren.length !== expectedChildren.size) {
      errors.push(`${label}: cần ${expectedChildren.size} danh mục con, hiện có ${actualChildren.length}`);
    }
    for (const [slug, name] of expectedParents) {
      const actual = categoryBySlug.get(slug);
      if (!actual) {
        errors.push(`${label}: thiếu danh mục cha "${slug}"`);
      } else {
        if (actual.parent !== null) errors.push(`${label}: danh mục "${slug}" phải có parent = null`);
        if (actual.name !== name) errors.push(`${label}: tên danh mục "${slug}" phải là "${name}", hiện là "${actual.name}"`);
      }
    }
    for (const [slug, expected] of expectedChildren) {
      const actual = categoryBySlug.get(slug);
      if (!actual) {
        errors.push(`${label}: thiếu danh mục con "${slug}"`);
      } else {
        if (actual.parent !== expected.parent) {
          errors.push(`${label}: danh mục "${slug}" phải thuộc "${expected.parent}", hiện là "${actual.parent}"`);
        }
        if (actual.name !== expected.name) {
          errors.push(`${label}: tên danh mục "${slug}" phải là "${expected.name}", hiện là "${actual.name}"`);
        }
      }
    }
    for (const category of categories) {
      if (category.parent === null && !expectedParents.has(category.slug)) {
        errors.push(`${label}: danh mục cha ngoài danh mục chuẩn "${category.slug}"`);
      }
      if (category.parent !== null && !expectedChildren.has(category.slug)) {
        errors.push(`${label}: danh mục con ngoài danh mục chuẩn "${category.slug}"`);
      }
    }
  }

  const products = Array.isArray(catalog.products) ? catalog.products : [];
  if (!Array.isArray(catalog.products)) errors.push(`${label}.products phải là mảng`);

  const productSlugs = new Set();
  const productNames = new Set();
  const skuSet = new Set();
  const productsPerChild = new Map();
  const allColorImages = new Set();
  let sparseProducts = 0;
  let zeroStockVariants = 0;
  let multiColorProducts = 0;
  let numericSizeProducts = 0;
  let alphaSizeProducts = 0;
  let singleSizeColorProducts = 0;

  products.forEach((product, index) => {
    const itemLabel = `${label}.products[${index}]`;
    if (!checkExactKeys(
      product,
      ['slug', 'name', 'category', 'description', 'material', 'variants'],
      itemLabel,
      errors,
      { allowExtras: allowItemExtras },
    )) {
      return;
    }
    if (typeof product.slug !== 'string' || !SLUG_RE.test(product.slug)) {
      errors.push(`${itemLabel}.slug không hợp lệ: ${String(product.slug)}`);
    } else if (productSlugs.has(product.slug)) {
      errors.push(`${itemLabel}.slug bị trùng: ${product.slug}`);
    } else {
      productSlugs.add(product.slug);
    }
    if (typeof product.name !== 'string' || product.name.trim().length < 3) {
      errors.push(`${itemLabel}.name phải có nghĩa và dài tối thiểu 3 ký tự`);
    } else if (productNames.has(product.name)) {
      errors.push(`${itemLabel}.name bị trùng: ${product.name}`);
    } else {
      productNames.add(product.name);
    }
    if (typeof product.category !== 'string' || !categoryBySlug.has(product.category)) {
      errors.push(`${itemLabel}.category không tồn tại: ${String(product.category)}`);
    } else {
      if (categoryBySlug.get(product.category).parent === null) {
        errors.push(`${itemLabel}.category phải trỏ tới danh mục con: ${product.category}`);
      }
      productsPerChild.set(product.category, (productsPerChild.get(product.category) || 0) + 1);
    }
    if (typeof product.description !== 'string' || product.description.trim().length < 20) {
      errors.push(`${itemLabel}.description phải là mô tả tiếng Việt có nghĩa (tối thiểu 20 ký tự)`);
    }
    if (typeof product.material !== 'string' || product.material.trim().length < 5) {
      errors.push(`${itemLabel}.material phải có thông tin chất liệu (tối thiểu 5 ký tự)`);
    }
    if (!Array.isArray(product.variants) || product.variants.length === 0) {
      errors.push(`${itemLabel}.variants phải là mảng không rỗng`);
      return;
    }

    const colors = new Set();
    const sizes = new Set();
    const combos = new Set();
    const colorImages = new Map();
    const productSkus = new Set();

    product.variants.forEach((variant, vIndex) => {
      const vLabel = `${itemLabel}.variants[${vIndex}]`;
      if (!checkExactKeys(
        variant,
        ['sku', 'color', 'hex', 'size', 'price', 'stock', 'image'],
        vLabel,
        errors,
        { allowExtras: allowItemExtras },
      )) {
        return;
      }
      if (typeof variant.sku !== 'string' || !SKU_RE.test(variant.sku)) {
        errors.push(`${vLabel}.sku không hợp lệ: ${String(variant.sku)}`);
      } else if (productSkus.has(variant.sku) || skuSet.has(variant.sku)) {
        errors.push(`${vLabel}.sku bị trùng: ${variant.sku}`);
      } else {
        productSkus.add(variant.sku);
        skuSet.add(variant.sku);
      }
      if (typeof variant.color !== 'string' || variant.color.trim().length === 0) {
        errors.push(`${vLabel}.color phải là chuỗi không rỗng`);
      } else {
        colors.add(variant.color);
      }
      if (typeof variant.hex !== 'string' || !parseHex(variant.hex) || normalizeHex(variant.hex) !== variant.hex) {
        errors.push(`${vLabel}.hex phải là mã màu HEX hợp lệ dạng #RRGGBB viết hoa: ${String(variant.hex)}`);
      }
      if (typeof variant.size !== 'string' || variant.size.trim().length === 0) {
        errors.push(`${vLabel}.size phải là chuỗi không rỗng`);
      } else {
        sizes.add(variant.size);
      }
      if (!Number.isInteger(variant.price) || variant.price <= 0) {
        errors.push(`${vLabel}.price phải là số nguyên dương VND`);
      }
      if (!Number.isInteger(variant.stock) || variant.stock < 0) {
        errors.push(`${vLabel}.stock phải là số nguyên không âm`);
      }
      if (variant.stock === 0) zeroStockVariants += 1;
      checkImagePath(variant.image, `${vLabel}.image`, errors, assetPathKind);

      const comboKey = `${variant.color}__${variant.size}`;
      if (combos.has(comboKey)) {
        errors.push(`${vLabel} trùng tổ hợp màu + size: ${variant.color} / ${variant.size}`);
      }
      combos.add(comboKey);

      if (typeof variant.color === 'string' && typeof variant.image === 'string') {
        if (colorImages.has(variant.color) && colorImages.get(variant.color) !== variant.image) {
          errors.push(`${itemLabel}: các size của màu "${variant.color}" phải dùng chung một ảnh`);
        } else {
          colorImages.set(variant.color, variant.image);
        }
      }
    });

    if (colors.size < 3) {
      errors.push(`${itemLabel}: cần tối thiểu 3 màu, hiện có ${colors.size}`);
    }
    if (sizes.size < 5) {
      errors.push(`${itemLabel}: cần tối thiểu 5 size, hiện có ${sizes.size}`);
    }
    const imagePaths = [...colorImages.values()];
    if (new Set(imagePaths).size !== imagePaths.length) {
      errors.push(`${itemLabel}: các màu khác nhau phải có ảnh riêng`);
    }
    for (const imagePath of imagePaths) {
      if (allColorImages.has(imagePath)) {
        errors.push(`${itemLabel}: ảnh màu "${imagePath}" bị dùng ở sản phẩm khác`);
      }
      allColorImages.add(imagePath);
    }
    if (product.variants.length < colors.size * sizes.size) sparseProducts += 1;
    if (colors.size >= 4) multiColorProducts += 1;
    if ([...sizes].some((size) => /^\d+$/.test(size))) numericSizeProducts += 1;
    if ([...sizes].some((size) => /^[A-Z]+$/.test(size))) alphaSizeProducts += 1;
    if ([...colorImages.keys()].some((color) => {
      let count = 0;
      for (const variant of product.variants) {
        if (variant.color === color) count += 1;
      }
      return count === 1;
    })) singleSizeColorProducts += 1;
  });

  if (requireFullDemo && products.length !== 75) {
    errors.push(`${label}: cần đúng 75 sản phẩm phân biệt, hiện có ${products.length}`);
  }
  if (requireFullDemo && enforceTaxonomy) {
    for (const child of CHILD_CATEGORIES) {
      const count = productsPerChild.get(child.slug) || 0;
      if (count !== 5) {
        errors.push(`${label}: danh mục "${child.slug}" cần đúng 5 sản phẩm, hiện có ${count}`);
      }
    }
  }
  const parentSlugs = new Set(EXPECTED_TAXONOMY.map((group) => group.slug));
  for (const slug of productsPerChild.keys()) {
    const category = categoryBySlug.get(slug);
    if (category && !parentSlugs.has(category.parent)) {
      errors.push(`${label}: sản phẩm nằm trong danh mục cha không chuẩn: ${slug}`);
    }
  }
  if (products.length > 0) {
    if (sparseProducts === 0) {
      errors.push(`${label}: cần ít nhất một sản phẩm có tổ hợp biến thể khuyết (sparse variants)`);
    }
    if (zeroStockVariants === 0) {
      errors.push(`${label}: cần ít nhất một SKU tồn kho bằng 0`);
    }
    if (requireSingleSizeColor && singleSizeColorProducts === 0) {
      errors.push(`${label}: cần ít nhất một màu chỉ còn một size`);
    }
  }

  const banners = catalog.banners;
  if (!isPlainObject(banners)) {
    errors.push(`${label}.banners phải là object`);
  } else {
    const bannerKeys = Object.keys(banners);
    if (bannerKeys.length !== SHOP_SLUGS.length || !SHOP_SLUGS.every((shop) => bannerKeys.includes(shop))) {
      errors.push(`${label}.banners phải có đúng hai shop ${SHOP_SLUGS.join(', ')}`);
    }
    for (const shop of SHOP_SLUGS) {
      const list = banners[shop];
      if (!Array.isArray(list) || list.length !== 6) {
        errors.push(`${label}.banners["${shop}"] phải là mảng đúng 6 đường dẫn ảnh`);
        continue;
      }
      if (new Set(list).size !== list.length) {
        errors.push(`${label}.banners["${shop}"] có đường dẫn ảnh trùng nhau`);
      }
      list.forEach((bannerPath, index) => {
        const role = BANNER_ROLES[index] || `banner${index}`;
        checkImagePath(bannerPath, `${label}.banners["${shop}"][${index}] (${role})`, errors, assetPathKind);
      });
    }
  }

  return errors;
}

export function normalizeSourceMeta(raw, { origin = 'source' } = {}) {
  if (!isPlainObject(raw)) {
    throw new Error(`${origin}: siêu dữ liệu nguồn phải là object JSON`);
  }
  if (raw.authorized !== true) {
    throw new Error(`${origin}: nguồn phải khai báo "authorized": true và có quyền sử dụng rõ ràng`);
  }
  const requireString = (key) => {
    if (typeof raw[key] !== 'string' || raw[key].trim().length === 0) {
      throw new Error(`${origin}: thiếu trường bắt buộc "${key}"`);
    }
    return raw[key].trim();
  };
  const meta = {
    name: requireString('name'),
    license: requireString('license'),
    usageScope: requireString('usageScope'),
    displayScope: requireString('displayScope'),
    authorized: true,
  };
  for (const optional of ['authorizedBy', 'authorizationNote', 'retrievedAt']) {
    if (typeof raw[optional] === 'string' && raw[optional].trim().length > 0) {
      meta[optional] = raw[optional].trim();
    }
  }
  if (typeof raw.url === 'string' && raw.url.trim().length > 0) {
    meta.sourceUrl = sanitizeSourceUrl(raw.url.trim());
  }
  return meta;
}

export function sanitizeSourceUrl(rawUrl) {
  try {
    const parsed = new URL(rawUrl);
    if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
      return undefined;
    }
    return `${parsed.protocol}//${parsed.hostname}${parsed.port ? `:${parsed.port}` : ''}${parsed.pathname}`;
  } catch {
    return undefined;
  }
}

export function isDeniedSourceHost(hostname) {
  return /uniqlo/i.test(String(hostname || ''));
}

export function assertUrlAllowed(rawUrl, { allowedHosts, context = 'URL' }) {
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    throw new Error(`${context} không phải URL hợp lệ`);
  }
  if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
    throw new Error(`${context} chỉ hỗ trợ http/https`);
  }
  const host = parsed.hostname.toLowerCase();
  if (isDeniedSourceHost(host)) {
    throw new Error(
      `${context}: không chấp nhận nguồn UNIQLO. Công cụ không thu thập danh sách hay ảnh từ UNIQLO; hãy dùng nguồn JSON/CSV được cấp phép.`,
    );
  }
  const isLoopback = host === 'localhost' || host === '127.0.0.1' || host === '::1' || host === '[::1]';
  if (parsed.protocol === 'http:' && !isLoopback) {
    throw new Error(`${context}: chỉ dùng HTTPS cho miền từ xa (HTTP chỉ cho kiểm thử loopback)`);
  }
  if (!allowedHosts || !allowedHosts.has(host)) {
    throw new Error(
      `${context}: miền "${host}" chưa được duyệt. Thêm --allow-host ${host} sau khi xác nhận quyền tải ảnh.`,
    );
  }
  return {
    url: parsed.href,
    hostname: host,
    protocol: parsed.protocol.replace(':', ''),
    sanitized: `${parsed.protocol}//${parsed.hostname}${parsed.port ? `:${parsed.port}` : ''}${parsed.pathname}`,
  };
}

export function normalizeAllowedHosts(hosts) {
  return new Set(
    hosts
      .map((host) => String(host).trim().toLowerCase())
      .filter((host) => host.length > 0),
  );
}

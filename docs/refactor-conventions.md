# Quy ước response — envelope `{data, meta}`

Áp dụng cho toàn bộ API của backend (Laravel 13, đa tenant).

## Bốn dạng response

```
A. LIST / PAGINATED
   { "data": [ ...items... ],
     "meta": { "current_page":1, "last_page":3, "per_page":12, "total":30,
               "first_page_url":..., "links":[...],
               "<extras của endpoint>": ... } }

B. ENTITY
   { "message": "...",          // chỉ khi bản gốc có
     "data": { ...entity... },
     "meta": { ... }            // optional, chỉ khi có extras
   }

C. SINGLETON / payload dựng tay
   { "data": { ...payload... } }

D. PROTOCOL — GIỮ PHẲNG, không bọc
   webhook, VNPay callback, 409 version-conflict, `otp/verify`
```

Root ngoài `data`/`meta` chỉ còn **field giao thức**: `message`, `code`.

`meta` **chỉ xuất hiện** khi có pagination hoặc extras — không emit `"meta": {}`.
`204 No Content` giữ body rỗng.

## Helper

`App\Http\Responses\ApiResponse`:

| Method | Dùng khi |
|---|---|
| `item($payload)` | Dạng C |
| `entity($payload, $message = null, $meta = [], $status = 200)` | Dạng B |
| `collection($items, $meta = [])` | Dạng A không phân trang |
| `paginated($paginator, $meta = [])` | Dạng A có phân trang |
| `paginatedArray($array, $meta = [])` | Dạng A từ một mảng phân trang đã cache |

`paginated()` giữ **nguyên mọi field paginator của Laravel trong `meta`**
(`current_page`, `last_page`, `per_page`, `total`, `links`, ...) nên frontend
`adminPageInfo()` đọc thẳng được.

## Luật viết Resource

1. **Không cast lại** giá trị đã có cast: `decimal:2` → string, `array` → array, `bool` → bool.
   Đừng `(float)`/`(int)` hoá giá trị đã cast.
2. Trả Carbon trực tiếp; đừng tự `->toIso8601String()` (khác format model mặc định).
3. Quan hệ **nullable nhưng hiện có key `null`** → `whenLoaded('x', fn () => $this->x ? Resource::make($this->x) : null)`.
   Không dùng `whenLoaded('x')` trần (sẽ mất key).
4. Quan hệ **luôn có** → `Resource::collection($this->whenLoaded('x'))` và eager-load tại call site.
5. Key "lạ" của model (`$appends`, `withExists`, `withCount`, `withSum`) phải khai báo lại trong Resource.
6. **Không** dùng `JsonResource::withoutWrapping()` — envelope dựng tường minh qua `ApiResponse`.
7. **Không** truyền `Resource::collection(...)` (AnonymousResourceCollection) vào `ApiResponse::collection()`
   — nó tự render thành `{data: [...]}` và sẽ bị lồng hai lần. Dùng `->resolve()`.
8. Resource cố tình trả key "xấu" phải có comment giải thích.

## Endpoint có cache

Cấu hình cache (`config/cache.php` → `serializable_classes`) là **allowlist 3 class**
(`Tenant`, `Domain`, `Collection`), nên value cache **phải là plain array**:

```php
$payload = Cache::remember($key, $ttl, fn () =>
    Product::query()->with([...])->paginate(...)
        ->through(fn (Product $p) => ProductResource::make($p)->resolve())
        ->toArray()
);

return ApiResponse::paginatedArray($payload, ['tenant' => tenant('id')]);
```

## Endpoint giữ phẳng (dạng D)

| Endpoint | Lý do |
|---|---|
| `POST /api/webhooks/sepay-bank-hub` | `assertExactJson(['success' => true])`; thêm 1 key là vỡ |
| `POST|GET /api/checkout/vnpay-callback` | FE đọc `success`/`message`/`order` ở root |
| `PUT .../draft`, `POST .../publish` khi 409 | FE đọc `current_version` ở root để reload |
| `POST /api/customer/otp/verify` | FE lưu nguyên payload làm phiên, đọc `token`/`account`/`customer` |

## Status code bất biến

Không đổi status code khi refactor, kể cả những chỗ "trông sai":

- `POST /api/admin/locations` trả **200** (không phải 201).
- `DELETE /api/admin/discounts/{id}` trả **204** với body `null`.
- `POST /api/auth/stores` thiếu gói cước trả **402** kèm `code: subscription_required`.
- Các guard inline trả **404/422/403** khác nhau (staff destroy, bank hub, app install)
  — giữ `abort()` trong controller, **không** đưa vào `FormRequest::authorize()`
  (authorize trả false → 403, làm mất mã gốc).

## FormRequest

- `authorize()` **luôn `true`** — quyền do route middleware lo
  (`tenant.permission:*`, `tenant.role:*`, `superadmin`, `host.scope:*`).
- Rules copy **nguyên văn** từ bản gốc, kể cả các bất nhất cố hữu
  (vd `store` dùng `distinct`, `storeVariant` dùng `unique`).
- Route param trong `rules()` dùng **tên trên route**, không dùng tên biến method.
  Nhiều controller có `{id}` nhưng chữ ký là `int $productId`.
- Không thêm `prepareForValidation()` khi refactor (đổi hành vi case-sensitivity).

## Ghi chú về đa tenant

- Tenant model **không** override `getConnectionName()`; model central **phải** override.
- Migration tenant nằm ở `database/migrations/tenant/`, central ở `database/migrations/`.
- Cache key phải mang `tenant('id')` (không dùng `Cache::tags()` — store `file` không hỗ trợ).
- `ilike` là PostgreSQL-only; test chạy SQLite nên các nhánh search **không được test**.

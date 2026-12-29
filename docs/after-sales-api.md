# After-sales API contract (approved 2026-12-23)

Scope: one customer entry point for exchange, return + refund, and refund without return; merchant review, receive/inspect/restock, replacement shipment, owner-only refund transfer confirmation, history, private evidence, notifications, and reporting. No QR, no payout API, no carrier integration.

All money is integer VND (`*_dong`). Refund confirmation records an owner-attested manual transfer; the order financial status is derived from cumulative confirmed vouchers (partial = `partially_refunded`, full = `refunded` against the recorded paid amount), not a direct status edit. All timestamps are ISO-8601. Tenant boundary is the request host/schema; customer endpoints additionally require the caller's `Customer` to own the order (`order.customer_id`). Errors:

- validation: HTTP 422 `{ "message": "...", "errors": { "field": ["..."] } }`
- business: HTTP 422/409/403 `{ "message": "...", "code": "...", "details"?: {...} }`
- permission middleware: HTTP 403 `{ "message": "...", "required_permissions": ["..."] }`
- not found / foreign order or foreign customer request: HTTP 404
- unauthenticated / invalid token: HTTP 401 / 403 (existing middleware behavior)

## Enums

Types: `exchange` (Đổi hàng), `return_refund` (Trả hàng và hoàn tiền), `refund_only` (Hoàn tiền không cần trả hàng).

Statuses: `pending` (Chờ duyệt), `waiting_customer_ship` (Chờ khách gửi hàng), `shipping_back` (Đang trả hàng), `waiting_inspection` (Chờ kiểm hàng), `waiting_refund` (Chờ hoàn tiền), `transferring` (Đang chuyển tiền), `waiting_replacement_ship` (Chờ gửi hàng thay thế), `replacement_shipping` (Đang giao hàng thay thế), `completed` (Đã hoàn tất), `rejected` (Đã từ chối), `cancelled` (Đã hủy).

Reason codes (must match the request type):
- `exchange`: `size_mismatch`, `wrong_item`, `defective`, `other`
- `return_refund`: `defective`, `wrong_item`, `not_as_described`, `other`
- `refund_only`: `missing_item`, `defective`, `not_as_described`, `other`
`reason_note` is required when `reason_code=other`.

Amount modes: `computed` or `custom` (refund types only).

## Eligibility, quantities and amounts

Eligible quantity for an order line = `purchased quantity − consumed quantity`, where consumed quantity includes:
- legacy `order_returns` quantities (full legacy return consumes all lines; partial consumes its lines);
- active/processed after-sales requests (every status except `rejected` and `cancelled`);
- pending legacy `order_service_requests` of `type=return`.

The order is eligible only when `financial_status` is `paid` or `partially_refunded` and paid evidence > 0:
- delivered mode: `status != cancelled`, `fulfillment_status=delivered`, `delivered_at` present, now ≤ `delivered_at + 7 days`; allowed types `exchange`, `return_refund`, `refund_only`.
- cancelled_refund mode: paid and `status=cancelled` only when cancelled **before delivery**: `fulfillment_status=unfulfilled` and `delivered_at=null`; allowed type `refund_only` only, no 7-day window, no returned goods. Paid cancellations that were previously delivered/returned (or have non-null `delivered_at`, or are past `unfulfilled`) are rejected: eligibility returns `eligible=false`, `mode=none`, blocker `cancelled_after_delivery`, and create returns HTTP 422 `code=cancelled_after_delivery`.

Paid value per line (`line net paid dong`) = the stored positive net value capped by recorded gross minus discounts. A recorded discounted zero-net row is non-refundable; old rows lacking both net and discount snapshots use their persisted gross total, never catalogue/unit price. A fully discounted row has actual paid value 0 and cannot use another row’s payment to fund its refund.
- For requested quantity `q` on a line purchased `Q`: `line_paid_dong = floor(line_net_paid_dong × q / Q)`.
- `selected_paid_total_dong = Σ line_paid_dong` for the request's selected lines.
- `computed` refund amount = `min(selected_paid_total_dong, refundable_dong)`.
- `custom` amount must be > 0, ≤ `selected_paid_total_dong`, and ≤ `refundable_dong`.

`refundable_dong = paid_dong − confirmed refunds − refund holds`, where:
- `paid_dong`: COD remitted amount, else COD collected amount, else Bank Hub paid `amount_vnd`, else order `grand_total`;
- refund holds include all `order_refunds` with status `pending|approved|confirmed`, active after-sales refund requests not yet linked to `order_refunds` (their `requested_amount_dong`/`approved_amount_dong`), and pending legacy refund service requests (`order_service_requests.type=refund,status=pending`);
- `order_refunds.status=rejected` and `cancelled`/`rejected` after-sales requests release holds.

Accounting is revalidated with row locks at create, owner decision, inspection, refund start, and refund confirm. Confirming a new refund updates the order's `financial_status` to `refunded` when total confirmed refunds (including legacy) ≥ `paid_dong`, otherwise `partially_refunded`. Order `status`/`fulfillment_status` and delivery history are never changed by after-sales.

## Permissions

Permissions used: `returns.view`, `returns.process`, `returns.restock` (added to staff allowlist and the `orders` staff group; owner/admin have `*`).

- Customer: authenticated tenant customer who owns the order; any other order/request returns 404. Customer can create, view own requests/evidence, cancel own request in `pending|waiting_customer_ship`, edit bank account of own refund request while status ∈ `pending|waiting_customer_ship|shipping_back|waiting_inspection|waiting_refund`, update return shipment while `waiting_customer_ship`, respond to conversion proposals, and access own request evidence.
- Merchant read: `returns.view` for list/detail/report and request evidence (images/video).
- Merchant process: `returns.process` for exchange decision, reject/accept exchange, `mark-received`, `inspect`, `ship replacement`, `confirm replacement delivered`.
- `returns.restock` additionally required when `inspect` sets `restock=true` on any line.
- Owner-only (`role=owner`; `admin` is NOT owner): accept/reject `return_refund`/`refund_only`, propose conversion, adjust refund amount, start refund, confirm refund, report refund failure, reconcile refund, upload/view refund transfer receipts.
- Staff/admin see masked bank account and no refund receipt/reference/proof. Owning customer and owner see full bank account.

## Shared resource (`AfterSaleRequest`)

Returned as `data` for create/show/actions and as list items in paginated responses. Exact keys:

```
{
  id: int, request_number: "YC-00001", order_id: int, order_number: string,
  customer_id: int|null, customer_name: string, customer_email: string|null, customer_phone: string|null,
  type: enum, status: enum, reason_code: string, reason_note: string|null,
  amount_mode: "computed"|"custom"|null,
  requested_amount_dong: int|null, approved_amount_dong: int|null,
  selected_paid_total_dong: int,
  bank_account: null | {
    bank_name: string,
    account_number: string|null,      // null for staff/admin; full for owning customer and owner
    account_holder: string|null,      // null for staff/admin; full for owning customer and owner
    masked_account_number: string     // e.g. "****6789"; never null when bank exists
  },
  items: [{
    id: int, order_item_id: int, variant_id: int|null,
    product_name: string, variant_title: string|null, sku: string,
    quantity: int, line_paid_dong: int,
    replacement_variant_id: int|null,
    replacement: null | { id: int, sku: string, title: string|null, price_dong: int, options_summary: object|null },
    received_quantity: int|null, restock: bool, restocked_quantity: int|null
  }],
  evidence: [{
    id: int, kind: "image"|"video"|"refund_receipt", mime_type: string, size_bytes: int,
    original_name: string|null, url: string|null, created_at: string
  }], // refund_receipt items are omitted for staff/admin
  shipping_address: object|null,        // replacement delivery address for exchange
  return_address: null | { name: string, address: string, store_name: string },
  return_carrier: string|null, return_tracking_number: string|null,
  replacement_carrier: string|null, replacement_tracking_number: string|null,
  inspection_note: string|null, inspected_at: string|null,
  decision_note: string|null, decided_at: string|null, rejection_reason: string|null,
  refund: null | {
    id: int, status: "approved"|"confirmed"|"rejected"|"pending",
    amount_dong: int, is_sandbox: bool,
    reference: string|null, proof_note: string|null,      // owner/owning customer only; null for staff
    confirmed_at: string|null,
    can_resend_recipient_link: bool // only owner when awaiting recipient details
  },
  exchange_order: null | {
    id: int, exchange_number: "DX-00001", status: "shipped"|"delivered",
    carrier: string|null, tracking_number: string|null,
    shipping_address: object, items: array, shipped_at: string|null, delivered_at: string|null
  },
  conversion_max_refund_dong: int|null, // owner-only available cap for a new conversion proposal
  conversion: null | {
    status: "pending"|"accepted"|"rejected", proposed_amount_dong: int,
    note: string|null, proposed_at: string|null, responded_at: string|null
  },
  reconciliation_required: bool, reconciliation_note: string|null,
  transfer_instructions: null | {  // only owner and status waiting_refund|transferring with bank data
    bank_name: string, account_number: string, account_holder: string,
    amount_dong: int, transfer_content: "HOANTIEN YC00001"
  },
  allowed_actions: string[],
  history: [{
    id: int, event_type: string, actor_type: "customer"|"customer_email_link"|"user"|"system", actor_id: int|null,
    from_status: string|null, to_status: string|null, note: string|null, meta: object|null, created_at: string
  }],
  created_at: string, updated_at: string, completed_at: string|null, cancelled_at: string|null
}
```

`allowed_actions` codes:
- customer: `cancel`, `update_bank_account`, `update_return_shipment`, `respond_conversion`
- merchant: `accept`, `reject`, `mark_received`, `inspect`, `propose_conversion`, `ship_replacement`, `confirm_replacement_delivered`, `adjust_refund_amount`, `start_refund`, `confirm_refund`, `report_refund_failure`, `reconcile_refund`
Only actions permitted for the caller and legal for the current status are advertised.

## Guest refund recipient form (tenant host)

A paid VietQR cancellation or approved after-sale refund that lacks recipient details may send a link to the buyer. A return must pass inspection first; an exchange converted into a refund must be accepted by the buyer. For linked orders, the recipient is the account email; for guest orders, it is the email recorded at checkout. An owner cannot supply a different destination.

The email URL is `https://<registered-store>/refund/recipient#token=<secret>`. The fragment is removed in the browser and sent only in JSON. Opening the email does not consume it. These endpoints do not accept an order number, tenant ID, new email, amount or payout instruction as authority:

- `POST /api/refund-recipient-links/inspect`, body `{token}`. Returns only `data.store_name`, `data.order_number`, `data.amount_dong`.
- `POST /api/refund-recipient-links/submit`, body `{token, bank_name, bank_account_number, bank_account_holder, confirmed: true}`. Records the details once. Does **not** approve a refund, send money or mark it paid.
- A missing, wrong-shop, expired, rotated or consumed token yields HTTP 404. The lifetime is 24 hours; bank input errors return 422. The owner may request a replacement at `POST /api/admin/refunds/{id}/recipient-link` (202 on queueing, not proof of delivery).
- Old emails pointing to the authenticated account continue to work. The anonymous form does not grant access to order history or other refunds. No bank or login OTP should be entered anywhere in the refund flow.

Deployment: run the tenant migration on existing shop databases via the normal backend deployment; publish the matching storefront route and configure a direct mail transport such as SMTP (never log or log-failover for bearer links) and confirm the queue worker is consuming mail before demoing. Use a test mailbox/recipient and verify that the link opens on the expected store hostname. Never publish the whole link or actual bank details in test evidence.

## Customer endpoints (tenant host, `/api/customer`, `auth:sanctum` + `customer.auth`)

### GET `/api/customer/orders/{orderNumber}/after-sales/eligibility`
404 if order is not the customer's. Response `data`:
```
{
  order: { id, order_number, status, financial_status, fulfillment_status, delivered_at,
           paid_dong, refunded_dong, held_refund_dong, refundable_dong },
  eligible: bool,
  mode: "delivered"|"cancelled_refund"|"none",
  eligible_types: ["exchange","return_refund","refund_only"] | ["refund_only"] | [],
  eligible_until: string|null,
  blockers: string[], // e.g. order_not_paid, order_not_delivered, order_cancelled, cancelled_after_delivery, delivery_time_missing, return_window_expired, no_eligible_items, no_refundable_amount
  items: [{
    order_item_id, variant_id, product_id, product_name, variant_title, sku,
    purchased_quantity, in_progress_quantity, processed_quantity, eligible_quantity,
    line_paid_dong, line_refund_cap_dong, // cap = floor(line_net × eligible_quantity / purchased_quantity)
    replacement_variants: [{ id, sku, title, price_dong, available_quantity, options_summary }]
  }], // replacement_variants only for exchange candidates: same product, same unit price (order item price), active, available > 0
  reason_codes: { exchange: [...], return_refund: [...], refund_only: [...] }
}
```

### POST `/api/customer/orders/{orderNumber}/after-sales`
Body (JSON, `Content-Type: application/json`; `evidence_ids` reference evidence uploaded first):
```
{
  type: "exchange"|"return_refund"|"refund_only",
  reason_code: string, reason_note?: string,
  items: [{ order_item_id: int, quantity: int, replacement_variant_id?: int }], // quantity ≥1; unique order_item_id; replacement_variant_id required for exchange
  amount_mode?: "computed"|"custom", custom_amount_dong?: int, // required for refund types; custom required when amount_mode=custom
  shipping_address?: { street: string, city: string, ward?: string, province_code?: int|null, ward_code?: int|null, name?: string, phone?: string }, // required for exchange
  bank_name?: string, bank_account_number?: string, bank_account_holder?: string, // optional for refund types: supply all three, or defer; account number digits 4-34
  evidence_ids?: int[], // max 5 image + 1 video, uploaded by this customer, unattached
  confirmed_responsibility: true, // required boolean true
  idempotency_key: uuid // required
}
```
201 `{message, data: AfterSaleRequest}`. Replaying same order+idempotency_key+same payload returns the same request (201); different payload → 409 `idempotency_key_conflict`.
Exchange validation: original item variant must exist; replacement variant same `product_id`, `is_active=true`, price equal to order item `price` (`replacement_price_mismatch`), available > 0 (`replacement_out_of_stock`). Stock is rechecked and held atomically on owner accept.
Errors: `order_not_delivered`, `order_not_paid`, `return_window_expired`, `cancelled_after_delivery`, `delivery_time_missing`, `type_not_eligible`, `no_eligible_items`, `invalid_reason`, `reason_note_required`, `invalid_after_sale_item`, `duplicate_item`, `quantity_exceeds_eligible` (details `{order_item_id, remaining}`), `invalid_replacement_variant`, `replacement_price_mismatch`, `replacement_out_of_stock`, `no_refundable_amount`, `refund_amount_exceeds_selected_value` (details `{max_selected_dong}`), `refund_exceeds_paid` (details `{available_dong}`), `invalid_evidence`, `evidence_limit_exceeded`, validation error for required fields/bank/address/confirmation/idempotency uuid.

### GET `/api/customer/after-sales`
Query: `status` (raw enum), `status_group` (`pending|waiting_receive|processing|completed|closed`), `order_number`, `page`, `per_page` (1-50, default 15). Paginated envelope; `meta` has `status_counts` (same group keys + `all`, plus raw counts) computed with non-status filters. Own requests only.

### GET `/api/customer/after-sales/{id}`
Own request only; 404 otherwise. `{data: AfterSaleRequest}`.

### PATCH `/api/customer/after-sales/{id}/bank-account`
Body `{ bank_name, bank_account_number, bank_account_holder, confirmed: true }`. Allowed only for refund types and status ∈ `pending|waiting_customer_ship|shipping_back|waiting_inspection|waiting_refund`. Encrypts at rest, writes history without bank values, notifies merchant. Errors: `invalid_after_sale_type`, `bank_edit_locked`, validation.

### POST `/api/customer/after-sales/{id}/cancel`
No body. Allowed status `pending|waiting_customer_ship`. Releases exchange inventory hold and marks linked approved refund voucher rejected; status `cancelled`, keeps history; notifies merchant. Error: `cancel_not_allowed`.

### PATCH `/api/customer/after-sales/{id}/return-shipment`
Body `{ carrier: string, tracking_number: string }` (trimmed, required, max 100/120). Allowed for `exchange|return_refund` in status `waiting_customer_ship`; transitions to `shipping_back`, notifies merchant. Errors: `shipment_not_allowed`, `invalid_after_sale_type`, validation.

### POST `/api/customer/after-sales/{id}/conversion/respond`
Body `{ accept: bool }`. Only when exchange in `waiting_replacement_ship` with `conversion.status=pending`. Reject records refusal (request stays exchange); accept converts to `return_refund`, releases replacement hold, status `waiting_refund`, creates approved refund voucher for the agreed amount after rechecking caps, notifies merchant or requests missing bank details by email. The agreed amount is then locked. Errors: `no_pending_conversion`, `refund_exceeds_paid`, `refund_amount_exceeds_selected_value`.

### POST `/api/customer/after-sales/evidence`
Multipart `file` (single file). Images: jpeg/png/webp/gif, ≤ 5 MB each, max 5 per request; videos: mp4/webm/mov, ≤ 30 MB each, max 1 per request. 201 `{data:{id, kind:"image"|"video", mime_type, size_bytes, original_name, created_at}}`. Errors: validation, `evidence_type_not_allowed`, `evidence_too_large`.

### GET `/api/customer/after-sales/evidence/{id}`
Binary private file stream with `Content-Type`, `Content-Disposition: inline`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`. Allowed for the uploading customer, or customer owning the request the evidence is attached to (including `refund_receipt`). Unrelated evidence → 404. No public URL; frontend fetches with `Authorization: Bearer`.

## Merchant endpoints (admin host, `/api/admin`, merchant auth + tenancy)

Status groups: `pending=[pending]`, `waiting_receive=[waiting_customer_ship,shipping_back,waiting_inspection]`, `processing=[waiting_refund,transferring,waiting_replacement_ship,replacement_shipping]`, `completed=[completed]`, `closed=[rejected,cancelled]`.

### GET `/api/admin/after-sales` — `returns.view`
Query: `status` raw, `status_group`, `type`, `search` (order_number, request_number, customer_name), `order_id`, `page`, `per_page` (1-100, default 15). Paginated `{data: [AfterSaleRequest], meta: {..., status_counts:{all,pending,waiting_receive,processing,completed,closed,<raw>}, type_counts?}}`; `status_counts` computed with search/type/order_id filters.

### GET `/api/admin/after-sales/{id}` — `returns.view`
`{data: AfterSaleRequest}`; bank/refund masking per permissions.

### POST `/api/admin/after-sales/{id}/decision` — `returns.process` (refund types owner-only)
Body `{ decision: "accept"|"reject", note?: string }`. `note` is required when `decision=reject`.
- accept `exchange`: reserves replacement stock atomically (`replacement_out_of_stock`), snapshots `return_address`, status `waiting_customer_ship`.
- accept `return_refund`: rechecks qty/amount, snapshots `return_address`, sets `approved_amount_dong`, creates approved linked `OrderRefund`, status `waiting_customer_ship`.
- accept `refund_only`: same amount/voucher checks, status `waiting_refund` directly (notifies merchant waiting refund).
- reject: requires note; status `rejected`; releases pending holds.
Errors: `invalid_after_sale_state`, `owner_only` (403), `quantity_exceeds_eligible`, `refund_exceeds_paid`, `refund_amount_exceeds_selected_value`, `replacement_out_of_stock`, `rejection_reason_required`, validation.

### POST `/api/admin/after-sales/{id}/mark-received` — `returns.process`
No body. Only `exchange|return_refund` in `shipping_back`; status `waiting_inspection`, history `goods_received`, notifies customer.

### POST `/api/admin/after-sales/{id}/inspect` — `returns.process` (+ `returns.restock` if any restock)
Body:
```
{
  lines: [{ order_item_id: int, received_quantity: int (0..requested), restock: bool }], // must include every request item exactly once
  inspection_note?: string // required when any received_quantity != requested quantity, or when received_quantity > 0 && restock=false
}
```
Allowed `exchange|return_refund` in `shipping_back` or `waiting_inspection`. Restocks only lines with `restock=true` and `received_quantity>0` via original variant (single use, inside transaction); if restock requested without `returns.restock` → 403 Forbidden. For `return_refund`: requires total received > 0, rechecks received value and remaining refundable, caps `approved_amount_dong` and linked voucher amount to `min(approved_amount_dong, floor(line_net × received / purchased), available)` (must remain ≥1); status `waiting_refund`, notifies merchant waiting refund. For `exchange`: status `waiting_replacement_ship` (replacement hold retained). History includes `inspection_completed` (+ `goods_received` if mark-received was skipped). Errors: `invalid_after_sale_state`, `inspection_not_allowed`, `inspection_lines_mismatch`, `inspection_note_required`, `invalid_return_variant`, `no_refundable_amount`, `refund_exceeds_paid`.

### POST `/api/admin/after-sales/{id}/propose-conversion` — owner only
Body `{ refund_amount_dong: int (>0), note?: string }`. Only `exchange` in `waiting_replacement_ship` when no pending conversion. Validates amount ≤ received-line value and ≤ remaining refundable, using the same cap exposed in `conversion_max_refund_dong` to the owner. The backend rechecks this cap under lock; the displayed value is informational. Stores proposal, notifies customer. Errors: `conversion_not_allowed`, `conversion_pending`, `refund_amount_exceeds_selected_value`, `refund_exceeds_paid`.

### POST `/api/admin/after-sales/{id}/exchange/ship` — `returns.process`
Body `{ carrier: string, tracking_number: string }` required. Only `exchange` in `waiting_replacement_ship` with no pending conversion. Commits held inventory to outbound, creates linked exchange order (`exchange_number=DX-00001`, no revenue), status `replacement_shipping`, notifies customer. Errors: `invalid_after_sale_state`, `conversion_pending`, `inventory_hold_missing`, validation.

### POST `/api/admin/after-sales/{id}/exchange/delivered` — `returns.process`
No body. Only exchange in `replacement_shipping`; exchange order `delivered`, request `completed`, history `replacement_delivered` + `completed`, notifies customer and merchant completion. Errors: `invalid_after_sale_state`.

### PATCH `/api/admin/after-sales/{id}/refund-amount` — owner only
Body `{ amount_dong: int (>0), note?: string }`. Only refund types in `waiting_refund` (locked once transferring). For an accepted exchange conversion, a different amount is rejected with `refund_amount_locked`; submitting the same amount is a no-op. Rechecks line/received value and remaining refundable excluding own voucher. Updates approved amount and linked approved voucher; history `refund_amount_adjusted`. Errors: `refund_amount_locked`, `refund_amount_exceeds_selected_value`, `refund_exceeds_paid`.

### POST `/api/admin/after-sales/{id}/refund/start` — owner only
No body. Only refund types in `waiting_refund`, bank account present, linked `OrderRefund` approved. Locks bank edit (`transferring`), rechecks amount/paid cap, returns resource with `transfer_instructions`. History `refund_started`. Errors: `invalid_after_sale_state`, `bank_account_missing`, `refund_voucher_missing`, `refund_exceeds_paid`, `refund_amount_exceeds_selected_value`.

### POST `/api/admin/after-sales/{id}/refund/confirm` — owner only
Body:
```
{
  bank_transaction_code: string (required, max 120, trimmed, unique per tenant),
  transfer_receipt_evidence_id: int (required, admin owner-uploaded `refund_receipt` evidence, unattached/this request),
  note?: string (max 1000),
  confirmed: true (required boolean true)
}
```
Only status `transferring` with `reconciliation_required=false`. Rechecks amount/cap; updates linked refund to `confirmed` (`reference`, `proof_note=note`, `transfer_receipt_evidence_id`, `confirmed_by/at`), request to `completed`, order `financial_status` to `refunded` if confirmed total ≥ paid else `partially_refunded`, writes existing refund payment notices (`PaymentNoticeService::notify order ref 'refunded' refund_id`), history `refund_confirmed` + `completed`, notifies customer refund success + customer/merchant completion. Errors: `invalid_after_sale_state`, `reconciliation_required`, `invalid_refund_state`, `duplicate_reference` (409), `invalid_transfer_receipt`, `refund_exceeds_paid`, validation.

### POST `/api/admin/after-sales/{id}/refund/failure` — owner only
Body `{ outcome: "failed"|"unknown", reason: string, confirmed: true }`. Only `transferring` and not already flagged reconciliation.
- `failed`: back to `waiting_refund` (bank editable again), history `refund_failed`, refund voucher stays approved.
- `unknown`: stays `transferring` with `reconciliation_required=true`, `reconciliation_note=reason`, bank stays locked; history `refund_reconciliation_required`.
Errors: `invalid_after_sale_state`, `reconciliation_required`, validation.

### POST `/api/admin/after-sales/{id}/refund/reconcile` — owner only
Body `{ outcome: "failed", reason: string }` or `{ outcome: "succeeded", bank_transaction_code, transfer_receipt_evidence_id, note?, confirmed: true }`. Requires `reconciliation_required=true` and status `transferring`. `failed` → `waiting_refund`, clears flag, history `refund_reconciled_failed`. `succeeded` runs the confirm path (same errors/effects as confirm). Errors: `reconciliation_not_required`, plus confirm errors.

### POST `/api/admin/after-sales/evidence` — owner only
Multipart `file` (`kind=refund_receipt` implicit). jpeg/png/webp/pdf, ≤ 5 MB. 201 `{data:{id, kind:"refund_receipt", mime_type, size_bytes, original_name, created_at}}`. Errors: validation, `evidence_type_not_allowed`, `evidence_too_large`.

### GET `/api/admin/after-sales/evidence/{id}` — `returns.view`, refund receipt owner-only
Binary stream with private/no-store headers. Request image/video evidence accessible to `returns.view`; `refund_receipt` accessible to owner only (403 otherwise). Foreign/unattached wrong-owner → 404/403 per rule.

### GET `/api/admin/after-sales/report` — `returns.view`
Query `from`, `to` (`Y-m-d`, Vietnam local day bounds; `to ≥ from`; 422 otherwise). Response:
```
{ data: {
  filters: { from: string|null, to: string|null },
  summary: {
    refund_total_dong: int,            // confirmed refunds, is_sandbox=false, confirmed_at in window
    sandbox_refund_total_dong: int,    // confirmed refunds, is_sandbox=true
    refund_count: int,
    exchange_quantity: int,            // completed exchange requests, items.quantity
    exchange_count: int,
    return_quantity: int,              // completed return_refund requests, received_quantity (fallback quantity)
    return_count: int
  }
}}
```
Existing `GET /api/admin/payment-report` also includes new confirmed refunds automatically via `order_refunds` (`status=refunded` or `status=partially_refunded` filters include confirmed refund rows). `GET /api/admin/dashboard` `measures` adds `refunded_dong` (confirmed real refunds in the 30-day window), `sandbox_refunded_dong`, and `net_goods_revenue_dong = max(0, goods_revenue_dong − refunded_dong)`; dashboard cache is invalidated after new refunds, exchange stock holds/releases, restocks, and legacy refund confirmations.

### Merchant order/refund payload compatibility
`GET /api/admin/refunds` and each item of `GET /api/admin/orders/{id}` `data.refunds` return the existing `OrderRefund` payload shape with one added nullable integer field `after_sale_request_id` (`null` for legacy manually created refunds, the after-sales request id for vouchers created by this flow). Admin order detail exposes `data.refunds` (same shape, with `order_number`) alongside `returns`, `cod`, `payment_events`, and `allowed_actions` so the frontend can suppress legacy mutating refund actions for linked rows. Legacy `/api/admin/refunds/{id}/approve|reject|confirm` return HTTP 422 `after_sale_refund_managed` for linked finance.

## Notifications

Events are recorded in `history` and queued as mail after commit (`AfterSaleRequestMail`): `created` → customer+shop, `approved` → customer, `rejected` → customer, `cancelled` → shop, `bank_account_updated` → shop, `return_shipment_updated` → shop, `goods_received` → customer, `waiting_refund` → shop, `replacement_shipped` → customer, `refund_confirmed` → customer, `completed` → customer+shop, `conversion_proposed` → customer. Mail never contains bank account values. Refund confirmation additionally writes existing `payment_notices` (`event=refunded`, reference=refund id) via `PaymentNoticeService`.

## Legacy compatibility

Existing `/api/admin/refunds*`, `/api/admin/orders/{id}/returns`, `/api/admin/returns*`, `/api/customer/orders/{orderNumber}/actions|requests`, and `/api/admin/orders/{id}/requests*` retain their contract tests. They share the same accounting: legacy return/refund endpoints subtract after-sales consumed quantities/holds and after-sales eligibility subtracts legacy `order_returns`, pending legacy service requests, and all order refunds, so quantities/amounts cannot be double-used or bypassed. New after-sales refunds continue to use `order_refunds`, so existing payment reporting and notices include them. Legacy return creation returns HTTP 422 `return_conflicts_with_after_sale` while a new after-sales request is active; legacy refund approve/reject/confirm return HTTP 422 `after_sale_refund_managed` when the `order_refunds` row belongs to an after-sales request (`after_sale_request_id` non-null).

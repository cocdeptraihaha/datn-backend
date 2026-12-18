<?php

return [
    // Minutes a newly created pending Bank Hub QR payment stays payable before
    // the expiry command cancels the order and restores stock/voucher.
    'bank_hub_ttl_minutes' => (int) env('PAYMENT_EXPIRY_BANK_HUB_TTL_MINUTES', 15),
];

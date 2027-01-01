<?php

/*
 * The separate accounting system (int.janathamotors.com). Invoices are sent to it by webhook.
 * Leave the URL or secret empty to switch the sync off. The secret must match WEBHOOK_SECRET there.
 */
return [
    'url' => env('ACCOUNTING_WEBHOOK_URL'),
    'secret' => env('ACCOUNTING_WEBHOOK_SECRET'),
    'timeout' => (int) env('ACCOUNTING_WEBHOOK_TIMEOUT', 8),
];

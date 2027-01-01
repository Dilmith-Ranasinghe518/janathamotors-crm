<?php

/*
 * Invoice links sent to customers on WhatsApp.
 *
 * With both values set, links are short codes on the public website, e.g.
 * https://www.janathamotors.com/b/7KX3M9QHTA. The website (the janathanew project) fetches the
 * PDF from the CRM behind the scenes with the proxy key, so customers never see or reach the
 * CRM's address. The website's CRM_BILL_PROXY_KEY must be the same key.
 *
 * Without them, links are signed links on the CRM itself (fine for local use).
 */
return [
    // e.g. https://www.janathamotors.com/b  (no trailing slash)
    'base_url' => rtrim((string) env('BILL_LINK_BASE_URL', ''), '/') ?: null,

    // A long random secret shared only with the website's bill-link script.
    'proxy_key' => env('BILL_LINK_PROXY_KEY') ?: null,
];

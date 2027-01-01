<?php

/*
 * Invoice links sent to customers on WhatsApp.
 *
 * With both values set, links are short codes on the public website, e.g.
 * https://janathamotors.com/b/7KX3M9QHTA. The website fetches the PDF from the CRM behind
 * the scenes with the proxy key, so customers never see or reach the CRM's address.
 * See extras/main-site-bill-link/README.md.
 *
 * Without them, links are signed links on the CRM itself (fine for local use).
 */
return [
    // e.g. https://janathamotors.com/b  (no trailing slash)
    'base_url' => rtrim((string) env('BILL_LINK_BASE_URL', ''), '/') ?: null,

    // A long random secret shared only with the website's bill-link script.
    'proxy_key' => env('BILL_LINK_PROXY_KEY') ?: null,
];

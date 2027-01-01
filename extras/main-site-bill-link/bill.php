<?php
/**
 * Janatha Motors — invoice links for customers.
 *
 * Put this file in the main website's public_html as bill.php. A customer opens
 * https://janathamotors.com/b/7KX3M9QHTA; this script fetches that bill from the CRM
 * server-to-server and passes the PDF on. The customer's browser only ever talks to
 * janathamotors.com, so the CRM's address is never shown or reachable through the link.
 *
 * Settings live in bill-link-config.php ONE FOLDER ABOVE public_html (not reachable from the web):
 *   <?php return ['crm_url' => 'https://crm.janathamotors.com', 'proxy_key' => '<same as BILL_LINK_PROXY_KEY>'];
 */

// Warnings must never be printed into the PDF.
ini_set('display_errors', '0');

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

function bill_fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
        ."<title>Janatha Motors</title></head><body style=\"font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1.25rem;color:#222\">"
        ."<h1 style=\"font-size:1.25rem\">Janatha Motors</h1><p>{$safe}</p></body></html>";
    exit;
}

$config = @include dirname(__DIR__).'/bill-link-config.php';
if (! is_array($config) || empty($config['crm_url']) || empty($config['proxy_key'])) {
    bill_fail(503, 'Invoice links are not available right now. Please contact us.');
}

// Codes are 10 letters/digits; anything else never reaches the CRM.
$code = strtoupper((string) ($_GET['c'] ?? ''));
if (! preg_match('/^[2-9A-HJKMNP-TV-Z]{10}$/', $code)) {
    bill_fail(404, 'This link is not valid. Please check it, or contact us for a new one.');
}

$ch = curl_init(rtrim($config['crm_url'], '/').'/api/shared-bill/'.$code);
$headers = [];
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 45,
    CURLOPT_HTTPHEADER => ['X-Bill-Proxy-Key: '.$config['proxy_key'], 'Accept: application/pdf'],
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
        return strlen($line);
    },
]);
$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
unset($ch);

if ($body === false || $status === 0) {
    bill_fail(502, 'We could not load this invoice right now. Please try again in a few minutes.');
}
if ($status === 410) {
    bill_fail(410, 'This invoice has been cancelled. Please contact us for details.');
}
if ($status !== 200 || stripos($headers['content-type'] ?? '', 'application/pdf') !== 0) {
    bill_fail(404, 'This link has expired or is not valid. Please contact us for a new one.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/pdf');
// Only the file name is passed on, never other CRM headers.
if (isset($headers['content-disposition']) && preg_match('/filename="?([^";]+)"?/i', $headers['content-disposition'], $m)) {
    $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $m[1]);
    header('Content-Disposition: inline; filename="'.$name.'"');
}
header('Content-Length: '.strlen($body));
echo $body;

# Invoice links on the main website

Invoice links sent on WhatsApp look like `https://janathamotors.com/b/7KX3M9QHTA`.
The main website fetches each bill from the CRM behind the scenes, so customers
never see or visit the CRM's address.

## Set up (once)

1. **Make a secret key.** In the CRM's SSH terminal: `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`
2. **CRM** — add to the CRM's `.env`, then run `php artisan optimize`:
   ```
   BILL_LINK_BASE_URL=https://janathamotors.com/b
   BILL_LINK_PROXY_KEY=<the key>
   ```
3. **Main website** — in hPanel File Manager, `domains/janathamotors.com/`:
   - Upload `bill.php` into `public_html/`.
   - Create `bill-link-config.php` **next to** `public_html` (one folder up, so the web can't read it):
     ```php
     <?php return ['crm_url' => 'https://crm.janathamotors.com', 'proxy_key' => '<the key>'];
     ```
   - Paste the lines from `htaccess-rules.txt` at the top of `public_html/.htaccess`.
4. **Test:** send any invoice on WhatsApp to yourself and open the link.

Until both `.env` values are set, the CRM keeps sending its old signed links.
Links already sent keep working until they expire.

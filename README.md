# Simple Page Cache (WordPress MU-Plugin)

A single-file, zero-dependency WordPress full-page cache built as an **MU-plugin** (`mu-plugins`). Drop `simple-page-cache.php` into `wp-content/mu-plugins/` and it starts caching immediately—no activation click or settings page required.

## How It Works

1. **Instant MU-Plugin Mode (Default):** As soon as `simple-page-cache.php` is placed in `wp-content/mu-plugins/`, it caches anonymous `GET`/`HEAD` HTML pages into `wp-content/cache/simple-page-cache/` (with pre-compressed `.gz` twins) and serves hits on subsequent requests.
2. **Optional Early-Boot Mode (`advanced-cache.php`):** Running `wp simple-cache enable-dropin` installs `wp-content/advanced-cache.php` and sets `WP_CACHE` to `true`, serving cached HTML before WordPress core or the database even loads.
3. **Optional Static Serving (`.htaccess`):** For Apache/LiteSpeed servers, running `wp simple-cache enable-htaccess` inserts `# BEGIN Simple Page Cache` rules before `# BEGIN WordPress` so cached HTML/gzip files are served directly without invoking PHP. Non-ASCII/special URLs and tracking query strings automatically fall back to PHP (`advanced-cache.php`), and a 15-minute WP-Cron job (`spc_purge_expired_cache`) cleans up expired files based on `SPC_CACHE_TTL`.

## Safety & Built-in Exclusions

- Bypasses logged-in users, `wp-admin`, `wp-login.php`, REST API (`/wp-json`), AJAX, CRON, XML-RPC, feeds, search, previews, password-protected posts, and 404/non-200 responses.
- Bypasses WooCommerce / EDD cart, checkout, my-account pages, and cart/session cookies.
- Respects `DONOTCACHEPAGE`, `Set-Cookie`, `Cache-Control: no-cache|no-store|private`, and non-HTML content types.
- Ignores common tracking query parameters (`utm_*`, `fbclid`, `gclid`, etc.) while bypassing all other query strings.
- Uses atomic file writes (temp file + `rename`) to prevent corrupt reads under concurrency.
- Automatically purges affected URLs on post/comment updates and performs a full purge on theme/menu/plugin/customizer changes.
- Adds a **Purge Cache** button to the WordPress Admin Bar for administrators.

---

## Deploying via WP-CLI

### Option 1: Use the included deploy script (works locally, with `@aliases`, or `--ssh`)

**Linux / macOS / WSL:**
```bash
./deploy.sh --path=/var/www/html
# Or remote site via WP-CLI SSH/alias + cache warmup:
./deploy.sh @production --preload
./deploy.sh --ssh=user@host/var/www/html --preload
```

**Windows (PowerShell):**
```powershell
.\deploy.ps1 -WpArgs "--path=C:\path\to\wordpress" -Preload
```

Pass `--no-dropin` (or `-NoDropin`) if you only want the MU-plugin without touching `advanced-cache.php` or `wp-config.php`. Pass `--htaccess` (or `-Htaccess`) on Apache/LiteSpeed hosts to also write static `.htaccess` cache rules. If your server's default CLI `php` is older than your site's PHP version, pass `--php=/usr/local/bin/ea-php82` (or set `WP_CLI_PHP=/usr/local/bin/ea-php82`) to `deploy.sh`.

### Option 2: Direct drop-in (manual / SSH / CI)

Copy `simple-page-cache.php` directly to `wp-content/mu-plugins/simple-page-cache.php`. Caching starts immediately on the next front-end page load.

Optionally enable early-boot mode via WP-CLI:
```bash
wp simple-cache enable-dropin
wp simple-cache preload
```

---

## WP-CLI Commands

| Command | Description |
| :--- | :--- |
| `wp simple-cache status` | Show active mode, `WP_CACHE`, `.htaccess` state, TTL cleanup schedule, cached page count, and total size. |
| `wp simple-cache flush` | Clear all cached pages. |
| `wp simple-cache flush --url=https://example.com/about/` | Clear a single URL from the cache. |
| `wp simple-cache flush --expired` | Remove only expired cached pages (older than `SPC_CACHE_TTL`). |
| `wp simple-cache enable-dropin [--force]` | Install `wp-content/advanced-cache.php` and set `WP_CACHE=true`. |
| `wp simple-cache disable-dropin` | Remove `wp-content/advanced-cache.php` and set `WP_CACHE=false`. |
| `wp simple-cache enable-htaccess` | Add `# BEGIN Simple Page Cache` rules to root `.htaccess` (Apache/LiteSpeed zero-PHP hits). |
| `wp simple-cache disable-htaccess` | Remove `.htaccess` rules and restore strict PHP-only cache directory protection. |
| `wp simple-cache preload [--limit=50]` | Warm the cache by requesting the homepage and recent published posts/pages. |

---

## Verifying Cache Hits

Run `curl -I` twice against your site:

```bash
curl -I https://example.com/
# First request:  X-Simple-Cache: MISS
# Second request: X-Simple-Cache: HIT (htaccess)         (if .htaccess enabled, Apache/LiteSpeed)
#             or: X-Simple-Cache: HIT (advanced-cache)   (if drop-in enabled)
#             or: X-Simple-Cache: HIT (mu-plugin)        (MU-plugin only)
```

---

## Optional Configuration (`wp-config.php`)

```php
define( 'SPC_CACHE_TTL', 3600 );             // Cache lifetime in seconds (keep <= 36000 for WP form nonces)
define( 'SPC_ADD_FOOTER_COMMENT', true );    // Append HTML timestamp comment to cached pages
define( 'SPC_PURGE_ALL_ON_UPDATE', false );  // Set true to purge entire site on any post update
define( 'SPC_CACHE_DIR', WP_CONTENT_DIR . '/cache/simple-page-cache' );

// Extra site-specific exclusions (array or comma-separated string; also works via `wp config set`)
define( 'SPC_BYPASS_URIS', '/members,/troli,/pembayaran' );
define( 'SPC_BYPASS_COOKIES', 'my_custom_session_,currency_pref' );
```

You can also set exclusions directly via WP-CLI:
```bash
wp config set SPC_BYPASS_URIS "/members,/portal"
wp config set SPC_BYPASS_COOKIES "my_custom_session_"
```

If `.htaccess` mode is enabled, re-run `wp simple-cache enable-htaccess` after changing `SPC_BYPASS_URIS` or `SPC_BYPASS_COOKIES` so the `.htaccess` rules stay in sync.

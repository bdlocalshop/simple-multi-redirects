# SKILL: Simple Multi Redirects WordPress Plugin (`simple-multi-redirects`)

## Standards & Architecture
- **Generic & Portable:** Never hardcode any domain name. Always read the active site host dynamically via `wp_parse_url( home_url(), PHP_URL_HOST )` or `$_SERVER['HTTP_HOST']`.
- **PHP Version:** PHP 8.0+ compatible, pure PHP + native WordPress APIs only.
- **Prefixing:** Prefix all functions, classes, hooks, options, and tables with `smr_` / `SMR_` to avoid collisions on any WordPress install.
- **URL Normalization Helper (Critical):**
  Write one shared helper `SMR_Repository::normalize_url( string $raw ): string` that:
  1. Trims whitespace.
  2. Strips leading `http://` or `https://` (case-insensitive).
  3. Strips leading `www.` from the host part.
  4. Strips query strings (`?...`) and fragments (`#...`) for `source_url` (preserve path/query handling properly for `target_url`).
  5. Lowercases the host (and path for `source_url`) and trims trailing slashes.
- **Target URL Assembly:**
  Prepend `{$rule->target_protocol}://` (default `https://`) to `target_url` only at redirect execution time, validate with `esc_url_raw()`, and redirect using `wp_redirect( $destination, (int) $rule->status_code )` followed by `exit;`.
- **HTTPS Availability Check (Save-Time Only):**
  Implement a helper `SMR_Repository::check_https_support( string $target_url ): array` using `wp_remote_head( 'https://' . $target_url, [ 'timeout' => 3, 'redirection' => 0, 'sslverify' => true ] )`. Run it **only** inside the admin save handler—never inside `SMR_Router::maybe_redirect()`. Treat `WP_Error` (especially SSL/cURL errors) as a warning trigger rather than a fatal save error.
- **Early Interception:**
  Hook `SMR_Router::maybe_redirect()` to `init` at priority `1`. Bail immediately if `is_admin()`, `wp_doing_ajax()`, `wp_doing_cron()`, `defined('REST_REQUEST')`, or the request starts with `/wp-admin`, `/wp-login.php`, `/wp-json`, `/xmlrpc.php`.
- **Security:**
  - All admin pages and actions require `current_user_can('manage_options')`.
  - Every form and action link requires a valid WordPress nonce (`wp_nonce_field` / `check_admin_referer`).
  - Use `$wpdb->prepare()` for every SQL query.
  - Escape all output with `esc_html()`, `esc_attr()`, and `esc_url()`.
- **Performance:**
  - Cache active redirects or do a single indexed lookup on `source_url`. Invalidate cache whenever a rule is added, updated, toggled, or deleted.
  - Load zero CSS/JS on the frontend.

## File Structure
```text
simple-multi-redirects/
├── simple-multi-redirects.php  # Plugin header, constants, activation hook
├── includes/
│   ├── class-installer.php     # dbDelta schema setup & DB version option
│   ├── class-repository.php    # normalize_url(), check_https_support(), CRUD, lookup, hit counter, loop/chain checks
│   ├── class-router.php        # Early init redirect interceptor & query string forwarding
│   └── class-admin.php         # Tools → Multi Redirects UI (add, edit, toggle, reset, delete)
├── uninstall.php               # Clean table & option removal on plugin deletion
└── readme.txt                  # Standard WordPress plugin readme

# PRD: Simple Multi Redirects (`simple-multi-redirects`)

## 1. Objective
Build a lightweight, reusable WordPress plugin that works on **any** WordPress site and allows admins to add, edit, toggle, and remove unlimited URL redirects. Redirects can point to the same domain, a subdomain, or any external website—even if the source page does not exist in WordPress.

## 2. Core Requirements
- **Full-URL Input Without Protocol (`http://` / `https://`)**
  - Admin enters **Source URL (1st URL)** without protocol (e.g., `domain.com/it`, `domain.com/promo/`).
  - Admin enters **Target URL (2nd URL)** without protocol (e.g., `it.domain.com`, `otherdomain.com/landing`).
  - If the user pastes `http://` or `https://` by mistake, strip it automatically during sanitization so storage stays consistent.
  - On execution, prepend `https://` automatically to the target URL (with a per-rule `target_protocol` option for `http://` when needed; default is `https://`).
  - **Auto HTTPS Check on Save (Admin Only):** When saving a rule with `target_protocol` set to `https`, send a single `wp_remote_head()` request (short timeout, ~3 seconds) to `https://<target_url>`. If the SSL handshake or connection fails, still save the rule and display a clear admin notice asking the user to confirm switching that rule's protocol to `http`. Never run this check on frontend visitor requests.
- **Works for Non-Existent Pages (No 404)**
  - Intercept incoming frontend requests early in the WordPress lifecycle (`init` hook, priority `1`) before WordPress loads the theme or runs a 404 lookup.
  - Skip system/admin endpoints: `wp-admin`, `wp-login.php`, `wp-json`, `admin-ajax.php`, `wp-cron.php`, `xmlrpc.php`.
- **Exact Matching & Normalization**
  - Match incoming request `host + path` against active `source_url` rules.
  - Case-insensitive comparison, ignoring trailing slashes (`domain.com/it` and `domain.com/it/` match the same rule) and stripping a leading `www.` during matching so both `www.` and non-`www.` work seamlessly.
  - Strip query strings during matching; if `preserve_query` is enabled, append incoming query parameters to the destination URL.
- **Full Rule Management (WP Admin)**
  - Located under **Tools → Multi Redirects**.
  - Add, Edit, Enable/Disable toggle, Delete, and Reset Hit Count at any time.
  - Fields per rule:
    - `source_url` (1st URL, no protocol)
    - `target_url` (2nd URL, no protocol)
    - `target_protocol` (`https` default or `http`)
    - `status_code` (`301` default, `302`, `307`, `308`)
    - `preserve_query` (checkbox, default checked)
    - `is_active` (checkbox, default checked)
    - `notes` (optional label)
- **Safety & SEO / AEO / GEO Guardrails**
  - Block direct self-redirect loops (reject if normalized `source_url` === normalized `target_url`).
  - Warn (without blocking) if `target_url` matches another rule's `source_url` (redirect chain warning).
  - Warn in the admin UI if a `source_url` belongs to a different domain than the current WordPress site (`home_url()`), since WordPress can only intercept requests that actually reach this server.
  - Send `X-Redirect-By: Simple-Multi-Redirects` header and `exit` immediately.
- **Lightweight Click Tracking**
  - Increment `hit_count` and update `last_hit_at` per redirect.

## 3. Non-Goals (v1)
- No regex or wildcard matching in v1.
- No external JS/CSS frameworks, React builds, or Composer dependencies.
- No full-site 404 logger.

## 4. Database Schema
Custom table: `{$wpdb->prefix}smr_redirects`
- `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
- `source_url` VARCHAR(255) NOT NULL UNIQUE
- `target_url` TEXT NOT NULL
- `target_protocol` VARCHAR(10) NOT NULL DEFAULT 'https'
- `status_code` SMALLINT UNSIGNED NOT NULL DEFAULT 301
- `preserve_query` TINYINT(1) NOT NULL DEFAULT 1
- `is_active` TINYINT(1) NOT NULL DEFAULT 1
- `hit_count` BIGINT UNSIGNED NOT NULL DEFAULT 0
- `last_hit_at` DATETIME NULL
- `notes` VARCHAR(255) NULL
- `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
- `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP

## 5. Acceptance Criteria
- Works on any WordPress domain without hardcoded domain names.
- Adding `domain.com/test` → `example.com/target` (without `http://`/`https://`) immediately returns `301` to `https://example.com/target` even though `/test` does not exist in WP Pages/Posts.
- Works identically with or without a trailing slash on the incoming URL.
- Query strings (e.g., `?utm_source=fb`) are preserved when `preserve_query` is checked.
- Saving an HTTP-only target URL with `https` selected triggers a clear admin warning suggesting switching to `http`, without breaking the save or slowing down frontend visitors.
- Admins can add, edit, disable, and delete rules anytime; non-admins cannot access the settings page.
- Plugin activates cleanly, creates the table via `dbDelta()`, and uninstalls cleanly when deleted.

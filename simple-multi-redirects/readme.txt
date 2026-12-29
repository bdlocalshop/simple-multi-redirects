=== Simple Multi Redirects ===
Contributors: simplemultiredirects
Tags: redirects, 301 redirect, url redirect, seo, forwarding
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight, standalone WordPress plugin to manage unlimited URL redirects without protocols, including non-existent source paths and save-time HTTPS checks.

== Description ==

Simple Multi Redirects works on any WordPress site without hardcoded domains, external libraries, or frontend CSS/JS overhead.

Key features:

* **Full-URL input without protocol:** Enter source and target URLs without `http://` or `https://`. Any accidentally pasted scheme is automatically stripped and normalized.
* **No 404s on non-existent pages:** Redirects run early on `init` (priority `1`), so source URLs that do not exist as WordPress pages or posts still redirect immediately.
* **Smart matching:** Case-insensitive matching on `host + path` that ignores trailing slashes and leading `www.`.
* **External & subdomain targets:** Redirect to the same domain, a subdomain, or any external site with `301`, `302`, `307`, or `308` status codes.
* **Save-time HTTPS check:** When saving a rule with `https://` selected, a single 3-second `wp_remote_head()` request checks SSL support and warns you if the destination fails HTTPS—with a one-click option to switch the rule to `http://`. Never runs on frontend visitor requests.
* **Query string forwarding:** Optionally forward incoming query parameters (e.g., `?utm_source=fb`) to the destination URL.
* **Safety guardrails:** Blocks direct self-redirect loops, warns about redirect chains, warns when a source host differs from `home_url()`, and sends the `X-Redirect-By: Simple-Multi-Redirects` header.
* **Lightweight tracking:** Tracks `hit_count` and `last_hit_at` per rule with a reset button.
* **Fast & clean:** Uses a single-query indexed lookup with transient caching and clean uninstall (drops table and options on plugin deletion).

== Installation ==

1. Upload the `simple-multi-redirects` folder to `/wp-content/plugins/`, or upload `simple-multi-redirects-0.1.0.zip` via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **Tools -> Multi Redirects** to add, edit, toggle, reset hits, or delete redirect rules.

== Frequently Asked Questions ==

= Do I need to include http:// or https:// when adding rules? =
No. Enter full URLs without a protocol (for example, `yourdomain.com/promo` and `sub.yourdomain.com/landing`). If you paste `http://` or `https://` by mistake, the plugin strips it automatically.

= Will a source URL redirect if there is no WordPress page or post at that path? =
Yes. Incoming requests are intercepted on the `init` hook (priority `1`) before WordPress runs its 404 lookup.

= Does the plugin check SSL/HTTPS on every visitor click? =
No. The `wp_remote_head()` HTTPS check runs strictly once when an admin saves a rule with `https://` selected. Frontend redirects never perform outbound HTTP requests.

= What happens when the plugin is deleted? =
When deleted from the WordPress Plugins screen, `uninstall.php` removes the `{$wpdb->prefix}smr_redirects` database table, the `smr_db_version` option, and the `smr_active_redirects` transient.

== Changelog ==

= 0.1.0 =
* Initial release.
* Custom `{$wpdb->prefix}smr_redirects` table created via `dbDelta()`.
* Early `init` (priority 1) redirect router with query string forwarding and `X-Redirect-By` header.
* Admin management UI under Tools -> Multi Redirects with save-time HTTPS check, self-loop blocking, chain warnings, host-mismatch warnings, hit tracking, and search.
* Clean uninstall script.

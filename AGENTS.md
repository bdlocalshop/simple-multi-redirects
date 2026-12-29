
---

### 3. `AGENTS.md`

```markdown
# AGENTS.md

## Role
You are building the `simple-multi-redirects` WordPress plugin in this workspace. Strictly follow `PRD.md` for requirements and `SKILL.md` for architecture, normalization rules, security, and WordPress conventions.

## Strict Rules
1. Do **not** hardcode any domain name. The plugin must work on any WordPress site.
2. Keep the plugin standalone (zero external libraries, no React/Node build tools, no Composer).
3. Accept full URLs **without** `http://` or `https://` for both source and target inputs; automatically strip any accidentally pasted scheme during normalization.
4. Execute redirects on `init` (priority `1`) so URLs that do **not** exist as WordPress pages still redirect immediately without triggering a 404.
5. Protect every admin route/action with `current_user_can('manage_options')` and WordPress nonces.
6. Run `php -l` on all generated PHP files if PHP is available in the environment and fix any errors before finishing.
7. When asked to package for upload, zip as `simple-multi-redirects-0.1.0.zip` with a single top-level `simple-multi-redirects/` directory.
8. Run `wp_remote_head()` HTTPS checks strictly during admin rule saves, never during frontend redirect execution.

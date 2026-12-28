---
name: ur-codebase
description: Fast subsystem map for User Registration & Membership. Use when starting a GitHub issue, fixing a bug, building a feature, or locating files across forms, fields, login, My Account, emails, settings, React src/, blocks, or modules.
---

# URM codebase map

Use this to locate the right files immediately instead of broad searching. Follow `AGENTS.md` for compatibility, build commands, and mandatory pre-PR gates.

| Area | Where to look first |
| --- | --- |
| Plugin bootstrap & module loader | `user-registration.php`, `includes/class-ur-autoloader.php`, `includes/class-ur-post-types.php` |
| Registration & login submission | `includes/class-ur-form-handler.php`, `includes/frontend/class-ur-frontend-form-handler.php`, `includes/class-ur-ajax.php`, `includes/class-ur-login-rate-limiter.php` |
| Form builder & form fields | `includes/form/`, `includes/abstracts/`, `includes/admin/class-ur-admin-form-templates.php`, `includes/admin/class-ur-admin-import-export-forms.php`, `includes/validation/` |
| My Account & shortcodes | `includes/class-ur-shortcodes.php`, `includes/shortcodes/`, `templates/myaccount/`, `includes/functions-ur-template.php` |
| Emails, approval & smart tags | `includes/class-ur-emailer.php`, `includes/class-ur-email-confirmation.php`, `includes/class-ur-email-approval.php`, `includes/class-ur-user-approval.php`, `includes/class-ur-smart-tags.php`, `includes/class-ur-email-health.php` |
| Admin settings & menus | `includes/admin/class-ur-admin-menus.php`, `includes/admin/class-ur-admin-settings.php`, `includes/admin/settings/` |
| REST API, Analytics & Abilities | `includes/RestApi/`, `includes/Analytics/Controllers/`, `includes/class-ur-abilities*.php` |
| Guest sessions and cache handling | `includes/class-ur-session-handler.php`, `includes/class-ur-cache-helper.php` |
| Packages, updates & release | `includes/class-ur-plugin-updater.php`, `includes/admin/updater/`, `includes/class-ur-abilities-connect.php`, `.github/workflows/` |
| Core helpers & DB migrations | `includes/functions-ur-core.php`, `includes/Functions/`, `includes/class-ur-install.php`, `includes/functions-ur-update.php` |
| Gutenberg blocks, builders & previews | `includes/blocks/`, `includes/class-ur-form-block.php`, `includes/class-ur-preview.php`, `includes/3rd-party/`, `src/blocks/` |
| React / JS admin apps | `src/dashboard/`, `src/content-restriction/`, `src/form-templates/`, `src/welcome/`, `src/analytics/`, `src/widgets/` |
| Legacy JS / SCSS assets | `assets/js/`, `assets/css/` (edit sibling `.scss` when one exists) |
| Feature modules | `modules/membership/`, `modules/stripe/`, `modules/paypal/`, `modules/payment-history/`, `modules/content-restriction/`, `modules/content-drip/`, `modules/masteriyo/` |

Before deleting or changing a symbol with no caller in Free, check `.agents/skills/ur-security/references/contracts-and-ecosystem.md` and `.github/sync-file-list.yml`.

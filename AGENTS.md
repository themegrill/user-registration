# User Registration & Membership (free)

Plugin `user-registration`, text domain `user-registration`. Registration and login forms, membership and subscriptions (Stripe and PayPal), and content restriction. If this file and the code disagree, trust the code and fix this file.

Pro (`themegrill/user-registration-pro`) is a separate plugin. It deactivates free and runs a synced copy of this repo defined in `.github/sync-file-list.yml` (including `.gitignore` and `.gitattributes`). Separate add-on repos are not in this checkout. A hook, function, option, meta key, or table with no caller here can still be their API.

## Compatibility

PHP 7.4 and WordPress 5.5 (`readme.txt`; `phpcs.xml` `testVersion` `7.4-`). Do not use union types, `match`, nullsafe `?->`, named arguments, enums, or constructor promotion. `.github/CONTRIBUTING.md` and `composer.json` still mention older PHP; 7.4 is the floor that is enforced.

## Commands

- Changed PHP files: `php vendor/bin/phpcs -s -p <files>`. If `vendor/bin/phpcs` is missing, run `composer install` (`vendor/` is gitignored). Do not run `phpcbf` on a whole legacy file.
- Whole-repo phpcs: `composer run-script phpcs` or `pnpm phpcs`.
- JS/TS/SCSS: `pnpm prettier` and `pnpm typecheck`.
- After editing `assets/**/*.js`, run `pnpm exec grunt js`. After editing SCSS, run `pnpm exec grunt css`. Commit the `.css` and `-rtl.css` files grunt writes next to the SCSS. Do not commit `*.min.js` or `*.min.css`; release builds regenerate them. Never hand-edit generated files.
- `src/` builds with `pnpm build:no-makepot` into gitignored `build/` and `chunks/`. `pnpm build` also rewrites `languages/*.pot`.
- Isolated security case, from the plugin root: `php tests/security/<case>.php`. No site and no database. Unexpected PHP warnings fail the run. Cases that need WordPress core (`smart-tags.php`, `admin-settings-notice-markup.php`, `help-tip-markup.php`, `notice-error-markup.php`) take a WordPress checkout path as `$argv[1]`.
- Playwright wrapper for those cases: `pnpm exec playwright test --grep "isolated PHP"`. One spec: `pnpm exec playwright test tests/e2e/specs/<file>`. Do not run the full e2e suite unless asked.

## Never hand-edit

`vendor/`, `node_modules/`, `chunks/`, `build/`, `*.min.js`, `*.min.css`, `*-rtl.css`, `*.css.map`, `languages/*.pot`, `pnpm-lock.yaml`, `composer.lock`, `package-lock.json`, and `includes/libraries/`. If `assets/css/foo.css` has a sibling `.scss`, edit the SCSS and regenerate. CSS with no sibling SCSS is source.

## Public contracts & migrations

Do not rename, remove, or re-sign public hooks, `ur_*` functions, `UR_*` classes, options, meta keys, tables, AJAX actions, REST routes, shortcodes, or template `$args`. Do not delete one because free has no caller. Schema changes are versioned migrations in `includes/class-ur-install.php` (`$db_updates` or the option-migration list). Do not `CREATE` or `ALTER` ad hoc on a request.

## Mandatory workflow gates

Follow these gates automatically on every issue, bug fix, feature, and PR:

1. **Before navigating unfamiliar subsystems:** read `.agents/skills/ur-codebase/SKILL.md`.
2. **Before editing any trust boundary** (membership, payments, webhooks, content restriction, auth, tokens, transients, uploads, crypto, AJAX, REST, abilities, shortcodes): read `.agents/skills/ur-security/SKILL.md` and the matching reference under `.agents/skills/ur-security/references/`.
3. **Before opening a PR (via CLI, skill, or MCP) or declaring a code change done:** run `.agents/skills/pr-verify/SKILL.md`.
4. **Writing security regressions:** follow `.agents/skills/security-test/SKILL.md` (including its anti-bloat rules).

Run `.agents/skills/security-hunt/SKILL.md` when someone asks for a security audit, or when a change to membership, payments, webhooks, content restriction, or auth adds or rewrites an entry point, a state transition, or an authorization check. The hunt is read-only. An ordinary bugfix uses gates 1 to 4.

`tests/security/` is tracked, but `.gitignore` (`/tests/*`) hides it from default search. Use `git grep` or `rg --no-ignore` there. Default search still sees `tests/e2e/`.

## Functional QA

For QA, functional or regression testing, pre-Code Review QA, QA Review, retesting or release QA, read `.agents/skills/ur-qa/SKILL.md`. QA is separate from code review. Keep ledgers, screenshots and logs outside the repository.

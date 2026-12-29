---
name: urm-coding-standards
description: Apply URM conventions when writing or reviewing PHP, JS, React, styles or migrations.
---

# Match the owning subsystem

- Inspect an adjacent working example, its tests and the relevant configuration (phpcs.xml, package scripts, editor and formatter settings). Follow AGENTS.md compatibility floors, commands, generated-file rules and contracts. Keep unrelated formatting out of the diff.
- PHP and WordPress: reuse existing services, hooks and helpers. Preserve accepted argument counts, return types, filter order, priorities and error behavior. Distinguish absent, empty and zero. Check WP_Error and failed writes before reporting success. Avoid repeated queries in loops and broad cache invalidation.
- At request boundaries follow [security](../urm-security/SKILL.md) and its matching reference. Check permission and ownership independently of request integrity. Validate types and allowed values, handle slashing at the API boundary, prepare dynamic SQL values and escape at the final output context.
- JS and React: reuse the app's state, components and translation helpers. Preserve saved data shapes. Handle stale requests, double submissions, effect cleanup and failure recovery. Edit source assets and run the matching build, lint and type checks from AGENTS.md.
- Use the owning plugin's text domain, translatable complete strings and documented placeholders. Scope styles to the component. Follow [UI/UX](../urm-ui-ux/SKILL.md) for user-facing work.
- For stored changes use the versioned migration mechanism. Test existing records without re-saving, fresh installs and a repeated or interrupted upgrade. Keep public identifiers stable, including legacy ur_ names.

## Choose the smallest useful test

- For registration and admin journeys extend the nearest `tests/e2e/specs/` scenario (for example `admin-surfaces.spec.ts`). Run the named spec and exercise a failure path.
- For ordinary PHP logic use the nearest maintained test harness or a small isolated probe outside the checkout. Reserve `tests/security/` for the cases defined by `urm-security-test`.
- For AI tooling extend the matching Node tests in `.agents/evals/urm/` or `urm-qa/tools/test.mjs`, including invalid input, failure status and cleanup.

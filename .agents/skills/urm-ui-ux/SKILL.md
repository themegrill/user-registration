---
name: urm-ui-ux
description: Use for URM screens, forms, settings, onboarding, checkout, admin notices, copy or layout changes.
---

# Design and verify a user task

1. Name the actor, starting screen, goal and next action. Compare a sibling URM screen on the same surface. Reuse its components, spacing, colors, typography and button hierarchy. Keep shortcode styles scoped and respect theme inheritance.
2. Sketch the shortest path. Make the primary action obvious, keep defaults safe and explain consequences near the control. Use short translatable labels. Do not silently hide a setting with saved data. Define what happens when its dependency is removed.
3. Cover first visit, existing values, loading, no results, validation, retry, success and reload where relevant. Preserve entered values on errors. Connect errors and help to labeled controls. Check focus order, visible focus, keyboard operation, announcements and alternatives to color.
4. Developer or QA: compare rendered base and candidate at narrow and desktop widths. Check zoom, long translations and RTL where relevant. Exercise the actual task, back navigation and saved result. Record screen, viewport, steps and observations with sanitized evidence. Keep evidence outside the repository.
5. Code reviewer: inspect markup, reachability, responsive rules and state transitions statically. Hand visual and interaction checks to QA explicitly. Separate usability defects from taste.

## Match the URM surface

- For `src/dashboard/` follow the Chakra provider in `components/App.js` and route handling in `Router/Router.js`. Test drawer focus return and deep-linked reloads. Do not introduce the dashboard component stack into server-rendered settings or blocks.
- For legacy form settings check field dependency visibility before save, after reload and after removing the dependent field. On frontend registration and My Account screens test a theme-styled page and inspect inline errors after submission.
- For SCSS check the generated RTL sibling under the build rules in AGENTS.md. Verify the loaded asset on the actual page, including admin versus frontend.

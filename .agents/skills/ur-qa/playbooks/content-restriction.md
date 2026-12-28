# Content restriction

Read `.agents/skills/ur-security/references/content-restriction.md` for the decision order and the full channel table. This page covers how to test them.

## Traps that produce a false pass

- **Never judge a restriction as an administrator or the post's author.** Anyone who can edit the post is always allowed. Use a logged-out browser and a plain subscriber.
- The global switch `user_registration_content_restriction_enable` off means everything is open. Confirm it is on.
- In a **per-post override**, a role restriction with no roles selected allows everyone. That is shipped behavior there only. Anywhere else, it is a finding.
- Page caching can hide a change. Test with a fresh session and the cache cleared.
- Always run both sides: someone who should be blocked is blocked, and someone who should get in gets in.

## Actors

Logged out, subscriber without a plan, member of the right plan, member of another plan, expired member, canceled but still in the paid period, pending payment, team member, administrator.

## What must stay true

- Blocked means the text is absent from the response, not just hidden. Search the page source.
- The same visitor gets the same answer on every channel: page, blog list, archive, search, excerpt, feed, REST, sitemap, oEmbed, comments, page builder sections and WooCommerce.
- Access changes with the membership event, without the member signing out and in.
- Old un-migrated settings and per-post overrides still work next to new access rules.

## Cases people miss

- The page set as the Posts page, the front page, the shop page and a secondary loop.
- Whole-site restriction. The login, registration, My Account and checkout pages must stay reachable.
- Two rules matching one page, and a per-post override that disagrees with a rule.
- Custom message, redirect and embedded form actions, including a redirect loop.
- Drip: the moment before and after release, in a site timezone that is not UTC.
- WooCommerce: product page, direct add to cart, and Store API.
- Membership, content restriction and drip modules each switched off.

## Broke before

- Rules were not applied when the page was the Posts page (`549f0d368`).
- Rules did not stop a WooCommerce product purchase (`3f1c18158`).

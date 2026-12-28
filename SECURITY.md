# Security Policy

## Reporting a vulnerability

Do not report security problems in a public issue or pull request. Report them through the Patchstack Vulnerability Disclosure Program, which validates, triages and handles security reports: [Report a security vulnerability](https://patchstack.com/database/vdp/user-registration).

## System and scope

User Registration & Membership is a WordPress plugin. This policy covers registration and authentication, forms and account management, administrative and integration interfaces, file handling, content restriction, and the lifecycle of memberships, orders, and subscriptions. Review public, member, and administrator paths in the configurations that expose them, including legacy paths and scheduled jobs.

Review shared handlers in `includes/` and follow their callers into templates, blocks, builders, and modules. Payment paths span `modules/membership/`, `modules/stripe/`, `modules/paypal/`, and `modules/payment-history/`. Content access spans `modules/content-restriction/` and `modules/content-drip/`. Shared code listed in the Pro sync manifest (`.github/sync-file-list.yml`) remains in scope here. Confirm behavior that depends on a separate Pro or add-on implementation in that implementation before assigning reachability or impact.

Include the build, release, and repository-sync workflows under `.github/workflows/` when they can affect shipped code, published artifacts, or credentials.

## Trust boundaries

- Treat public AJAX parameters, browser requests from authenticated users, gateway returns, and inputs from integrations as untrusted. Check the intended account, resource, and action before reading private data or changing state. Use nonces for CSRF protection on applicable browser requests and enforce authorization independently.
- Require the appropriate WordPress capability and resource-level checks across AJAX, REST, and Abilities. Apply these checks to reads as well as writes, including member data, orders, settings, and access rules. Gate Application Password issuance and revocation by authorized actor and intended account.
- Trust a gateway event or payment status only after server-side verification. Verify REST webhook signatures and legacy PayPal IPN before acting. Browser returns and background jobs must confirm payment state through the appropriate gateway or verified event before granting access.
- Treat uploaded files, imported form definitions, remote API responses, and release artifacts as untrusted until validated for their intended use. A server-side callback, hook, or scheduled job can still process values originally supplied by an untrusted caller.

## Security invariants

### Accounts, sessions, and abuse controls

- Derive roles and writable profile fields from authorized server-side configuration. Require reauthentication or a purpose-built recovery flow for sensitive account changes. Bind password-reset, email-confirmation, and approval tokens to the intended account and purpose, enforce expiry where applicable, and prevent reuse after redemption.
- Enforce the configured approval, confirmation, and login requirements on every path that establishes a session. Bind session and pending-registration tokens to their intended subject and action and verify integrity before use. Permit legacy encrypted tokens only when the caller independently authenticates them. Keep user-derived transient identifiers inside their intended namespace.
- Apply enabled rate limits and CAPTCHA to the actions they protect, including alternate submission paths. Restrict nonce refresh to the actions exposed for refresh. Constrain post-login, account, membership, and integration redirects to destinations allowed for the flow.

### Forms, files, and data handling

- Validate imported form structure, settings, role assignments, and field types before persistence. Enforce authorization when exporting forms, reading submissions or analytics, sending test email, and rendering unpublished form, login, or email previews.
- Keep upload, move, download, and cleanup operations within the intended directory. Enforce the permitted file types and bind temporary files to the session or user authorized to claim them. Apply record-level authorization to private downloads.
- Use parameterized queries with request-derived values and constrain dynamic identifiers to known values. Escape values for their output context, including admin notices, email, builder widgets, and shortcode output. Treat smart-tag substitution values as data and prevent their evaluation as shortcodes or executable markup.
- Limit personal data and credentials in API responses, analytics, telemetry, diagnostic output, and logs to the purpose and authorized audience. Keep account-specific content and tokens out of shared caches and prevent reuse of authorization or session state across users or sites.

### Administration, integrations, and software updates

- Authorize settings, role, module, and bulk user changes against the affected objects. Where Abilities expose the same operation, enforce equivalent permissions and protected-user, role, and module rules. Restrict credential creation and exposure to the authorized connection flow.
- Gate plugin, add-on, and adapter installation or activation on the relevant WordPress capabilities and file-modification policy. Verify package origin and integrity as applicable. Constrain outbound requests and redirects to the destinations permitted for the integration, and keep credentials within the intended recipient boundary.
- Keep install and upgrade routines safe to retry. Preserve existing security settings and stored ownership across legacy migrations. Scope cleanup to the intended data and site, and require the configured opt-in before uninstall removes plugin data.
- Keep release, sync, and repository credentials confined to trusted workflow steps. Check whether pull request inputs, generated archives, or third-party actions can affect privileged jobs, distributed packages, or published artifacts.

### Content restriction

- When restriction applies, enforce the shared access decision for the requested resource, viewer, and site. Apply it to rendered pages, excerpts, REST items and collections, feeds, search results, comments, oEmbed, sitemaps, previews, and supported builder and WooCommerce integrations. Protect restricted content and any metadata that the configured rule is intended to withhold.
- Evaluate configured exceptions, legacy rules, and content drip delays. Preserve the documented allow behavior when restriction is disabled. Confirm the rule and module state before treating exposure as a bypass.
- Preserve the same member and site boundaries in integrations, including the Masteriyo course portal. Evaluate cache behavior when authorization depends on the viewer, request, or current restriction rule.

### Payments and membership

- Bind guest payment confirmation to the intended pending member session and order.
- Resolve the eligible plan, member, order, currency, and expected total from server-side records and rules. Validate coupon eligibility and calculate discounts, taxes, and quantities server-side. Bind verified payment to the intended order, member, gateway account and mode as applicable. A transaction may complete only one order.
- Grant paid access and membership roles only after the server establishes eligibility, such as a verified payment, an authorized trial, or a server-validated zero-cost checkout. Pending, declined, timed-out, and abandoned payments must never grant or upgrade paid access. Resolve role assignments server-side and enforce WordPress privilege limits.
- Make confirmed state transitions safe to retry across returns, webhooks, and reconciliation. Duplicate or out-of-order events must never create duplicate orders, extend access twice, or undo a newer valid state. Failed reconciliation windows must remain eligible for retry.
- Apply refund, dispute, and renewal rules to the associated order and subscription. Distinguish full refunds from partial refunds, lost disputes from inquiries, and recoverable renewal retries from terminal failure.
- Keep gateway secrets and credentials server-side. Prevent unauthorized disclosure of payment and member data through responses, invoices, and logs. Treat stored webhook payloads as sensitive.

## Deployment assumptions and limitations

- The default profile-picture and temporary-upload directories serve public images and previews by design. Confidential uploads require private storage and an authorized download path. Report confidential data placed in public storage, unsafe file handling, or executable uploads when reachable. Check the effective web-server rules before relying on generated Apache or IIS configuration. Nginx and custom upload locations require their own configuration. See [public upload storage](docs/security/public-uploads.md).
- Use the direct peer address by default. Consider forwarded IP headers only when the direct peer is a configured trusted proxy. Assess IP-based rate-limit findings against the enabled controls and the applicable proxy configuration. See [trusted proxies](docs/security/trusted-proxies.md) and [login rate limiting](docs/security/login-rate-limiting.md).

## Reportable findings and severity

Report reachable violations such as account takeover, unauthorized credentials or role grants, cross-account access, restricted content disclosure, unsafe uploads, unpaid access or upgrades, and forged or misapplied payment events. Explain which actor can reach the behavior, what configuration is required, which data or state is affected, and whether the impact persists or can be repeated. Use those facts to assess severity.

Check the relevant actor and state combinations. Include anonymous and pending users, ordinary members acting on their own and another member's records, privileged users, verified integrations, and background jobs where applicable. Compare fresh and upgraded installations, enabled and disabled features, and single-site and multisite behavior when the implementation differs. For state changes, account for failure, retry, and overlapping requests. Include build and release findings when an untrusted actor can influence a privileged step, access credentials, or alter a distributed artifact.

For implementation context, see the security boundary map and its references under `.agents/skills/ur-security/` in the source repository. That directory is not part of release packages. Regression tests describe intended behavior. Verify reachability and enforcement in the relevant entry point and service before concluding that a finding is present or that a control prevents it.

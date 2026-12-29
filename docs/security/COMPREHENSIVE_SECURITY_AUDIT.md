# Armely platform security assessment

**Status: incomplete; not a security certification.** This report describes
the repository and local evidence available to the reviewer, not the current
state of production. It accounts for every requested assessment area but does
not complete the requested review of every endpoint, form, privileged action,
database operation or integration. The route appendix is a static declaration
inventory, not an effective deployed route list. An area is marked fully
reviewed only when the stated scope was actually covered; missing evidence is
not evidence of safety.

Assessment date: 2026-12-27. The requested December 25 incident year has not
been independently confirmed. No application source, configuration, database
records, or external services were modified.

## Assessment approach and limitations

The assessment uses source inspection and locally available evidence. A public
route or a file under `public/` is a source-level exposure: actual production
reachability depends on deployment, web-server configuration and ingress
controls. Local `.env` values do not establish production configuration.
External infrastructure, identity-provider configuration, payment-provider
controls, production logs, database contents and live exploits were not tested.
Artisan and application tests were not run: application bootstrap can clear
compiled views and write cache/log files
([`AppServiceProvider.php:108`](../../app/Providers/AppServiceProvider.php#L108)),
and test behavior against the configured environment was not established.
The security-review workflow inspected only a clean change set and did not
perform the requested full-source assessment. A separate integrations review
was likewise limited to recent changes. Neither outcome supports a claim
that the corresponding application areas are free of vulnerabilities.

Avoid publishing raw customer data, access tokens, password-reset links, API
keys, credentials or application keys in this report. Existing prior reports
are historical evidence, not proof of current configuration or remediation.

## Immediate containment recommendations

These are recommendations for the responsible operators; none was applied by
this assessment.

1. Establish whether the UI preview proxy endpoints and maintenance scripts
   are reachable in production. Restrict or disable access at the ingress
   until they have been reviewed. Do not rely on an unlinked URL or a
   report-only content-security policy.
2. Restrict the store debug endpoint at the ingress and investigate whether
   diagnostic responses were exposed. Preserve relevant access and application
   logs without placing secrets or customer data in this document.
3. Check securely whether the historical default administrator account is
   present and whether its initial credential was ever used. Disable or rotate
   affected credentials through the normal incident-response process.
4. Verify production debug settings, effective headers, configured trusted
   proxies, administrator and maintenance access restrictions, and audit-log
   retention. Preserve incident evidence before changing any production state.
5. Credential-bearing local environment values appeared in an earlier tool
   result during this conversation. Treat the affected values as potentially
   exposed through session records; have the credential owner assess exposure
   and rotate or revoke them using the approved process. Values are
   intentionally omitted here. Their production validity is unverified.
6. Verify whether uploaded CVs are publicly served and whether affected
   payment and invoice-combining paths are enabled. Restrict exposure through
   approved operational procedures if confirmed, while preserving records for
   reconciliation and investigation.

## Source-confirmed preliminary findings

Severity reflects potential impact if the affected code is deployed and
reachable; it does not assert that production is exposed.

| ID | Severity | Finding and evidence | Impact and qualification |
|---|---|---|---|
| SEC-01 | High | The public UI preview and asset proxy accept caller-controlled HTTP(S) URLs and fetch them without restricting destination hosts or resolved IPs: [`routes/web.php:56`](../../routes/web.php#L56), [`routes/web.php:92`](../../routes/web.php#L92), [`routes/web.php:154`](../../routes/web.php#L154), [`routes/web.php:169`](../../routes/web.php#L169). | Server-side request forgery may expose HTTP services reachable from the application server, subject to network rules and upstream behavior. Restrict destinations and redirects, validate resolved addresses at connection time, and enforce outbound network policy. |
| SEC-02 | High | The preview returns remote HTML under the application origin: [`routes/web.php:200`](../../routes/web.php#L200), [`routes/web.php:232`](../../routes/web.php#L232), [`routes/web.php:393`](../../routes/web.php#L393). The configured CSP is report-only and permits inline scripts: [`SecurityHeaders.php:21`](../../app/Http/Middleware/SecurityHeaders.php#L21), [`SecurityHeaders.php:90`](../../app/Http/Middleware/SecurityHeaders.php#L90). | Attacker-controlled remote HTML may execute as the application origin when a victim opens a crafted preview link. Confirm effective production headers and isolate previews on a separate unprivileged origin; ingress containment is recommended meanwhile. |
| SEC-03 | Medium | An unauthenticated store debug route calls the supplier authentication service and returns exception messages and a stack trace: [`store/routes/api.php:34`](../../store/routes/api.php#L34). | Information disclosure and repeated upstream authentication attempts are possible if reachable. The earlier report rated this High; the source alone does not establish that the trace reveals credentials or other high-impact secrets, so its baseline severity is Medium. |
| SEC-04 | High | A migration creates an active super administrator with a hard-coded initial password when its conditions are met: [`2025_12_17_000002_ensure_default_admin.php:18`](../../database/migrations/2025_12_17_000002_ensure_default_admin.php#L18), [`2025_12_17_000002_ensure_default_admin.php:27`](../../database/migrations/2025_12_17_000002_ensure_default_admin.php#L27). | A deployment that ran the migration and still accepts the initial credential could be taken over. Whether such an account exists or the credential remains valid is unknown. |
| SEC-05 | High | Both standalone maintenance tools accept either application's active administrators and expose privileged maintenance operations: [`public/fix_storage.php:78`](../../public/fix_storage.php#L78), [`public/fix_storage.php:90`](../../public/fix_storage.php#L90), [`public/fix_storage.php:183`](../../public/fix_storage.php#L183), [`store/public/fix_storage.php:78`](../../store/public/fix_storage.php#L78). | If these files are reachable, an ordinary active admin in either application can obtain cross-application maintenance privileges, including deployment and migration operations. The tool uses a separate login and does not apply the regular login CAPTCHA or granular route authorization. Confirm the intended trust boundary and deployed accessibility. |
| SEC-06 | Medium | Maintenance authentication accepts a bearer secret in the query string: [`public/fix_storage.php:65`](../../public/fix_storage.php#L65), [`store/public/fix_storage.php:65`](../../store/public/fix_storage.php#L65). | URLs may persist in browser history and web/proxy logs. Exposure depends on the token being configured and used. Prefer short-lived privileged sessions and avoid credentials in URLs. |
| SEC-07 | Conditional | The local environment files have development and debug settings enabled; they are ignored by Git. See [`.gitignore:3`](../../.gitignore#L3) and [`store/.gitignore:3`](../../store/.gitignore#L3). | This is not a production finding without evidence of deployed settings. Verify production has debug disabled and confirm effective configuration, including cached settings. Never publish environment file contents. |
| SEC-08 | High | Payment checkout rejects paid invoices, while combining invoices changes the source invoices to `merged`: [`QuickBooksPaymentController.php:38`](../../store/app/Http/Controllers/QuickBooksPaymentController.php#L38), [`QuickBooksPaymentController.php:85`](../../store/app/Http/Controllers/QuickBooksPaymentController.php#L85), [`QuoteOrderInvoiceController.php:2247`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2247). | Merged or cancelled invoices may remain payable, risking duplicate or unintended payment. Confirm provider behavior and reproduce with isolated payment fakes before quantifying impact. Enforce an explicit server-side payable-state allowlist. |
| SEC-09 | High | A combined invoice is created without an order number, while the checkout quote lookup depends on order-number mapping: [`QuoteOrderInvoiceController.php:2226`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2226), [`QuickBooksPaymentController.php:190`](../../store/app/Http/Controllers/QuickBooksPaymentController.php#L190). | Combining may bypass quote-expiry checks. Verify with a controlled expired-quote scenario and retain constituent invoice/quote relationships when combining. |
| SEC-10 | High, conditional | Stripe verifies the webhook signature but the reviewed completed-session handler uses metadata to select invoices and mark them paid: [`StripeController.php:1167`](../../store/app/Http/Controllers/StripeController.php#L1167), [`StripeController.php:1184`](../../store/app/Http/Controllers/StripeController.php#L1184), [`StripeController.php:21`](../../store/app/Http/Controllers/StripeController.php#L21). | The reviewed handler does not reconcile payment status, amount, currency, customer and stored session against the current obligation before marking it paid. Impact requires a valid provider event and a mismatched or stale session; current checkout routes use the QuickBooks controller. Verify configured provider flows and test with signed fixtures. |
| SEC-11 | Medium | Checkout URLs may be reused and bulk checkout stores one URL on multiple invoices: [`QuickBooksPaymentService.php:34`](../../store/app/Services/QuickBooksPaymentService.php#L34), [`QuickBooksPaymentService.php:124`](../../store/app/Services/QuickBooksPaymentService.php#L124), [`QuickBooksPaymentService.php:193`](../../store/app/Services/QuickBooksPaymentService.php#L193). | An old URL may reflect an obsolete balance or a different invoice set. Impact depends on the configured provider and template. Bind a checkout session to the current obligation and invalidate stale sessions. |
| SEC-12 | Medium | Combining invoices creates the combined invoice and updates its source invoices separately: [`QuoteOrderInvoiceController.php:2165`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2165), [`QuoteOrderInvoiceController.php:2247`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2247). | Concurrent requests or a failure can produce duplicate combined obligations or partial state. Verify with isolated concurrency and failure tests; use a transaction, locking and idempotency. |
| SEC-13 | Medium | The store image fetcher checks the 10 MB limit after receiving the body: [`RemoteProductImageFetcher.php:79`](../../store/app/Services/RemoteProductImageFetcher.php#L79), [`RemoteProductImageFetcher.php:103`](../../store/app/Services/RemoteProductImageFetcher.php#L103). | Oversized or slow upstream responses can consume resources before rejection. The reviewed implementation also checks resolved destinations and redirects, pins addresses, blocks SVG, and rate-limits its public route. Enforce streaming limits and time/resource budgets. |
| SEC-14 | Medium | Quote validation does not require each product to exist or have a positive price, and does not specify upper bounds on items and quantities: [`QuoteOrderInvoiceController.php:858`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L858), [`QuoteOrderInvoiceController.php:900`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L900). | Invalid products may create zero-price lines or requests may consume excessive resources. Administrative approval limits direct financial impact. Verify supplier and fulfillment handling in isolated tests. |
| SEC-15 | Medium, operational | Customer cancellation updates local order state; confirmed orders can satisfy the cancellation predicate: [`Order.php:72`](../../store/app/Models/Order.php#L72), [`QuoteOrderInvoiceController.php:2299`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2299). | The reviewed path does not itself cancel the supplier order or issue a refund. Whether other workflows reconcile these states is unverified. |
| SEC-16 | High, conditional | Career applications place uploaded CVs on the public disk and generate a storage URL: [`HomeController.php:1039`](../../app/Http/Controllers/HomeController.php#L1039), [`HomeController.php:1117`](../../app/Http/Controllers/HomeController.php#L1117), [`config/filesystems.php:41`](../../config/filesystems.php#L41). | Applicants' personal information may be accessible to anyone with a URL if the public storage link is deployed. Actual production access is unverified. Store CVs privately and authorize each download. |
| SEC-17 | Medium | Several public email-triggering form routes do not declare route-level throttles, including readiness, resource requests, blog downloads and newsletter subscription: [`routes/web.php:429`](../../routes/web.php#L429), [`routes/web.php:445`](../../routes/web.php#L445), [`routes/web.php:512`](../../routes/web.php#L512), [`routes/web.php:543`](../../routes/web.php#L543). The readiness handler validates and sends notifications: [`DataReadinessLeadController.php:17`](../../app/Http/Controllers/DataReadinessLeadController.php#L17), [`DataReadinessLeadController.php:41`](../../app/Http/Controllers/DataReadinessLeadController.php#L41). | Direct submission can create email and resource-abuse risk. Other forms have honeypot or CAPTCHA controls; global middleware and upstream limits are not established. Apply server-side per-source and per-recipient limits, bot protection and monitoring. |
| SEC-18 | Medium | Readiness scoring accepts an integer and an array without specific score bounds or array-element constraints: [`DataReadinessLeadController.php:19`](../../app/Http/Controllers/DataReadinessLeadController.php#L19), [`DataReadinessLeadController.php:41`](../../app/Http/Controllers/DataReadinessLeadController.php#L41). | Forged scores or oversized/unexpected structures can affect stored reports and resource use. This is input-integrity/availability risk; impact depends on request-size limits and downstream use. |

## Architecture overview

```mermaid
flowchart LR
    Visitor[Visitor / browser] --> Main[Corporate Laravel application]
    Visitor --> Store[Store Laravel application]
    Main --> MainDB[(Corporate database)]
    Store --> StoreDB[(Store database)]
    Main --> Mail[Mail and third-party integrations]
    Store --> Mail
    Store --> Payment[Stripe]
    Store --> Supplier[Supplier integration]
    Main --> Preview[UI preview proxy]
    Preview --> Remote[Caller-selected HTTP service]
    Admin[Administrators] --> Main
    Admin --> Store
    Admin --> Maintenance[Standalone maintenance scripts]
```

The applications have separate source trees and may be deployed under one
origin or separately; actual ingress and database topology require production
verification. The diagram does not imply network isolation or an established
trust relationship.

## Assessment coverage

The following is a work-in-progress coverage ledger, not a declaration that all
individual endpoints or forms have been reviewed.

| Area | Status | Outstanding evidence |
|---|---|---|
| Application discovery and architecture | Partial | Confirm deployed services and all entry points. |
| Corporate website and public assets | Partial | Complete page, redirect and static-file coverage. |
| Public forms and newsletter | Partial | Trace each form and handler; verify external email and spam controls. |
| Customer registration and approval | Partial | Verify all state transitions and negative tests. |
| Customer and administrator authentication | Partial | Verify all guards, reset and session behavior. |
| Authorization and data isolation | Partial | Verify individual resource ownership and privilege checks. |
| Store catalog, pricing, cart and checkout | Partial | Verify server-side calculations and all order flows. |
| Payments, shipping, orders and invoices | Partial | Verify replay, totals, ownership and production provider settings. |
| Administrative portals | Partial | Verify each privileged action and effective permissions. |
| APIs, uploads, AI, messaging and integrations | Partial | Complete endpoint-level and outbound-fetch analysis. |
| Database schemas and security | Partial | Verify database privileges, encryption, backups and constraints. |
| Logging, monitoring and incident response | Partial | Obtain authoritative production and identity-provider evidence. |
| December 25 registrations | Not verified | Confirm incident year and obtain correlated production evidence. |
| Automated security tests | Partial | Inventory existing tests and identify gaps. |
| Dependencies | Not verified | Assess locked and deployed versions against current advisories. |
| Production infrastructure and operations | Not verified | Verify TLS, ingress, firewall, bot controls and hosting configuration. |

## Controls observed in source

These are narrowly scoped source observations, not end-to-end proofs.

- Store registration validates submitted account fields, requires a
  reCAPTCHA response and creates a pending user with a server-selected role:
  [`AuthController.php:279`](../../store/app/Http/Controllers/AuthController.php#L279),
  [`AuthController.php:318`](../../store/app/Http/Controllers/AuthController.php#L318).
  Verification and approval behavior must also be tested across all paths.
- Store customer route groups use Sanctum and the active-user middleware;
  admin groups additionally use the admin-role middleware:
  [`store/routes/api.php:115`](../../store/routes/api.php#L115),
  [`store/routes/api.php:195`](../../store/routes/api.php#L195),
  [`store/bootstrap/app.php:17`](../../store/bootstrap/app.php#L17).
  Individual ownership and permission checks still require review.
- Reviewed cart writes are user-scoped, revision-checked and rehydrate product
  data on the server: [`CartController.php:30`](../../store/app/Http/Controllers/CartController.php#L30).
  Reviewed quote, order and invoice reads include user scoping, and direct
  customer quote conversion is denied:
  [`QuoteOrderInvoiceController.php:820`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L820),
  [`QuoteOrderInvoiceController.php:1812`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L1812),
  [`QuoteOrderInvoiceController.php:2069`](../../store/app/Http/Controllers/QuoteOrderInvoiceController.php#L2069).
- Stripe signature verification exists, but signature verification alone
  does not establish payment reconciliation: SEC-10.
- The store image proxy has public-address and redirect checks:
  [`PublicImageHostResolver.php:14`](../../store/app/Support/PublicImageHostResolver.php#L14),
  [`RemoteProductImageFetcher.php:67`](../../store/app/Services/RemoteProductImageFetcher.php#L67).
  Its streaming limit remains an issue under SEC-13.
- Main-site event registration routes explicitly declare 10/minute
  throttling, and the reviewed form and handler include CSRF and bot-related
  controls: [`routes/web.php:563`](../../routes/web.php#L563),
  [`EventRegistrationController.php:76`](../../app/Http/Controllers/EventRegistrationController.php#L76).
- Main admin login and reset request routes declare throttling and reCAPTCHA,
  while protected routes use the admin middleware and administrator
  management includes a super-admin middleware:
  [`routes/web.php:724`](../../routes/web.php#L724),
  [`routes/web.php:743`](../../routes/web.php#L743),
  [`routes/web.php:870`](../../routes/web.php#L870).

## Discovered public forms and submission endpoints

This is a **partial, source-based inventory**, not proof that all embedded,
dynamic, administrative or store forms were found. Web forms reviewed by the
corporate-form reviewer include CSRF tokens, but runtime middleware and
frontend bypass behavior were not tested. Source route declarations do not
prove that global or upstream throttling is absent. A question mark means the
relevant data flow, destination or protection was not verified.

| Page or form | Endpoint and handler evidence | Storage or integration observed | Controls and gaps |
|---|---|---|---|
| Contact | [`/contact`](../../routes/web.php#L429); [form](../../resources/views/contact/index.blade.php#L295) | Notification mail; complete storage lifecycle unverified | Handler has bot checks; no explicit route throttle. |
| Newsletter | [`/newsletter/subscribe`](../../routes/web.php#L430); [footer form](../../resources/views/partials/footer.blade.php#L50) | Subscriber/admin email; complete mailing lifecycle unverified | Checked honeypot; no explicit route throttle. Double opt-in and bulk-mail authorization not established. |
| Data readiness | [`/data-readiness/submit`](../../routes/web.php#L445); [popup](../../resources/views/partials/ai-readiness-popup.blade.php#L658) | Persistence and admin/user notifications | Validation and CSRF token; no handler CAPTCHA/honeypot identified; see SEC-17 and SEC-18. |
| Service consultation | [`/submit-consultation`](../../routes/web.php#L471); [shared form](../../resources/views/partials/service-contact-form.blade.php#L354) | Notification mail; storage and retention unverified | Bot checks observed; no explicit route throttle. |
| Case-study lead | [`/case-studies/lead`](../../routes/web.php#L504); [example form](../../resources/views/case-studies/show.blade.php#L2278) | Storage and integration details not fully verified | Bot checks observed; no explicit route throttle. |
| Resource / whitepaper request | [request routes](../../routes/web.php#L512); [form](../../resources/views/resources/show.blade.php#L595) | Mail to submitted address | Ordinary contact validation; no explicit route throttle; delivery ownership unverified. |
| Blog download request | [request route](../../routes/web.php#L543); [form](../../resources/views/blog/index.blade.php#L1013) | Mail to submitted address | Ordinary contact validation; no explicit route throttle. |
| Event and private-event registration | [registration routes](../../routes/web.php#L563); [example form](../../resources/views/events/sovereign-data-cloud-registration.blade.php#L45) | Handler persistence and notification details need full tracing | Explicit 10/minute throttle, CSRF, honeypot and reCAPTCHA in reviewed path. |
| Mela security-document request | [request routes](../../routes/web.php#L604); [form](../../resources/views/legal/mela-security-and-compliance.blade.php#L78) | Full destination and delivery lifecycle unverified | Explicit 10/minute throttle; other controls need full tracing. |
| Job application / CV upload | [`/applications`](../../routes/web.php#L709); [form](../../resources/views/company/job-board.blade.php#L145) | CV uploaded to public disk; notification mail | PDF and size validation, bot checks; see SEC-16 and SEC-17. |
| Corporate admin login and password reset | [auth routes](../../routes/web.php#L724) | Admin authentication and reset storage; mail integration | Declared throttling and reCAPTCHA on login and reset request. Reset and session lifecycle not fully verified. |
| Store customer registration / sign-in / reset | [auth routes](../../store/routes/api.php#L51); [registration form](../../store/resources/js/views/auth/Register.vue#L20) | Store user/company records, activation and mail | Registration CAPTCHA, pending status and server-selected role observed. No explicit registration route-level throttle; effective global limit unverified. |
| Store cart / quote / payment | [route groups](../../store/routes/api.php#L115) | Cart, quote, order and invoice records and payment provider | Sanctum and active-user groups; see SEC-08 through SEC-15. Complete SPA form and submission inventory unverified. |
| Other admin, account-profile, attachment and upload forms | [corporate admin routes](../../routes/web.php#L743), [store API routes](../../store/routes/api.php#L178) | Multiple destinations; individual traces incomplete | Not individually inventoried or fully assessed. |

Server-side validation, abuse controls, ownership, database writes and
integrations have **not** been traced end-to-end for every form above. Those
remaining traces and the undiscovered-form search are required before this
inventory can be called complete.

## Local incident evidence

The supplied date does not specify a year or timezone. December 25, 2026 is
the most recent occurrence relative to the assessment date, but has not been
confirmed as the incident date. A metadata and timestamp scan found no
December 25 timestamped entry starts in the available local main-app log
files and no files in the local store log directory. The local main log
entries inspected for timestamps span May 25 to November 17, 2026; the
counts cover recognizable timestamp-prefixed entries, not all possible events.
This does not establish whether the incident occurred, whether any account
accessed protected data, or whether the production logs exist elsewhere.
No database records, live systems or raw personal data were inspected.

| Incident question | Conclusion from available evidence | Evidence needed |
|---|---|---|
| Were the registrations created? | Not determinable. | Production registration records and application/access logs for the confirmed incident window. |
| Were accounts verified, approved or signed in? | Not determinable. | Activation, approval, login, token and session records. |
| Were roles, company association or protected fields changed? | Not determinable. | Before/after account records, administrator activity and database audit events. |
| Were customer data or protected functions accessed? | Not determinable. | Correlated authenticated request, resource-access, export and administrative audit logs. |
| Were notifications or payments triggered? | Not determinable. | Relevant mail-provider and payment-provider event records. |

### Logging capability and gaps

The available local log coverage does not include the requested incident
window. Main application activity middleware is conditionally enabled based
on configuration ([`bootstrap/app.php:22`](../../bootstrap/app.php#L22));
its effective production state and whether it records the events required
above have not been verified. Successful main admin logins and logouts have
registered event listeners
([`AppServiceProvider.php:63`](../../app/Providers/AppServiceProvider.php#L63)).
Logging configuration, tamper resistance, retention, alerting, access, and
coverage of failures and resource reads must be checked in production.
Do not infer that the lack of local evidence means no incident occurred.

## Existing test evidence and limits

Tests were inventoried, not executed. Main-app tests cover portions of admin
authentication, rate limiting, reset tokens, reCAPTCHA, signed downloads,
event registration and report-only CSP:
[`AdminSecurityTest.php:18`](../../tests/Feature/AdminSecurityTest.php#L18),
[`AdminLoginRecaptchaTest.php:51`](../../tests/Feature/AdminLoginRecaptchaTest.php#L51),
[`ResourceDownloadTest.php:92`](../../tests/Feature/ResourceDownloadTest.php#L92),
[`EventRegistrationTest.php:22`](../../tests/Feature/EventRegistrationTest.php#L22),
[`SecurityHeadersTest.php:9`](../../tests/Feature/SecurityHeadersTest.php#L9).
The event tests enable a CAPTCHA bypass:
[`EventRegistrationTest.php:19`](../../tests/Feature/EventRegistrationTest.php#L19).

Store tests cover portions of CAPTCHA rejection, account management, image
proxy address filtering, chat-attachment ownership and executable upload
rejection:
[`LoginRecaptchaTest.php:78`](../../store/tests/Feature/LoginRecaptchaTest.php#L78),
[`AdminAccountManagementTest.php:50`](../../store/tests/Feature/AdminAccountManagementTest.php#L50),
[`ImageProxyTest.php:37`](../../store/tests/Feature/ImageProxyTest.php#L37),
[`AssistantChatHardeningTest.php:1187`](../../store/tests/Feature/AssistantChatHardeningTest.php#L1187).
The image tests mock DNS resolution and do not establish production cURL
address-pinning behavior against DNS rebinding. Additional scenarios are
listed below; absence from this inventory is not proof that no test exists.

## Dependencies

Both applications have separate Composer manifests and lockfiles. The earlier
[`docs/SECURITY_AUDIT.md`](../SECURITY_AUDIT.md) records a historical
Composer advisory result; it is not evidence of the current advisory set,
installed production dependencies, or exploitability. No current online
advisory lookup or dependency installation was performed. An authorized
operator should assess both lockfiles and actual deployment artifacts against
current advisories without disclosing environment secrets.

## Prioritized remediation roadmap

1. **Contain and preserve evidence.** Restrict the preview proxies, public
   supplier debug route and standalone maintenance tools at the ingress;
   verify default administrator credentials; preserve relevant logs and
   investigate exposure. This is an operator recommendation, not an action
   taken by this assessment.
2. **Remove underlying trust-boundary failures.** Isolate or remove remote
   HTML previews; restrict outbound HTTP destinations and redirects; eliminate
   hard-coded credentials and public diagnostics; separate maintenance
   privileges from application administration.
3. **Harden consistently.** Define common policies for validation, bot
   protection, throttling, role and object authorization, audit events,
   sensitive-data redaction, upload safety and outgoing HTTP. Because these are
   separate Laravel applications, use a versioned shared package or a
   consistently tested policy contract rather than requiring one
   application's runtime to load the other's source. Keep per-application
   configuration and enforcement explicit.
4. **Regression-test in an isolated environment.** Test the matrix below
   against both apps with fake integrations and isolated test databases; do
   not send messages or mutate production records.
5. **Monitor continuously.** Ship structured audit and security events to
   protected centralized storage; alert on repeated login/reset attempts,
   account and role changes, unusual administrative actions, proxy abuse and
   outbound failures. Set retention and access controls with incident owners.

## Security test scenarios to verify or add

These are recommended scenarios, not claims that a test is absent or has
passed. The existing-test inventory is being consolidated separately.

- Unauthenticated requests and low-privilege accounts cannot access admin
  actions, modify roles, approve companies, or impersonate another customer.
- Registration rejects forged role, company, status and verification fields;
  pending, suspended and unverified users cannot use restricted operations.
- Every customer-owned quote, order, invoice, file, chat and cart enforces
  ownership on read, write, download, cancellation and related side effects.
- Mutating browser endpoints reject missing or invalid CSRF tokens where
  session authentication is used; API authentication and token revocation
  behave as intended.
- Per-account and per-IP limits behave correctly across instances; CAPTCHA
  failure, missing configuration and direct endpoint submissions are
  handled safely.
- Item price, discount, shipping, tax and total are calculated or authorized
  on the server; manipulating client-supplied values cannot reduce charges.
- Webhooks reject missing or invalid signatures, incorrect amounts and
  currency, replayed events and duplicate fulfillment; test with provider
  fakes rather than live payments.
- Outbound fetches reject private, loopback and link-local destinations,
  unsafe redirects, DNS rebinding and oversized responses; remote HTML cannot
  execute with privileged application-origin access.
- Uploads reject dangerous content, traversal and oversized files; downloads
  enforce authorization and safe response headers.
- Password reset and activation tokens expire and cannot be replayed;
  account changes revoke the intended sessions and are audited.
- Sensitive logs and error responses do not disclose secrets or unnecessary
  personal information. Test failures must be visible to operators.

## Production and incident evidence needed

For December 25, first confirm the year, timezone and affected accounts using
an authorized incident channel. Preserve immutable copies and chain-of-custody
metadata for load balancer/WAF and web access logs, application and
authentication audit logs, user and company state-change histories, token and
session events, mail delivery events, database audit records, identity-provider
logs and relevant third-party events. Correlate timestamps, request IDs and
account identifiers in a restricted environment. Do not copy raw personal
data, tokens or passwords into this report. Absence of a local log is not
proof that access or changes did not occur.

Production verification must independently cover effective `APP_DEBUG` and
environment values, secret and key rotation, TLS and HSTS, host and trusted
proxy configuration, WAF and firewall rules, rate-limiter backing stores,
CAPTCHA provider settings, network egress controls, account permissions,
database least privilege and backups, logging retention, deployment artifacts,
and third-party webhook/provider settings.

## Work still required to complete the assessment

- Resolve the static route declarations into the actual deployed route and
  middleware inventory. Assess authentication, authorization, validation and
  limits for every resolved endpoint.
- Discover and trace every corporate and store form, including dynamic,
  administrative and modal forms, through submission, middleware, controller,
  persistence and integrations. The form inventory above is incomplete.
- Complete source review and isolated negative tests for account lifecycles,
  role and company boundaries, AI and messaging, all payment flows, database
  constraints, secrets handling and every privileged action.
- Obtain authorized production evidence and correlate the confirmed incident
  window; validate infrastructure and current dependency advisories.
- Review and verify each proposed finding and its potential impact with
  isolated test fixtures before considering the vulnerability register final.


## Static route declaration inventory

This inventory lists 468 lexical route declarations from the four application route files. Group prefixes and middleware are shown by the scope key below; declarations are not necessarily resolved endpoint URLs. Conditional branches, loops, redirects, match expansion, duplicate or overridden routes, framework/package routes, cached routes, and deployed configuration require runtime verification. Closure bodies and their trailing middleware are abbreviated; follow the source link. Authentication, authorization, validation and effective rate limits have not been independently assessed for every row. An omitted route-local control is not evidence that no global control exists.

| Source | Route declaration (local action and middleware) | Scope |
|---|---|---|
| [`routes\web.php:37`](../../routes/web.php#L37) | `Route::get('/', [HomeController::class, 'index'])->name('home');` | S01 |
| [`routes\web.php:38`](../../routes/web.php#L38) | `Route::view('/mela-meeting-assistant/help', 'help.help')->name('help');` | S01 |
| [`routes\web.php:42`](../../routes/web.php#L42) | `Route::get('/activate-account', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:49`](../../routes/web.php#L49) | `Route::get('/ui-responsiveness', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:56`](../../routes/web.php#L56) | `Route::get('/ui-responsiveness/proxy-asset', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:154`](../../routes/web.php#L154) | `Route::get('/ui-responsiveness/proxy', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:404`](../../routes/web.php#L404) | `Route::redirect('/index', '/', 301);` | S01 |
| [`routes\web.php:405`](../../routes/web.php#L405) | `Route::redirect('/home', '/', 301);` | S01 |
| [`routes\web.php:406`](../../routes/web.php#L406) | `Route::redirect('/home/', '/', 301);` | S01 |
| [`routes\web.php:407`](../../routes/web.php#L407) | `Route::redirect('/index.php', '/', 301);` | S01 |
| [`routes\web.php:408`](../../routes/web.php#L408) | `Route::redirect('/index.html', '/', 301);` | S01 |
| [`routes\web.php:411`](../../routes/web.php#L411) | `Route::redirect('/products', '/services', 301);` | S01 |
| [`routes\web.php:412`](../../routes/web.php#L412) | `Route::redirect('/case-study', '/case-studies', 301);` | S01 |
| [`routes\web.php:413`](../../routes/web.php#L413) | `Route::redirect('/case_study', '/case-studies', 301);` | S01 |
| [`routes\web.php:414`](../../routes/web.php#L414) | `Route::redirect('/case study', '/case-studies', 301);` | S01 |
| [`routes\web.php:416`](../../routes/web.php#L416) | `Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.xml');` | S01 |
| [`routes\web.php:417`](../../routes/web.php#L417) | `Route::get('/sitemap-index.xml', [SitemapController::class, 'sitemapIndex'])->name('sitemap.index');` | S01 |
| [`routes\web.php:418`](../../routes/web.php#L418) | `Route::get('/blog-sitemap.xml', [SitemapController::class, 'blog'])->name('blog.sitemap.xml');` | S01 |
| [`routes\web.php:419`](../../routes/web.php#L419) | `Route::get('/services-sitemap.xml', [SitemapController::class, 'services'])->name('services.sitemap.xml');` | S01 |
| [`routes\web.php:420`](../../routes/web.php#L420) | `Route::get('/industries-sitemap.xml', [SitemapController::class, 'industries'])->name('industries.sitemap.xml');` | S01 |
| [`routes\web.php:421`](../../routes/web.php#L421) | `Route::get('/partners-sitemap.xml', [SitemapController::class, 'partners'])->name('partners.sitemap.xml');` | S01 |
| [`routes\web.php:422`](../../routes/web.php#L422) | `Route::get('/customer-stories-sitemap.xml', [SitemapController::class, 'customerStories'])->name('customer-stories.sitemap.xml');` | S01 |
| [`routes\web.php:424`](../../routes/web.php#L424) | `Route::redirect('/sitemap_index.xml', '/sitemap-index.xml', 301);` | S01 |
| [`routes\web.php:425`](../../routes/web.php#L425) | `Route::redirect('/page-sitemap.xml', '/sitemap-index.xml', 301);` | S01 |
| [`routes\web.php:426`](../../routes/web.php#L426) | `Route::redirect('/post-sitemap.xml', '/blog-sitemap.xml', 301);` | S01 |
| [`routes\web.php:427`](../../routes/web.php#L427) | `Route::get('/contact', [HomeController::class, 'contact'])->name('contact');` | S01 |
| [`routes\web.php:428`](../../routes/web.php#L428) | `Route::get('/announcements', [HomeController::class, 'announcements'])->name('announcements');` | S01 |
| [`routes\web.php:429`](../../routes/web.php#L429) | `Route::post('/contact', [HomeController::class, 'submitContact'])->name('contact.submit');` | S01 |
| [`routes\web.php:430`](../../routes/web.php#L430) | `Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->name('newsletter.subscribe');` | S01 |
| [`routes\web.php:431`](../../routes/web.php#L431) | `Route::get('/newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribe'])->name('newsletter.unsubscribe');` | S01 |
| [`routes\web.php:432`](../../routes/web.php#L432) | `Route::get('/newsletter/admin-unsubscribe', [NewsletterController::class, 'unsubscribeAdmin']) ->middleware('signed') ->name('newsletter.admin.unsubscribe');` | S01 |
| [`routes\web.php:435`](../../routes/web.php#L435) | `Route::get('/newsletter/unsubscribed', [NewsletterController::class, 'unsubscribeConfirmation']) ->name('newsletter.unsubscribe.confirmation');` | S01 |
| [`routes\web.php:437`](../../routes/web.php#L437) | `Route::get('/services/invoicelens', [HomeController::class, 'invoiceLens'])->name('invoice-lens');` | S01 |
| [`routes\web.php:438`](../../routes/web.php#L438) | `Route::redirect('/services/invoice-lens', '/services/invoicelens', 301);` | S01 |
| [`routes\web.php:439`](../../routes/web.php#L439) | `Route::redirect('/invoice-lens', '/services/invoicelens', 301);` | S01 |
| [`routes\web.php:441`](../../routes/web.php#L441) | `Route::get('/contact/thank-you', [HomeController::class, 'contactThankYou']) ->middleware(\App\Http\Middleware\ContactSubmissionMiddleware::class) ->name('contact.thank-you');` | S01 |
| [`routes\web.php:445`](../../routes/web.php#L445) | `Route::post('/data-readiness/submit', [DataReadinessLeadController::class, 'submit'])->name('data-readiness.submit');` | S01 |
| [`routes\web.php:448`](../../routes/web.php#L448) | `Route::get('/services', [ServicesController::class, 'index'])->name('services');` | S01 |
| [`routes\web.php:449`](../../routes/web.php#L449) | `Route::view('/services/assessments', 'services.assessments_blade')->name('assessments');` | S01 |
| [`routes\web.php:450`](../../routes/web.php#L450) | `Route::redirect('/assessments', '/services/assessments', 301);` | S01 |
| [`routes\web.php:451`](../../routes/web.php#L451) | `Route::redirect('/services/sql-server', '/services/sql-data-warehousing', 301);` | S01 |
| [`routes\web.php:452`](../../routes/web.php#L452) | `Route::get('/services/{name}', [HomeController::class, 'serviceDetails'])->name('services.show');` | S01 |
| [`routes\web.php:454`](../../routes/web.php#L454) | `Route::view('/solutions/protective-order-digitization', 'solutions.protective-order')->name('protective-order-solution');` | S01 |
| [`routes\web.php:455`](../../routes/web.php#L455) | `Route::redirect('/protective-order-solution', '/solutions/protective-order-digitization', 301);` | S01 |
| [`routes\web.php:458`](../../routes/web.php#L458) | `Route::get('/service-details', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:466`](../../routes/web.php#L466) | `Route::get('/service-details/{name}', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:471`](../../routes/web.php#L471) | `Route::post('/submit-consultation', [HomeController::class, 'submitConsultation'])->name('submit-consultation');` | S01 |
| [`routes\web.php:498`](../../routes/web.php#L498) | `Route::get('/' . $legacyServicePath, function () use ($serviceSlug) { return redirect()->route('services.show', ['name' => ServiceUrl::canonicalSlug($serviceSlug) ?: $serviceSlug], 301); });` | S01 |
| [`routes\web.php:503`](../../routes/web.php#L503) | `Route::get('/case-studies', [CaseStudiesController::class, 'index'])->name('case-studies.index');` | S01 |
| [`routes\web.php:504`](../../routes/web.php#L504) | `Route::post('/case-studies/lead', [CaseStudiesController::class, 'submitLead'])->name('case-studies.lead.submit');` | S01 |
| [`routes\web.php:505`](../../routes/web.php#L505) | `Route::get('/case-studies/access/{caseStudy}', [CaseStudiesController::class, 'accessCaseStudy'])->name('case-studies.access');` | S01 |
| [`routes\web.php:506`](../../routes/web.php#L506) | `Route::get('/white-papers/access/{paper}', [CaseStudiesController::class, 'accessWhitePaper'])->name('white-papers.access');` | S01 |
| [`routes\web.php:507`](../../routes/web.php#L507) | `Route::get('/white-papers/view/{slug}', [ResourceController::class, 'show'])->name('white-papers.view');` | S01 |
| [`routes\web.php:508`](../../routes/web.php#L508) | `Route::get('/resources', fn () => abort(404))->name('resources.index');` | S01 |
| [`routes\web.php:509`](../../routes/web.php#L509) | `Route::redirect('/Resources', '/resources', 301);` | S01 |
| [`routes\web.php:510`](../../routes/web.php#L510) | `Route::redirect('/Resources/', '/resources', 301);` | S01 |
| [`routes\web.php:511`](../../routes/web.php#L511) | `Route::get('/whitepapers/{slug}', [ResourceController::class, 'show'])->name('whitepapers.show');` | S01 |
| [`routes\web.php:512`](../../routes/web.php#L512) | `Route::post('/whitepapers/{slug}/request', [ResourceController::class, 'requestResource'])->name('whitepapers.request');` | S01 |
| [`routes\web.php:513`](../../routes/web.php#L513) | `Route::get('/whitepapers/{slug}/download', [ResourceController::class, 'download'])->name('whitepapers.download');` | S01 |
| [`routes\web.php:514`](../../routes/web.php#L514) | `Route::post('/resources/{slug}/request', [ResourceController::class, 'requestResource'])->name('resources.request');` | S01 |
| [`routes\web.php:515`](../../routes/web.php#L515) | `Route::get('/resources/{slug}/download', [ResourceController::class, 'download'])->name('resources.download');` | S01 |
| [`routes\web.php:516`](../../routes/web.php#L516) | `Route::get('/resources/{slug}', [ResourceController::class, 'show'])->name('resources.show');` | S01 |
| [`routes\web.php:517`](../../routes/web.php#L517) | `Route::get('/case_docs/{file}', [CaseStudiesController::class, 'legacyCaseDoc']) ->where('file', '.*') ->name('case-studies.legacy-doc');` | S01 |
| [`routes\web.php:520`](../../routes/web.php#L520) | `Route::get('/white_paper_docs/{file}', [CaseStudiesController::class, 'legacyWhitePaperDoc']) ->where('file', '.*') ->name('white-papers.legacy-doc');` | S01 |
| [`routes\web.php:523`](../../routes/web.php#L523) | `Route::get('/case-studies/{slug}', [CaseStudiesController::class, 'showCaseStudy'])->name('case-studies.show');` | S01 |
| [`routes\web.php:525`](../../routes/web.php#L525) | `Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');` | S01 |
| [`routes\web.php:526`](../../routes/web.php#L526) | `Route::get('/blog/{blog}', [BlogController::class, 'show']) ->where('blog', '[^/]+') ->name('blog.show');` | S01 |
| [`routes\web.php:529`](../../routes/web.php#L529) | `Route::get('/blog.php', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:537`](../../routes/web.php#L537) | `Route::get('/blogs/{blog?}', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:542`](../../routes/web.php#L542) | `Route::post('/blog/{blogId}/increment-clicks', [BlogController::class, 'incrementClicks'])->name('blog.increment-clicks');` | S01 |
| [`routes\web.php:543`](../../routes/web.php#L543) | `Route::post('/blog/{blogId}/request-download', [BlogController::class, 'requestDownload'])->name('blog.request-download');` | S01 |
| [`routes\web.php:544`](../../routes/web.php#L544) | `Route::get('/blog/{blogId}/download-pdf', [BlogController::class, 'downloadPdf'])->name('blog.download-pdf');` | S01 |
| [`routes\web.php:545`](../../routes/web.php#L545) | `Route::get('/all-partners', [HomeController::class, 'allPartners'])->name('partners.index');` | S01 |
| [`routes\web.php:546`](../../routes/web.php#L546) | `Route::get('/all-partners/{slug}', [HtmlPageController::class, 'show']) ->where('slug', '^(aws\|snowflake\|microsoft\|redhat\|cisco\|guardz\|td-synnex\|td\|veeam)$') ->name('partners.show');` | S01 |
| [`routes\web.php:551`](../../routes/web.php#L551) | `Route::get('/partners/{slug}', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:561`](../../routes/web.php#L561) | `Route::get('/events', [HomeController::class, 'events'])->name('events.index');` | S01 |
| [`routes\web.php:564`](../../routes/web.php#L564) | `Route::get('/events/sovereign-data-cloud-executive-briefing/register', [EventRegistrationController::class, 'create']) ->name('events.sovereign-data-cloud.register');` | S01 |
| [`routes\web.php:566`](../../routes/web.php#L566) | `Route::post('/events/sovereign-data-cloud-executive-briefing/register', [EventRegistrationController::class, 'store']) ->middleware('throttle:10,1') ->name('events.sovereign-data-cloud.register.store');` | S01 |
| [`routes\web.php:569`](../../routes/web.php#L569) | `Route::get('/private-events/{slug}/register', [EventRegistrationController::class, 'createPrivate']) ->name('events.private.register');` | S01 |
| [`routes\web.php:571`](../../routes/web.php#L571) | `Route::post('/private-events/{slug}/register', [EventRegistrationController::class, 'storePrivate']) ->middleware('throttle:10,1') ->name('events.private.register.store');` | S01 |
| [`routes\web.php:574`](../../routes/web.php#L574) | `Route::get('/event-emails/unsubscribe/{token}', [EventRegistrationController::class, 'unsubscribe']) ->middleware('signed') ->name('events.emails.unsubscribe');` | S01 |
| [`routes\web.php:578`](../../routes/web.php#L578) | `Route::get('/company', [HomeController::class, 'company'])->name('company.index');` | S01 |
| [`routes\web.php:579`](../../routes/web.php#L579) | `Route::view('/clients', 'clients.index')->name('clients.index');` | S01 |
| [`routes\web.php:580`](../../routes/web.php#L580) | `Route::get('/career', [HomeController::class, 'career'])->name('career.index');` | S01 |
| [`routes\web.php:582`](../../routes/web.php#L582) | `Route::get('/customer-stories', [HomeController::class, 'customerStories'])->name('customer-stories.index');` | S01 |
| [`routes\web.php:583`](../../routes/web.php#L583) | `Route::get('/customer-stories/{story}', [HomeController::class, 'customerStoryShow']) ->whereNumber('story') ->name('customer-stories.show');` | S01 |
| [`routes\web.php:586`](../../routes/web.php#L586) | `Route::get('/social-impact', [HomeController::class, 'socialImpact'])->name('social-impact.index');` | S01 |
| [`routes\web.php:587`](../../routes/web.php#L587) | `Route::get('/privacy-policy', [HomeController::class, 'privacyPolicy'])->name('privacy-policy');` | S01 |
| [`routes\web.php:588`](../../routes/web.php#L588) | `Route::get('/support', [HomeController::class, 'support'])->name('support');` | S01 |
| [`routes\web.php:590`](../../routes/web.php#L590) | `Route::get('/visit/geoip', [\App\Http\Controllers\VisitController::class, 'geoip'])->name('visit.geoip');` | S01 |
| [`routes\web.php:591`](../../routes/web.php#L591) | `Route::get('/visit/ipapi', [\App\Http\Controllers\VisitController::class, 'ipapi'])->name('visit.ipapi');` | S01 |
| [`routes\web.php:592`](../../routes/web.php#L592) | `Route::get('/visit/cloudflare', [\App\Http\Controllers\VisitController::class, 'cloudflare'])->name('visit.cloudflare');` | S01 |
| [`routes\web.php:593`](../../routes/web.php#L593) | `Route::get('/social-impact-details/{secure_id}', [HomeController::class, 'socialImpactDetails'])->name('social-impact-details');` | S01 |
| [`routes\web.php:594`](../../routes/web.php#L594) | `Route::get('/industries', [HomeController::class, 'industries'])->name('industries.index');` | S01 |
| [`routes\web.php:595`](../../routes/web.php#L595) | `Route::get('/industries/{industry}', [HomeController::class, 'industryShow']) ->where('industry', '[A-Za-z0-9\-]+') ->name('industries.show');` | S01 |
| [`routes\web.php:598`](../../routes/web.php#L598) | `Route::get('/mela-ai', [HomeController::class, 'melaAi'])->name('mela-ai');` | S01 |
| [`routes\web.php:599`](../../routes/web.php#L599) | `Route::redirect('/mela', '/mela-meeting-assistant', 301);` | S01 |
| [`routes\web.php:600`](../../routes/web.php#L600) | `Route::get('/mela-meeting-assistant', [HomeController::class, 'melaMeetingAssistant'])->name('mela-meeting-assistant');` | S01 |
| [`routes\web.php:601`](../../routes/web.php#L601) | `Route::view('/mela-ai-terms-of-use', 'legal.mela-terms-of-use')->name('mela.terms');` | S01 |
| [`routes\web.php:602`](../../routes/web.php#L602) | `Route::view('/mela-ai-privacy-policy', 'legal.mela-ai-privacy-policy')->name('mela.privacy');` | S01 |
| [`routes\web.php:603`](../../routes/web.php#L603) | `Route::get('/mela-security-and-compliance', [MelaSecurityController::class, 'show'])->name('mela.security');` | S01 |
| [`routes\web.php:604`](../../routes/web.php#L604) | `Route::post('/mela-security-and-compliance', [MelaSecurityController::class, 'submitRequest']) ->middleware('throttle:10,1') ->name('mela.security.request');` | S01 |
| [`routes\web.php:607`](../../routes/web.php#L607) | `Route::get('/mela-security-and-compliance/download/{id}', [MelaSecurityController::class, 'download']) ->whereNumber('id') ->name('mela.security.download');` | S01 |
| [`routes\web.php:610`](../../routes/web.php#L610) | `Route::get('/mela-meeting-assistant-security', [MelaSecurityController::class, 'show']);` | S01 |
| [`routes\web.php:611`](../../routes/web.php#L611) | `Route::post('/mela-meeting-assistant-security/request', [MelaSecurityController::class, 'submitRequest']) ->middleware('throttle:10,1');` | S01 |
| [`routes\web.php:614`](../../routes/web.php#L614) | `Route::get('/mela-meeting-assistant-security/download/{id}', [MelaSecurityController::class, 'download']) ->whereNumber('id');` | S01 |
| [`routes\web.php:616`](../../routes/web.php#L616) | `Route::redirect('/mela-security-compliance-documents', '/mela-meeting-assistant-security', 301);` | S01 |
| [`routes\web.php:617`](../../routes/web.php#L617) | `Route::redirect('/mela-security-documents', '/mela-meeting-assistant-security', 301);` | S01 |
| [`routes\web.php:618`](../../routes/web.php#L618) | `Route::redirect('/mela-soc2', '/mela-meeting-assistant-security', 301);` | S01 |
| [`routes\web.php:619`](../../routes/web.php#L619) | `Route::redirect('/mela-privacy-documents', '/mela-meeting-assistant-security', 301);` | S01 |
| [`routes\web.php:620`](../../routes/web.php#L620) | `Route::redirect('/mela-meeting-assistant/security-documents', '/mela-meeting-assistant-security', 301);` | S01 |
| [`routes\web.php:621`](../../routes/web.php#L621) | `Route::redirect('/mela-meeting-assistant-terms-of-use', '/mela-ai-terms-of-use', 301);` | S01 |
| [`routes\web.php:622`](../../routes/web.php#L622) | `Route::redirect('/mela-meeting-assistant-privacy-policy', '/mela-ai-privacy-policy', 301);` | S01 |
| [`routes\web.php:623`](../../routes/web.php#L623) | `Route::redirect('/mela-meeting-assistant/terms-of-use', '/mela-ai-terms-of-use', 301);` | S01 |
| [`routes\web.php:624`](../../routes/web.php#L624) | `Route::redirect('/mela-meeting-assistant/privacy-policy', '/mela-ai-privacy-policy', 301);` | S01 |
| [`routes\web.php:660`](../../routes/web.php#L660) | `Route::get('/store', function (\Illuminate\Http\Request $request) use ($storeBaseUrl, $buildStoreTarget) { $targetUrl = $buildStoreTarget($storeBaseUrl, '', $request->getQueryString()); if ($targetUrl === null) { return redirect('/'); } return response()->view('system.store-bridge', ['targetUrl' => $targetUrl]); })->name('armely-store');` | S01 |
| [`routes\web.php:669`](../../routes/web.php#L669) | `Route::get('/store/{path}', function (\Illuminate\Http\Request $request, string $path) use ($storeBaseUrl, $buildStoreTarget) { $targetUrl = $buildStoreTarget($storeBaseUrl, $path, $request->getQueryString()); if ($targetUrl === null) { return redirect('/'); } return response()->view('system.store-bridge', ['targetUrl' => $targetUrl]); })->where('path', '.*');` | S01 |
| [`routes\web.php:678`](../../routes/web.php#L678) | `Route::get('/store', function (\Illuminate\Http\Request $request) use ($storeBaseUrl, $buildStoreTarget) { $targetUrl = $buildStoreTarget($storeBaseUrl, '', $request->getQueryString()); if ($targetUrl === null) { return redirect('/'); } return redirect()->away($targetUrl); })->name('armely-store');` | S01 |
| [`routes\web.php:687`](../../routes/web.php#L687) | `Route::get('/store/{path}', function (\Illuminate\Http\Request $request, string $path) use ($storeBaseUrl, $buildStoreTarget) { $targetUrl = $buildStoreTarget($storeBaseUrl, $path, $request->getQueryString()); if ($targetUrl === null) { return redirect('/'); } return redirect()->away($targetUrl); })->where('path', '.*');` | S01 |
| [`routes\web.php:697`](../../routes/web.php#L697) | `Route::get('/armely-store', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:701`](../../routes/web.php#L701) | `Route::get('/store/public/{path?}', [closure; see source for body and route-local middleware]` | S01 |
| [`routes\web.php:706`](../../routes/web.php#L706) | `Route::get('/job-board/{publicToken}', [HomeController::class, 'jobBoard'])->name('job-board.show');` | S01 |
| [`routes\web.php:707`](../../routes/web.php#L707) | `Route::get('/job-board', [HomeController::class, 'jobBoard'])->name('job-board.index');` | S01 |
| [`routes\web.php:708`](../../routes/web.php#L708) | `Route::get('/applications', [HomeController::class, 'applications'])->name('applications.index');` | S01 |
| [`routes\web.php:709`](../../routes/web.php#L709) | `Route::post('/applications', [HomeController::class, 'submitApplication'])->name('applications.submit');` | S01 |
| [`routes\web.php:712`](../../routes/web.php#L712) | `Route::get('/api/search', [SearchController::class, 'search'])->name('search.api');` | S01 |
| [`routes\web.php:713`](../../routes/web.php#L713) | `Route::get('/api/search/suggestions', [SearchController::class, 'suggestions'])->name('search.suggestions');` | S01 |
| [`routes\web.php:716`](../../routes/web.php#L716) | `Route::get('/api/analytics/summary', [AnalyticsController::class, 'apiSummary'])->name('api.analytics.summary')->middleware('auth:admin');` | S01 |
| [`routes\web.php:719`](../../routes/web.php#L719) | `Route::get('/admin', [AuthController::class, 'showLogin']);` | S01 |
| [`routes\web.php:722`](../../routes/web.php#L722) | `Route::get('/admin-login', [AuthController::class, 'showLogin'])->name('admin.login.alias');` | S01 |
| [`routes\web.php:725`](../../routes/web.php#L725) | `Route::get('/login', [AuthController::class, 'showLogin'])->name('admin.login');` | S02 |
| [`routes\web.php:726`](../../routes/web.php#L726) | `Route::post('/login', [AuthController::class, 'login'])->middleware([ \App\Http\Middleware\ThrottleAdminAuthentication::class.':login', \App\Http\Middleware\VerifyAdminRecaptcha::class, ])->name('admin.login.post');` | S02 |
| [`routes\web.php:730`](../../routes/web.php#L730) | `Route::get('/forgot-password', [AuthController::class, 'showReset'])->name('admin.reset');` | S02 |
| [`routes\web.php:731`](../../routes/web.php#L731) | `Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware([ \App\Http\Middleware\ThrottleAdminAuthentication::class.':reset', \App\Http\Middleware\VerifyAdminRecaptcha::class, ])->name('admin.reset.post');` | S02 |
| [`routes\web.php:735`](../../routes/web.php#L735) | `Route::get('/reset-password/{token}', [AuthController::class, 'showResetForm'])->name('admin.password.reset');` | S02 |
| [`routes\web.php:736`](../../routes/web.php#L736) | `Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('admin.password.update');` | S02 |
| [`routes\web.php:740`](../../routes/web.php#L740) | `Route::get('/admin/tables/ping', [TablesController::class, 'ping'])->name('admin.tables.ping');` | S01 |
| [`routes\web.php:744`](../../routes/web.php#L744) | `Route::get('/dashboard', [DashboardController::class, 'index'])->name('admin.dashboard');` | S03 |
| [`routes\web.php:745`](../../routes/web.php#L745) | `Route::post('/logout', [AuthController::class, 'logout'])->name('admin.logout');` | S03 |
| [`routes\web.php:747`](../../routes/web.php#L747) | `Route::get('/logout', [AuthController::class, 'logout'])->name('admin.logout.get');` | S03 |
| [`routes\web.php:750`](../../routes/web.php#L750) | `Route::get('/case-studies/{caseStudy}/download', [CaseStudiesController::class, 'adminCaseStudyDownload'])->name('admin.case-studies.download');` | S03 |
| [`routes\web.php:751`](../../routes/web.php#L751) | `Route::get('/white-papers/{paper}/download', [CaseStudiesController::class, 'adminWhitePaperDownload'])->name('admin.white-papers.download');` | S03 |
| [`routes\web.php:752`](../../routes/web.php#L752) | `Route::get('/resources', [AdminResourceController::class, 'index'])->name('admin.resources.index');` | S03 |
| [`routes\web.php:753`](../../routes/web.php#L753) | `Route::get('/resources/create', [AdminResourceController::class, 'create'])->name('admin.resources.create');` | S03 |
| [`routes\web.php:754`](../../routes/web.php#L754) | `Route::post('/resources', [AdminResourceController::class, 'store'])->name('admin.resources.store');` | S03 |
| [`routes\web.php:755`](../../routes/web.php#L755) | `Route::get('/resources/{resource}/file', [AdminResourceController::class, 'download'])->name('admin.resources.download');` | S03 |
| [`routes\web.php:756`](../../routes/web.php#L756) | `Route::get('/resources/{resource}/edit', [AdminResourceController::class, 'edit'])->name('admin.resources.edit');` | S03 |
| [`routes\web.php:757`](../../routes/web.php#L757) | `Route::put('/resources/{resource}', [AdminResourceController::class, 'update'])->name('admin.resources.update');` | S03 |
| [`routes\web.php:758`](../../routes/web.php#L758) | `Route::delete('/resources/{resource}', [AdminResourceController::class, 'destroy'])->name('admin.resources.destroy');` | S03 |
| [`routes\web.php:759`](../../routes/web.php#L759) | `Route::get('/resource-categories', [ResourceCategoryController::class, 'index'])->name('admin.resource-categories.index');` | S03 |
| [`routes\web.php:760`](../../routes/web.php#L760) | `Route::post('/resource-categories', [ResourceCategoryController::class, 'store'])->name('admin.resource-categories.store');` | S03 |
| [`routes\web.php:761`](../../routes/web.php#L761) | `Route::delete('/resource-categories/{resourceCategory}', [ResourceCategoryController::class, 'destroy'])->name('admin.resource-categories.destroy');` | S03 |
| [`routes\web.php:762`](../../routes/web.php#L762) | `Route::get('/case-study-categories', [CaseStudyCategoryController::class, 'index'])->name('admin.case-study-categories.index');` | S03 |
| [`routes\web.php:763`](../../routes/web.php#L763) | `Route::post('/case-study-categories', [CaseStudyCategoryController::class, 'store'])->name('admin.case-study-categories.store');` | S03 |
| [`routes\web.php:764`](../../routes/web.php#L764) | `Route::delete('/case-study-categories/{caseStudyCategory}', [CaseStudyCategoryController::class, 'destroy'])->name('admin.case-study-categories.destroy');` | S03 |
| [`routes\web.php:765`](../../routes/web.php#L765) | `Route::get('/case-study-technologies', [CaseStudyTechnologyController::class, 'index'])->name('admin.case-study-technologies.index');` | S03 |
| [`routes\web.php:766`](../../routes/web.php#L766) | `Route::post('/case-study-technologies', [CaseStudyTechnologyController::class, 'store'])->name('admin.case-study-technologies.store');` | S03 |
| [`routes\web.php:767`](../../routes/web.php#L767) | `Route::delete('/case-study-technologies/{caseStudyTechnology}', [CaseStudyTechnologyController::class, 'destroy'])->name('admin.case-study-technologies.destroy');` | S03 |
| [`routes\web.php:770`](../../routes/web.php#L770) | `Route::get('/tables', [TablesController::class, 'index'])->name('admin.tables');` | S03 |
| [`routes\web.php:771`](../../routes/web.php#L771) | `Route::get('/csrf-token', [closure; see source for body and route-local middleware]` | S03 |
| [`routes\web.php:776`](../../routes/web.php#L776) | `Route::get('/tables/blogs/list', [TablesController::class, 'listBlogs'])->name('admin.tables.blogs.list');` | S03 |
| [`routes\web.php:777`](../../routes/web.php#L777) | `Route::get('/tables/videos/list', [TablesController::class, 'listVideos'])->name('admin.tables.videos.list');` | S03 |
| [`routes\web.php:778`](../../routes/web.php#L778) | `Route::get('/tables/careers/list', [TablesController::class, 'listCareers'])->name('admin.tables.careers.list');` | S03 |
| [`routes\web.php:779`](../../routes/web.php#L779) | `Route::get('/tables/social-impact/list', [TablesController::class, 'listSocialImpact'])->name('admin.tables.social-impact.list');` | S03 |
| [`routes\web.php:780`](../../routes/web.php#L780) | `Route::get('/tables/customer-stories/list', [TablesController::class, 'listCustomerStories'])->name('admin.tables.customer-stories.list');` | S03 |
| [`routes\web.php:781`](../../routes/web.php#L781) | `Route::get('/tables/case-studies/list', [TablesController::class, 'listCaseStudies'])->name('admin.tables.case-studies.list');` | S03 |
| [`routes\web.php:782`](../../routes/web.php#L782) | `Route::get('/tables/events/list', [TablesController::class, 'listEvents'])->name('admin.tables.events.list');` | S03 |
| [`routes\web.php:783`](../../routes/web.php#L783) | `Route::get('/tables/team/list', [TablesController::class, 'listTeam'])->name('admin.tables.team.list');` | S03 |
| [`routes\web.php:784`](../../routes/web.php#L784) | `Route::get('/tables/contacts/list', [TablesController::class, 'listContacts'])->name('admin.tables.contacts.list');` | S03 |
| [`routes\web.php:787`](../../routes/web.php#L787) | `Route::get('/tables/blogs/{id}', [TablesController::class, 'showBlog'])->name('admin.tables.blogs.show');` | S03 |
| [`routes\web.php:788`](../../routes/web.php#L788) | `Route::post('/tables/blogs', [TablesController::class, 'storeOrUpdateBlog'])->name('admin.tables.blogs.store');` | S03 |
| [`routes\web.php:789`](../../routes/web.php#L789) | `Route::post('/tables/blogs/{id}', [TablesController::class, 'updateBlog'])->name('admin.tables.blogs.update.post');` | S03 |
| [`routes\web.php:790`](../../routes/web.php#L790) | `Route::put('/tables/blogs/{id}', [TablesController::class, 'updateBlog'])->name('admin.tables.blogs.update');` | S03 |
| [`routes\web.php:791`](../../routes/web.php#L791) | `Route::delete('/tables/blogs/{id}', [TablesController::class, 'deleteBlog'])->name('admin.tables.blogs.delete');` | S03 |
| [`routes\web.php:794`](../../routes/web.php#L794) | `Route::get('/tables/videos/{id}', [TablesController::class, 'showVideo'])->name('admin.tables.videos.show');` | S03 |
| [`routes\web.php:795`](../../routes/web.php#L795) | `Route::post('/tables/videos', [TablesController::class, 'storeOrUpdateVideo'])->name('admin.tables.videos.store');` | S03 |
| [`routes\web.php:796`](../../routes/web.php#L796) | `Route::put('/tables/videos/{id}', [TablesController::class, 'updateVideo'])->name('admin.tables.videos.update');` | S03 |
| [`routes\web.php:797`](../../routes/web.php#L797) | `Route::delete('/tables/videos/{id}', [TablesController::class, 'deleteVideo'])->name('admin.tables.videos.delete');` | S03 |
| [`routes\web.php:800`](../../routes/web.php#L800) | `Route::get('/tables/careers/{id}', [TablesController::class, 'showCareer'])->name('admin.tables.careers.show');` | S03 |
| [`routes\web.php:801`](../../routes/web.php#L801) | `Route::post('/tables/careers', [TablesController::class, 'storeOrUpdateCareer'])->name('admin.tables.careers.store');` | S03 |
| [`routes\web.php:802`](../../routes/web.php#L802) | `Route::put('/tables/careers/{id}', [TablesController::class, 'updateCareer'])->name('admin.tables.careers.update');` | S03 |
| [`routes\web.php:803`](../../routes/web.php#L803) | `Route::delete('/tables/careers/{id}', [TablesController::class, 'deleteCareer'])->name('admin.tables.careers.delete');` | S03 |
| [`routes\web.php:806`](../../routes/web.php#L806) | `Route::get('/tables/social-impact/{id}', [TablesController::class, 'showSocialImpact'])->name('admin.tables.social-impact.show');` | S03 |
| [`routes\web.php:807`](../../routes/web.php#L807) | `Route::post('/tables/social-impact', [TablesController::class, 'storeOrUpdateSocialImpact'])->name('admin.tables.social-impact.store');` | S03 |
| [`routes\web.php:808`](../../routes/web.php#L808) | `Route::put('/tables/social-impact/{id}', [TablesController::class, 'updateSocialImpact'])->name('admin.tables.social-impact.update');` | S03 |
| [`routes\web.php:809`](../../routes/web.php#L809) | `Route::delete('/tables/social-impact/{id}', [TablesController::class, 'deleteSocialImpact'])->name('admin.tables.social-impact.delete');` | S03 |
| [`routes\web.php:812`](../../routes/web.php#L812) | `Route::get('/tables/customer-stories/{id}', [TablesController::class, 'showCustomerStory'])->name('admin.tables.customer-stories.show');` | S03 |
| [`routes\web.php:813`](../../routes/web.php#L813) | `Route::post('/tables/customer-stories', [TablesController::class, 'storeOrUpdateCustomerStory'])->name('admin.tables.customer-stories.store');` | S03 |
| [`routes\web.php:814`](../../routes/web.php#L814) | `Route::put('/tables/customer-stories/{id}', [TablesController::class, 'updateCustomerStory'])->name('admin.tables.customer-stories.update');` | S03 |
| [`routes\web.php:815`](../../routes/web.php#L815) | `Route::delete('/tables/customer-stories/{id}', [TablesController::class, 'deleteCustomerStory'])->name('admin.tables.customer-stories.delete');` | S03 |
| [`routes\web.php:818`](../../routes/web.php#L818) | `Route::post('/tables/announcements', [TablesController::class, 'storeAnnouncement'])->name('admin.tables.announcements.store');` | S03 |
| [`routes\web.php:819`](../../routes/web.php#L819) | `Route::put('/tables/announcements/{id}', [TablesController::class, 'updateAnnouncement'])->name('admin.tables.announcements.update');` | S03 |
| [`routes\web.php:820`](../../routes/web.php#L820) | `Route::post('/tables/announcements/{id}/toggle', [TablesController::class, 'toggleAnnouncementStatus'])->name('admin.tables.announcements.toggle');` | S03 |
| [`routes\web.php:821`](../../routes/web.php#L821) | `Route::delete('/tables/announcements/{id}', [TablesController::class, 'deleteAnnouncement'])->name('admin.tables.announcements.delete');` | S03 |
| [`routes\web.php:824`](../../routes/web.php#L824) | `Route::post('/tables/case-studies', [TablesController::class, 'storeOrUpdateCaseStudy'])->name('admin.tables.case-studies.store');` | S03 |
| [`routes\web.php:825`](../../routes/web.php#L825) | `Route::put('/tables/case-studies/{id}', [TablesController::class, 'storeOrUpdateCaseStudy'])->name('admin.tables.case-studies.update');` | S03 |
| [`routes\web.php:826`](../../routes/web.php#L826) | `Route::delete('/tables/case-studies/{id}', [TablesController::class, 'deleteCaseStudy'])->name('admin.tables.case-studies.delete');` | S03 |
| [`routes\web.php:829`](../../routes/web.php#L829) | `Route::post('/tables/white-papers', [TablesController::class, 'storeOrUpdateWhitePaper'])->name('admin.tables.white-papers.store');` | S03 |
| [`routes\web.php:830`](../../routes/web.php#L830) | `Route::put('/tables/white-papers/{id}', [TablesController::class, 'storeOrUpdateWhitePaper'])->name('admin.tables.white-papers.update');` | S03 |
| [`routes\web.php:831`](../../routes/web.php#L831) | `Route::delete('/tables/white-papers/{id}', [TablesController::class, 'deleteWhitePaper'])->name('admin.tables.white-papers.delete');` | S03 |
| [`routes\web.php:834`](../../routes/web.php#L834) | `Route::post('/tables/events', [TablesController::class, 'storeOrUpdateEvent'])->name('admin.tables.events.store');` | S03 |
| [`routes\web.php:835`](../../routes/web.php#L835) | `Route::delete('/tables/events/{id}', [TablesController::class, 'deleteEvent'])->name('admin.tables.events.delete');` | S03 |
| [`routes\web.php:836`](../../routes/web.php#L836) | `Route::get('/tables/event-registrations/list', [TablesController::class, 'listEventRegistrations'])->name('admin.tables.event-registrations.list');` | S03 |
| [`routes\web.php:837`](../../routes/web.php#L837) | `Route::post('/tables/event-registrations/{id}/status', [TablesController::class, 'updateEventRegistrationStatus'])->name('admin.tables.event-registrations.status');` | S03 |
| [`routes\web.php:838`](../../routes/web.php#L838) | `Route::post('/tables/event-registrations/send-link', [TablesController::class, 'sendEventLinkToVerified'])->name('admin.tables.event-registrations.send-link');` | S03 |
| [`routes\web.php:839`](../../routes/web.php#L839) | `Route::post('/tables/event-registrations/send-thank-you', [TablesController::class, 'sendEventThankYou'])->name('admin.tables.event-registrations.send-thank-you');` | S03 |
| [`routes\web.php:842`](../../routes/web.php#L842) | `Route::post('/tables/team', [TablesController::class, 'storeOrUpdateTeam'])->name('admin.tables.team.store');` | S03 |
| [`routes\web.php:843`](../../routes/web.php#L843) | `Route::delete('/tables/team/{id}', [TablesController::class, 'deleteTeam'])->name('admin.tables.team.delete');` | S03 |
| [`routes\web.php:846`](../../routes/web.php#L846) | `Route::post('/tables/contacts', [TablesController::class, 'storeOrUpdateContact'])->name('admin.tables.contacts.store');` | S03 |
| [`routes\web.php:847`](../../routes/web.php#L847) | `Route::delete('/tables/contacts/{id}', [TablesController::class, 'deleteContact'])->name('admin.tables.contacts.delete');` | S03 |
| [`routes\web.php:850`](../../routes/web.php#L850) | `Route::post('/tables/newsletter/{id}/unsubscribe', [TablesController::class, 'unsubscribeNewsletterSubscriber'])->name('admin.tables.newsletter.unsubscribe');` | S03 |
| [`routes\web.php:851`](../../routes/web.php#L851) | `Route::post('/tables/newsletter/{id}/resubscribe', [TablesController::class, 'resubscribeNewsletterSubscriber'])->name('admin.tables.newsletter.resubscribe');` | S03 |
| [`routes\web.php:852`](../../routes/web.php#L852) | `Route::delete('/tables/newsletter/{id}', [TablesController::class, 'deleteNewsletterSubscriber'])->name('admin.tables.newsletter.delete');` | S03 |
| [`routes\web.php:855`](../../routes/web.php#L855) | `Route::get('/profile', [ProfileController::class, 'show'])->name('admin.profile');` | S03 |
| [`routes\web.php:856`](../../routes/web.php#L856) | `Route::post('/profile', [ProfileController::class, 'update'])->name('admin.profile.update');` | S03 |
| [`routes\web.php:857`](../../routes/web.php#L857) | `Route::get('/profile/photo', [ProfileController::class, 'photo'])->name('admin.profile.photo');` | S03 |
| [`routes\web.php:858`](../../routes/web.php#L858) | `Route::post('/profile/photo', [ProfileController::class, 'updatePhoto'])->name('admin.profile.photo.update');` | S03 |
| [`routes\web.php:860`](../../routes/web.php#L860) | `Route::get('/mela/knowledge/manage', [MelaKnowledgeController::class, 'index'])->name('admin.mela.knowledge.manage');` | S03 |
| [`routes\web.php:861`](../../routes/web.php#L861) | `Route::get('/mela/knowledge', [MelaKnowledgeController::class, 'status'])->name('admin.mela.knowledge.status');` | S03 |
| [`routes\web.php:862`](../../routes/web.php#L862) | `Route::get('/mela/knowledge/status', [MelaKnowledgeController::class, 'status']);` | S03 |
| [`routes\web.php:863`](../../routes/web.php#L863) | `Route::post('/mela/knowledge/reindex', [MelaKnowledgeController::class, 'reindex'])->name('admin.mela.knowledge.reindex');` | S03 |
| [`routes\web.php:864`](../../routes/web.php#L864) | `Route::post('/mela/knowledge/stop', [MelaKnowledgeController::class, 'stopReindex'])->name('admin.mela.knowledge.stop');` | S03 |
| [`routes\web.php:865`](../../routes/web.php#L865) | `Route::post('/mela/knowledge/schedule', [MelaKnowledgeController::class, 'schedule'])->name('admin.mela.knowledge.schedule');` | S03 |
| [`routes\web.php:866`](../../routes/web.php#L866) | `Route::delete('/mela/knowledge/schedule', [MelaKnowledgeController::class, 'cancelSchedule'])->name('admin.mela.knowledge.schedule.cancel');` | S03 |
| [`routes\web.php:867`](../../routes/web.php#L867) | `Route::get('/mela/sessions', [MelaSessionController::class, 'index'])->name('admin.mela.sessions.index');` | S03 |
| [`routes\web.php:868`](../../routes/web.php#L868) | `Route::get('/mela/sessions/{conversation}', [MelaSessionController::class, 'show'])->name('admin.mela.sessions.show');` | S03 |
| [`routes\web.php:871`](../../routes/web.php#L871) | `Route::get('/admins', [AdminsController::class, 'index'])->name('admin.admins');` | S04 |
| [`routes\web.php:872`](../../routes/web.php#L872) | `Route::post('/admins', [AdminsController::class, 'store'])->name('admin.admins.store');` | S04 |
| [`routes\web.php:873`](../../routes/web.php#L873) | `Route::put('/admins/{id}', [AdminsController::class, 'update'])->name('admin.admins.update');` | S04 |
| [`routes\web.php:874`](../../routes/web.php#L874) | `Route::delete('/admins/{id}', [AdminsController::class, 'destroy'])->name('admin.admins.delete');` | S04 |
| [`routes\web.php:878`](../../routes/web.php#L878) | `Route::get('/reports', [ReportsController::class, 'index'])->name('admin.reports');` | S03 |
| [`routes\web.php:879`](../../routes/web.php#L879) | `Route::post('/reports/export', [ReportsController::class, 'export'])->name('admin.reports.export');` | S03 |
| [`routes\web.php:880`](../../routes/web.php#L880) | `Route::post('/reports/export-pdf', [ReportsController::class, 'exportActivityPdf'])->name('admin.reports.export.pdf');` | S03 |
| [`routes\web.php:881`](../../routes/web.php#L881) | `Route::post('/reports/export-excel', [ReportsController::class, 'exportActivityExcel'])->name('admin.reports.export.excel');` | S03 |
| [`routes\web.php:882`](../../routes/web.php#L882) | `Route::get('/reports/chart-data', [ReportsController::class, 'getChartDataAjax'])->name('admin.reports.chart-data');` | S03 |
| [`routes\web.php:885`](../../routes/web.php#L885) | `Route::get('/analytics', [AnalyticsController::class, 'index'])->name('admin.analytics');` | S03 |
| [`routes\web.php:886`](../../routes/web.php#L886) | `Route::get('/analytics/export/csv', [AnalyticsController::class, 'exportCsv'])->name('admin.analytics.export.csv');` | S03 |
| [`routes\web.php:887`](../../routes/web.php#L887) | `Route::get('/analytics/export/pdf', [AnalyticsController::class, 'exportPdf'])->name('admin.analytics.export.pdf');` | S03 |
| [`routes\web.php:890`](../../routes/web.php#L890) | `Route::get('/company-content', [CompanyContentController::class, 'index'])->name('admin.company-content');` | S03 |
| [`routes\web.php:891`](../../routes/web.php#L891) | `Route::post('/company-content/portfolios', [CompanyContentController::class, 'storePortfolio'])->name('admin.company-content.portfolios.store');` | S03 |
| [`routes\web.php:892`](../../routes/web.php#L892) | `Route::put('/company-content/portfolios/{id}', [CompanyContentController::class, 'updatePortfolio'])->name('admin.company-content.portfolios.update');` | S03 |
| [`routes\web.php:893`](../../routes/web.php#L893) | `Route::delete('/company-content/portfolios/{id}', [CompanyContentController::class, 'deletePortfolio'])->name('admin.company-content.portfolios.delete');` | S03 |
| [`routes\web.php:894`](../../routes/web.php#L894) | `Route::post('/company-content/banners', [CompanyContentController::class, 'storeBanner'])->name('admin.company-content.banners.store');` | S03 |
| [`routes\web.php:895`](../../routes/web.php#L895) | `Route::put('/company-content/banners/{id}', [CompanyContentController::class, 'updateBanner'])->name('admin.company-content.banners.update');` | S03 |
| [`routes\web.php:896`](../../routes/web.php#L896) | `Route::delete('/company-content/banners/{id}', [CompanyContentController::class, 'deleteBanner'])->name('admin.company-content.banners.delete');` | S03 |
| [`routes\web.php:897`](../../routes/web.php#L897) | `Route::post('/company-content/announcements', [CompanyContentController::class, 'storeAnnouncement'])->name('admin.company-content.announcements.store');` | S03 |
| [`routes\web.php:898`](../../routes/web.php#L898) | `Route::put('/company-content/announcements/{id}', [CompanyContentController::class, 'updateAnnouncement'])->name('admin.company-content.announcements.update');` | S03 |
| [`routes\web.php:899`](../../routes/web.php#L899) | `Route::post('/company-content/announcements/{id}/toggle', [CompanyContentController::class, 'toggleAnnouncementStatus'])->name('admin.company-content.announcements.toggle');` | S03 |
| [`routes\web.php:900`](../../routes/web.php#L900) | `Route::delete('/company-content/announcements/{id}', [CompanyContentController::class, 'deleteAnnouncement'])->name('admin.company-content.announcements.delete');` | S03 |
| [`routes\web.php:903`](../../routes/web.php#L903) | `Route::post('/upload/image', [TablesController::class, 'uploadImage'])->name('admin.upload.image');` | S03 |
| [`routes\web.php:904`](../../routes/web.php#L904) | `Route::post('/upload/pdf', [TablesController::class, 'uploadPdf'])->name('admin.upload.pdf');` | S03 |
| [`routes\web.php:907`](../../routes/web.php#L907) | `Route::get('/career/list-applications', [CareerController::class, 'listApplications'])->name('admin.career.list-applications');` | S03 |
| [`routes\web.php:908`](../../routes/web.php#L908) | `Route::get('/career/list-shortlisted', [CareerController::class, 'listShortlisted'])->name('admin.career.list-shortlisted');` | S03 |
| [`routes\web.php:909`](../../routes/web.php#L909) | `Route::get('/career/list-employees', [CareerController::class, 'listEmployees'])->name('admin.career.list-employees');` | S03 |
| [`routes\web.php:910`](../../routes/web.php#L910) | `Route::get('/career/list-rejected', [CareerController::class, 'listRejected'])->name('admin.career.list-rejected');` | S03 |
| [`routes\web.php:911`](../../routes/web.php#L911) | `Route::get('/career/locations', [CareerController::class, 'getLocations'])->name('admin.career.locations');` | S03 |
| [`routes\web.php:912`](../../routes/web.php#L912) | `Route::get('/career/cv/{id}', [CareerController::class, 'downloadCv'])->name('admin.career.cv');` | S03 |
| [`routes\web.php:912`](../../routes/web.php#L912) | `Route::delete('/career/cv/{id}', [CareerController::class, 'deleteCv'])->name('admin.career.cv.delete');` | S03 |
| [`routes\web.php:912`](../../routes/web.php#L912) | `Route::post('/career/shortlist/{id}', [CareerController::class, 'shortlist'])->name('admin.career.shortlist');` | S03 |
| [`routes\web.php:913`](../../routes/web.php#L913) | `Route::post('/career/hire/{id}', [CareerController::class, 'hire'])->name('admin.career.hire');` | S03 |
| [`routes\web.php:914`](../../routes/web.php#L914) | `Route::post('/career/reject/{id}', [CareerController::class, 'reject'])->name('admin.career.reject');` | S03 |
| [`routes\web.php:915`](../../routes/web.php#L915) | `Route::post('/career/delete-application/{id}', [CareerController::class, 'deleteApplication'])->name('admin.career.delete-application');` | S03 |
| [`routes\api.php:8`](../../routes/api.php#L8) | `Route::get('/', [ResourceController::class, 'apiIndex'])->name('api.resources.index');` | S05 |
| [`routes\api.php:9`](../../routes/api.php#L9) | `Route::get('/{slug}', [ResourceController::class, 'apiShow'])->name('api.resources.show');` | S05 |
| [`routes\api.php:10`](../../routes/api.php#L10) | `Route::post('/{slug}/access-links', [ResourceController::class, 'apiAccessLinks'])->name('api.resources.access-links');` | S05 |
| [`routes\api.php:14`](../../routes/api.php#L14) | `Route::post('/', [MelaChatController::class, 'start'])->middleware('throttle:mela-conversation')->name('api.mela.start');` | S06 |
| [`routes\api.php:15`](../../routes/api.php#L15) | `Route::get('/{conversation}', [MelaChatController::class, 'show'])->middleware('throttle:mela-read')->name('api.mela.show');` | S06 |
| [`routes\api.php:16`](../../routes/api.php#L16) | `Route::post('/{conversation}/messages', [MelaChatController::class, 'message'])->middleware('throttle:mela-message')->name('api.mela.message');` | S06 |
| [`store\routes\web.php:21`](../../store/routes/web.php#L21) | `Route::get('/dashboard', [closure; see source for body and route-local middleware]` | S07 |
| [`store\routes\web.php:27`](../../store/routes/web.php#L27) | `Route::get('/admin/ping', static [closure; see source for body and route-local middleware]` | S07 |
| [`store\routes\web.php:35`](../../store/routes/web.php#L35) | `Route::get('/share/product/{productId}', [SharePreviewController::class, 'product']) ->name('store.share.product.preview');` | S07 |
| [`store\routes\web.php:38`](../../store/routes/web.php#L38) | `Route::get('/share/cart/{messageId}', [SharePreviewController::class, 'cart']) ->middleware('signed') ->name('store.share.cart.preview');` | S07 |
| [`store\routes\web.php:42`](../../store/routes/web.php#L42) | `Route::get('/share/cart/public/{token}', [SharePreviewController::class, 'cartPublic']) ->name('store.share.cart.preview.public');` | S07 |
| [`store\routes\web.php:47`](../../store/routes/web.php#L47) | `Route::get('/products/{productId}', function (Request $request, string $productId) use ($spaEntrypoint) { if (SharePreviewController::isPreviewCrawler($request->userAgent())) { return app(SharePreviewController::class)->product($productId); } return $spaEntrypoint(); })->where('productId', '[^/]+');` | S07 |
| [`store\routes\web.php:57`](../../store/routes/web.php#L57) | `Route::get('/admin', $spaEntrypoint)->name('store.admin.entry');` | S07 |
| [`store\routes\web.php:59`](../../store/routes/web.php#L59) | `Route::get('/admin-login', $spaEntrypoint)->name('store.admin.login.alias');` | S07 |
| [`store\routes\web.php:61`](../../store/routes/web.php#L61) | `Route::get('/admin/{any}', $spaEntrypoint)->where('any', '.*');` | S07 |
| [`store\routes\web.php:63`](../../store/routes/web.php#L63) | `Route::get('/', $spaEntrypoint)->name('store.home');` | S07 |
| [`store\routes\web.php:66`](../../store/routes/web.php#L66) | `Route::get('/login', $spaEntrypoint)->name('login');` | S07 |
| [`store\routes\web.php:70`](../../store/routes/web.php#L70) | `Route::get('/{any}', $spaEntrypoint) ->where('any', '^(?!api/\|store/api/\|upload/\|images/\|storage/\|build/).*$') ->name('store.catchall');` | S07 |
| [`store\routes\api.php:34`](../../store/routes/api.php#L34) | `Route::get('/debug/test-service', [closure; see source for body and route-local middleware]` | S08 |
| [`store\routes\api.php:52`](../../store/routes/api.php#L52) | `Route::post('/stripe/webhook', [StripeController::class, 'webhook']);` | S09 |
| [`store\routes\api.php:54`](../../store/routes/api.php#L54) | `Route::get('/auth/registration-config', [AuthController::class, 'registrationConfig']);` | S09 |
| [`store\routes\api.php:55`](../../store/routes/api.php#L55) | `Route::post('/auth/register', [AuthController::class, 'register']);` | S09 |
| [`store\routes\api.php:56`](../../store/routes/api.php#L56) | `Route::post('/auth/login', [AuthController::class, 'login']);` | S09 |
| [`store\routes\api.php:57`](../../store/routes/api.php#L57) | `Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum', 'active.user']);` | S09 |
| [`store\routes\api.php:58`](../../store/routes/api.php#L58) | `Route::post('/auth/end-impersonation', [AuthController::class, 'endImpersonation'])->middleware('auth:sanctum');` | S09 |
| [`store\routes\api.php:59`](../../store/routes/api.php#L59) | `Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);` | S09 |
| [`store\routes\api.php:60`](../../store/routes/api.php#L60) | `Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);` | S09 |
| [`store\routes\api.php:61`](../../store/routes/api.php#L61) | `Route::get('/auth/activate', [AuthController::class, 'activateAccount']);` | S09 |
| [`store\routes\api.php:62`](../../store/routes/api.php#L62) | `Route::post('/auth/resend-activation', [AuthController::class, 'resendActivation']);` | S09 |
| [`store\routes\api.php:63`](../../store/routes/api.php#L63) | `Route::get('/profile-pictures/{path}', [AuthController::class, 'profilePicture']) ->where('path', 'profile-pictures/.*') ->middleware('throttle:120,1');` | S09 |
| [`store\routes\api.php:67`](../../store/routes/api.php#L67) | `Route::get('/messages/assistant/attachments/{attachmentId}', [MessageController::class, 'showAssistantAttachment']) ->name('assistant.attachment') ->middleware(['signed:relative', 'throttle:120,1']);` | S09 |
| [`store\routes\api.php:70`](../../store/routes/api.php#L70) | `Route::get('/auth/me', [AuthController::class, 'me'])->middleware(['auth:sanctum', 'active.user']);` | S09 |
| [`store\routes\api.php:72`](../../store/routes/api.php#L72) | `Route::delete('/auth/account', [AuthController::class, 'deleteAccount'])->middleware(['auth:sanctum', 'active.user']);` | S09 |
| [`store\routes\api.php:73`](../../store/routes/api.php#L73) | `Route::put('/auth/change-password', [AuthController::class, 'changePassword'])->middleware(['auth:sanctum', 'active.user']);` | S09 |
| [`store\routes\api.php:76`](../../store/routes/api.php#L76) | `Route::get('/img-proxy', [ProductController::class, 'imageProxy'])->middleware('throttle:600,1');` | S09 |
| [`store\routes\api.php:79`](../../store/routes/api.php#L79) | `Route::get('/product-discovery', [ProductDiscoveryController::class, 'search'])->middleware('throttle:10,1');` | S09 |
| [`store\routes\api.php:80`](../../store/routes/api.php#L80) | `Route::get('/product-discovery/details', [ProductDiscoveryController::class, 'details'])->middleware('throttle:10,1');` | S09 |
| [`store\routes\api.php:81`](../../store/routes/api.php#L81) | `Route::get('/product-discovery/products/{productId}/content', [ProductDiscoveryController::class, 'content'])->whereNumber('productId')->middleware('throttle:100,1');` | S09 |
| [`store\routes\api.php:82`](../../store/routes/api.php#L82) | `Route::get('/products', [ProductController::class, 'index']);` | S09 |
| [`store\routes\api.php:83`](../../store/routes/api.php#L83) | `Route::get('/products/featured', [ProductController::class, 'featured']);` | S09 |
| [`store\routes\api.php:84`](../../store/routes/api.php#L84) | `Route::get('/products/popular-categories', [ProductController::class, 'popularCategories']);` | S09 |
| [`store\routes\api.php:85`](../../store/routes/api.php#L85) | `Route::get('/products/{productId}', [ProductController::class, 'show']);` | S09 |
| [`store\routes\api.php:86`](../../store/routes/api.php#L86) | `Route::get('/products/{productId}/related', [ProductController::class, 'related']);` | S09 |
| [`store\routes\api.php:87`](../../store/routes/api.php#L87) | `Route::get('/products/sku/{skuNo}', [ProductController::class, 'getBySku']);` | S09 |
| [`store\routes\api.php:90`](../../store/routes/api.php#L90) | `Route::get('/vendors', [ProductController::class, 'vendors']);` | S09 |
| [`store\routes\api.php:91`](../../store/routes/api.php#L91) | `Route::get('/categories', [ProductController::class, 'categories']);` | S09 |
| [`store\routes\api.php:92`](../../store/routes/api.php#L92) | `Route::get('/menu-categories', [ProductController::class, 'menuCategories']);` | S09 |
| [`store\routes\api.php:93`](../../store/routes/api.php#L93) | `Route::get('/pricing/settings', [QuoteOrderInvoiceController::class, 'getPricingSettings']);` | S09 |
| [`store\routes\api.php:94`](../../store/routes/api.php#L94) | `Route::get('/search-profile', [SearchProfileController::class, 'show']);` | S09 |
| [`store\routes\api.php:95`](../../store/routes/api.php#L95) | `Route::post('/search-profile/terms', [SearchProfileController::class, 'track'])->middleware('throttle:60,1');` | S09 |
| [`store\routes\api.php:96`](../../store/routes/api.php#L96) | `Route::post('/behavior/product-view', [BehaviorEventController::class, 'trackProductView'])->middleware('throttle:120,1');` | S09 |
| [`store\routes\api.php:97`](../../store/routes/api.php#L97) | `Route::post('/behavior/cart-snapshot', [BehaviorEventController::class, 'syncCartSnapshot'])->middleware('throttle:120,1');` | S09 |
| [`store\routes\api.php:98`](../../store/routes/api.php#L98) | `Route::post('/behavior/cart-event', [BehaviorEventController::class, 'trackCartEvent'])->middleware('throttle:180,1');` | S09 |
| [`store\routes\api.php:99`](../../store/routes/api.php#L99) | `Route::post('/behavior/favorite-event', [BehaviorEventController::class, 'trackFavoriteEvent'])->middleware('throttle:120,1');` | S09 |
| [`store\routes\api.php:100`](../../store/routes/api.php#L100) | `Route::get('/behavior/price-alert-subscriptions', [PriceAlertSubscriptionController::class, 'index'])->middleware('throttle:60,1');` | S09 |
| [`store\routes\api.php:101`](../../store/routes/api.php#L101) | `Route::post('/behavior/price-alert-subscriptions', [PriceAlertSubscriptionController::class, 'upsert'])->middleware('throttle:60,1');` | S09 |
| [`store\routes\api.php:102`](../../store/routes/api.php#L102) | `Route::delete('/behavior/price-alert-subscriptions/{productId}', [PriceAlertSubscriptionController::class, 'deactivate'])->middleware('throttle:60,1');` | S09 |
| [`store\routes\api.php:103`](../../store/routes/api.php#L103) | `Route::get('/behavior/email-preferences', [EmailPreferenceController::class, 'show'])->middleware(['auth:sanctum', 'active.user', 'throttle:60,1']);` | S09 |
| [`store\routes\api.php:104`](../../store/routes/api.php#L104) | `Route::put('/behavior/email-preferences', [EmailPreferenceController::class, 'update'])->middleware(['auth:sanctum', 'active.user', 'throttle:60,1']);` | S09 |
| [`store\routes\api.php:108`](../../store/routes/api.php#L108) | `Route::get('/behavior/unsubscribe/{token}', [EmailPreferenceController::class, 'confirmUnsubscribe'])->middleware('throttle:30,1');` | S09 |
| [`store\routes\api.php:109`](../../store/routes/api.php#L109) | `Route::post('/behavior/unsubscribe/{token}', [EmailPreferenceController::class, 'unsubscribe'])->middleware('throttle:30,1');` | S09 |
| [`store\routes\api.php:112`](../../store/routes/api.php#L112) | `Route::get('/products/reviews/stats', [ReviewController::class, 'stats']);` | S09 |
| [`store\routes\api.php:113`](../../store/routes/api.php#L113) | `Route::get('/products/{productId}/reviews', [ReviewController::class, 'index']);` | S09 |
| [`store\routes\api.php:114`](../../store/routes/api.php#L114) | `Route::get('/shares/public/cart/{token}', [QuoteOrderInvoiceController::class, 'getPublicSharedCart']);` | S09 |
| [`store\routes\api.php:116`](../../store/routes/api.php#L116) | `Route::get('/cart', [\App\Http\Controllers\CartController::class, 'show']);` | S10 |
| [`store\routes\api.php:117`](../../store/routes/api.php#L117) | `Route::put('/cart', [\App\Http\Controllers\CartController::class, 'update'])->middleware('throttle:120,1');` | S10 |
| [`store\routes\api.php:118`](../../store/routes/api.php#L118) | `Route::post('/cart/merge', [\App\Http\Controllers\CartController::class, 'merge'])->middleware('throttle:60,1');` | S10 |
| [`store\routes\api.php:119`](../../store/routes/api.php#L119) | `Route::post('/product-sourcing-requests', [ProductSourcingRequestController::class, 'store']) ->middleware('throttle:10,1');` | S10 |
| [`store\routes\api.php:121`](../../store/routes/api.php#L121) | `Route::post('/products/{productId}/reviews', [ReviewController::class, 'store']);` | S10 |
| [`store\routes\api.php:122`](../../store/routes/api.php#L122) | `Route::delete('/products/{productId}/reviews/{reviewId}', [ReviewController::class, 'destroy']);` | S10 |
| [`store\routes\api.php:127`](../../store/routes/api.php#L127) | `Route::get('/quotes', [QuoteOrderInvoiceController::class, 'getQuotes']);` | S11 |
| [`store\routes\api.php:128`](../../store/routes/api.php#L128) | `Route::post('/quotes', [QuoteOrderInvoiceController::class, 'createQuote']);` | S11 |
| [`store\routes\api.php:129`](../../store/routes/api.php#L129) | `Route::post('/shares/product', [QuoteOrderInvoiceController::class, 'shareProduct']);` | S11 |
| [`store\routes\api.php:130`](../../store/routes/api.php#L130) | `Route::post('/shares/cart', [QuoteOrderInvoiceController::class, 'shareCart']);` | S11 |
| [`store\routes\api.php:131`](../../store/routes/api.php#L131) | `Route::post('/shares/cart/send-email', [QuoteOrderInvoiceController::class, 'sendCartShareEmail']);` | S11 |
| [`store\routes\api.php:132`](../../store/routes/api.php#L132) | `Route::get('/shares/cart/{messageId}', [QuoteOrderInvoiceController::class, 'getSharedCart']);` | S11 |
| [`store\routes\api.php:133`](../../store/routes/api.php#L133) | `Route::get('/quotes/{quoteId}', [QuoteOrderInvoiceController::class, 'getQuote']);` | S11 |
| [`store\routes\api.php:134`](../../store/routes/api.php#L134) | `Route::get('/quotes/{quoteId}/pdf', [QuoteOrderInvoiceController::class, 'downloadQuotePdf']);` | S11 |
| [`store\routes\api.php:135`](../../store/routes/api.php#L135) | `Route::post('/quotes/{quoteId}/cancel', [QuoteOrderInvoiceController::class, 'cancelQuote']);` | S11 |
| [`store\routes\api.php:136`](../../store/routes/api.php#L136) | `Route::post('/quotes/{quoteId}/convert-to-order', [QuoteOrderInvoiceController::class, 'convertQuoteToOrder']);` | S11 |
| [`store\routes\api.php:141`](../../store/routes/api.php#L141) | `Route::get('/orders', [QuoteOrderInvoiceController::class, 'getOrders']);` | S12 |
| [`store\routes\api.php:142`](../../store/routes/api.php#L142) | `Route::get('/orders/shipping/live', [QuoteOrderInvoiceController::class, 'getLiveShipping']);` | S12 |
| [`store\routes\api.php:143`](../../store/routes/api.php#L143) | `Route::get('/orders/{orderNumber}', [QuoteOrderInvoiceController::class, 'getOrder']);` | S12 |
| [`store\routes\api.php:144`](../../store/routes/api.php#L144) | `Route::post('/orders/{orderNumber}/cancel', [QuoteOrderInvoiceController::class, 'cancelOrder']);` | S12 |
| [`store\routes\api.php:145`](../../store/routes/api.php#L145) | `Route::post('/orders/{orderNumber}/mark-delivered', [QuoteOrderInvoiceController::class, 'markOrderDelivered']);` | S12 |
| [`store\routes\api.php:150`](../../store/routes/api.php#L150) | `Route::post('/purchase-conversions', \App\Http\Controllers\PurchaseConversionController::class);` | S13 |
| [`store\routes\api.php:151`](../../store/routes/api.php#L151) | `Route::get('/invoices', [QuoteOrderInvoiceController::class, 'getInvoices']);` | S13 |
| [`store\routes\api.php:152`](../../store/routes/api.php#L152) | `Route::get('/invoices/{invoiceNumber}', [QuoteOrderInvoiceController::class, 'getInvoice']);` | S13 |
| [`store\routes\api.php:153`](../../store/routes/api.php#L153) | `Route::get('/invoices/{invoiceNumber}/pdf', [QuoteOrderInvoiceController::class, 'downloadInvoicePdf']);` | S13 |
| [`store\routes\api.php:154`](../../store/routes/api.php#L154) | `Route::post('/invoices/combine', [QuoteOrderInvoiceController::class, 'combineInvoices']);` | S13 |
| [`store\routes\api.php:155`](../../store/routes/api.php#L155) | `Route::post('/invoices/{invoiceNumber}/pay', [QuickBooksPaymentController::class, 'createInvoiceCheckoutSession']);` | S13 |
| [`store\routes\api.php:156`](../../store/routes/api.php#L156) | `Route::post('/invoices/{invoiceNumber}/pay-default', [QuickBooksPaymentController::class, 'payInvoiceWithDefaultCard']);` | S13 |
| [`store\routes\api.php:157`](../../store/routes/api.php#L157) | `Route::post('/invoices/pay-multiple', [QuickBooksPaymentController::class, 'createBulkInvoiceCheckoutSession']);` | S13 |
| [`store\routes\api.php:158`](../../store/routes/api.php#L158) | `Route::post('/invoices/pay-multiple-default', [QuickBooksPaymentController::class, 'payBulkInvoicesWithDefaultCard']);` | S13 |
| [`store\routes\api.php:163`](../../store/routes/api.php#L163) | `Route::get('/payment-methods', [QuickBooksPaymentController::class, 'listSavedPaymentMethods']);` | S14 |
| [`store\routes\api.php:164`](../../store/routes/api.php#L164) | `Route::post('/payment-methods/consent', [QuickBooksPaymentController::class, 'updatePaymentMethodConsent']);` | S14 |
| [`store\routes\api.php:165`](../../store/routes/api.php#L165) | `Route::post('/payment-methods/setup-intent', [QuickBooksPaymentController::class, 'createSetupIntent']);` | S14 |
| [`store\routes\api.php:166`](../../store/routes/api.php#L166) | `Route::post('/payment-methods/attach', [QuickBooksPaymentController::class, 'attachPaymentMethod']);` | S14 |
| [`store\routes\api.php:167`](../../store/routes/api.php#L167) | `Route::put('/payment-methods/default', [QuickBooksPaymentController::class, 'updateDefaultPaymentMethod']);` | S14 |
| [`store\routes\api.php:168`](../../store/routes/api.php#L168) | `Route::delete('/payment-methods/{paymentMethodId}', [QuickBooksPaymentController::class, 'removePaymentMethod']);` | S14 |
| [`store\routes\api.php:173`](../../store/routes/api.php#L173) | `Route::get('/activities', [ActivityController::class, 'getActivities']);` | S15 |
| [`store\routes\api.php:174`](../../store/routes/api.php#L174) | `Route::post('/activities/log', [ActivityController::class, 'logActivity']);` | S15 |
| [`store\routes\api.php:179`](../../store/routes/api.php#L179) | `Route::get('/messages', [MessageController::class, 'getMessages']);` | S16 |
| [`store\routes\api.php:180`](../../store/routes/api.php#L180) | `Route::get('/messages/chats', [MessageController::class, 'getChatSessions']);` | S16 |
| [`store\routes\api.php:181`](../../store/routes/api.php#L181) | `Route::post('/messages/chats', [MessageController::class, 'createChatSession']);` | S16 |
| [`store\routes\api.php:182`](../../store/routes/api.php#L182) | `Route::post('/messages/chats/bulk-delete', [MessageController::class, 'bulkDeleteChatSessions']);` | S16 |
| [`store\routes\api.php:183`](../../store/routes/api.php#L183) | `Route::get('/messages/chats/{chatSessionId}', [MessageController::class, 'getChatSessionMessages']);` | S16 |
| [`store\routes\api.php:184`](../../store/routes/api.php#L184) | `Route::delete('/messages/chats/{chatSessionId}', [MessageController::class, 'deleteChatSession']);` | S16 |
| [`store\routes\api.php:185`](../../store/routes/api.php#L185) | `Route::post('/messages/chats/{chatSessionId}/escalate', [MessageController::class, 'escalateChatSession']);` | S16 |
| [`store\routes\api.php:186`](../../store/routes/api.php#L186) | `Route::post('/messages/assistant/chat', [MessageController::class, 'assistantChat'])->middleware('throttle:30,1');` | S16 |
| [`store\routes\api.php:187`](../../store/routes/api.php#L187) | `Route::post('/messages/assistant/attachments', [MessageController::class, 'uploadAssistantAttachment'])->middleware('throttle:20,1');` | S16 |
| [`store\routes\api.php:188`](../../store/routes/api.php#L188) | `Route::get('/messages/unread-count', [MessageController::class, 'getUnreadCount']);` | S16 |
| [`store\routes\api.php:189`](../../store/routes/api.php#L189) | `Route::post('/messages/{id}/read', [MessageController::class, 'markAsRead']);` | S16 |
| [`store\routes\api.php:190`](../../store/routes/api.php#L190) | `Route::post('/messages/mark-all-read', [MessageController::class, 'markAllAsRead']);` | S16 |
| [`store\routes\api.php:191`](../../store/routes/api.php#L191) | `Route::delete('/messages/{id}', [MessageController::class, 'deleteMessage']);` | S16 |
| [`store\routes\api.php:197`](../../store/routes/api.php#L197) | `Route::get('/admin/dashboard/stats', [AdminController::class, 'getDashboardStats']);` | S17 |
| [`store\routes\api.php:198`](../../store/routes/api.php#L198) | `Route::get('/admin/products', [AdminImportedProductController::class, 'all']);` | S17 |
| [`store\routes\api.php:199`](../../store/routes/api.php#L199) | `Route::post('/admin/products/process-content', [AdminImportedProductController::class, 'processContent'])->middleware('throttle:60,1');` | S17 |
| [`store\routes\api.php:200`](../../store/routes/api.php#L200) | `Route::get('/admin/products/content-runs/current', [AdminImportedProductController::class, 'contentRunCurrent']);` | S17 |
| [`store\routes\api.php:201`](../../store/routes/api.php#L201) | `Route::post('/admin/products/content-runs', [AdminImportedProductController::class, 'contentRunStart'])->middleware('throttle:10,1');` | S17 |
| [`store\routes\api.php:202`](../../store/routes/api.php#L202) | `Route::post('/admin/products/content-runs/work', [AdminImportedProductController::class, 'contentRunWork'])->middleware('throttle:120,1');` | S17 |
| [`store\routes\api.php:203`](../../store/routes/api.php#L203) | `Route::post('/admin/products/content-runs/{run}/stop', [AdminImportedProductController::class, 'contentRunStop'])->whereNumber('run');` | S17 |
| [`store\routes\api.php:204`](../../store/routes/api.php#L204) | `Route::get('/admin/products/content-runs/{run}/items', [AdminImportedProductController::class, 'contentRunItems'])->whereNumber('run');` | S17 |
| [`store\routes\api.php:205`](../../store/routes/api.php#L205) | `Route::post('/admin/products/enrich-content', [AdminImportedProductController::class, 'enrichContent'])->middleware('throttle:2,1');` | S17 |
| [`store\routes\api.php:206`](../../store/routes/api.php#L206) | `Route::post('/admin/products/{product}/enrich-content', [AdminImportedProductController::class, 'enrichContent'])->whereNumber('product')->middleware('throttle:20,1');` | S17 |
| [`store\routes\api.php:207`](../../store/routes/api.php#L207) | `Route::get('/admin/imported-products', [AdminImportedProductController::class, 'index']);` | S17 |
| [`store\routes\api.php:208`](../../store/routes/api.php#L208) | `Route::get('/admin/imported-products/supplier-search', [AdminImportedProductController::class, 'supplierSearch']);` | S17 |
| [`store\routes\api.php:209`](../../store/routes/api.php#L209) | `Route::post('/admin/imported-products/import', [AdminImportedProductController::class, 'importSupplierProduct']);` | S17 |
| [`store\routes\api.php:210`](../../store/routes/api.php#L210) | `Route::put('/admin/imported-products/{product}', [AdminImportedProductController::class, 'update']);` | S17 |
| [`store\routes\api.php:211`](../../store/routes/api.php#L211) | `Route::put('/admin/imported-products/{product}/storefront-pin', [AdminImportedProductController::class, 'updateStorefrontPin']);` | S17 |
| [`store\routes\api.php:212`](../../store/routes/api.php#L212) | `Route::post('/admin/imported-products/{product}/enrich-image', [AdminImportedProductController::class, 'enrichImage']);` | S17 |
| [`store\routes\api.php:215`](../../store/routes/api.php#L215) | `Route::get('/admin/customers', [AdminController::class, 'getCustomers']);` | S17 |
| [`store\routes\api.php:216`](../../store/routes/api.php#L216) | `Route::post('/admin/customers/invite', [AdminController::class, 'inviteCustomerUser']);` | S17 |
| [`store\routes\api.php:217`](../../store/routes/api.php#L217) | `Route::put('/admin/customers/users/{userId}', [AdminController::class, 'updateCustomerUser']);` | S17 |
| [`store\routes\api.php:218`](../../store/routes/api.php#L218) | `Route::post('/admin/customers/users/{userId}/special-pricing', [AdminController::class, 'setUserSpecialPricing']);` | S17 |
| [`store\routes\api.php:219`](../../store/routes/api.php#L219) | `Route::post('/admin/customers/users/{userId}/approve', [AdminController::class, 'approveCustomerUser']);` | S17 |
| [`store\routes\api.php:220`](../../store/routes/api.php#L220) | `Route::post('/admin/customers/{companyId}/approve', [AdminController::class, 'approveCustomer']);` | S17 |
| [`store\routes\api.php:221`](../../store/routes/api.php#L221) | `Route::post('/admin/customers/bulk-approve', [AdminController::class, 'bulkApproveCustomers']);` | S17 |
| [`store\routes\api.php:222`](../../store/routes/api.php#L222) | `Route::post('/admin/customers/bulk-delete', [AdminController::class, 'bulkDeleteUsers']);` | S17 |
| [`store\routes\api.php:223`](../../store/routes/api.php#L223) | `Route::post('/admin/customers/bulk-suspend', [AdminController::class, 'bulkSuspendUsers']);` | S17 |
| [`store\routes\api.php:224`](../../store/routes/api.php#L224) | `Route::post('/admin/customers/resend-invite', [AdminController::class, 'resendCustomerInvite']);` | S17 |
| [`store\routes\api.php:225`](../../store/routes/api.php#L225) | `Route::post('/admin/customers/users/{userId}/impersonate', [AdminController::class, 'impersonateCustomerUser']);` | S17 |
| [`store\routes\api.php:228`](../../store/routes/api.php#L228) | `Route::get('/admin/quotes/stats', [AdminController::class, 'getQuoteStats']);` | S17 |
| [`store\routes\api.php:229`](../../store/routes/api.php#L229) | `Route::get('/admin/quotes/pending', [AdminController::class, 'getPendingQuotes']);` | S17 |
| [`store\routes\api.php:230`](../../store/routes/api.php#L230) | `Route::get('/admin/quotes/approved', [AdminController::class, 'getApprovedQuotes']);` | S17 |
| [`store\routes\api.php:231`](../../store/routes/api.php#L231) | `Route::get('/admin/quotes/rejected', [AdminController::class, 'getRejectedQuotes']);` | S17 |
| [`store\routes\api.php:232`](../../store/routes/api.php#L232) | `Route::get('/admin/quotes', [AdminController::class, 'getQuotes']);` | S17 |
| [`store\routes\api.php:233`](../../store/routes/api.php#L233) | `Route::get('/admin/quotes/{quoteId}', [AdminController::class, 'getQuoteDetails']);` | S17 |
| [`store\routes\api.php:234`](../../store/routes/api.php#L234) | `Route::post('/admin/quotes/{quoteId}/approve', [AdminController::class, 'approveQuote']);` | S17 |
| [`store\routes\api.php:235`](../../store/routes/api.php#L235) | `Route::post('/admin/quotes/{quoteId}/reject', [AdminController::class, 'rejectQuote']);` | S17 |
| [`store\routes\api.php:236`](../../store/routes/api.php#L236) | `Route::post('/admin/quotes/bulk-delete', [AdminController::class, 'bulkDeleteQuotes']);` | S17 |
| [`store\routes\api.php:239`](../../store/routes/api.php#L239) | `Route::get('/admin/orders', [AdminController::class, 'getAllOrders']);` | S17 |
| [`store\routes\api.php:240`](../../store/routes/api.php#L240) | `Route::get('/admin/orders/tracking', [AdminController::class, 'getConfirmedOrdersTracking']);` | S17 |
| [`store\routes\api.php:241`](../../store/routes/api.php#L241) | `Route::post('/admin/orders/bulk-delete', [AdminController::class, 'bulkDeleteOrders']);` | S17 |
| [`store\routes\api.php:242`](../../store/routes/api.php#L242) | `Route::get('/admin/orders/{orderNumber}/status', [AdminController::class, 'getOrderStatus']);` | S17 |
| [`store\routes\api.php:243`](../../store/routes/api.php#L243) | `Route::post('/admin/orders/{orderNumber}/cancel', [AdminController::class, 'adminCancelOrder']);` | S17 |
| [`store\routes\api.php:246`](../../store/routes/api.php#L246) | `Route::get('/admin/reports/revenue', [AdminController::class, 'getRevenueReport']);` | S17 |
| [`store\routes\api.php:247`](../../store/routes/api.php#L247) | `Route::get('/admin/reports/top-customers', [AdminController::class, 'getTopCustomers']);` | S17 |
| [`store\routes\api.php:250`](../../store/routes/api.php#L250) | `Route::get('/admin/settings', [AdminController::class, 'getSettings']);` | S17 |
| [`store\routes\api.php:251`](../../store/routes/api.php#L251) | `Route::post('/admin/settings/profile', [AdminController::class, 'updateProfile']);` | S17 |
| [`store\routes\api.php:252`](../../store/routes/api.php#L252) | `Route::post('/admin/settings/api', [AdminController::class, 'updateApiConfig']);` | S17 |
| [`store\routes\api.php:253`](../../store/routes/api.php#L253) | `Route::get('/admin/settings/api/test', [AdminController::class, 'testApiConnection']);` | S17 |
| [`store\routes\api.php:254`](../../store/routes/api.php#L254) | `Route::get('/admin/settings/catalog/status', [AdminController::class, 'getCatalogOperationsStatus']);` | S17 |
| [`store\routes\api.php:255`](../../store/routes/api.php#L255) | `Route::post('/admin/settings/catalog/run', [AdminController::class, 'runCatalogOperation']);` | S17 |
| [`store\routes\api.php:256`](../../store/routes/api.php#L256) | `Route::post('/admin/settings/catalog/start-worker', [AdminController::class, 'startProductsSyncWorker']);` | S17 |
| [`store\routes\api.php:257`](../../store/routes/api.php#L257) | `Route::post('/admin/settings/catalog/stop-all', [AdminController::class, 'stopAllBackgroundJobs']);` | S17 |
| [`store\routes\api.php:258`](../../store/routes/api.php#L258) | `Route::post('/admin/settings/email', [AdminController::class, 'updateEmailSettings']);` | S17 |
| [`store\routes\api.php:259`](../../store/routes/api.php#L259) | `Route::post('/admin/settings/price-sync', [AdminController::class, 'updatePriceSyncSettings']);` | S17 |
| [`store\routes\api.php:260`](../../store/routes/api.php#L260) | `Route::post('/admin/settings/price-sync/run-now', [AdminController::class, 'runPriceSyncNow']);` | S17 |
| [`store\routes\api.php:261`](../../store/routes/api.php#L261) | `Route::get('/admin/settings/price-sync/state', [AdminController::class, 'getPriceSyncRunState']);` | S17 |
| [`store\routes\api.php:262`](../../store/routes/api.php#L262) | `Route::get('/admin/settings/lifecycle/metrics', [AdminController::class, 'getLifecycleCampaignMetrics']);` | S17 |
| [`store\routes\api.php:263`](../../store/routes/api.php#L263) | `Route::get('/admin/settings/runtime/health', [AdminController::class, 'getRuntimeHealth']);` | S17 |
| [`store\routes\api.php:264`](../../store/routes/api.php#L264) | `Route::post('/admin/settings/system', [AdminController::class, 'updateSystemSettings']);` | S17 |
| [`store\routes\api.php:268`](../../store/routes/api.php#L268) | `Route::get('/admin/logs/admins', [AdminController::class, 'getAdminActivityLogs']);` | S17 |
| [`store\routes\api.php:269`](../../store/routes/api.php#L269) | `Route::get('/admin/logs/users', [AdminController::class, 'getUserActivityLogs']);` | S17 |
| [`store\routes\api.php:270`](../../store/routes/api.php#L270) | `Route::post('/admin/logs/bulk-delete', [AdminController::class, 'bulkDeleteActivityLogs']);` | S17 |
| [`store\routes\api.php:273`](../../store/routes/api.php#L273) | `Route::get('/admin/accounts/{account}', [\App\Http\Controllers\AdminAccountController::class, 'show']);` | S17 |
| [`store\routes\api.php:274`](../../store/routes/api.php#L274) | `Route::put('/admin/accounts/{account}', [\App\Http\Controllers\AdminAccountController::class, 'update']);` | S17 |
| [`store\routes\api.php:275`](../../store/routes/api.php#L275) | `Route::post('/admin/accounts/{account}/reset-password', [\App\Http\Controllers\AdminAccountController::class, 'sendReset'])->middleware('throttle:10,1');` | S17 |
| [`store\routes\api.php:276`](../../store/routes/api.php#L276) | `Route::get('/admin/users', [AdminController::class, 'getAdminUsers']);` | S17 |
| [`store\routes\api.php:277`](../../store/routes/api.php#L277) | `Route::post('/admin/users', [AdminController::class, 'createAdminUser']);` | S17 |
| [`store\routes\api.php:278`](../../store/routes/api.php#L278) | `Route::post('/admin/users/{userId}/resend-credentials', [AdminController::class, 'resendAdminCredentials']);` | S17 |
| [`store\routes\api.php:279`](../../store/routes/api.php#L279) | `Route::post('/admin/users/{userId}/suspend', [AdminController::class, 'suspendAdminUser']);` | S17 |
| [`store\routes\api.php:280`](../../store/routes/api.php#L280) | `Route::post('/admin/users/{userId}/activate', [AdminController::class, 'activateAdminUser']);` | S17 |
| [`store\routes\api.php:281`](../../store/routes/api.php#L281) | `Route::put('/admin/users/{userId}/permissions', [AdminController::class, 'updateAdminPermissions']);` | S17 |
| [`store\routes\api.php:282`](../../store/routes/api.php#L282) | `Route::put('/admin/users/{userId}/role', [AdminController::class, 'updateAdminRole']);` | S17 |
| [`store\routes\api.php:283`](../../store/routes/api.php#L283) | `Route::post('/admin/users/bulk-suspend', [AdminController::class, 'bulkSuspendAdmins']);` | S17 |
| [`store\routes\api.php:284`](../../store/routes/api.php#L284) | `Route::post('/admin/users/bulk-activate', [AdminController::class, 'bulkActivateAdmins']);` | S17 |
| [`store\routes\api.php:285`](../../store/routes/api.php#L285) | `Route::post('/admin/users/bulk-delete', [AdminController::class, 'bulkDeleteAdmins']);` | S17 |
| [`store\routes\api.php:286`](../../store/routes/api.php#L286) | `Route::delete('/admin/users/{userId}', [AdminController::class, 'deleteAdminUser']);` | S17 |
| [`store\routes\api.php:289`](../../store/routes/api.php#L289) | `Route::get('/admin/chats', [MessageController::class, 'adminGetEscalatedChats']);` | S17 |
| [`store\routes\api.php:290`](../../store/routes/api.php#L290) | `Route::get('/admin/chats/unread-count', [MessageController::class, 'adminGetEscalatedCount']);` | S17 |
| [`store\routes\api.php:291`](../../store/routes/api.php#L291) | `Route::get('/admin/chats/{chatSessionId}', [MessageController::class, 'adminGetChatSession']);` | S17 |
| [`store\routes\api.php:292`](../../store/routes/api.php#L292) | `Route::post('/admin/chats/{chatSessionId}/reply', [MessageController::class, 'adminReplyToChat']);` | S17 |
| [`store\routes\api.php:293`](../../store/routes/api.php#L293) | `Route::post('/admin/chats/{chatSessionId}/resolve', [MessageController::class, 'adminResolveChat']);` | S17 |
| [`store\routes\api.php:296`](../../store/routes/api.php#L296) | `Route::get('/admin/invoices/stats', [AdminController::class, 'getInvoiceStats']);` | S17 |
| [`store\routes\api.php:297`](../../store/routes/api.php#L297) | `Route::get('/admin/invoices', [AdminController::class, 'getInvoices']);` | S17 |
| [`store\routes\api.php:298`](../../store/routes/api.php#L298) | `Route::post('/admin/invoices/bulk-delete', [AdminController::class, 'bulkDeleteInvoices']);` | S17 |
| [`store\routes\api.php:299`](../../store/routes/api.php#L299) | `Route::post('/admin/invoices/bulk-mark-paid', [AdminController::class, 'bulkMarkInvoicesPaid']);` | S17 |
| [`store\routes\api.php:300`](../../store/routes/api.php#L300) | `Route::post('/admin/invoices/bulk-cancel', [AdminController::class, 'bulkCancelInvoices']);` | S17 |
| [`store\routes\api.php:301`](../../store/routes/api.php#L301) | `Route::put('/admin/invoices/{invoiceId}', [AdminController::class, 'updateInvoiceCharges']);` | S17 |
| [`store\routes\api.php:302`](../../store/routes/api.php#L302) | `Route::get('/admin/invoices/{status}', [AdminController::class, 'getInvoicesByStatus']);` | S17 |
| [`store\routes\api.php:303`](../../store/routes/api.php#L303) | `Route::post('/admin/invoices/{invoiceId}/mark-paid', [AdminController::class, 'markInvoiceAsPaid']);` | S17 |
| [`store\routes\api.php:304`](../../store/routes/api.php#L304) | `Route::post('/admin/invoices/{invoiceId}/resubmit-tdsynnex', [AdminController::class, 'resubmitInvoiceOrderToTdSynnex']);` | S17 |
| [`store\routes\api.php:305`](../../store/routes/api.php#L305) | `Route::post('/admin/invoices/{invoiceId}/send-reminder', [AdminController::class, 'sendInvoiceReminder']);` | S17 |
| [`store\routes\api.php:306`](../../store/routes/api.php#L306) | `Route::get('/admin/invoices/{invoiceId}/pdf', [AdminController::class, 'downloadInvoicePdf']);` | S17 |

### Route scope keys

Scope is lexical, not proof that middleware was successfully registered or applied. API prefixes supplied by bootstrap are not expanded in the declaration column.

| Key | Source | Containing scope |
|---|---|---|
| S01 | `routes\web.php` | bootstrap web file. |
| S02 | `routes\web.php` | bootstrap web file; line 724 `Route::prefix('admin')->group(function () {`. |
| S03 | `routes\web.php` | bootstrap web file; line 743 `Route::prefix('admin')->middleware(['admin', \App\Http\Middleware\ReindexMelaKnowledgeAfterContentChange::class])->group(function () {`. |
| S04 | `routes\web.php` | bootstrap web file; line 743 `Route::prefix('admin')->middleware(['admin', \App\Http\Middleware\ReindexMelaKnowledgeAfterContentChange::class])->group(function () {`; line 870 `Route::middleware(\App\Http\Middleware\EnsureSuperAdmin::class)->group(function () {`. |
| S05 | `routes\api.php` | bootstrap api file; line 7 `Route::prefix('resources')->group(function (): void {`. |
| S06 | `routes\api.php` | bootstrap api file; line 13 `Route::prefix('mela/conversations')->group(function (): void {`. |
| S07 | `store\routes\web.php` | bootstrap web file. |
| S08 | `store\routes\api.php` | bootstrap api file. |
| S09 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`. |
| S10 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 115 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S11 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 126 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S12 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 140 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S13 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 149 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S14 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 162 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S15 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 172 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S16 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 178 `Route::middleware(['auth:sanctum', 'active.user'])->group(function () {`. |
| S17 | `store\routes\api.php` | bootstrap api file; line 51 `Route::prefix('v1')->group(function () {`; line 195 `Route::middleware(['auth:sanctum', 'active.user', 'admin.role'])->group(function () {`. |

The static parser also identified 14 lexical route groups. Bootstrap registers a health route; provider/package routes and runtime overrides are outside this source-only list. In particular, conditional store-bridge branches and dynamically generated legacy routes must be resolved against actual configuration before treating this as a complete deployed endpoint inventory.

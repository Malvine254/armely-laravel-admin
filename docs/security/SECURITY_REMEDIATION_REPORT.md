# Security remediation status

**Incomplete. Do not deploy on the basis of this report.** Source changes have
only partial isolated test coverage. See [the original audit](COMPREHENSIVE_SECURITY_AUDIT.md)
for original evidence and its assessment limitations. Its line references
describe the pre-remediation source and can have shifted.

All rows below still require broader isolated negative and regression tests and
production verification. None is classified Fixed. For unresolved findings,
no finding-specific application file was changed.

## Store payment launch restriction

`STORE_PAYMENTS_ENABLED` defaults to false. With this setting, the four
invoice payment-initiation routes return HTTP 503 and customer invoice
responses omit known top-level hosted-payment URLs. Existing ordering and the
Stripe webhook are not intentionally disabled. The invoice screen's payment
controls remain independently hard-coded off.

This restriction does not revoke previously issued provider-hosted links or
reconcile existing payments. Review and invalidate outstanding links with the
provider as appropriate; test webhook and payment reconciliation before
enabling payments. Invalid flag values fail closed. Verify the effective
production configuration and cached configuration before launch.

## Store email activation

**Partially Fixed; production verification pending.** Email activation could
change a pending account to active merely because its company was approved.
Its expiry calculation also accepted old activation tokens with the installed
Carbon version. `store/app/Http/Controllers/AuthController.php` now verifies
email without changing account status and rejects tokens with missing creation
times or an age of 24 hours or more. Confirmation now requires a POST with a
new password; verification, password replacement, token revocation and
activation-token consumption are transactional. A GET request cannot verify
the account, and the Store confirmation page requires explicit submission.
This reduces registration-password pre-hijacking risk but does not establish
complete protection against every account takeover path.

Public registration now assigns the buyer role and pending status regardless
of submitted privileged fields. Login, registration and verification have
configurable fixed-window source and email-recipient limits. Focused tests passed 27 tests and 126
assertions, including scanner GET, invalid and expired tokens, the exact
24-hour boundary, password replacement, token revocation, restricted pending
access, malicious registration fields and IPv4/IPv6 source/recipient limits.
The full Store suite subsequently passed 355 tests and 2,103 assertions after
the membership and administrator authorization changes. Registration tells
applicants that their account requires approval.

Existing status or company associations are not changed by this code.
New public registrations create an unassigned buyer account and a company
membership request; an explicitly authorized administrator must select or
create a company and approve the individual account. Consumer email domains
are accepted. New companies remain pending until separately approved.
Approval and company suspension no longer change other users' individual
statuses. Legacy administrators with empty permissions must be explicitly
granted `manage_customers` to use the changed approval, editing and suspension
operations. Limits are not progressive and can temporarily affect a targeted
account or shared network; they require a shared cache and trusted proxy
configuration. Advanced scanners and other takeover paths have not been
fully assessed. Previously created owner accounts and associations remain
unchanged. Deployment and production verification have not been performed.

An administrator changing a customer email now clears verification, removes
old activation and reset records and revokes existing access tokens; a role
change also revokes tokens. The customer must request a new activation email
and complete verification. The customer and company edits are transactional.
These changes do not cover every administrative or self-service identity path.

## Additional registration findings

| ID | Status | Root cause and evidence | Implemented control and evidence | Remaining risk |
|---|---|---|---|---|
| SEC-19 | Partially Fixed | Public registration previously assigned company membership based on email-domain match. | [Registration](../../store/app/Http/Controllers/AuthController.php) creates a membership request without assigning a company; [administrator review and invitations](../../store/app/Http/Controllers/AdminController.php) explicitly select or create the company. Focused positive and negative tests passed. | Historical associations remain; verify reviewer authorization, staging UX and all other association paths. |
| SEC-20 | Partially Fixed | Public registration previously assigned the first registrant the owner role, and company approval could activate associated users. | Public registration assigns buyer and pending status; company and individual approvals are separate; company suspension/reactivation preserves individual statuses. | Review historical owners and other privileged account-management paths; granular permissions and audit events are not complete. |
| SEC-21 | Partially Fixed | GET-based verification and a password chosen before email ownership was confirmed allowed scanner activation and registration-password pre-hijacking. | [Confirmation](../../store/app/Http/Controllers/AuthController.php#L471) requires POST and a new password, revokes existing tokens and leaves account approval unchanged; [regression tests](../../store/tests/Feature/LoginRecaptchaTest.php#L296) passed. An isolated browser test followed a synthetic activation link and verified that the account remained pending. | Production delivery and deployment verification, other takeover paths and full membership isolation remain outstanding. |
| SEC-22 | Partially Fixed | Registration rejected common consumer domains and did not have a maintained disposable-domain policy. | `store/app/Services/DisposableDomainFeedUpdater.php` validates and streams the weekly HTTPS feed; `store/database/migrations/2026_12_28_000009_add_disposable_domain_feed_support.php` records policy source and refresh metadata; `store/config/security.php` defines consumer-provider exceptions; the Security Center exposes policy source and last refresh status. Store registration policies support super-admin-managed overrides and exceptions, while manual policies take precedence. Fake-feed tests cover registration rejection, consumer exceptions, manual overrides, unsafe source rejection, oversized/malformed feed rejection and last-good-list preservation. | Corporate forms and other Store forms are not yet integrated with this feed. Verify feed provenance/update operations, IDN normalization, policy administration, legitimate registrations and schedule execution in staging. |
| SEC-23 | Partially Fixed | Administrator creation allowed ordinary administrators to create super administrators and accepted a browser-generated temporary password; several individual administrator-management actions lacked granular authorization. | Creation requires explicit `manage_admins` or super-administrator authority, reserves super-administrator creation for super administrators, and generates the temporary password on the server. Individual credential resend, suspend, activate and delete actions now check authority and target role; credential resets revoke existing tokens. Focused positive and negative tests passed. | Other administrator-management endpoints, MFA, emailed temporary credentials, verification and production authorization still require review. |
| SEC-24 | Partially Fixed | Administrator customer invitations selected companies by email domain, marked invited email addresses verified without confirmation and emailed temporary passwords. | Invitation requires explicit company selection or creation, refuses suspended companies, and uses the existing POST-based email confirmation and password-setting flow; newly created companies remain pending. Resending cannot overwrite an already verified customer's password. Focused tests passed with fake mail. | Verify browser, production delivery, throttling, historical invitations and all other provisioning paths; event logging and comprehensive invitation lifecycle controls remain incomplete. |

| ID | Status | Original vulnerability / root cause | Changed files and control | Remaining risk and production verification |
|---|---|---|---|---|
| SEC-01 | Partially Fixed | Preview fetched caller-selected destinations without network restrictions. | `routes/web.php`: preview routes return 410. | Verify effective deployed routes and egress rules; other outbound integrations remain to be reviewed. |
| SEC-02 | Partially Fixed | Remote HTML was served from the application origin. | `routes/web.php`: remote preview disabled. | Confirm no equivalent route or cached deployment is reachable. |
| SEC-03 | Partially Fixed | Public supplier diagnostic returned exceptions and traces. | `store/routes/api.php`: route removed. | Verify effective deployed routes and generic production errors. |
| SEC-04 | Partially Fixed | Migration provisioned a super administrator with a hard-coded initial password. | Default-admin migration and `database/seeders/AdminSeeder.php`: no automatic account; explicit provisioning credentials. | Historical accounts remain unchanged; verify their state and rotate credentials through approved procedures. |
| SEC-05 | Partially Fixed | Public maintenance scripts accepted insufficiently restricted cross-application administrators. | Both `public/fix_storage.php` files return 410 before executing legacy code. | Legacy code remains in the files; verify deployment and ingress, then remove it through an approved change. |
| SEC-06 | Partially Fixed | Maintenance credentials were accepted in URLs. | Both maintenance scripts return 410 before processing requests. | The old implementation remains unreachable below the guard; historical access logs and credentials need handling. |
| SEC-07 | Partially Fixed | Debug configuration may expose production internals; deployed settings are unknown. | Both application configuration files force Laravel debug mode off when `APP_ENV` is production. Their providers also disable a cached production debug setting and log a critical configuration error. Isolated tests cover both configuration files and both providers. | Deployed environment and cached configuration remain unverified. An incorrect environment label, failures before provider boot with an old configuration cache, and controller-specific error disclosures are not covered. |
| SEC-08 | Partially Fixed | Checkout lacked a strict payable invoice-status allowlist. | QuickBooks checkout and invoice combination now use an explicit `pending`/`issued`/`overdue` allowlist with a positive balance. QuickBooks service also verifies ownership and eligibility; mixed payable/nonpayable checkout requests are rejected. Focused tests passed with a fake payment service. | Existing hosted links, status changes concurrent with checkout, other payment paths and production invoice states require further verification. |
| SEC-09 | Partially Fixed | Merged invoices have no direct order number, bypassing the original quote-expiry check. | `store/app/Http/Controllers/QuickBooksPaymentController.php` validates nested source invoices, ownership, merge links and constituent order/quote expiry before single or bulk checkout. Focused tests passed with a fake payment service. Invalid or excessively large source trees fail closed. | Existing hosted links are not invalidated, provider state and concurrent changes are not reconciled, and other payment paths require review. Verify historical source records and staging behavior before deployment. |
| SEC-10 | Unresolved | Completed Stripe events are not fully reconciled against the obligation and stored session. | None. | Verify deployed webhook and test amount, currency, customer, payment state, replay and stale sessions. |
| SEC-11 | Unresolved | Checkout links can outlive or mismatch invoice obligations. | None. | Verify provider behavior; bind sessions to current obligations and invalidate stale sessions. |
| SEC-12 | Partially Fixed | Invoice merges previously wrote the combined invoice and its sources separately without locking. | Source rows are locked in deterministic order and all changes are committed or rolled back together; mixed ineligible selections are rejected. A simulated update failure rolled back both source and combined invoices. | Verify real concurrent requests and provider interaction; explicit idempotency and stale hosted-link invalidation are still missing. |
| SEC-13 | Partially Fixed | Image response length was checked only after download. | `store/app/Support/BoundedResponseStream.php`, `store/app/Services/RemoteProductImageFetcher.php`: a bounded response sink caps each hop at 10 MiB, disables proxy use and avoids logging complete URLs. Loopback cURL, mock and image-proxy tests passed. | Confirm cURL-backed DNS pinning and proxy-independent egress in staging; review all other outbound clients, slow responses and redirect behavior. |
| SEC-14 | Partially Fixed | Quote input permitted nonexistent or unpriced products, unbounded quantities and totals exceeding the database monetary range. | `store/app/Http/Controllers/QuoteOrderInvoiceController.php` rejects nonexistent and unpriced catalog products, invalid quantities and totals outside the quote column's range; validation errors return HTTP 422. It continues to derive prices and discounts on the server. An isolated MariaDB test covers these rejection cases and a valid request with a forged client price. | Product availability, stock, identifier ambiguity, tax, shipping, supplier reconciliation and every other pricing path are not established by this change. Verify legitimate quantity requirements and staging behavior. |
| SEC-15 | Unresolved | Local cancellation does not itself reconcile supplier and refund state. | None. | Review operational workflows and test integration state transitions. |
| SEC-16 | Partially Fixed | CVs were uploaded to public storage and exposed through direct URLs. | `app/Http/Controllers/HomeController.php`, `app/Http/Controllers/Admin/CareerController.php`, `resources/views/admin/tables.blade.php`: new files use local storage and admin routes. | Legacy public files remain; validate authorization, disk visibility, migration and access controls before relying on this change. |
| SEC-17 | Partially Fixed | Several public email-triggering forms lack established per-source and recipient controls. | Corporate newsletter signup requires expiring confirmation with source/recipient limits and scanner-safe POST confirmation. Corporate contact, consultation, readiness, case-study, resource, blog-download, event, security-documentation and career submissions share source/recipient limits, maintained disposable-domain feed checks, manually managed allow/block policies, and sanitized event recording; applicable CAPTCHA failures and blocked domains create separate sanitized events. Super administrators can manage domain policies and inspect policy history/feed status in the corporate Security Center. The isolated corporate SecurityCenterTest selection passed 17 tests and 157 assertions, covering domain-policy enforcement, session lifecycle, IPv4/IPv6 restrictions, alerts, incidents and audit evidence. Store registration checks administrator policies and the maintained feed. Store login, registration, verification and password-reset flows have source/recipient limits and sanitized events; reset completion and its success event are transactional. Authenticated cart-share email has source/recipient limits and audited outcomes. Price-alert and one-click-unsubscribe endpoints use named source limits with audited, deduplicated throttle events; unsubscribe attempts/outcomes are recorded transactionally with preference changes, without storing the raw link token. The focused Store selection passed 8 tests and 38 assertions; the full isolated Store suite passed 402 tests and 2,525 assertions after these changes. | Other Store public-form paths, CAPTCHA decisions for applicable forms, cross-application centralized audit storage, verified shared cache/proxies and production delivery remain outstanding. Store does not currently implement a newsletter subscription flow, so no Store newsletter double-opt-in behavior was introduced. |
| SEC-18 | Partially Fixed | Readiness score and dimensions were insufficiently constrained. | `app/Http/Controllers/DataReadinessLeadController.php`: bounded dimensions and consistency check. | Confirm all legitimate submissions and negative cases; client-provided answers are still untrusted. |

General verification evidence: earlier focused and combined isolated tests
passed as recorded in [test results](SECURITY_TEST_RESULTS.md). The latest
full isolated Store run passed **404 tests and 2,539 assertions** after the
password-reset, cart-share, price-alert and unsubscribe protections, on the
isolated copy with the updated Store Composer lock (Laravel 12.78.0, PHPUnit
11.5.58). Cart-share email requires an unexpired, Store-generated link owned
by the sender and rebuilds the outgoing URL server-side; the suite covers
invalid links, the outgoing URL and suspended or unapproved senders, with
mocked mail. The corporate
Security Center selection passed **17 tests and 157 assertions** after
restoring its isolated test schema, using the updated corporate lock (Laravel
12.78.0, PHPUnit 11.5.58), including domain-policy enforcement, feed refresh,
sanitized CAPTCHA failure recording, administrator session lifecycle,
temporary IPv4/IPv6 restrictions, deduplicated alert detection and
acknowledgement, incident updates, and audit-evidence retention; PHPUnit
reported one deprecation. Both npm and
Composer dependency audits report zero known findings, and both frontend
builds succeeded with the Store warnings noted in the test report. The
corporate full suite remains blocked because process-isolated tests require
disabled `proc_open`. A run excluding those smoke tests passed 191 tests and
1,299 assertions; all 13 smoke data sets subsequently passed in separate
restricted processes using an isolated copy without the PHPUnit isolation
attributes. A single complete corporate-suite run and production verification
remain outstanding. A further isolated browser test verified the Store
membership-review interface and its synthetic database effects; external mail
and CAPTCHA were simulated.

## Remaining work

Compare the effective-route inventories against the 468 static declarations;
authenticate and
authorize every relevant path; build reusable form, registration and audit
controls; reconcile all payment and supplier flows; complete verification of
test isolation and run the requested suites. The corporate and Store Security Centers remain incomplete. Corporate now
has local database-backed event history, limited dashboard counts, configurable
public-form throttling and configured retention, database-driver-dependent
administrator session tracking/revocation, temporary IPv4/IPv6 network
restrictions for administrator login and password-reset submissions, and
database-backed incident and alert workflows. Cross-application protected
storage, MFA, broader corporate IP enforcement and production controls remain
incomplete. Session controls cover administrator sessions
only when Laravel uses the default MySQL/MariaDB database session store; they
do not establish customer-session monitoring. Store alert thresholds and IP
restrictions are separate. Corporate newsletter double opt-in has focused
test coverage, but production delivery is unverified. Preserve all incident
evidence throughout.

## Store security event history

**Partially implemented; not a complete Security Center.** Corporate admin
authentication successes/failures, logout, reset activity and rate-limited
public submission attempts are also recorded by
`app/Services/SecurityEventRecorder.php` in the corporate `security_events`
table. Super administrators can search corporate events, filter by account
email (keyed hash), source IP and form, and view recorded 24-hour sign-in and
submission counts at `/admin/security`. Public lead/email form routes use
configurable source and recipient limits. The scheduled
`security:prune-events` command removes records older than the configured
retention period (default 365 days).

This corporate store is separate from the Store database; it is not shared
centralized audit storage and is not tamper-resistant against database
writers. Failed-login identities are stored only as keyed hashes, and the
security page displays a short hash reference, not an email address.
Corporate administrator sessions are listed and revocable when the default
MySQL/MariaDB database session store is active. Temporary network restrictions
can be created and revoked by super administrators and apply to login,
password-recovery and password-reset submissions; they support IPv4/IPv6 CIDR,
reject self-lockout and deduplicate blocked-request events for 60 seconds.
Alerts combine configured-window failed sign-ins and blocked events, are
deduplicated by source and time bucket, and can be acknowledged by
super administrators. Incidents can be opened from eligible events, assigned,
updated and resolved with append-only application history; source events tied
to incidents are exempt from event-retention pruning. None of these controls
protect every corporate route or make records tamper-resistant against
database writers. Trusted-proxy attribution, shared cache behavior and
deployment configuration need staging verification.

Store login
successes, incorrect credentials, selected denied logins, CAPTCHA failures,
registration attempts and completions, and selected named authentication-throttle violations
are recorded by `store/app/Services/SecurityEventRecorder.php` in the
`security_events` table. A super-administrator-only endpoint and the Store
security events page support filtering and pagination. The page shows only
the Store events currently captured; it does not display invented metrics.

Events store an actor ID when known, a keyed email hash, source IP, browser
family and generated request ID, not request bodies, passwords, CAPTCHA tokens,
access tokens or raw user-agent strings. Authentication and registration
writes fail explicitly if the event table is unavailable; token creation
and its success event are transactional. Repeated throttle-event records
from one source and flow are suppressed for 60 seconds, so their count is
not a count of all blocked requests. The keyed email hash changes if the
application key changes.

Focused MariaDB tests passed **24 tests and 147 assertions**, covering
collection, secret exclusion, authorization, filters, pagination, rollback
on unavailable audit storage, spoofed forwarding headers and throttle-event
deduplication. The Store frontend build succeeded with existing font-path and
bundle-size warnings. A headless visual preview used synthetic data and mocked
APIs; the integrated browser timed out. A later Playwright run used isolated
Laravel backends and synthetic data to exercise administrator login and load
both Security Centers, including the corporate domain-policy form. Mail and
CAPTCHA were simulated and the corporate screenshot is partially unstyled
because external CDN assets were blocked. This does not verify production.

This is not centralized or tamper-resistant storage. The corporate
application, historical events, failed input validation, many authorization
violations and other event categories remain uncovered. Ordinary administrators
cannot access the new endpoint, and the application has no modification or
deletion endpoint, but database writers retain their existing privileges.
The super-administrator page also lists unexpired Store Sanctum API tokens
and supports audited revocation. These are not necessarily active browser
sessions, and corporate sessions are not included. Token deletion and its
audit record are transactional; token values are not returned by the API.
The page also has a Store-only overview of the last 24 hours of recorded
authentication, registration and throttle events, pending membership
requests, and up to ten IPs with failures or blocks. Access is restricted to
super administrators and is audited. Counts reflect only captured events,
not all threats, and IP addresses are not proof of malicious activity.
Super administrators can open manual incidents against Store events, assign
them to active super administrators and append notes and status changes.
An event can have only one incident; writes and corresponding security events
are transactional, and request IDs link audit entries. The application does
not expose an incident-delete endpoint. This does not implement automatic
alerts, retention or tamper-resistant storage. Operators must not enter
credentials, tokens or sensitive request bodies in incident notes.
Store registration can enforce feed-managed disposable-domain blocks and
manually managed domain blocks or more-specific allow exceptions. The
validated HTTPS feed is refreshed weekly, and failed updates preserve the
last good list. Configured consumer-provider domains and subdomains are
exempt from the feed; manual policies take precedence. Changes and associated
audit events are stored transactionally, and blocked registration attempts
generate sanitized events. Corporate forms using `protect-public-form` now
apply the same maintained feed and super-admin-managed block/allow policies;
domain changes have an application-level history, and blocked requests record
sanitized events. Corporate feed refresh is scheduled daily. Other Store
public forms are not yet covered by the feed.
The migration intentionally refuses rollback to protect event records.
Separate database permissions, independent archival, external alert delivery,
trusted-proxy verification, broader UI verification and production deployment
remain outstanding. The operator chose to keep Store events indefinitely for
now and has no independent archive destination available. This does not change
the corporate retention task.

Store super administrators can now create and revoke time-limited IPv4/IPv6
and CIDR restrictions for authentication, registration, recovery and
verification endpoints. Rules do not cover the rest of the Store or the
corporate application; creation refuses the operator's current source and
is limited to seven days. A scheduled Store detector produces dashboard
alerts when the configured threshold of failed logins and a separate blocked
signal are both observed for one IP. Alert acknowledgement is audited, and
newly detected matching events require renewed attention. Store super
administrators can configure this detector's thresholds; settings changes
and history are transactional with audit events. Event deduplication
and overlapping detection windows affect counts, and IP addresses are not
proof of abuse. Email/webhook alerting, independent tamper-resistant storage,
centralized corporate monitoring and production proxy verification remain
outstanding.

## Advanced monitoring and abuse-prevention roadmap

The following requirements extend the existing remediation; they are not
implemented or verified by this roadmap. Apply them to both applications
without weakening existing authentication, tenant isolation or form controls.
Use isolated fixtures and fake integrations; do not modify live accounts or
send real notifications.

1. **Identity and registration:** replace domain-based automatic company
   association with an authorized invitation or verified approval workflow.
   Keep roles, permissions, discounts and approval state server-controlled;
   never grant administration based on an email domain. The current Store
   [registration flow](../../store/app/Http/Controllers/AuthController.php#L269)
   now creates a membership request and accepts consumer domains. The
   administrator invitation path now requires explicit company selection and
   email confirmation. New registrations
   receive the buyer role, while historical owner assignments remain.
   Require expiring, throttled email-ownership verification. Store
   registration now uses a maintained feed with configured consumer-provider
   exemptions and audited manual exceptions. Apply equivalent disposable
   domain enforcement to corporate forms and other applicable Store forms,
   while preserving legitimate consumer and unfamiliar-domain registrations.
2. **Trusted events and detection:** record successful and failed logins,
   registration and verification attempts, reset and CAPTCHA failures,
   unauthorized access, protected-field modification, upload and form abuse,
   blocked outbound requests and payment-integrity violations. Include UTC
   time, application, outcome, reason, actor where available, safe session
   reference and appropriately restricted IP and device details. Use
   configured trusted proxies, support IPv4 and IPv6, and validate the
   deployment topology before trusting forwarded headers. Avoid raw tokens,
   credentials, full request bodies and invasive fingerprinting. Risk rules
   must combine signals and support low, medium, high and critical levels
   with graduated enforcement; IP or VPN use alone is not proof of abuse.
3. **Access and sessions:** provide audited IP/CIDR restrictions with reasons,
   expiry, approval and false-positive review. Automatic restrictions must be
   temporary and proportionate; allowlists never bypass authorization.
   Implement authorized session visibility, individual and account-wide
   revocation, and reauthentication after password changes, suspension or
   unfamiliar-device risk. Never expose raw session tokens.
4. **Security Center:** use real, access-controlled data in the existing admin
   design for overview and trends, login activity, active sessions,
   registration security, IP management, email-domain policies, incidents,
   protected audit logs and security settings. Restrict sensitive personal
   information and prevent ordinary administrators from deleting or changing
   security evidence. Audit privileged security actions, support configurable
   retention, and provide incident assignment, notes and resolution history.
5. **Alerts and verification:** deliver configurable dashboard and email
   alerts, and optional explicitly approved webhook notifications, with
   deduplication and no live sends in testing. Cover suspicious privileged
   logins, authentication and registration campaigns, privilege or
   cross-company violations, payment anomalies and form abuse. Test every
   new control positively and negatively, including spoofed headers,
   legitimate registrations, revocation and alert deduplication. Use the
   existing restricted MySQL test account and schemas; never run overlapping
   tests against those shared schemas.

The user has now identified the suspicious registration incident date as
December 25, 2026. This is not independent verification of its timeline or
impact. Preserve the available evidence and derive incident-specific test
fixtures only from verified observations, without copying personal data.

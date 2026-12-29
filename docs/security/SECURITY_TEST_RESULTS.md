# Security test results

**Incomplete.** Focused local tests, runtime route enumeration, isolated
frontend builds and initial regression runs have been performed. Dependency
audits now report no known advisories, but the complete regression and
security suites, production checks and live integration tests remain
outstanding.

## Checks performed

- PHP syntax validation passed for 24 changed PHP files.
- Both PHPUnit XML files parsed and both Composer manifests validated.
- Standalone probes with a stub parent confirmed each test base rejects a
  missing disposable-instance opt-in and rejects an incorrect database host
  before invoking the parent setup. This does not prove complete isolation.
- Direct PHP probes confirmed both maintenance scripts terminate with HTTP
  410 before application bootstrap. These are not web-server or deployment
  tests.
- Both attempted PHPUnit guard checks failed before test execution: the
  corporate PHPUnit installation could not load its application class and the
  Store autoloader was missing. No test assertions ran.
- After provisioning, the restricted test account connected to both test
  databases and was denied access to both configured application databases.
  Its grants use escaped database names and contain no global privileges.
- Following isolated dependency restoration, 38 focused tests passed with
  381 assertions:
  - Corporate: administrator authentication and CAPTCHA, CV download
    authorization and traversal rejection, disabled previews, headers,
    readiness-score validation, route registration and client pages:
    26 tests, 327 assertions.
  - Store: image-proxy destination and redirect checks, removed supplier debug
    route, account permissions, CAPTCHA login and registration, reset tokens,
    invoice ownership and mocked invoice notifications: 12 tests, 54 assertions.
- The Store fixture cases were run individually, resetting only
  `armely_store_test` before each case. The tests do not establish safe
  per-test isolation for an unattended full Store suite.
- The new schema guard passed focused and combined tests on MariaDB 10.4.32
  using Laravel's MySQL driver, not Oracle MySQL. The combined corporate run
  passed 20 tests and 128 assertions; the combined Store run passed 19 tests
  and 80 assertions. The Store guard holds both test-schema advisory locks and
  clears both schemas before each test because Store code can query the
  corporate schema. These locks protect only cooperating processes.
- An initial full Store run executed 319 tests and 1,840 assertions but failed
  with seven errors, 13 failures and one risky test. It exposed MySQL fixture
  incompatibilities, missing fake supplier configuration, a MariaDB migration
  incompatibility and additional failures. Fixture and migration changes made
  afterward were exercised in the subsequent full Store runs described below.
  The fresh-install marketing migration now declares an explicit timestamp
  default for MariaDB 10.4; editing that migration does not alter databases
  where it has already run.
- A second full Store run executed 322 tests and 1,912 assertions with one
  queue-fixture error. After faking that queue, a focused run covering the
  failing case, image proxy, marketing migration and schema isolation passed
  14 tests and 43 assertions. A subsequent full Store run passed 322 tests
  and 1,916 assertions. A later full Store run, with an externally supplied
  test-only application key, also passed 322 tests and 1,916 assertions.
- An initial full corporate run aborted because process-isolated tests require
  `proc_open`, which the offline runner disables to prevent subprocesses from
  escaping the network restrictions. A subsequent run excluding that class
  executed 156 tests and 973 assertions, with five errors and five failures.
  Some failures reflect missing isolated-client fakes and fixture differences;
  a subsequent targeted run executed 48 tests and 220 assertions with two
  failures. One concerns newsletter update-notification expectations; the
  other concerns a test's temporary public-path setup, which has since been
  changed. A subsequent run of the corporate guard and resource-download
  tests passed 26 tests and 136 assertions. Neither corporate full-suite
  attempt was successful.
- A later full corporate run also aborted at a process-isolated test because
  the offline runner disables `proc_open`. No complete suite result was
  produced; subprocess and network restrictions were not relaxed.
- A later corporate run excluding the process-isolated smoke-test class
  aborted with PHP's 150-second execution-time error while checking
  `information_schema` during test-schema cleanup. PHPUnit did not report
  final test or assertion counts for that run. Its cause has not been
  established; the shared database environment must not be assumed idle
  merely because cooperating test runners use advisory locks.
- On the existing isolated MariaDB test schemas, a Store authentication,
  account-management and schema-isolation run passed 20 tests and 87
  assertions after the activation changes. Tests cover a valid activation,
  pending and suspended status preservation, restricted pending-user access,
  expired or missing token timestamps, the 24-hour boundary and a registration
  response. CAPTCHA and email integrations were faked. This does not verify
  company-membership authorization or the deployment environment.
- A subsequent full Store suite passed 329 tests and 1,945 assertions with the
  activation changes. Afterward, a type annotation was added to a test helper;
  the focused 20-test, 87-assertion run passed again with that final annotation.
- Following the explicit POST/password confirmation and registration-limit
  changes, a focused Store run passed 26 tests and 120 assertions. It exercises
  scanner GET rejection, password replacement and existing-token revocation,
  pending access, malicious role fields, invalid and expired tokens, and
  source/recipient throttles across IPv4 and IPv6. CAPTCHA, password-breach
  verification and email integrations were faked. The updated Store frontend
  build succeeded with the existing font-path and large-chunk warnings. An
  attempted isolated browser check timed out, so the interactive confirmation
  workflow has not been browser-verified.
- The complete Store suite then passed **335 tests and 1,978 assertions**
  against the isolated MariaDB test schemas with the confirmation and
  throttling changes.
- After adding login throttling and clearing stale temporary-password state on
  confirmation, the focused Store run passed **27 tests and 126 assertions**.
  The full suite above preceded those two changes. A final full Store run
  subsequently passed **336 tests and 1,984 assertions**.
- After implementing independent company membership review and approval,
  a focused Store run passed **40 tests and 212 assertions**. It covered
  same-domain and consumer registrations without automatic membership,
  malicious role and status fields, explicit existing-company selection,
  new-company approval separation, suspended-company rejection, explicit
  customer-management permissions, status-change bypass attempts, the new
  migrations, and preservation of individual statuses on company suspension.
  CAPTCHA, password-breach checks and email delivery were faked. The changed
  Store frontend built in the isolated copy with the existing font and chunk
  warnings. Browser interaction and actual concurrent requests were not
  verified. A subsequent change added locking and an additional test for
  bulk approval; the 40-test result predates that change.
- A full Store run after the bulk-approval locking change passed **350 tests
  and 2,072 assertions**. This run preceded the later administrator
  provisioning, invitation and membership-review audit-field changes; it is
  not evidence for those later changes.
- Following those changes and administrator lifecycle authorization changes,
  the isolated Store authentication and account-management selection passed
  **46 tests and 245 assertions**. The first attempt failed because a new test
  incorrectly expected HTTP 201 from an existing HTTP 200 endpoint; correcting
  the expectation produced the passing result. Tests use fake mail, CAPTCHA
  and password-breach verification. The reviewer and company association are
  retained on new membership requests, but these records are not a protected
  security-audit system.
- The complete Store suite subsequently passed **355 tests and 2,103
  assertions** on the isolated MariaDB schemas with the final backend
  changes. The final Store frontend build also succeeded in an isolated copy,
  with the existing unresolved font-path and large-chunk warnings. The
  membership review interface has not been browser-tested.
- After replacing domain-selected customer invitations and emailed temporary
  passwords with explicit company selection and email confirmation, a
  focused Store run passed **50 tests and 274 assertions** with fake mail,
  CAPTCHA and password-breach checks. It covers scanner GET rejection, manual
  password setting, company isolation and safe invitation resend. The updated
  Store frontend built in the isolated copy with the existing font-path and
  chunk warnings; browser interaction remains unverified.
- Payment eligibility tests passed **4 tests and 25 assertions**, including
  payable statuses, zero balances, merged/cancelled invoices, mixed bulk
  selections and another customer's invoice. QuickBooks was mocked; real
  provider reconciliation and payment-link invalidation were not tested.
- Following the transactional invoice-merge change, the invoice lifecycle
  selection passed **6 tests and 37 assertions**. A simulated failure during
  the second source update verified rollback of the combined invoice and
  both source changes. The first attempt failed because the test actor's
  in-memory status was unset; explicitly setting the fixture status fixed it.
  Concurrent requests were not exercised.
- A complete Store run after customer-invitation and payment-eligibility
  changes passed **361 tests and 2,147 assertions**. That run preceded
  the invoice-merge transaction and subsequent customer-edit changes.
- A subsequent full Store run passed **363 tests and 2,159 assertions**
  after the merge transaction, but before the customer-edit changes. After
  those changes the account, invitation, invoice and isolation selection
  passed **59 tests and 325 assertions**, including email re-verification,
  token revocation on role or email change, and rejection without partial
  writes when a company domain conflicts.
- The complete Store suite after the customer-edit changes passed
  **366 tests and 2,173 assertions** against the isolated MariaDB test
  schemas. This does not resolve the outstanding corporate-suite failures,
  production checks or real payment-provider verification.
- After adding combined-invoice source validation, the final invoice lifecycle
  selection passed **7 tests and 52 assertions** and the full Store suite
  passed **367 tests and 2,188 assertions**. The focused cases cover valid
  nested sources, expired and missing quotes, foreign orders and invoices,
  incorrect merge links, duplicate sources and the 1,000-node tree limit.
  QuickBooks was mocked. This does not test pre-existing hosted payment URLs
  or concurrent changes between validation and provider checkout.
- Following Store security event collection, the focused authentication
  selection passed **24 tests and 147 assertions**, and the complete Store
  suite passed **372 tests and 2,233 assertions**. Tests use synthetic users
  and fake CAPTCHA and mail integrations. They cover selected event types,
  redaction, super-administrator access, filtering, pagination, a spoofed
  forwarding header, refusal to drop evidence on rollback, transactional
  token rollback when audit storage fails, and throttle-record deduplication.
  Corporate event collection, IP attribution behind real proxies, independent
  audit storage and production behavior were not verified.
- The Store quote-submission security test passed **1 test and 22 assertions**
  on the isolated MariaDB schemas. It rejects missing and unpriced products,
  invalid or excessive quantities and an out-of-range amount, and confirms a
  valid quote uses the server catalog price instead of a client-supplied
  price. The queue is faked. It does not verify supplier pricing, availability,
  shipping, or production integrations. The complete Store suite subsequently
  passed **373 tests and 2,255 assertions**.
- A corporate newsletter and production-debug selection passed **14 tests and
  127 assertions** on isolated MariaDB, with fake mail and one PHPUnit
  deprecation. It covers confirmation, expiry, replay, resends, suppression
  preservation, scanner GETs, unsubscribe POSTs, source and recipient
  throttling, mail failure and expired-request pruning. The existing newsletter
  notification test was corrected to exercise the repository's established
  new-content-only notification policy: it asserts edits send nothing and
  verifies all recipients for newly published content. Email delivery and
  browser behavior through a real mail provider remain unverified. It also
  verifies CSRF enforcement, one-click unsubscribe, and confirmation-link
  origin handling with an untrusted Host header.
- A broader corporate security selection passed **49 tests and 381
  assertions** before the final blank-environment debug safeguard. The
  focused 14-test selection above covers that subsequent safeguard.
- The Store authentication and production-debug selection passed **25 tests
  and 149 assertions**, and the subsequent full Store suite passed **374 tests
  and 2,257 assertions** on isolated MariaDB.
- After adding Store API-token management, a focused authentication and
  production-debug selection passed **27 tests and 166 assertions**. It
  included role restrictions, redaction, expiry filtering, audited revocation
  and transaction rollback when event storage is unavailable. A subsequent
  full Store run passed **376 tests and 2,278 assertions**. After that run,
  an additional test was added to verify that a revoked bearer token cannot
  authenticate; the updated focused selection passed **28 tests and 173
  assertions**. The full suite was not rerun with that additional test.
- After adding the Store security overview, the authentication and debug
  selection passed **29 tests and 186 assertions**. A subsequent change
  restricted event aggregates to the Store application; the overview test
  then passed **1 test and 13 assertions**, including authorization, the
  time window, application filtering and recorded overview access. The full
  suite has not been rerun with the overview. The Store frontend build
  succeeded with the existing font-path and large-chunk warnings. Browser
  verification against a live test backend remains outstanding.
- The Store authentication and debug selection passed **31 tests and 219
  assertions** after adding manual incidents. It covers super-administrator
  access, creation from an event, duplicate rejection, assignment validation,
  status and note history, audit correlation and rollback when history storage
  fails. The Store frontend built in the isolated copy with the existing font
  and chunk-size warnings. The interface has not been browser-verified against
  a live backend.
- A subsequent full Store suite passed **382 tests and 2,355 assertions**
  after adding manual domain policies. Later changes added policy-history
  access and IDN normalization; the updated authentication and debug
  selection passed **33 tests and 254 assertions**. The full suite was not
  rerun with those later changes. Tests used isolated MariaDB schemas and
  faked mail and CAPTCHA services. The updated frontend built successfully;
  its real-backend browser behavior remains unverified.
- After adding temporary authentication IP restrictions and the initial
  combined-signal alert detector, the complete Store suite passed **387
  tests and 2,411 assertions**. Later changes added account-wide API-token
  revocation and alert acknowledgement history with renewed attention for
  newly detected events. The updated security and account selection passed
  **71 tests and 502 assertions**, including those changes; the full suite
  has not been rerun with them. Tests used the isolated MariaDB schemas and
  fake external integrations. The updated Store frontend built successfully
  with the existing font and chunk-size warnings. Browser verification against
  a live test backend remains outstanding.
- A later complete Store suite passed **389 tests and 2,429 assertions**
  after account-wide token revocation and alert acknowledgement history, but
  before persistent alert settings. After adding persistent settings, four
  focused alert tests passed **53 assertions**, covering configured detection
  thresholds and time windows, authorization, deduplication and rollback on
  audit-history failure. The updated Store frontend build succeeded with the
  existing font-path and large-chunk warnings. These results do not establish
  browser behavior or a complete Security Center.
- The complete Store suite subsequently passed **391 tests and 2,451
  assertions** with the persistent alert settings and threshold tests, using
  the isolated MariaDB schemas and fake external integrations. This run
  preceded the later event IP-normalization change. A subsequent focused run
  passed **4 tests and 75 assertions**, including equivalent IPv6 and
  IPv4-mapped addresses in event searches and alert detection.
- The final complete Store run after IP normalization passed **392 tests
  and 2,459 assertions** against the isolated MariaDB schemas.
- Corporate `SecurityCenterTest` and `AdminSecurityTest` passed **14 tests
  and 112 assertions** on the isolated MariaDB test schema. Coverage includes
  sanitized authentication events, super-admin Security Center access,
  public-form route registration, source and recipient throttling, and
  retention pruning. The run reported one PHPUnit deprecation. These focused
  tests do not establish production cache/proxy configuration, cross-app
  centralization or complete Security Center controls.
- All 13 corporate administrator-page smoke datasets passed individually
  (**26 assertions**) in fresh, network-restricted PHP processes. To avoid
  PHPUnit's disabled `proc_open`, the isolation attributes were removed only
  from the disposable test copy while each dataset ran in its own process;
  the repository file and disposable copy were then restored. PHPUnit
  reported deprecations. This segmented smoke run is not a full corporate
  suite result.
- A corporate run excluding those separately executed smoke datasets completed
  **172 tests and 1,121 assertions**, with one error and one failure. The
  failing cases referenced an unused controller view and an outdated default
  demo URL. Their corrected tests passed in a focused run of **10 tests and
  45 assertions**. The corporate test base now restores the PHP execution-time
  limit after each test, preventing a request-level timeout change from
  carrying over to later tests. The session runner retained network and
  subprocess restrictions and used a longer test-process time limit.
- The corporate run excluding the separately executed smoke datasets
  subsequently passed **172 tests and 1,124 assertions**, with a PHPUnit
  deprecation. All 13 smoke datasets were then rerun individually and passed
  with **26 assertions**; the disposable copy was restored afterward. Across
  the segmented runs, 185 tests and 1,150 assertions passed. This is not a
  single uninterrupted full-suite run.
- The Store frontend built in the isolated copy. A headless screenshot using
  synthetic data and mocked APIs shows the new history page; it is not an
  end-to-end live-backend test. The integrated browser preview timed out.
- A loopback-only cURL check accepted a 500-byte image response and aborted a
  response exceeding 10 MiB without writing beyond the limit. A Guzzle mock
  also verified exact-limit acceptance and overflow rejection. These checks do
  not establish complete outbound-request protection.
- Both Vite production builds succeeded in separate copies without live
  environment files. The Store build reported unresolved runtime font paths
  in the stripped copy and a large JavaScript chunk.
- Both npm audits and both Composer audits completed with no reported
  vulnerabilities/advisories after compatible dependency updates. These are
  point-in-time lockfile audits, not a guarantee against undisclosed or future
  advisories.
- Pint passed the new bounded-stream file but reported existing formatting
  issues in the image fetcher. PHP syntax and targeted IDE diagnostics were
  also checked; a full static-analysis suite remains outstanding.
- Laravel resolved 285 corporate and 200 Store non-vendor route entries in the
  isolated copies. See [corporate routes](corporate-effective-routes.json) and
  [Store routes](store-effective-routes.json). Methods can be grouped in one
  entry; these counts are not directly comparable with static declarations.
  This is not a route-by-route security assessment or proof of deployed routes.

## Latest verification

- The isolated corporate `SecurityCenterTest` run passed **17 tests and 157
  assertions** after adding disposable-domain enforcement, administrator
  session tracking/revocation, temporary IP restrictions, alerts, and
  incidents.
  Coverage includes blocked disposable submissions, allowed Gmail addresses,
  manual exceptions, feed-refresh failure preservation, and super-admin-only
  policy changes. Session cases verify that listing omits raw session IDs,
  revocation deletes the matching database session, audit records include
  actor/subject/session references, logout ends its tracked session, and a
  revoked session is denied on its next middleware check. IP cases verify
  IPv4/IPv6 matching, super-admin-only management, self-lockout prevention,
  revocation, and deduplicated blocked-source events. Alert/incident cases
  verify combined-signal detection, deduplication, acknowledgement, settings
  history, append-only incident updates, and preservation of linked event
  evidence during retention. PHPUnit reported one deprecation; the suite
  exited successfully.
- A synthetic event captured by the test has `event_type=public_form.captcha_failed`,
  `outcome=blocked`, `application=corporate`, `form_name=mela-security` and
  `source_ip=127.0.0.1`; its account identifier is an HMAC, not the submitted
  email. No CAPTCHA token or request body is stored.
- A blocked disposable-domain attempt records
  `event_type=public_form.email_domain_blocked` with a keyed account hash and
  form name; the automated test verifies the raw email is absent from the
  event record.
- Corporate implementation includes `app/Services/SecurityDomainPolicy.php`,
  `app/Services/DisposableDomainFeedUpdater.php`,
  `database/migrations/2026_12_29_000001_create_security_domain_policies.php`,
  `app/Http/Middleware/ProtectPublicForm.php`, and the super-admin management
  UI in `app/Http/Controllers/Admin/SecurityCenterController.php` and
  `resources/views/admin/security/index.blade.php`. The scheduled refresh
  command is `php artisan security:refresh-disposable-domains`.
- Administrator session controls are in `app/Services/AdminSessionRegistry.php`,
  `app/Http/Middleware/TrackAdminSession.php`, and
  `database/migrations/2026_12_29_000002_create_corporate_admin_sessions.php`.
  They apply only to the default MySQL/MariaDB database session store, hash
  framework session identifiers, and record audited revocation; customer
  sessions and alternate session connections are not covered.
- Temporary corporate IP restrictions use
  `app/Services/SecurityIpRestrictions.php`,
  `app/Http/Middleware/RestrictSecurityIp.php`, and
  `database/migrations/2026_12_29_000003_create_security_ip_restrictions.php`.
  The current middleware scope is admin login, password recovery, and password
  reset submissions; trusted-proxy attribution remains pending verification.
- Corporate alert and incident services use
  `app/Services/SecurityAlertDetector.php`,
  `database/migrations/2026_12_29_000004_create_security_incidents_and_alerts.php`,
  `routes/console.php`, and the super-admin workflow in
  `app/Http/Controllers/Admin/SecurityCenterController.php`. The detector is
  scheduled every five minutes; event retention preserves events attached to
  incidents.
- PHP syntax checks and Pint passed for the added services, migration and
  focused tests. PHP language-server diagnostics reported no new errors in the
  domain services, mail validator, middleware or Security Center controller.
  Existing low-severity diagnostics remain in other larger controllers.
- Both npm audits and both Composer audits reported zero vulnerabilities or
  advisories after dependency updates. Corporate Composer audit completed
  cleanly; Store's first update hit a transient Windows metadata-file lock,
  then `composer install` reconciled the written lock successfully before its
  clean audit.
- Both production Vite builds succeeded. The corporate build completed
  without warnings. The Store build still warns about unresolved runtime font
  paths and a JavaScript chunk over 500 kB. No real-backend browser screenshot
  was produced in this verification pass.
- The isolated full Store regression suite passed **402 tests and 2,525
  assertions** after the password-reset, cart-share, price-alert and
  unsubscribe protections. The first run had one fixture failure because
  `AdminAccountManagementTest` did not create the newly required
  security-event schema; the fixture now runs the two event migrations, and
  the complete rerun passed. Tests used the isolated MariaDB schema and fake
  mail integration (Laravel 12.78.0, PHPUnit 11.5.58). This full run preceded
  the later cart-share link ownership restriction.
- The subsequent focused cart-share selection passed **3 tests and 19
  assertions**, covering generated links, delivery failure, throttling and
  rejection of external, modified, nonexistent and other users' links.
  Mail delivery was mocked. This result preceded additional assertions for
  the outgoing URL and suspended or unapproved senders.
- The full isolated Store suite then passed **404 tests and 2,539
  assertions**, including those additional cart-share checks. Mail delivery
  was mocked; both disposable test schemas were cleared for the run.
- Following the additional price-alert and unsubscribe throttle/event controls,
  the focused isolated selection passed **8 tests and 38 assertions**. It
  covers per-source and per-recipient limits, sanitized throttle and delivery
  events, invalid and successful password resets, rollback when reset audit
  storage fails, and unsubscribe outcome logging. Email integration was
  mocked. The subsequent full Store regression rerun passed 402 tests and
  2,525 assertions.
- After the latest Store suite cleared the isolated corporate schema, the corporate
  `SecurityCenterTest` selection passed **17 tests and 157 assertions** and
  recreated its test tables. PHPUnit reported one deprecation.
- The corporate full suite still cannot run under the safe runner because its
  process-isolated tests require disabled `proc_open`. The focused corporate
  tests passed **11 tests and 80 assertions** after installing the updated
  corporate lock in its isolated copy (Laravel 12.78.0, PHPUnit 11.5.58);
  PHPUnit reported one deprecation.
- Local migration status was checked: all 70 corporate migrations were already
  applied to `armely_main`. With explicit authorization, the empty local
  `armely_store` database was created and all 93 Store migrations were applied.
  Separate disposable MySQL schemas were migrated for the browser checks.
- A later Playwright run against isolated Laravel backends passed **10
  scenarios**: corporate newsletter signup and confirmation, contact
  submission, corporate administrator login and domain-policy form, Store
  registration and client-side confirmation validation, pending-membership
  login rejection, activation, password-reset request and completion, and
  Store administrator login and Security Center overview. The actual generated
  activation and reset links were followed using a simulated `/store` mount.
  Checks against the disposable databases verified the synthetic contact,
  active subscriber, verified pending user, membership request, password-reset
  event and new password, and consumption of the activation and reset tokens.
  Mail and CAPTCHA were simulated, external network requests were blocked, and
  no real email was sent. Screenshots used synthetic data; blocked external CDN
  assets left the corporate screenshot partially unstyled. These checks do not
  cover every form, production delivery, infrastructure, or deployed behavior.
- A subsequent isolated Playwright check exercised the Mela documentation
  request when email delivery fails: it displayed the same-origin fallback
  link and downloaded a synthetic PDF from the signed URL. It also checked
  missing and cross-origin fallback links, the email-success response, and
  visible guidance for an invalid download link. External requests and actual
  mail were blocked. The focused `MelaAiPageTest` selection passed **8 tests
  and 43 assertions**, with one PHPUnit deprecation.
- With the current source synced into the isolated workspace, the complete
  Store suite passed again: **404 tests and 2,539 assertions**. Both frontend
  production builds passed; the Store build reported unresolved runtime font
  paths and a chunk-size warning. Two focused corporate event-registration
  protection tests passed **2 tests and 7 assertions**, with one PHPUnit
  deprecation. They cover blocked domains and per-recipient limits using
  `work_email`, including requests carrying an unrelated `email` field.
- The 10 isolated Playwright scenarios and the Mela fallback checks described
  above passed again with the current source and builds. Three additional
  corporate browser scenarios passed: consultation, private-event registration
  and job application. Database checks confirmed one synthetic record for
  each, and verified the uploaded synthetic CV in private storage. The
  consultation test exercised the rendered custom select. Mail, CAPTCHA and
  external HTTP remained simulated or blocked; a synthetic DNS response was
  used for the test email domain. These results do not cover every form or
  verify real integrations, deployed asset paths or production configuration.
- A new full corporate-suite attempt stopped without final counts when
  PHPUnit tried to use `proc_open` for a process-isolated smoke test. That
  function remains disabled by the test safety boundary; this attempt does not
  establish a passing corporate suite.
- A separate corporate run excluding `AdminPageSmokeTest` completed **191
  tests and 1,185 assertions**, with one error, 11 failures and one PHPUnit
  deprecation. Most failures involved missing security tables in individual
  test fixtures; one involved Symfony's test request factory decoding
  HTML-encoded query separators. After correcting those fixtures and the
  encoded-link test input, the affected selection passed **46 tests and 478
  assertions**, with one PHPUnit deprecation. This selection is not a full
  corporate suite. A subsequent run excluding `AdminPageSmokeTest` passed
  **191 tests and 1,299 assertions**, with one PHPUnit deprecation. The
  original process-isolated PHPUnit mode and therefore a single complete
  corporate-suite run remain unverified under the safe runner.
- The 13 `AdminPageSmokeTest` data sets subsequently passed separately, with
  **26 assertions** total and a PHPUnit deprecation reported in each run.
  Each data set ran in a fresh restricted PHP process. The process-isolation
  attributes were removed only from the isolated copy for these runs, then
  restored; PHP networking and subprocess functions remained disabled. These
  results and the 191-test selection are separate runs, not a single complete
  corporate-suite result.
- The reported PHPUnit deprecation came from a legacy data-provider
  docblock in `EmailLayoutConsistencyTest`. After replacing it with a PHPUnit
  attribute, that selection passed **11 tests and 44 assertions**, with no
  PHPUnit deprecation reported. The 191-test run predates this metadata change.
- Another isolated Playwright run repeated the 10 corporate and Store
  scenarios above. It then reviewed the newly registered synthetic Store
  account through the administrator interface, explicitly selecting an
  existing approved synthetic company. Database checks confirmed its active
  buyer status, selected company and recorded reviewer. Mail, CAPTCHA and
  external requests remained simulated or blocked.
- The corporate and Store root font URLs returned the font with
  `font/ttf` in the isolated server setup. The Store's simulated
  `/store/fonts/armely.ttf` URL instead returned HTML with HTTP 200. This does
  not establish how the production mount routes static files; verify that URL
  and the actual rendered font on the target deployment.
- The corporate AI readiness popup is commented out in the public layout, so
  its interactive form was not browser-tested as an available page feature.
- With Store payment initiation disabled, an isolated invoice-lifecycle
  selection passed **10 tests and 98 assertions**. It covered the four
  blocked initiation routes, an ungated mocked Stripe webhook, hiding known
  top-level hosted URLs in an invoice detail response, preserving stored
  invoice data, and enabled-mode invoice access. The Store frontend build
  succeeded with the existing font-path and bundle-size warnings. These
  results do not verify provider behavior or revoke existing external links.
- The subsequent full isolated Store suite passed **407 tests and 2,572
  assertions** with the payment restriction. After strengthening the
  response assertions, a focused selection passed **3 tests and 41
  assertions**, checking both list and detail responses, unchanged stored
  invoice data, fail-closed invalid configuration and the mocked webhook.
  The full-suite result precedes only that test-assertion strengthening.

## Disposable MySQL requirements

Do not point these tests at existing application databases. With operator
authorization, two new empty test databases, `armely_corporate_test` and
`armely_store_test`, were created on the existing local MySQL server at
`127.0.0.1:3306`. The new `armely_test` account has database-level privileges
on those exact names and no global privileges. Its password is stored encrypted
with Windows user protection in this session's private files, outside the
repository. The test base
requires `ARMELY_DISPOSABLE_MYSQL=1` and rejects its dedicated configuration
cache file. The opt-in is an operator assertion, not proof of isolation;
reconfirm server identity, privileges and database isolation before each run.
Supply the test account's password through `DB_PASSWORD` without committing or
printing it. Never use live credentials.

The test base now clears the approved test schemas per test and blocks
unfaked Laravel HTTP requests. Store full-suite compatibility has been tested;
corporate full-suite compatibility is not yet established. It rejects
application roots containing `.env` or `.env.testing`;
run it from an isolated working copy and supply the test credential through
the process environment. Supply a separate test-only 32-byte base64 key as
`ARMELY_TEST_APP_KEY`; the guard uses it as `APP_KEY`. Never use the
application's real key. Test runs used copies without live environment files, fake
service credentials, blocked PHP network and subprocess primitives, a
sanitized process environment and test fakes. The application bootstrap can
write cached views and logs, so use an isolated working copy and fake
integrations. These databases share a server with other local databases;
test credentials must not have privileges on them. Do not run these tests
while another non-cooperating process uses either test schema: advisory locks
cannot protect such processes.

## Required verification

Expand tests to all authentication and authorization boundaries, ownership,
private file uploads and legacy files, form abuse, URL and token handling,
outgoing requests, payment reconciliation, concurrency, event logging and
regression behavior. Compare runtime routes with the static inventory and
review each effective route. Complete dependency audits, builds and static
analysis without sending private source or secrets to third parties.

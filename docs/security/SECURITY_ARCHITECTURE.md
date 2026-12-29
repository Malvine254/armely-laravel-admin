# Security architecture

**Work in progress, not an implemented or validated target architecture.**

```mermaid
flowchart LR
    Browser --> Ingress[Ingress and bot controls - verify]
    Ingress --> Main[Corporate Laravel]
    Ingress --> Store[Store Laravel]
    Main --> MainDB[(Corporate MySQL)]
    Store --> StoreDB[(Store MySQL)]
    Main --> Private[Private CV storage - new uploads]
    Main --> Legacy[Legacy public CVs - migration pending]
    Main --> Mail[Mail integrations]
    Store --> Providers[Payment and supplier integrations]
    Main -. planned .-> Events[Protected security events and alerting]
    Store --> StoreEvents[(Store security events)]
    StoreEvents --> SecurityHistory[Super-admin event history]
```

Current source disables the remote preview and standalone web maintenance
entry points, changes new CV uploads to local storage, and bounds product
image response writes. Actual storage
permissions, access paths, effective routes, production ingress and network
boundaries remain unverified. Historical CVs remain in their original
locations. See [remediation status](SECURITY_REMEDIATION_REPORT.md).

Shared protections should use consistent server-side validation, abuse
controls, sanitized event schemas, ownership checks and outbound-request
policies across both applications. Shared code must respect their separate
deployment and trust boundaries. The Store has a limited database-backed
security event history; it is not centralized across the applications and is
not tamper-resistant against database writers. Integration traffic must be
faked in isolated testing.

## Security Center implementation status

The corporate and Store administration interfaces remain application-local,
not one centralized Security Center. The corporate page currently provides
event history and overview, plus super-admin domain policy management,
administrator-session controls, temporary IP restrictions for admin
authentication and password-reset submissions, alert detection/acknowledgement,
and incident tracking. The
Store has additional session, incident, alert, IP and domain controls.
Remaining requirements include cross-application reporting and further
monitoring. Corporate administrator sessions are listed and revocable when
the default MySQL/MariaDB database session store is active; this does not
cover customer sessions or alternate session connections. Event collection must not
rely on client-supplied forwarding headers until trusted proxy boundaries are
configured and verified. IP and device signals are not identity proofs.
Company membership must require an authorized invitation or approval rather
than a domain match. Allowlisting must not bypass authentication, permissions
or tenant isolation.

The Store records selected login, registration, CAPTCHA and named
authentication-throttle events in its `security_events` table. The
super-administrator-only history interface supports filtering and pagination.
Store password-reset requests are source- and recipient-throttled, and reset
completion is source- and account-throttled. Sanitized events record requests,
delivery outcomes, reset success/failure, and named throttles; reset completion
and its success event commit in one transaction. Cart-share email has separate
source and recipient limits with audited attempt and delivery outcomes. It
accepts only a valid cached Store-generated cart-share link belonging to the
sender and constructs the outgoing link server-side. These
controls do not yet cover every public Store form; the price-alert endpoints
and one-click unsubscribe now use named source limits that record deduplicated
throttle events. Unsubscribe attempts and outcomes are audited in the same
transaction as preference changes; unsubscribe tokens are not recorded.
Remaining Store public-form paths still need route-by-route review.
The same interface includes a 24-hour Store-only overview of recorded event
counts, pending membership requests and up to ten source IPs with recorded
failures or blocks. Viewing the overview is itself audited. These figures
represent only collected events, not a complete count of threats or proof
that a source is malicious.
The application exposes no event modification or deletion endpoint, but its
database account can still modify records; separate storage privileges and
tamper-resistant archival remain necessary. The Store security page also lists
unexpired Sanctum API tokens and permits super administrators to revoke them;
each revocation is transactional with an event identifying the actor, subject
and token ID. Super administrators can also revoke an account's current
Store API tokens in an audited transaction; this does not prevent subsequent
sign-ins or cover a token issued concurrently after revocation. These records
are not a complete list of browser sessions or
evidence that a person is currently online. Super administrators can manually
open a Store incident from an event, assign it to an active super administrator,
and append status changes and notes. Incident writes and their audit events
are transactional, with request IDs linking the incident history to the event
log. Incident records are not automatic detections or tamper-resistant
against database writers; notes are operator-entered and must not contain
secrets. Store registration and corporate forms protected by
`protect-public-form` enforce feed-managed disposable-domain blocks and
manually managed allow/block policies. The corporate Security Center exposes
policy management only to super administrators, with a paginated policy list,
policy-change history, and the last successful feed status. Policy writes and
their audit events are transactional. Blocked requests record a keyed account
hash and form name, not the raw email or request body. Each application has
its own tables and updater. Corporate event registration uses `work_email`
for domain policy, recipient throttling and event attribution; an unrelated
`email` field cannot override the registered address. The Store scheduler
refreshes a format- and size-validated HTTPS feed weekly; the corporate
scheduler refreshes daily.
Both preserve the last good feed on failure and store a content hash and
domain count. Configured consumer-provider domains and subdomains are exempt
from the feed; manual policies take precedence. Other Store public forms not
using this registration or form middleware are not covered by this control.
The feed source is the public
[`disposable-email-domains` blocklist](https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf).
Operators can run `php artisan security:refresh-disposable-domains` for a
controlled refresh; production requires each application's Laravel scheduler
to run its configured schedule. Review the stored refresh timestamp, domain
count and content hash after updates, and use audited manual allow policies
for approved exceptions rather than editing feed-managed rows.
Store super administrators can create and revoke time-limited IPv4/IPv6
restrictions, including CIDR ranges. These apply only to Store authentication,
registration, recovery and verification endpoints, not other Store routes or
the corporate site. Source attribution depends on correctly configured trusted
proxies. Block-event logging is deduplicated for 60 seconds per restriction
and source, so event counts are not complete request counts.
New Store events normalize IPv6 and IPv4-mapped IPv6 addresses before storage
so equivalent forms are grouped for detection. Existing records are not
rewritten; older noncanonical forms may remain separate in searches and alerts.

A scheduled Store detector combines recorded failed logins and blocked
security events from the same source. It stores deduplicated alerts for each
configured time bucket, and super administrators can acknowledge them with
an append-only application-level history. If later matching events are
detected, an acknowledged alert needs attention again. Overlapping windows can
produce alerts in adjacent buckets for some of the same events. Alerts are
not proof of malicious activity and do not automatically block anyone. Store
super administrators can change the detector's time window and two thresholds;
changes and their application-level history are recorded transactionally with
an audit event. The stored settings override the `SECURITY_ALERT_*` defaults
and apply on the next detector run. They do not change authentication rate
limits or configure other detection rules. Store security events do not have
an automatic retention task. Any future pruning must coordinate with incident
and alert creation and preserve linked evidence and request history. The
operator chose to keep Store events indefinitely for now; no independent
archive destination is currently available. This choice does not change the
separate corporate retention task.
The corporate application now records admin login successes and failures,
logout and password-reset activity, plus attempts and throttles from the
public email/lead forms, in its own `security_events` table. Its super-admin
Security Center page provides searchable, paginated history and actual
24-hour counts. Form source and recipient limits are configurable; the daily
retention task prunes events after the configured 30-to-3650-day period.
Applicable CAPTCHA-protected forms also record `public_form.captcha_failed`
with a keyed account hash rather than the submitted email or CAPTCHA token.
The corporate protected-form middleware rejects feed-blocked domains and
records `public_form.email_domain_blocked`. This is a parallel
application-local implementation, not cross-application
centralized storage. Records remain mutable by database writers. Corporate
administrator sessions are listed and revocable when the default
MySQL/MariaDB database session store is active. The registry stores a hash of
the framework session ID, and revocation deletes the corresponding database
session and appends an event containing actor, subject and internal session
record references. It does not expose raw session IDs or cover customer
sessions, non-database drivers, or separate session connections. Super
administrators can create and revoke temporary IPv4/IPv6 CIDR restrictions
for authentication and password-reset submissions; self-lockout is rejected
and blocked-source events are deduplicated for 60 seconds. Those restrictions
do not apply to every corporate route. A five-minute scheduled detector
combines failed sign-ins and blocked events using configurable thresholds,
deduplicates alerts by source/time bucket and supports audited acknowledgement.
Authorized super administrators can open, assign, update and resolve
incidents from relevant events; changes are appended to incident history.
Events linked to incidents are retained beyond the normal event-retention
window. These controls are application-local and not tamper-resistant against
database writers. Trusted-proxy attribution and production delivery remain
unverified. Refer to the
[remediation roadmap](SECURITY_REMEDIATION_REPORT.md) for the outstanding work.

## Test isolation

The shared test guard checks the restricted account and approved schema
grants, acquires advisory locks and clears the test schemas before each test.
Store tests lock both schemas because Store code can query the corporate
schema. Locks coordinate only cooperating processes. PHPUnit must run from
isolated working copies without environment files, with external test
credentials and a separate test key; see [test results](SECURITY_TEST_RESULTS.md).
The nested Store test base loads the shared helper from this repository's
root, so running Store tests from a standalone Store checkout requires that
helper to be supplied separately.

## Corporate newsletter

New and returning newsletter subscribers receive a confirmation email; existing
active subscriptions remain active. Confirmation tokens are stored as hashes
with an expiry, and the emailed URL places the token in a fragment so it is
not sent in the initial GET. The standalone confirmation page removes that
fragment and requires a CSRF-protected POST. Confirming consumes outstanding
tokens for the address. Unsubscribe links show a confirmation page on GET;
POST applies the request, including token-authorized one-click requests.

Signup limits use source and keyed-recipient cache keys, while selected events
are written to the corporate application log without token or email values.
These logs are not centralized audit records. A scheduled command prunes expired
confirmation requests. Delivery, scheduler operation, reverse-proxy access-log
redaction for legacy unsubscribe URLs, trusted proxies and shared cache
behavior require staging and production verification.

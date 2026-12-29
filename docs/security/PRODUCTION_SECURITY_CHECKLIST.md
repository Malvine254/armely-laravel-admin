# Production security checklist

These are **operator actions, not actions performed**. Follow change control,
preserve evidence first and coordinate with service owners.

1. Restrict confirmed exposure of preview, maintenance and diagnostic
   endpoints at ingress; check deployed route and web-server behavior.
   Impact: affected diagnostic and preview functionality becomes unavailable.
2. Verify production effective `APP_DEBUG=false`, cached configuration, TLS,
   trusted proxies, firewall/egress, hosting access, bot controls and log
   retention. Configuration changes require the normal deployment procedure.
3. Inventory the historically provisioned administrator and other privileged
   accounts; preserve access and identity logs, review activity and authorized
   ownership, then rotate or disable affected credentials using approved
   account recovery. Impact: users or integrations may need to reauthenticate.
4. Treat credentials exposed through prior session output as potentially
   compromised. Identify owners and dependent integrations, create replacement
   secrets in the approved secret store, update consumers, verify service
   health, then revoke old secrets. Coordinate rotation to avoid outages; do
   not put secret values in tickets, logs or this repository.
5. Inventory legacy public CV objects and access logs. Preserve evidence and
   backups, map every database record to its file, copy to restricted private
   storage, verify authorized downloads and reconcile counts and checksums.
   After approval, remove public exposure and verify direct URLs no longer
   work. Impact: old public links cease working; administrators need authorized
   access. Do not delete the only copy or alter applicant records without
   approval.
6. Verify real payment provider configuration and reconcile outstanding
   invoices, merged records and stale links before enabling changed payment
   behavior. Do not initiate refunds or financial transactions without
   explicit authorization.
7. Deploy only after isolated security and business regression tests,
   route-cache review, rollback planning and approvals. Verify live controls
   without sending unsolicited messages or executing financial transactions.
8. Before enabling the changed product image fetcher, confirm that direct
   outbound connections are permitted and cURL DNS pinning is active. The
   fetcher deliberately bypasses configured HTTP proxies; environments that
   require a proxy may lose remote product images until a separately reviewed
   proxy-compatible design is available.
9. Before deploying the Store activation change, coordinate the revised
   approval workflow: email verification no longer activates a pending user,
   and confirmation requires setting a new password and revokes existing
   access tokens. Deploy the updated frontend and backend together: legacy
   GET activation calls now return 405.
   Review previously activated accounts and their company associations using
   preserved registration, verification and approval records; do not alter
   accounts without authorization. Confirm that authorized administrators
   can review pending users and that verification links expire as expected.
   Public registration now requires explicit review rather than automatic
   company association; customer invitations also require explicit company
   selection and email confirmation. The GET visit
   no longer verifies an account, but advanced scanner behavior and complete
   email-ownership protection still require staging verification.
10. Configure and verify the Store login, registration and verification limits,
    trusted proxy boundaries and a shared, atomic production rate-limit
    cache. Defaults are documented in the Store example environment file.
    Incorrect proxy configuration or shared networks can cause inaccurate
    attribution and false positives; allowlists must not bypass access checks.
    Recipient-based limits can temporarily restrict legitimate users targeted
    by repeated attempts; monitor and tune thresholds with the service owner.
11. Before any deployment, back up and test the Store migrations and deploy
    the matching backend and frontend together. New registrations remain
    unassigned until an authorized reviewer selects or creates a company;
    newly created companies also require separate approval. Grant
    `manage_customers` explicitly to appropriate administrators (or use an
    authorized super administrator); empty legacy permissions no longer
    authorize these approval, edit and suspension actions. Reviewers must
    verify company membership independently. New companies may have a null
    domain; validate dependent integrations and rollback procedures. The
    nullable-domain migration refuses rollback while null domains exist.
    Historical company associations and owner roles are not changed. Company
    suspension and reactivation now leave individual statuses unchanged and
    no longer send the previous per-user status emails; arrange appropriate
    company-level communications. Unassigned applicants cannot sign in until
    membership has been reviewed.
12. Review administrator provisioning before deployment. Creating an
    administrator now requires explicit `manage_admins` permission or a
    super administrator, and only a super administrator can create another
    super administrator. The server generates temporary passwords for
    administrators. Customer invitations require selecting or creating a
    company, and customers must confirm email and set their own password;
    new companies require separate approval. Existing verified customer
    accounts must use password recovery rather than invitation resend.
    Verify frontend, backend and mail delivery together. Individual
    administrator credential resend, suspend, activate and delete actions
    require explicit `manage_admins` permission or a super administrator;
    ordinary administrators cannot perform these actions on super
    administrators. Credential resend revokes existing access tokens.
    Changing a customer's email now requires the customer to obtain a new
    activation link and verify the address; existing access tokens are revoked.
    Role changes also revoke existing tokens.
13. Validate invoice status values against the `pending`, `issued` and
    `overdue` checkout allowlist before release. Bulk checkout now rejects
    the entire selection if any invoice is not payable. Previously issued
    hosted links are not invalidated by this change; reconcile and handle
    them with the payment provider before relying on the control.
    Test concurrent invoice combinations and rollback with representative
    data before deployment; idempotency and provider-link invalidation remain
    incomplete.
14. Before deploying Store event collection, back up and apply the new
    `security_events` migration with the corresponding application release.
    Login and registration can fail if this table is unavailable. The
    migration refuses rollback to preserve evidence; establish and test a
    separately approved backup and archival procedure. Restrict database
    write access and configure independent tamper-resistant storage and
    retention before treating these records as protected audit evidence.
    Verify super-administrator access, proxy IP attribution and shared cache
    behavior in staging. Throttle records are deduplicated per source and flow
    for 60 seconds; they are not a complete count of blocked requests. An
    application-key rotation prevents matching historical email hashes with
    the new key; plan investigations and key handling accordingly.
    Apply both Store security-event migrations before releasing the updated
    recorder. The second adds subject and token identifiers; it also refuses
    rollback to preserve evidence. Test privileged token listing and
    revocation in staging, including the effect of revoking the operator's
    own token. The listing covers Sanctum API tokens, not browser sessions.
    Apply and back up the incident migration with the matching release before
    enabling the incident interface. Its rollback is intentionally blocked to
    preserve records. Test manual creation, assignment, history and access
    restrictions in staging; incident notes are operator-entered and must not
    contain secrets or sensitive request bodies. Establish independent
    retention and database write restrictions before relying on this history
    as protected audit evidence.
    Apply and back up the domain-policy and disposable-feed migrations with
    the matching release. Store registration requires these tables; rollback
    is blocked to preserve records. Confirm IDN normalization, review manual
    blocks/exceptions and configured consumer-provider feed exemptions, and
    test legitimate consumer/business registrations. The Store scheduler
    refreshes the approved HTTPS feed weekly; ensure scheduled commands can
    reach the source and verify the last-success metadata. The controlled
    manual refresh is `php artisan security:refresh-disposable-domains`.
    Failed or malformed updates preserve the prior list. Domain-feed enforcement is
    limited to Store registration; corporate forms and other Store forms are
    not yet integrated. Rules can still deny legitimate users if misconfigured.
    Apply and back up the IP restriction and security alert migrations before
    releasing their matching code. Store authentication, registration and
    recovery endpoints require the IP restriction table, even when no
    restrictions exist. These restrictions do not cover other routes or the
    corporate application. Verify trusted proxy boundaries and IPv4/IPv6
    attribution before creating restrictions; a shared or misidentified
    source can block legitimate users. Maximum rule lifetime is seven days.
    Ensure the Laravel scheduler runs the detection command, validate and tune
    its three `SECURITY_ALERT_*` defaults, and test dashboard acknowledgement
    and redetection. Super administrators can override these defaults through
    persisted detector settings; review their history and verify authorization
    and the effective values in staging. Existing logs deduplicate some blocks and are not counts
    of all blocked traffic. The detector sends no external notification, and
    adjacent windows can report overlapping events. Configure independent
    retention, database access and alert delivery separately.
15. Before deploying the newsletter changes, back up the corporate database and
    apply the new confirmation-table migration with the matching application
    release. Verify confirmation and unsubscribe links with a controlled test
    mailbox, including email security scanners and link-rewriting providers.
    Existing active subscriptions are not reset. New and returning subscribers
    must explicitly confirm; an unsubscribe link now requires a POST, and
    token-based one-click POSTs are CSRF-exempt. Mask unsubscribe tokens in
    web-server, proxy and monitoring logs. Configure a shared atomic cache,
    trusted proxy boundaries and a canonical HTTPS `APP_URL` for confirmation
    emails; invalid or non-HTTPS production URLs reject new signup requests.
    Configure the `NEWSLETTER_SOURCE_PER_MINUTE`,
    `NEWSLETTER_EMAIL_PER_HOUR` and `NEWSLETTER_CONFIRMATION_MINUTES` limits.
    Ensure the scheduler runs `newsletter:prune-confirmations`; without it,
    expired requests for addresses that never retry remain stored.
16. Set `APP_ENV=production` and `APP_DEBUG=false` in both applications and
    rebuild configuration caches. The new code forces debug off for the
    production label and logs a critical error if debug was requested; it
    cannot identify a production deployment mislabeled as another environment
    or guarantee safe errors before providers boot using an old cache.
17. Before releasing corporate security-event collection, back up the
    corporate database and apply `2026_12_28_000005_create_security_events_table.php`
    with the matching code. Confirm the restricted deployment account can
    insert and read events and that the super-admin-only Security Center is
    reachable only after authentication. Configure
    `SECURITY_PUBLIC_FORM_SOURCE_PER_MINUTE`,
    `SECURITY_PUBLIC_FORM_RECIPIENT_PER_HOUR` and
    `SECURITY_AUDIT_RETENTION_DAYS` (30 through 3650 days). Verify a shared
    atomic cache, trusted proxy boundaries, scheduled `security:prune-events`
    execution, backup/archival and database access controls. Form and login
    requests write an event; authentication can fail if its audit table is
    unavailable. These records are application-local and not tamper-resistant
    or centralized with the Store. Corporate admin session revocation requires
    the default MySQL/MariaDB database session store; IP restrictions currently
    cover admin authentication and password reset submissions. Verify proxy
    attribution, cache behavior, scheduled five-minute alert detection,
    incident-evidence retention and these controls in staging before relying
    on them. Broader route-level IP enforcement and external alert delivery
    remain unimplemented.

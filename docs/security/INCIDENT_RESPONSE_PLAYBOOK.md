# Incident response playbook

1. Record the incident owner, scope, UTC timeline and incident identifier.
   Preserve relevant access, application, identity, database and provider logs
   with access restrictions, integrity checks and retention. Avoid passwords,
   tokens, payment details and unnecessary personal data in notes.
2. Confirm the year and timezone of the December 25 registrations. Correlate
   registration and activation events, account status and role changes,
   sessions, administrator actions and protected-resource access using
   reliable identifiers. Missing logs mean the outcome is unknown.
3. With authorization, contain confirmed exposure at ingress or identity
   controls while preserving evidence. Coordinate credential revocation and
   session invalidation; record potential availability impact.
4. Assess affected customer data, payment state and privilege changes; involve
   legal and privacy teams under applicable notification procedures.
5. Reconcile accounts and integrations only with explicit approval. Do not
   delete suspicious accounts or change production records merely to clean up
   evidence.
6. After containment, document verified findings, gaps, recovery, owner,
   follow-up tests and monitoring changes. Current centralized event logging
   and alerting have not been implemented or verified.

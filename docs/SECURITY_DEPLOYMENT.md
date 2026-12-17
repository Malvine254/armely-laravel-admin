# Security deployment and rollback

Not ready for production security sign-off: resolve the items marked unresolved
in `SECURITY_AUDIT.md`, especially default credentials, MFA, existing-session
revocation, recovery enumeration, and dependency advisories.

Before deployment, back up the database and verify the configured shared cache
supports Laravel atomic locks. Configure the `ADMIN_LOGIN_*`, `ADMIN_RESET_*`,
and `ADMIN_PASSWORD_RESET_EXPIRE` variables from `.env.example`, then rebuild
the configuration cache using the normal deployment process. Ensure at least
one active Super Admin is available before restricting administrator management.
Review proxy trust, HTTPS, cookies, Apache headers, PHP `expose_php`, reset-link
access logs, and CSP behavior in a staging environment.

No schema migration was added. Rolling back these code and configuration
changes removes the new restrictions; clear and rebuild the configuration cache
after rollback. Password changes, consumed reset tokens, and rotated remember
tokens are not undone by a code rollback. Do not restore an old database merely
to recover them.

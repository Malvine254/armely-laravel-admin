# Security test results

The targeted tests use SQLite and an in-memory cache, not production services.
They exercise the admin-management authorization boundary, reset-token expiry
and sequential reuse, remember-token rotation, login limits and their expiry,
successful-login counter reset, reset request limits, and report-only CSP.

SQLite does not validate production row-lock concurrency. The in-memory cache
does not validate cross-process locking or shared-cache availability. MFA,
existing-session revocation, production cookies and headers, and recovery
enumeration remain unverified or unresolved.

Run:

```powershell
php artisan test tests\Feature\AdminSecurityTest.php tests\Feature\SecurityHeadersTest.php tests\Feature\AdminPageSmokeTest.php
```

The administrator dashboard smoke case is skipped on SQLite because its
queries require MySQL.

The targeted security, admin smoke, profile-photo, and client-page run completed
with 28 passed, one skipped, and 126 assertions. No concurrency or production
tests were run.

# Security assessment

This assessment is incomplete and is not a production security certification.

| Security control | Before | After | Evidence | Status |
|---|---|---|---|---|
| Admin login and reset throttling | No route-level limit | Account and IP limits with cache locks | `ThrottleAdminAuthentication`, `AdminSecurityTest` | Implemented but awaiting verification under concurrency and deployment cache |
| Admin management authorization | Any active administrator | Super Admin required | `EnsureSuperAdmin`, `AdminSecurityTest` | Implemented and verified |
| Login CAPTCHA | No login challenge | Google reCAPTCHA required for main admin and store logins | `AdminLoginRecaptchaTest`, store `LoginRecaptchaTest` | Implemented but awaiting live configuration verification |
| Reset-token expiry | No expiry check | Configurable, 30 minutes by default | `AuthController`, `AdminSecurityTest` | Implemented and verified |
| Reset-token reuse | Best-effort deletion | Transaction and row lock | `AuthController`, `AdminSecurityTest` | Implemented but awaiting production database concurrency verification |
| Reset session revocation | No revocation | Remember token rotated; existing sessions remain active | `AuthController` | Unresolved |
| Administrator MFA | None | Unchanged | `AuthController` | Unresolved |
| Reset account enumeration | Different responses for known accounts | Unchanged | `AuthController::sendResetLink` | Unresolved |
| CSP | Existing middleware not registered in active bootstrap | Report-only; no reporting endpoint | `bootstrap/app.php`, `SecurityHeadersTest` | Implemented but awaiting verification |
| Other response headers | Apache configuration present | Still depends on web server configuration | `public/.htaccess` | Requires external configuration |
| Dependencies | Locked Composer packages have reported advisories | No upgrades attempted | `composer audit --locked --no-interaction --format=summary` | Unresolved |

Additional high-risk finding: the historical default-admin migration contains a
hardcoded initial password. Existing installations must check whether that
account exists and rotate its credentials immediately. This work does not
remove the credential or prove that any deployment is affected.

The local Composer audit reported 144 advisories affecting 21 packages.
Production proxy configuration, installed package versions, authentication
exposure, and server-delivered headers have not been independently verified.

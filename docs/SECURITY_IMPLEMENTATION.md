# Security implementation status

The active Laravel bootstrap now registers the existing CSP middleware in
report-only mode. The policy is not enforced and has no reporting endpoint.
Its inline-script allowance and integration list still require an inventory
and browser compatibility testing.

Administrator-management routes require an active Super Admin. Login checks
for an active account and returns a generic credential failure. Login and
password-reset requests have independent account and IP counters. Reset tokens
expire and are consumed in the password-update transaction; remember tokens
are rotated. Existing authenticated sessions are **not** revoked.

The main administrator login and store customer and administrator logins
require server-verified Google reCAPTCHA on every attempt. Login fails closed
if the keys or verification service are unavailable.

MFA, adaptive challenges, complete session revocation, security notifications,
and the security dashboard are not implemented. Password recovery still
reveals whether an administrator exists. Do not treat this implementation as
completion of the requested security program.

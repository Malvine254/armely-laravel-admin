<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SecurityDomainPolicy
{
    public function isBlocked(string $email): bool
    {
        $at = strrchr($email, '@');
        if ($at === false || \strlen($at) < 2) {
            throw ValidationException::withMessages(['email' => ['A valid email domain is required.']]);
        }
        if (! function_exists('idn_to_ascii')) {
            throw new RuntimeException('International domain normalization is unavailable.');
        }

        $domain = idn_to_ascii(substr($at, 1), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($domain === false) {
            throw ValidationException::withMessages(['email' => ['A valid email domain is required.']]);
        }

        $labels = explode('.', strtolower($domain));
        $candidates = [];
        while (\count($labels) >= 2) {
            $candidates[] = implode('.', $labels);
            array_shift($labels);
        }

        $policies = DB::table('security_domain_policies')
            ->whereIn('domain', $candidates)
            ->pluck('action', 'domain');
        foreach ($candidates as $candidate) {
            if ($policies->has($candidate)) {
                return $policies[$candidate] === 'block';
            }
        }

        return false;
    }
}

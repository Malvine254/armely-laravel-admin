<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

class SecurityIpRestrictions
{
    public function normalizeNetwork(string $value): string
    {
        $parts = explode('/', trim($value));
        if (\count($parts) > 2 || ! \filter_var($parts[0], FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('Enter a valid IPv4 or IPv6 address or CIDR range.');
        }

        $packed = inet_pton($parts[0]);
        $bits = \strlen($packed) === 4 ? 32 : 128;
        if (isset($parts[1]) && ! preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1])) {
            throw new InvalidArgumentException('Enter a valid CIDR prefix.');
        }

        $prefix = isset($parts[1]) ? (int) $parts[1] : $bits;
        if ($prefix > $bits) {
            throw new InvalidArgumentException('Enter a valid CIDR prefix.');
        }

        if ($bits === 128 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            if ($prefix < 96) {
                throw new InvalidArgumentException('IPv4-mapped IPv6 ranges must have a prefix of at least 96.');
            }

            $packed = substr($packed, 12);
            $prefix -= 96;
        }

        return inet_ntop($packed).'/'.$prefix;
    }

    public function normalizeAddress(string $address): string
    {
        return explode('/', $this->normalizeNetwork($address), 2)[0];
    }

    public function matches(string $address, string $network): bool
    {
        return IpUtils::checkIp($this->normalizeAddress($address), $network);
    }

    public function matchingRestriction(string $address): ?object
    {
        $address = $this->normalizeAddress($address);
        $restrictions = DB::table('security_ip_restrictions')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderBy('id')
            ->get(['id', 'network']);

        foreach ($restrictions as $restriction) {
            if (IpUtils::checkIp($address, $restriction->network)) {
                return $restriction;
            }
        }

        return null;
    }
}

<?php

namespace App\Services;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AdminSessionRegistry
{
    public function isAvailable(): bool
    {
        $table = (string) config('session.table', 'sessions');
        $connection = config('session.connection');

        return config('session.driver') === 'database'
            && \in_array(DB::connection($connection)->getDriverName(), ['mysql'], true)
            && ($connection === null || $connection === DB::getDefaultConnection())
            && preg_match('/^[A-Za-z0-9_]+$/D', $table) === 1
            && Schema::connection($connection)->hasTable($table)
            && Schema::hasTable('security_admin_sessions');
    }

    public function touch(Request $request, Admin $admin): bool
    {
        if (! $this->isAvailable()) {
            return true;
        }

        $sessionHash = $this->sessionHash($request);
        $tracked = DB::table('security_admin_sessions')
            ->where('session_hash', $sessionHash)->first();
        if ($tracked?->revoked_at !== null) {
            $this->deleteStoredSession($sessionHash);

            return false;
        }

        $now = now();
        $ip = $request->ip();
        DB::table('security_admin_sessions')->upsert([[
            'session_hash' => $sessionHash,
            'admin_id' => $admin->getKey(),
            'account_hash' => hash_hmac('sha256', strtolower(trim((string) $admin->getAttribute('email'))), (string) config('app.key')),
            'source_ip' => \is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $this->normalizeAddress($ip) : null,
            'browser' => $this->browser($request->userAgent() ?? ''),
            'created_at' => $now,
            'last_activity' => $now,
            'revoked_at' => null,
        ]], ['session_hash'], ['admin_id', 'account_hash', 'source_ip', 'browser', 'last_activity']);

        return true;
    }

    public function markLogout(Request $request): void
    {
        if (! $this->isAvailable()) {
            return;
        }

        DB::table('security_admin_sessions')
            ->where('session_hash', $this->sessionHash($request))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public function deleteStoredSession(string $sessionHash): int
    {
        if (! $this->isAvailable()) {
            return 0;
        }

        $table = (string) config('session.table', 'sessions');
        if (! preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
            throw new RuntimeException('Configured session table name is invalid.');
        }

        return DB::connection(config('session.connection'))
            ->table($table)->whereRaw('SHA2(id, 256) = ?', [$sessionHash])->delete();
    }

    public function sessionHash(Request $request): string
    {
        return hash('sha256', (string) $request->session()->getId());
    }

    private function normalizeAddress(string $address): string
    {
        $packed = inet_pton($address);

        return $packed === false ? $address : (string) inet_ntop($packed);
    }

    private function browser(string $agent): string
    {
        foreach (['Edg/' => 'Edge', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $marker => $name) {
            if (str_contains($agent, $marker)) {
                return $name;
            }
        }

        return 'Other';
    }
}

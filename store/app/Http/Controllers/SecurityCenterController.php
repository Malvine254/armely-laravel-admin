<?php

namespace App\Http\Controllers;

use App\Services\SecurityEventRecorder;
use App\Services\SecurityIpRestrictions;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SecurityCenterController extends Controller
{
    public function overview(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $recorder->record($request, 'security.overview_viewed', (int) $request->user()->id);
        $end = now();
        $start = $end->copy()->subDay();
        $eventTypes = [
            'authentication.succeeded', 'authentication.failed', 'authentication.denied',
            'authentication.captcha_failed', 'registration.attempted', 'registration.created',
            'registration.captcha_failed', 'registration.domain_blocked', 'throttle.login', 'throttle.registration', 'throttle.verification', 'security.ip_request_blocked',
        ];
        $counts = DB::table('security_events')->where('application', 'store')->whereBetween('created_at', [$start, $end])
            ->whereIn('event_type', $eventTypes)->selectRaw('event_type, COUNT(*) as total')
            ->groupBy('event_type')->pluck('total', 'event_type');
        $sources = DB::table('security_events')->where('application', 'store')->whereBetween('created_at', [$start, $end])
            ->whereNotNull('source_ip')
            ->whereIn('event_type', [
                'authentication.failed', 'authentication.denied', 'authentication.captcha_failed',
                'registration.captcha_failed', 'registration.domain_blocked', 'throttle.login', 'throttle.registration', 'throttle.verification', 'security.ip_request_blocked',
            ])
            ->selectRaw('source_ip, COUNT(*) as total')
            ->groupBy('source_ip')->orderByDesc('total')->orderBy('source_ip')->limit(10)->get();

        return response()->json([
            'period_start' => $start->toIso8601String(),
            'period_end' => $end->toIso8601String(),
            'counts' => collect($eventTypes)->mapWithKeys(fn (string $type) => [$type => (int) ($counts[$type] ?? 0)]),
            'pending_membership_requests' => DB::table('company_membership_requests')->whereNull('reviewed_at')->count(),
            'sources' => $sources,
        ]);
    }

    public function history(Request $request, SecurityEventRecorder $recorder, SecurityIpRestrictions $ipAddresses): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $filters = $request->validate([
            'event_type' => ['nullable', Rule::in([
                'authentication.succeeded', 'authentication.failed', 'authentication.captcha_failed', 'authentication.denied',
                'registration.attempted', 'registration.captcha_failed', 'registration.created', 'throttle.login', 'throttle.registration',
                'throttle.verification', 'security.overview_viewed', 'security.history_viewed', 'security.sessions_viewed', 'security.session_revoked',
                'security.incidents_viewed', 'security.incident_opened', 'security.incident_updated',
                'registration.domain_blocked', 'security.domain_policies_viewed', 'security.domain_policy_changed',
                'security.ip_restrictions_viewed', 'security.ip_restriction_created', 'security.ip_restriction_revoked', 'security.ip_request_blocked',
                'security.alerts_viewed', 'security.alert_acknowledged',
                'security.account_tokens_revoked',
                'security.alert_settings_viewed', 'security.alert_settings_updated',
            ])],
            'outcome' => ['nullable', Rule::in(['success', 'failure', 'blocked', 'attempt'])],
            'ip' => ['nullable', 'ip'],
            'email' => ['nullable', 'email', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $recorder->record($request, 'security.history_viewed', (int) $request->user()->id);
        $query = DB::table('security_events')
            ->select(['id', 'event_type', 'outcome', 'application', 'request_id', 'actor_id', 'subject_id', 'session_id', 'source_ip', 'browser', 'created_at']);
        foreach (['event_type', 'outcome'] as $field) {
            if (!empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (!empty($filters['ip'])) {
            $query->whereIn('source_ip', array_unique([$filters['ip'], $ipAddresses->normalizeAddress($filters['ip'])]));
        }
        if (!empty($filters['email'])) {
            $query->where('account_hash', $recorder->accountHash($filters['email']));
        }

        return response()->json($query->orderByDesc('id')->paginate(25, ['*'], 'page', $filters['page'] ?? 1));
    }

    public function sessions(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $filters = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.sessions_viewed', (int) $request->user()->id);
        $query = DB::table('personal_access_tokens as tokens')
            ->join('users', 'users.id', '=', 'tokens.tokenable_id')
            ->where('tokens.tokenable_type', (new User())->getMorphClass())
            ->where(fn ($query) => $query->whereNull('tokens.expires_at')->orWhere('tokens.expires_at', '>', now()))
            ->select([
                'tokens.id', 'tokens.name', 'tokens.created_at', 'tokens.last_used_at', 'tokens.expires_at',
                'users.id as user_id', 'users.name as user_name', 'users.email as user_email', 'users.status as user_status',
            ]);
        if ($expiration = config('sanctum.expiration')) {
            $query->where('tokens.created_at', '>', now()->subMinutes((int) $expiration));
        }
        if (!empty($filters['email'])) {
            $query->where('users.email', strtolower(trim($filters['email'])));
        }

        return response()->json($query->orderByDesc('tokens.id')->paginate(25, ['*'], 'page', $filters['page'] ?? 1));
    }

    public function revokeSession(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        DB::transaction(function () use ($request, $id, $recorder) {
            $session = DB::table('personal_access_tokens')
                ->where('id', $id)
                ->where('tokenable_type', (new User())->getMorphClass())
                ->lockForUpdate()->first();
            abort_if(!$session, 404);
            $recorder->record(
                $request, 'security.session_revoked', (int) $request->user()->id, null,
                (int) $session->tokenable_id, (int) $session->id
            );
            DB::table('personal_access_tokens')->where('id', $session->id)->delete();
        });

        return response()->json(['message' => 'API token revoked.']);
    }

    public function revokeAccountTokens(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $count = DB::transaction(function () use ($request, $id, $recorder) {
            $user = DB::table('users')->where('id', $id)->lockForUpdate()->first();
            abort_if($user === null, 404);
            $count = DB::table('personal_access_tokens')
                ->where('tokenable_type', (new User())->getMorphClass())
                ->where('tokenable_id', $id)->delete();
            $recorder->record($request, 'security.account_tokens_revoked', (int) $request->user()->id, null, $id);

            return $count;
        });

        return response()->json(['message' => 'Current API tokens revoked.', 'revoked_count' => $count]);
    }
}

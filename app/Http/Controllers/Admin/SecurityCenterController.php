<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminSessionRegistry;
use App\Services\SecurityAlertDetector;
use App\Services\SecurityEventRecorder;
use App\Services\SecurityIpRestrictions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class SecurityCenterController extends Controller
{
    public function index(
        Request $request,
        SecurityEventRecorder $recorder,
        AdminSessionRegistry $sessionRegistry,
        SecurityAlertDetector $alertDetector
    ): View {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $filters = $request->validate([
            'event_type' => ['nullable', 'string', 'max:80'],
            'outcome' => ['nullable', Rule::in(['success', 'failure', 'blocked', 'attempt'])],
            'ip' => ['nullable', 'ip'],
            'email' => ['nullable', 'email', 'max:255'],
            'form' => ['nullable', 'regex:/^[a-z][a-z0-9_-]{0,63}$/D'],
            'domain' => ['nullable', 'string', 'max:253'],
            'session_email' => ['nullable', 'email', 'max:255'],
            'ip_status' => ['nullable', Rule::in(['active', 'inactive'])],
            'network' => ['nullable', 'string', 'max:49'],
            'alert_status' => ['nullable', Rule::in(['unacknowledged', 'acknowledged'])],
            'incident_status' => ['nullable', Rule::in(['open', 'investigating', 'resolved'])],
        ]);
        $recorder->record($request, 'security.history_viewed', (int) $request->user('admin')->getAuthIdentifier());
        $recorder->record($request, 'security.domain_policies_viewed', (int) $request->user('admin')->getAuthIdentifier());
        $recorder->record($request, 'security.alerts_viewed', (int) $request->user('admin')->getAuthIdentifier());
        $recorder->record($request, 'security.incidents_viewed', (int) $request->user('admin')->getAuthIdentifier());

        $since = now()->subDay();
        $counts = DB::table('security_events')->where('application', 'corporate')
            ->where('created_at', '>=', $since)
            ->selectRaw('event_type, COUNT(*) AS total')
            ->groupBy('event_type')
            ->pluck('total', 'event_type');

        $query = DB::table('security_events')
            ->where('application', 'corporate')
            ->select(['id', 'event_type', 'outcome', 'request_id', 'actor_id', 'subject_id', 'session_id', 'account_hash', 'source_ip', 'browser', 'form_name', 'created_at']);
        foreach (['event_type', 'outcome'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['ip'])) {
            $query->where('source_ip', $filters['ip']);
        }
        if (! empty($filters['email'])) {
            $query->where('account_hash', $recorder->accountHash($filters['email']));
        }
        if (! empty($filters['form'])) {
            $query->where('form_name', $filters['form']);
        }

        $domainPolicies = DB::table('security_domain_policies');
        $domainPolicyHistory = DB::table('security_domain_policy_history');
        if (! empty($filters['domain'])) {
            $domain = strtolower(trim($filters['domain']));
            $domainPolicies->where('domain', $domain);
            $domainPolicyHistory->where('domain', $domain);
        }
        $adminSessions = null;
        if ($sessionRegistry->isAvailable()) {
            $sessionTable = (string) config('session.table', 'sessions');
            $adminSessionsQuery = DB::table('security_admin_sessions as tracked')
                ->join('admin as admins', 'admins.id', '=', 'tracked.admin_id')
                ->join($sessionTable.' as stored_sessions', function ($join) {
                    $join->on(DB::raw('SHA2(stored_sessions.id, 256)'), '=', 'tracked.session_hash');
                })
                ->whereNull('tracked.revoked_at')
                ->where('tracked.last_activity', '>=', now()->subMinutes(max(1, (int) config('session.lifetime'))))
                ->select([
                    'tracked.id', 'admins.name', 'admins.email', 'tracked.source_ip',
                    'tracked.browser', 'tracked.created_at', 'tracked.last_activity',
                ]);
            if (! empty($filters['session_email'])) {
                $adminSessionsQuery->where('admins.email', strtolower(trim($filters['session_email'])));
            }
            $adminSessions = $adminSessionsQuery->orderByDesc('tracked.last_activity')
                ->paginate(25, ['*'], 'session_page')->withQueryString();
        }
        $ipRestrictions = DB::table('security_ip_restrictions');
        if (($filters['ip_status'] ?? '') === 'active') {
            $ipRestrictions->whereNull('revoked_at')->where('expires_at', '>', now());
        } elseif (($filters['ip_status'] ?? '') === 'inactive') {
            $ipRestrictions->where(function ($query) {
                $query->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now());
            });
        }
        if (! empty($filters['network'])) {
            $ipRestrictions->where('network', $filters['network']);
        }
        $alerts = DB::table('security_alerts');
        if (($filters['alert_status'] ?? '') === 'unacknowledged') {
            $alerts->where(function ($query) {
                $query->whereNull('acknowledged_event_id')->orWhereColumn('last_event_id', '>', 'acknowledged_event_id');
            });
        } elseif (($filters['alert_status'] ?? '') === 'acknowledged') {
            $alerts->whereNotNull('acknowledged_event_id')->whereColumn('last_event_id', '<=', 'acknowledged_event_id');
        }
        if (! empty($filters['ip'])) {
            $alerts->where('source_ip', $filters['ip']);
        }
        $alertResults = $alerts->orderByDesc('id')->paginate(25, ['*'], 'alert_page')->withQueryString();
        $alertResults->through(function ($alert) {
            $alert->needs_attention = $alert->acknowledged_event_id === null
                || (int) $alert->last_event_id > (int) $alert->acknowledged_event_id;

            return $alert;
        });

        $incidents = DB::table('security_incidents as incidents')
            ->join('security_events as events', 'events.id', '=', 'incidents.event_id')
            ->leftJoin('admin as opener', 'opener.id', '=', 'incidents.opened_by')
            ->leftJoin('admin as assignee', 'assignee.id', '=', 'incidents.assigned_to')
            ->where('events.application', 'corporate')
            ->select([
                'incidents.id', 'incidents.event_id', 'incidents.status', 'incidents.opened_by',
                'incidents.assigned_to', 'incidents.created_at', 'incidents.updated_at',
                'events.event_type', 'events.source_ip', 'events.created_at as event_time',
                'opener.name as opener_name', 'assignee.name as assignee_name',
            ]);
        if (! empty($filters['incident_status'])) {
            $incidents->where('incidents.status', $filters['incident_status']);
        }
        $incidentResults = $incidents->orderByDesc('incidents.id')
            ->paginate(25, ['*'], 'incident_page')->withQueryString();
        $incidentEventIds = DB::table('security_incidents')->pluck('event_id')->all();
        $incidentEntries = DB::table('security_incident_entries as entries')
            ->join('security_incidents as incidents', 'incidents.id', '=', 'entries.incident_id')
            ->leftJoin('admin as actors', 'actors.id', '=', 'entries.actor_id')
            ->select([
                'entries.id', 'entries.incident_id', 'entries.actor_id', 'entries.assigned_to',
                'entries.status', 'entries.note', 'entries.request_id', 'entries.created_at',
                'actors.name as actor_name',
            ])
            ->orderByDesc('entries.id')
            ->paginate(25, ['*'], 'incident_history_page')->withQueryString();
        $activeAdmins = DB::table('admin')->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $alertSettings = $alertDetector->settings();
        $alertSettingsHistory = DB::table('security_alert_settings_history')
            ->orderByDesc('id')->paginate(10, ['id', 'window_minutes', 'failed_logins', 'blocked_events', 'actor_id', 'request_id', 'created_at'], 'alert_settings_page')
            ->withQueryString();

        return view('admin.security.index', [
            'counts' => [
                'authentication.succeeded' => (int) ($counts['authentication.succeeded'] ?? 0),
                'authentication.failed' => (int) ($counts['authentication.failed'] ?? 0),
                'public_form.attempted' => (int) ($counts['public_form.attempted'] ?? 0),
                'public_form.throttled' => (int) ($counts['public_form.throttled'] ?? 0),
            ],
            'events' => $query->orderByDesc('id')->paginate(25)->withQueryString(),
            'domainPolicies' => $domainPolicies
                ->orderBy('domain')->paginate(25, ['id', 'domain', 'action', 'source', 'updated_by', 'updated_at'], 'domain_page')->withQueryString(),
            'domainPolicyHistory' => $domainPolicyHistory
                ->orderByDesc('id')->paginate(25, ['id', 'domain', 'action', 'actor_id', 'request_id', 'created_at'], 'policy_history_page')->withQueryString(),
            'domainFeedStatus' => DB::table('security_domain_feed_status')->where('id', 1)->first(),
            'adminSessions' => $adminSessions,
            'adminSessionManagementAvailable' => $sessionRegistry->isAvailable(),
            'ipRestrictions' => $ipRestrictions->orderByDesc('id')
                ->paginate(25, [
                    'id', 'network', 'reason', 'created_by', 'created_at',
                    'expires_at', 'revoked_by', 'revoked_at',
                ], 'ip_page')->withQueryString(),
            'alerts' => $alertResults,
            'incidents' => $incidentResults,
            'incidentEventIds' => $incidentEventIds,
            'incidentEntries' => $incidentEntries,
            'activeAdmins' => $activeAdmins,
            'alertSettings' => $alertSettings,
            'alertSettingsHistory' => $alertSettingsHistory,
            'filters' => $filters,
        ]);
    }

    public function storeIpRestriction(
        Request $request,
        SecurityIpRestrictions $restrictions,
        SecurityEventRecorder $recorder
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $data = $request->validate([
            'network' => ['required', 'string', 'max:49'],
            'reason' => ['required', 'string', 'min:2', 'max:500'],
            'hours' => ['required', 'integer', 'min:1', 'max:168'],
        ]);

        try {
            $network = $restrictions->normalizeNetwork($data['network']);
            $operatorIp = $request->ip();
            if (! \is_string($operatorIp) || ! filter_var($operatorIp, FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages([
                    'network' => ['The operator source IP cannot be verified.'],
                ]);
            }
            if ($restrictions->matches($operatorIp, $network)) {
                throw ValidationException::withMessages([
                    'network' => ['A restriction cannot include your current source IP.'],
                ]);
            }
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['network' => [$exception->getMessage()]]);
        }

        $actorId = (int) $request->user('admin')->getAuthIdentifier();
        DB::transaction(function () use ($request, $data, $network, $actorId, $recorder): void {
            $recorder->record($request, 'security.ip_restriction_created', $actorId);
            DB::table('security_ip_restrictions')->insert([
                'network' => $network,
                'reason' => $data['reason'],
                'created_by' => $actorId,
                'created_request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
                'expires_at' => now()->addHours((int) $data['hours']),
            ]);
        });

        return redirect()->route('admin.security.index')
            ->with('status', 'Temporary IP restriction created.');
    }

    public function revokeIpRestriction(
        Request $request,
        int $id,
        SecurityEventRecorder $recorder
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($request, $id, $actorId, $recorder): void {
            $restriction = DB::table('security_ip_restrictions')
                ->where('id', $id)->lockForUpdate()->first();
            abort_if($restriction === null, 404);
            abort_if($restriction->revoked_at !== null, 409);

            $recorder->record($request, 'security.ip_restriction_revoked', $actorId);
            DB::table('security_ip_restrictions')->where('id', $id)->update([
                'revoked_at' => now(),
                'revoked_by' => $actorId,
                'revoked_request_id' => $request->attributes->get('security_request_id'),
            ]);
        });

        return redirect()->route('admin.security.index')
            ->with('status', 'Temporary IP restriction revoked.');
    }

    public function storeAlertSettings(
        Request $request,
        SecurityEventRecorder $recorder
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $data = $request->validate([
            'window_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'failed_logins' => ['required', 'integer', 'min:1', 'max:10000'],
            'blocked_events' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($request, $data, $recorder, $actorId): void {
            $recorder->record($request, 'security.alert_settings_updated', $actorId);
            DB::table('security_alert_settings')->upsert([[
                'id' => 1,
                'window_minutes' => $data['window_minutes'],
                'failed_logins' => $data['failed_logins'],
                'blocked_events' => $data['blocked_events'],
                'updated_by' => $actorId,
                'updated_at' => now(),
            ]], ['id'], ['window_minutes', 'failed_logins', 'blocked_events', 'updated_by', 'updated_at']);
            DB::table('security_alert_settings_history')->insert([
                'window_minutes' => $data['window_minutes'],
                'failed_logins' => $data['failed_logins'],
                'blocked_events' => $data['blocked_events'],
                'actor_id' => $actorId,
                'request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.security.index')->with('status', 'Security alert thresholds saved.');
    }

    public function acknowledgeAlert(
        Request $request,
        int $id,
        SecurityEventRecorder $recorder
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($request, $id, $recorder, $actorId): void {
            $alert = DB::table('security_alerts')->where('id', $id)->lockForUpdate()->first();
            abort_if($alert === null, 404);
            abort_if(
                $alert->acknowledged_event_id !== null
                    && (int) $alert->acknowledged_event_id >= (int) $alert->last_event_id,
                409
            );

            $recorder->record($request, 'security.alert_acknowledged', $actorId);
            DB::table('security_alerts')->where('id', $id)->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => $actorId,
                'acknowledged_event_id' => $alert->last_event_id,
                'acknowledged_request_id' => $request->attributes->get('security_request_id'),
            ]);
            DB::table('security_alert_acknowledgements')->insert([
                'alert_id' => $id,
                'actor_id' => $actorId,
                'last_event_id' => $alert->last_event_id,
                'request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.security.index')->with('status', 'Security alert acknowledged.');
    }

    public function openIncident(Request $request, SecurityEventRecorder $recorder): RedirectResponse
    {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $data = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:2', 'max:1000'],
        ]);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($request, $data, $recorder, $actorId): void {
            $event = DB::table('security_events')
                ->where('id', $data['event_id'])
                ->where('application', 'corporate')
                ->lockForUpdate()
                ->first();
            abort_if($event === null, 404);
            abort_if(DB::table('security_incidents')->where('event_id', $event->id)->exists(), 409);

            $recorder->record($request, 'security.incident_opened', $actorId);
            $incidentId = DB::table('security_incidents')->insertGetId([
                'event_id' => $event->id,
                'status' => 'open',
                'opened_by' => $actorId,
                'updated_by' => $actorId,
                'assigned_to' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('security_incident_entries')->insert([
                'incident_id' => $incidentId,
                'actor_id' => $actorId,
                'assigned_to' => $actorId,
                'status' => 'open',
                'note' => $data['note'],
                'request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.security.index')->with('status', 'Security incident opened.');
    }

    public function updateIncident(
        Request $request,
        int $id,
        SecurityEventRecorder $recorder
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'investigating', 'resolved'])],
            'note' => ['required', 'string', 'min:2', 'max:1000'],
            'assigned_to' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('admin', 'id')->where('status', 'active'),
            ],
        ]);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($request, $id, $data, $recorder, $actorId): void {
            $incident = DB::table('security_incidents')->where('id', $id)->lockForUpdate()->first();
            abort_if($incident === null, 404);
            $assigneeId = \array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $incident->assigned_to;

            $recorder->record($request, 'security.incident_updated', $actorId);
            DB::table('security_incidents')->where('id', $id)->update([
                'status' => $data['status'],
                'updated_by' => $actorId,
                'assigned_to' => $assigneeId,
                'updated_at' => now(),
            ]);
            DB::table('security_incident_entries')->insert([
                'incident_id' => $id,
                'actor_id' => $actorId,
                'assigned_to' => $assigneeId,
                'status' => $data['status'],
                'note' => $data['note'],
                'request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.security.index')->with('status', 'Security incident updated.');
    }

    public function revokeSession(
        Request $request,
        int $id,
        SecurityEventRecorder $recorder,
        AdminSessionRegistry $sessionRegistry
    ): RedirectResponse {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        abort_unless($sessionRegistry->isAvailable(), 409, 'Database-backed administrator sessions are not available.');

        DB::transaction(function () use ($request, $id, $recorder, $sessionRegistry): void {
            $session = DB::table('security_admin_sessions')->where('id', $id)->lockForUpdate()->first();
            abort_if($session === null, 404);
            abort_if($session->revoked_at !== null, 409);

            $sessionRegistry->deleteStoredSession($session->session_hash);
            DB::table('security_admin_sessions')->where('id', $session->id)->update(['revoked_at' => now()]);
            $recorder->record(
                $request,
                'security.session_revoked',
                (int) $request->user('admin')->getAuthIdentifier(),
                null,
                null,
                (int) $session->admin_id,
                (int) $session->id
            );
        });

        return redirect()->route('admin.security.index')->with('status', 'Administrator session revoked.');
    }

    public function storeDomainPolicy(Request $request, SecurityEventRecorder $recorder): RedirectResponse
    {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D'],
            'action' => ['required', Rule::in(['allow', 'block'])],
        ]);
        $domain = strtolower($data['domain']);
        $actorId = (int) $request->user('admin')->getAuthIdentifier();

        DB::transaction(function () use ($domain, $data, $actorId, $request, $recorder): void {
            $recorder->record($request, 'security.domain_policy_changed', $actorId);
            DB::table('security_domain_policies')->upsert([[
                'domain' => $domain,
                'action' => $data['action'],
                'source' => 'manual',
                'updated_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['domain'], ['action', 'source', 'updated_by', 'updated_at']);
            DB::table('security_domain_policy_history')->insert([
                'domain' => $domain,
                'action' => $data['action'],
                'actor_id' => $actorId,
                'request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.security.index')
            ->with('status', 'Email domain policy saved.');
    }
}

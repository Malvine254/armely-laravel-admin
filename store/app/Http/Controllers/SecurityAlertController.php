<?php

namespace App\Http\Controllers;

use App\Services\SecurityEventRecorder;
use App\Services\SecurityAlertDetector;
use App\Services\SecurityIpRestrictions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SecurityAlertController extends Controller
{
    public function settings(Request $request, SecurityAlertDetector $detector, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $recorder->record($request, 'security.alert_settings_viewed', (int) $request->user()->id);

        return response()->json($detector->settings());
    }

    public function updateSettings(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'window_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'failed_logins' => ['required', 'integer', 'min:1', 'max:10000'],
            'blocked_events' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($data, $request, $recorder, $actor) {
            $recorder->record($request, 'security.alert_settings_updated', $actor);
            DB::table('security_alert_settings')->upsert([[
                'id' => 1, 'window_minutes' => $data['window_minutes'], 'failed_logins' => $data['failed_logins'],
                'blocked_events' => $data['blocked_events'], 'updated_by' => $actor, 'updated_at' => now(),
            ]], ['id'], ['window_minutes', 'failed_logins', 'blocked_events', 'updated_by', 'updated_at']);
            DB::table('security_alert_settings_history')->insert([
                'window_minutes' => $data['window_minutes'], 'failed_logins' => $data['failed_logins'],
                'blocked_events' => $data['blocked_events'], 'actor_id' => $actor,
                'request_id' => $request->attributes->get('security_request_id'), 'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Alert settings saved.']);
    }

    public function settingsHistory(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $recorder->record($request, 'security.alert_settings_viewed', (int) $request->user()->id);

        return response()->json(DB::table('security_alert_settings_history')->orderByDesc('id')
            ->paginate(25, ['id', 'window_minutes', 'failed_logins', 'blocked_events', 'actor_id', 'request_id', 'created_at'], 'page', $data['page'] ?? 1));
    }

    public function index(Request $request, SecurityEventRecorder $recorder, SecurityIpRestrictions $ipAddresses): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['unacknowledged', 'acknowledged'])],
            'ip' => ['nullable', 'ip'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.alerts_viewed', (int) $request->user()->id);
        $query = DB::table('security_alerts');
        if (($data['status'] ?? '') === 'unacknowledged') {
            $query->where(fn ($query) => $query->whereNull('acknowledged_event_id')->orWhereColumn('last_event_id', '>', 'acknowledged_event_id'));
        } elseif (($data['status'] ?? '') === 'acknowledged') {
            $query->whereNotNull('acknowledged_event_id')->whereColumn('last_event_id', '<=', 'acknowledged_event_id');
        }
        if (!empty($data['ip'])) {
            $query->whereIn('source_ip', array_unique([$data['ip'], $ipAddresses->normalizeAddress($data['ip'])]));
        }

        $alerts = $query->orderByDesc('id')->paginate(25, ['*'], 'page', $data['page'] ?? 1);
        $alerts->through(function ($alert) {
            $alert->needs_attention = $alert->acknowledged_event_id === null || (int) $alert->last_event_id > (int) $alert->acknowledged_event_id;

            return $alert;
        });

        return response()->json($alerts);
    }

    public function acknowledgements(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        abort_unless(DB::table('security_alerts')->where('id', $id)->exists(), 404);
        $recorder->record($request, 'security.alerts_viewed', (int) $request->user()->id);

        return response()->json(DB::table('security_alert_acknowledgements')->where('alert_id', $id)
            ->orderByDesc('id')->paginate(25, ['id', 'actor_id', 'last_event_id', 'request_id', 'created_at'], 'page', $data['page'] ?? 1));
    }

    public function acknowledge(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($request, $id, $recorder, $actor) {
            $alert = DB::table('security_alerts')->where('id', $id)->lockForUpdate()->first();
            abort_if($alert === null, 404);
            abort_if($alert->acknowledged_event_id !== null && (int) $alert->acknowledged_event_id >= (int) $alert->last_event_id, 409, 'This alert has already been acknowledged.');
            $recorder->record($request, 'security.alert_acknowledged', $actor);
            DB::table('security_alerts')->where('id', $id)->update([
                'acknowledged_at' => now(), 'acknowledged_by' => $actor,
                'acknowledged_event_id' => $alert->last_event_id,
                'acknowledged_request_id' => $request->attributes->get('security_request_id'),
            ]);
            DB::table('security_alert_acknowledgements')->insert([
                'alert_id' => $id, 'actor_id' => $actor, 'last_event_id' => $alert->last_event_id,
                'request_id' => $request->attributes->get('security_request_id'), 'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Alert acknowledged.']);
    }
}

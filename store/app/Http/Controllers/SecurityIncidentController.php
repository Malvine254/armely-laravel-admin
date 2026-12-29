<?php

namespace App\Http\Controllers;

use App\Services\SecurityEventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SecurityIncidentController extends Controller
{
    public function index(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'investigating', 'resolved'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.incidents_viewed', (int) $request->user()->id);
        $query = DB::table('security_incidents as incidents')
            ->join('security_events as events', 'events.id', '=', 'incidents.event_id')
            ->select([
                'incidents.id', 'incidents.event_id', 'incidents.status', 'incidents.opened_by',
                'incidents.updated_by', 'incidents.assigned_to', 'incidents.created_at', 'incidents.updated_at',
                'events.event_type', 'events.source_ip', 'events.created_at as event_time',
            ]);
        if (!empty($filters['status'])) {
            $query->where('incidents.status', $filters['status']);
        }

        return response()->json($query->orderByDesc('incidents.id')->paginate(25, ['*'], 'page', $filters['page'] ?? 1));
    }

    public function entries(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        abort_unless(DB::table('security_incidents')->where('id', $id)->exists(), 404);
        $recorder->record($request, 'security.incidents_viewed', (int) $request->user()->id);

        return response()->json(DB::table('security_incident_entries')->where('incident_id', $id)
            ->orderByDesc('id')->paginate(25, ['id', 'actor_id', 'assigned_to', 'status', 'note', 'request_id', 'created_at'], 'page', $data['page'] ?? 1));
    }

    public function store(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:2', 'max:1000'],
        ]);
        $actor = (int) $request->user()->id;
        $id = DB::transaction(function () use ($data, $request, $recorder, $actor) {
            $event = DB::table('security_events')->where('id', $data['event_id'])->where('application', 'store')->lockForUpdate()->first();
            abort_if(!$event, 404);
            abort_if(DB::table('security_incidents')->where('event_id', $event->id)->exists(), 409, 'An incident already exists for this event.');
            $recorder->record($request, 'security.incident_opened', $actor);
            $id = DB::table('security_incidents')->insertGetId([
                'event_id' => $event->id, 'status' => 'open', 'opened_by' => $actor, 'updated_by' => $actor, 'assigned_to' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('security_incident_entries')->insert([
                'incident_id' => $id, 'actor_id' => $actor, 'assigned_to' => $actor, 'status' => 'open', 'note' => $data['note'],
                'request_id' => $request->attributes->get('security_request_id'), 'created_at' => now(),
            ]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'investigating', 'resolved'])],
            'note' => ['required', 'string', 'min:2', 'max:1000'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('role', 'super_admin')->where('status', 'active')],
        ]);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($data, $request, $recorder, $id, $actor) {
            $incident = DB::table('security_incidents')->where('id', $id)->lockForUpdate()->first();
            abort_if($incident === null, 404);
            $assignee = \array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $incident->assigned_to;
            $recorder->record($request, 'security.incident_updated', $actor);
            DB::table('security_incidents')->where('id', $id)->update([
                'status' => $data['status'], 'updated_by' => $actor, 'assigned_to' => $assignee, 'updated_at' => now(),
            ]);
            DB::table('security_incident_entries')->insert([
                'incident_id' => $id, 'actor_id' => $actor, 'assigned_to' => $assignee, 'status' => $data['status'], 'note' => $data['note'],
                'request_id' => $request->attributes->get('security_request_id'), 'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Incident updated.']);
    }
}

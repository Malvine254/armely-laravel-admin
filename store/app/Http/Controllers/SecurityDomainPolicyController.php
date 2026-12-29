<?php

namespace App\Http\Controllers;

use App\Services\SecurityEventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SecurityDomainPolicyController extends Controller
{
    public function feedStatus(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $recorder->record($request, 'security.domain_policies_viewed', (int) $request->user()->id);
        $status = DB::table('security_domain_feed_status')->where('id', 1)->first();

        return response()->json([
            'last_refreshed_at' => $status?->refreshed_at,
            'domain_count' => (int) ($status->domain_count ?? 0),
            'content_hash' => $status?->content_hash,
        ]);
    }

    public function index(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'domain' => ['nullable', 'string', 'max:253'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.domain_policies_viewed', (int) $request->user()->id);
        $query = DB::table('security_domain_policies');
        if (!empty($data['domain'])) {
            $query->where('domain', strtolower(trim($data['domain'])));
        }

        return response()->json($query->orderBy('domain')->paginate(25, ['id', 'domain', 'action', 'source', 'updated_by', 'updated_at'], 'page', $data['page'] ?? 1));
    }

    public function update(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D'],
            'action' => ['required', Rule::in(['allow', 'block'])],
        ]);
        $domain = strtolower($data['domain']);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($domain, $data, $request, $recorder, $actor) {
            $recorder->record($request, 'security.domain_policy_changed', $actor);
            DB::table('security_domain_policies')->upsert([[
                'domain' => $domain, 'action' => $data['action'], 'source' => 'manual', 'updated_by' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]], ['domain'], ['action', 'source', 'updated_by', 'updated_at']);
            DB::table('security_domain_policy_history')->insert([
                'domain' => $domain, 'action' => $data['action'], 'actor_id' => $actor,
                'request_id' => $request->attributes->get('security_request_id'), 'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Domain policy saved.']);
    }

    public function history(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'domain' => ['nullable', 'string', 'max:253'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.domain_policies_viewed', (int) $request->user()->id);
        $query = DB::table('security_domain_policy_history');
        if (!empty($data['domain'])) {
            $query->where('domain', strtolower(trim($data['domain'])));
        }

        return response()->json($query->orderByDesc('id')->paginate(25, ['id', 'domain', 'action', 'actor_id', 'request_id', 'created_at'], 'page', $data['page'] ?? 1));
    }
}

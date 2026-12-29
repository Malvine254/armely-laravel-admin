<?php

namespace App\Http\Controllers;

use App\Services\SecurityEventRecorder;
use App\Services\SecurityIpRestrictions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SecurityIpRestrictionController extends Controller
{
    public function index(Request $request, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $recorder->record($request, 'security.ip_restrictions_viewed', (int) $request->user()->id);
        $query = DB::table('security_ip_restrictions');
        if (($data['status'] ?? '') === 'active') {
            $query->whereNull('revoked_at')->where('expires_at', '>', now());
        } elseif (($data['status'] ?? '') === 'inactive') {
            $query->where(fn ($query) => $query->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now()));
        }

        return response()->json($query->orderByDesc('id')->paginate(25, ['*'], 'page', $data['page'] ?? 1));
    }

    public function store(Request $request, SecurityIpRestrictions $restrictions, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'network' => ['required', 'string', 'max:49'],
            'reason' => ['required', 'string', 'min:2', 'max:500'],
            'hours' => ['required', 'integer', 'min:1', 'max:168'],
        ]);
        try {
            $network = $restrictions->normalizeNetwork($data['network']);
            $operatorIp = $request->ip();
            if (!is_string($operatorIp) || !filter_var($operatorIp, FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages(['network' => ['The operator source IP cannot be verified.']]);
            }
            if ($restrictions->matches($operatorIp, $network)) {
                throw ValidationException::withMessages(['network' => ['A restriction cannot include your current source IP.']]);
            }
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['network' => [$exception->getMessage()]]);
        }
        $actor = (int) $request->user()->id;
        $id = DB::transaction(function () use ($request, $data, $network, $actor, $recorder) {
            $recorder->record($request, 'security.ip_restriction_created', $actor);

            return DB::table('security_ip_restrictions')->insertGetId([
                'network' => $network, 'reason' => $data['reason'], 'created_by' => $actor,
                'created_request_id' => $request->attributes->get('security_request_id'),
                'created_at' => now(), 'expires_at' => now()->addHours((int) $data['hours']),
            ]);
        });

        return response()->json(['id' => $id], 201);
    }

    public function revoke(Request $request, int $id, SecurityEventRecorder $recorder): JsonResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($request, $id, $actor, $recorder) {
            $restriction = DB::table('security_ip_restrictions')->where('id', $id)->lockForUpdate()->first();
            abort_if($restriction === null, 404);
            abort_if($restriction->revoked_at !== null, 409, 'This restriction has already been revoked.');
            $recorder->record($request, 'security.ip_restriction_revoked', $actor);
            DB::table('security_ip_restrictions')->where('id', $id)->update([
                'revoked_at' => now(), 'revoked_by' => $actor,
                'revoked_request_id' => $request->attributes->get('security_request_id'),
            ]);
        });

        return response()->json(['message' => 'Restriction revoked.']);
    }
}

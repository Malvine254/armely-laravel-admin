@extends('admin.layouts.admin')

@section('page-title', 'Security Center')
@section('title', 'Security Center - Armely Admin')

@section('content')
<div class="container-fluid py-4">
    <div class="mb-4">
        <h1 class="h3 mb-1">Security Center</h1>
        <p class="text-muted mb-0">Corporate authentication and public-form events recorded in the last 24 hours and event history.</p>
    </div>

    <div class="row g-3 mb-4">
        @foreach ([
            'Successful sign-ins' => $counts['authentication.succeeded'],
            'Failed sign-ins' => $counts['authentication.failed'],
            'Public form submissions' => $counts['public_form.attempted'],
            'Rate-limited submissions' => $counts['public_form.throttled'],
        ] as $label => $count)
            <div class="col-sm-6 col-xl-3">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body">
                        <div class="small text-muted">{{ $label }}</div>
                        <div class="fs-3 fw-semibold">{{ number_format($count) }}</div>
                        <div class="small text-muted">Past 24 hours</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <h2 class="h5 mb-0">Email domain policies</h2>
            <span class="small text-muted">
                Feed refreshed: {{ $domainFeedStatus?->refreshed_at ?? 'Never' }}
                @if ($domainFeedStatus)
                    ({{ number_format($domainFeedStatus->domain_count) }} domains)
                @endif
            </span>
        </div>
        <div class="card-body">
            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            <form method="post" action="{{ route('admin.security.domain-policy.store') }}" class="row g-3 align-items-end mb-4">
                @csrf
                <div class="col-md-6">
                    <label class="form-label" for="security-domain">Domain (ASCII)</label>
                    <input class="form-control" id="security-domain" name="domain" value="{{ old('domain') }}" maxlength="253" required>
                    @error('domain')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="security-domain-action">Policy</label>
                    <select class="form-select" id="security-domain-action" name="action" required>
                        <option value="block" @selected(old('action', 'block') === 'block')>Block</option>
                        <option value="allow" @selected(old('action') === 'allow')>Allow exception</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-primary" type="submit">Save policy</button>
                </div>
            </form>
            <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end mb-3">
                <div class="col-md-6">
                    <label class="form-label" for="security-domain-search">Find domain and policy history</label>
                    <input class="form-control" id="security-domain-search" name="domain" value="{{ $filters['domain'] ?? '' }}" maxlength="253">
                </div>
                <div class="col-md-6">
                    <button class="btn btn-outline-primary" type="submit">Search domain</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Domain</th><th>Action</th><th>Source</th><th>Updated by</th><th>Updated</th></tr></thead>
                    <tbody>
                        @forelse ($domainPolicies as $policy)
                            <tr>
                                <td>{{ $policy->domain }}</td>
                                <td>{{ ucfirst($policy->action) }}</td>
                                <td>{{ ucfirst($policy->source) }}</td>
                                <td>{{ $policy->updated_by ?: 'Feed' }}</td>
                                <td class="text-nowrap">{{ $policy->updated_at }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No email domain policies recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($domainPolicies->hasPages())
                <div class="mt-3">{{ $domainPolicies->appends(request()->except('domain_page'))->links() }}</div>
            @endif
            <h3 class="h6 mt-4">Policy change history</h3>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Changed</th><th>Domain</th><th>Action</th><th>Actor</th><th>Request ID</th></tr></thead>
                    <tbody>
                        @forelse ($domainPolicyHistory as $change)
                            <tr>
                                <td class="text-nowrap">{{ $change->created_at }}</td>
                                <td>{{ $change->domain }}</td>
                                <td>{{ ucfirst($change->action) }}</td>
                                <td>{{ $change->actor_id }}</td>
                                <td><code>{{ $change->request_id }}</code></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No policy changes recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($domainPolicyHistory->hasPages())
                <div class="mt-3">{{ $domainPolicyHistory->links() }}</div>
            @endif
        </div>
    </section>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Active administrator sessions</h2></div>
        <div class="card-body">
            @if (!$adminSessionManagementAvailable)
                <p class="text-muted mb-0">Session listing and revocation require the database session driver and completed security migrations.</p>
            @else
                <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="security-session-email">Administrator email</label>
                        <input class="form-control" id="security-session-email" name="session_email" type="email" value="{{ $filters['session_email'] ?? '' }}" maxlength="255">
                    </div>
                    <div class="col-md-6">
                        <button class="btn btn-outline-primary" type="submit">Search sessions</button>
                        <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                    </div>
                </form>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Administrator</th><th>Source IP</th><th>Browser</th><th>Started</th><th>Last activity</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse ($adminSessions as $session)
                                <tr>
                                    <td>{{ $session->name }}<br><span class="small text-muted">{{ $session->email }}</span></td>
                                    <td>{{ $session->source_ip ?? 'Unavailable' }}</td>
                                    <td>{{ $session->browser ?? 'Other' }}</td>
                                    <td class="text-nowrap">{{ $session->created_at }}</td>
                                    <td class="text-nowrap">{{ $session->last_activity }}</td>
                                    <td>
                                        <form method="post" action="{{ route('admin.security.sessions.revoke', $session->id) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Revoke</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-3">No active administrator sessions recorded.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($adminSessions->hasPages())
                    <div class="mt-3">{{ $adminSessions->links() }}</div>
                @endif
            @endif
            <p class="small text-muted mt-3 mb-0">Session identifiers are never displayed. Revocation deletes the matching database session and records the administrator, target account and event reference.</p>
        </div>
    </section>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Temporary IP restrictions</h2></div>
        <div class="card-body">
            <p class="text-muted">Restrictions apply to administrator login, password recovery, and password reset submissions. Use a known-safe IPv4/IPv6 address or CIDR range; your current source address cannot be restricted.</p>
            <form method="post" action="{{ route('admin.security.ip-restrictions.store') }}" class="row g-3 align-items-end mb-4">
                @csrf
                <div class="col-md-3">
                    <label class="form-label" for="security-ip-network">IP address or CIDR range</label>
                    <input class="form-control" id="security-ip-network" name="network" value="{{ old('network') }}" maxlength="49" placeholder="203.0.113.42 or 2001:db8::/64" required>
                    @error('network')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="security-ip-reason">Reason</label>
                    <input class="form-control" id="security-ip-reason" name="reason" value="{{ old('reason') }}" maxlength="500" required>
                    @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="security-ip-hours">Duration (hours)</label>
                    <input class="form-control" id="security-ip-hours" type="number" name="hours" value="{{ old('hours', 1) }}" min="1" max="168" required>
                    @error('hours')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-2">
                    <button class="btn btn-primary" type="submit">Restrict source</button>
                </div>
            </form>
            <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end mb-3">
                <div class="col-md-4">
                    <label class="form-label" for="security-ip-search">Exact network</label>
                    <input class="form-control" id="security-ip-search" name="network" value="{{ $filters['network'] ?? '' }}" maxlength="49">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="security-ip-status">Status</label>
                    <select class="form-select" id="security-ip-status" name="ip_status">
                        <option value="">All</option>
                        <option value="active" @selected(($filters['ip_status'] ?? '') === 'active')>Active</option>
                        <option value="inactive" @selected(($filters['ip_status'] ?? '') === 'inactive')>Expired or revoked</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <button class="btn btn-outline-primary" type="submit">Filter restrictions</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Network</th><th>Reason</th><th>Created by</th><th>Created</th><th>Expires</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($ipRestrictions as $restriction)
                            @php($active = $restriction->revoked_at === null && \Carbon\Carbon::parse($restriction->expires_at)->isFuture())
                            <tr>
                                <td><code>{{ $restriction->network }}</code></td>
                                <td>{{ $restriction->reason }}</td>
                                <td>{{ $restriction->created_by }}</td>
                                <td class="text-nowrap">{{ $restriction->created_at }}</td>
                                <td class="text-nowrap">{{ $restriction->expires_at }}</td>
                                <td>{{ $active ? 'Active' : ($restriction->revoked_at ? 'Revoked' : 'Expired') }}</td>
                                <td>
                                    @if ($active)
                                        <form method="post" action="{{ route('admin.security.ip-restrictions.revoke', $restriction->id) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Revoke</button>
                                        </form>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-3">No temporary IP restrictions recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($ipRestrictions->hasPages())
                <div class="mt-3">{{ $ipRestrictions->links() }}</div>
            @endif
        </div>
    </section>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Security alerts and detection settings</h2></div>
        <div class="card-body">
            <p class="text-muted">Alerts are generated from recorded failures and blocked events. Detection runs every five minutes; alerts indicate signals for review, not confirmed malicious activity.</p>
            <form method="post" action="{{ route('admin.security.alert-settings.store') }}" class="row g-3 align-items-end mb-4">
                @csrf
                <div class="col-md-3">
                    <label class="form-label" for="alert-window">Detection window (minutes)</label>
                    <input class="form-control" id="alert-window" type="number" name="window_minutes" value="{{ old('window_minutes', $alertSettings['window_minutes']) }}" min="1" max="1440" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="alert-failures">Minimum failed sign-ins</label>
                    <input class="form-control" id="alert-failures" type="number" name="failed_logins" value="{{ old('failed_logins', $alertSettings['failed_logins']) }}" min="1" max="10000" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="alert-blocks">Minimum blocked events</label>
                    <input class="form-control" id="alert-blocks" type="number" name="blocked_events" value="{{ old('blocked_events', $alertSettings['blocked_events']) }}" min="1" max="10000" required>
                </div>
                <div class="col-md-3"><button class="btn btn-primary" type="submit">Save thresholds</button></div>
            </form>
            @error('window_minutes')<div class="text-danger small">{{ $message }}</div>@enderror
            @error('failed_logins')<div class="text-danger small">{{ $message }}</div>@enderror
            @error('blocked_events')<div class="text-danger small">{{ $message }}</div>@enderror
            <h3 class="h6">Recent alert-threshold changes</h3>
            <div class="table-responsive mb-4">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Changed</th><th>Window (minutes)</th><th>Failed sign-ins</th><th>Blocked events</th><th>Actor</th><th>Request ID</th></tr></thead>
                    <tbody>
                        @forelse ($alertSettingsHistory as $change)
                            <tr>
                                <td>{{ $change->created_at }}</td>
                                <td>{{ $change->window_minutes }}</td>
                                <td>{{ $change->failed_logins }}</td>
                                <td>{{ $change->blocked_events }}</td>
                                <td>{{ $change->actor_id }}</td>
                                <td><code>{{ $change->request_id }}</code></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted">No threshold changes recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end mb-3">
                <div class="col-md-4">
                    <label class="form-label" for="alert-status">Alert status</label>
                    <select class="form-select" id="alert-status" name="alert_status">
                        <option value="">All</option>
                        <option value="unacknowledged" @selected(($filters['alert_status'] ?? '') === 'unacknowledged')>Needs attention</option>
                        <option value="acknowledged" @selected(($filters['alert_status'] ?? '') === 'acknowledged')>Acknowledged</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="alert-ip">Source IP</label>
                    <input class="form-control" id="alert-ip" name="ip" value="{{ $filters['ip'] ?? '' }}" maxlength="45">
                </div>
                <div class="col-md-4">
                    <button class="btn btn-outline-primary" type="submit">Filter alerts</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Detected</th><th>Source IP</th><th>Failed sign-ins</th><th>Blocked events</th><th>Window start</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($alerts as $alert)
                            <tr>
                                <td>{{ $alert->last_detected_at }}</td>
                                <td>{{ $alert->source_ip }}</td>
                                <td>{{ $alert->failed_logins }}</td>
                                <td>{{ $alert->blocked_events }}</td>
                                <td>{{ $alert->bucket_start }}</td>
                                <td>{{ $alert->needs_attention ? 'Needs attention' : 'Acknowledged' }}</td>
                                <td>
                                    @if ($alert->needs_attention)
                                        <form method="post" action="{{ route('admin.security.alerts.acknowledge', $alert->id) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-primary" type="submit">Acknowledge</button>
                                        </form>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-3">No matching security alerts.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($alerts->hasPages())
                <div class="mt-3">{{ $alerts->links() }}</div>
            @endif
        </div>
    </section>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Security incidents</h2></div>
        <div class="card-body">
            <p class="text-muted">Incident notes are append-only application history. Do not enter passwords, tokens, payment data, or other secrets.</p>
            <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end mb-3">
                <div class="col-md-5">
                    <label class="form-label" for="incident-status">Incident status</label>
                    <select class="form-select" id="incident-status" name="incident_status">
                        <option value="">All</option>
                        @foreach (['open', 'investigating', 'resolved'] as $status)
                            <option value="{{ $status }}" @selected(($filters['incident_status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-7">
                    <button class="btn btn-outline-primary" type="submit">Filter incidents</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Incident</th><th>Event</th><th>Source IP</th><th>Opened by</th><th>Assigned to</th><th>Status</th><th>Update</th></tr></thead>
                    <tbody>
                        @forelse ($incidents as $incident)
                            <tr>
                                <td>#{{ $incident->id }}<br><span class="small text-muted">{{ $incident->event_time }}</span></td>
                                <td>{{ $incident->event_type }}</td>
                                <td>{{ $incident->source_ip ?? 'Unavailable' }}</td>
                                <td>{{ $incident->opener_name ?? $incident->opened_by }}</td>
                                <td>{{ $incident->assignee_name ?? 'Unassigned' }}</td>
                                <td>{{ ucfirst($incident->status) }}</td>
                                <td>
                                    <form method="post" action="{{ route('admin.security.incidents.update', $incident->id) }}" class="d-flex flex-column gap-2">
                                        @csrf
                                        @method('PUT')
                                        <select class="form-select form-select-sm" name="status" aria-label="Incident status">
                                            @foreach (['open', 'investigating', 'resolved'] as $status)
                                                <option value="{{ $status }}" @selected($incident->status === $status)>{{ ucfirst($status) }}</option>
                                            @endforeach
                                        </select>
                                        <select class="form-select form-select-sm" name="assigned_to" aria-label="Incident assignee">
                                            <option value="">Unassigned</option>
                                            @foreach ($activeAdmins as $admin)
                                                <option value="{{ $admin->id }}" @selected((int) $incident->assigned_to === (int) $admin->id)>{{ $admin->name }}</option>
                                            @endforeach
                                        </select>
                                        <input class="form-control form-control-sm" name="note" maxlength="1000" placeholder="Add an update note" required>
                                        <button class="btn btn-sm btn-outline-primary" type="submit">Save update</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-3">No security incidents recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($incidents->hasPages())
                <div class="mt-3">{{ $incidents->links() }}</div>
            @endif
            <h3 class="h6 mt-4">Incident history</h3>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Time</th><th>Incident</th><th>Actor</th><th>Status</th><th>Note</th><th>Request ID</th></tr></thead>
                    <tbody>
                        @forelse ($incidentEntries as $entry)
                            <tr>
                                <td>{{ $entry->created_at }}</td>
                                <td>#{{ $entry->incident_id }}</td>
                                <td>{{ $entry->actor_name ?? $entry->actor_id }}</td>
                                <td>{{ ucfirst($entry->status) }}</td>
                                <td>{{ $entry->note }}</td>
                                <td><code>{{ $entry->request_id }}</code></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted">No incident updates recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($incidentEntries->hasPages())
                <div class="mt-3">{{ $incidentEntries->links() }}</div>
            @endif
        </div>
    </section>

    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Search event history</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.security.index') }}" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label" for="security-event">Event</label>
                    <input class="form-control" id="security-event" name="event_type" value="{{ $filters['event_type'] ?? '' }}" maxlength="80">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="security-outcome">Outcome</label>
                    <select class="form-select" id="security-outcome" name="outcome">
                        <option value="">All</option>
                        @foreach (['success', 'failure', 'blocked', 'attempt'] as $outcome)
                            <option value="{{ $outcome }}" @selected(($filters['outcome'] ?? '') === $outcome)>{{ ucfirst($outcome) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="security-ip">Source IP</label>
                    <input class="form-control" id="security-ip" name="ip" value="{{ $filters['ip'] ?? '' }}" maxlength="45">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="security-email">Account email</label>
                    <input class="form-control" id="security-email" name="email" type="email" value="{{ $filters['email'] ?? '' }}" maxlength="255">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="security-form">Form</label>
                    <input class="form-control" id="security-form" name="form" value="{{ $filters['form'] ?? '' }}" maxlength="64">
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Search</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.security.index') }}">Clear</a>
                </div>
            </form>
        </div>
    </section>

    <section class="card shadow-sm border-0">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <h2 class="h5 mb-0">Recorded events</h2>
            <span class="small text-muted">{{ $events->total() }} matching records</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Time</th><th>Event</th><th>Outcome</th><th>Source</th><th>Account reference</th><th>Actor</th><th>Subject</th><th>Session ref</th><th>Browser</th><th>Form</th><th>Request ID</th><th>Incident</th></tr></thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td class="text-nowrap">{{ $event->created_at }}</td>
                            <td>{{ $event->event_type }}</td>
                            <td>{{ $event->outcome }}</td>
                            <td>{{ $event->source_ip ?? 'Unavailable' }}</td>
                            <td>{{ $event->account_hash ? substr($event->account_hash, 0, 12) : '—' }}</td>
                            <td>{{ $event->actor_id ?? '—' }}</td>
                            <td>{{ $event->subject_id ?? '—' }}</td>
                            <td>{{ $event->session_id ?? '—' }}</td>
                            <td>{{ $event->browser ?? '—' }}</td>
                            <td>{{ $event->form_name ?? '—' }}</td>
                            <td><code>{{ $event->request_id }}</code></td>
                            <td>
                                @if (in_array($event->event_type, ['authentication.failed', 'public_form.throttled', 'public_form.captcha_failed', 'public_form.email_domain_blocked', 'security.ip_request_blocked', 'security.session_revoked']) && !in_array($event->id, $incidentEventIds))
                                    <form method="post" action="{{ route('admin.security.incidents.store') }}" class="d-flex flex-column gap-2">
                                        @csrf
                                        <input type="hidden" name="event_id" value="{{ $event->id }}">
                                        <input class="form-control form-control-sm" name="note" maxlength="1000" placeholder="Initial triage note" required>
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Open incident</button>
                                    </form>
                                @elseif (in_array($event->id, $incidentEventIds))
                                    <span class="text-muted">Opened</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="12" class="text-center text-muted py-4">No matching security events recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($events->hasPages())
            <div class="card-footer bg-white">{{ $events->links() }}</div>
        @endif
    </section>

    <p class="small text-muted mt-3">Account references are keyed hashes, not email addresses. Event history reflects recorded events only; it is not tamper-resistant against database writers, and source IPs are not identity proofs.</p>
</div>
@endsection

<template>
  <AdminLayout>
    <template #title>Security Center</template>
    <div class="admin-fit-page space-y-6">
      <section class="rounded-xl bg-white p-6 shadow-lg">
        <h2 class="text-lg font-semibold text-gray-900">Store security overview</h2>
        <p class="mt-1 text-sm text-gray-600">Recorded Store events in the last 24 hours. Counts are not a complete measure of threats or blocked requests.</p>
        <p v-if="overviewError" role="alert" class="mt-4 text-sm text-red-700">{{ overviewError }}</p>
        <p v-else-if="overviewLoading" class="mt-4 text-sm text-gray-600">Loading overview...</p>
        <template v-else-if="overview">
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="metric in overviewMetrics" :key="metric.label" class="rounded-lg bg-gray-50 p-4">
              <p class="text-sm text-gray-600">{{ metric.label }}</p>
              <p class="mt-1 text-2xl font-semibold text-gray-900">{{ metric.value }}</p>
            </div>
          </div>
          <h3 class="mt-5 font-semibold text-gray-900">Sources with recorded failures or blocks</h3>
          <p class="mt-1 text-sm text-gray-600">Up to 10 sources; an IP address alone does not establish malicious activity.</p>
          <ul v-if="overview.sources.length" class="mt-2 text-sm text-gray-700">
            <li v-for="source in overview.sources" :key="source.source_ip" class="border-t py-2">
              {{ source.source_ip }}: {{ source.total }} recorded events
            </li>
          </ul>
          <p v-else class="mt-2 text-sm text-gray-500">No recorded failures or blocks in this period.</p>
        </template>
      </section>
      <div class="rounded-xl bg-white p-6 shadow-lg">
        <h2 class="text-lg font-semibold text-gray-900">Store authentication and registration events</h2>
        <p class="mt-1 text-sm text-gray-600">Only captured Store events are shown. Corporate events and other security controls are not yet included.</p>
        <form class="mt-5 grid gap-3 md:grid-cols-5" @submit.prevent="search(1)">
          <label class="text-sm text-gray-700">Event
            <select v-model="filters.event_type" class="mt-1 w-full rounded border border-gray-300 p-2">
              <option value="">All events</option>
              <option value="authentication.succeeded">Successful login</option>
              <option value="authentication.failed">Failed login</option>
              <option value="authentication.captcha_failed">Login CAPTCHA failure</option>
              <option value="authentication.denied">Login denied</option>
              <option value="registration.attempted">Registration attempt</option>
              <option value="registration.created">Registration created</option>
              <option value="registration.captcha_failed">Registration CAPTCHA failure</option>
              <option value="registration.domain_blocked">Registration domain blocked</option>
              <option value="throttle.login">Login rate limit</option>
              <option value="throttle.registration">Registration rate limit</option>
              <option value="throttle.verification">Verification rate limit</option>
              <option value="security.overview_viewed">Overview viewed</option>
              <option value="security.history_viewed">History viewed</option>
              <option value="security.sessions_viewed">API token list viewed</option>
              <option value="security.session_revoked">API token revoked</option>
              <option value="security.account_tokens_revoked">Account API tokens revoked</option>
              <option value="security.incidents_viewed">Incidents viewed</option>
              <option value="security.incident_opened">Incident opened</option>
              <option value="security.incident_updated">Incident updated</option>
              <option value="security.domain_policies_viewed">Domain policies viewed</option>
              <option value="security.domain_policy_changed">Domain policy changed</option>
              <option value="security.ip_restrictions_viewed">IP restrictions viewed</option>
              <option value="security.ip_restriction_created">IP restriction created</option>
              <option value="security.ip_restriction_revoked">IP restriction revoked</option>
              <option value="security.ip_request_blocked">IP request blocked</option>
              <option value="security.alerts_viewed">Alerts viewed</option>
              <option value="security.alert_acknowledged">Alert acknowledged</option>
              <option value="security.alert_settings_viewed">Alert settings viewed</option>
              <option value="security.alert_settings_updated">Alert settings updated</option>
            </select>
          </label>
          <label class="text-sm text-gray-700">Outcome
            <select v-model="filters.outcome" class="mt-1 w-full rounded border border-gray-300 p-2">
              <option value="">All outcomes</option>
              <option value="success">Success</option>
              <option value="failure">Failure</option>
              <option value="blocked">Blocked</option>
              <option value="attempt">Attempt</option>
            </select>
          </label>
          <label class="text-sm text-gray-700">Source IP
            <input v-model.trim="filters.ip" class="mt-1 w-full rounded border border-gray-300 p-2" placeholder="IPv4 or IPv6">
          </label>
          <label class="text-sm text-gray-700">Account email
            <input v-model.trim="filters.email" type="email" class="mt-1 w-full rounded border border-gray-300 p-2">
          </label>
          <button type="submit" :disabled="loading" class="self-end rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Search</button>
        </form>
        <p v-if="error" role="alert" class="mt-4 text-sm text-red-700">{{ error }}</p>
      </div>
      <div class="overflow-x-auto rounded-xl bg-white shadow-lg">
        <table class="w-full text-left text-sm">
          <thead class="bg-gray-50 text-gray-600"><tr>
            <th class="p-3">Time (application timezone)</th><th class="p-3">Event</th><th class="p-3">Outcome</th>
            <th class="p-3">Source IP</th><th class="p-3">Browser</th><th class="p-3">Actor ID</th><th class="p-3">Subject ID</th><th class="p-3">Token ID</th><th class="p-3">Request ID</th><th class="p-3">Action</th>
          </tr></thead>
          <tbody>
            <tr v-for="event in events" :key="event.id" class="border-t border-gray-100">
              <td class="whitespace-nowrap p-3">{{ event.created_at }}</td>
              <td class="p-3">{{ event.event_type }}</td><td class="p-3">{{ event.outcome }}</td>
              <td class="p-3">{{ event.source_ip || 'Unknown' }}</td><td class="p-3">{{ event.browser }}</td>
              <td class="p-3">{{ event.actor_id ?? 'Unknown' }}</td><td class="p-3">{{ event.subject_id ?? '-' }}</td>
              <td class="p-3">{{ event.session_id ?? '-' }}</td><td class="p-3">{{ event.request_id }}</td>
              <td class="p-3"><button type="button" class="rounded border px-3 py-1" @click="openIncident(event)">Open incident</button></td>
            </tr>
            <tr v-if="!loading && !error && events.length === 0"><td colspan="10" class="p-6 text-center text-gray-500">No matching events.</td></tr>
          </tbody>
        </table>
        <div class="flex items-center justify-between border-t p-4 text-sm">
          <button :disabled="loading || page <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="search(page - 1)">Previous</button>
          <span>Page {{ page }} of {{ lastPage }}</span>
          <button :disabled="loading || page >= lastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="search(page + 1)">Next</button>
        </div>
        <section class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Security incidents</h2>
          <p class="mt-1 text-sm text-gray-600">Incidents are created by an administrator from recorded Store events; they are not automatic alerts. Do not enter credentials, tokens or sensitive request bodies in notes.</p>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="loadIncidents(1)">
            <label class="text-sm text-gray-700">Status
              <select v-model="incidentStatusFilter" class="mt-1 block rounded border border-gray-300 p-2">
                <option value="">All statuses</option><option value="open">Open</option>
                <option value="investigating">Investigating</option><option value="resolved">Resolved</option>
              </select>
            </label>
            <button type="submit" :disabled="incidentLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Search incidents</button>
          </form>
          <p v-if="incidentError" role="alert" class="mt-4 text-sm text-red-700">{{ incidentError }}</p>
          <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Incident</th><th class="p-3">Status</th><th class="p-3">Event</th><th class="p-3">Source IP</th><th class="p-3">Assignee ID</th><th class="p-3">Updated</th><th class="p-3">Action</th></tr></thead>
              <tbody>
                <tr v-for="incident in incidents" :key="incident.id" class="border-t border-gray-100">
                  <td class="p-3">{{ incident.id }}</td><td class="p-3">{{ incident.status }}</td><td class="p-3">{{ incident.event_type }} ({{ incident.event_id }})</td>
                  <td class="p-3">{{ incident.source_ip || 'Unknown' }}</td><td class="p-3">{{ incident.assigned_to ?? 'Unassigned' }}</td><td class="p-3">{{ incident.updated_at }}</td>
                  <td class="p-3"><button type="button" class="rounded border px-3 py-1" @click="selectIncident(incident)">View</button></td>
                </tr>
                <tr v-if="!incidentLoading && !incidentError && incidents.length === 0"><td colspan="7" class="p-6 text-center text-gray-500">No matching incidents.</td></tr>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t py-4 text-sm">
            <button :disabled="incidentLoading || incidentPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadIncidents(incidentPage - 1)">Previous</button>
            <span>Page {{ incidentPage }} of {{ incidentLastPage }}</span>
            <button :disabled="incidentLoading || incidentPage >= incidentLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadIncidents(incidentPage + 1)">Next</button>
          </div>
          <div v-if="selectedIncident" class="border-t pt-4">
            <h3 class="font-semibold text-gray-900">Incident {{ selectedIncident.id }} history</h3>
            <form class="mt-3 space-y-3" @submit.prevent="updateIncident">
              <label class="block text-sm text-gray-700">Status
                <select v-model="incidentUpdateStatus" class="mt-1 block rounded border border-gray-300 p-2">
                  <option value="open">Open</option><option value="investigating">Investigating</option><option value="resolved">Resolved</option>
                </select>
              </label>
              <label class="block text-sm text-gray-700">Assigned super-administrator ID (leave blank to unassign)
                <input v-model.number="incidentAssignee" type="number" min="1" class="mt-1 block rounded border border-gray-300 p-2">
              </label>
              <label class="block text-sm text-gray-700">Note
                <textarea v-model.trim="incidentNote" required minlength="2" maxlength="1000" class="mt-1 block w-full rounded border border-gray-300 p-2"></textarea>
              </label>
              <button type="submit" :disabled="incidentLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Add update</button>
            </form>
            <ul class="mt-4 space-y-3">
              <li v-for="entry in incidentEntries" :key="entry.id" class="rounded bg-gray-50 p-3 text-sm">
                <p class="text-gray-600">{{ entry.created_at }} · Actor {{ entry.actor_id }} · {{ entry.status }} · Assignee {{ entry.assigned_to ?? 'none' }} · Request {{ entry.request_id }}</p>
                <p class="mt-1 whitespace-pre-wrap text-gray-900">{{ entry.note }}</p>
              </li>
            </ul>
            <div class="mt-3 flex items-center justify-between text-sm">
              <button :disabled="incidentLoading || entryPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadEntries(entryPage - 1)">Previous</button>
              <span>Page {{ entryPage }} of {{ entryLastPage }}</span>
              <button :disabled="incidentLoading || entryPage >= entryLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadEntries(entryPage + 1)">Next</button>
            </div>
          </div>
        </section>
        <section class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Alert detection settings</h2>
          <p class="mt-1 text-sm text-gray-600">These settings control the Store combined-signal detector, not authentication limits, corporate monitoring or external notifications. Changes apply when the detector next runs.</p>
          <p v-if="alertSettingsError" role="alert" class="mt-4 text-sm text-red-700">{{ alertSettingsError }}</p>
          <form v-if="alertSettingsLoaded" class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="saveAlertSettings">
            <label class="text-sm text-gray-700">Window (minutes)
              <input v-model.number="alertSettings.window_minutes" required type="number" min="1" max="1440" class="mt-1 block w-28 rounded border border-gray-300 p-2">
            </label>
            <label class="text-sm text-gray-700">Failed logins
              <input v-model.number="alertSettings.failed_logins" required type="number" min="1" max="10000" class="mt-1 block w-28 rounded border border-gray-300 p-2">
            </label>
            <label class="text-sm text-gray-700">Blocked events
              <input v-model.number="alertSettings.blocked_events" required type="number" min="1" max="10000" class="mt-1 block w-28 rounded border border-gray-300 p-2">
            </label>
            <button type="submit" :disabled="alertSettingsLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Save settings</button>
          </form>
          <button type="button" :disabled="alertSettingsHistoryLoading" class="mt-4 rounded border px-3 py-2 text-sm disabled:opacity-40" @click="loadAlertSettingsHistory(1)">View settings history</button>
          <p v-if="alertSettingsHistoryError" role="alert" class="mt-2 text-sm text-red-700">{{ alertSettingsHistoryError }}</p>
          <div v-if="alertSettingsHistoryVisible" class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Time</th><th class="p-3">Window</th><th class="p-3">Failures</th><th class="p-3">Blocks</th><th class="p-3">Actor ID</th><th class="p-3">Request ID</th></tr></thead>
              <tbody>
                <tr v-for="entry in alertSettingsHistory" :key="entry.id" class="border-t border-gray-100">
                  <td class="p-3">{{ entry.created_at }}</td><td class="p-3">{{ entry.window_minutes }}</td><td class="p-3">{{ entry.failed_logins }}</td>
                  <td class="p-3">{{ entry.blocked_events }}</td><td class="p-3">{{ entry.actor_id }}</td><td class="p-3">{{ entry.request_id }}</td>
                </tr>
                <tr v-if="!alertSettingsHistoryLoading && !alertSettingsHistoryError && alertSettingsHistory.length === 0"><td colspan="6" class="p-6 text-center text-gray-500">No settings changes.</td></tr>
              </tbody>
            </table>
            <div class="flex items-center justify-between border-t pt-4 text-sm">
              <button :disabled="alertSettingsHistoryLoading || alertSettingsHistoryPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAlertSettingsHistory(alertSettingsHistoryPage - 1)">Previous</button>
              <span>Page {{ alertSettingsHistoryPage }} of {{ alertSettingsHistoryLastPage }}</span>
              <button :disabled="alertSettingsHistoryLoading || alertSettingsHistoryPage >= alertSettingsHistoryLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAlertSettingsHistory(alertSettingsHistoryPage + 1)">Next</button>
            </div>
          </div>
        </section>
        <section class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Security alerts</h2>
          <p class="mt-1 text-sm text-gray-600">Scheduled detection combines recorded failed logins with CAPTCHA, rate-limit or IP blocks from the same Store source. Alerts are not proof of abuse. Acknowledging does not block a source; a later matching event can require renewed attention.</p>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="loadAlerts(1)">
            <label class="text-sm text-gray-700">Status
              <select v-model="alertFilters.status" class="mt-1 block rounded border border-gray-300 p-2">
                <option value="">All</option><option value="unacknowledged">Unacknowledged</option><option value="acknowledged">Acknowledged</option>
              </select>
            </label>
            <label class="text-sm text-gray-700">Source IP
              <input v-model.trim="alertFilters.ip" class="mt-1 block rounded border border-gray-300 p-2" placeholder="IPv4 or IPv6">
            </label>
            <button type="submit" :disabled="alertsLoading" class="rounded border px-4 py-2 disabled:opacity-50">Search alerts</button>
          </form>
          <p v-if="alertsError" role="alert" class="mt-4 text-sm text-red-700">{{ alertsError }}</p>
          <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Detected</th><th class="p-3">Source IP</th><th class="p-3">Failed logins</th><th class="p-3">Blocked events</th><th class="p-3">Last detected</th><th class="p-3">Status</th><th class="p-3">Action</th></tr></thead>
              <tbody>
                <tr v-for="alert in alerts" :key="alert.id" class="border-t border-gray-100">
                  <td class="p-3">{{ alert.detected_at }}</td><td class="p-3">{{ alert.source_ip }}</td><td class="p-3">{{ alert.failed_logins }}</td>
                  <td class="p-3">{{ alert.blocked_events }}</td><td class="p-3">{{ alert.last_detected_at }}</td><td class="p-3">{{ alert.needs_attention ? 'Needs attention' : 'Acknowledged' }}</td>
                  <td class="space-y-2 p-3">
                    <button v-if="alert.needs_attention" type="button" :disabled="alertsLoading" class="block rounded border px-3 py-1 disabled:opacity-40" @click="acknowledgeAlert(alert)">Acknowledge</button>
                    <button type="button" :disabled="alertsLoading" class="block rounded border px-3 py-1 disabled:opacity-40" @click="selectAlert(alert)">History</button>
                  </td>
                </tr>
                <tr v-if="!alertsLoading && !alertsError && alerts.length === 0"><td colspan="7" class="p-6 text-center text-gray-500">No matching alerts.</td></tr>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t pt-4 text-sm">
            <button :disabled="alertsLoading || alertsPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAlerts(alertsPage - 1)">Previous</button>
            <span>Page {{ alertsPage }} of {{ alertsLastPage }}</span>
            <button :disabled="alertsLoading || alertsPage >= alertsLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAlerts(alertsPage + 1)">Next</button>
          </div>
          <div v-if="selectedAlert" class="mt-4 border-t pt-4">
            <h3 class="font-semibold text-gray-900">Alert {{ selectedAlert.id }} acknowledgement history</h3>
            <p v-if="ackHistoryError" role="alert" class="mt-2 text-sm text-red-700">{{ ackHistoryError }}</p>
            <ul class="mt-2 text-sm text-gray-700">
              <li v-for="entry in ackHistory" :key="entry.id" class="border-t py-2">
                {{ entry.created_at }} · Actor {{ entry.actor_id }} · Through event {{ entry.last_event_id }} · Request {{ entry.request_id }}
              </li>
            </ul>
            <p v-if="!ackHistoryLoading && !ackHistoryError && ackHistory.length === 0" class="mt-2 text-sm text-gray-500">No acknowledgements.</p>
            <div class="mt-3 flex items-center justify-between text-sm">
              <button :disabled="ackHistoryLoading || ackHistoryPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAckHistory(ackHistoryPage - 1)">Previous</button>
              <span>Page {{ ackHistoryPage }} of {{ ackHistoryLastPage }}</span>
              <button :disabled="ackHistoryLoading || ackHistoryPage >= ackHistoryLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadAckHistory(ackHistoryPage + 1)">Next</button>
            </div>
          </div>
        </section>
        <section class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Temporary IP restrictions</h2>
          <p class="mt-1 text-sm text-gray-600">These rules restrict Store login, registration, password recovery and email verification only. Other Store endpoints and the corporate site are not covered. Review shared networks and trusted proxy settings before blocking.</p>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="createIpRestriction">
            <label class="text-sm text-gray-700">IPv4, IPv6 or CIDR
              <input v-model.trim="ipRestrictionForm.network" required maxlength="49" class="mt-1 block rounded border border-gray-300 p-2" placeholder="192.0.2.0/24">
            </label>
            <label class="text-sm text-gray-700">Duration in hours
              <input v-model.number="ipRestrictionForm.hours" required type="number" min="1" max="168" class="mt-1 block w-28 rounded border border-gray-300 p-2">
            </label>
            <label class="text-sm text-gray-700">Reason (no secrets)
              <input v-model.trim="ipRestrictionForm.reason" required minlength="2" maxlength="500" class="mt-1 block rounded border border-gray-300 p-2">
            </label>
            <button type="submit" :disabled="ipLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Create restriction</button>
          </form>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="loadIpRestrictions(1)">
            <label class="text-sm text-gray-700">Status
              <select v-model="ipStatus" class="mt-1 block rounded border border-gray-300 p-2">
                <option value="">All</option><option value="active">Active</option><option value="inactive">Expired or revoked</option>
              </select>
            </label>
            <button type="submit" :disabled="ipLoading" class="rounded border px-4 py-2 disabled:opacity-50">Search</button>
          </form>
          <p v-if="ipError" role="alert" class="mt-4 text-sm text-red-700">{{ ipError }}</p>
          <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Network</th><th class="p-3">Reason</th><th class="p-3">Created by</th><th class="p-3">Expires</th><th class="p-3">Revoked</th><th class="p-3">Action</th></tr></thead>
              <tbody>
                <tr v-for="restriction in ipRestrictions" :key="restriction.id" class="border-t border-gray-100">
                  <td class="p-3">{{ restriction.network }}</td><td class="p-3">{{ restriction.reason }}</td><td class="p-3">{{ restriction.created_by }}</td>
                  <td class="p-3">{{ restriction.expires_at }}</td><td class="p-3">{{ restriction.revoked_at || '-' }}</td>
                  <td class="p-3"><button v-if="!restriction.revoked_at" type="button" :disabled="ipLoading" class="rounded border border-red-300 px-3 py-1 text-red-700 disabled:opacity-40" @click="revokeIpRestriction(restriction)">Revoke</button></td>
                </tr>
                <tr v-if="!ipLoading && !ipError && ipRestrictions.length === 0"><td colspan="6" class="p-6 text-center text-gray-500">No matching restrictions.</td></tr>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t pt-4 text-sm">
            <button :disabled="ipLoading || ipPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadIpRestrictions(ipPage - 1)">Previous</button>
            <span>Page {{ ipPage }} of {{ ipLastPage }}</span>
            <button :disabled="ipLoading || ipPage >= ipLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadIpRestrictions(ipPage + 1)">Next</button>
          </div>
        </section>
        <section class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Store registration email-domain policies</h2>
          <p class="mt-1 text-sm text-gray-600">Feed-managed disposable-domain blocks and manually managed rules apply to Store registration, including subdomains. Consumer email providers are exempt from the feed by default. Enter international domains in ASCII (punycode); a more specific manual rule overrides a parent rule. Unknown domains are allowed.</p>
          <div class="mt-3 rounded bg-gray-50 p-3 text-sm text-gray-700">
            <p>Last successful feed update: {{ domainFeedStatus?.last_refreshed_at || 'Not refreshed yet' }}</p>
            <p>Feed-managed domains: {{ domainFeedStatus?.domain_count ?? 'Not available' }}</p>
            <p v-if="domainFeedStatus?.content_hash" class="break-all">Feed SHA-256: {{ domainFeedStatus.content_hash }}</p>
            <p v-if="domainFeedStatusError" role="alert" class="text-red-700">{{ domainFeedStatusError }}</p>
          </div>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="saveDomainPolicy">
            <label class="text-sm text-gray-700">Domain
              <input v-model.trim="domainForm.domain" required maxlength="253" placeholder="example.com" class="mt-1 block rounded border border-gray-300 p-2">
            </label>
            <label class="text-sm text-gray-700">Action
              <select v-model="domainForm.action" class="mt-1 block rounded border border-gray-300 p-2">
                <option value="block">Block registration</option><option value="allow">Allow exception</option>
              </select>
            </label>
            <button type="submit" :disabled="domainLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Save policy</button>
          </form>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="loadDomainPolicies(1)">
            <label class="text-sm text-gray-700">Find exact domain
              <input v-model.trim="domainSearch" maxlength="253" class="mt-1 block rounded border border-gray-300 p-2">
            </label>
            <button type="submit" :disabled="domainLoading" class="rounded border px-4 py-2 disabled:opacity-50">Search</button>
          </form>
          <p v-if="domainError" role="alert" class="mt-4 text-sm text-red-700">{{ domainError }}</p>
          <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Domain</th><th class="p-3">Action</th><th class="p-3">Source</th><th class="p-3">Updated by</th><th class="p-3">Updated</th></tr></thead>
              <tbody>
                <tr v-for="policy in domainPolicies" :key="policy.id" class="border-t border-gray-100">
                  <td class="p-3">{{ policy.domain }}</td><td class="p-3">{{ policy.action }}</td><td class="p-3">{{ policy.source }}</td><td class="p-3">{{ policy.source === 'feed' ? 'Automated feed' : policy.updated_by }}</td><td class="p-3">{{ policy.updated_at }}</td>
                </tr>
                <tr v-if="!domainLoading && !domainError && domainPolicies.length === 0"><td colspan="5" class="p-6 text-center text-gray-500">No matching policies.</td></tr>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t pt-4 text-sm">
            <button :disabled="domainLoading || domainPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadDomainPolicies(domainPage - 1)">Previous</button>
            <span>Page {{ domainPage }} of {{ domainLastPage }}</span>
            <button :disabled="domainLoading || domainPage >= domainLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadDomainPolicies(domainPage + 1)">Next</button>
          </div>
          <button type="button" :disabled="domainHistoryLoading" class="mt-4 rounded border px-3 py-2 text-sm disabled:opacity-40" @click="loadDomainHistory(1)">View policy history for current search</button>
          <p v-if="domainHistoryError" role="alert" class="mt-3 text-sm text-red-700">{{ domainHistoryError }}</p>
          <div v-if="domainHistoryVisible" class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr><th class="p-3">Time</th><th class="p-3">Domain</th><th class="p-3">Action</th><th class="p-3">Actor ID</th><th class="p-3">Request ID</th></tr></thead>
              <tbody>
                <tr v-for="entry in domainHistory" :key="entry.id" class="border-t border-gray-100">
                  <td class="p-3">{{ entry.created_at }}</td><td class="p-3">{{ entry.domain }}</td><td class="p-3">{{ entry.action }}</td><td class="p-3">{{ entry.actor_id }}</td><td class="p-3">{{ entry.request_id }}</td>
                </tr>
                <tr v-if="!domainHistoryLoading && !domainHistoryError && domainHistory.length === 0"><td colspan="5" class="p-6 text-center text-gray-500">No matching policy history.</td></tr>
              </tbody>
            </table>
            <div class="flex items-center justify-between border-t pt-4 text-sm">
              <button :disabled="domainHistoryLoading || domainHistoryPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadDomainHistory(domainHistoryPage - 1)">Previous</button>
              <span>Page {{ domainHistoryPage }} of {{ domainHistoryLastPage }}</span>
              <button :disabled="domainHistoryLoading || domainHistoryPage >= domainHistoryLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadDomainHistory(domainHistoryPage + 1)">Next</button>
            </div>
          </div>
        </section>
        <div class="rounded-xl bg-white p-6 shadow-lg">
          <h2 class="text-lg font-semibold text-gray-900">Unexpired Store API tokens</h2>
          <p class="mt-1 text-sm text-gray-600">These are API tokens, not a complete list of browser sessions or proof that a user is currently online.</p>
          <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="loadSessions(1)">
            <label class="text-sm text-gray-700">Account email
              <input v-model.trim="sessionEmail" type="email" class="mt-1 block rounded border border-gray-300 p-2">
            </label>
            <button type="submit" :disabled="sessionsLoading" class="rounded bg-[#2F5597] px-4 py-2 text-white disabled:opacity-50">Search tokens</button>
          </form>
          <p v-if="sessionError" role="alert" class="mt-4 text-sm text-red-700">{{ sessionError }}</p>
          <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead class="bg-gray-50 text-gray-600"><tr>
                <th class="p-3">Token ID</th><th class="p-3">Account</th><th class="p-3">Token name</th>
                <th class="p-3">Created</th><th class="p-3">Last used</th><th class="p-3">Expires</th><th class="p-3">Action</th>
              </tr></thead>
              <tbody>
                <tr v-for="session in sessions" :key="session.id" class="border-t border-gray-100">
                  <td class="p-3">{{ session.id }}</td><td class="p-3">{{ session.user_email }} ({{ session.user_status }})</td>
                  <td class="p-3">{{ session.name }}</td><td class="p-3">{{ session.created_at }}</td>
                  <td class="p-3">{{ session.last_used_at || 'Never' }}</td><td class="p-3">{{ session.expires_at || 'No explicit expiry' }}</td>
                  <td class="space-y-2 p-3">
                    <button type="button" :disabled="sessionsLoading" class="block rounded border border-red-300 px-3 py-1 text-red-700 disabled:opacity-40" @click="revokeSession(session)">Revoke token</button>
                    <button type="button" :disabled="sessionsLoading" class="block rounded border border-red-300 px-3 py-1 text-red-700 disabled:opacity-40" @click="revokeAccountTokens(session)">Revoke account tokens</button>
                  </td>
                </tr>
                <tr v-if="!sessionsLoading && !sessionError && sessions.length === 0"><td colspan="7" class="p-6 text-center text-gray-500">No matching API tokens.</td></tr>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t pt-4 text-sm">
            <button :disabled="sessionsLoading || sessionPage <= 1" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadSessions(sessionPage - 1)">Previous</button>
            <span>Page {{ sessionPage }} of {{ sessionLastPage }}</span>
            <button :disabled="sessionsLoading || sessionPage >= sessionLastPage" class="rounded border px-3 py-1 disabled:opacity-40" @click="loadSessions(sessionPage + 1)">Next</button>
          </div>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import AdminLayout from '@/components/AdminLayout.vue'
import api from '@/services/api'

const filters = reactive({ event_type: '', outcome: '', ip: '', email: '' })
const events = ref([])
const page = ref(1)
const lastPage = ref(1)
const loading = ref(false)
const error = ref('')
const sessionEmail = ref('')
const sessions = ref([])
const sessionPage = ref(1)
const sessionLastPage = ref(1)
const sessionsLoading = ref(false)
const sessionError = ref('')
const overview = ref(null)
const overviewError = ref('')
const overviewLoading = ref(false)
const incidents = ref([])
const incidentStatusFilter = ref('')
const incidentPage = ref(1)
const incidentLastPage = ref(1)
const incidentLoading = ref(false)
const incidentError = ref('')
const selectedIncident = ref(null)
const incidentEntries = ref([])
const entryPage = ref(1)
const entryLastPage = ref(1)
const incidentUpdateStatus = ref('open')
const incidentAssignee = ref('')
const incidentNote = ref('')
const domainForm = reactive({ domain: '', action: 'block' })
const domainSearch = ref('')
const domainPolicies = ref([])
const domainFeedStatus = ref(null)
const domainFeedStatusError = ref('')
const domainPage = ref(1)
const domainLastPage = ref(1)
const domainLoading = ref(false)
const domainError = ref('')
const domainHistory = ref([])
const domainHistoryVisible = ref(false)
const domainHistoryLoading = ref(false)
const domainHistoryError = ref('')
const domainHistoryPage = ref(1)
const domainHistoryLastPage = ref(1)
const ipRestrictionForm = reactive({ network: '', hours: 1, reason: '' })
const ipRestrictions = ref([])
const ipStatus = ref('')
const ipPage = ref(1)
const ipLastPage = ref(1)
const ipLoading = ref(false)
const ipError = ref('')
const alerts = ref([])
const alertFilters = reactive({ status: '', ip: '' })
const alertsPage = ref(1)
const alertsLastPage = ref(1)
const alertsLoading = ref(false)
const alertsError = ref('')
const selectedAlert = ref(null)
const ackHistory = ref([])
const ackHistoryPage = ref(1)
const ackHistoryLastPage = ref(1)
const ackHistoryLoading = ref(false)
const ackHistoryError = ref('')
const alertSettings = reactive({ window_minutes: 15, failed_logins: 5, blocked_events: 1 })
const alertSettingsLoaded = ref(false)
const alertSettingsLoading = ref(false)
const alertSettingsError = ref('')
const alertSettingsHistory = ref([])
const alertSettingsHistoryVisible = ref(false)
const alertSettingsHistoryLoading = ref(false)
const alertSettingsHistoryError = ref('')
const alertSettingsHistoryPage = ref(1)
const alertSettingsHistoryLastPage = ref(1)
const overviewMetrics = computed(() => {
  const counts = overview.value.counts
  return [
    { label: 'Successful logins', value: counts['authentication.succeeded'] },
    { label: 'Failed logins', value: counts['authentication.failed'] },
    { label: 'Registration attempts', value: counts['registration.attempted'] },
    { label: 'Pending membership requests', value: overview.value.pending_membership_requests },
  ]
})

const loadOverview = async () => {
  overviewLoading.value = true
  overviewError.value = ''
  try {
    const response = await api.get('/admin/security/overview')
    overview.value = response.data
  } catch (requestError) {
    overview.value = null
    overviewError.value = requestError.response?.data?.message || 'Unable to load the security overview.'
  } finally {
    overviewLoading.value = false
  }
}

const search = async (targetPage) => {
  loading.value = true
  error.value = ''
  try {
    const response = await api.post('/admin/security/events/search', { ...filters, page: targetPage })
    events.value = response.data.data
    page.value = response.data.current_page
    lastPage.value = response.data.last_page
  } catch (requestError) {
    events.value = []
    page.value = 1
    lastPage.value = 1
    error.value = requestError.response?.data?.message || 'Unable to load security events.'
  } finally {
    loading.value = false
  }
}

const loadSessions = async (targetPage) => {
  sessionsLoading.value = true
  sessionError.value = ''
  try {
    const response = await api.post('/admin/security/sessions/search', { email: sessionEmail.value, page: targetPage })
    sessions.value = response.data.data
    sessionPage.value = response.data.current_page
    sessionLastPage.value = response.data.last_page
  } catch (requestError) {
    sessions.value = []
    sessionError.value = requestError.response?.data?.message || 'Unable to load API tokens.'
  } finally {
    sessionsLoading.value = false
  }
}

const revokeSession = async (session) => {
  if (!window.confirm(`Revoke token ${session.id} for ${session.user_email}?`)) return
  sessionsLoading.value = true
  sessionError.value = ''
  try {
    await api.delete(`/admin/security/sessions/${session.id}`)
    await Promise.all([loadSessions(sessionPage.value), search(1)])
  } catch (requestError) {
    sessionError.value = requestError.response?.data?.message || 'Unable to revoke this API token.'
  } finally {
    sessionsLoading.value = false
  }
}

const revokeAccountTokens = async (session) => {
  if (!window.confirm(`Revoke all current Store API tokens for ${session.user_email}? New sign-ins remain possible. Revoking your own tokens will sign you out.`)) return
  sessionsLoading.value = true
  sessionError.value = ''
  try {
    await api.post(`/admin/security/accounts/${session.user_id}/revoke-tokens`)
    await Promise.all([loadSessions(sessionPage.value), search(1)])
  } catch (requestError) {
    sessionError.value = requestError.response?.data?.message || 'Unable to revoke account API tokens.'
  } finally {
    sessionsLoading.value = false
  }
}

const loadIncidents = async (targetPage) => {
  incidentLoading.value = true
  incidentError.value = ''
  try {
    const response = await api.get('/admin/security/incidents', { params: { status: incidentStatusFilter.value, page: targetPage } })
    incidents.value = response.data.data
    incidentPage.value = response.data.current_page
    incidentLastPage.value = response.data.last_page
  } catch (requestError) {
    incidents.value = []
    incidentError.value = requestError.response?.data?.message || 'Unable to load incidents.'
  } finally {
    incidentLoading.value = false
  }
}

const loadEntries = async (targetPage) => {
  incidentLoading.value = true
  incidentError.value = ''
  try {
    const response = await api.get(`/admin/security/incidents/${selectedIncident.value.id}/entries`, { params: { page: targetPage } })
    incidentEntries.value = response.data.data
    entryPage.value = response.data.current_page
    entryLastPage.value = response.data.last_page
    return true
  } catch (requestError) {
    incidentEntries.value = []
    incidentError.value = requestError.response?.data?.message || 'Unable to load incident history.'
    return false
  } finally {
    incidentLoading.value = false
  }
}

const selectIncident = (incident) => {
  selectedIncident.value = incident
  incidentUpdateStatus.value = incident.status
  incidentAssignee.value = incident.assigned_to ?? ''
  incidentNote.value = ''
  incidentEntries.value = []
  loadEntries(1)
}

const openIncident = async (event) => {
  const note = window.prompt('Describe why this event needs review. Do not include secrets or sensitive request bodies.')
  if (note === null) return
  incidentLoading.value = true
  incidentError.value = ''
  try {
    await api.post('/admin/security/incidents', { event_id: event.id, note: note.trim() })
    await loadIncidents(1)
  } catch (requestError) {
    incidentError.value = requestError.response?.data?.message || 'Unable to open the incident.'
  } finally {
    incidentLoading.value = false
  }
}

const updateIncident = async () => {
  incidentLoading.value = true
  incidentError.value = ''
  try {
    await api.post(`/admin/security/incidents/${selectedIncident.value.id}/entries`, {
      status: incidentUpdateStatus.value, note: incidentNote.value, assigned_to: incidentAssignee.value || null,
    })
    incidentNote.value = ''
    if (await loadEntries(1)) await loadIncidents(incidentPage.value)
  } catch (requestError) {
    incidentError.value = requestError.response?.data?.message || 'Unable to update the incident.'
  } finally {
    incidentLoading.value = false
  }
}

const loadDomainPolicies = async (targetPage) => {
  domainLoading.value = true
  domainError.value = ''
  try {
    const response = await api.get('/admin/security/domain-policies', { params: { domain: domainSearch.value, page: targetPage } })
    domainPolicies.value = response.data.data
    domainPage.value = response.data.current_page
    domainLastPage.value = response.data.last_page
  } catch (requestError) {
    domainPolicies.value = []
    domainError.value = requestError.response?.data?.message || 'Unable to load domain policies.'
  } finally {
    domainLoading.value = false
  }
}

const loadDomainFeedStatus = async () => {
  domainFeedStatusError.value = ''
  try {
    const response = await api.get('/admin/security/domain-feed-status')
    domainFeedStatus.value = response.data
  } catch (requestError) {
    domainFeedStatusError.value = requestError.response?.data?.message || 'Unable to load disposable-domain feed status.'
  }
}

const saveDomainPolicy = async () => {
  if (!window.confirm(`${domainForm.action === 'block' ? 'Block' : 'Allow'} Store registrations for ${domainForm.domain} and its subdomains?`)) return
  domainLoading.value = true
  domainError.value = ''
  try {
    await api.put('/admin/security/domain-policies', domainForm)
    domainSearch.value = ''
    domainForm.domain = ''
    await loadDomainPolicies(1)
  } catch (requestError) {
    domainError.value = requestError.response?.data?.message || 'Unable to save the domain policy.'
  } finally {
    domainLoading.value = false
  }
}

const loadDomainHistory = async (targetPage) => {
  domainHistoryVisible.value = true
  domainHistoryLoading.value = true
  domainHistoryError.value = ''
  try {
    const response = await api.get('/admin/security/domain-policy-history', { params: { domain: domainSearch.value, page: targetPage } })
    domainHistory.value = response.data.data
    domainHistoryPage.value = response.data.current_page
    domainHistoryLastPage.value = response.data.last_page
  } catch (requestError) {
    domainHistory.value = []
    domainHistoryError.value = requestError.response?.data?.message || 'Unable to load domain policy history.'
  } finally {
    domainHistoryLoading.value = false
  }
}

const loadIpRestrictions = async (targetPage) => {
  ipLoading.value = true
  ipError.value = ''
  try {
    const response = await api.get('/admin/security/ip-restrictions', { params: { status: ipStatus.value, page: targetPage } })
    ipRestrictions.value = response.data.data
    ipPage.value = response.data.current_page
    ipLastPage.value = response.data.last_page
  } catch (requestError) {
    ipRestrictions.value = []
    ipError.value = requestError.response?.data?.message || 'Unable to load IP restrictions.'
  } finally {
    ipLoading.value = false
  }
}

const createIpRestriction = async () => {
  if (!window.confirm(`Restrict Store authentication for ${ipRestrictionForm.network} for ${ipRestrictionForm.hours} hours? This may affect shared networks.`)) return
  ipLoading.value = true
  ipError.value = ''
  try {
    await api.post('/admin/security/ip-restrictions', ipRestrictionForm)
    ipRestrictionForm.network = ''
    ipRestrictionForm.reason = ''
    await loadIpRestrictions(1)
  } catch (requestError) {
    ipError.value = requestError.response?.data?.message || 'Unable to create the IP restriction.'
  } finally {
    ipLoading.value = false
  }
}

const revokeIpRestriction = async (restriction) => {
  if (!window.confirm(`Revoke restriction for ${restriction.network}?`)) return
  ipLoading.value = true
  ipError.value = ''
  try {
    await api.post(`/admin/security/ip-restrictions/${restriction.id}/revoke`)
    await loadIpRestrictions(ipPage.value)
  } catch (requestError) {
    ipError.value = requestError.response?.data?.message || 'Unable to revoke the IP restriction.'
  } finally {
    ipLoading.value = false
  }
}

const loadAlerts = async (targetPage) => {
  alertsLoading.value = true
  alertsError.value = ''
  try {
    const response = await api.get('/admin/security/alerts', { params: { ...alertFilters, page: targetPage } })
    alerts.value = response.data.data
    alertsPage.value = response.data.current_page
    alertsLastPage.value = response.data.last_page
  } catch (requestError) {
    alerts.value = []
    alertsError.value = requestError.response?.data?.message || 'Unable to load security alerts.'
  } finally {
    alertsLoading.value = false
  }
}

const acknowledgeAlert = async (alert) => {
  if (!window.confirm(`Acknowledge alert ${alert.id} for ${alert.source_ip}?`)) return
  alertsLoading.value = true
  alertsError.value = ''
  try {
    await api.post(`/admin/security/alerts/${alert.id}/acknowledge`)
    await loadAlerts(alertsPage.value)
  } catch (requestError) {
    alertsError.value = requestError.response?.data?.message || 'Unable to acknowledge the alert.'
  } finally {
    alertsLoading.value = false
  }
}

const loadAckHistory = async (targetPage) => {
  ackHistoryLoading.value = true
  ackHistoryError.value = ''
  try {
    const response = await api.get(`/admin/security/alerts/${selectedAlert.value.id}/acknowledgements`, { params: { page: targetPage } })
    ackHistory.value = response.data.data
    ackHistoryPage.value = response.data.current_page
    ackHistoryLastPage.value = response.data.last_page
  } catch (requestError) {
    ackHistory.value = []
    ackHistoryError.value = requestError.response?.data?.message || 'Unable to load acknowledgement history.'
  } finally {
    ackHistoryLoading.value = false
  }
}

const selectAlert = (alert) => {
  selectedAlert.value = alert
  ackHistory.value = []
  loadAckHistory(1)
}

const loadAlertSettings = async () => {
  alertSettingsLoading.value = true
  alertSettingsError.value = ''
  try {
    const response = await api.get('/admin/security/alert-settings')
    Object.assign(alertSettings, response.data)
    alertSettingsLoaded.value = true
  } catch (requestError) {
    alertSettingsLoaded.value = false
    alertSettingsError.value = requestError.response?.data?.message || 'Unable to load alert settings.'
  } finally {
    alertSettingsLoading.value = false
  }
}

const saveAlertSettings = async () => {
  if (!window.confirm('Save these Store alert detection thresholds?')) return
  alertSettingsLoading.value = true
  alertSettingsError.value = ''
  try {
    await api.put('/admin/security/alert-settings', alertSettings)
    await loadAlertSettings()
    if (alertSettingsHistoryVisible.value) await loadAlertSettingsHistory(1)
  } catch (requestError) {
    alertSettingsError.value = requestError.response?.data?.message || 'Unable to save alert settings.'
  } finally {
    alertSettingsLoading.value = false
  }
}

const loadAlertSettingsHistory = async (targetPage) => {
  alertSettingsHistoryVisible.value = true
  alertSettingsHistoryLoading.value = true
  alertSettingsHistoryError.value = ''
  try {
    const response = await api.get('/admin/security/alert-settings/history', { params: { page: targetPage } })
    alertSettingsHistory.value = response.data.data
    alertSettingsHistoryPage.value = response.data.current_page
    alertSettingsHistoryLastPage.value = response.data.last_page
  } catch (requestError) {
    alertSettingsHistory.value = []
    alertSettingsHistoryError.value = requestError.response?.data?.message || 'Unable to load alert settings history.'
  } finally {
    alertSettingsHistoryLoading.value = false
  }
}

onMounted(() => {
  loadOverview()
  search(1)
  loadSessions(1)
  loadIncidents(1)
  loadDomainPolicies(1)
  loadDomainFeedStatus()
  loadIpRestrictions(1)
  loadAlerts(1)
  loadAlertSettings()
})
</script>

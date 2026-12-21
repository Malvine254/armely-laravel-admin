# Mela AI — Armely Website Assistant

Mela AI is the AI assistant on armely.com. It understands natural-language questions and business problems. It answers from indexed Armely website content, remembers the conversation, and escalates to the Armely team through the existing Microsoft Graph email workflow.

## Architecture

```
Browser (public/js/mela-chat.js)
  └─ POST /api/mela/conversations/{id}/messages   (token in X-Mela-Token, rate limited)
       └─ MelaChatController        validation, sanitising, config check
            └─ MelaAgent            agent loop (per-conversation lock)
                 ├─ ConversationStore   messages, recent window
                 ├─ MemoryManager       structured memory (visitor / conversation / lead / escalation)
                 ├─ ContextBuilder      system prompt + memory + summary + recent turns + message
                 ├─ AzureOpenAiClient   chat + embeddings, retries/backoff, param fallback
                 ├─ ToolRegistry        validated tool execution
                 │    ├─ search_armely_knowledge  ─┐
                 │    ├─ find_relevant_services   ─┴─ KnowledgeRetriever (semantic search)
                 │    ├─ save_visitor_details
                 │    └─ request_human_follow_up ── EscalationService ── GraphEscalationNotifier
                 ├─ OutputGuard         blocks secret / prompt disclosure
                 └─ MemoryUpdater       (after the response) JSON memory + rolling summary
```

Code lives in `app/Services/Mela/`. Configuration is centralised in `config/mela.php`, and the system prompt is in `resources/mela/system-prompt.md`.

## Request flow

1. The widget greets the visitor, rendered from `config('mela.greeting')`. A conversation is created only when the visitor first sends a message (`POST /api/mela/conversations`). The response includes a random token. Only its SHA-256 hash is stored, and every later request must present the token, which isolates sessions.
2. For each message, the controller sanitises the input (strips HTML and control characters, enforces the length limit). The agent takes a per-conversation lock and stores the user message.
3. `ContextBuilder` assembles: the system prompt, then the structured memory JSON, conversation summary and current page URL (all labelled as data), then the last N messages, then the new message.
4. The model decides whether to call tools. The loop can run for up to `MELA_MAX_TOOL_ITERATIONS` iterations; the last one forces a text answer. Each tool validates its arguments with Laravel's validator, and tool results go back to the model as JSON.
5. The reply is checked by `OutputGuard`. It is then stored with telemetry: tools used, source URLs, latency, model time, retrieval time and token counts.
6. After the response is sent, `MemoryUpdater` makes one JSON-mode call. That call updates the memory and, when the conversation is long, folds older messages into the rolling summary.

No conversational behaviour is keyword-driven. Application code only validates and executes actions.

## Responsive website widget

The open floating chat uses the available height between the visible header and the bottom obstruction, rather than a fixed desktop height. Its width scales with the viewport from 360 to 560 pixels, constrained by side margins; on phones up to 520 pixels wide it fills the width. The greeting teaser remains compact. Header and cookie-banner size changes are observed, and visual-viewport events reposition the panel above a mobile keyboard. The message area scrolls independently without shrinking message bubbles, and the composer remains within the available panel.

The widget assets are `public/css/mela-chat.css` and `public/js/mela-chat.js`; the main-site layout versions both asset URLs using their file modification times. Deploy both assets together. No store assets or vendor changes are needed.

## Memory

- **Recent window:** the last `MELA_MEMORY_WINDOW` (default 10) unsummarised messages are sent verbatim.
- **Structured memory:** stored in `mela_conversations.memory`:
  - `visitor`: name, email, company, phone. Each is stored with `source: visitor`.
  - `conversation`: goal, topic, business problem, technologies, services and products discussed, open questions.
  - `lead` flags.
  - `escalation` state and request history.
- **Rolling summary:** once there are more than `MELA_SUMMARY_THRESHOLD` unsummarised messages, older ones are folded into `mela_conversations.summary`.
- **Visitor details are verified:** a name, email, company or phone number is stored only if it literally appears in the visitor's own messages. Model inferences never overwrite details the visitor provided.
- **Retention:** conversations inactive for longer than `MELA_CONVERSATION_TTL_DAYS` (30) are deleted daily by `mela:prune`.

## Knowledge ingestion and retrieval

`php artisan mela:index` performs the following steps:

1. Discovers URLs from `{MELA_KNOWLEDGE_BASE_URL}/sitemap.xml`, recursing into sitemap indexes, plus the seed paths in `config/mela.php`. Only hosts in `MELA_KNOWLEDGE_ALLOWED_HOSTS` are accepted, and excluded patterns (admin, store, login, files) are skipped.
2. Fetches pages concurrently, honours canonical URLs, and deactivates pages that return 404/410.
3. Extracts content from `<main>`. It removes nav, header, footer, scripts, forms, cookie banners and modals, and keeps headings and lists.
4. Splits the content into sections at h1–h3 headings, then packs the sections into chunks of about 1,100 characters. Small neighbouring sections are merged; long ones are split by line and sentence.
5. Treats sections repeated on 3 or more pages (shared CTAs and banners) as boilerplate and indexes them only on the home and contact pages.
6. Skips unchanged pages using a per-page content hash, so only changed pages are re-embedded. `--force` re-embeds everything.
7. Embeds each chunk with its page title, available blog author, and section path (`text-embedding-3-large`, 1,024 dimensions). The vectors are unit-normalised and stored as packed float32 in `mela_knowledge_chunks.embedding`. Each chunk's metadata stores the title, author when present, URL, page type, section, heading, service or product, and last-updated date.

Retrieval (`KnowledgeRetriever`) embeds the query and caches the embedding by hash. It then:

1. Scores every chunk on the first 256 dimensions.
2. Re-ranks the top 120 at full precision.
3. Applies page-type weights, plus a soft boost for preferred page types.
4. Keeps at most 2 chunks per page.
5. Reports a confidence level (`high`, `low` or `none`).

If embeddings are unavailable, retrieval falls back to lexical search with `low` confidence.

The index refreshes daily at 03:15 (`MELA_REINDEX_SCHEDULE=daily|weekly|off`). An admin can trigger a refresh with `POST /admin/mela/knowledge/reindex` and check status with `GET /admin/mela/knowledge`. Both require an admin session.

Successful admin changes to published website content, including `POST`, `PUT`, `PATCH`, and `DELETE`, start a reindex after the response is sent. Manual runs also start immediately; they do not depend on cron. Old validation errors retained in the session do not suppress a successful update; errors newly flashed by the current request still prevent an index trigger. Changes made during a run remain queued for a follow-up pass. Admins can stop queued work immediately or request a safe stop of an active run from the knowledge page. A stale run is automatically released and restarted; already indexed pages are skipped. cPanel Git deployments also run `php artisan mela:index` through `.cpanel.yml`.

Admins can monitor progress, start an index, or configure a recurring interval at `/admin/mela/knowledge/manage`. Authenticated admin status polling also starts pending content changes and overdue refreshes after the response, using the same overlap guard as manual and scheduled runs. A successful overdue refresh advances the interval without overwriting a schedule edited during that run; a failed refresh remains pending. Active progress stays visible even when additional content changes are queued. For unattended operation when the admin page is closed, the production server must still run `php artisan schedule:run` every minute.

## Tools

| Tool | Purpose |
|------|---------|
| `search_armely_knowledge` | Semantic search over approved Armely content, with optional page-type preference. |
| `find_relevant_services` | Maps a plain-language business challenge to relevant services, solutions and products, with evidence. |
| `list_blog_articles` | Reads the live main-site blog catalogue, filters by topic/author/date, and orders by verified publication dates rather than semantic similarity. |
| `save_visitor_details` | Remembers contact details the visitor typed. |
| `request_human_follow_up` | Human escalation: collects missing details, records the lead, notifies the team, and prevents duplicates. |

Blog chronology uses the configured `blog.tables` candidates and the existing `BlogUrl` helper. It reads `date`, legacy `blog_date`, or `published_at`; it never treats creation/modification timestamps or record IDs as publication evidence. Drafts (when a status column exists), future-dated articles, and invalid dates are excluded. Mixed ISO and supported display dates are parsed before sorting, rather than sorted as strings. Unknown dates or missing article metadata produce an explicit incomplete-chronology warning, not a claim that the first dated result is definitively newest. Schema/data failures are logged and surfaced; semantic search is not a chronology fallback. The model selects this tool from its description and conversational intent; there is no keyword router or hardcoded article/date. This is main-site only and does not change `store/`.

## Escalation

The escalation state machine moves through `not_requested → collecting_information → submitting → submitted`. If notification fails it moves to `failed`, and a retry is allowed.

- **Required details:** name and email (`config('mela.escalation.required_fields')`). The tool reports which ones are missing, so the model asks only for those.
- **Lead record:** a row is written to the existing `consultation` table, with `service_type` set to `Mela AI Website Assistant: <topic>`.
- **Team notification:** sent via `AzureMailService` (Graph) to `NewsletterNotificationService::adminRecipientEmails()`, the same recipient list the contact forms use. The template is `emails/mela/assistant-escalation.blade.php`. It contains:
  - the visitor's details
  - the topic
  - the business need and requested action
  - the conversation summary, technologies and services discussed
  - the last 14 messages
  - the conversation ID, reference and timestamp
- **Visitor confirmation:** sent when `MELA_SEND_VISITOR_CONFIRMATION` is true.
- **Duplicate prevention:** a cache lock is held per conversation. A follow-up request that matches one already submitted returns `already_submitted`, and a new request needs the model to set `is_new_request` plus a clearly different topic. The limit is 3 per conversation. Contact details shared after submission are sent to the team as an update email.
- **No false confirmations:** the model is told the outcome and must not claim success unless `status` is `submitted`.

## Security

- **Secrets:** Azure OpenAI credentials are used only on the server and never reach the browser, responses or logs. `MelaLogger` redacts the name, email, phone, message, content, api_key and token fields.
- **Untrusted content:** website content, tool output and memory are labelled as data. Injection-like messages are flagged for extra caution. `OutputGuard` blocks replies that contain configured secrets or verbatim lines from the system prompt.
- **Session isolation:** conversation IDs are UUIDs protected by bearer tokens. A wrong token returns a 404.
- **Rate limits** (`MelaServiceProvider`):
  - `MELA_RATE_PER_MINUTE` (12) and `MELA_RATE_PER_DAY` (200) messages per IP
  - `MELA_CONVERSATIONS_PER_HOUR` (20) new conversations per IP
  - 80 messages per conversation
- **Safe rendering:** the widget escapes model output before applying minimal Markdown (bold, lists, and http(s) or site-relative links).

## Environment variables

Required (server-side only):

```
AZURE_OPENAI_ENDPOINT              # classic https://<res>.openai.azure.com or Foundry https://<res>.services.ai.azure.com/openai/v1
AZURE_OPENAI_API_KEY
AZURE_OPENAI_DEPLOYMENT            # chat deployment, e.g. gpt-4.1
AZURE_OPENAI_API_VERSION           # used by classic endpoints only
AZURE_OPENAI_EMBEDDING_DEPLOYMENT  # e.g. text-embedding-3-large
AZURE_TENANT_ID / AZURE_CLIENT_ID / AZURE_CLIENT_SECRET / MAIL_FROM_ADDRESS   # existing Graph mail
```

Optional overrides are listed in `.env.example` under `MELA_*`. If required configuration is missing, the chat API returns 503 with a fallback contact message and logs `CONFIGURATION_MISSING`. `php artisan mela:check` lists exactly what is missing.

Foundry endpoints copied with a trailing `/openai/v1/responses` are also accepted; Mela uses the v1 base for chat completions and embeddings. If Azure returns 404, check the endpoint and the actual deployment name (including any `MELA_CHAT_DEPLOYMENT` override), then clear cached configuration.

## Operations

```
php artisan migrate                       # creates mela_* tables
php artisan mela:index                    # build/refresh the knowledge index (incremental)
php artisan mela:index --url=/services/fabric   # reindex specific pages
php artisan mela:check --query="..."      # config, connectivity, index health, sample retrieval
php artisan mela:eval                     # live multi-turn scenarios (emails recorded, not sent)
php artisan mela:stats --days=7           # usage, latency, tokens, escalations, top topics
php artisan mela:prune                    # retention cleanup
```

The scheduler (`php artisan schedule:run` every minute via cron) runs the daily reindex and pruning.

Logs are written to `storage/logs/mela-*.log` as structured events:
`CHAT_STARTED`, `MESSAGE_RECEIVED`, `PROMPT_INJECTION_SUSPECTED`, `MODEL_CALL_STARTED/COMPLETED/FAILED`, `RETRIEVAL_STARTED/COMPLETED/DEGRADED`, `TOOL_SELECTED/EXECUTED/FAILED`, `INTENT_RESOLVED`, `MEMORY_UPDATED`, `ESCALATION_REQUESTED/SUBMITTED/FAILED/UPDATED`, `OUTPUT_BLOCKED`, `RESPONSE_SENT`, `CHAT_ERROR`.

## Testing

- `tests/Feature/MelaAssistantTest.php` uses a faked Azure OpenAI and a recording notifier. It covers:
  - conversation start
  - token isolation
  - the tool loop and sources
  - escalation collect → submit → dedupe
  - escalation failure
  - rejection of details the visitor never typed
  - secret-leak blocking
  - model outage
  - input validation
  - rate limiting
  - missing configuration
  - content extraction
- `php artisan mela:eval` runs the realistic multi-turn scenarios against the live model and index:
  - overview
  - natural-language problems
  - context carry-over
  - Mela product follow-ups
  - unknown pricing
  - escalation with dedupe and a phone update
  - prompt injection
  - cross-session privacy

## Deploying

1. Pull the code.
2. Add the Azure OpenAI variables to the production `.env`.
3. Run `php artisan migrate --force`.
4. Run `php artisan config:clear` (or `config:cache`).
5. Run `php artisan mela:index`. The first run embeds all pages and takes about 20 minutes; later runs are incremental.
6. Run `php artisan mela:check`.
7. Make sure cron runs `php artisan schedule:run` every minute.

## Admin monitoring and recurring refresh

Open **Admin → Mela AI** (`/admin/mela/knowledge/manage`). The tabs show index progress, the recurring refresh schedule, visitor sessions, and escalation history/transcripts. The Stop control cancels queued work or asks an active indexer to stop at the next safe page boundary.

- Apply migration `2026_09_30_000001_add_mela_admin_monitoring` before serving the updated app.
- Schedule defaults to every 24 hours; admins can select 1–1440 minutes or 1–24 hours, or disable recurring refresh. This database setting replaces `MELA_KNOWLEDGE_SCHEDULE` and survives cache clears.
- Cron should execute `php artisan schedule:run` every minute. `mela:index-scheduled` checks due refreshes, pending content edits, and changes to public Blade templates, controllers, and routes. The first check establishes the deployment fingerprint by indexing. Successful runs advance the schedule; failed runs remain eligible for retry. The scheduler handles recurring refreshes and retries; admin-triggered and content-triggered runs start after the current response.
- Successful admin content mutations trigger indexing after the response. Deployments changing public templates/controllers/routes are detected on the next scheduler tick. Other changes, such as direct database imports or asset-only deployments, are covered by recurring refreshes; deployment/import scripts can also run `php artisan mela:index` explicitly.
- Active sessions means conversation activity within five minutes, not a live browser connection. Session lists refresh every 15 seconds while their tab is visible. Existing conversation retention/pruning still applies.
- Contact details come from the visitor's stored conversation memory. Country codes use configured GeoIP with the HTTPS API fallback described below. Unknown countries are retried when visitors resume their sessions; private IPs and failed lookups show Unknown. Raw IPs are not added to session records.
- Session lists and transcripts require an active admin login, return no session tokens, and are served with the admin no-store cache policy. Failed escalation notifications are displayed separately from submitted requests.

### Country API fallback

Mela first tries configured GeoIP, then calls `https://ipwho.is/{visitor-ip}` over HTTPS for `success,country_code`. The external service receives the public visitor IP; names, emails, and messages are never sent. Successful lookups cache for seven days and failures for fifteen minutes, using hashed IP cache keys. Requests time out after two seconds. Set `MELA_GEOIP_API_ENABLED=false` to disable the API fallback. Provider documentation: https://ipwhois.io/documentation.

Unknown countries are retried when a visitor authenticates their own existing conversation (resume/message); admin requests never use the administrator's IP to locate a visitor. Old inactive sessions cannot be backfilled from stored IP hashes. Behind a proxy/CDN, configure Laravel's trusted proxies for your actual infrastructure so the request IP is the visitor's; do not trust arbitrary forwarded headers. Country is approximate IP location, not nationality.
<?php

namespace App\Http\Controllers;

use App\Exceptions\TDSynnexApiException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Message;
use App\Models\ChatSession;
use App\Models\ChatMessage;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Quote;
use App\Models\Product;
use App\Models\User;
use App\Models\AppSetting;
use App\Models\ChatAttachment;
use App\Services\Assistant\AssistantToolkit;
use App\Services\Assistant\ConversationMemory;
use App\Services\AzureOpenAiChatService;
use App\Services\NotificationService;
use App\Services\RemoteProductImageFetcher;
use App\Services\TDSynnexService;
use App\Support\ChatIntentSignals;
use App\Support\OfferPricing;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class MessageController extends Controller
{
    private const ATTACHMENT_MAX_KB = 10240;
    private const ATTACHMENT_MAX_PER_MESSAGE = 4;
    private const ATTACHMENT_TEXT_LIMIT = 12000;

    private const ATTACHMENT_ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'text/plain',
        'text/csv',
        'text/markdown',
        'application/json',
        'application/pdf',
    ];

    private const ATTACHMENT_TEXT_MIMES = [
        'text/plain',
        'text/csv',
        'text/markdown',
        'application/json',
    ];

    public function __construct(
        private AzureOpenAiChatService $assistantService,
        private NotificationService $notificationService,
        private TDSynnexService $tdsynnexService
    )
    {
    }

    /**
     * Get all messages for the authenticated user
     */
    public function getMessages(Request $request)
    {
        $status = $request->query('status'); // 'unread', 'read', or null for all
        $type = $request->query('type'); // 'order', 'quote', 'invoice', 'system'
        $limit = $request->query('limit', 20);
        
        $query = Message::where('user_id', $request->user()->id);
        
        if ($status) {
            $query->where('status', $status);
        }
        
        if ($type) {
            $query->where('type', $type);
        }
        
        $messages = $query->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($message) {
                $action = $this->resolveMessageAction($message);

                return [
                    'id' => $message->id,
                    'type' => $message->type,
                    'title' => $message->title,
                    'message' => $message->message,
                    'reference_id' => $message->reference_id,
                    'status' => $message->status,
                    'priority' => $message->priority,
                    'metadata' => $message->metadata,
                    'read_at' => $message->read_at,
                    'created_at' => $message->created_at,
                    'time_ago' => $this->getTimeAgo($message->created_at),
                    'action_link' => $action['link'],
                    'action_label' => $action['label'],
                ];
            });

        $unreadCount = Message::where('user_id', $request->user()->id)
            ->where('status', 'unread')
            ->count();

        return response()->json([
            'success' => true,
            'data' => $messages,
            'unread_count' => $unreadCount,
            'total' => count($messages),
        ]);
    }

    /**
     * Mark message as read
     */
    public function markAsRead(Request $request, $id)
    {
        $message = Message::where('user_id', $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();

        $message->markAsRead();

        return response()->json([
            'success' => true,
            'message' => 'Message marked as read',
        ]);
    }

    /**
     * Mark all messages as read
     */
    public function markAllAsRead(Request $request)
    {
        Message::where('user_id', $request->user()->id)
            ->where('status', 'unread')
            ->update([
                'status' => 'read',
                'read_at' => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'All messages marked as read',
        ]);
    }

    /**
     * Delete a message
     */
    public function deleteMessage(Request $request, $id)
    {
        $message = Message::where('user_id', $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();

        $message->delete();

        return response()->json([
            'success' => true,
            'message' => 'Message deleted successfully',
        ]);
    }

    /**
     * Get unread count
     */
    public function getUnreadCount(Request $request)
    {
        $count = Message::where('user_id', $request->user()->id)
            ->where('status', 'unread')
            ->count();

        return response()->json([
            'success' => true,
            'count' => $count,
        ]);
    }

    public function getChatSessions(Request $request): JsonResponse
    {
        $lastMessageContentSubquery = ChatMessage::query()
            ->select('content')
            ->whereColumn('chat_session_id', 'chat_sessions.id')
            ->latest('id')
            ->limit(1);

        $lastMessageRoleSubquery = ChatMessage::query()
            ->select('role')
            ->whereColumn('chat_session_id', 'chat_sessions.id')
            ->latest('id')
            ->limit(1);

        $sessions = ChatSession::where('user_id', $request->user()->id)
            ->select(['id', 'title', 'updated_at', 'last_message_at', 'escalated_to_human', 'escalated_at', 'resolved_at'])
            ->selectSub($lastMessageContentSubquery, 'last_message_content')
            ->selectSub($lastMessageRoleSubquery, 'last_message_role')
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->limit(40)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $sessions->map(function (ChatSession $session) {
                return [
                    'id' => $session->id,
                    'title' => $session->title,
                    'updated_at' => $session->updated_at,
                    'last_message_at' => $session->last_message_at,
                    'last_message_preview' => $session->last_message_content
                        ? Str::limit((string) $session->last_message_content, 80)
                        : null,
                    'last_message_role' => $session->last_message_role,
                    'escalated_to_human' => (bool) $session->escalated_to_human,
                    'escalated_at' => $session->escalated_at,
                    'resolved_at' => $session->resolved_at,
                ];
            })->values(),
        ]);
    }

    public function createChatSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:120',
        ]);

        $requestedTitle = trim((string) ($validated['title'] ?? ''));
        $normalizedTitle = $requestedTitle !== '' ? $requestedTitle : 'New chat';

        // Prevent creating multiple empty sessions for the same user.
        // Reuse the most recently updated empty thread instead.
        $existingEmpty = ChatSession::where('user_id', $request->user()->id)
            ->whereDoesntHave('messages')
            ->orderByDesc('updated_at')
            ->first();

        if ($existingEmpty) {
            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $existingEmpty->id,
                    'title' => $existingEmpty->title,
                    'updated_at' => $existingEmpty->updated_at,
                    'last_message_at' => $existingEmpty->last_message_at,
                    'last_message_preview' => null,
                    'last_message_role' => null,
                    'escalated_to_human' => (bool) $existingEmpty->escalated_to_human,
                    'escalated_at' => $existingEmpty->escalated_at,
                    'resolved_at' => $existingEmpty->resolved_at,
                ],
                'reused_empty_session' => true,
            ]);
        }

        $session = ChatSession::create([
            'user_id' => $request->user()->id,
            'title' => $normalizedTitle,
            'last_message_at' => null,
            'escalated_to_human' => false,
            'escalated_at' => null,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $session->id,
                'title' => $session->title,
                'updated_at' => $session->updated_at,
                'last_message_at' => $session->last_message_at,
                'last_message_preview' => null,
                'last_message_role' => null,
                'escalated_to_human' => false,
                'escalated_at' => null,
            ],
        ], 201);
    }

    public function getChatSessionMessages(Request $request, int $chatSessionId): JsonResponse
    {
        $session = ChatSession::where('user_id', $request->user()->id)
            ->where('id', $chatSessionId)
            ->firstOrFail();

        $messages = ChatMessage::where('chat_session_id', $session->id)
            ->orderBy('id')
            ->get()
            ->map(function (ChatMessage $message) {
                $senderName = null;

                if ($message->role === 'admin') {
                    $senderName = (string) data_get($message->metadata, 'admin_name', 'Support Team');
                }

                return [
                    'id' => $message->id,
                    'role' => $message->role,
                    'text' => $message->content,
                    'actions' => $message->actions ?? [],
                    'attachments' => $this->presentStoredAttachments($message->attachments),
                    'product_suggestions' => $this->presentProductSuggestions((array) data_get($message->metadata, 'product_suggestions', [])),
                    'degraded' => (bool) data_get($message->metadata, 'degraded', false),
                    'sender_name' => $senderName,
                    'created_at' => $message->created_at,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => [
                'session' => [
                    'id' => $session->id,
                    'title' => $session->title,
                    'updated_at' => $session->updated_at,
                    'last_message_at' => $session->last_message_at,
                    'escalated_to_human' => (bool) $session->escalated_to_human,
                    'escalated_at' => $session->escalated_at,
                    'resolved_at' => $session->resolved_at,
                ],
                'messages' => $messages,
            ],
        ]);;
    }

    public function deleteChatSession(Request $request, int $chatSessionId): JsonResponse
    {
        $session = ChatSession::where('user_id', $request->user()->id)
            ->where('id', $chatSessionId)
            ->firstOrFail();

        $session->delete();

        return response()->json([
            'success' => true,
            'deleted_count' => 1,
            'deleted_ids' => [$chatSessionId],
        ]);
    }

    public function bulkDeleteChatSessions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chat_session_ids' => 'nullable|array',
            'chat_session_ids.*' => 'integer',
            'clear_all' => 'nullable|boolean',
        ]);

        $clearAll = (bool) ($validated['clear_all'] ?? false);
        $ids = collect((array) ($validated['chat_session_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $query = ChatSession::query()->where('user_id', $request->user()->id);

        if (!$clearAll) {
            if ($ids->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No chat sessions selected for deletion.',
                ], 422);
            }

            $query->whereIn('id', $ids->all());
        }

        $deletedIds = $query->pluck('id')->map(fn ($id) => (int) $id)->values();

        if ($deletedIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'deleted_count' => 0,
                'deleted_ids' => [],
            ]);
        }

        ChatSession::whereIn('id', $deletedIds->all())->delete();

        return response()->json([
            'success' => true,
            'deleted_count' => $deletedIds->count(),
            'deleted_ids' => $deletedIds->all(),
        ]);
    }

    public function escalateChatSession(Request $request, int $chatSessionId): JsonResponse
    {
        $validated = $request->validate([
            'note' => 'nullable|string|max:600',
        ]);

        $session = ChatSession::where('user_id', $request->user()->id)
            ->where('id', $chatSessionId)
            ->firstOrFail();

        $note = trim((string) ($validated['note'] ?? ''));
        $isResolved = !empty($session->resolved_at);

        if (!$session->escalated_to_human || $isResolved) {
            $session->forceFill([
                'escalated_to_human' => true,
                'escalated_at' => now(),
                'resolved_at' => null,
            ])->save();

            $handoffText = $isResolved
                ? 'This ticket was reopened and escalated to human support. A team member will continue this conversation shortly.'
                : 'Your chat was escalated to human support. A team member can continue this conversation shortly.';

            ChatMessage::create([
                'chat_session_id' => $session->id,
                'user_id' => $request->user()->id,
                'role' => 'assistant',
                'content' => $handoffText,
                'actions' => [],
                'metadata' => [
                    'source' => $isResolved ? 'human_escalation_reopen' : 'human_escalation',
                    'note' => $note,
                ],
            ]);

            $session->forceFill([
                'last_message_at' => now(),
            ])->save();

            $this->notifyEscalationAdmins(
                $session,
                $request->user(),
                $note,
                $isResolved,
                $isResolved ? 'manual_escalation_reopen' : 'manual_escalation'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Chat escalated to human support',
            'data' => [
                'id' => $session->id,
                'escalated_to_human' => true,
                'escalated_at' => $session->escalated_at,
                'resolved_at' => $session->resolved_at,
            ],
        ]);
    }

    /**
     * Assistant chat endpoint backed by Azure OpenAI with account DB context.
     */
    public function assistantChat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => 'required|string|max:2000',
            'chat_session_id' => 'nullable|integer',
            'cart' => 'sometimes|array|max:300',
            'cart.*.productId' => 'required|string|max:64',
            'cart.*.quantity' => 'required|integer|min:1|max:10000',
            'attachment_ids' => 'sometimes|array|max:' . self::ATTACHMENT_MAX_PER_MESSAGE,
            'attachment_ids.*' => 'integer',
        ]);

        $user = $request->user();
        $session = null;
        $question = trim((string) $validated['message']);

        try {
        $session = $this->resolveOrCreateChatSession($user->id, $validated['chat_session_id'] ?? null);
        $wantsEscalation = $this->isUserEscalationIntent($question);

        $attachments = $this->resolveOwnedAttachments($user, (array) ($validated['attachment_ids'] ?? []));

        $storedUserMessage = ChatMessage::create([
            'chat_session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'user',
            'content' => $question,
            'actions' => [],
            'attachments' => $attachments->map(fn (ChatAttachment $item) => $this->presentAttachment($item))->all(),
        ]);

        if ($attachments->isNotEmpty()) {
            ChatAttachment::whereIn('id', $attachments->pluck('id'))->update(['chat_message_id' => $storedUserMessage->id]);
        }

        $this->syncSessionTitle($session, $storedUserMessage->content);

        if ((bool) $session->escalated_to_human && empty($session->resolved_at)) {
            $session->forceFill([
                'last_message_at' => now(),
            ])->save();

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => null,
                    'actions' => [],
                    'product_suggestions' => [],
                    'source' => 'human_handoff_waiting',
                    'wait_for_human' => true,
                    'chat_session' => [
                        'id' => $session->id,
                        'title' => $session->title,
                    ],
                ],
            ]);
        }

        if (!empty($session->resolved_at)) {
            if ($wantsEscalation) {
                $session->forceFill([
                    'escalated_to_human' => true,
                    'escalated_at' => now(),
                    'resolved_at' => null,
                ])->save();

                $handoffReply = 'Absolutely — I\'ve reopened this ticket and escalated it to our support team. A team member will pick up right where we left off. You\'re in good hands! 🙌';

                ChatMessage::create([
                    'chat_session_id' => $session->id,
                    'user_id' => $user->id,
                    'role' => 'assistant',
                    'content' => $handoffReply,
                    'actions' => [],
                    'metadata' => [
                        'source' => 'human_handoff_reopen_requested',
                    ],
                ]);

                $session->forceFill([
                    'last_message_at' => now(),
                ])->save();

                $this->notifyEscalationAdmins(
                    $session,
                    $user,
                    null,
                    true,
                    'assistant_reopen_escalation_intent'
                );

                return response()->json([
                    'success' => true,
                    'data' => [
                        'reply' => $handoffReply,
                        'actions' => [],
                        'product_suggestions' => [],
                        'source' => 'human_handoff_reopen_requested',
                        'chat_session' => [
                            'id' => $session->id,
                            'title' => $session->title,
                        ],
                    ],
                ]);
            }

            // Resolved chats may use AI unless the user asks to escalate again.
        }

        if (!(bool) $session->escalated_to_human && $wantsEscalation) {
            $session->forceFill([
                'escalated_to_human' => true,
                'escalated_at' => now(),
                'resolved_at' => null,
            ])->save();

            $handoffReply = 'Of course! I\'ve connected you with our support team. A real person will jump in shortly to help you out. In the meantime, feel free to share any details that might help them assist you faster. 🤝';

            ChatMessage::create([
                'chat_session_id' => $session->id,
                'user_id' => $user->id,
                'role' => 'assistant',
                'content' => $handoffReply,
                'actions' => [],
                'metadata' => [
                    'source' => 'human_handoff_requested',
                ],
            ]);

            $session->forceFill([
                'last_message_at' => now(),
            ])->save();

            $this->notifyEscalationAdmins(
                $session,
                $user,
                null,
                false,
                'assistant_escalation_intent'
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => $handoffReply,
                    'actions' => [],
                    'product_suggestions' => [],
                    'source' => 'human_handoff_requested',
                    'chat_session' => [
                        'id' => $session->id,
                        'title' => $session->title,
                    ],
                ],
            ]);
        }

        $agentResult = $this->runAssistantAgent($user, $question, $session, $storedUserMessage, $validated['cart'] ?? null, $attachments->all());

        if ($agentResult !== null) {
            if ($agentResult['escalation_reason'] !== null && !(bool) $session->escalated_to_human) {
                $session->forceFill([
                    'escalated_to_human' => true,
                    'escalated_at' => now(),
                    'resolved_at' => null,
                ])->save();

                $this->notifyEscalationAdmins($session, $user, null, false, 'assistant_tool_escalation');
            }

            ChatMessage::create([
                'chat_session_id' => $session->id,
                'user_id' => $user->id,
                'role' => 'assistant',
                'content' => $agentResult['reply'],
                'actions' => $agentResult['actions'],
                'metadata' => [
                    'source' => 'tool_agent',
                    'intent' => $agentResult['intent'],
                    'degraded' => false,
                    'tool_calls' => $agentResult['tool_calls'],
                    'catalog_search_query' => $agentResult['catalog_search_query'],
                    'cart_operations' => $agentResult['cart_operations'],
                    'product_suggestions' => $agentResult['product_suggestions'],
                ],
            ]);

            $session->forceFill(['last_message_at' => now()])->save();

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => $agentResult['reply'],
                    'actions' => $agentResult['actions'],
                    'product_suggestions' => $agentResult['product_suggestions'],
                    'source' => 'tool_agent',
                    'status' => 'ok',
                    'degraded' => false,
                    'chat_session' => [
                        'id' => $session->id,
                        'title' => $session->title,
                    ],
                    'cart_operation' => $agentResult['cart_operations'][0] ?? null,
                    'cart_operations' => $agentResult['cart_operations'],
                ],
            ]);
        }

        // Reaching here with Azure configured means the agent failed and the deterministic path
        // is answering. Flag it so a stock reply is never mistaken for a real agent answer.
        $agentUnavailable = $this->assistantService->isConfigured();

        $context = $this->buildAssistantContext($user, $question, $session->id);
        $context['address_by_name'] = $this->resolveNamePreference($question, $context['recent_chat_turns'] ?? []);
        $context['requested_quantity'] = $this->resolveRequestedQuantity($question, $context['recent_chat_turns'] ?? []);
        $queryAuditHandled = $this->handleCatalogQueryAudit($question, $context);

        if ($queryAuditHandled !== null) {
            ChatMessage::create([
                'chat_session_id' => $session->id,
                'user_id' => $user->id,
                'role' => 'assistant',
                'content' => $queryAuditHandled['reply'],
                'actions' => $queryAuditHandled['actions'],
                'metadata' => [
                    'source' => 'catalog_query_audit',
                    'catalog_search_query' => $context['catalog_search_query'] ?? null,
                    'product_suggestions' => [],
                ],
            ]);

            $session->forceFill(['last_message_at' => now()])->save();

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => $queryAuditHandled['reply'],
                    'actions' => $queryAuditHandled['actions'],
                    'product_suggestions' => [],
                    'source' => 'catalog_query_audit',
                    'chat_session' => ['id' => $session->id, 'title' => $session->title],
                ],
            ]);
        }
        $directHandled = $this->handleDirectAssistantAction($user, $question, $context);

        if ($directHandled !== null) {
            ChatMessage::create([
                'chat_session_id' => $session->id,
                'user_id' => $user->id,
                'role' => 'assistant',
                'content' => $directHandled['reply'],
                'actions' => $directHandled['actions'],
                'metadata' => [
                    'source' => 'direct_invoice_reminder',
                    'product_suggestions' => [],
                ],
            ]);

            $session->forceFill([
                'last_message_at' => now(),
            ])->save();

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => $directHandled['reply'],
                    'actions' => $directHandled['actions'],
                    'product_suggestions' => [],
                    'source' => 'direct_invoice_reminder',
                    'chat_session' => [
                        'id' => $session->id,
                        'title' => $session->title,
                    ],
                ],
            ]);
        }

        // Multi-agent orchestration: classify intent, route to specialist agent.
        $chatHistory  = $context['recent_chat_turns'] ?? [];
        $smartIntent  = $this->resolveSmartIntent($question, $context, $chatHistory);
        if ($smartIntent !== null) {
            $context['smart_intent'] = $smartIntent;
        }
        // Product conversations are resolved once, from the database-backed context. Sending
        // them through a second classifier/product agent caused the current turn and history to
        // diverge. Azure remains responsible for account/support conversations only.
        $localProductHandled = $this->handleLocalProductDiscoveryReply($question, $context);
        if ($localProductHandled !== null) {
            $agentResult = [
                'reply'               => $localProductHandled['reply'],
                'actions'             => $localProductHandled['actions'],
                'product_suggestions' => (array) ($localProductHandled['product_suggestions'] ?? []),
                'source'              => $localProductHandled['source'],
                'intent'              => 'product_search',
                'cart_operation'      => $localProductHandled['cart_operation'] ?? null,
            ];
        } else {
            $agentResult = $this->assistantService->orchestrate($question, $context, $chatHistory);

            if ($agentResult['source'] === 'unconfigured') {
                $agentResult = [
                    'reply'               => $this->buildFallbackReply($question, $context),
                    'actions'             => $this->buildAssistantActions($question, $context),
                    'product_suggestions' => (array) ($context['product_suggestions'] ?? []),
                    'source'              => 'local_fallback',
                    'intent'              => 'general_support',
                ];
            }
        }

        $assistantReply     = $this->personalizeAssistantReply((string) ($agentResult['reply'] ?? ''), $context);
        $actions            = (array) ($agentResult['actions'] ?? []);
        $productSuggestions = $this->presentProductSuggestions((array) ($agentResult['product_suggestions'] ?? []));
        $source             = (string) ($agentResult['source'] ?? 'azure_openai');
        $intent             = (string) ($agentResult['intent'] ?? 'general_support');

        $productDisplayAuthorized = ChatIntentSignals::isProductLookupIntent($question, $chatHistory);
        if ($intent !== 'product_search' || !$productDisplayAuthorized) {
            $productSuggestions = [];
            if ($intent === 'product_search') {
                $intent = 'general_support';
                $actions = [];
            }
        }

        if (!$this->shouldIncludeAssistantActions($question, $intent, $context, $productSuggestions)) {
            $actions = [];
        }

        $degraded = (bool) ($agentResult['degraded'] ?? false)
            || $agentUnavailable
            || in_array($source, ['local_fallback', 'assistant_error_fallback'], true);

        ChatMessage::create([
            'chat_session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => $assistantReply,
            'actions' => $actions,
            'metadata' => [
                'source'              => $source,
                'intent'              => $intent,
                'degraded'            => $degraded,
                'address_by_name'     => $context['address_by_name'] ?? false,
                'requested_quantity'  => $context['requested_quantity'] ?? 1,
                'catalog_search_query' => $context['catalog_search_query'] ?? null,
                'product_suggestions' => $productSuggestions,
            ],
        ]);

        $session->forceFill([
            'last_message_at' => now(),
        ])->save();

        return response()->json([
            'success' => true,
            'data' => [
                'reply'               => $assistantReply,
                'actions'             => $actions,
                'product_suggestions' => $productSuggestions,
                'source'              => $source,
                'status'              => $degraded ? 'degraded' : 'ok',
                'degraded'            => $degraded,
                'chat_session' => [
                    'id'    => $session->id,
                    'title' => $session->title,
                ],
                'cart_operation' => $agentResult['cart_operation'] ?? null,
            ],
        ]);
        } catch (\Throwable $e) {
            Log::error('Mela AI assistantChat failed', [
                'user_id' => $request->user()?->id,
                'chat_session_id' => $validated['chat_session_id'] ?? null,
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            $fallbackReply = 'Oops — Mela AI hit a temporary snag. No worries though! Please try again in a moment, or I can connect you with our support team right away.';
            $fallbackActions = [
                [
                    'label' => 'Request human support',
                    'link' => '/messages',
                ],
            ];
            $fallbackProductSuggestions = [];

            try {
                $allowProductFallback = ChatIntentSignals::isProductLookupIntent($question, []);
                if ($allowProductFallback) {
                    $fallbackSearchContext = $this->buildProductSearchContext($question, []);
                    $fallbackProductSuggestions = $this->searchProductsForAssistant($question, [], 6, $fallbackSearchContext);
                }

                if (!empty($fallbackProductSuggestions)) {
                    $count = count($fallbackProductSuggestions);
                    $fallbackReply = "Mela AI is temporarily unavailable, but I still managed to find {$count} matching product(s) from your catalog! Check them out below, or reach out to our team for more help.";
                    $fallbackActions[] = [
                        'label' => 'Open product search',
                        'link' => '/products?q=' . urlencode(ChatIntentSignals::extractCatalogSearchPhrase($question)),
                    ];
                }
            } catch (\Throwable $fallbackError) {
                Log::warning('Assistant error fallback product search failed', [
                    'user_id' => $request->user()?->id,
                    'chat_session_id' => $validated['chat_session_id'] ?? null,
                    'message' => $fallbackError->getMessage(),
                ]);
            }

            $fallbackActions = collect($fallbackActions)
                ->filter(static fn (array $action) => !empty($action['label']) && !empty($action['link']))
                ->unique(static fn (array $action) => $action['label'] . '|' . $action['link'])
                ->values()
                ->all();

            if ($session && $user) {
                try {
                    ChatMessage::create([
                        'chat_session_id' => $session->id,
                        'user_id' => $user->id,
                        'role' => 'assistant',
                        'content' => $fallbackReply,
                        'actions' => $fallbackActions,
                        'metadata' => [
                            'source' => 'assistant_error_fallback',
                            'degraded' => true,
                            'product_suggestions' => $fallbackProductSuggestions,
                        ],
                    ]);

                    $session->forceFill([
                        'last_message_at' => now(),
                    ])->save();
                } catch (\Throwable $inner) {
                    Log::error('Failed to persist Mela AI fallback message', [
                        'user_id' => $user->id,
                        'chat_session_id' => $session->id,
                        'message' => $inner->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'reply' => $fallbackReply,
                    'actions' => $fallbackActions,
                    'product_suggestions' => $fallbackProductSuggestions,
                    'source' => 'assistant_error_fallback',
                    'status' => 'degraded',
                    'degraded' => true,
                    'chat_session' => [
                        'id' => $session?->id ?? ($validated['chat_session_id'] ?? null),
                        'title' => $session?->title ?? 'New chat',
                    ],
                ],
            ], 200);
        }
    }

    /**
     * Accept a chat attachment. Files are stored on the private disk under a generated name, so
     * a crafted filename cannot escape the directory or be executed by the web server.
     */
    public function uploadAssistantAttachment(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:' . self::ATTACHMENT_MAX_KB,
                'mimetypes:' . implode(',', self::ATTACHMENT_ALLOWED_MIMES),
            ],
        ]);

        $user = $request->user();
        $file = $request->file('file');
        $mime = (string) $file->getMimeType();

        if (!in_array($mime, self::ATTACHMENT_ALLOWED_MIMES, true)) {
            return response()->json(['success' => false, 'message' => 'That file type is not supported.'], 422);
        }

        $extension = strtolower((string) $file->extension());
        $storedName = Str::uuid()->toString() . ($extension !== '' ? '.' . $extension : '');
        $path = $file->storeAs('chat-attachments/' . $user->id, $storedName, 'local');

        if ($path === false) {
            return response()->json(['success' => false, 'message' => 'Could not store the file.'], 500);
        }

        $attachment = ChatAttachment::create([
            'user_id' => $user->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => Str::limit(trim((string) $file->getClientOriginalName()), 180, ''),
            'mime_type' => $mime,
            'size_bytes' => (int) $file->getSize(),
            'extracted_text' => $this->extractAttachmentText($mime, (string) Storage::disk('local')->get($path)),
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->presentAttachment($attachment),
        ]);
    }

    /**
     * Serve an attachment. The signed URL is the authorisation here: it is issued only to the
     * owner, cannot be forged, and expires, which lets an <img> tag load it without a token.
     */
    public function showAssistantAttachment(Request $request, int $attachmentId)
    {
        $attachment = ChatAttachment::find($attachmentId);

        if (!$attachment || !Storage::disk($attachment->disk)->exists($attachment->path)) {
            abort(404);
        }

        return Storage::disk($attachment->disk)->response(
            $attachment->path,
            $attachment->original_name,
            [
                'Content-Type' => $attachment->mime_type,
                // Never let an uploaded file be interpreted as markup in the browser.
                'Content-Disposition' => 'inline; filename="' . addslashes($attachment->original_name) . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox",
            ]
        );
    }

    private function presentAttachment(ChatAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size_bytes' => $attachment->size_bytes,
            'is_image' => $attachment->isImage(),
            'url' => $this->attachmentUrl($attachment->id),
        ];
    }

    /**
     * Stored message JSON keeps an expired link, so the URL is re-signed on every read.
     */
    private function presentStoredAttachments(mixed $stored): array
    {
        return collect(is_array($stored) ? $stored : [])
            ->filter(static fn ($item) => is_array($item) && !empty($item['id']))
            ->map(fn (array $item) => [
                'id' => (int) $item['id'],
                'name' => (string) ($item['name'] ?? 'attachment'),
                'mime_type' => (string) ($item['mime_type'] ?? ''),
                'size_bytes' => (int) ($item['size_bytes'] ?? 0),
                'is_image' => (bool) ($item['is_image'] ?? false),
                'url' => $this->attachmentUrl((int) $item['id']),
            ])
            ->values()
            ->all();
    }

    private function attachmentUrl(int $attachmentId): string
    {
        // Relative on purpose: APP_URL may not match the host the SPA is served from, and an
        // absolute URL to another origin is blocked by the page's img-src CSP.
        return URL::temporarySignedRoute(
            'assistant.attachment',
            now()->addDays(7),
            ['attachmentId' => $attachmentId],
            false
        );
    }

    /**
     * Text-like uploads are read directly; images go to the model as vision input instead.
     */
    private function extractAttachmentText(string $mime, string $contents): ?string
    {
        if ($contents === '' || !in_array($mime, self::ATTACHMENT_TEXT_MIMES, true)) {
            return null;
        }

        $text = preg_replace('/\x{FEFF}/u', '', $contents) ?? $contents;
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return Str::limit(trim($text), self::ATTACHMENT_TEXT_LIMIT, '');
    }

    /**
     * Attachments referenced by a send must belong to the caller and not already be attached.
     *
     * @return \Illuminate\Support\Collection<int, ChatAttachment>
     */
    private function resolveOwnedAttachments(User $user, array $attachmentIds): \Illuminate\Support\Collection
    {
        if ($attachmentIds === []) {
            return collect();
        }

        return ChatAttachment::whereIn('id', array_slice($attachmentIds, 0, self::ATTACHMENT_MAX_PER_MESSAGE))
            ->where('user_id', $user->id)
            ->whereNull('chat_message_id')
            ->get();
    }

    /**
     * Turn uploads into model input: images become vision parts, text-like files become quoted
     * text. Anything we cannot read is declared so the model says so instead of inventing.
     *
     * @param array<int, ChatAttachment> $attachments
     */
    private function buildAttachmentParts(array $attachments): array
    {
        $parts = [];

        foreach ($attachments as $attachment) {
            if ($attachment->isImage()) {
                $dataUrl = $attachment->toDataUrl();
                if ($dataUrl !== null) {
                    $parts[] = ['type' => 'text', 'text' => "Attached image: {$attachment->original_name}"];
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]];
                }
                continue;
            }

            if (($attachment->extracted_text ?? '') !== '') {
                $parts[] = [
                    'type' => 'text',
                    'text' => "Attached file {$attachment->original_name} ({$attachment->mime_type}). Contents:\n\n{$attachment->extracted_text}",
                ];
                continue;
            }

            $parts[] = [
                'type' => 'text',
                'text' => "The customer attached {$attachment->original_name} ({$attachment->mime_type}), but its contents could not be read as text. Say so plainly and ask them to paste the relevant part or send it as an image.",
            ];
        }

        return $parts;
    }

    /**
     * Convert timestamp to human-readable "time ago" format
     */
    private function getTimeAgo($date)
    {
        $now = now();
        $diff = $now->diff($date);

        if ($diff->days > 0) {
            if ($diff->days === 1) return '1 day ago';
            if ($diff->days < 7) return $diff->days . ' days ago';
            if ($diff->days < 30) return floor($diff->days / 7) . ' weeks ago';
            return floor($diff->days / 30) . ' months ago';
        }
        if ($diff->h > 0) {
            return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
        }
        if ($diff->i > 0) {
            return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
        }
        return 'just now';
    }

    /**
     * Resolve a user-facing deep link for a message.
     */
    private function resolveMessageAction($message): array
    {
        $metadataAction = collect((array) data_get($message->metadata, 'actions', []))
            ->first(fn ($action) => !empty($action['label']) && !empty($action['link']));

        if (is_array($metadataAction)) {
            return [
                'link' => (string) $metadataAction['link'],
                'label' => (string) $metadataAction['label'],
            ];
        }

        $referenceId = trim((string) ($message->reference_id ?? ''));
        $title = strtolower((string) ($message->title ?? ''));
        $body = strtolower((string) ($message->message ?? ''));

        if ($message->type === 'invoice' && $referenceId !== '') {
            $isPaymentDue = str_contains($title, 'ready for payment')
                || str_contains($title, 'due')
                || str_contains($body, 'ready for payment')
                || str_contains($body, 'pay')
                || str_contains($body, 'due');

            if ($isPaymentDue) {
                return [
                    'link' => '/payment?mode=invoice&invoiceNumber=' . urlencode($referenceId) . '&from=' . urlencode('/messages'),
                    'label' => 'Pay now',
                ];
            }

            return [
                'link' => '/invoices?invoiceNumber=' . urlencode($referenceId),
                'label' => 'View invoice',
            ];
        }

        if ($message->type === 'quote' && $referenceId !== '') {
            return [
                'link' => '/quotes?view=' . urlencode($referenceId),
                'label' => 'View quote',
            ];
        }

        if ($message->type === 'order' && $referenceId !== '') {
            return [
                'link' => '/orders?view=' . urlencode($referenceId),
                'label' => 'View order',
            ];
        }

        return [
            'link' => null,
            'label' => null,
        ];
    }

    private function handleDirectAssistantAction(User $user, string $question, array $context): ?array
    {
        if (!$this->isInvoiceReminderIntent($question)) {
            return null;
        }

        $focusedInvoice = $context['focused_invoice'] ?? null;
        if (!is_array($focusedInvoice) || empty($focusedInvoice['invoice_number'])) {
            return [
                'reply' => 'I can send an invoice reminder email once you include the invoice number. Send a message like: send invoice reminder for INV-202604-00012 to my email.',
                'actions' => [
                    [
                        'label' => 'See all invoices',
                        'link' => '/invoices',
                    ],
                ],
            ];
        }

        $invoiceNumber = (string) $focusedInvoice['invoice_number'];
        $invoice = Invoice::where('user_id', $user->id)
            ->where('invoice_number', $invoiceNumber)
            ->first();

        if (!$invoice) {
            return [
                'reply' => "I could not find invoice {$invoiceNumber} on your account.",
                'actions' => [
                    [
                        'label' => 'See all invoices',
                        'link' => '/invoices',
                    ],
                ],
            ];
        }

        $recipientEmail = trim((string) ($user->email ?? ''));
        if ($recipientEmail === '') {
            return [
                'reply' => "I found {$invoiceNumber}, but your account does not have a valid email address for sending the reminder.",
                'actions' => [
                    [
                        'label' => 'Update profile',
                        'link' => '/profile',
                    ],
                    [
                        'label' => 'See all invoices',
                        'link' => '/invoices',
                    ],
                ],
            ];
        }

        $totalAmount = (float) ($invoice->total_amount ?? 0);
        $paidAmount = (float) ($invoice->paid_amount ?? 0);
        $balanceDue = max(0, $totalAmount - $paidAmount);

        if (strtolower((string) $invoice->status) === 'paid' || $balanceDue <= 0.01) {
            return [
                'reply' => "Invoice {$invoiceNumber} is already fully paid, so no reminder email is needed.",
                'actions' => [
                    [
                        'label' => 'View invoice',
                        'link' => '/invoices?invoiceNumber=' . urlencode($invoiceNumber),
                    ],
                ],
            ];
        }

        try {
            $sent = $this->notificationService->sendInvoiceReminderNotification($invoice);
        } catch (\Throwable $e) {
            Log::error('Assistant failed to send invoice reminder: ' . $e->getMessage(), [
                'invoice_number' => $invoiceNumber,
                'user_id' => $user->id,
            ]);

            return [
                'reply' => "I found {$invoiceNumber}, but the reminder email could not be sent right now. Please try again in a moment.",
                'actions' => [
                    [
                        'label' => 'See all invoices',
                        'link' => '/invoices',
                    ],
                ],
            ];
        }

        if (!$sent) {
            return [
                'reply' => "I found {$invoiceNumber}, but the reminder email could not be sent right now. Please try again in a moment.",
                'actions' => [
                    [
                        'label' => 'See all invoices',
                        'link' => '/invoices',
                    ],
                ],
            ];
        }

        $dueAt = optional($invoice->due_at)?->toDateString();
        $dueText = $dueAt ? " payment is due by {$dueAt}." : '';
        $balanceText = $this->formatAssistantMoney($balanceDue);

        return [
            'reply' => "I sent an invoice reminder for {$invoiceNumber} to your email: {$recipientEmail}. Balance due is {$balanceText}.{$dueText}",
            'actions' => [
                [
                    'label' => 'View invoice',
                    'link' => '/invoices?invoiceNumber=' . urlencode($invoiceNumber),
                ],
                [
                    'label' => 'Download invoice PDF',
                    'link' => '/api/v1/invoices/' . urlencode($invoiceNumber) . '/pdf',
                ],
                [
                    'label' => 'Pay this invoice',
                    'link' => '/payment?mode=invoice&invoiceNumber=' . urlencode($invoiceNumber) . '&from=' . urlencode('/messages'),
                ],
            ],
        ];
    }

    private function isInvoiceReminderIntent(string $question): bool
    {
        $normalized = strtolower($question);

        return Str::contains($normalized, [
            'send invoice reminder',
            'send reminder',
            'email reminder',
            'remind me about invoice',
            'send the reminder',
            'send this invoice reminder',
        ]);
    }

    private function isUserEscalationIntent(string $message): bool
    {
        $normalized = strtolower(trim($message));
        if ($normalized === '') {
            return false;
        }

        if (Str::contains($normalized, [
            'do not escalate',
            'dont escalate',
            "don't escalate",
            'no need to escalate',
            'no escalation',
            'keep this with ai',
            'use ai',
        ])) {
            return false;
        }

        // Require explicit handoff phrasing to avoid accidental escalations.
        return Str::contains($normalized, [
            'please escalate',
            'escalate this',
            'escalate to human',
            'connect me to human support',
            'connect me to a human',
            'transfer me to human support',
            'talk to a human',
            'speak to a human',
            'i want human support',
            'i need human support',
            'live agent',
            'real person',
            'handoff to human',
        ]);
    }

    /**
     * Primary conversational path. The model reasons over the conversation and calls tools for
     * every catalogue, account and cart fact. Returns null when Azure OpenAI is unavailable, so
     * the deterministic local path below can still answer.
     */
    private function runAssistantAgent(User $user, string $question, ChatSession $session, ChatMessage $currentMessage, ?array $cart = null, array $attachments = []): ?array
    {
        if (!$this->assistantService->isConfigured()) {
            return null;
        }

        $recentContext = $this->loadRecentProductContext($session->id, $currentMessage->id);
        $recentContext['cart'] = $cart ?? [];
        $recentContext['cart_provided'] = $cart !== null;
        $memory = new ConversationMemory($session, $currentMessage);

        $toolkit = new AssistantToolkit(
            $user,
            fn (string $query, array $searchContext, int $limit): array => $this->discoverProductsForAssistant($query, $searchContext, $limit),
            $recentContext,
            $memory
        );

        try {
            $outcome = $this->assistantService->runAgent(
                $question,
                [
                    'name' => (string) ($user->name ?? ''),
                    'email' => (string) ($user->email ?? ''),
                    'recent_products' => $recentContext['products'] ?? [],
                    'product_lists' => $recentContext['product_lists'] ?? [],
                    'conversation_memory' => $memory->context(),
                    'staged_product_id' => $recentContext['staged_product_id'] ?? null,
                    'staged_quantity' => $recentContext['staged_quantity'] ?? null,
                    'staged_items' => $recentContext['staged_items'] ?? [],
                    'cart_line_count' => count($cart ?? []),
                ],
                $this->loadRecentChatTurns($session->id, $question, $currentMessage->id),
                $toolkit,
                $this->buildAttachmentParts($attachments)
            );
        } catch (\Throwable $e) {
            Log::warning('Mela AI tool agent failed', [
                'user_id' => $user->id,
                'chat_session_id' => $session->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        if ($outcome === null) {
            return null;
        }

        $cartOperations = $toolkit->cartOperations();
        // Only confirmed recommendations and current cart changes produce cards.
        $productSuggestions = $toolkit->used('present_products') || $cartOperations !== []
            ? $this->presentProductSuggestions($toolkit->productSuggestions())
            : [];

        return [
            'reply' => $outcome['reply'],
            'actions' => $this->buildToolAgentActions($toolkit),
            'product_suggestions' => $productSuggestions,
            'cart_operations' => $cartOperations,
            'catalog_search_query' => $toolkit->lastCatalogQuery() ?: null,
            'tool_calls' => $outcome['tool_calls'],
            'intent' => $this->toolAgentIntent($toolkit),
            'escalation_reason' => $toolkit->escalationReason(),
        ];
    }

    /**
     * Actions follow what the agent did, not what the customer's wording happened to contain.
     */
    private function buildToolAgentActions(AssistantToolkit $toolkit): array
    {
        $actions = [];
        $cartOperations = collect($toolkit->cartOperations());

        if ($cartOperations->contains(static fn (array $operation) => $operation['type'] === 'prepare_quote')) {
            $actions[] = ['label' => 'Review and submit quote', 'link' => '/cart?assistant_quote=1'];
        } elseif ($cartOperations->isNotEmpty() || $toolkit->used('view_cart')) {
            $actions[] = ['label' => 'Review cart', 'link' => '/cart'];
        }

        if ($toolkit->used('search_catalog') && $toolkit->productSuggestions() !== []) {
            $query = $toolkit->lastCatalogQuery();
            $actions[] = [
                'label' => 'Open product search',
                'link' => $query !== '' ? '/products?q=' . urlencode($query) : '/products',
            ];
        }

        if ($toolkit->used('list_orders')) {
            $actions[] = ['label' => 'Open orders', 'link' => '/orders'];
        }

        if ($toolkit->used('list_quotes')) {
            $actions[] = ['label' => 'Open quotes', 'link' => '/quotes'];
        }

        if ($toolkit->used('list_invoices')) {
            $actions[] = ['label' => 'See all invoices', 'link' => '/invoices'];
        }

        if ($toolkit->escalationReason() !== null) {
            $actions[] = ['label' => 'Open support messages', 'link' => '/messages'];
        }

        return collect($actions)
            ->unique(static fn (array $action) => $action['label'] . '|' . $action['link'])
            ->take(3)
            ->values()
            ->all();
    }

    private function toolAgentIntent(AssistantToolkit $toolkit): string
    {
        foreach ([
            'present_products' => 'product_search',
            'search_catalog' => 'product_search',
            'get_product' => 'product_search',
            'add_to_cart' => 'product_search',
            'list_orders' => 'order_status',
            'list_quotes' => 'quote_management',
            'list_invoices' => 'invoice_payment',
        ] as $tool => $intent) {
            if ($toolkit->used($tool)) {
                return $intent;
            }
        }

        return 'general_support';
    }

    /**
     * Products the customer has already been shown, plus anything staged into their cart, so a
     * follow-up like "make it five" resolves without asking them to name the product again.
     */
    private function loadRecentProductContext(int $chatSessionId, ?int $beforeMessageId = null): array
    {
        if (!Schema::hasTable('chat_messages')) {
            return [];
        }

        $messages = ChatMessage::where('chat_session_id', $chatSessionId)
            ->when($beforeMessageId !== null, fn ($query) => $query->where('id', '<', $beforeMessageId))
            ->where('role', 'assistant')
            ->where(function ($query) {
                $query->whereJsonLength('metadata->product_suggestions', '>', 0)
                    ->orWhereJsonLength('metadata->cart_operations', '>', 0)
                    ->orWhereJsonLength('metadata->cart_operation->items', '>', 0);
            })
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'metadata']);

        $products = [];
        $productLists = [];
        $stagedItems = [];
        $foundCartChange = false;
        $stagedProductId = null;
        $stagedQuantity = null;

        foreach ($messages as $message) {
            $operations = (array) data_get($message->metadata, 'cart_operations', []);
            if ($operations === [] && data_get($message->metadata, 'cart_operation')) {
                $operations = [array_replace(['type' => 'add_to_cart'], (array) data_get($message->metadata, 'cart_operation'))];
            }
            if (!$foundCartChange && $operations !== []) {
                $foundCartChange = true;
                foreach ($operations as $operation) {
                    if (($operation['type'] ?? '') === 'remove_from_cart') {
                        foreach ((array) ($operation['items'] ?? []) as $cartItem) {
                            unset($stagedItems[(string) ($cartItem['productId'] ?? '')]);
                        }
                        continue;
                    }
                    if (!in_array($operation['type'] ?? '', ['add_to_cart', 'set_cart_quantity', 'prepare_quote'], true)) {
                        continue;
                    }
                    foreach ((array) ($operation['items'] ?? []) as $cartItem) {
                        if (!empty($cartItem['productId'])) {
                            $stagedItems[(string) $cartItem['productId']] = [
                                'product_id' => (string) $cartItem['productId'],
                                'requested_quantity' => (int) ($cartItem['quantity'] ?? 1),
                            ];
                        }
                    }
                }
            }

            $list = [];
            foreach ((array) data_get($message->metadata, 'product_suggestions', []) as $product) {
                $id = (string) ($product['product_id'] ?? '');
                if ($id === '') {
                    continue;
                }

                $reference = [
                    'product_id' => $id,
                    'name' => (string) ($product['name'] ?? ''),
                    'sku' => (string) ($product['sku'] ?? ''),
                    'shown_price_usd' => round((float) ($product['price'] ?? 0), 2),
                ];
                $list[] = $reference;
                if (!isset($products[$id]) && count($products) < 24) {
                    $products[$id] = $reference;
                }
            }
            if ($list !== [] && count($productLists) < 3) {
                $productLists[] = [
                    'message_id' => $message->id,
                    'products_in_display_order' => array_slice($list, 0, 8),
                ];
            }
        }

        if (count($stagedItems) === 1) {
            $stagedProductId = array_values($stagedItems)[0]['product_id'];
            $stagedQuantity = array_values($stagedItems)[0]['requested_quantity'];
        }

        return array_filter([
            'products' => array_values($products),
            'product_lists' => $productLists,
            'staged_items' => array_values($stagedItems),
            'staged_product_id' => $stagedProductId,
            'staged_quantity' => $stagedQuantity,
        ]);
    }

    /**
     * @return array<int, array{role: string, content: string}>
     */
    private function loadRecentChatTurns(int $chatSessionId, string $currentQuestion, ?int $beforeMessageId = null): array
    {
        if (!Schema::hasTable('chat_messages')) {
            return [];
        }

        $turns = ChatMessage::where('chat_session_id', $chatSessionId)
            ->when($beforeMessageId !== null, fn ($query) => $query->where('id', '<', $beforeMessageId))
            ->orderByDesc('id')
            ->limit(21)
            ->get(['role', 'content'])
            ->reverse()
            ->map(static fn (ChatMessage $message) => [
                'role' => (string) $message->role,
                'content' => (string) $message->content,
            ])
            ->values()
            ->all();

        // The turn being answered was persisted a moment ago; it is supplied separately.
        $latest = end($turns);
        if ($beforeMessageId === null && is_array($latest)
            && strtolower($latest['role']) === 'user'
            && ChatIntentSignals::normalizeQuestion($latest['content']) === ChatIntentSignals::normalizeQuestion($currentQuestion)) {
            array_pop($turns);
        }

        return $turns;
    }

    private function buildAssistantContext($user, string $question, ?int $chatSessionId = null): array
    {
        $hasInvoicesTable = Schema::hasTable('invoices');
        $hasOrdersTable = Schema::hasTable('orders');
        $hasQuotesTable = Schema::hasTable('quotes');
        $hasChatMessagesTable = Schema::hasTable('chat_messages');

        $recentInvoices = $hasInvoicesTable
            ? Invoice::where('user_id', $user->id)
                ->orderByDesc('issued_at')
                ->orderByDesc('id')
                ->limit(8)
                ->get(['invoice_number', 'status', 'total_amount', 'paid_amount', 'due_at', 'order_number', 'items'])
            : collect();

        $recentOrders = $hasOrdersTable
            ? Order::where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(6)
                ->get(['order_number', 'quote_id', 'status', 'payment_status', 'total_amount', 'items', 'tracking_info', 'created_at'])
            : collect();

        $completedPaidQuotes = $hasQuotesTable
            ? Quote::where('user_id', $user->id)
                ->with('order:id,quote_id,order_number,payment_status,status')
                ->orderByDesc('created_at')
                ->get(['quote_id', 'status', 'total_amount', 'created_at'])
                ->map(function (Quote $quote) {
                    return [
                        'quote_id'       => $quote->quote_id,
                        'status'         => $quote->status,
                        'total_amount'   => (float) $quote->total_amount,
                        'order_number'   => optional($quote->order)->order_number,
                        'payment_status' => optional($quote->order)->payment_status,
                        'order_status'   => optional($quote->order)->status,
                        'created_at'     => optional($quote->created_at)?->toIso8601String(),
                    ];
                })
                ->all()
            : [];

        $invoiceNumber = $this->extractInvoiceNumber($question);
        $focusedInvoice = null;
        if ($hasInvoicesTable && $invoiceNumber !== null) {
            $focusedInvoice = Invoice::where('user_id', $user->id)
                ->where('invoice_number', $invoiceNumber)
                ->first(['invoice_number', 'status', 'total_amount', 'paid_amount', 'due_at', 'order_number', 'items']);
        }

        $invoiceSummaries = $recentInvoices->map(function (Invoice $invoice) {
            $remaining = max(0, (float) $invoice->total_amount - (float) $invoice->paid_amount);
            $rawItems = is_array($invoice->items) ? $invoice->items : [];
            $itemLines = collect($rawItems)->map(function ($it) {
                if (!is_array($it)) return null;
                $name = (string) ($it['product_name'] ?? $it['name'] ?? $it['description'] ?? '');
                $qty  = (int) ($it['quantity'] ?? $it['qty'] ?? 1);
                $unit = (float) ($it['unit_price'] ?? $it['price'] ?? 0);
                if ($name === '') return null;
                $priceStr = $unit > 0 ? ' x $' . number_format($unit, 2) : '';
                return "{$name} (qty: {$qty}{$priceStr})";
            })->filter()->values()->all();
            return [
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'order_number' => $invoice->order_number,
                'total_amount' => (float) $invoice->total_amount,
                'paid_amount' => (float) $invoice->paid_amount,
                'remaining_amount' => $remaining,
                'due_at' => optional($invoice->due_at)?->toDateString(),
                'items' => $itemLines,
            ];
        })->all();

        $openInvoiceTotal = collect($invoiceSummaries)
            ->filter(static fn (array $invoice) => (float) ($invoice['remaining_amount'] ?? 0) > 0.01)
            ->sum('remaining_amount');

        $recentChatTurns = [];
        if ($hasChatMessagesTable && $chatSessionId) {
            $recentChatTurns = ChatMessage::where('chat_session_id', $chatSessionId)
                ->orderByDesc('id')
                ->limit(10)
                ->get(['role', 'content', 'metadata'])
                ->reverse()
                ->values()
                ->map(fn (ChatMessage $item) => [
                    'role' => $item->role,
                    'content' => $item->content,
                    'intent' => (string) data_get($item->metadata, 'intent', ''),
                    'source' => (string) data_get($item->metadata, 'source', ''),
                    'address_by_name' => data_get($item->metadata, 'address_by_name'),
                    'requested_quantity' => data_get($item->metadata, 'requested_quantity'),
                    'catalog_search_query' => (string) data_get($item->metadata, 'catalog_search_query', ''),
                    'product_suggestions' => array_values(array_filter((array) data_get($item->metadata, 'product_suggestions', []))),
                    'has_product_suggestions' => !empty((array) data_get($item->metadata, 'product_suggestions', [])),
                ])
                ->all();

            $latestTurn = end($recentChatTurns);
            if (is_array($latestTurn)
                && strtolower((string) ($latestTurn['role'] ?? '')) === 'user'
                && ChatIntentSignals::normalizeQuestion((string) ($latestTurn['content'] ?? ''))
                    === ChatIntentSignals::normalizeQuestion($question)) {
                array_pop($recentChatTurns);
            }
        }

        // The resolved query already contains any intentional refinement. Feeding all earlier
        // nouns back into ranking made new topics inherit stale brands and device types.
        $historyPreferences    = [];
        $isProductContextFollowUp = ChatIntentSignals::isProductContextFollowUp($question, $recentChatTurns);
        $isAccountQuestion = !$isProductContextFollowUp && (
            ChatIntentSignals::isQuoteIntentQuery($question)
            || ChatIntentSignals::isInvoiceIntentQuery($question)
            || ChatIntentSignals::isOrderIntentQuery($question)
        );
        $isGeneralConversation = ChatIntentSignals::isGeneralConversationQuery($question)
            && !ChatIntentSignals::isProductLookupIntent($question, $recentChatTurns);
        $productSearchPlan = null;
        if (!$isAccountQuestion && !$isGeneralConversation) {
            $productSearchPlan = $this->assistantService->planProductSearch($question, $recentChatTurns);
        }
        // The model may refine a catalog request, but it must never create product intent.
        // A deterministic gate prevents unrelated prose from becoming a search query.
        $hasLocalProductIntent = !$isAccountQuestion
            && !$isGeneralConversation
            && (ChatIntentSignals::isProductLookupIntent($question, $recentChatTurns)
                || (bool) ($productSearchPlan['is_product_request'] ?? false));
        if ($isProductContextFollowUp || !$hasLocalProductIntent) {
            $productSearchPlan = $isProductContextFollowUp ? null : $productSearchPlan;
        }
        $catalogSearchQuery = !$hasLocalProductIntent
            ? ''
            : trim((string) ($productSearchPlan['query'] ?? ''));
        if ($hasLocalProductIntent && !$isProductContextFollowUp && $catalogSearchQuery === '') {
            $catalogSearchQuery = $this->resolveConversationalCatalogSearchQuery($question, $recentChatTurns);
        }
        $catalogSearchQueries = !$hasLocalProductIntent || $isProductContextFollowUp
            ? []
            : ChatIntentSignals::resolveCatalogSearchPhrases($question, $catalogSearchQuery);
        if (!empty($catalogSearchQueries)) {
            $catalogSearchQuery = implode(', ', $catalogSearchQueries);
        }
        $excludedProductTerms = ChatIntentSignals::extractExcludedProductTerms($question);
        $budgetPriority = (bool) preg_match('/\b(budget(?: friendly)?|affordable|low cost|lower cost|economical|inexpensive|cheapest|value)\b/i', $question);
        $shouldSuggestProducts = $hasLocalProductIntent;
        // A conversational follow-up can intentionally contain no new catalog terms. Still run
        // it through product search so buildProductSearchContext() can reuse the prior cards.
        $productSearchInputs = $catalogSearchQueries;
        if ($hasLocalProductIntent && empty($productSearchInputs)) {
            $productSearchInputs = [$question];
            $shouldSuggestProducts = true;
        }

        $productSuggestions = collect($productSearchInputs)
            ->flatMap(function (string $searchQuery) use ($question, $historyPreferences, $catalogSearchQueries, $recentChatTurns, $productSearchPlan, $excludedProductTerms, $budgetPriority) {
                // Each independent clause gets its own constraints; otherwise "monitors and
                // printers" would incorrectly require one product to be both categories.
                // Chat history is required for follow-ups such as "which one do you recommend?"
                // so the search can reuse the exact products shown in the preceding answer.
                $searchContext = $this->buildProductSearchContext($searchQuery, $recentChatTurns);
                $requestContext = $this->buildProductSearchContext($question, $recentChatTurns);
                foreach (['max_budget', 'budget_priority', 'required_brand', 'required_specs'] as $sharedConstraint) {
                    if (($requestContext[$sharedConstraint] ?? null) !== null) {
                        $searchContext[$sharedConstraint] = $requestContext[$sharedConstraint];
                    }
                }
                if (!empty((array) ($productSearchPlan['constraints'] ?? []))) {
                    $plannedContext = $this->buildProductSearchContext(
                        implode(' ', (array) $productSearchPlan['constraints']),
                        $recentChatTurns
                    );
                    foreach (['max_budget', 'budget_priority', 'required_brand', 'required_specs'] as $plannedConstraint) {
                        if (($plannedContext[$plannedConstraint] ?? null) !== null) {
                            $searchContext[$plannedConstraint] = $plannedContext[$plannedConstraint];
                        }
                    }
                }
                $plannedProductType = trim((string) ($productSearchPlan['product_type'] ?? ''));
                if ($plannedProductType !== ''
                    && count($catalogSearchQueries) === 1
                    && empty($searchContext['device_type'])
                ) {
                    $searchContext['device_type'] = strtolower($plannedProductType);
                    $searchContext['required_category'] = strtolower($plannedProductType);
                }
                $searchContext['excluded_terms'] = $excludedProductTerms;
                $searchContext['budget_priority'] = $budgetPriority || (bool) ($searchContext['budget_priority'] ?? false);
                $perQueryLimit = count($catalogSearchQueries) > 1
                    ? max(2, (int) ceil(6 / count($catalogSearchQueries)))
                    : 6;

                return $this->searchProductsForAssistant($searchQuery, $historyPreferences, $perQueryLimit, $searchContext);
            })
            ->unique(static fn (array $item) => (string) ($item['product_id'] ?? ''))
            ->take(6)
            ->values()
            ->all();

        return [
            'customer' => [
                'name' => (string) ($user->name ?? ''),
                'email' => (string) ($user->email ?? ''),
            ],
            'summary' => [
                'open_invoice_count' => collect($invoiceSummaries)
                    ->filter(static fn (array $invoice) => (float) ($invoice['remaining_amount'] ?? 0) > 0.01)
                    ->count(),
                'open_invoice_total' => round((float) $openInvoiceTotal, 2),
                'completed_paid_quote_count' => count($completedPaidQuotes),
            ],
            'recent_invoices' => $invoiceSummaries,
            'recent_orders' => $recentOrders->map(function (Order $order) {
                $items = collect(is_array($order->items) ? $order->items : [])
                    ->map(function ($item) {
                        if (!is_array($item)) {
                            return null;
                        }

                        $name = trim((string) ($item['product_name'] ?? $item['name'] ?? $item['description'] ?? ''));
                        if ($name === '') {
                            return null;
                        }

                        $quantity = max(1, (int) ($item['quantity'] ?? $item['qty'] ?? 1));
                        $unitPrice = (float) ($item['unit_price'] ?? $item['unitPrice'] ?? $item['price'] ?? $item['customer_price'] ?? 0);
                        $lineTotal = (float) ($item['line_total'] ?? $item['lineTotal'] ?? 0);
                        if ($unitPrice <= 0 && $lineTotal > 0) {
                            $unitPrice = $lineTotal / $quantity;
                        }

                        return [
                            'name' => $name,
                            'quantity' => $quantity,
                            'unit_price' => round($unitPrice, 2),
                            'line_total' => round($lineTotal > 0 ? $lineTotal : $unitPrice * $quantity, 2),
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all();

                return [
                    'order_number' => $order->order_number,
                    'quote_id' => $order->quote_id,
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'total_amount' => (float) $order->total_amount,
                    'items' => $items,
                    'tracking_info' => $order->tracking_info,
                    'created_at' => optional($order->created_at)?->toIso8601String(),
                ];
            })->all(),
            'completed_paid_quotes' => $completedPaidQuotes,
            'product_suggestions' => $productSuggestions,
            'product_intent' => $shouldSuggestProducts,
            'catalog_search_query' => $catalogSearchQuery,
            'catalog_search_queries' => $catalogSearchQueries,
            'product_search_plan' => $productSearchPlan,
            'history_preferences' => $historyPreferences,
            'recent_chat_turns' => $recentChatTurns,
            'focused_invoice' => $focusedInvoice ? (function () use ($focusedInvoice) {
                $rawItems = is_array($focusedInvoice->items) ? $focusedInvoice->items : [];
                $itemLines = collect($rawItems)->map(function ($it) {
                    if (!is_array($it)) return null;
                    $name = (string) ($it['product_name'] ?? $it['name'] ?? $it['description'] ?? '');
                    $qty  = (int) ($it['quantity'] ?? $it['qty'] ?? 1);
                    $unit = (float) ($it['unit_price'] ?? $it['price'] ?? 0);
                    if ($name === '') return null;
                    $priceStr = $unit > 0 ? ' x $' . number_format($unit, 2) : '';
                    return "{$name} (qty: {$qty}{$priceStr})";
                })->filter()->values()->all();
                return [
                    'invoice_number' => $focusedInvoice->invoice_number,
                    'status' => $focusedInvoice->status,
                    'order_number' => $focusedInvoice->order_number,
                    'total_amount' => (float) $focusedInvoice->total_amount,
                    'paid_amount' => (float) $focusedInvoice->paid_amount,
                    'remaining_amount' => max(0, (float) $focusedInvoice->total_amount - (float) $focusedInvoice->paid_amount),
                    'due_at' => optional($focusedInvoice->due_at)?->toDateString(),
                    'items' => $itemLines,
                ];
            })() : null,
        ];
    }

    private function buildAssistantActions(string $question, array $context): array
    {
        $actions = [];
        $questionLower = strtolower($question);
        $focusedInvoice = $context['focused_invoice'] ?? null;
        $isProductIntent = (bool) ($context['product_intent'] ?? false);

        if ($isProductIntent) {
            $actions[] = [
                'label' => 'Open product search',
                'link' => '/products?q=' . urlencode(trim((string) ($context['catalog_search_query'] ?? $question))),
            ];
            $actions[] = [
                'label' => 'Browse products',
                'link' => '/products',
            ];
        }

        if ($focusedInvoice && !empty($focusedInvoice['invoice_number'])) {
            $invoiceNumber = (string) $focusedInvoice['invoice_number'];

            $actions[] = [
                'label' => 'View invoice',
                'link' => '/invoices?invoiceNumber=' . urlencode($invoiceNumber),
            ];

            $actions[] = [
                'label' => 'Download invoice PDF',
                'link' => '/api/v1/invoices/' . urlencode($invoiceNumber) . '/pdf',
            ];

            $remaining = (float) ($focusedInvoice['remaining_amount'] ?? 0);
            if ($remaining > 0.01) {
                $actions[] = [
                    'label' => 'Pay this invoice',
                    'link' => '/payment?mode=invoice&invoiceNumber=' . urlencode($invoiceNumber) . '&from=' . urlencode('/messages'),
                ];
            }
        }

        if (Str::contains($questionLower, ['payment', 'pay', 'invoice'])) {
            $actions[] = [
                'label' => 'Open payments',
                'link' => '/payment',
            ];
            $actions[] = [
                'label' => 'See all invoices',
                'link' => '/invoices',
            ];
        }

        if (Str::contains($questionLower, ['quote', 'requote', 'reorder', 'same quote'])) {
            $actions[] = [
                'label' => 'Open quotes',
                'link' => '/quotes',
            ];
            $actions[] = [
                'label' => 'Browse products',
                'link' => '/products',
            ];
        }

        if (Str::contains($questionLower, ['order', 'track', 'shipping'])) {
            $actions[] = [
                'label' => 'Open orders',
                'link' => '/orders',
            ];
        }

        $topProduct = collect($context['product_suggestions'] ?? [])->first();
        if (is_array($topProduct) && !empty($topProduct['product_id'])) {
            $actions[] = [
                'label' => 'View top product',
                'link' => '/products/' . urlencode((string) $topProduct['product_id']),
            ];
        }

        $deduped = collect($actions)
            ->filter(static fn (array $action) => !empty($action['label']) && !empty($action['link']))
            ->unique(static fn (array $action) => $action['label'] . '|' . $action['link'])
            ->values()
            ->all();

        return $deduped;
    }

    private function shouldIncludeAssistantActions(string $question, string $intent, array $context, array $productSuggestions = []): bool
    {
        if ($intent === 'product_search' || !empty($productSuggestions)) {
            return true;
        }

        if (ChatIntentSignals::isDueAmountQuestion($question)) {
            return false;
        }

        $normalized = ChatIntentSignals::normalizeQuestion($question);
        $hasExplicitActionRequest = (bool) preg_match('/\b(open|view|show|go to|take me|navigate|browse|download|pay|track|manage|list|see all)\b/u', $normalized);
        if ($hasExplicitActionRequest) {
            return true;
        }

        $focusedInvoice = $context['focused_invoice'] ?? null;
        if ($focusedInvoice && ChatIntentSignals::isInvoiceIntentQuery($question)) {
            return true;
        }

        return false;
    }

    private function resolveSmartIntent(string $question, array $context, array $chatHistory): ?string
    {
        $q = strtolower(trim($question));
        if ($q === '') {
            return null;
        }

        $recentChatTurns = (array) ($context['recent_chat_turns'] ?? $chatHistory);
        $intent = ChatIntentSignals::classifyAssistantIntent($question, $recentChatTurns);
        if ($intent !== 'general_support') {
            return $intent;
        }

        $accountIntentCount = collect([
            ChatIntentSignals::isQuoteIntentQuery($question),
            ChatIntentSignals::isOrderIntentQuery($question),
            ChatIntentSignals::isInvoiceIntentQuery($question),
        ])->filter()->count();

        if (ChatIntentSignals::isGeneralConversationQuery($question) || ChatIntentSignals::isSmallTalkQuery($question)) {
            return 'general_support';
        }

        // Explicit mixed account questions should stay broad (support summary)
        // rather than being collapsed to the first detected follow-up topic.
        if ($accountIntentCount > 1) {
            return 'general_support';
        }

        $followUpTopic = $this->inferFollowUpTopic($q, $recentChatTurns);
        if ($followUpTopic !== null) {
            return match ($followUpTopic) {
                'quote' => 'quote_management',
                'order' => 'order_status',
                'invoice' => 'invoice_payment',
                default => null,
            };
        }

        return 'general_support';
    }

    private function isGeneralConversationQuery(string $questionLower): bool
    {
        return ChatIntentSignals::isGeneralConversationQuery($questionLower);
    }

    private function isQuoteIntentQuery(string $questionLower): bool
    {
        return ChatIntentSignals::isQuoteIntentQuery($questionLower);
    }

    private function isOrderIntentQuery(string $questionLower): bool
    {
        return ChatIntentSignals::isOrderIntentQuery($questionLower);
    }

    private function isInvoiceIntentQuery(string $questionLower): bool
    {
        return ChatIntentSignals::isInvoiceIntentQuery($questionLower);
    }

    private function isProductLookupIntent(string $question, array $recentChatTurns = []): bool
    {
        return ChatIntentSignals::isProductLookupIntent($question, $recentChatTurns);
    }

    private function buildFallbackReply(string $question, array $context): string
    {
        $customerName = trim((string) ($context['customer']['name'] ?? ''));
        $firstName = $customerName !== '' ? explode(' ', $customerName)[0] : '';
        $nameSuffix = $firstName !== '' ? ", {$firstName}" : '';

        $focusedInvoice = $context['focused_invoice'] ?? null;
        $orders = (array) ($context['recent_orders'] ?? []);
        $quotes = (array) ($context['completed_paid_quotes'] ?? []);
        $invoices = (array) ($context['recent_invoices'] ?? []);
        $openCount = (int) ($context['summary']['open_invoice_count'] ?? 0);
        $openTotal = $this->formatAssistantMoney((float) ($context['summary']['open_invoice_total'] ?? 0));
        $completedPaidQuoteCount = (int) ($context['summary']['completed_paid_quote_count'] ?? 0);
        $isProductIntent = (bool) ($context['product_intent'] ?? false);
        $questionLower = strtolower(trim($question));
        $recentChatTurns = (array) ($context['recent_chat_turns'] ?? []);
        $followUpTopic = $this->inferFollowUpTopic($questionLower, $recentChatTurns);
        $wantsRankedItem = (bool) preg_match('/\b(most recent|latest|newest|last|first|earliest|oldest)\b/', $questionLower);
        $preferEarliest = (bool) preg_match('/\b(first|earliest|oldest)\b/', $questionLower);
        $accountIntentCount = collect([
            ChatIntentSignals::isQuoteIntentQuery($question),
            ChatIntentSignals::isOrderIntentQuery($question),
            ChatIntentSignals::isInvoiceIntentQuery($question),
        ])->filter()->count();

        if (ChatIntentSignals::isDueAmountQuestion($question) || (ChatIntentSignals::isInvoiceIntentQuery($question) && $accountIntentCount > 1)) {
            if ($openCount === 0) {
                return 'You currently have no outstanding balance due. If you want, I can still summarize your latest orders and quotes.';
            }

            return "Your total outstanding balance due is {$openTotal} across {$openCount} open invoice(s). If you want, I can also break this down per invoice and relate each to its order/quote.";
        }

        if ($accountIntentCount > 1) {
            $orderCount = count($orders);
            $quoteCount = count($quotes);
            $latestOrder = $orders[0]['order_number'] ?? null;
            $latestOrderStatus = $orders[0]['status'] ?? null;
            $latestOrderLine = $latestOrder
                ? " Latest order: **{$latestOrder}**" . ($latestOrderStatus ? ' (' . ucfirst((string) $latestOrderStatus) . ').' : '.')
                : '';

            $balanceLine = $openCount > 0
                ? " Outstanding balance: {$openTotal} across {$openCount} open invoice(s)."
                : ' No outstanding balance due right now.';

            return "You currently have {$quoteCount} quote(s) and {$orderCount} order(s).{$latestOrderLine}{$balanceLine}";
        }

        if ($wantsRankedItem && $followUpTopic === 'quote') {
            $quote = $this->pickRankedContextItem($quotes, $preferEarliest);
            if ($quote !== null && !empty($quote['quote_id'])) {
                $quoteAmount = !empty($quote['total_amount']) ? ' for ' . $this->formatAssistantMoney((float) $quote['total_amount']) : '';
                $quoteDate = !empty($quote['created_at']) ? ' from ' . substr((string) $quote['created_at'], 0, 10) : '';
                $quoteOrder = !empty($quote['order_number']) ? " linked to order {$quote['order_number']}" : '';
                $quoteStatus = !empty($quote['status']) ? ' Status: ' . ucfirst((string) $quote['status']) . '.' : '';
                $position = $preferEarliest ? 'first' : 'most recent';

                return "Your {$position} quote is **{$quote['quote_id']}**{$quoteAmount}{$quoteDate}{$quoteOrder}{$quoteStatus}";
            }
        }

        if ($wantsRankedItem && $followUpTopic === 'order') {
            $order = $this->pickRankedContextItem($orders, $preferEarliest);
            if ($order !== null && !empty($order['order_number'])) {
                $orderAmount = !empty($order['total_amount']) ? ' for ' . $this->formatAssistantMoney((float) $order['total_amount']) : '';
                $orderDate = !empty($order['created_at']) ? ' from ' . substr((string) $order['created_at'], 0, 10) : '';
                $orderStatus = !empty($order['status']) ? ' Status: ' . ucfirst((string) $order['status']) . '.' : '';
                $position = $preferEarliest ? 'first' : 'most recent';

                return "Your {$position} order is **{$order['order_number']}**{$orderAmount}{$orderDate}{$orderStatus}";
            }
        }

        if ($wantsRankedItem && $followUpTopic === 'invoice') {
            $invoice = $this->pickRankedContextItem($invoices, $preferEarliest);
            if ($invoice !== null && !empty($invoice['invoice_number'])) {
                $invoiceAmount = !empty($invoice['total_amount']) ? ' for ' . $this->formatAssistantMoney((float) $invoice['total_amount']) : '';
                $invoiceDate = !empty($invoice['due_at']) ? ' due ' . substr((string) $invoice['due_at'], 0, 10) : '';
                $remainingAmount = $this->formatAssistantMoney((float) ($invoice['remaining_amount'] ?? 0));
                $position = $preferEarliest ? 'first' : 'most recent';

                return "Your {$position} invoice is **{$invoice['invoice_number']}**{$invoiceAmount}{$invoiceDate}. The remaining balance is {$remainingAmount}.";
            }
        }

        if ($focusedInvoice && !empty($focusedInvoice['invoice_number'])) {
            $remaining = $this->formatAssistantMoney((float) ($focusedInvoice['remaining_amount'] ?? 0));
            $status = strtolower((string) ($focusedInvoice['status'] ?? 'open'));
            return "I found invoice {$focusedInvoice['invoice_number']} (status: {$status}). The remaining balance is {$remaining}. You can view it, download the PDF, or make a payment using the actions below.";
        }

        if (Str::contains($questionLower, ['invoice', 'payment', 'pay'])) {
            if ($openCount === 0) {
                return "You do not have any outstanding invoices right now. If you would like, I can still help you review past invoices or set up a new order.";
            }
            return "You currently have {$openCount} open invoice(s) totaling {$openTotal}. I can help you view details, download PDFs, or make payments. Tell me which invoice you would like to start with.";
        }

        $productSuggestions = (array) ($context['product_suggestions'] ?? []);
        if (!empty($productSuggestions)) {
            $count = count($productSuggestions);
            $top = $productSuggestions[0];
            $price = $this->formatAssistantMoney((float) ($top['price'] ?? 0));
            $name = (string) ($top['name'] ?? 'a top product');
            return "I found {$count} product(s) that match your search. The top suggestion is **{$name}** at {$price}. Check the product cards below for details, and I can help you request a quote if you would like.";
        }

        if ($isProductIntent) {
            return "I searched the catalog but did not find a strong match for that phrase. Try a brand name like \"Dell\" or \"Cisco\", a model number, or a category like \"laptop\" or \"switch\".";
        }

        if (Str::contains($questionLower, ['quote', 'same quote', 'reorder', 'requote'])) {
            if ($completedPaidQuoteCount > 0) {
                return "You have {$completedPaidQuoteCount} approved and paid quote(s) ready to reorder. I can help you duplicate one or build a new quote from scratch.";
            }
            return "I do not see any completed quotes yet, but I can help you browse products and build a new quote. What are you looking for?";
        }

        if (Str::contains($questionLower, ['order', 'track', 'shipping', 'delivery'])) {
            return "I can pull up your recent orders and tracking info. If you have a specific order number, share it and I will look it up.";
        }

        $greetings = ['hi', 'hello', 'hey', 'yo', 'good morning', 'good afternoon', 'good evening', 'howdy', 'sup', 'whats up'];
        if (in_array($questionLower, $greetings, true) || Str::startsWith($questionLower, ['hi ', 'hello ', 'hey '])) {
            $nameGreet = $firstName !== '' ? ", {$firstName}" : '';
            return "Hey{$nameGreet}. I'm Mela AI, your Armely assistant. I can help with invoices, payments, orders, quotes, and product recommendations.";
        }

        if (Str::contains($questionLower, ['thank', 'thanks', 'thx', 'appreciate'])) {
            return "You're welcome{$nameSuffix}. If you need anything else, just send it over.";
        }

        return "I can help with invoices, payments, quotes, order tracking, and product recommendations. Ask me about a specific invoice, quote, order, or product and I'll jump in.";
    }

    private function inferFollowUpTopic(string $question, array $recentChatTurns = []): ?string
    {
        $topic = $this->detectAccountTopicFromText($question);
        if ($topic !== null) {
            return $topic;
        }

        if (!$this->isContextualFollowUpQuery($question)) {
            return null;
        }

        foreach (array_reverse($recentChatTurns) as $turn) {
            $intent = strtolower(trim((string) ($turn['intent'] ?? '')));
            $intentTopic = match ($intent) {
                'quote_management' => 'quote',
                'order_status' => 'order',
                'invoice_payment' => 'invoice',
                default => null,
            };
            if ($intentTopic !== null) {
                return $intentTopic;
            }

            $text = strtolower(trim((string) ($turn['content'] ?? '')));
            if ($text === '') {
                continue;
            }

            $topic = $this->detectAccountTopicFromText($text);
            if ($topic !== null) {
                return $topic;
            }
        }

        return null;
    }

    private function isContextualFollowUpQuery(string $question): bool
    {
        $q = ChatIntentSignals::normalizeQuestion($question);

        return $q !== '' && (bool) preg_match(
            '/\b(it|that|this|these|those|them|one|ones|same|previous|earlier|former|latter|what about|how about|and the|also|instead|cheaper|more expensive|oldest|newest|latest|first|last|next|details|more|price|cost|how much|product name)\b/u',
            $q
        );
    }

    private function detectAccountTopicFromText(string $text): ?string
    {
        $text = strtolower(trim($text));
        if ($text === '') {
            return null;
        }

        if (Str::contains($text, ['invoice', 'invoices', 'payment', 'payments', 'pay', 'billing', 'balance'])) {
            return 'invoice';
        }

        if (Str::contains($text, ['quote', 'quotes', 'requote', 'reorder', 'same quote'])) {
            return 'quote';
        }

        if (Str::contains($text, ['order', 'orders', 'shipping', 'tracking', 'delivery', 'track'])) {
            return 'order';
        }

        return null;
    }

    private function pickRankedContextItem(array $items, bool $preferEarliest = false): ?array
    {
        $items = array_values(array_filter($items, static fn ($item) => is_array($item)));
        if (empty($items)) {
            return null;
        }

        return $preferEarliest ? $items[array_key_last($items)] : $items[0];
    }

    private function resolveNamePreference(string $question, array $history): bool
    {
        $enabled = false;
        foreach ([...$history, ['role' => 'user', 'content' => $question]] as $turn) {
            if (($turn['role'] ?? '') === 'assistant') {
                $enabled = (bool) ($turn['address_by_name'] ?? $enabled);
                continue;
            }
            $text = strtolower((string) ($turn['content'] ?? ''));
            if (preg_match('/\b(?:address|call|use|using)\b.*\b(?:my name|me by.*name)\b/', $text)) {
                $enabled = !preg_match('/\b(?:stop|never|don.t|do not)\b/', $text);
            }
        }
        return $enabled;
    }

    private function personalizeAssistantReply(string $reply, array $context): string
    {
        $name = trim((string) ($context['customer']['name'] ?? ''));
        if (empty($context['address_by_name']) || $name === '' || $reply === '') {
            return $reply;
        }
        $firstName = explode(' ', $name)[0];
        return preg_match('/\b' . preg_quote($firstName, '/') . '\b/iu', $reply)
            ? $reply : "{$name}, {$reply}";
    }

    private function resolveRequestedQuantity(string $question, array $history): int
    {
        foreach ([['role' => 'user', 'content' => $question], ...array_reverse($history)] as $turn) {
            if (in_array($turn['intent'] ?? '', ['quote_management', 'order_status', 'invoice_payment'], true)) {
                break;
            }
            if (isset($turn['requested_quantity'])) {
                return (int) $turn['requested_quantity'];
            }
            if (($turn['role'] ?? '') === 'user' && preg_match('/\b(?:add|put|place|need|want|quantity)\s+(\d+)\b/i', (string) ($turn['content'] ?? ''), $match)) {
                return (int) $match[1];
            }
        }
        return 1;
    }

    private function resolveProductCartOperation(string $question, array $context): ?array
    {
        $q = ChatIntentSignals::normalizeQuestion($question);
        $cart = preg_match('/\b(?:add|put|place)\b.*\b(?:cart|basket)\b/u', $q);
        $quote = preg_match('/\b(?:create|make|prepare|generate|request)\b.*\bquote\b/u', $q);
        if ((!$cart && !$quote) || preg_match('/\b(?:not|never|don.t|how|explain)\b/u', $q)) {
            return null;
        }
        $products = array_values((array) ($context['product_suggestions'] ?? []));
        $quantity = $this->resolveRequestedQuantity($question, $context['recent_chat_turns'] ?? []);
        if ($quantity < 1 || $quantity > 10000) {
            return ['items' => [], 'reply' => 'Please specify a quantity between 1 and 10,000.'];
        }
        if (count($products) !== 1) {
            return ['items' => [], 'reply' => $products === []
                ? 'I could not find an available product to add. Tell me the model or SKU you want.'
                : "Which product should I use for the {$quantity} units? Please specify its model or SKU; I have not changed your cart."];
        }
        $product = $products[0];
        return [
            'type' => $quote ? 'prepare_quote' : 'add_to_cart',
            'items' => [[
                'productId' => (string) $product['product_id'],
                'productName' => (string) $product['name'],
                'mfgPartNo' => (string) ($product['sku'] ?? ''),
                'vendorId' => (string) ($product['vendor'] ?? ''),
                'productPrice' => [['rsPrice' => (float) ($product['price'] ?? 0)]],
                'images' => !empty($product['image_url']) ? [$product['image_url']] : [],
                'quantity' => $quantity,
            ]],
            'reply' => $quote
                ? "Your quote selection is **{$quantity} × {$product['name']}**. Review the cart and confirm your shipping address to submit the quote."
                : "Your cart selection is **{$quantity} × {$product['name']}**. Use **Review cart** to check it.",
        ];
    }

    private function handleLocalProductDiscoveryReply(string $question, array $context): ?array
    {
        $isProductIntent = (bool) ($context['product_intent'] ?? false);
        if (!$isProductIntent) {
            return null;
        }

        $productSuggestions = (array) ($context['product_suggestions'] ?? []);
        $actions = $this->buildAssistantActions($question, $context);
        $customerName = trim((string) ($context['customer']['name'] ?? ''));
        $firstName = $customerName !== '' ? explode(' ', $customerName)[0] : '';
        $greet = $firstName !== '' ? "{$firstName}, " : '';
        $questionLower = ChatIntentSignals::normalizeQuestion($question);

        $operation = $this->resolveProductCartOperation($question, $context);
        if ($operation !== null) {
            return [
                'reply' => $operation['reply'],
                'actions' => $operation['items'] !== [] ? [[
                    'label' => $operation['type'] === 'prepare_quote' ? 'Review and submit quote' : 'Review cart',
                    'link' => $operation['type'] === 'prepare_quote' ? '/cart?assistant_quote=1' : '/cart',
                ]] : [],
                'product_suggestions' => $productSuggestions,
                'source' => 'local_product_cart',
                'cart_operation' => $operation['items'] !== [] ? $operation : null,
            ];
        }

        if (!empty($productSuggestions) && ChatIntentSignals::isProductContextFollowUp(
            $question,
            (array) ($context['recent_chat_turns'] ?? [])
        )) {
            if (preg_match('/\b(?:which one|which product|what would you recommend|which\b.*\brecommend|recommend one|pick one|choose one|go with|trust your recommendation|use your recommendation)\b/u', $questionLower) === 1) {
                $selectedProduct = collect($productSuggestions)
                    ->sortByDesc(static function (array $product) use ($questionLower): int {
                        $haystack = strtolower(trim(
                            (string) ($product['name'] ?? '') . ' ' .
                            (string) ($product['description'] ?? '') . ' ' .
                            (string) ($product['why'] ?? '')
                        ));
                        $score = 0;

                        if (preg_match('/\b(?:running cost|cost per page|economical|high[- ]yield|low cost)\b/u', $questionLower) === 1) {
                            foreach (['cost per page', 'economical', 'high-yield', 'high yield', 'low running cost', 'low cost'] as $signal) {
                                if (str_contains($haystack, $signal)) {
                                    $score += 5;
                                }
                            }
                        }

                        return $score;
                    })
                    ->first();
                $productSuggestions = $selectedProduct ? [$selectedProduct] : [];
                $selectedName = (string) ($selectedProduct['name'] ?? 'the top catalog match');
                $selectedDescription = trim((string) ($selectedProduct['description'] ?? ''));
                $reply = "My recommendation is **{$selectedName}**.";
                $reply .= $selectedDescription !== ''
                    ? ' Based on the catalog: ' . rtrim($selectedDescription, '.') . '.'
                    : ' It is the strongest catalog match among the products shown.';
                $selectionContext = $context;
                $selectionContext['product_suggestions'] = $productSuggestions;
                $actions = $this->buildAssistantActions($question, $selectionContext);
            } elseif (preg_match('/\b(?:image|images|picture|pictures|photo|photos)\b/u', $questionLower) === 1) {
                $reply = 'Here are the product cards with every catalog image currently available. Products without an image still include their details link.';
            } elseif (preg_match('/\b(?:link|links|url|urls)\b/u', $questionLower) === 1) {
                $reply = 'Here are the products again. Use **View details** on each card to open its product page.';
            } elseif (preg_match('/\b(?:description|descriptions|price|prices)\b/u', $questionLower) === 1) {
                $reply = 'Here are the catalog descriptions and current prices for those products. Each card also links to the full product details.';
            } elseif (preg_match('/\b(?:spec|specs|specification|specifications|feature|features|detail|details)\b/u', $questionLower) === 1) {
                $reply = 'Here are the selected products with their catalog specifications and features. Use **View details** for the complete product record.';
            } elseif (preg_match('/\b(?:add|generate|create|prepare|make)\b.*\bquote\b|\bquote\b.*\b(?:it|that|this|one|item|product)\b/u', $questionLower) === 1) {
                $reply = 'I kept the selected products below. Review them, then use **Request quote** on the products you want before confirming the quote.';
                $actions = collect($actions)
                    ->reject(static fn (array $action) => in_array($action['label'] ?? '', ['Open quotes', 'Browse products'], true))
                    ->values()
                    ->all();
            } else {
                $reply = 'Here are the current product options. Tell me which product you want and what you would like to do with it.';
            }

            return [
                'reply' => $reply,
                'actions' => $actions,
                'product_suggestions' => $productSuggestions,
                'source' => isset($selectedProduct)
                    ? 'local_product_recommendation_follow_up'
                    : 'local_product_context_follow_up',
            ];
        }

        $naturalReply = $this->assistantService->generateProductNarration(
            $question,
            $productSuggestions,
            $context,
            (array) ($context['recent_chat_turns'] ?? [])
        );

        if ($naturalReply !== null) {
            return [
                'reply' => $naturalReply,
                'actions' => $actions,
                'product_suggestions' => $productSuggestions,
                'source' => 'product_narration_agent',
            ];
        }

        if (!empty($productSuggestions)) {
            $count = count($productSuggestions);
            $top = $productSuggestions[0];
            $topName = (string) ($top['name'] ?? 'a matching product');
            $topPrice = isset($top['price']) ? $this->formatAssistantMoney((float) $top['price']) : null;
            $topVendor = trim((string) ($top['vendor'] ?? ''));

            $isRecommendationFollowUp = Str::contains(strtolower($question), [
                'which one', 'which is best', 'recommend one', 'do you recommend',
                'your recommendation', 'pick one', 'pick the best', 'choose for me',
            ]);

            if ($isRecommendationFollowUp) {
                $reply = "{$greet}my recommendation is **{$topName}**";
                if ($topPrice && $topPrice !== '$0.00') {
                    $reply .= " at {$topPrice}";
                }
                if ($topVendor !== '') {
                    $reply .= " from {$topVendor}";
                }
                $reason = trim((string) ($top['why'] ?? $top['description'] ?? ''));
                $reply .= $reason !== ''
                    ? '. ' . rtrim($reason, '.') . '.'
                    : '. It is the strongest match among the products shown.';

                return [
                    'reply' => $reply,
                    'actions' => $actions,
                    'product_suggestions' => $productSuggestions,
                    'source' => 'local_product_recommendation_follow_up',
                ];
            }

            $questionLower = strtolower($question);
            $catalogQuery = trim((string) ($context['catalog_search_query'] ?? 'products'));
            $isLowestPriceRequest = (bool) preg_match('/\b(cheapest|lowest price|least expensive|budget(?: friendly)?|affordable|inexpensive|low cost)\b/i', $questionLower);

            if ($isLowestPriceRequest) {
                $subject = Str::plural(trim((string) preg_replace(
                    '/\b(cheapest|lowest price|least expensive|budget(?: friendly)?|affordable|inexpensive|low cost)\b/i',
                    '',
                    $catalogQuery
                )) ?: 'product');
                $reply = "Here are the lowest-priced **{$subject}** I found in the current catalog. ";
                $reply .= "The most affordable match is **{$topName}**";
            } else {
                $reply = $count === 1
                    ? "I found one catalog match for **{$catalogQuery}**: **{$topName}**"
                    : "Here are {$count} catalog matches for **{$catalogQuery}**. The closest match is **{$topName}**";
            }

            if ($topPrice && $topPrice !== '$0.00') {
                $reply .= " at {$topPrice}";
                if ($topVendor !== '') {
                    $reply .= " from {$topVendor}";
                }
                $reply .= '.';
            } elseif (!$isLowestPriceRequest) {
                if ($topVendor !== '') {
                    $reply .= " from {$topVendor}";
                }
                $reply .= '.';
            }

            if ($isLowestPriceRequest && $count > 1) {
                $reply .= ' The remaining cards continue from lower to higher price.';
            }

            return [
                'reply' => $reply,
                'actions' => $actions,
                'product_suggestions' => $productSuggestions,
                'source' => 'local_product_search_match',
            ];
        }

        $understoodQuery = trim((string) ($context['catalog_search_query'] ?? $question));

        return [
            'reply' => "{$greet}I understood your search as **{$understoodQuery}**, but I couldn't find a currently available, priced match. You can broaden the description, add a brand, or give me a model/SKU and I'll search again.",
            'actions' => $actions,
            'product_suggestions' => [],
            'source' => 'local_product_search_no_match',
        ];
    }

    private function handleCatalogQueryAudit(string $question, array $context): ?array
    {
        if (!ChatIntentSignals::isCatalogQueryAudit($question)) {
            return null;
        }

        $query = trim((string) ($context['catalog_search_query'] ?? ''));
        if ($query === '') {
            return [
                'reply' => 'I do not have a previous catalog search query in this conversation yet.',
                'actions' => [['label' => 'Browse catalog', 'link' => '/products']],
            ];
        }

        return [
            'reply' => 'I searched the product database using: **' . $query . '**.',
            'actions' => [['label' => 'Open this search', 'link' => '/products?q=' . urlencode($query)]],
        ];
    }

    private function resolveCatalogSearchQuery(string $question, array $recentChatTurns): string
    {
        if (!ChatIntentSignals::isCatalogQueryAudit($question)) {
            return ChatIntentSignals::extractCatalogSearchPhrase($question);
        }

        foreach (array_reverse($recentChatTurns) as $turn) {
            if (strtolower((string) ($turn['role'] ?? '')) !== 'user') {
                continue;
            }

            $content = trim((string) ($turn['content'] ?? ''));
            if ($content === '' || ChatIntentSignals::isCatalogQueryAudit($content)) {
                continue;
            }

            if (ChatIntentSignals::isProductLookupIntent($content)) {
                return ChatIntentSignals::extractCatalogSearchPhrase($content);
            }
        }

        return '';
    }

    /**
     * Keep context for a terse refinement ("Sony?") without leaking an old product type into
     * an explicit new request ("now do phones"). No category or brand dictionary is required.
     */
    private function resolveConversationalCatalogSearchQuery(string $question, array $recentChatTurns): string
    {
        $current = $this->resolveCatalogSearchQuery($question, $recentChatTurns);
        $currentKeywords = ChatIntentSignals::extractProductSearchKeywords($current);
        $normalizedQuestion = ChatIntentSignals::normalizeQuestion($question);
        $isExplicitNewSearch = (bool) preg_match(
            '/\b(?:i need|i want|find|search|looking for|now do|switch to)\b/u',
            $normalizedQuestion
        );

        if ($current === '' || $isExplicitNewSearch || count($currentKeywords) !== 1) {
            return $current;
        }

        $skippedCurrentTurn = false;
        $categoryTerms = [
            'laptop', 'notebook', 'desktop', 'monitor', 'printer', 'server', 'switch',
            'router', 'camera', 'projector', 'tablet', 'phone', 'headset', 'dock',
        ];
        foreach (array_reverse($recentChatTurns) as $turn) {
            if (strtolower((string) ($turn['role'] ?? '')) !== 'user') {
                continue;
            }

            $content = trim((string) ($turn['content'] ?? ''));
            if (!$skippedCurrentTurn && ChatIntentSignals::normalizeQuestion($content) === $normalizedQuestion) {
                $skippedCurrentTurn = true;
                continue;
            }

            $previous = ChatIntentSignals::extractCatalogSearchPhrase($content);
            $previousKeywords = ChatIntentSignals::extractProductSearchKeywords($previous);
            if ($previous === '' || empty($previousKeywords)) {
                continue;
            }

            $previousCategory = collect($previousKeywords)
                ->first(static fn (string $keyword) => in_array($keyword, $categoryTerms, true));
            if ($previousCategory !== null) {
                return trim($current . ' ' . $previousCategory);
            }

            return trim($current . ' ' . implode(' ', $previousKeywords));
        }

        return $current;
    }

    private function extractInvoiceNumber(string $text): ?string
    {
        if (preg_match('/\bINV-[A-Z0-9-]+\b/i', $text, $matches)) {
            return strtoupper($matches[0]);
        }

        return null;
    }

    private function getAssistantCurrencyConfig(): array
    {
        if (!Schema::hasTable('app_settings')) {
            return ['code' => 'USD', 'rate' => 1.0, 'symbol' => '$'];
        }

        $code = strtoupper((string) AppSetting::getValue('pricing.currency_code', 'USD'));
        if ($code === '') {
            $code = 'USD';
        }

        $rate = max(0.0001, AppSetting::getNumber('pricing.currency_rate', 1.0));

        $symbol = match ($code) {
            'EUR' => 'EUR ',
            'GBP' => 'GBP ',
            'KES' => 'KES ',
            'USD' => '$',
            default => $code . ' ',
        };

        return [
            'code' => $code,
            'rate' => $rate,
            'symbol' => $symbol,
        ];
    }

    private function formatAssistantMoney(float $amount, int $decimals = 2): string
    {
        $currency = $this->getAssistantCurrencyConfig();
        $converted = $amount * (float) ($currency['rate'] ?? 1.0);

        return (string) ($currency['symbol'] ?? '$') . number_format($converted, $decimals);
    }

    private function searchProductsForAssistant(string $question, array $historyPreferences = [], int $limit = 6, array $searchContext = []): array
    {
        $rawKeywords = $this->extractProductSearchKeywords($question);
        $deviceType = strtolower((string) ($searchContext['device_type'] ?? ''));
        $maxBudget = isset($searchContext['max_budget']) ? (float) $searchContext['max_budget'] : null;
        $budgetPriority = (bool) ($searchContext['budget_priority'] ?? false);
        $requiredBrand = strtolower((string) ($searchContext['required_brand'] ?? ''));
        $requiredCategory = strtolower((string) ($searchContext['required_category'] ?? ''));
        $excludedTerms = array_values(array_filter(array_map('strtolower', (array) ($searchContext['excluded_terms'] ?? []))));
        $transactionalFollowUp = (bool) ($searchContext['transactional_follow_up'] ?? false);
        $recentSuggestedProducts = (array) ($searchContext['recent_suggested_products'] ?? []);

        // Check transactional follow-up using raw question keywords (before deviceType from history is
        // appended) so that "which one do you suggest?" or "add them to cart" correctly re-uses the
        // products already shown rather than running a fresh search with the inherited device type.
        if ($transactionalFollowUp && !empty($recentSuggestedProducts)) {
            return collect($recentSuggestedProducts)
                ->map(function (array $candidate) {
                    return [
                        'product_id' => (string) ($candidate['product_id'] ?? ''),
                        'name' => (string) ($candidate['name'] ?? ''),
                        'sku' => (string) ($candidate['sku'] ?? ''),
                        'vendor' => (string) ($candidate['vendor'] ?? ''),
                        'price' => (float) ($candidate['price'] ?? 0),
                        'description' => Str::limit((string) ($candidate['description'] ?? ''), 180),
                        'image_url' => $candidate['image_url'] ?? null,
                        'why' => 'From your previously suggested products for this conversation.',
                        'actions' => [
                            [
                                'label' => 'View details',
                                'link' => '/products/' . urlencode((string) ($candidate['product_id'] ?? '')),
                            ],
                            [
                                'label' => 'Find similar',
                                'link' => '/products?q=' . urlencode((string) ($candidate['name'] ?? '')),
                            ],
                            [
                                'label' => 'Request quote',
                                'link' => '/cart',
                            ],
                        ],
                    ];
                })
                ->filter(static fn (array $item) => !empty($item['product_id']) && !empty($item['name']))
                ->reject(fn (array $item) => $this->isAccessoryLikeProduct($item))
                ->unique(static fn (array $item) => (string) $item['product_id'])
                ->take($limit)
                ->values()
                ->all();
        }

        // Only the current resolved catalog query controls retrieval. Conversation preferences
        // may influence ranking, but must never broaden the database WHERE clause.
        $keywords = $rawKeywords;

        if ($deviceType !== '' && !in_array($deviceType, $keywords, true)) {
            $keywords[] = $deviceType;
        }

        $preferenceKeywords = array_values(array_filter(array_map('strtolower', $historyPreferences)));

        if (empty($keywords)) {
            return [];
        }

        $searchQueries = $this->buildAssistantSearchQueries($question, $keywords);
        $catalogPhrase = strtolower(ChatIntentSignals::extractCatalogSearchPhrase($question));

        $products = Product::query()
            ->where(function ($availability) {
                $availability->where('is_available', true)
                    ->orWhereNull('is_available');
            })
            ->where(function ($stock) {
                $stock->where('quantity', '>', 0)
                    ->orWhereNull('quantity');
            })
            ->where(function ($active) {
                $active->where('is_discontinued', false)
                    ->orWhereNull('is_discontinued');
            })
            ->where(function ($priced) {
                $priced->where('sale_price', '>', 0)
                    ->orWhere('base_price', '>', 0);
            })
            ->where(function ($base) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $like = '%' . $keyword . '%';
                    $base->orWhere('product_name', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhere('vendor_id', 'like', $like)
                        ->orWhere('mfg_part_no', 'like', $like)
                        ->orWhere('tdsynnex_sku_no', 'like', $like)
                        ->orWhere('manufacturer', 'like', $like)
                        ->orWhere('category_segment', 'like', $like);
                }
            })
            ->when($catalogPhrase !== '', function ($query) use ($catalogPhrase) {
                $query->orderByRaw(
                    'CASE WHEN LOWER(product_name) = ? THEN 0 WHEN LOWER(product_name) LIKE ? THEN 1 ELSE 2 END',
                    [$catalogPhrase, '%' . $catalogPhrase . '%']
                );
            })
            ->limit(120)
            ->get([
                'tdsynnex_product_id',
                'tdsynnex_sku_no',
                'vendor_id',
                'product_name',
                'description',
                'base_price',
                'retail_price',
                'sale_price',
                'is_on_sale',
                'offer_source',
                'images',
                'is_discontinued',
                'manufacturer',
                'category_segment',
                'specifications',
            ]);

        $candidates = $products->map(fn (Product $product) => $this->assistantCatalogCandidate($product))->values();

        // Assistant results are intentionally database-only. This prevents remote or demo data
        // from being represented as products currently present in the storefront catalog.
        $allowRemoteCatalogLookup = false;

        if ($allowRemoteCatalogLookup && $candidates->count() < max(3, $limit)) {
            try {
                foreach ($searchQueries as $searchQuery) {
                    $remote = $this->tdsynnexService->searchPriceAvailabilityCatalog($searchQuery, 120);
                    foreach ($remote as $item) {
                        if (!is_array($item)) {
                            continue;
                        }

                        $productId = (string) ($item['productId'] ?? $item['sku'] ?? '');
                        if ($productId === '') {
                            continue;
                        }

                        if ($candidates->contains(fn (array $row) => (string) ($row['product_id'] ?? '') === $productId)) {
                            continue;
                        }

                        $price = (float) data_get($item, 'productPrice.0.rsPrice', 0);
                        $images = $item['productImages'] ?? $item['images'] ?? [];

                        $candidates->push([
                            'source' => 'tdsynnex',
                            'product_id' => $productId,
                            'name' => (string) ($item['productName'] ?? ''),
                            'sku' => (string) ($item['sku'] ?? $item['mfgPartNo'] ?? ''),
                            'vendor' => (string) ($item['vendorName'] ?? $item['vendorId'] ?? 'TD SYNNEX'),
                            'price' => $price,
                            'description' => (string) ($item['description'] ?? ''),
                            'image_url' => $this->extractProductImageUrl($images),
                            'is_discontinued' => (bool) ($item['discontinueProduct'] ?? false),
                        ]);
                    }

                    if ($candidates->count() >= max(8, $limit * 2)) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // Keep assistant responsive even if catalog lookup fails.
            }
        }

        return $candidates
            ->map(function (array $candidate) use ($keywords, $preferenceKeywords, $searchContext, $deviceType, $maxBudget, $requiredBrand, $requiredCategory) {
                $name = strtolower((string) ($candidate['name'] ?? ''));
                $description = strtolower((string) ($candidate['description'] ?? ''));
                $category = strtolower((string) ($candidate['category'] ?? ''));
                $vendor = strtolower((string) ($candidate['vendor'] ?? ''));
                $sku = strtolower((string) ($candidate['sku'] ?? ''));
                $isAccessory = $this->isAccessoryLikeProduct($candidate);
                $isDeviceMatch = $this->matchesRequestedDevice($candidate, $deviceType);
                $requiredSpecs = (array) ($searchContext['required_specs'] ?? []);
                $matchedSpecs = $this->matchRequiredProductSpecs($candidate, $requiredSpecs);

                $score = 0;
                $matched = [];

                foreach ($keywords as $keyword) {
                    if ($keyword === '') {
                        continue;
                    }

                    if ($this->containsCatalogTerm($name, $keyword)) {
                        $score += 5;
                        $matched[] = $keyword;
                    }

                    if ($this->containsCatalogTerm($vendor, $keyword)) {
                        $score += 4;
                        $matched[] = $keyword;
                    }

                    if ($this->containsCatalogTerm($description, $keyword)) {
                        $score += 2;
                        $matched[] = $keyword;
                    }

                    if ($this->containsCatalogTerm($category, $keyword)) {
                        $score += 4;
                        $matched[] = $keyword;
                    }

                    if ($this->containsCatalogTerm($sku, $keyword)) {
                        $score += 2;
                        $matched[] = $keyword;
                    }
                }

                $historyMatches = [];
                foreach ($preferenceKeywords as $pref) {
                    if ($pref === '') {
                        continue;
                    }

                    if (str_contains($name, $pref) || str_contains($vendor, $pref) || str_contains($description, $pref)) {
                        $score += 3;
                        $historyMatches[] = $pref;
                    }
                }

                if (!(bool) ($candidate['is_discontinued'] ?? false)) {
                    $score += 2;
                }

                if ($deviceType !== '') {
                    if ($isDeviceMatch) {
                        $score += 6;
                    } else {
                        $score -= 10;
                    }
                }

                if ($requiredBrand !== '') {
                    $brandMatched = str_contains($name, $requiredBrand)
                        || str_contains($vendor, $requiredBrand)
                        || str_contains($description, $requiredBrand);

                    if ($brandMatched) {
                        $score += 8;
                    } else {
                        $score -= 18;
                    }
                }

                if ($requiredCategory !== '') {
                    $categoryMatched = $this->matchesRequestedCategory($candidate, $requiredCategory);
                    if ($categoryMatched) {
                        $score += 7;
                    } else {
                        $score -= 16;
                    }
                }

                if ($isAccessory && !$this->isRequestedAccessoryType($deviceType)) {
                    $score -= ($deviceType !== '') ? 12 : 5;
                }

                $score += count($matchedSpecs) * 5;

                $price = (float) ($candidate['price'] ?? 0);
                if ($price > 0 && $price < 1200) {
                    $score += 1;
                }

                if ($maxBudget !== null && $maxBudget > 0) {
                    if ($price > 0 && $price <= $maxBudget) {
                        $score += 5;
                    } elseif ($price > $maxBudget) {
                        $score -= 12;
                    }
                }

                $matched = array_values(array_unique(array_filter($matched)));
                $historyMatches = array_values(array_unique(array_filter($historyMatches)));

                $whyText = 'Selected based on catalog relevance to your search.';
                if (!empty($matched)) {
                    $whyText = 'Matches your search for: ' . implode(', ', $matched) . '.';
                }
                if (!empty($historyMatches)) {
                    $whyText .= ' Also aligns with your recent interest in ' . implode(', ', $historyMatches) . '.';
                }

                if ($maxBudget !== null && $maxBudget > 0 && $price > 0) {
                    if ($price <= $maxBudget) {
                        $whyText .= ' ✓ Within your ' . $this->formatAssistantMoney($maxBudget, 0) . ' budget.';
                    } else {
                        $whyText .= ' ⚠ Above your ' . $this->formatAssistantMoney($maxBudget, 0) . ' budget.';
                    }
                }

                if ($isDeviceMatch && $deviceType !== '') {
                    $whyText .= ' Confirmed ' . $deviceType . ' match.';
                }

                if (!empty($matchedSpecs)) {
                    $whyText .= ' Verified: ' . implode(', ', $matchedSpecs) . '.';
                }

                return [
                    'score' => $score,
                    'matched_keyword_count' => count($matched),
                    'product_id' => (string) ($candidate['product_id'] ?? ''),
                    'name' => (string) ($candidate['name'] ?? ''),
                    'sku' => (string) ($candidate['sku'] ?? ''),
                    'vendor' => (string) ($candidate['vendor'] ?? ''),
                    'price' => $price,
                    'description' => Str::limit((string) ($candidate['description'] ?? ''), 180),
                    'image_url' => $candidate['image_url'] ?? null,
                    'is_accessory' => $isAccessory,
                    'device_match' => $isDeviceMatch,
                    'specs_match' => count($matchedSpecs) === count($requiredSpecs),
                    'why' => $whyText,
                    'actions' => [
                        [
                            'label' => 'View details',
                            'link' => '/products/' . urlencode((string) ($candidate['product_id'] ?? '')),
                        ],
                        [
                            'label' => 'Find similar',
                            'link' => '/products?q=' . urlencode((string) ($candidate['name'] ?? '')),
                        ],
                        [
                            'label' => 'Request quote',
                            'link' => '/cart',
                        ],
                    ],
                ];
            })
            ->filter(function (array $item) use ($keywords) {
                if (empty($item['product_id']) || empty($item['name']) || (float) ($item['price'] ?? 0) <= 0) {
                    return false;
                }

                // Descriptive/use-case words improve ranking; they are not all mandatory. The
                // requested device/category and brand are enforced separately below.
                $requiredMatches = 1;

                return (int) ($item['matched_keyword_count'] ?? 0) >= $requiredMatches;
            })
            ->filter(function (array $item) use ($deviceType, $maxBudget) {
                if ($deviceType !== '' && !($item['device_match'] ?? false)) {
                    return false;
                }

                if ($deviceType !== ''
                    && ($item['is_accessory'] ?? false)
                    && !$this->isRequestedAccessoryType($deviceType)
                ) {
                    return false;
                }

                if ($deviceType !== '' && $this->isConflictingDeviceProduct($item, $deviceType)) {
                    return false;
                }

                $price = (float) ($item['price'] ?? 0);
                if ($maxBudget !== null && $maxBudget > 0 && $price > $maxBudget) {
                    return false;
                }

                if (!($item['specs_match'] ?? true)) {
                    return false;
                }

                return true;
            })
            ->filter(function (array $item) use ($requiredBrand, $requiredCategory) {
                if ($requiredBrand !== '') {
                    $haystack = strtolower(
                        (string) ($item['name'] ?? '') . ' ' .
                        (string) ($item['vendor'] ?? '') . ' ' .
                        (string) ($item['description'] ?? '')
                    );

                    if (!str_contains($haystack, $requiredBrand)) {
                        return false;
                    }
                }

                if ($requiredCategory !== '') {
                    if (!$this->matchesRequestedCategory($item, $requiredCategory)) {
                        return false;
                    }
                }

                return true;
            })
            ->reject(function (array $item) use ($excludedTerms) {
                if (empty($excludedTerms)) {
                    return false;
                }

                $haystack = strtolower(
                    (string) ($item['name'] ?? '') . ' ' .
                    (string) ($item['description'] ?? '')
                );

                return collect($excludedTerms)->contains(
                    fn (string $term) => $this->containsCatalogTerm($haystack, $term)
                );
            })
            ->sort(function (array $a, array $b) use ($budgetPriority) {
                if ($budgetPriority) {
                    $priceComparison = ((float) ($a['price'] ?? INF)) <=> ((float) ($b['price'] ?? INF));
                    if ($priceComparison !== 0) {
                        return $priceComparison;
                    }
                }

                $scoreComparison = ((float) ($b['score'] ?? 0)) <=> ((float) ($a['score'] ?? 0));
                if ($scoreComparison !== 0) {
                    return $scoreComparison;
                }

                // Equally relevant: show the one the customer can actually see.
                return (empty($a['image_url']) ? 1 : 0) <=> (empty($b['image_url']) ? 1 : 0);
            })
            ->values()
            ->take($limit)
            ->map(function (array $item) {
                unset($item['score']);
                unset($item['matched_keyword_count']);
                unset($item['is_accessory']);
                unset($item['device_match']);
                unset($item['specs_match']);
                return $item;
            })
            ->all();
    }

    private function assistantCatalogCandidate(Product $product): array
    {
        return [
            'source' => 'db',
            'product_id' => (string) ($product->tdsynnex_product_id ?: $product->tdsynnex_sku_no),
            'name' => (string) ($product->product_name ?? ''),
            'sku' => (string) ($product->tdsynnex_sku_no ?? ''),
            'vendor' => (string) ($product->manufacturer ?: $product->vendor_id ?: 'TD SYNNEX'),
            'price' => OfferPricing::sellPrice($product),
            'description' => (string) ($product->description ?? ''),
            'category' => (string) ($product->category_segment ?? ''),
            'specifications' => (array) ($product->specifications ?? []),
            'image_url' => $this->extractProductImageUrl($product->images, $product),
            'is_discontinued' => (bool) $product->is_discontinued,
        ];
    }

    private function discoverProductsForAssistant(string $query, array $context, int $limit): array
    {
        if (($context['source'] ?? 'saved_catalog') === 'supplier' && empty($context['_product_ids'])) {
            return $this->discoverSupplierProductsForAssistant($query, $context, $limit);
        }
        $queries = array_values(array_unique([$query, ...(array) ($context['alternate_queries'] ?? [])]));
        $priceSql = "CASE WHEN is_on_sale = 1 AND offer_source IN ('manual', 'verified_tdsynnex_special', 'tdsynnex_price_drop') AND sale_price > 0 THEN sale_price ELSE base_price END";
        $base = Product::query()
            ->where(fn ($builder) => $builder->where('is_available', true)->orWhereNull('is_available'))
            ->where(fn ($builder) => $builder->where('quantity', '>', 0)->orWhereNull('quantity'))
            ->where(fn ($builder) => $builder->where('is_discontinued', false)->orWhereNull('is_discontinued'))
            ->whereRaw('(' . $priceSql . ') > 0')
            ->when(isset($context['max_budget']), fn ($builder) => $builder->whereRaw('(' . $priceSql . ') <= CAST(? AS DECIMAL(20, 8))', [(float) $context['max_budget']]))
            ->where(function ($alternatives) use ($queries, $context) {
                if (!empty($context['_product_ids'])) {
                    $alternatives->whereIn('tdsynnex_product_id', $context['_product_ids'])
                        ->orWhere(fn ($fallback) => $fallback
                            ->where(fn ($missing) => $missing->whereNull('tdsynnex_product_id')->orWhere('tdsynnex_product_id', ''))
                            ->whereIn('tdsynnex_sku_no', $context['_product_ids']));
                    return;
                }
                foreach ($queries as $phrase) {
                    $terms = preg_split('/\s+/u', trim($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $alternatives->orWhere(function ($allTerms) use ($terms) {
                        foreach ($terms as $term) {
                            $allTerms->where(function ($fields) use ($term) {
                                foreach (['product_name', 'description', 'manufacturer', 'vendor_id', 'category_segment', 'mfg_part_no', 'tdsynnex_sku_no', 'tdsynnex_product_id'] as $field) {
                                    $fields->orWhere($field, 'like', '%' . $term . '%');
                                }
                            });
                        }
                    });
                }
            });

        $brand = trim((string) ($context['required_brand'] ?? ''));
        if ($brand !== '') {
            $base->where(fn ($builder) => $builder
                ->where('manufacturer', 'like', '%' . $brand . '%')
                ->orWhere('vendor_id', 'like', '%' . $brand . '%')
                ->orWhere('product_name', 'like', '%' . $brand . '%'));
        }

        $matchingCount = (clone $base)->count();
        $category = trim((string) ($context['required_category'] ?? ''));
        if ($category !== '') {
            // Supplier taxonomy is a ranking hint, not a literal category requirement.
            $base->orderByRaw('CASE WHEN LOWER(category_segment) = ? THEN 0 WHEN LOWER(category_segment) LIKE ? THEN 1 ELSE 2 END', [
                mb_strtolower($category), '%' . mb_strtolower($category) . '%',
            ]);
        }
        $base->orderByRaw('CASE WHEN LOWER(product_name) = ? THEN 0 WHEN LOWER(product_name) LIKE ? THEN 1 ELSE 2 END', [
            mb_strtolower($query), '%' . mb_strtolower($query) . '%',
        ]);
        if (!empty($context['budget_priority'])) {
            $base->orderByRaw('(' . $priceSql . ') ASC');
        }

        $offset = (int) ($context['offset'] ?? 0);
        $page = $base->orderBy('id')->offset($offset)->limit($limit)->get();
        $accessoryHints = 0;
        $rejectedRequirements = 0;
        $products = [];
        foreach ($page as $product) {
            $candidate = $this->assistantCatalogCandidate($product);
            $isAccessory = $this->isAccessoryLikeProduct($candidate)
                || str_contains(mb_strtolower($candidate['category']), 'accessor');
            if ($isAccessory) {
                $accessoryHints++;
            }
            $requirements = (array) ($context['required_specs'] ?? []);
            $excluded = (array) ($context['excluded_terms'] ?? []);
            $text = mb_strtolower($candidate['name'] . ' ' . $candidate['description']);
            if (count($this->matchRequiredProductSpecs($candidate, $requirements)) !== count($requirements)
                || collect($excluded)->contains(fn ($term) => $this->containsCatalogTerm($text, $term))
            ) {
                $rejectedRequirements++;
                continue;
            }
            $candidate['is_accessory_hint'] = $isAccessory;
            $products[] = $candidate;
        }

        return [
            'products' => $products,
            'matching_count_before_relevance_checks' => $matchingCount,
            'examined_count' => $page->count(),
            'accessory_hint_count' => $accessoryHints,
            'rejected_requirement_count' => $rejectedRequirements,
            'has_more' => $matchingCount > $offset + $page->count(),
            'next_offset' => $matchingCount > $offset + $page->count() ? $offset + $page->count() : null,
        ];
    }

    private function discoverSupplierProductsForAssistant(string $query, array $context, int $limit): array
    {
        $offset = (int) ($context['offset'] ?? 0);
        try {
            $result = $this->tdsynnexService->discoverInStockPage(
                $query, $limit, intdiv($offset, $limit) + 1, null, $context['max_budget'] ?? null, 2
            );
            $ids = [];
            foreach ($result['products'] as $product) {
                $saved = $this->tdsynnexService->saveDiscoveredProduct($product, $query);
                $ids[] = (string) ($saved->tdsynnex_product_id ?: $saved->tdsynnex_sku_no);
            }
        } catch (TDSynnexApiException|ConnectionException|RequestException|QueryException|\InvalidArgumentException $error) {
            Log::warning('Mela supplier catalogue lookup unavailable', ['exception' => $error::class]);

            return ['ok' => false, 'source' => 'supplier', 'error' => 'Supplier price/availability lookup is unavailable. This is not a no-stock result. Explain the limitation without inventing models, specifications or prices.'];
        }

        $page = $ids === [] ? [
            'products' => [], 'accessory_hint_count' => 0, 'rejected_requirement_count' => 0,
        ] : $this->discoverProductsForAssistant($query, array_replace($context, [
            'source' => 'saved_catalog', '_product_ids' => $ids, 'offset' => 0,
        ]), $limit);
        $incomplete = (bool) $result['total_is_estimate'];
        $hasMore = (bool) $result['has_more'] || $incomplete;
        $nextOffset = count($result['products']) < $limit && $incomplete ? $offset : $offset + $limit;

        return array_replace($page, [
            'matching_count_before_relevance_checks' => (int) $result['total'],
            'search_incomplete' => $incomplete,
            'has_more' => $hasMore,
            'next_offset' => $hasMore ? $nextOffset : null,
        ]);
    }

    private function extractProductSearchKeywords(string $question): array
    {
        return ChatIntentSignals::extractProductSearchKeywords($question);
    }

    private function buildAssistantSearchQueries(string $question, array $keywords): array
    {
        $raw = strtolower(trim($question));
        $cleaned = preg_replace('/\b(search|find|look\s*for|show|me|please|for\s*me)\b/i', ' ', $raw) ?? $raw;
        $cleaned = preg_replace('/\s+/', ' ', trim((string) $cleaned)) ?? '';

        $queries = [];

        $keywordPhrase = trim(implode(' ', array_slice(array_values(array_filter($keywords)), 0, 8)));
        if ($keywordPhrase !== '') {
            $queries[] = $keywordPhrase;
        }

        if ($cleaned !== '') {
            $queries[] = $cleaned;
        }

        if ($raw !== '') {
            $queries[] = $raw;
        }

        if (!empty($keywords)) {
            $firstKeyword = trim((string) ($keywords[0] ?? ''));
            if ($firstKeyword !== '') {
                $queries[] = $firstKeyword;
            }
        }

        return array_values(array_unique(array_filter($queries, static fn ($q) => is_string($q) && trim($q) !== '')));
    }

    private function extractPreferenceKeywordsFromHistory(array $recentChatTurns): array
    {
        $userTexts = collect($recentChatTurns)
            ->filter(static fn (array $turn) => strtolower((string) ($turn['role'] ?? '')) === 'user')
            ->pluck('content')
            ->map(static fn ($text) => strtolower((string) $text));

        if ($userTexts->isEmpty()) {
            return [];
        }

        $stopWords = [
            'need', 'purchase', 'buy', 'best', 'give', 'me', 'sample', 'list', 'for', 'the',
            'and', 'or', 'with', 'show', 'please', 'can', 'you', 'want', 'from', 'that', 'this',
            'have', 'all', 'more', 'details', 'about', 'find', 'search', 'suggestion', 'suggestions',
            'suggest', 'suggested', 'recommended', 'recommend', 'available', 'current',
            'product', 'products', 'item', 'items', 'invoice', 'invoices', 'payment', 'payments',
            'quote', 'quotes', 'order', 'orders', 'one', 'two', 'three', 'hi', 'hello', 'hey', 'to', 'today',
            // question words and common verbs that should never be product search terms
            'which', 'what', 'where', 'when', 'why', 'how', 'who', 'whose',
            'is', 'are', 'was', 'were', 'has', 'had', 'do', 'does', 'did', 'will', 'would', 'could', 'should',
            'be', 'been', 'being', 'get', 'got', 'go', 'going', 'see', 'check', 'tell', 'know', 'show',
            'tied', 'linked', 'associated', 'related', 'connect', 'connected', 'belongs', 'belong',
            'also', 'then', 'there', 'here', 'now', 'just', 'only', 'very', 'too', 'so', 'but', 'if',
        ];

        $priorityTerms = [
            'laptop', 'notebook', 'monitor', 'printer', 'printers', 'server', 'desktop',
            'workstation', 'gaming', 'business', 'network', 'networking', 'switch',
            'router', 'firewall', 'wireless'
        ];

        $tokens = $userTexts
            ->flatMap(function ($text) {
                return preg_split('/[^a-z0-9]+/i', (string) $text) ?: [];
            })
            ->map(static fn ($token) => trim((string) $token))
            ->filter(static fn ($token) => strlen($token) >= 3)
            ->filter(static fn ($token) => !in_array($token, $stopWords, true));

        $freq = [];
        foreach ($tokens as $token) {
            $freq[$token] = ($freq[$token] ?? 0) + 1;
        }

        arsort($freq);

        $selected = [];
        foreach ($freq as $token => $count) {
            if ($count >= 2 || in_array($token, $priorityTerms, true)) {
                $selected[] = $token;
            }
            if (count($selected) >= 6) {
                break;
            }
        }

        return $selected;
    }

    private function buildProductSearchContext(string $question, array $recentChatTurns = []): array
    {
        // A fresh search is governed only by the current resolved query. History is consulted
        // only when the turn has no search nouns of its own (recommend/pick/add follow-ups).
        $hasCurrentSearchTerms = !empty(ChatIntentSignals::extractProductSearchKeywords($question));
        $texts = [];
        if (!$hasCurrentSearchTerms) {
            $texts = collect($recentChatTurns)
                ->filter(static fn (array $turn) => strtolower((string) ($turn['role'] ?? '')) === 'user')
                ->pluck('content')
                ->map(static fn ($text) => (string) $text)
                ->all();
        }
        $texts[] = $question;
        $joined = strtolower(implode(' ', array_filter($texts)));
        $budgetPriority = (bool) preg_match('/\b(budget(?: friendly)?|affordable|low cost|lower cost|economical|inexpensive|cheapest|value)\b/i', $joined);

        $deviceType = null;
        if (preg_match('/\b(?:laptops?|lptops?|notebooks?)\b/i', $joined) === 1) {
            $deviceType = 'laptop';
        } elseif (str_contains($joined, 'desktop') || str_contains($joined, 'workstation')) {
            $deviceType = 'desktop';
        } elseif (str_contains($joined, 'monitor') || str_contains($joined, 'display')) {
            $deviceType = 'monitor';
        } elseif (str_contains($joined, 'printer') || str_contains($joined, 'laserjet')) {
            $deviceType = 'printer';
        } elseif (str_contains($joined, 'server')) {
            $deviceType = 'server';
        } elseif (str_contains($joined, 'switch') && !str_contains($joined, 'nintendo')) {
            $deviceType = 'switch';
        } elseif (str_contains($joined, 'router') || str_contains($joined, 'gateway')) {
            $deviceType = 'router';
        } elseif (str_contains($joined, 'access point') || str_contains($joined, 'wireless ap')) {
            $deviceType = 'access point';
        } elseif (str_contains($joined, 'dock') || str_contains($joined, 'docking station')) {
            $deviceType = 'dock';
        } elseif (str_contains($joined, 'headset')) {
            $deviceType = 'headset';
        } elseif (str_contains($joined, 'camera') || str_contains($joined, 'webcam')) {
            $deviceType = 'camera';
        } elseif (str_contains($joined, 'tablet') || str_contains($joined, 'ipad')) {
            $deviceType = 'tablet';
        } elseif (str_contains($joined, 'phone') || str_contains($joined, 'handset')) {
            $deviceType = 'phone';
        } elseif (str_contains($joined, 'scanner') || str_contains($joined, 'barcode reader')) {
            $deviceType = 'scanner';
        } elseif (str_contains($joined, 'projector')) {
            $deviceType = 'projector';
        }

        $maxBudget = null;
        $patterns = [
            '/(?:under|below|less than|not more than|up to|within)\s*\$?\s*(\d{2,6})/i',
            '/\$\s*(\d{2,6})/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $joined, $matches) && !empty($matches[1])) {
                $values = array_map('floatval', $matches[1]);
                $values = array_values(array_filter($values, static fn (float $v) => $v >= 50));
                if (!empty($values)) {
                    $maxBudget = min($values);
                    break;
                }
            }
        }

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $question, $matches) && !empty($matches[1])) {
                $values = array_map('floatval', $matches[1]);
                $values = array_values(array_filter($values, static fn (float $value) => $value >= 50));
                if (!empty($values)) {
                    $maxBudget = min($values);
                    break;
                }
            }
        }

        $requiredSpecs = [];
        if (preg_match('/\b(\d{1,4})\s*(gb|tb)\s+(?:of\s+)?(?:ram|memory)\b/i', $joined, $memoryMatch) === 1) {
            $amount = strtolower($memoryMatch[1] . ' ' . $memoryMatch[2]);
            $requiredSpecs[] = [
                'label' => strtoupper($amount) . ' RAM',
                'terms' => [$amount . ' ram', str_replace(' ', '', $amount) . ' ram', $amount],
            ];
        }

        if (preg_match('/\b(?:usb\s*-?\s*c|type\s*-?\s*c)\b/i', $joined) === 1) {
            $requiredSpecs[] = [
                'label' => 'USB-C',
                'terms' => ['usb-c', 'usb c', 'type-c', 'type c'],
            ];
        }

        if ($deviceType === 'printer' && preg_match('/\bcolou?r\b/i', $joined) === 1) {
            $requiredSpecs[] = [
                'label' => 'Color printing',
                'terms' => ['color', 'colour'],
            ];
        }

        if ($deviceType === 'printer' && preg_match('/\blaser\b/i', $joined) === 1) {
            $requiredSpecs[] = [
                'label' => 'Laser printing',
                'terms' => ['laser'],
            ];
        }

        if (preg_match('/\b(one|two|three|four|five|\d+)\s*[- ]?\s*year\s+warranty\b/i', $joined, $warrantyMatch) === 1) {
            $numberWords = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5];
            $rawYears = strtolower((string) $warrantyMatch[1]);
            $years = (int) ($numberWords[$rawYears] ?? $rawYears);
            $requiredSpecs[] = [
                'label' => $years . '-year warranty',
                'terms' => [
                    $years . '-year warranty',
                    $years . ' year warranty',
                    $rawYears . '-year warranty',
                    $rawYears . ' year warranty',
                ],
            ];
        }

        $requiredBrand = null;
        $knownBrands = [
            'dell', 'hp', 'hewlett-packard', 'lenovo', 'cisco', 'meraki', 'microsoft', 'apple',
            'samsung', 'epson', 'brother', 'canon', 'asus', 'acer', 'logitech', 'jabra',
            'netgear', 'ubiquiti', 'fortinet', 'aruba', 'juniper', 'sophos', 'intel',
            'amd', 'nvidia', 'toshiba', 'xerox', 'ricoh', 'lexmark', 'benq', 'lg',
            'panasonic', 'viewsonic', 'poly', 'plantronics', 'dynabook', 'msi',
        ];
        foreach ($knownBrands as $brand) {
            if (str_contains($joined, $brand)) {
                $requiredBrand = $brand;
                break;
            }
        }

        $requiredCategory = null;
        foreach (['monitor', 'display', 'laptop', 'notebook', 'desktop', 'workstation', 'printer', 'server', 'switch', 'router', 'access point', 'dock', 'headset', 'firewall', 'scanner', 'projector', 'tablet', 'ups', 'storage'] as $category) {
            if (str_contains($joined, $category)) {
                $requiredCategory = $category;
                break;
            }
        }

        $questionLower = strtolower(trim($question));
        $transactionalSignals = [
            'request quote', 'proceed', 'add to cart', 'add them', 'order them', 'place order',
            'make them quote', 'make quote', 'use suggested', 'best two', 'those two', 'them',
            'which one', 'which do you', 'suggest one', 'recommend one', 'pick one', 'pick the best',
            'what do you think', 'your recommendation', 'your suggestion', 'go with', 'choose for me',
            'what would you', 'what should i', 'which is better', 'which is best', 'what\'s the best',
            'yes', 'yeah', 'yep', 'both', 'their image', 'their picture', 'description for each',
            'link to', 'links to', 'include both', 'include all', 'exclude accessories',
            'exclude discontinued', 'add the best',
        ];
        $transactionalFollowUp = ChatIntentSignals::isProductContextFollowUp($question, $recentChatTurns)
            || Str::contains($questionLower, $transactionalSignals);

        $activeSuggestionTurns = collect($recentChatTurns)
            ->filter(static fn (array $turn) => strtolower((string) ($turn['role'] ?? '')) === 'assistant')
            ->reverse()
            ->takeUntil(static fn (array $turn) => in_array(
                strtolower((string) ($turn['intent'] ?? '')),
                ['quote_management', 'order_status', 'invoice_payment'],
                true
            ));
        $lastSuggestionTurn = $activeSuggestionTurns
            ->first(static fn (array $turn) => !empty($turn['product_suggestions']));
        $aggregateQuoteSelection = preg_match(
            '/\badd\b.*(?:\b(?:both|all|products|those|these)\b|\baccess points?\b.*\bswitch(?:es)?\b|\bswitch(?:es)?\b.*\baccess points?\b).*\bquote\b/i',
            $question
        ) === 1;
        $suggestionItems = $aggregateQuoteSelection
            ? $activeSuggestionTurns->pluck('product_suggestions')->flatten(1)->all()
            : (array) ($lastSuggestionTurn['product_suggestions'] ?? []);

        $recentSuggestedProducts = collect($suggestionItems)
            ->map(function ($item) {
                if (!is_array($item)) {
                    return null;
                }

                return [
                    'product_id' => (string) ($item['product_id'] ?? ''),
                    'name' => (string) ($item['name'] ?? ''),
                    'sku' => (string) ($item['sku'] ?? ''),
                    'vendor' => (string) ($item['vendor'] ?? ''),
                    'price' => (float) ($item['price'] ?? 0),
                    'description' => (string) ($item['description'] ?? ''),
                    'image_url' => $item['image_url'] ?? null,
                ];
            })
            ->filter(static fn ($item) => is_array($item) && !empty($item['product_id']))
            ->unique(static fn (array $item) => (string) $item['product_id'])
            ->take(20)
            ->values()
            ->all();

        return [
            'device_type' => $deviceType,
            'max_budget' => $maxBudget,
            'budget_priority' => $budgetPriority,
            'required_brand' => $requiredBrand,
            'required_category' => $requiredCategory,
            'required_specs' => $requiredSpecs,
            'transactional_follow_up' => $transactionalFollowUp,
            'recent_suggested_products' => $recentSuggestedProducts,
        ];
    }

    private function matchesRequestedCategory(array $candidate, string $requiredCategory): bool
    {
        $category = strtolower(trim($requiredCategory));
        if ($category === '') {
            return true;
        }

        $haystack = strtolower(trim(
            (string) ($candidate['name'] ?? '') . ' ' .
            (string) ($candidate['description'] ?? '') . ' ' .
            (string) ($candidate['category'] ?? '') . ' ' .
            (string) ($candidate['sku'] ?? '')
        ));

        if ($haystack === '') {
            return false;
        }

        $aliases = [
            'monitor' => ['monitor', 'display', 'screen'],
            'laptop' => ['laptop', 'notebook', 'ultrabook'],
            'desktop' => ['desktop', 'workstation', 'mini pc'],
            'printer' => ['printer', 'laserjet', 'inkjet', 'multifunction', 'mfp'],
            'server' => ['server', 'rack', 'tower server'],
            'switch' => ['switch', 'ethernet switch'],
            'router' => ['router', 'gateway'],
            'access point' => ['access point', 'wireless ap', 'wifi ap'],
            'dock' => ['dock', 'docking station', 'port replicator'],
            'headset' => ['headset', 'headphones', 'earphones'],
            'firewall' => ['firewall', 'security appliance'],
            'camera' => ['camera', 'webcam', 'video bar', 'videobar'],
            'tablet' => ['tablet', 'ipad'],
            'phone' => ['phone', 'handset', 'telephone'],
            'scanner' => ['scanner', 'barcode reader', 'barcode scanner'],
            'projector' => ['projector'],
        ];

        $needles = $aliases[$category] ?? [$category];
        foreach ($needles as $needle) {
            if ($this->containsCatalogTerm($haystack, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    private function matchRequiredProductSpecs(array $candidate, array $requiredSpecs): array
    {
        if (empty($requiredSpecs)) {
            return [];
        }

        $haystack = strtolower(trim(
            (string) ($candidate['name'] ?? '') . ' ' .
            (string) ($candidate['description'] ?? '') . ' ' .
            (string) json_encode($candidate['specifications'] ?? [])
        ));

        return collect($requiredSpecs)
            ->map(static fn ($requirement) => is_string($requirement)
                ? ['label' => $requirement, 'terms' => [$requirement]]
                : $requirement)
            ->filter(function ($requirement) use ($haystack) {
                $terms = (array) ($requirement['terms'] ?? []);

                return collect($terms)->contains(
                    fn ($term) => $this->containsCatalogTerm($haystack, (string) $term)
                );
            })
            ->pluck('label')
            ->filter()
            ->values()
            ->all();
    }

    private function isAccessoryLikeProduct(array $candidate): bool
    {
        $identity = strtolower(trim(
            (string) ($candidate['name'] ?? '') . ' ' .
            (string) ($candidate['category'] ?? '') . ' ' .
            (string) ($candidate['sku'] ?? '')
        ));

        if ($identity === '') {
            return false;
        }

        $accessoryTerms = [
            'case', 'cover', 'sleeve', 'bag', 'dock', 'docking', 'adapter', 'cable', 'charger',
            'keyboard', 'mouse', 'headset', 'speaker', 'stand', 'screen protector', 'protector',
            'hub', 'backpack', 'folio', 'power bank', 'battery', 'warranty', 'service plan', 'kit',
            'mount', 'mounting', 'bracket', 'arm', 'riser', 'shelf', 'tray', 'cart', 'trolley',
            'pdu', 'power distribution', 'power strip', 'surge protector',
            'monitor clip', 'privacy screen', 'privacyview', 'screen filter', 'display filter', 'privacy filter',
            'security lock', 'laptop lock', 'notebook lock', 'wedge lock', 'cable lock',
            'low profile lock', 'holder', 'stylus', 'earbud', 'card reader', 'memory card reader',
            'connect a usb', 'usb type-a device', 'pass-through port', 'kvm', 'console', 'power cord',
            'usb connection', 'usb connectivity',
            'usb multip', 'port replicator',
        ];

        if (preg_match('/\badd\b.*\busb\b.*\bports?\b.*\b(?:laptop|notebook)\b/i', $identity)) {
            return true;
        }

        foreach ($accessoryTerms as $term) {
            if (str_contains($identity, $term)) {
                return true;
            }
        }

        $description = strtolower((string) ($candidate['description'] ?? ''));
        foreach (['connect a usb', 'usb type-a device', 'pass-through port'] as $signature) {
            if (str_contains($description, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function isRequestedAccessoryType(string $deviceType): bool
    {
        return in_array($deviceType, ['dock', 'headset'], true);
    }

    private function isConflictingDeviceProduct(array $candidate, string $deviceType): bool
    {
        $name = strtolower((string) ($candidate['name'] ?? ''));
        $conflicts = [
            'camera' => ['laptop', 'notebook', 'desktop pc', 'monitor with camera'],
            'phone' => ['headphone', 'earphone', 'microphone', 'phone-jack', 'phone jack', 'stylus'],
            'tablet' => ['tablet holder', 'tablet stand', 'tablet case', 'tablet dock', 'tablet keyboard'],
            'monitor' => ['monitor stylus', 'monitor mount', 'monitor arm', 'privacy monitor'],
        ];

        foreach ($conflicts[$deviceType] ?? [] as $conflict) {
            if (str_contains($name, $conflict)) {
                return true;
            }
        }

        return false;
    }

    private function matchesRequestedDevice(array $candidate, string $deviceType): bool
    {
        if ($deviceType === '') {
            return true;
        }

        $identity = strtolower(trim(
            (string) ($candidate['name'] ?? '') . ' ' .
            (string) ($candidate['category'] ?? '')
        ));
        $haystack = strtolower(trim($identity . ' ' . (string) ($candidate['description'] ?? '')));

        if ($identity === '') {
            return false;
        }

        if ($deviceType === 'laptop') {
            $category = strtolower((string) ($candidate['category'] ?? ''));
            $name = strtolower((string) ($candidate['name'] ?? ''));
            $realLaptopIdentity = preg_match('/\b(?:laptop|notebook|ultrabook|chromebook)\b/u', $name) === 1
                || preg_match('/\b(?:laptop|notebook)s?\b/u', $category) === 1;
            if (!$realLaptopIdentity || $this->isAccessoryLikeProduct($candidate)) {
                return false;
            }
        }

        $deviceAliases = [
            'laptop' => ['laptop', 'notebook', 'ultrabook', 'chromebook'],
            'desktop' => ['desktop', 'workstation', 'mini pc', 'all-in-one'],
            'monitor' => ['monitor', 'display', 'screen', 'lcd', 'led monitor'],
            'printer' => ['printer', 'laserjet', 'inkjet', 'multifunction', 'mfp'],
            'server' => ['server', 'rack', 'tower server', 'poweredge'],
            'switch' => ['switch', 'ethernet switch', 'managed switch'],
            'router' => ['router', 'gateway'],
            'access point' => ['access point', 'wireless ap', 'wifi ap'],
            'dock' => ['dock', 'docking station', 'port replicator'],
            'headset' => ['headset', 'headphones', 'earphones'],
            'camera' => ['camera', 'webcam', 'video bar', 'videobar'],
            'tablet' => ['tablet', 'ipad'],
            'phone' => ['phone', 'handset', 'telephone'],
            'scanner' => ['scanner', 'barcode reader', 'barcode scanner'],
            'projector' => ['projector'],
        ];

        $needles = $deviceAliases[$deviceType] ?? [$deviceType];
        foreach ($needles as $needle) {
            if ($this->containsCatalogTerm($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function containsCatalogTerm(string $haystack, string $term): bool
    {
        $term = trim(strtolower($term));
        if ($term === '') {
            return false;
        }

        return preg_match('/(?<![a-z0-9])' . preg_quote($term, '/') . '(?![a-z0-9])/i', strtolower($haystack)) === 1;
    }

    private function presentProductSuggestions(array $products): array
    {
        return array_map(static function (array $product): array {
            if (app(RemoteProductImageFetcher::class)->isKnownBroken((string) ($product['image_url'] ?? ''))) {
                $product['image_url'] = null;
            }

            return $product;
        }, $products);
    }

    private function extractProductImageUrl(mixed $images, ?Product $product = null): ?string
    {
        // A file named after the product id is the storefront's primary image, and it is
        // present even when the stored URL list is stale.
        $productId = trim((string) ($product?->tdsynnex_product_id ?? ''));
        if ($productId !== '') {
            foreach (['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'] as $extension) {
                $relative = 'images/products/' . $productId . '.' . $extension;
                if (is_file(public_path($relative))) {
                    return $this->resolveImageUrl('/' . $relative);
                }
            }
        }

        $candidates = [];

        if (is_string($images) && trim($images) !== '') {
            $candidates[] = trim($images);
        }

        if (is_array($images)) {
            foreach ($images as $image) {
                if (is_string($image) && trim($image) !== '') {
                    $candidates[] = trim($image);
                    continue;
                }

                if (is_array($image)) {
                    $candidates[] = trim((string) ($image['imageUrl'] ?? $image['imageURL'] ?? $image['imagePath'] ?? $image['image_url'] ?? $image['url'] ?? ''));
                }
            }
        }

        foreach ($candidates as $candidate) {
            $url = $this->normalizeProductImagePath($candidate);
            if (!$this->isValidImageUrl($url)) {
                continue;
            }

            // Supplier images go through the proxy so the browser never makes a cross-origin
            // image request the page CSP would block.
            if (preg_match('/^https?:\/\//i', $url) === 1) {
                if (app(RemoteProductImageFetcher::class)->isKnownBroken($url)) {
                    continue;
                }
                return '/api/v1/img-proxy?url=' . base64_encode($url);
            }

            // A stored path whose file no longer exists would hit the SPA catch-all and return
            // HTML to an <img>, showing a broken image instead of the card placeholder.
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path !== '' && is_file(public_path(ltrim($path, '/')))) {
                return $this->resolveImageUrl($url);
            }
        }

        return null;
    }

    private function normalizeProductImagePath(string $url): string
    {
        $normalized = trim($url);
        if ($normalized === '') {
            return '';
        }

        if (preg_match('/^https?:\/\//i', $normalized) === 1 || str_starts_with($normalized, '/')) {
            return $normalized;
        }

        if (str_starts_with($normalized, 'images/')) {
            return '/' . $normalized;
        }

        if (str_starts_with($normalized, 'store/images/')) {
            return '/' . $normalized;
        }

        if (str_starts_with($normalized, 'storage/')) {
            return '/' . $normalized;
        }

        return $normalized;
    }

    private function resolveImageUrl(string $url): string
    {
        if (!str_starts_with($url, '/')) {
            return $url;
        }

        $base = rtrim((string) config('app.asset_url', ''), '/');
        return $base !== '' ? $base . $url : $url;
    }

    private function isValidImageUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return (bool) preg_match('/^\/(?:store\/)?images\/.+\.(?:jpg|jpeg|png|webp|gif|avif|svg)(?:\?.*)?$/i', $url)
                || (bool) preg_match('/^\/storage\/.+\.(?:jpg|jpeg|png|webp|gif|avif|svg)(?:\?.*)?$/i', $url);
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return false;
        }

        return (bool) preg_match('/\.(?:jpg|jpeg|png|webp|gif|avif|svg)$/i', $path)
            || str_contains(strtolower($path), '/images/products/')
            || str_contains(strtolower($path), '/store/images/products/')
            || str_contains(strtolower($path), '/storage/');
    }

    private function resolveOrCreateChatSession(int $userId, mixed $chatSessionId): ChatSession
    {
        if (!empty($chatSessionId)) {
            $existing = ChatSession::where('user_id', $userId)
                ->where('id', (int) $chatSessionId)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        return ChatSession::create([
            'user_id' => $userId,
            'title' => 'New chat',
            'last_message_at' => null,
        ]);
    }

    private function syncSessionTitle(ChatSession $session, string $firstUserMessage): void
    {
        if ($session->title !== 'New chat') {
            return;
        }

        $generatedTitle = trim(Str::limit($firstUserMessage, 70, ''));
        if ($generatedTitle === '') {
            return;
        }

        $session->forceFill([
            'title' => $generatedTitle,
        ])->save();
    }

    // -------------------------------------------------------------------------
    // Admin chat methods — admins can see & reply to all escalated sessions
    // -------------------------------------------------------------------------

    public function adminGetEscalatedChats(Request $request): JsonResponse
    {
        $this->requireAdminRole($request);

        $resolved = filter_var($request->query('resolved', false), FILTER_VALIDATE_BOOLEAN);
        $limit = max(1, min(100, (int) $request->query('limit', 60)));

        $query = ChatSession::with([
            'messages' => fn ($q) => $q->latest('id')->limit(1),
            'user:id,name,email,profile_picture',
        ])
            ->where(function ($q) {
                $q->where('escalated_to_human', true)
                    ->orWhereNotNull('resolved_at')
                    ->orWhereHas('messages', function ($messageQuery) {
                        $messageQuery->where('role', 'admin');
                    });
            });

        if ($resolved) {
            // History tab: include resolved sessions and any thread where an admin has replied.
            $query->where(function ($q) {
                $q->whereNotNull('resolved_at')
                    ->orWhereHas('messages', function ($messageQuery) {
                        $messageQuery->where('role', 'admin');
                    });
            });
        } else {
            // Open tab: only currently escalated and unresolved sessions.
            $query->where(function ($q) {
                $q->whereNull('resolved_at')->orWhere('resolved_at', '');
            })->where('escalated_to_human', true);
        }

        $sessions = $query
            ->orderByRaw('COALESCE(last_message_at, updated_at, escalated_at) DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $sessions->map(function (ChatSession $session) {
                $last = $session->messages->first();
                return [
                    'id' => $session->id,
                    'title' => $session->title,
                    'user' => $session->user ? [
                        'id' => $session->user->id,
                        'name' => $session->user->name,
                        'email' => $session->user->email,
                        'profile_picture' => $session->user->profile_picture,
                        'profile_picture_url' => $session->user->profilePictureUrl(),
                    ] : null,
                    'escalated_at' => $session->escalated_at,
                    'resolved_at' => $session->resolved_at ?? null,
                    'updated_at' => $session->updated_at,
                    'last_message_preview' => $last ? Str::limit((string) $last->content, 80) : null,
                    'last_message_role' => $last?->role,
                    'last_message_at' => $session->last_message_at,
                ];
            })->values(),
        ]);
    }

    public function adminGetEscalatedCount(Request $request): JsonResponse
    {
        $this->requireAdminRole($request);

        $count = ChatSession::where('escalated_to_human', true)
            ->where(function ($q) {
                $q->whereNull('resolved_at')->orWhere('resolved_at', '');
            })
            ->count();

        return response()->json(['success' => true, 'count' => $count]);
    }

    public function adminGetChatSession(Request $request, int $chatSessionId): JsonResponse
    {
        $this->requireAdminRole($request);

        $session = ChatSession::with('user:id,name,email,profile_picture')
            ->findOrFail($chatSessionId);

        $messages = ChatMessage::where('chat_session_id', $session->id)
            ->with('user:id,name,profile_picture')
            ->orderBy('id')
            ->get()
            ->map(fn (ChatMessage $msg) => [
                'id' => $msg->id,
                'role' => $msg->role,
                'text' => $msg->content,
                'actions' => $msg->actions ?? [],
                'attachments' => $this->presentStoredAttachments($msg->attachments),
                'sender_name' => $msg->role === 'admin'
                    ? (string) data_get($msg->metadata, 'admin_name', $msg->user?->name ?? 'Support Team')
                    : null,
                'sender_avatar_url' => $msg->role === 'admin' ? $msg->user?->profilePictureUrl() : null,
                'created_at' => $msg->created_at,
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'session' => [
                    'id' => $session->id,
                    'title' => $session->title,
                    'escalated_to_human' => (bool) $session->escalated_to_human,
                    'escalated_at' => $session->escalated_at,
                    'resolved_at' => $session->resolved_at ?? null,
                    'updated_at' => $session->updated_at,
                    'user' => $session->user ? [
                        'id' => $session->user->id,
                        'name' => $session->user->name,
                        'email' => $session->user->email,
                        'profile_picture' => $session->user->profile_picture,
                        'profile_picture_url' => $session->user->profilePictureUrl(),
                    ] : null,
                ],
                'messages' => $messages,
            ],
        ]);
    }

    public function adminReplyToChat(Request $request, int $chatSessionId): JsonResponse
    {
        $this->requireAdminRole($request);

        $validated = $request->validate([
            'message' => 'required|string|max:4000',
        ]);

        $session = ChatSession::findOrFail($chatSessionId);

        $admin = $request->user();
        $messageText = trim((string) $validated['message']);

        ChatMessage::create([
            'chat_session_id' => $session->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'content' => $messageText,
            'actions' => [],
            'metadata' => [
                'source' => 'admin_reply',
                'admin_id' => $admin->id,
                'admin_name' => $admin->name,
            ],
        ]);

        $session->forceFill(['last_message_at' => now()])->save();

        // Notify the customer so they see the admin reply in their chat.
        Message::createMessage(
            (int) $session->user_id,
            'system',
            'Support replied to your chat',
            Str::limit($messageText, 120),
            'CHAT-' . $session->id,
            'normal',
            ['chat_session_id' => $session->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Reply sent',
        ]);
    }

    public function adminResolveChat(Request $request, int $chatSessionId): JsonResponse
    {
        $this->requireAdminRole($request);

        $session = ChatSession::findOrFail($chatSessionId);

        $session->forceFill([
            'resolved_at' => now(),
        ])->save();

        // Leave a system message in the thread so the customer sees it.
        ChatMessage::create([
            'chat_session_id' => $session->id,
            'user_id' => $request->user()->id,
            'role' => 'admin',
            'content' => 'This support conversation has been marked as resolved by our team. Feel free to start a new chat if you need further assistance.',
            'actions' => [],
            'metadata' => [
                'source' => 'admin_resolved',
                'admin_id' => $request->user()->id,
                'admin_name' => $request->user()->name,
            ],
        ]);

        $session->forceFill(['last_message_at' => now()])->save();

        return response()->json(['success' => true, 'message' => 'Chat resolved']);
    }

    private function requireAdminRole(Request $request): void
    {
        $user = $request->user();
        if (!$user || !in_array($user->role ?? '', ['admin', 'super_admin', 'owner', 'manager'], true)) {
            abort(403, 'Admin access required');
        }
    }

    private function notifyEscalationAdmins(
        ChatSession $session,
        User $customer,
        ?string $note = null,
        bool $reopened = false,
        string $source = 'manual_escalation'
    ): void {
        $adminRecipients = User::query()
            ->whereIn('role', ['admin', 'owner', 'manager'])
            ->where('status', 'active')
            ->get(['id']);

        foreach ($adminRecipients as $admin) {
            Message::createMessage(
                (int) $admin->id,
                'system',
                'Chat escalated to human support',
                ($reopened
                    ? 'A customer reopened and escalated Mela AI chat session #'
                    : 'A customer requested human follow-up in Mela AI chat session #') . $session->id,
                'CHAT-' . $session->id,
                'high',
                [
                    'chat_session_id' => $session->id,
                    'customer_id' => $customer->id,
                    'note' => $note,
                    'source' => $source,
                    'reopened' => $reopened,
                ]
            );
        }

        $this->notificationService->sendChatEscalationNotification(
            $session,
            $customer,
            $note,
            $reopened,
            $source
        );
    }
}

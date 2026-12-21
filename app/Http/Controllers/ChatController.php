<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Events\ChatConversationChanged;
use App\Events\ChatConversationRead;
use App\Events\ChatMessageDeleted;
use App\Events\ChatMessageSent;
use App\Events\ChatMessageUpdated;
use App\Models\ChatConversation;
use App\Models\ChatConversationParticipant;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ChatController extends Controller
{
    private const INITIAL_LIMIT = 50;

    private const PAGE_LIMIT = 40;

    public function index(Request $request): Response
    {
        $user = $request->user();
        $primaryRole = $user->getRoleNames()->first() ?? UserRole::User->value;

        $globalLatest = ChatMessage::query()
            ->whereNull('conversation_id')
            ->with('author:id,name')
            ->orderByDesc('id')
            ->first();

        $globalRoom = [
            'key' => 'global',
            'id' => null,
            'type' => 'global',
            'display_name' => 'Global Chat',
            'last_message' => $this->serializeSummaryMessage($globalLatest),
            'last_message_at_iso' => $globalLatest?->created_at?->toIso8601String(),
        ];

        $conversationsCollection = ChatConversation::query()
            ->whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
            ->with([
                'participants:id,name,username',
                'participants.roles:id,name',
                'latestMessage.author:id,name',
            ])
            ->get()
            ->sortByDesc(fn (ChatConversation $conv) => $conv->last_message_at?->getTimestamp() ?? $conv->updated_at?->getTimestamp() ?? 0)
            ->values();

        $unreadMap = $this->computeUnreadCounts($user, $conversationsCollection->pluck('id')->all());

        $requestedKey = trim((string) $request->query('c', ''));
        $activeConversation = null;
        $autoOpenThread = false;

        if ($requestedKey === 'global') {
            $autoOpenThread = true;
        } elseif ($requestedKey !== '' && ctype_digit($requestedKey)) {
            $found = $conversationsCollection->firstWhere('id', (int) $requestedKey);
            if ($found) {
                $activeConversation = $found;
                $autoOpenThread = true;
            }
        }

        if ($activeConversation) {
            $this->markConversationReadInternal($activeConversation, $user);
            $activeConversation->load([
                'participants:id,name,username',
                'participants.roles:id,name',
                'latestMessage.author:id,name',
            ]);
            $unreadMap[$activeConversation->id] = 0;
        }

        $conversations = $conversationsCollection
            ->map(fn (ChatConversation $conv) => $this->serializeConversation(
                $conv,
                $user,
                (int) ($unreadMap[$conv->id] ?? 0)
            ))
            ->values();

        [$initialMessages, $hasMore] = $this->fetchMessages($activeConversation?->id, null, self::INITIAL_LIMIT);

        $directoryUsers = User::query()
            ->whereKeyNot($user->id)
            ->with('roles:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'username'])
            ->map(function (User $member) {
                $role = $member->roles->first()?->name ?? UserRole::User->value;

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'username' => $member->username,
                    'role_label' => UserRole::tryFrom((string) $role)?->label() ?? 'Member',
                ];
            })
            ->values();

        return Inertia::render('Chat/Index', [
            'globalRoom' => $globalRoom,
            'conversations' => $conversations,
            'activeConversationKey' => $activeConversation ? (string) $activeConversation->id : 'global',
            'autoOpenThread' => $autoOpenThread,
            'directoryUsers' => $directoryUsers,
            'initialMessages' => $initialMessages,
            'hasMoreMessages' => $hasMore,
            'canModerate' => $this->canModerate($user),
            'reverbConfigured' => config('broadcasting.default') === 'reverb'
                && ! empty(config('broadcasting.connections.reverb.key')),
            'currentUser' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'role' => $primaryRole,
                'role_label' => UserRole::tryFrom((string) $primaryRole)?->label() ?? 'Member',
            ],
        ]);
    }

    public function messages(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'conversation_id' => ['nullable', 'integer', 'exists:chat_conversations,id'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $conversationId = $validated['conversation_id'] ?? null;
        if ($conversationId !== null) {
            $conversation = ChatConversation::findOrFail($conversationId);
            $this->ensureParticipant($conversation, $user);
        }

        $beforeId = $validated['before_id'] ?? null;
        $limit = $beforeId !== null ? self::PAGE_LIMIT : self::INITIAL_LIMIT;
        [$messages, $hasMore] = $this->fetchMessages($conversationId, $beforeId, $limit);

        return response()->json([
            'messages' => $messages,
            'has_more' => $hasMore,
        ]);
    }

    public function conversationMessages(Request $request, ChatConversation $conversation): JsonResponse
    {
        $this->ensureParticipant($conversation, $request->user());

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $beforeId = $validated['before_id'] ?? null;
        $limit = $beforeId !== null ? self::PAGE_LIMIT : self::INITIAL_LIMIT;
        [$messages, $hasMore] = $this->fetchMessages($conversation->id, $beforeId, $limit);

        return response()->json([
            'messages' => $messages,
            'has_more' => $hasMore,
        ]);
    }

    public function showConversation(Request $request, ChatConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        $conversation->load([
            'participants:id,name,username',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
        ]);

        $unreadMap = $this->computeUnreadCounts($user, [$conversation->id]);

        return response()->json([
            'conversation' => $this->serializeConversation(
                $conversation,
                $user,
                (int) ($unreadMap[$conversation->id] ?? 0)
            ),
        ]);
    }

    public function startDirect(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::notIn([$user->id]),
            ],
        ]);

        $targetId = (int) $validated['user_id'];
        $ids = [$user->id, $targetId];
        sort($ids);
        $directKey = "{$ids[0]}:{$ids[1]}";

        try {
            $conversation = ChatConversation::firstOrCreate(
                ['direct_key' => $directKey],
                [
                    'type' => 'direct',
                    'name' => null,
                    'created_by' => $user->id,
                ]
            );
        } catch (QueryException) {
            $conversation = ChatConversation::query()
                ->where('direct_key', $directKey)
                ->firstOrFail();
        }

        $conversation->participants()->syncWithoutDetaching([$user->id, $targetId]);
        $conversation->load([
            'participants:id,name,username',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
        ]);

        $unreadMap = $this->computeUnreadCounts($user, [$conversation->id]);

        return response()->json([
            'conversation' => $this->serializeConversation(
                $conversation,
                $user,
                (int) ($unreadMap[$conversation->id] ?? 0)
            ),
        ]);
    }

    public function createGroup(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'participant_ids' => ['required', 'array', 'min:1'],
            'participant_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $participantIds = array_values(array_unique(array_merge(
            [$user->id],
            array_map('intval', $validated['participant_ids'])
        )));

        abort_if(count($participantIds) < 2, 422, 'Select at least one other member for a group chat.');

        $conversation = DB::transaction(function () use ($user, $validated, $participantIds) {
            $conv = ChatConversation::create([
                'type' => 'group',
                'name' => $validated['name'],
                'created_by' => $user->id,
                'last_message_at' => now(),
            ]);

            $conv->participants()->attach($participantIds);

            return $conv;
        });

        $conversation->load([
            'participants:id,name,username',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
        ]);

        $otherIds = array_values(array_filter($participantIds, fn (int $id) => $id !== $user->id));
        if ($otherIds) {
            $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $otherIds));
        }

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $user, 0),
        ], 201);
    }

    public function updateGroup(Request $request, ChatConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        abort_unless($conversation->type === 'group', 422, 'Only group chats can be renamed.');
        abort_unless((int) $conversation->created_by === (int) $user->id, 403, 'Only the group creator can rename this group.');

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $conversation->update(['name' => $validated['name']]);
        $conversation->load([
            'participants:id,name,username',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
        ]);

        $participantIds = $conversation->participants->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $participantIds));

        $unreadMap = $this->computeUnreadCounts($user, [$conversation->id]);

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $user, (int) ($unreadMap[$conversation->id] ?? 0)),
        ]);
    }

    public function addMembers(Request $request, ChatConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        abort_unless($conversation->type === 'group', 422, 'Members can only be added to group chats.');
        abort_unless((int) $conversation->created_by === (int) $user->id, 403, 'Only the group creator can add members.');

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $conversation->participants()->syncWithoutDetaching(array_map('intval', $validated['user_ids']));
        $conversation->load([
            'participants:id,name,username',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
        ]);

        $participantIds = $conversation->participants->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $participantIds));

        $unreadMap = $this->computeUnreadCounts($user, [$conversation->id]);

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $user, (int) ($unreadMap[$conversation->id] ?? 0)),
        ]);
    }

    public function leaveGroup(Request $request, ChatConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        abort_unless($conversation->type === 'group', 422, 'You can only leave group chats.');

        $conversation->participants()->detach($user->id);

        $remaining = $conversation->participantRecords()
            ->orderBy('created_at')
            ->get();

        if ($remaining->isEmpty()) {
            $conversation->delete();
        } else {
            if ((int) $conversation->created_by === (int) $user->id) {
                $conversation->update(['created_by' => $remaining->first()->user_id]);
            }
            $remainingIds = $remaining->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $remainingIds));
        }

        $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'removed', [$user->id]));

        return response()->json([
            'conversation_id' => $conversation->id,
            'removed' => true,
        ]);
    }

    public function markRead(Request $request, ChatConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        $requestedId = $request->input('last_read_message_id');
        $lastReadId = $this->markConversationReadInternal(
            $conversation,
            $user,
            is_numeric($requestedId) ? (int) $requestedId : null
        );

        return response()->json([
            'conversation_id' => $conversation->id,
            'last_read_message_id' => $lastReadId,
            'unread_count' => 0,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->merge([
            'body' => trim((string) $request->input('body', '')),
            'reply_to_id' => $request->input('reply_to_id') ?: null,
            'conversation_id' => $request->input('conversation_id') ?: null,
        ]);

        $conversation = null;
        if ($request->input('conversation_id') !== null) {
            $request->validate([
                'conversation_id' => ['integer', 'exists:chat_conversations,id'],
            ]);
            $conversation = ChatConversation::findOrFail((int) $request->input('conversation_id'));
            $this->ensureParticipant($conversation, $user);
        }

        $replyRule = Rule::exists('chat_messages', 'id')->where(function ($query) use ($conversation) {
            if ($conversation) {
                $query->where('conversation_id', $conversation->id);
            } else {
                $query->whereNull('conversation_id');
            }
        });

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'reply_to_id' => ['nullable', 'integer', $replyRule],
        ]);

        $message = ChatMessage::create([
            'conversation_id' => $conversation?->id,
            'user_id' => $user->id,
            'reply_to_id' => $validated['reply_to_id'],
            'body' => $validated['body'],
        ]);

        $recipientIds = null;
        if ($conversation) {
            $conversation->update(['last_message_at' => $message->created_at ?? now()]);
            ChatConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->update(['last_read_message_id' => $message->id]);
            $recipientIds = $this->participantIds($conversation);
        }

        $message->load([
            'author:id,name',
            'author.roles:id,name',
            'replyTo:id,user_id,body',
            'replyTo.author:id,name',
        ]);

        $payload = $this->serializeMessage($message);
        $broadcasted = $this->broadcastSafe(new ChatMessageSent($payload, $recipientIds));

        return response()->json([
            'message' => $payload,
            'broadcasted' => $broadcasted,
        ], 201);
    }

    public function update(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $user = $request->user();
        $conversation = null;
        $recipientIds = null;

        if ($chatMessage->conversation_id !== null) {
            $conversation = ChatConversation::findOrFail($chatMessage->conversation_id);
            $this->ensureParticipant($conversation, $user);
            $recipientIds = $this->participantIds($conversation);
        }

        abort_unless(
            $chatMessage->user_id !== null && (int) $chatMessage->user_id === (int) $user->id,
            403,
            'You can only edit your own chat messages.'
        );

        $request->merge([
            'body' => trim((string) $request->input('body', '')),
        ]);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $chatMessage->update([
            'body' => $validated['body'],
            'edited_at' => now(),
        ]);

        $chatMessage->load([
            'author:id,name',
            'author.roles:id,name',
            'replyTo:id,user_id,body',
            'replyTo.author:id,name',
        ]);

        $payload = $this->serializeMessage($chatMessage);
        $broadcasted = $this->broadcastSafe(new ChatMessageUpdated($payload, $recipientIds));

        return response()->json([
            'message' => $payload,
            'broadcasted' => $broadcasted,
        ]);
    }

    public function destroy(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $user = $request->user();
        $isOwner = $chatMessage->user_id !== null && (int) $chatMessage->user_id === (int) $user->id;
        $conversationId = $chatMessage->conversation_id;
        $conversation = null;
        $recipientIds = null;

        if ($conversationId !== null) {
            $conversation = ChatConversation::findOrFail($conversationId);
            $this->ensureParticipant($conversation, $user);
            $isGroupCreator = $conversation->type === 'group' && (int) $conversation->created_by === (int) $user->id;

            abort_unless(
                $isOwner || $isGroupCreator,
                403,
                'You do not have permission to delete this message.'
            );

            $recipientIds = $this->participantIds($conversation);
        } else {
            abort_unless(
                $this->canModerate($user) || $isOwner,
                403,
                'You do not have permission to delete this message.'
            );
        }

        $messageId = $chatMessage->id;
        $chatMessage->delete();

        if ($conversation) {
            $newLatest = ChatMessage::query()
                ->where('conversation_id', $conversation->id)
                ->orderByDesc('id')
                ->first();
            $conversation->update(['last_message_at' => $newLatest?->created_at]);
        }

        $broadcasted = $this->broadcastSafe(new ChatMessageDeleted($messageId, $conversationId, $recipientIds));
        if ($conversation && $recipientIds) {
            $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $recipientIds));
        }

        return response()->json([
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'broadcasted' => $broadcasted,
        ]);
    }

    private function ensureParticipant(ChatConversation $conversation, User $user): void
    {
        $exists = $conversation->participantRecords()
            ->where('user_id', $user->id)
            ->exists();

        abort_unless($exists, 403, 'You are not a member of this conversation.');
    }

    /**
     * @return array<int, int>
     */
    private function participantIds(ChatConversation $conversation): array
    {
        return $conversation->participantRecords()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function markConversationReadInternal(
        ChatConversation $conversation,
        User $user,
        ?int $requestedMessageId = null
    ): int {
        $latestMessageId = (int) (ChatMessage::query()
            ->where('conversation_id', $conversation->id)
            ->max('id') ?? 0);

        if ($latestMessageId === 0) {
            return 0;
        }

        $targetId = $requestedMessageId !== null
            ? min(max($requestedMessageId, 0), $latestMessageId)
            : $latestMessageId;

        $record = ChatConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $record) {
            return 0;
        }

        $previous = (int) ($record->last_read_message_id ?? 0);
        if ($targetId > $previous) {
            $record->update(['last_read_message_id' => $targetId]);
            $otherIds = array_values(array_filter(
                $this->participantIds($conversation),
                fn (int $id) => $id !== (int) $user->id
            ));

            if ($otherIds) {
                $this->broadcastSafe(new ChatConversationRead(
                    $conversation->id,
                    (int) $user->id,
                    $targetId,
                    $otherIds
                ));
            }

            return $targetId;
        }

        return $previous;
    }

    /**
     * @param  array<int, int>  $conversationIds
     * @return array<int, int>
     */
    private function computeUnreadCounts(User $user, array $conversationIds): array
    {
        if (! $conversationIds) {
            return [];
        }

        return ChatMessage::query()
            ->join('chat_conversation_participants as p', function ($join) use ($user) {
                $join->on('p.conversation_id', '=', 'chat_messages.conversation_id')
                    ->where('p.user_id', '=', $user->id);
            })
            ->whereIn('chat_messages.conversation_id', $conversationIds)
            ->where(function ($q) use ($user) {
                $q->whereNull('chat_messages.user_id')
                    ->orWhere('chat_messages.user_id', '!=', $user->id);
            })
            ->whereRaw('chat_messages.id > COALESCE(p.last_read_message_id, 0)')
            ->groupBy('chat_messages.conversation_id')
            ->selectRaw('chat_messages.conversation_id, COUNT(*) as unread_count')
            ->pluck('unread_count', 'conversation_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: bool}
     */
    private function fetchMessages(?int $conversationId, ?int $beforeId, int $limit): array
    {
        $query = ChatMessage::query()
            ->with([
                'author:id,name',
                'author.roles:id,name',
                'replyTo:id,user_id,body',
                'replyTo.author:id,name',
            ]);

        if ($conversationId === null) {
            $query->whereNull('conversation_id');
        } else {
            $query->where('conversation_id', $conversationId);
        }

        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        $batch = $query
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $batch->count() > $limit;
        $messages = $batch
            ->take($limit)
            ->reverse()
            ->values()
            ->map(fn (ChatMessage $message) => $this->serializeMessage($message))
            ->all();

        return [$messages, $hasMore];
    }

    private function canModerate(User $user): bool
    {
        return $user->hasAnyRole([
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
        ]) || $user->can('forum.moderate');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeSummaryMessage(?ChatMessage $message): ?array
    {
        if (! $message) {
            return null;
        }

        return [
            'id' => $message->id,
            'user_id' => $message->user_id,
            'author_name' => $message->author?->name ?? 'Deleted User',
            'body_excerpt' => Str::limit(preg_replace('/\s+/', ' ', $message->body) ?? '', 80),
            'created_at_iso' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeConversation(ChatConversation $conversation, User $viewer, int $unreadCount): array
    {
        $participants = $conversation->participants->map(function (User $member) {
            $role = $member->roles->first()?->name ?? UserRole::User->value;

            return [
                'id' => $member->id,
                'name' => $member->name,
                'username' => $member->username,
                'role_label' => UserRole::tryFrom((string) $role)?->label() ?? 'Member',
                'last_read_message_id' => $member->pivot?->last_read_message_id !== null
                    ? (int) $member->pivot->last_read_message_id
                    : null,
            ];
        })->values();

        $isDirect = $conversation->type === 'direct';
        $other = $isDirect
            ? $participants->firstWhere('id', '!=', $viewer->id)
            : null;

        $latest = $conversation->latestMessage;
        $latestSummary = $this->serializeSummaryMessage($latest);

        return [
            'key' => (string) $conversation->id,
            'id' => $conversation->id,
            'type' => $conversation->type,
            'display_name' => $isDirect
                ? ($other['name'] ?? 'Deleted User')
                : ($conversation->name ?: 'Group Chat'),
            'subtitle' => $isDirect
                ? (isset($other['username']) ? "@{$other['username']}" : 'Direct message')
                : ($participants->count() . ' ' . ($participants->count() === 1 ? 'member' : 'members')),
            'avatar_name' => $isDirect
                ? ($other['name'] ?? '?')
                : ($conversation->name ?: 'GC'),
            'avatar_seed' => $isDirect
                ? (string) ($other['id'] ?? $conversation->id)
                : "group-{$conversation->id}",
            'other_user_id' => $other['id'] ?? null,
            'other_user_role_label' => $other['role_label'] ?? null,
            'created_by' => $conversation->created_by ? (int) $conversation->created_by : null,
            'can_manage' => ! $isDirect && (int) $conversation->created_by === (int) $viewer->id,
            'participants' => $participants->all(),
            'last_message' => $latestSummary,
            'last_message_at_iso' => $conversation->last_message_at?->toIso8601String()
                ?? $latestSummary['created_at_iso']
                ?? $conversation->updated_at?->toIso8601String(),
            'unread_count' => $unreadCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMessage(ChatMessage $message): array
    {
        $authorRole = $message->author?->roles->first()?->name;

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'user_id' => $message->user_id,
            'author_name' => $message->author?->name ?? 'Deleted User',
            'author_role' => $authorRole,
            'author_role_label' => $authorRole ? (UserRole::tryFrom($authorRole)?->label() ?? 'Member') : null,
            'body' => $message->body,
            'is_edited' => $message->edited_at !== null,
            'reply_to_id' => $message->reply_to_id,
            'reply_to' => $message->replyTo ? [
                'id' => $message->replyTo->id,
                'author_name' => $message->replyTo->author?->name ?? 'Deleted User',
                'excerpt' => Str::limit(preg_replace('/\s+/', ' ', $message->replyTo->body) ?? '', 90),
            ] : null,
            'created_at_iso' => $message->created_at?->toIso8601String(),
            'edited_at_iso' => $message->edited_at?->toIso8601String(),
        ];
    }

    private function broadcastSafe(object $event): bool
    {
        try {
            broadcast($event);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}

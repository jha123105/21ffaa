<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Events\ChatConversationChanged;
use App\Events\ChatConversationRead;
use App\Events\ChatMessageDeleted;
use App\Events\ChatMessageSent;
use App\Events\ChatMessageUpdated;
use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\ChatConversationParticipant;
use App\Models\ChatMessage;
use App\Models\Setting;
use App\Models\User;
use App\Services\ChatMediaService;
use App\Services\HubStorageService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends Controller
{
    private const INITIAL_LIMIT = 50;

    private const PAGE_LIMIT = 40;

    private const MAX_ATTACHMENTS_PER_MESSAGE = 5;

    private const DEFAULT_MAX_UPLOAD_MB = 50;

    private const MIN_UPLOAD_MB = 1;

    private const MAX_UPLOAD_MB = 51200; // 50 GB ceiling before php.ini

    public function index(Request $request): Response
    {
        $user = $request->user();
        $primaryRole = $user->getRoleNames()->first() ?? UserRole::User->value;

        $globalLatest = ChatMessage::query()
            ->whereNull('conversation_id')
            ->with(['author:id,name,avatar_path,avatar_updated_at', 'attachments'])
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
                'participants:id,name,username,avatar_path,avatar_updated_at',
                'participants.roles:id,name',
                'latestMessage.author:id,name',
                'latestMessage.attachments',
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
                'participants:id,name,username,avatar_path,avatar_updated_at',
                'participants.roles:id,name',
                'latestMessage.author:id,name',
                'latestMessage.attachments',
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
            ->get(['id', 'name', 'username', 'avatar_path', 'avatar_updated_at'])
            ->map(function (User $member) {
                $role = $member->roles->first()?->name ?? UserRole::User->value;

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'username' => $member->username,
                    'avatar_url' => $member->avatarUrl(),
                    'role_label' => UserRole::tryFrom((string) $role)?->label() ?? 'Member',
                ];
            })
            ->values();

        $maxUploadBytes = $this->effectiveMaxUploadBytes();
        $postMaxBytes = $this->iniBytes((string) ini_get('post_max_size'));

        return Inertia::render('Chat/Index', [
            'globalRoom' => $globalRoom,
            'conversations' => $conversations,
            'activeConversationKey' => $activeConversation ? (string) $activeConversation->id : 'global',
            'autoOpenThread' => $autoOpenThread,
            'directoryUsers' => $directoryUsers,
            'initialMessages' => $initialMessages,
            'hasMoreMessages' => $hasMore,
            'canModerate' => $this->canModerate($user),
            'maxUploadBytes' => $maxUploadBytes,
            'maxUploadLabel' => $this->formatBytesLabel($maxUploadBytes),
            'maxRequestBytes' => $postMaxBytes > 0 ? $postMaxBytes : null,
            'maxRequestLabel' => $postMaxBytes > 0 ? $this->formatBytesLabel($postMaxBytes) : null,
            'maxAttachmentsPerMessage' => self::MAX_ATTACHMENTS_PER_MESSAGE,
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
            'participants:id,name,username,avatar_path,avatar_updated_at',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
            'latestMessage.attachments',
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
            'participants:id,name,username,avatar_path,avatar_updated_at',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
            'latestMessage.attachments',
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
            'participants:id,name,username,avatar_path,avatar_updated_at',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
            'latestMessage.attachments',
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
            'participants:id,name,username,avatar_path,avatar_updated_at',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
            'latestMessage.attachments',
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
            'participants:id,name,username,avatar_path,avatar_updated_at',
            'participants.roles:id,name',
            'latestMessage.author:id,name',
            'latestMessage.attachments',
        ]);

        $participantIds = $conversation->participants->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->broadcastSafe(new ChatConversationChanged($conversation->id, 'updated', $participantIds));

        $unreadMap = $this->computeUnreadCounts($user, [$conversation->id]);

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $user, (int) ($unreadMap[$conversation->id] ?? 0)),
        ]);
    }

    public function leaveGroup(
        Request $request,
        ChatConversation $conversation,
        HubStorageService $storage,
        ChatMediaService $media
    ): JsonResponse {
        $user = $request->user();
        $this->ensureParticipant($conversation, $user);

        abort_unless($conversation->type === 'group', 422, 'You can only leave group chats.');

        $conversation->participants()->detach($user->id);

        $remaining = $conversation->participantRecords()
            ->orderBy('created_at')
            ->get();

        if ($remaining->isEmpty()) {
            $attachments = ChatAttachment::query()
                ->whereHas('message', fn ($q) => $q->where('conversation_id', $conversation->id))
                ->get(['id', 'disk', 'storage_root', 'stored_path']);

            foreach ($attachments as $attachment) {
                $media->deleteCache((int) $attachment->id);
                $storage->delete($attachment);
            }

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

    public function store(Request $request, HubStorageService $storage): JsonResponse
    {
        $user = $request->user();

        $rawConversationId = $request->input('conversation_id');
        $rawReplyToId = $request->input('reply_to_id');

        $request->merge([
            'body' => trim((string) $request->input('body', '')),
            'reply_to_id' => ($rawReplyToId === null || $rawReplyToId === '' || $rawReplyToId === 'null') ? null : $rawReplyToId,
            'conversation_id' => ($rawConversationId === null || $rawConversationId === '' || $rawConversationId === 'null') ? null : $rawConversationId,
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

        $maxUploadBytes = $this->effectiveMaxUploadBytes();
        $maxAttachmentKb = max(1, (int) floor($maxUploadBytes / 1024));
        $maxUploadLabel = $this->formatBytesLabel($maxUploadBytes);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:2000'],
            'reply_to_id' => ['nullable', 'integer', $replyRule],
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_ATTACHMENTS_PER_MESSAGE],
            'attachments.*' => ['required', 'file', 'max:'.$maxAttachmentKb],
        ], [
            'attachments.max' => 'You can attach up to '.self::MAX_ATTACHMENTS_PER_MESSAGE.' files per message.',
            'attachments.*.max' => "Each chat attachment must be {$maxUploadLabel} or smaller.",
        ]);

        $body = (string) ($validated['body'] ?? '');
        $uploadedFiles = $validated['attachments'] ?? [];

        if ($body === '' && count($uploadedFiles) === 0) {
            return response()->json([
                'message' => 'Write a message or attach at least one file.',
            ], 422);
        }

        $storedItems = [];

        try {
            $message = DB::transaction(function () use ($user, $conversation, $validated, $body, $uploadedFiles, $storage, &$storedItems) {
                $created = ChatMessage::create([
                    'conversation_id' => $conversation?->id,
                    'user_id' => $user->id,
                    'reply_to_id' => $validated['reply_to_id'] ?? null,
                    'body' => $body,
                ]);

                foreach ($uploadedFiles as $uploaded) {
                    $originalName = Str::limit(basename($uploaded->getClientOriginalName()), 240, '');
                    $extension = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $uploaded->getClientOriginalExtension()));
                    $storedFilename = (string) Str::uuid().($extension !== '' ? ".{$extension}" : '');

                    $stored = $storage->store('chat', $uploaded, $storedFilename);
                    if ($stored === false) {
                        throw new \RuntimeException("Failed to store \"{$originalName}\".");
                    }

                    $storedItems[] = $stored;

                    ChatAttachment::create([
                        'chat_message_id' => $created->id,
                        'uploaded_by' => $user->id,
                        'original_name' => $originalName !== '' ? $originalName : $storedFilename,
                        'stored_path' => $stored['stored_path'],
                        'disk' => 'local',
                        'storage_root' => $stored['storage_root'],
                        'mime_type' => Str::limit((string) ($uploaded->getMimeType() ?: 'application/octet-stream'), 150, ''),
                        'size' => (int) ($uploaded->getSize() ?: 0),
                    ]);
                }

                if ($conversation) {
                    $conversation->update(['last_message_at' => $created->created_at ?? now()]);
                    ChatConversationParticipant::query()
                        ->where('conversation_id', $conversation->id)
                        ->where('user_id', $user->id)
                        ->update(['last_read_message_id' => $created->id]);
                }

                return $created;
            });
        } catch (\Throwable $e) {
            foreach ($storedItems as $item) {
                $storage->deleteStored($item['storage_root'], $item['stored_path']);
            }
            report($e);

            return response()->json([
                'message' => 'Could not save message attachments. Please try again.',
            ], 500);
        }

        $recipientIds = $conversation ? $this->participantIds($conversation) : null;

        $message->load([
            'author:id,name,avatar_path,avatar_updated_at',
            'author.roles:id,name',
            'replyTo:id,user_id,body',
            'replyTo.author:id,name',
            'replyTo.attachments',
            'attachments',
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

        $hasAttachments = $chatMessage->attachments()->exists();
        $validated = $request->validate([
            'body' => [$hasAttachments ? 'nullable' : 'required', 'string', 'max:2000'],
        ]);

        $chatMessage->update([
            'body' => (string) ($validated['body'] ?? ''),
            'edited_at' => now(),
        ]);

        $chatMessage->load([
            'author:id,name,avatar_path,avatar_updated_at',
            'author.roles:id,name',
            'replyTo:id,user_id,body',
            'replyTo.author:id,name',
            'replyTo.attachments',
            'attachments',
        ]);

        $payload = $this->serializeMessage($chatMessage);
        $broadcasted = $this->broadcastSafe(new ChatMessageUpdated($payload, $recipientIds));

        return response()->json([
            'message' => $payload,
            'broadcasted' => $broadcasted,
        ]);
    }

    public function destroy(
        Request $request,
        ChatMessage $chatMessage,
        HubStorageService $storage,
        ChatMediaService $media
    ): JsonResponse {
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

        $attachments = $chatMessage->attachments()->get(['id', 'disk', 'storage_root', 'stored_path']);
        foreach ($attachments as $attachment) {
            $media->deleteCache((int) $attachment->id);
            $storage->delete($attachment);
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

    public function downloadAttachment(Request $request, ChatAttachment $attachment, HubStorageService $storage): StreamedResponse
    {
        $this->authorizeAttachmentAccess($attachment, $request->user());
        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'File missing from private storage.');

        return $disk->download(
            $attachment->stored_path,
            $attachment->safeDownloadName(),
            ['X-Content-Type-Options' => 'nosniff']
        );
    }

    public function previewAttachment(
        Request $request,
        ChatAttachment $attachment,
        HubStorageService $storage,
        ChatMediaService $media
    ): BinaryFileResponse {
        $this->authorizeAttachmentAccess($attachment, $request->user());
        $kind = $attachment->previewKind();
        abort_unless($kind !== null, 415, 'Preview is disabled for this file type. Please download it instead.');

        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'File missing from private storage.');
        $sourcePath = $disk->path($attachment->stored_path);

        if ($kind === 'office') {
            $pdfPath = $media->ensurePdfPath($attachment, $sourcePath);
            abort_unless($pdfPath !== null && is_file($pdfPath), 415, 'Document conversion unavailable. Please download it instead.');

            return response()->file($pdfPath, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.pathinfo($attachment->safeDownloadName(), PATHINFO_FILENAME).'.pdf"',
                'Cache-Control' => 'private, max-age=86400',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $mime = match ($kind) {
            'pdf' => 'application/pdf',
            'text' => 'text/plain; charset=UTF-8',
            default => $attachment->mime_type,
        };

        return response()->file($sourcePath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$attachment->safeDownloadName().'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function thumbnailAttachment(
        Request $request,
        ChatAttachment $attachment,
        HubStorageService $storage,
        ChatMediaService $media
    ): BinaryFileResponse {
        $this->authorizeAttachmentAccess($attachment, $request->user());
        abort_unless($attachment->supportsThumbnail(), 404, 'Thumbnail unavailable.');

        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'File missing from private storage.');

        $thumbPath = $media->ensureThumbnail($attachment, $disk->path($attachment->stored_path));
        abort_unless($thumbPath !== null && is_file($thumbPath), 404, 'Thumbnail unavailable.');

        $mime = str_ends_with(strtolower($thumbPath), '.png') ? 'image/png' : 'image/jpeg';

        return response()->file($thumbPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewMetaAttachment(
        Request $request,
        ChatAttachment $attachment,
        HubStorageService $storage,
        ChatMediaService $media
    ): JsonResponse {
        $this->authorizeAttachmentAccess($attachment, $request->user());
        abort_unless($attachment->previewKind() !== null, 415, 'Preview is disabled for this file type.');

        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'File missing from private storage.');

        return response()->json($media->getPreviewMeta($attachment, $disk->path($attachment->stored_path)));
    }

    public function previewPageAttachment(
        Request $request,
        ChatAttachment $attachment,
        int $page,
        HubStorageService $storage,
        ChatMediaService $media
    ): BinaryFileResponse {
        $this->authorizeAttachmentAccess($attachment, $request->user());
        abort_unless($attachment->isPdf() || $attachment->isOfficeDocument(), 415, 'Page preview unavailable for this file type.');

        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'File missing from private storage.');

        $pagePath = $media->renderPdfPage($attachment, $disk->path($attachment->stored_path), $page);
        abort_unless($pagePath !== null && is_file($pagePath), 404, 'Preview page unavailable.');

        return response()->file($pagePath, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeAttachmentAccess(ChatAttachment $attachment, User $user): void
    {
        $message = $attachment->message;
        abort_unless($message !== null, 404, 'Attachment not found.');

        if ($message->conversation_id !== null) {
            $conversation = ChatConversation::findOrFail($message->conversation_id);
            $this->ensureParticipant($conversation, $user);
        }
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
                'author:id,name,avatar_path,avatar_updated_at',
                'author.roles:id,name',
                'replyTo:id,user_id,body',
                'replyTo.author:id,name',
                'replyTo.attachments',
                'attachments',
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
     * @param  Collection<int, ChatAttachment>  $attachments
     */
    private function summarizeAttachments(Collection $attachments): string
    {
        $count = $attachments->count();
        if ($count === 0) {
            return '';
        }

        $allImages = $attachments->every(fn (ChatAttachment $att) => $att->previewKind() === 'image');
        if ($allImages) {
            return $count === 1 ? 'Sent a photo' : "Sent {$count} photos";
        }

        if ($count === 1) {
            return 'Sent '.Str::limit($attachments->first()->original_name, 50);
        }

        return "Sent {$count} files";
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeSummaryMessage(?ChatMessage $message): ?array
    {
        if (! $message) {
            return null;
        }

        $text = trim(preg_replace('/\s+/', ' ', (string) $message->body) ?? '');
        $excerpt = $text !== ''
            ? Str::limit($text, 80)
            : $this->summarizeAttachments($message->attachments);

        return [
            'id' => $message->id,
            'user_id' => $message->user_id,
            'author_name' => $message->author?->name ?? 'Deleted User',
            'body_excerpt' => $excerpt !== '' ? $excerpt : 'Attachment',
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
                'avatar_url' => $member->avatarUrl(),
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
                : ($participants->count().' '.($participants->count() === 1 ? 'member' : 'members')),
            'avatar_name' => $isDirect
                ? ($other['name'] ?? '?')
                : ($conversation->name ?: 'GC'),
            'avatar_seed' => $isDirect
                ? (string) ($other['id'] ?? $conversation->id)
                : "group-{$conversation->id}",
            'avatar_url' => $isDirect
                ? ($other['avatar_url'] ?? null)
                : null,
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
    private function serializeAttachment(ChatAttachment $attachment): array
    {
        $previewKind = $attachment->previewKind();
        $hasThumb = $attachment->supportsThumbnail();

        return [
            'id' => $attachment->id,
            'original_name' => $attachment->original_name,
            'extension' => $attachment->extension(),
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
            'size_human' => $attachment->humanSize(),
            'can_preview' => $previewKind !== null,
            'preview_kind' => $previewKind,
            'has_thumbnail' => $hasThumb,
            'thumbnail_url' => $hasThumb ? route('chat.attachments.thumbnail', $attachment, false) : null,
            'download_url' => route('chat.attachments.download', $attachment, false),
            'preview_url' => $previewKind !== null ? route('chat.attachments.preview', $attachment, false) : null,
            'preview_meta_url' => $previewKind !== null ? route('chat.attachments.preview-meta', $attachment, false) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMessage(ChatMessage $message): array
    {
        $authorRole = $message->author?->roles->first()?->name;
        $replyExcerpt = '';

        if ($message->replyTo) {
            $replyText = trim(preg_replace('/\s+/', ' ', (string) $message->replyTo->body) ?? '');
            $replyExcerpt = $replyText !== ''
                ? Str::limit($replyText, 90)
                : $this->summarizeAttachments($message->replyTo->attachments);
        }

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'user_id' => $message->user_id,
            'author_name' => $message->author?->name ?? 'Deleted User',
            'author_avatar_url' => $message->author?->avatarUrl(),
            'author_role' => $authorRole,
            'author_role_label' => $authorRole ? (UserRole::tryFrom($authorRole)?->label() ?? 'Member') : null,
            'body' => $message->body,
            'attachments' => $message->attachments
                ->map(fn (ChatAttachment $att) => $this->serializeAttachment($att))
                ->values()
                ->all(),
            'is_edited' => $message->edited_at !== null,
            'reply_to_id' => $message->reply_to_id,
            'reply_to' => $message->replyTo ? [
                'id' => $message->replyTo->id,
                'author_name' => $message->replyTo->author?->name ?? 'Deleted User',
                'excerpt' => $replyExcerpt !== '' ? $replyExcerpt : 'Attachment',
            ] : null,
            'created_at_iso' => $message->created_at?->toIso8601String(),
            'edited_at_iso' => $message->edited_at?->toIso8601String(),
        ];
    }

    private function configuredMaxUploadMb(): int
    {
        $raw = Setting::getValue('chat_max_upload_size_mb', self::DEFAULT_MAX_UPLOAD_MB);
        $mb = is_numeric($raw) ? (int) $raw : self::DEFAULT_MAX_UPLOAD_MB;

        return max(self::MIN_UPLOAD_MB, min(self::MAX_UPLOAD_MB, $mb));
    }

    private function effectiveMaxUploadBytes(): int
    {
        $upload = $this->iniBytes((string) ini_get('upload_max_filesize'));
        $post = $this->iniBytes((string) ini_get('post_max_size'));
        $appCap = $this->configuredMaxUploadMb() * 1024 * 1024;

        return min(
            $upload > 0 ? $upload : $appCap,
            $post > 0 ? $post : $appCap,
            $appCap
        );
    }

    private function formatBytesLabel(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);
        if ($mb >= 1024) {
            $gb = round($mb / 1024, 1);

            return (fmod($gb, 1.0) === 0.0 ? (string) (int) $gb : (string) $gb).' GB';
        }

        $rounded = round($mb, 1);

        return (fmod($rounded, 1.0) === 0.0 ? (string) (int) $rounded : (string) $rounded).' MB';
    }

    private function iniBytes(string $val): int
    {
        $trimmed = trim($val);
        if ($trimmed === '') {
            return 0;
        }

        $unit = strtolower($trimmed[strlen($trimmed) - 1]);
        $num = (float) $trimmed;

        return (int) match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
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

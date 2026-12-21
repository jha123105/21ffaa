<?php

use App\Enums\UserRole;
use App\Models\ChatConversation;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('global-chat', function ($user) {
    $primaryRole = $user->getRoleNames()->first() ?? UserRole::User->value;

    return [
        'id' => $user->id,
        'name' => $user->name,
        'role' => $primaryRole,
        'role_label' => UserRole::tryFrom((string) $primaryRole)?->label() ?? 'Member',
    ];
});

Broadcast::channel('chat.user.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

Broadcast::channel('chat.conversation.{conversationId}', function ($user, $conversationId) {
    return ChatConversation::query()
        ->whereKey((int) $conversationId)
        ->whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
        ->exists();
});

<?php

use App\Services\Messaging\ConversationAccess;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

// Phase 14 (docs/MESSAGING_AND_COMMUNITY.md): a person's own events (inbox, invitations).
Broadcast::channel('user.{uuid}', fn ($user, string $uuid) => $user->uuid === $uuid);

// A conversation's events, only for its current members (case threads re-check case access).
Broadcast::channel('conversation.{uuid}', fn ($user, string $uuid) => app(ConversationAccess::class)->canListen($user, $uuid));

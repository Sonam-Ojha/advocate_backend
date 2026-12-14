<?php

namespace Tests\Support;

use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Phase 14 fixtures: people who may talk to each other, conversations and messages
 * (use with AuthTestHelpers, PracticeTestHelpers and DocumentTestHelpers).
 */
trait MessagingTestHelpers
{
    /** A client portal account linked to $client. */
    protected function portalUser(Client $client, array $attributes = []): User
    {
        $user = $this->makeUser(PlatformRole::Client, $attributes);
        $client->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    /** Opens (or returns) the direct conversation between $me and $other; returns its uuid. */
    protected function directWith(User $me, User $other): string
    {
        return $this->withHeaders($this->bearer($me))->postJson('/api/v1/chat/conversations/direct', ['user' => $other->uuid])
            ->assertOk()->json('data.uuid');
    }

    /** @param array<string, mixed> $data */
    protected function say(User $me, string $conversation, string $body = 'Hello', array $data = []): TestResponse
    {
        return $this->withHeaders($this->bearer($me))->postJson("/api/v1/chat/conversations/{$conversation}/messages",
            $data + ['body' => $body, 'client_message_id' => (string) Str::uuid()]);
    }

    /** @param array<string, mixed> $data */
    protected function group(User $owner, array $data = []): string
    {
        return $this->withHeaders($this->bearer($owner))->postJson('/api/v1/chat/groups', $data + ['name' => 'Bar discussions', 'visibility' => 'public'])
            ->assertCreated()->json('data.uuid');
    }

    /** @param array<string, mixed> $data */
    protected function communityPost(User $author, array $data = []): TestResponse
    {
        return $this->withHeaders($this->bearer($author))->postJson('/api/v1/community/posts', $data + [
            'category' => 'civil-law', 'kind' => 'question', 'title' => 'Limitation for recovery suits',
            'body' => 'What is the limitation period for a money recovery suit based on a written contract?',
            'no_client_details' => true,
        ]);
    }

    protected function moderator(): User
    {
        return $this->makeUser(PlatformRole::SuperAdmin);
    }

    protected function audioFile(string $name = 'voice.m4a'): UploadedFile
    {
        // A minimal MP4/M4A container header ("ftyp" box, brand M4A).
        $bytes = "\x00\x00\x00\x18ftypM4A \x00\x00\x00\x00M4A mp42isom".str_repeat("\x00", 64);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }
}

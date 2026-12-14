<?php

namespace Tests\Support;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\NotificationDelivery;
use App\Models\User;

/**
 * Phase 16 group C fixtures (announcements, support tickets, feedback, CMS). Use with AuthTestHelpers, PracticeTestHelpers and
 * AdminTestHelpers.
 */
trait ContentTestHelpers
{
    private ?User $contentOwner = null;

    /** The Owner Admin, made once per test. */
    protected function owner(): User
    {
        return $this->contentOwner ??= $this->ownerAdmin();
    }

    protected function advocate(bool $verified = false): User
    {
        $user = $this->makeUser(PlatformRole::Advocate);
        if ($verified) {
            $profile = $user->advocateProfile()->firstOrNew();
            $profile->forceFill(['verification_status' => AdvocateVerificationStatus::Verified])->save();
        }

        return $user->fresh();
    }

    protected function client(): User
    {
        return $this->makeUser(PlatformRole::Client);
    }

    /** Signs the user in with a bearer token (the app). */
    protected function as(User $user): static
    {
        return $this->withHeaders($this->bearer($user));
    }

    protected function deliveries(User $user, string $kind): int
    {
        // In-app deliveries (other channels follow the reader's preferences).
        return NotificationDelivery::query()->where('user_id', $user->id)->where('kind', $kind)->where('channel', 'in_app')->count();
    }

    protected function audited(string $action): int
    {
        return AdminAuditLog::query()->where('action', $action)->count();
    }

    /** A tiny real PNG. */
    protected function pngBytes(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    }

    protected function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }
}

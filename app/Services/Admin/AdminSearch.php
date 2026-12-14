<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\FeedbackItem;
use App\Models\PlatformAdmin;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\People\PeopleDirectory;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * The console's header search (Phase 16): advocates, clients, support tickets, feedback, announcements and admins, each
 * only when the admin's role may view that module. Account-level data only — a name and a masked contact, never case,
 * message or document content. `%` / `_` are escaped by `Like`.
 */
class AdminSearch
{
    public const PER_TYPE = 5;

    public function __construct(
        private readonly AdminAccess $access,
        private readonly PeopleDirectory $people,
    ) {}

    /** @return list<array{type: string, uuid: string, title: string, subtitle: ?string}> */
    public function search(User $admin, string $term): array
    {
        $can = fn (string $permission) => $this->access->can($admin, $permission);
        $results = [];

        if ($can('advocates.view')) {
            foreach ($this->people->advocates(['search' => $term])->reorder()->orderBy('users.name')->limit(self::PER_TYPE)->get() as $user) {
                $results[] = $this->person('advocate', $user, $user->advocateProfile?->enrollment_number);
            }
        }
        if ($can('clients.view')) {
            foreach ($this->people->clients(['search' => $term])->reorder()->orderBy('users.name')->limit(self::PER_TYPE)->get() as $user) {
                $results[] = $this->person('client', $user);
            }
        }
        if ($can('support.view')) {
            $tickets = SupportTicket::query()->where(fn (Builder $q) => Like::any($q, ['number', 'subject'], $term))
                ->latest('id')->limit(self::PER_TYPE)->get();
            foreach ($tickets as $ticket) {
                $results[] = ['type' => 'ticket', 'uuid' => $ticket->uuid, 'title' => (string) $ticket->subject, 'subtitle' => (string) $ticket->number];
            }
        }
        if ($can('feedback.view')) {
            foreach (FeedbackItem::query()->where(fn (Builder $q) => Like::any($q, ['title'], $term))->latest('id')->limit(self::PER_TYPE)->get() as $item) {
                $results[] = ['type' => 'feedback', 'uuid' => $item->uuid, 'title' => (string) $item->title, 'subtitle' => null];
            }
        }
        if ($can('announcements.view')) {
            $hindi = app()->getLocale() === 'hi';
            foreach (Announcement::query()->where(fn (Builder $q) => Like::any($q, ['title_en', 'title_hi'], $term))->latest('id')->limit(self::PER_TYPE)->get() as $item) {
                $results[] = ['type' => 'announcement', 'uuid' => $item->uuid, 'title' => (string) ($hindi && $item->title_hi ? $item->title_hi : $item->title_en), 'subtitle' => null];
            }
        }
        if ($can('admins.view')) {
            $admins = PlatformAdmin::query()->with('user')->whereHas('user', fn (Builder $u) => Like::any($u, ['name', 'email'], $term))
                ->limit(self::PER_TYPE)->get();
            foreach ($admins as $admin) {
                $results[] = ['type' => 'admin', 'uuid' => $admin->uuid, 'title' => (string) $admin->user?->name, 'subtitle' => self::maskEmail($admin->user?->email)];
            }
        }

        return $results;
    }

    private function person(string $type, User $user, ?string $extra = null): array
    {
        $contact = $user->email !== null ? self::maskEmail($user->email) : self::maskPhone($user->phone);

        return ['type' => $type, 'uuid' => $user->uuid, 'title' => (string) $user->name, 'subtitle' => implode(' · ', array_filter([$contact, $extra]))];
    }

    public static function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).str_repeat('•', max(1, min(6, mb_strlen($local) - 1))).'@'.$domain;
    }

    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || strlen($phone) < 4) {
            return null;
        }

        return str_repeat('•', max(2, strlen($phone) - 4)).substr($phone, -4);
    }
}

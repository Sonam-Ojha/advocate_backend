<?php

namespace App\Notifications\Account;

/** Tells a client that their advocate shared a document with them (Phase 06). */
class DocumentSharedNotification extends AccountNotification
{
    public function __construct(private readonly string $title, private readonly string $case) {}

    public function kind(): string
    {
        return 'documents.shared';
    }

    /**
     * @return array<string, string>
     */
    public function params(): array
    {
        return ['title' => $this->title, 'case' => $this->case];
    }
}

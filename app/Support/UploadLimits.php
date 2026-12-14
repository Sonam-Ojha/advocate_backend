<?php

namespace App\Support;

use App\Services\Platform\AppSettings;
use Throwable;

/**
 * Largest single upload per kind, in MB (Phase 19, D6). The app settings group `uploads` (console) wins over the config / `.env`
 * default; a broken settings store falls back to the default. An advocate's plan `upload_mb` still applies to documents (the
 * lower one wins, in DocumentFile / PlanLimits). `GET /config` returns all of them as `data.app.uploads`.
 */
final class UploadLimits
{
    public const KINDS = ['documents', 'chat', 'photo', 'verification', 'support'];

    public const MIN_MB = 1;

    public const MAX_MB = 100;

    private const CONFIG = [
        'documents' => 'legalworkspace.documents.max_upload_mb',
        'chat' => 'legalworkspace.messaging.max_upload_mb',
        'photo' => 'legalworkspace.network.photo_max_mb',
        'verification' => 'legalworkspace.people.verification.max_file_mb',
        'support' => 'legalworkspace.content.support.max_upload_mb',
    ];

    public static function mb(string $kind): int
    {
        try {
            $value = app(AppSettings::class)->storedValue('uploads.'.$kind);
        } catch (Throwable) {
            $value = null;
        }
        if (is_numeric($value)) {
            return max(self::MIN_MB, min(self::MAX_MB, (int) $value));
        }

        return self::default($kind);
    }

    public static function default(string $kind): int
    {
        return (int) config(self::CONFIG[$kind]);
    }

    /** @return array<string, int> kind => MB */
    public static function all(): array
    {
        $out = [];
        foreach (self::KINDS as $kind) {
            $out[$kind] = self::mb($kind);
        }

        return $out;
    }
}

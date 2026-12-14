<?php

namespace App\Rules;

use App\Support\UploadLimits;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * A file for a chat message or community post (Phase 14): the extension must be allowed, the real
 * content type must match it, images must decode and PDFs must start like a PDF. Sizes and types
 * come from config('legalworkspace.messaging'); `$scope` narrows the list (community: no audio). The size limit is
 * UploadLimits::mb('chat') (Phase 19 console setting).
 */
class ChatFile implements ValidationRule
{
    /** @param  'any'|'audio'|'community'  $scope */
    public function __construct(private readonly string $scope = 'any') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('documents.validation.file_invalid'));

            return;
        }

        $config = config('legalworkspace.messaging');
        $audio = $config['audio'];
        $types = match ($this->scope) {
            'audio' => array_intersect_key($config['types'], array_flip($audio)),
            'community' => array_diff_key($config['types'], array_flip($audio)),
            default => $config['types'],
        };
        $maxMb = UploadLimits::mb('chat');

        $extension = mb_strtolower($value->getClientOriginalExtension());
        if (! array_key_exists($extension, $types)) {
            $fail(__('documents.validation.type', ['types' => implode(', ', array_keys($types))]));

            return;
        }
        if ($value->getSize() <= 0) {
            $fail(__('documents.validation.empty'));

            return;
        }
        if ($value->getSize() > $maxMb * 1024 * 1024) {
            $fail(__('documents.validation.size', ['mb' => $maxMb]));

            return;
        }

        $mime = (string) $value->getMimeType();
        if (! in_array($mime, $types[$extension], true)) {
            $fail(__('documents.validation.content_mismatch'));

            return;
        }

        $path = $value->getRealPath();
        if (str_starts_with($mime, 'image/') && @getimagesize($path) === false) {
            $fail(__('documents.validation.content_mismatch'));

            return;
        }
        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($path, false, null, 0, 1024);
            if (! str_contains($head, '%PDF-')) {
                $fail(__('documents.validation.content_mismatch'));
            }
        }
    }

    public static function kindOf(string $extension): string
    {
        $extension = mb_strtolower($extension);

        return match (true) {
            in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) => 'image',
            in_array($extension, config('legalworkspace.messaging.audio'), true) => 'audio',
            default => 'document',
        };
    }
}

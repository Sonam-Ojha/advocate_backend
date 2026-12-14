<?php

namespace App\Rules;

use App\Support\UploadLimits;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * A support ticket attachment (Phase 16, group C): images or PDF only. The extension must be allowed, the real content type
 * must match it, images must decode and PDFs must start like a PDF. Types from config('legalworkspace.content.support'); the size
 * limit is UploadLimits::mb('support') (Phase 19 console setting).
 */
class SupportFile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('documents.validation.file_invalid'));

            return;
        }

        $config = config('legalworkspace.content.support');
        $types = (array) $config['types'];
        $maxMb = UploadLimits::mb('support');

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
}

<?php

namespace App\Rules;

use App\Support\UploadLimits;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * A verification document (Phase 16, D6): an allowed extension (PDF or image), a size within the limit and content that really
 * is that type (MIME from the bytes, a readable image, a PDF header). Types and size come from
 * config('legalworkspace.people.verification'); the size limit is UploadLimits::mb('verification') (Phase 19 console setting).
 */
class VerificationFile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('admin_people.validation.file_invalid'));

            return;
        }

        $config = config('legalworkspace.people.verification');
        $types = (array) $config['types'];
        $maxMb = UploadLimits::mb('verification');

        $extension = mb_strtolower($value->getClientOriginalExtension());
        if (! array_key_exists($extension, $types)) {
            $fail(__('admin_people.validation.file_type', ['types' => implode(', ', array_keys($types))]));

            return;
        }
        if ($value->getSize() <= 0 || $value->getSize() > $maxMb * 1024 * 1024) {
            $fail(__('admin_people.validation.file_size', ['mb' => $maxMb]));

            return;
        }

        $mime = (string) $value->getMimeType();
        if (! in_array($mime, $types[$extension], true)) {
            $fail(__('admin_people.validation.file_content'));

            return;
        }

        $path = (string) $value->getRealPath();
        if (str_starts_with($mime, 'image/') && @getimagesize($path) === false) {
            $fail(__('admin_people.validation.file_content'));

            return;
        }
        if ($mime === 'application/pdf' && ! str_contains((string) file_get_contents($path, false, null, 0, 1024), '%PDF-')) {
            $fail(__('admin_people.validation.file_content'));
        }
    }
}

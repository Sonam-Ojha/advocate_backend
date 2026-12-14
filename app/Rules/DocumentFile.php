<?php

namespace App\Rules;

use App\Enums\PlanLimit;
use App\Services\Billing\SubscriptionAccess;
use App\Support\UploadLimits;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * An uploaded document: an allowed extension, a size within the limit, and
 * content that really is that type (MIME from the file's bytes, a readable
 * image, a PDF header). SVG, HTML and executables are never accepted.
 *
 * With $imagesOnly (scanned pages) only JPEG, PNG and WebP are allowed.
 *
 * Phase 17 D3: for an advocate whose plan sets `upload_mb` (subscriptions enforced), the lower of that and the platform
 * limit applies.
 *
 * Phase 19 D6: the platform limit for documents is UploadLimits::mb('documents') (console setting, config default).
 */
class DocumentFile implements ValidationRule
{
    /** @var int|false|null plan upload limit in MB (false = not looked up yet) */
    private int|false|null $planMb = false;

    public function __construct(private readonly bool $imagesOnly = false) {}

    private function planUploadMb(): ?int
    {
        if ($this->planMb === false) {
            $user = request()->user();
            $state = $user !== null ? app(SubscriptionAccess::class)->for($user, false) : null;
            $this->planMb = $state !== null && $state->enforced && ! $state->readOnly ? $state->limit(PlanLimit::UploadMb) : null;
        }

        return $this->planMb;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('documents.validation.file_invalid'));

            return;
        }

        $config = config('legalworkspace.documents');
        $types = $this->imagesOnly
            ? array_intersect_key($config['types'], array_flip(['jpg', 'jpeg', 'png', 'webp']))
            : $config['types'];
        $maxMb = $this->imagesOnly ? (int) $config['scan_max_page_mb'] : UploadLimits::mb('documents');
        $planMb = $this->planUploadMb();
        if ($planMb !== null) {
            $maxMb = min($maxMb, $planMb);
        }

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

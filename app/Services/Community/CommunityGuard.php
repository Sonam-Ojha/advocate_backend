<?php

namespace App\Services\Community;

use App\Support\Api\ApiAbort;

/**
 * Keeps client and case details out of the public community (Phase 14). Text that looks like a CNR
 * number, an Indian mobile number or an email address is refused with `community_confidential`, and
 * the author must confirm that the post names no client. It is a safety net, not a guarantee: the
 * community guidelines remain the author's responsibility.
 */
class CommunityGuard
{
    /** CNR: 4 letters (state + district) + 12 digits, e.g. MHAU010012342019. */
    private const CNR = '/\b[A-Z]{4}\d{12}\b/i';

    private const MOBILE = '/(?<!\d)(?:\+?91[\s-]?|0)?[6-9]\d{4}[\s-]?\d{5}(?!\d)/';

    private const EMAIL = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';

    public function check(?string ...$texts): void
    {
        foreach ($texts as $text) {
            if ($text === null || $text === '') {
                continue;
            }
            foreach (['cnr' => self::CNR, 'phone' => self::MOBILE, 'email' => self::EMAIL] as $what => $pattern) {
                if (preg_match($pattern, $text) === 1) {
                    ApiAbort::with(__('community.errors.confidential_'.$what), 'community_confidential', 422, ['found' => $what]);
                }
            }
        }
    }

    /** Plain text: control characters removed (line breaks kept), trimmed, cut to the limit. */
    public function clean(?string $text, int $max): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim((string) preg_replace('/[^\P{C}\n\t]+/u', '', $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}

<?php

namespace Tests\Unit;

use Tests\TestCase;

/** Phase 14: English and Hindi chat, community and moderation messages keep identical keys and placeholders. */
class Phase14TranslationsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $messages
     * @return array<string, array<int, string>> key â†’ sorted placeholders
     */
    private function shape(array $messages, string $prefix = ''): array
    {
        $shape = [];
        foreach ($messages as $key => $value) {
            if (is_array($value)) {
                $shape += $this->shape($value, $prefix.$key.'.');

                continue;
            }
            preg_match_all('/:[a-z_]+/', (string) $value, $matches);
            $placeholders = array_values(array_unique($matches[0]));
            sort($placeholders);
            $shape[$prefix.$key] = $placeholders;
        }
        ksort($shape);

        return $shape;
    }

    public function test_chat_community_and_moderation_messages_have_the_same_keys_and_placeholders(): void
    {
        foreach (['chat', 'community', 'moderation'] as $file) {
            $english = $this->shape(require lang_path("en/{$file}.php"));
            $this->assertNotEmpty($english);
            $this->assertSame($english, $this->shape(require lang_path("hi/{$file}.php")), $file);
        }
        foreach (['messages', 'community', 'moderation'] as $group) {
            $this->assertSame(
                $this->shape((require lang_path('en/notifications.php'))[$group]),
                $this->shape((require lang_path('hi/notifications.php'))[$group]),
                $group,
            );
        }
        $this->assertNotSame(__('chat.errors.not_allowed', [], 'en'), __('chat.errors.not_allowed', [], 'hi'));
        $this->assertNotSame(__('community.errors.confidential_cnr', [], 'en'), __('community.errors.confidential_cnr', [], 'hi'));
    }

    public function test_message_push_previews_never_carry_the_text_or_the_case_title(): void
    {
        foreach (['en', 'hi'] as $locale) {
            foreach ((require lang_path("{$locale}/notifications.php"))['messages'] as $kind => $lines) {
                $this->assertStringNotContainsString(':case', $lines['title'].$lines['body'], "{$locale} {$kind}");
                $this->assertStringNotContainsString(':text', $lines['title'].$lines['body'], "{$locale} {$kind}");
            }
        }
    }
}

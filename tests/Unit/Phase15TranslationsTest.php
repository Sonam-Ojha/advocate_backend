<?php

namespace Tests\Unit;

use Tests\TestCase;

/** Phase 15: English and Hindi preference and search messages keep identical keys and placeholders. */
class Phase15TranslationsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $messages
     * @return array<string, array<int, string>> key → sorted placeholders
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

    public function test_preference_and_search_messages_have_the_same_keys_and_placeholders(): void
    {
        foreach (['preferences', 'search'] as $file) {
            $english = $this->shape(require lang_path("en/{$file}.php"));
            $this->assertNotEmpty($english);
            $this->assertSame($english, $this->shape(require lang_path("hi/{$file}.php")), $file);
        }
        $this->assertNotSame(__('preferences.errors.unknown_widget', [], 'en'), __('preferences.errors.unknown_widget', [], 'hi'));
        $this->assertNotSame(__('search.errors.query_required', [], 'en'), __('search.errors.query_required', [], 'hi'));
    }
}

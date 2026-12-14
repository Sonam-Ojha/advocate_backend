<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Phase 16: every application language file exists in English and Hindi with identical keys and placeholders (the Super Admin
 * console files, the notifications of the new modules and all earlier files).
 */
class Phase16TranslationsTest extends TestCase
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
                $shape += $value === [] ? [$prefix.$key => []] : $this->shape($value, $prefix.$key.'.');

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

    public function test_every_language_file_has_the_same_keys_and_placeholders_in_english_and_hindi(): void
    {
        // Laravel's own files (validation, auth, passwords, pagination) are partly translated on purpose and not compared.
        $framework = ['validation', 'auth', 'passwords', 'pagination'];
        $files = array_values(array_diff(array_map(fn (string $path) => basename($path, '.php'), glob(lang_path('en/*.php'))), $framework));
        $this->assertContains('admin', $files);
        foreach ($files as $file) {
            $this->assertFileExists(lang_path("hi/{$file}.php"), $file);
            $this->assertSame($this->shape(require lang_path("en/{$file}.php")), $this->shape(require lang_path("hi/{$file}.php")), $file);
        }
        $this->assertNotSame(__('admin.errors.reauth_required', [], 'en'), __('admin.errors.reauth_required', [], 'hi'));
    }
}

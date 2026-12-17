<?php

namespace App\Models;

use App\Enums\FontSizePreference;
use App\Enums\ThemePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Display and personalisation preferences of one user (Phase 15, D2). Read and changed only
 * through App\Services\Preferences\Preferences; the API returns a payload built there, never
 * this row. JSON columns hold registry keys only (null = the default).
 */
#[Fillable(['user_id', 'theme', 'font_size', 'dashboard', 'quick_actions', 'onboarding'])]
#[Hidden(['id', 'user_id'])]
class UserPreference extends Model
{
    /** A new row starts on the light theme (the product default; the column's own default is older). */
    protected $attributes = ['theme' => 'light'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'theme' => ThemePreference::class,
            'font_size' => FontSizePreference::class,
            'dashboard' => 'array',
            'quick_actions' => 'array',
            'onboarding' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Http\Requests\Account;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use Illuminate\Foundation\Http\FormRequest;

/** `{categories: {hearing_reminders: {push: true, email: false, ...}, ...}}`; in-app cannot be switched off. */
class NotificationPreferencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = ['categories' => ['required', 'array:'.implode(',', array_map(fn ($c) => $c->value, NotificationCategory::cases()))]];
        foreach (NotificationCategory::cases() as $category) {
            $rules["categories.{$category->value}"] = ['sometimes', 'array:'.implode(',', array_map(fn ($c) => $c->value, NotificationChannel::cases()))];
            foreach (NotificationChannel::cases() as $channel) {
                $rules["categories.{$category->value}.{$channel->value}"] = ['sometimes', 'boolean'];
            }
        }

        return $rules;
    }
}

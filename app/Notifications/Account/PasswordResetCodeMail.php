<?php

namespace App\Notifications\Account;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email with a password reset code to enter in the mobile app (#198). Sent synchronously and only through a mailer that delivers
 * (never the log mailer), so the code is not stored anywhere in plain text.
 */
class PasswordResetCodeMail extends Notification
{
    use Queueable;

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $code,
        private readonly int $minutes,
        private readonly string $language,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) config('legalworkspace.branding.app_name');
        $t = fn (string $key, array $replace = []) => __('auth_api.'.$key, $replace, $this->language);

        return (new MailMessage)
            ->subject($t('reset_code_subject', ['app' => $app]))
            ->line($t('reset_code_line', ['app' => $app]))
            ->line($this->code)
            ->line($t('reset_code_expiry', ['minutes' => $this->minutes]));
    }
}

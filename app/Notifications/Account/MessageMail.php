<?php

namespace App\Notifications\Account;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email form of a Notifier message (title + body already in the recipient's language). */
class MessageMail extends Notification
{
    public function __construct(private readonly string $title, private readonly string $body) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('legalworkspace.frontend.app_url'), '/');

        return (new MailMessage)
            ->subject($this->title)
            ->line($this->body)
            ->when($url !== '', fn (MailMessage $mail) => $mail->action((string) config('legalworkspace.branding.app_name'), $url));
    }
}

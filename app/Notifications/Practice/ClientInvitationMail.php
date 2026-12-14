<?php

namespace App\Notifications\Practice;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails a client portal invitation link (on-demand notification; the
 * client has no account yet). Sent in the client record's language.
 */
class ClientInvitationMail extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $clientName,
        private readonly string $practiceName,
        private readonly string $advocateName,
        private readonly string $link,
        private readonly DateTimeInterface $expiresAt,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) config('legalworkspace.branding.app_name');
        $params = ['client' => $this->clientName, 'advocate' => $this->advocateName, 'practice' => $this->practiceName, 'app' => $app];

        return (new MailMessage)
            ->subject(__('practice.invitation_mail.subject', $params))
            ->greeting(__('practice.invitation_mail.greeting', $params))
            ->line(__('practice.invitation_mail.intro', $params))
            ->action(__('practice.invitation_mail.action'), $this->link)
            ->line(__('practice.invitation_mail.expiry', ['date' => $this->expiresAt->format('d M Y')]))
            ->line(__('practice.invitation_mail.ignore'));
    }
}

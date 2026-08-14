<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Cooksy verification code')
            ->greeting('Welcome to Cooksy, '.$notifiable->name.'!')
            ->line('Use this code to verify that you own this email address:')
            ->line($this->code)
            ->line('The code expires in '.$this->expiresInMinutes.' minutes and can only be used once.')
            ->line('If you did not create a Cooksy account, you can safely ignore this email.');
    }
}

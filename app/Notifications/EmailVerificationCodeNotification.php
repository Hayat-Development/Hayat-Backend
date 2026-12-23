<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $expiresMinutes,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('رمز تأكيد بريدك في حياة')
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('رمز تأكيد بريدك الإلكتروني هو:')
            ->line($this->code)
            ->line("تنتهي صلاحية الرمز خلال {$this->expiresMinutes} دقائق.");
    }
}

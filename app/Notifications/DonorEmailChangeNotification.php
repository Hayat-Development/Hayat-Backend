<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DonorEmailChangeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly ?string $code = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->code === null) {
            return (new MailMessage)
                ->subject('طلب تغيير بريد حسابك في حياة')
                ->line('تم طلب تغيير البريد الإلكتروني لحسابك. إذا لم تطلب التغيير، ألغِ الطلب من ملفك الشخصي وغيّر كلمة المرور.');
        }

        return (new MailMessage)
            ->subject('تأكيد بريدك الجديد في حياة')
            ->line('رمز تأكيد البريد الجديد:')
            ->line($this->code)
            ->line('تنتهي صلاحية الرمز خلال '.config('hayat.email_verification.expires_minutes').' دقائق.');
    }
}

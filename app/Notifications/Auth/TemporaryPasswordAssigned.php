<?php

namespace App\Notifications\Auth;

use App\Models\User;
use App\Services\Auth\TemporaryPasswordReset;
use App\Services\Mail\QueuesMailNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class TemporaryPasswordAssigned extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable, QueuesMailNotification;

    public const SUBJECT = 'Clave temporal para cambiar tu contraseña del SGA';

    public function __construct(
        private string $token,
        #[\SensitiveParameter] private string $temporary,
        private Carbon $expires,
    ) {
        // sga_mail usa la misma base de datos. La clave y el trabajo cifrado se confirman juntos.
        $this->beforeCommit();
    }

    public function via(User $notifiable): array
    {
        return $this->mailChannels($notifiable);
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $channel === 'mail' && self::canDeliverPrivately() && $this->sameMailRecipient($notifiable)
            && app(TemporaryPasswordReset::class)->validFor($notifiable, $this->token);
    }

    public static function canDeliverPrivately(): bool
    {
        // El transporte de respaldo del SGA también puede escribir el mensaje completo en el log.
        $pending = [config('mail.default')];
        $checked = [];
        while ($pending) {
            $name = array_pop($pending);
            if (isset($checked[$name])) {
                continue;
            }
            $checked[$name] = true;
            $mailer = config('mail.mailers.'.$name);
            if (! $mailer || $mailer['transport'] === 'log') {
                return false;
            }
            $pending = array_merge($pending, $mailer['mailers'] ?? []);
        }

        return true;
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(self::SUBJECT)
            ->view('emails.auth.temporary-password', [
                'temporary' => $this->temporary,
                'expires' => cl_datetime($this->expires, 'd-m-Y \a \l\a\s H:i'),
                'changeUrl' => route('password.temporary.edit', [$notifiable->getKey(), $this->token]),
            ]);
    }
}

<?php

namespace App\Jobs;

use App\Models\WhatsAppDispatch;
use App\Models\SolicitudReemplazo;
use App\Services\WhatsApp\ReemplazoWhatsAppRecipients;
use App\Services\WhatsApp\ReemplazanteWhatsAppNotifier;
use App\Services\WhatsApp\WhatsAppClient;
use App\Services\WhatsApp\WhatsAppException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 60;

    public function __construct(public readonly string $dispatchId) {}

    public function backoff(): array
    {
        return [30, 90, 300, 900];
    }

    public function handle(WhatsAppClient $client): void
    {
        $dispatch = WhatsAppDispatch::find($this->dispatchId);
        if (!$dispatch || in_array($dispatch->status, ['sent', 'unknown', 'failed', 'cancelled'], true)) {
            return;
        }
        if (!config('whatsapp.enabled')) {
            $dispatch->finish('cancelled', 'disabled');
            return;
        }

        try {
            $eventPolicy = app(\App\Services\Notifications\NotificationEventPolicy::class);
            if (!$eventPolicy->enabled($dispatch->event_key, 'whatsapp')) {
                $dispatch->finish('cancelled', 'event_disabled');
                return;
            }
            $payload = $dispatch->payload;
            if (!$payload) {
                $dispatch->finish('failed', 'invalid_message');
                return;
            }
            if ($dispatch->event_key === \App\Services\Auth\WhatsAppAccountVerification::EVENT
                && ($payload['policy']['scope'] ?? '') !== 'account_verification') {
                $dispatch->finish('cancelled', 'invalid_policy');
                return;
            }
            if (isset($payload['policy'])) {
                $policy = $payload['policy'];
                if (isset($policy['user_id']) && !$eventPolicy->recipientAllowed($dispatch->event_key, (int) $policy['user_id'])) {
                    $dispatch->finish('cancelled', 'recipient_ineligible');
                    return;
                }
                if (($policy['scope'] ?? '') === 'reemplazante_ot') {
                    $error = app(ReemplazanteWhatsAppNotifier::class)->deliveryError($payload);
                    if ($error) {
                        $dispatch->finish('cancelled', $error);
                        return;
                    }
                } elseif (($policy['scope'] ?? '') === 'account_verification') {
                    if ($dispatch->event_key !== \App\Services\Auth\WhatsAppAccountVerification::EVENT) {
                        $dispatch->finish('cancelled', 'invalid_policy');
                        return;
                    }
                    $error = app(\App\Services\Auth\WhatsAppAccountVerification::class)->deliveryError($payload);
                    if ($error) {
                        $dispatch->finish('cancelled', $error);
                        return;
                    }
                } elseif (($policy['scope'] ?? '') === 'notification_event') {
                    if (!app(\App\Services\Notifications\NotificationWhatsAppRecipients::class)->stillEligible($policy, $payload['to'])) {
                        $dispatch->finish('cancelled', 'recipient_ineligible');
                        return;
                    }
                } elseif (($policy['scope'] ?? '') === 'reemplazos') {
                    if (!config('whatsapp.reemplazos.enabled')) {
                        $dispatch->finish('cancelled', 'event_disabled');
                        return;
                    }
                    $solicitud = SolicitudReemplazo::find($policy['solicitud_id'] ?? 0);
                    if (!$solicitud || $solicitud->estado !== ($policy['state'] ?? '')
                        || (!empty($policy['assigned']) && (int) $solicitud->derivada_a_user_id !== (int) ($policy['user_id'] ?? 0))) {
                        $dispatch->finish('cancelled', 'stage_changed');
                        return;
                    }
                    if (!app(ReemplazoWhatsAppRecipients::class)->stillEligible($policy, $payload['to'])) {
                        $dispatch->finish('cancelled', 'recipient_ineligible');
                        return;
                    }
                } else {
                    $dispatch->finish('cancelled', 'invalid_policy');
                    return;
                }
            }
            $dispatch->update(['status' => 'sending', 'error_code' => null]);
            $result = $client->request('POST', isset($payload['document']) ? 'messages/document' : 'messages',
                ['id' => $dispatch->id, 'to' => $payload['to'], 'text' => $payload['text']]
                + (isset($payload['document']) ? ['document' => $payload['document']] : []));
            if (($result['status'] ?? '') !== 'sent') {
                throw new WhatsAppException('delivery_unknown');
            }
            $dispatch->finish('sent');
        } catch (WhatsAppException $exception) {
            if ($exception->errorCode === 'delivery_unknown') {
                $dispatch->finish('unknown', 'delivery_unknown');
                return;
            }
            if (!$exception->retryable) {
                $dispatch->finish('failed', $exception->errorCode);
                return;
            }
            $dispatch->update(['status' => 'retrying', 'error_code' => $exception->errorCode]);
            // El puente confirma la desconexión antes del envío. Conservar el trabajo
            // y su identificador, con el mismo límite de intentos del worker.
            if ($exception->errorCode === 'disconnected' && $this->job && $this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1]);
                return;
            }
            throw $exception;
        } catch (Throwable) {
            throw new WhatsAppException('worker_error', true);
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Si el último intento perdió la respuesta, el servicio podría haber enviado.
        WhatsAppDispatch::whereKey($this->dispatchId)->whereNotIn('status', ['sent', 'unknown', 'failed', 'cancelled'])
            ->update(['status' => 'unknown', 'error_code' => 'retry_exhausted', 'payload' => null]);
    }
}

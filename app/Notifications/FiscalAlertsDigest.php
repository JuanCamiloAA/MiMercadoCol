<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * El aviso diario de facturacion electronica: lo que merece atencion en una empresa (rangos,
 * resoluciones, documentos con problemas o atascados). Lo manda `fiscal:alerts`.
 */
class FiscalAlertsDigest extends Notification
{
    use Queueable;

    /**
     * @param  list<array{key: string, tone: string, message: string, link: ?string}>  $alerts
     */
    public function __construct(public string $companyName, public array $alerts) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("Facturación electrónica de {$this->companyName}: hay algo por revisar")
            ->greeting('Hola:')
            ->line("Esto merece atención en la facturación electrónica de {$this->companyName}:");

        foreach ($this->alerts as $alert) {
            $message->line('• '.$alert['message']);
        }

        return $message
            ->action('Abrir facturación electrónica', url('/facturacion-electronica'))
            ->line('Te escribimos una vez al día mientras haya algo pendiente.');
    }
}

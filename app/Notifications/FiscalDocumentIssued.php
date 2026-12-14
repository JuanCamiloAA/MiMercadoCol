<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\FiscalDocument;
use App\Support\Money;
use App\Support\Uploads;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * El documento electronico aceptado, al correo del adquirente, con el PDF y el XML adjuntos. Solo
 * cuando el conector no lo envia por su cuenta. No va en cola: ya lo manda el trabajo de la cola
 * `fiscal`, y quien lo llama lo envuelve en `try`.
 */
class FiscalDocumentIssued extends Notification
{
    use Queueable;

    public function __construct(public FiscalDocument $document) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $document = $this->document;
        // Con el emisor de la plataforma tambien: sus facturas de membresia salen por aqui.
        $company = Company::withIssuer()->find($document->company_id);
        $issuer = $document->issuer['legal_name'] ?? $company?->legal_name ?? $company?->name ?? '';
        $buyer = trim((string) ($document->buyer['name'] ?? ''));

        $message = (new MailMessage)
            ->subject("{$document->typeLabel()} {$document->full_number} de {$issuer}")
            ->greeting($buyer !== '' ? "Hola, {$buyer}:" : 'Hola:')
            ->line("{$issuer} te envía la {$this->noun()} {$document->full_number}, por ".Money::format((int) $document->total).'.')
            ->line('El documento ya fue validado. Adjuntamos la representación gráfica (PDF) y el archivo electrónico (XML).');

        if ($document->cufe) {
            $message->line(($document->document_type === FiscalDocument::TYPE_INVOICE ? 'CUFE' : 'CUDE').": {$document->cufe}");
        }

        foreach (['pdf_path' => 'application/pdf', 'xml_path' => 'application/xml'] as $column => $mime) {
            $path = $document->{$column};

            if (! $path) {
                continue;
            }

            try {
                $content = Uploads::privateDisk()->get($path);
            } catch (Throwable) {
                $content = null;
            }

            if ($content) {
                $message->attachData($content, basename($path), ['mime' => $mime]);
            }
        }

        return $message;
    }

    protected function noun(): string
    {
        return mb_strtolower($this->document->typeLabel());
    }
}

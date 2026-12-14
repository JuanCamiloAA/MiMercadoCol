<?php

namespace App\Fiscal\Providers;

use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Lo comun de los conectores, igual que `AbstractGateway`: lo que no se ofrece, el saneado de lo
 * que se guarda y el cliente HTTP con tiempos de espera. Cada conector solo implementa lo que su
 * proveedor de verdad tiene.
 */
abstract class AbstractFiscalProvider implements FiscalProvider
{
    /** Claves que nunca se guardan en `payload` ni en los mensajes: llaves, firmas y certificados. */
    protected const SENSITIVE_KEYS = [
        'secret', 'secret_key', 'client_secret', 'api_key', 'apikey', 'token', 'access_token', 'refresh_token',
        'authorization', 'password', 'pass', 'pin', 'signature', 'sign', 'x-signature', 'x_signature', 'certificate',
        'certificado', 'cert', 'private_key', 'technical_key', 'clave_tecnica', 'software_pin', 'p12', 'pfx',
    ];

    public function mappings(): array
    {
        return [];
    }

    public function remoteOptions(FiscalProviderAccount $account, string $type): array
    {
        return [];
    }

    public function fetch(FiscalDocument $document, FiscalProviderAccount $account): ?ProviderResult
    {
        return null;
    }

    public function verifyWebhook(Request $request, FiscalProviderAccount $account): ?ProviderEvent
    {
        return null;
    }

    public function download(FiscalDocument $document, FiscalProviderAccount $account, string $format): ?string
    {
        throw $this->unsupported('la descarga de archivos');
    }

    public function email(FiscalDocument $document, FiscalProviderAccount $account, string $to): bool
    {
        throw $this->unsupported('el envío de correos');
    }

    public function numberingRanges(FiscalProviderAccount $account): array
    {
        throw $this->unsupported('traer las resoluciones');
    }

    public function webhookInstructions(): string
    {
        return 'Este proveedor no envía avisos: el sistema consulta el estado solo.';
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    /** Si el proveedor numera, por declaracion del conector o por ajuste de la cuenta. */
    public function numbersFor(FiscalProviderAccount $account): bool
    {
        return $this->supports(self::CAP_OWN_NUMBERING);
    }

    public function capabilitiesFor(FiscalProviderAccount $account): array
    {
        $capabilities = $this->capabilities();

        if ($this->numbersFor($account) && ! in_array(self::CAP_OWN_NUMBERING, $capabilities, true)) {
            $capabilities[] = self::CAP_OWN_NUMBERING;
        }

        return $capabilities;
    }

    public function supportsFor(FiscalProviderAccount $account, string $capability): bool
    {
        return in_array($capability, $this->capabilitiesFor($account), true);
    }

    protected function unsupported(string $what): FiscalProviderException
    {
        return new FiscalProviderException("{$this->label()} no ofrece {$what}.");
    }

    protected function http(int $timeout = 20): PendingRequest
    {
        return Http::acceptJson()->timeout($timeout)->connectTimeout(10);
    }

    /** El host del proveedor segun el ambiente de la cuenta, del config y nunca de un formulario. */
    protected function host(FiscalProviderAccount $account, string $configKey): string
    {
        $hosts = (array) config($configKey);

        return (string) ($hosts[$account->environment] ?? $hosts[FiscalProviderAccount::ENV_TESTING] ?? '');
    }

    /**
     * Lo que se guarda de una respuesta: sin llaves, firmas ni certificados, con los textos
     * recortados y sin nada que parezca una tarjeta.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function sanitize(array $data, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }

        $clean = [];
        $count = 0;

        foreach ($data as $key => $value) {
            if (++$count > 100) {
                break;
            }

            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::sanitize($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = mb_substr(preg_replace('/\b\d{13,19}\b/', '[oculto]', $value) ?? '', 0, 500);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /** Un mensaje del proveedor apto para guardar: corto y sin nada que parezca una llave. */
    public static function safeMessage(mixed $message, string $fallback): string
    {
        if (! is_string($message) || trim($message) === '') {
            return $fallback;
        }

        $clean = preg_replace('/\b(Bearer\s+)?[A-Za-z0-9_\-]{32,}\b/', '[llave]', $message) ?? $fallback;

        return mb_substr(trim($clean), 0, 300);
    }

    /**
     * Los mensajes de una respuesta, saneados.
     *
     * @return list<string>
     */
    protected function messagesFrom(mixed $messages): array
    {
        if (is_string($messages)) {
            $messages = [$messages];
        }

        if (! is_array($messages)) {
            return [];
        }

        $clean = [];

        foreach ($messages as $message) {
            if (is_array($message)) {
                $message = $message['message'] ?? $message['description'] ?? $message['text'] ?? null;
            }

            if (is_string($message) && trim($message) !== '') {
                $clean[] = self::safeMessage($message, '');
            }

            if (count($clean) >= 20) {
                break;
            }
        }

        return array_values(array_filter($clean));
    }
}

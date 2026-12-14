<?php

namespace App\Fiscal\Providers;

use App\Fiscal\CanonicalDocument;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Throwable;

/**
 * El conector generico (`generic`): para «cualquier proveedor». Manda el `CanonicalDocument` en
 * JSON, firmado, a la URL que configure la empresa, y entiende una respuesta estandar. Asi un
 * integrador conecta un proveedor sin conector propio con un servicio intermedio, sin tocar este
 * codigo. El contrato esta en `config/fiscal_generic.php`.
 *
 * La plataforma lo enciende a mano (no viene en `einvoicing.company_providers`) y la URL tiene que
 * ser `https` y publica: nunca una direccion de la red interna.
 */
class GenericApiProvider extends AbstractFiscalProvider
{
    public const PROVIDER = 'generic';

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Conector genérico por API';
    }

    public function description(): string
    {
        return 'Envía cada documento, firmado, al servicio de tu integrador, que habla con tu proveedor tecnológico. Útil cuando tu proveedor no tiene conector propio.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'base_url', 'label' => 'URL del servicio', 'secret' => false, 'required' => true, 'hint' => 'Empieza por https://. Te la da tu integrador.'],
            ['key' => 'secret', 'label' => 'Secreto para firmar', 'secret' => true, 'required' => true, 'hint' => 'Con él se firman los envíos y se verifican los avisos.'],
            ['key' => 'own_numbering', 'label' => 'El proveedor pone el número', 'secret' => false, 'required' => false, 'boolean' => true],
            ['key' => 'sends_email', 'label' => 'El proveedor le envía el correo al cliente', 'secret' => false, 'required' => false, 'boolean' => true],
            ['key' => 'provides_files', 'label' => 'El servicio entrega el PDF y el XML', 'secret' => false, 'required' => false, 'boolean' => true],
            ['key' => 'software_name', 'label' => 'Nombre del proveedor o del software', 'secret' => false, 'required' => true, 'hint' => 'Sale impreso en el tiquete.'],
            ['key' => 'software_nit', 'label' => 'NIT del proveedor', 'secret' => false, 'required' => false],
        ];
    }

    public function capabilities(): array
    {
        return [
            self::CAP_POS, self::CAP_INVOICE, self::CAP_CREDIT_NOTE, self::CAP_POS_ADJUSTMENT,
            self::CAP_SANDBOX, self::CAP_ASYNC, self::CAP_WEBHOOK,
        ];
    }

    /**
     * Lo que ofrece esta cuenta: los archivos y el correo dependen de lo que haga el servicio.
     *
     * @return list<string>
     */
    public function capabilitiesFor(FiscalProviderAccount $account): array
    {
        $capabilities = $this->capabilities();

        if ($account->flag('provides_files')) {
            $capabilities[] = self::CAP_PDF;
            $capabilities[] = self::CAP_XML;
        }

        if ($account->flag('sends_email')) {
            $capabilities[] = self::CAP_EMAIL;
        }

        if ($account->flag('own_numbering')) {
            $capabilities[] = self::CAP_OWN_NUMBERING;
        }

        return $capabilities;
    }

    public function numbersFor(FiscalProviderAccount $account): bool
    {
        return $account->flag('own_numbering');
    }

    public function softwareInfo(FiscalProviderAccount $account): array
    {
        return [
            'name' => $account->publicField('software_name') ?? $this->label(),
            'nit' => $account->publicField('software_nit'),
        ];
    }

    public function webhookInstructions(): string
    {
        return 'Dale esta URL a tu integrador: su servicio avisa aquí cuando el proveedor responde, con la misma firma de los envíos.';
    }

    public function test(FiscalProviderAccount $account): ProviderTestResult
    {
        $problem = $this->configurationProblem($account);

        if ($problem !== null) {
            return new ProviderTestResult(false, $problem);
        }

        // El contrato no tiene un «ping»: se consulta un documento que no existe. Un 404 firmado y
        // aceptado dice que el servicio responde y que el secreto sirve.
        try {
            $response = $this->signed($account, '')->get($this->url($account, '/documents/00000000-0000-0000-0000-000000000000'));
        } catch (Throwable) {
            return new ProviderTestResult(false, 'El servicio no respondió. Revisa la URL con tu integrador.');
        }

        return match (true) {
            in_array($response->status(), [200, 404], true) => new ProviderTestResult(true, 'El servicio respondió y aceptó la firma.'),
            in_array($response->status(), [401, 403], true) => new ProviderTestResult(false, 'El servicio rechazó la firma: revisa el secreto.'),
            default => new ProviderTestResult(false, "El servicio respondió con un error ({$response->status()})."),
        };
    }

    public function send(CanonicalDocument $document, FiscalProviderAccount $account): ProviderResult
    {
        $problem = $this->configurationProblem($account);

        if ($problem !== null) {
            return ProviderResult::error($problem, retryable: false);
        }

        $body = $document->toJson();

        try {
            $response = $this->signed($account, $body)
                ->withHeaders(['Idempotency-Key' => $document->idempotencyKey()])
                ->withBody($body, 'application/json')
                ->post($this->url($account, '/documents'));
        } catch (ConnectionException) {
            // Sin respuesta no se sabe si llego: se consulta antes de volver a mandarlo.
            return new ProviderResult(ProviderResult::PROCESSING, messages: ['El servicio no respondió a tiempo: se consultará el estado antes de reenviar.']);
        } catch (Throwable) {
            return ProviderResult::error('No se pudo enviar el documento al servicio.');
        }

        return $this->read($response, $account);
    }

    public function fetch(FiscalDocument $document, FiscalProviderAccount $account): ?ProviderResult
    {
        if ($this->configurationProblem($account) !== null) {
            return null;
        }

        try {
            $response = $this->signed($account, '')->get($this->url($account, '/documents/'.$document->uuid));
        } catch (Throwable) {
            return null;
        }

        if ($response->status() === 404) {
            return ProviderResult::notFound();
        }

        if (! $response->successful()) {
            return null;
        }

        return $this->read($response, $account);
    }

    public function verifyWebhook(Request $request, FiscalProviderAccount $account): ?ProviderEvent
    {
        $secret = $account->secretField('secret');
        $timestamp = (string) $request->header('X-Timestamp', '');
        $signature = (string) $request->header('X-Signature', '');

        if ($secret === null || ! ctype_digit($timestamp) || ! str_starts_with($signature, 'sha256=')) {
            return null;
        }

        if (abs(time() - (int) $timestamp) > (int) config('fiscal_generic.signature_tolerance', 300)) {
            return null;
        }

        $expected = 'sha256='.self::signature($timestamp, (string) $request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $uuid = $request->input('uuid');

        if (! is_string($uuid) || $uuid === '') {
            return new ProviderEvent(null, ignorable: true);
        }

        return new ProviderEvent($uuid, status: is_string($request->input('status')) ? $request->input('status') : null);
    }

    public function download(FiscalDocument $document, FiscalProviderAccount $account, string $format): ?string
    {
        if (! $account->flag('provides_files') || ! in_array($format, ['pdf', 'xml'], true)) {
            throw $this->unsupported('la descarga de archivos');
        }

        try {
            $response = $this->signed($account, '')->get($this->url($account, "/documents/{$document->uuid}/{$format}"));
        } catch (Throwable) {
            return null;
        }

        return $response->successful() && $response->body() !== '' ? $response->body() : null;
    }

    public function email(FiscalDocument $document, FiscalProviderAccount $account, string $to): bool
    {
        // El contrato no tiene reenvio: el servicio escribe al emitir (`sends_email`) y el
        // reenvio lo hace el sistema con su propio correo.
        return false;
    }

    /** `hex(hmac_sha256("{timestamp}.{cuerpo}", secret))`. Publico para las pruebas de contrato. */
    public static function signature(string $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Por que no se puede usar la cuenta, o null si esta bien. La URL tiene que ser `https` y no
     * apuntar a la red interna (una cuenta no puede usar el servidor para tocar servicios privados).
     */
    public function configurationProblem(FiscalProviderAccount $account): ?string
    {
        $url = $account->publicField('base_url');

        if ($url === null) {
            return 'Falta la URL del servicio.';
        }

        if ($account->secretField('secret') === null) {
            return 'Falta el secreto para firmar.';
        }

        return self::urlProblem($url);
    }

    public static function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])) {
            return 'La URL del servicio tiene que empezar por https://.';
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return 'La URL del servicio no puede apuntar a la red interna.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 'La URL del servicio no puede apuntar a la red interna.';
        }

        return null;
    }

    protected function signed(FiscalProviderAccount $account, string $body): \Illuminate\Http\Client\PendingRequest
    {
        $timestamp = (string) time();

        return $this->http((int) config('fiscal_generic.timeouts.response', 20))->withHeaders([
            'X-Timestamp' => $timestamp,
            'X-Signature' => 'sha256='.self::signature($timestamp, $body, (string) $account->secretField('secret')),
        ]);
    }

    protected function url(FiscalProviderAccount $account, string $path): string
    {
        return rtrim((string) $account->publicField('base_url'), '/').$path;
    }

    /** Lee la respuesta estandar del contrato. */
    protected function read(Response $response, FiscalProviderAccount $account): ProviderResult
    {
        $status = $response->status();
        $json = $response->json();
        $data = is_array($json) ? $json : [];
        $messages = $this->messagesFrom($data['messages'] ?? $data['message'] ?? null);

        if ($status === 408 || $status === 429 || $status >= 500) {
            return ProviderResult::error($messages[0] ?? "El servicio respondió con un error ({$status}). Se reintentará.", true, $status, $messages);
        }

        if ($status >= 400) {
            return new ProviderResult(ProviderResult::REJECTED, messages: $messages !== [] ? $messages : ["El servicio rechazó el documento ({$status})."], httpStatus: $status, raw: self::sanitize($data));
        }

        $result = $data['status'] ?? null;

        if (! in_array($result, [ProviderResult::ACCEPTED, ProviderResult::REJECTED, ProviderResult::PROCESSING], true)) {
            // No se entiende: se consulta antes de reenviar.
            return new ProviderResult(ProviderResult::PROCESSING, messages: ['La respuesta del servicio no se entendió: se consultará el estado.'], httpStatus: $status, raw: self::sanitize($data));
        }

        $ownNumbering = $this->numbersFor($account);

        try {
            $validatedAt = isset($data['validated_at']) && is_string($data['validated_at']) ? CarbonImmutable::parse($data['validated_at']) : null;
        } catch (Throwable) {
            $validatedAt = null;
        }

        return new ProviderResult(
            $result,
            prefix: $ownNumbering && isset($data['prefix']) && is_string($data['prefix']) ? mb_substr($data['prefix'], 0, 10) : null,
            number: $ownNumbering && isset($data['number']) && is_numeric($data['number']) ? (int) $data['number'] : null,
            cufe: isset($data['cufe']) && is_string($data['cufe']) ? mb_substr($data['cufe'], 0, 128) : null,
            qrPayload: isset($data['qr']) && is_string($data['qr']) ? mb_substr($data['qr'], 0, 2000) : null,
            providerDocumentId: isset($data['id']) && is_scalar($data['id']) ? mb_substr((string) $data['id'], 0, 120) : null,
            validatedAt: $validatedAt,
            messages: $messages,
            httpStatus: $status,
            raw: self::sanitize($data),
        );
    }
}

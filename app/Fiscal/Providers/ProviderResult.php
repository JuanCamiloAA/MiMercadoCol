<?php

namespace App\Fiscal\Providers;

use Carbon\CarbonImmutable;

/**
 * Lo que respondio el proveedor a un envio o a una relectura.
 *
 * - `accepted`: validado por la DIAN. Trae CUFE o CUDE, QR y, si numera el proveedor, el numero.
 * - `rejected`: el contenido no sirve; no se reintenta solo.
 * - `processing`: recibido y sin resultado todavia; lo siguiente es `fetch()`.
 * - `error`: falla tecnica. Con `retryable` se reintenta con espera; sin, queda con fallas.
 *
 * `notFound` (solo en `fetch()`): el proveedor dice que no lo tiene, y se reenvia con el mismo
 * numero.
 */
final class ProviderResult
{
    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const PROCESSING = 'processing';

    public const ERROR = 'error';

    /**
     * @param  list<string>  $messages
     * @param  array<mixed>  $raw  ya saneado
     */
    public function __construct(
        public readonly string $status,
        public readonly bool $retryable = false,
        public readonly ?string $prefix = null,
        public readonly ?int $number = null,
        public readonly ?string $cufe = null,
        public readonly ?string $qrPayload = null,
        public readonly ?string $providerDocumentId = null,
        public readonly ?CarbonImmutable $validatedAt = null,
        public readonly array $messages = [],
        public readonly ?int $httpStatus = null,
        public readonly array $raw = [],
        public readonly bool $notFound = false,
    ) {}

    /**
     * @param  list<string>  $messages
     */
    public static function error(string $message, bool $retryable = true, ?int $httpStatus = null, array $messages = []): self
    {
        return new self(self::ERROR, retryable: $retryable, messages: $messages !== [] ? $messages : [$message], httpStatus: $httpStatus);
    }

    public static function notFound(?int $httpStatus = 404): self
    {
        return new self(self::ERROR, retryable: true, messages: ['El proveedor no tiene el documento.'], httpStatus: $httpStatus, notFound: true);
    }

    public function isAccepted(): bool
    {
        return $this->status === self::ACCEPTED;
    }

    public function firstMessage(): ?string
    {
        return $this->messages[0] ?? null;
    }
}

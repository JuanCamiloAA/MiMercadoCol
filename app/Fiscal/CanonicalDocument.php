<?php

namespace App\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalMapping;

/**
 * El documento en el formato propio del sistema (esquema 1, anexo B del modulo). Es lo unico que
 * ven los conectores: traducen esto al formato de su proveedor, no consultan la base.
 *
 * Plata en COP entero. Las equivalencias con IDs del proveedor viajan aparte (`mapping()`), no en
 * el cuerpo.
 */
final class CanonicalDocument
{
    public const SCHEMA = 1;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array<string, string>>  $mappings  tipo => [clave local => valor remoto]
     */
    public function __construct(
        protected array $data,
        protected array $mappings = [],
    ) {}

    public static function fromModel(FiscalDocument $document): self
    {
        $document->loadMissing('lines');
        $issuedAt = $document->issued_at?->copy()->setTimezone('America/Bogota');

        $data = [
            'schema' => self::SCHEMA,
            'uuid' => $document->uuid,
            'revision' => (int) $document->revision,
            'environment' => $document->environment,
            'document_type' => $document->document_type,
            'test' => (bool) $document->is_test,
            'prefix' => $document->prefix,
            'number' => $document->number,
            'full_number' => $document->full_number,
            'issued_at' => $issuedAt?->format('Y-m-d\TH:i:sP'),
            'currency' => $document->currency,
            'payment_form' => $document->payment_form,
            'due_date' => $document->due_date?->toDateString(),
            'issuer' => $document->issuer ?? [],
            'buyer' => $document->buyer ?? [],
            'pos' => $document->pos,
            'lines' => $document->lines->map(fn (FiscalDocumentLine $line) => [
                'line' => $line->line_number,
                'code' => (string) $line->code,
                'code_scheme' => $line->code_scheme,
                'description' => $line->description,
                'unit' => $line->unit_code,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'unit_price_base' => round((float) $line->unit_price_base, 6),
                'gross_total' => $line->gross_total,
                'discount' => $line->discount,
                'discount_base' => $line->discount_base,
                'line_total' => $line->line_total,
                'base' => $line->base,
                'tax_total' => $line->tax_total,
                'vat_treatment' => $line->vat_treatment,
                'taxes' => $line->taxes ?? [],
            ])->values()->all(),
            'taxes' => $document->taxes ?? [],
            'totals' => [
                'subtotal' => $document->subtotal,
                'discount_total' => $document->discount_total,
                'tax_total' => $document->tax_total,
                'rounding_total' => $document->rounding_total,
                'total' => $document->total,
            ],
            'payments' => array_map(fn (array $payment) => [
                'means' => $payment['means'] ?? null,
                'name' => $payment['name'] ?? null,
                'kind' => $payment['kind'] ?? null,
                'amount' => (int) ($payment['amount'] ?? 0),
            ], $document->payments ?? []),
            'reference' => $document->reference,
            'correction' => $document->isNote() ? [
                'concept' => $document->correction_concept,
                'reason' => $document->correction_reason,
            ] : null,
        ];

        $mappings = [];

        if ($document->provider_account_id) {
            FiscalMapping::query()->withoutGlobalScopes()
                ->where('provider_account_id', $document->provider_account_id)
                ->get(['type', 'local_key', 'remote_value'])
                ->each(function (FiscalMapping $mapping) use (&$mappings) {
                    $mappings[$mapping->type][$mapping->local_key] = $mapping->remote_value;
                });
        }

        // Los medios configurados (id) se resuelven por equivalencia si el conector la pide.
        foreach ($document->payments ?? [] as $index => $payment) {
            if (isset($payment['payment_method_id'])) {
                $data['payments'][$index]['payment_method_id'] = (int) $payment['payment_method_id'];
            }
        }

        return new self($data, $mappings);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    public function uuid(): string
    {
        return (string) $this->data['uuid'];
    }

    public function revision(): int
    {
        return (int) $this->data['revision'];
    }

    public function idempotencyKey(): string
    {
        return $this->uuid().'-'.$this->revision();
    }

    public function documentType(): string
    {
        return (string) $this->data['document_type'];
    }

    /** El ID del proveedor para algo del sistema, si la empresa lo configuro. */
    public function mapping(string $type, string|int|null $localKey): ?string
    {
        if ($localKey === null) {
            return null;
        }

        return $this->mappings[$type][(string) $localKey] ?? null;
    }

    public function toJson(): string
    {
        return (string) json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}

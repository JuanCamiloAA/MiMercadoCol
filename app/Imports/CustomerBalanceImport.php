<?php

namespace App\Imports;

use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\StoreCreditMovement;
use App\Services\HistoricalSaleService;
use App\Services\Payments\PaymentMethodCatalog;
use App\Services\StoreCreditService;
use RuntimeException;

/**
 * Saldos iniciales de los clientes: lo que deben (cartera) y lo que tienen a favor.
 *
 * La cartera vive en las ventas a credito (`CreditService` suma `due_total`), asi que cada factura
 * pendiente entra como una venta a credito del dia de la factura, con una sola linea «Saldo inicial»
 * sin articulo y sin IVA: el impuesto ya se declaro en el sistema anterior y aqui no se vuelve a
 * contar. Se reconoce por el numero de la factura (`legacy_number`): si esa venta ya entro con el
 * historico de ventas, se omite y no se cobra dos veces.
 *
 * El saldo a favor entra por `StoreCreditService` como `opening`, uno por cliente: las filas del
 * mismo cliente se suman.
 */
class CustomerBalanceImport extends DocumentImport
{
    public const TYPE_OWES = 'debe';

    public const TYPE_IN_FAVOR = 'a_favor';

    public function module(): string
    {
        return 'customer_balances';
    }

    public function title(): string
    {
        return 'Saldos iniciales de clientes';
    }

    public function description(): string
    {
        return 'Facturas que los clientes deben (cartera) y saldos a favor que traen del sistema anterior.';
    }

    public function model(): string
    {
        return Sale::class;
    }

    public function columns(): array
    {
        return [
            'cliente' => 'Documento del cliente, ya importado en Clientes',
            'tipo' => 'debe (factura pendiente) o a_favor (saldo a favor)',
            'valor' => 'Lo que debe de esa factura, o el saldo a favor, en pesos',
            'documento' => 'Número de la factura en el sistema anterior; obligatorio cuando debe',
            'fecha' => 'Opcional: fecha de la factura, dd/mm/aaaa; vacío, hoy',
            'vencimiento' => 'Opcional: cuándo vence la factura o el saldo a favor, dd/mm/aaaa',
            'sede' => 'Opcional: código o nombre; vacío, la primera sede',
            'nota' => 'Opcional',
        ];
    }

    public function required(): array
    {
        return ['cliente', 'tipo', 'valor'];
    }

    public function example(): array
    {
        return ['1020304050', 'debe', '185000', 'FV-10234', '15/10/2026', '15/11/2026', '', ''];
    }

    public function notes(): array
    {
        return [
            'Cada factura que debe entra como una venta a crédito con una línea «Saldo inicial», sin IVA (ya se declaró en el sistema anterior).',
            'Si esa factura ya entró en Ventas (histórico) con su saldo pendiente, aquí se omite: no se cobra dos veces.',
            'Sin vencimiento, la factura vence según el plazo del cliente y el saldo a favor según Ajustes.',
            'El saldo a favor es uno por cliente: sus filas se suman. Al consumidor final no se le abona.',
        ];
    }

    public function documentKey(array $row, int $companyId): string
    {
        $type = $this->type($row);
        $customer = $this->text($row, 'cliente');

        return match ($type) {
            self::TYPE_IN_FAVOR => $customer === null ? '' : 'a_favor|'.$customer,
            // La factura se reconoce por su numero; sin numero la fila va sola y se rechaza.
            self::TYPE_OWES => ($document = $this->text($row, 'documento')) === null ? '' : 'debe|'.mb_strtolower($document),
            default => '',
        };
    }

    public function rowLabel(array $row): string
    {
        $type = $this->type($row) === self::TYPE_IN_FAVOR ? 'a favor' : $this->text($row, 'documento');

        return implode(' · ', array_filter([$this->text($row, 'cliente'), $type]));
    }

    public function storeDocument(array $lines, int $companyId): ?string
    {
        $first = reset($lines);
        $type = $this->type($first);

        if (! in_array($type, [self::TYPE_OWES, self::TYPE_IN_FAVOR], true)) {
            throw new RuntimeException('el tipo tiene que ser debe o a_favor');
        }

        return $type === self::TYPE_OWES
            ? $this->storeReceivable($lines, $companyId)
            : $this->storeCredit($lines, $companyId);
    }

    /**
     * @param  array<int, array<string, string|null>>  $lines
     */
    protected function storeReceivable(array $lines, int $companyId): ?string
    {
        $document = $this->header($lines, 'documento', 'número de factura');

        if ($document === null) {
            throw new RuntimeException('una factura que se debe necesita su número en documento');
        }

        if (count($lines) > 1) {
            throw new RuntimeException("la factura {$document} aparece en ".count($lines).' filas: va una sola vez con lo que se debe');
        }

        $existing = Sale::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('legacy_number', $document)->value('number');

        if ($existing) {
            return "la factura {$document} ya se importó (venta {$existing})";
        }

        $row = reset($lines);
        $customer = $this->customerFor($this->text($row, 'cliente'), $companyId);
        $amount = (int) $this->money($row, 'valor');

        if ($amount <= 0) {
            throw new RuntimeException('el valor tiene que ser mayor que cero');
        }

        $soldAt = $this->pastMoment($this->text($row, 'fecha'), 'fecha de la factura') ?? now()->toImmutable();
        $note = $this->text($row, 'nota');

        app(HistoricalSaleService::class)->record([
            'store' => $this->storeFor($this->text($row, 'sede'), $companyId),
            'customer' => $customer,
            'user' => $this->actor(),
            'sold_at' => $soldAt,
            'legacy_number' => $document,
            'note' => trim("Saldo inicial: factura {$document} del sistema anterior. ".($note ?? '')),
            'method' => app(PaymentMethodCatalog::class)->defaultFor($companyId, PaymentMethod::KIND_CREDIT),
            'due_total' => $amount,
            'due_date' => $this->moment($this->text($row, 'vencimiento'), 'fecha de vencimiento'),
            'lines' => [[
                'product' => null,
                'description' => "Saldo inicial — factura {$document}",
                'quantity' => 1,
                'unit_price' => $amount,
                'tax_rate' => 0,
                'discount' => 0,
                'unit_cost' => 0,
            ]],
        ]);

        return null;
    }

    /**
     * @param  array<int, array<string, string|null>>  $lines
     */
    protected function storeCredit(array $lines, int $companyId): ?string
    {
        $customer = $this->customerFor($this->text(reset($lines), 'cliente'), $companyId);

        $exists = StoreCreditMovement::query()
            ->withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->where('type', StoreCreditMovement::TYPE_OPENING)
            ->exists();

        if ($exists) {
            return "{$customer->name} ya tiene su saldo inicial a favor";
        }

        $total = 0;
        $documents = [];

        foreach ($lines as $line => $row) {
            $amount = (int) $this->money($row, 'valor');

            if ($amount <= 0) {
                throw new RuntimeException("la fila {$line} trae un valor que no es mayor que cero");
            }

            $total += $amount;

            if ($document = $this->text($row, 'documento')) {
                $documents[] = $document;
            }
        }

        $expiresAt = $this->moment($this->header($lines, 'vencimiento', 'vencimiento'), 'fecha de vencimiento');

        if ($expiresAt !== null && $expiresAt->endOfDay()->isPast()) {
            throw new RuntimeException('el saldo a favor ya venció ('.$expiresAt->format('d/m/Y').'): no hay nada que abonar');
        }

        app(StoreCreditService::class)->grant(
            $customer,
            $total,
            StoreCreditMovement::TYPE_OPENING,
            [],
            $this->actor(),
            'Saldo inicial a favor del sistema anterior'.($documents !== [] ? ' ('.implode(', ', $documents).')' : ''),
            $expiresAt,
        );

        return null;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    protected function type(array $row): ?string
    {
        $value = $this->text($row, 'tipo');

        if ($value === null) {
            return null;
        }

        $key = str_replace([' ', '-'], '_', $this->key($value));

        return match ($key) {
            'debe', 'deuda', 'cartera', 'pendiente' => self::TYPE_OWES,
            'a_favor', 'favor', 'saldo_a_favor' => self::TYPE_IN_FAVOR,
            default => $key,
        };
    }
}

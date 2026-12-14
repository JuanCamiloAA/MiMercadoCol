<?php

namespace App\Fiscal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Como va el IVA de un articulo, una familia o un servicio. Es un dato del articulo, no del modulo de
 * facturacion: el selector de IVA siempre lo muestra.
 *
 * Al 0 % la DIAN distingue dos cosas que la tarifa sola no dice: exento (lleva IVA, a tarifa cero) y
 * excluido (no lleva IVA). Una tarifa mayor que cero solo puede ser `taxed`.
 */
final class VatTreatment
{
    public const TAXED = 'taxed';

    public const EXEMPT = 'exempt';

    public const EXCLUDED = 'excluded';

    public const ALL = [self::TAXED, self::EXEMPT, self::EXCLUDED];

    /**
     * Las cuatro opciones del selector: la clave une tarifa y tratamiento.
     *
     * @var array<string, array{label: string, rate: int, treatment: string}>
     */
    public const OPTIONS = [
        '19' => ['label' => 'IVA 19 %', 'rate' => 19, 'treatment' => self::TAXED],
        '5' => ['label' => 'IVA 5 %', 'rate' => 5, 'treatment' => self::TAXED],
        'exempt' => ['label' => 'Exento (0 %)', 'rate' => 0, 'treatment' => self::EXEMPT],
        'excluded' => ['label' => 'Excluido', 'rate' => 0, 'treatment' => self::EXCLUDED],
    ];

    /**
     * El tratamiento que corresponde a una tarifa: con tarifa siempre `taxed`; al 0 %, lo que diga el
     * dato, y si no dice nada (o dice `taxed`), `exempt`, que es lo que el sistema hacia antes.
     */
    public static function normalize(float|int|string|null $rate, ?string $treatment): string
    {
        if ((float) $rate > 0) {
            return self::TAXED;
        }

        return in_array($treatment, [self::EXEMPT, self::EXCLUDED], true) ? $treatment : self::EXEMPT;
    }

    /**
     * El gancho `saving` de articulos, familias y servicios. Un modelo leido con columnas sueltas
     * (sin `tax_rate`, o sin `vat_treatment` y al 0 %) no se toca: adivinar ahi pisaria un excluido.
     */
    public static function apply(Model $model): void
    {
        $attributes = $model->getAttributes();

        if (! array_key_exists('tax_rate', $attributes)) {
            return;
        }

        if (! array_key_exists('vat_treatment', $attributes) && $model->exists && (float) $model->getAttribute('tax_rate') <= 0) {
            return;
        }

        $normalized = self::normalize($model->getAttribute('tax_rate'), $model->getAttribute('vat_treatment'));

        if ($model->getAttribute('vat_treatment') !== $normalized) {
            $model->setAttribute('vat_treatment', $normalized);
        }
    }

    /** La clave del selector para una tarifa y un tratamiento. */
    public static function optionKey(float|int|string|null $rate, ?string $treatment): string
    {
        $rate = (float) $rate;

        if ($rate > 0) {
            return (string) (int) round($rate);
        }

        return self::normalize($rate, $treatment);
    }

    /**
     * La columna `iva` de una importacion: `19`, `5`, `0`, `exento` o `excluido` (con o sin tilde,
     * con o sin «%»). Devuelve nulo si no la entiende.
     *
     * @return array{rate: int, treatment: string}|null
     */
    public static function fromImport(mixed $value): ?array
    {
        $text = mb_strtolower(trim((string) $value));
        $text = trim(str_replace(['%', 'iva'], '', $text));

        return match (true) {
            $text === '' => null,
            in_array($text, ['exento', 'exenta'], true) => ['rate' => 0, 'treatment' => self::EXEMPT],
            in_array($text, ['excluido', 'excluida'], true) => ['rate' => 0, 'treatment' => self::EXCLUDED],
            is_numeric(str_replace(',', '.', $text)) => [
                'rate' => (int) round((float) str_replace(',', '.', $text)),
                'treatment' => (float) str_replace(',', '.', $text) > 0 ? self::TAXED : self::EXEMPT,
            ],
            default => null,
        };
    }

    /** Lo que escribe la exportacion en la columna `iva`. */
    public static function forExport(float|int|string|null $rate, ?string $treatment): string
    {
        $rate = (float) $rate;

        if ($rate > 0) {
            return floor($rate) === $rate ? (string) (int) $rate : (string) $rate;
        }

        return self::normalize($rate, $treatment) === self::EXCLUDED ? 'excluido' : 'exento';
    }

    /**
     * La regla del formulario: el tratamiento es opcional (sin el, la tarifa decide como antes),
     * pero si viene tiene que casar con la tarifa.
     *
     * @return list<mixed>
     */
    public static function rule(): array
    {
        return ['nullable', 'string', 'in:'.implode(',', self::ALL)];
    }

    /**
     * Revisa la combinacion en el `after` de un FormRequest: una tarifa mayor que cero solo va con
     * `taxed`, y al 0 % el tratamiento es exento o excluido.
     */
    public static function check(Validator $validator, mixed $rate, mixed $treatment, string $key = 'vat_treatment'): void
    {
        if ($treatment === null || $treatment === '' || ! is_numeric($rate) || $validator->errors()->has($key)) {
            return;
        }

        if ((float) $rate > 0 && $treatment !== self::TAXED) {
            $validator->errors()->add($key, 'Un artículo con IVA del '.(float) $rate.' % no puede ser exento ni excluido.');
        }

        if ((float) $rate <= 0 && $treatment === self::TAXED) {
            $validator->errors()->add($key, 'Al 0 % elige si es exento o excluido.');
        }
    }

    /**
     * Para los selectores del panel.
     *
     * @return list<array{value: string, label: string, rate: int, treatment: string}>
     */
    public static function selectOptions(): array
    {
        $options = [];

        foreach (self::OPTIONS as $key => $option) {
            $options[] = ['value' => (string) $key, ...$option];
        }

        return $options;
    }
}

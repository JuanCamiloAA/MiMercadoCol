<?php

namespace App\Fiscal;

use App\Models\Product;

/**
 * Los codigos de la DIAN que usa la facturacion electronica, con sus etiquetas, en un solo lugar.
 * Llegan al navegador por props (`options()`): ningun `.tsx` los repite.
 *
 * Fuente: Anexo tecnico de factura electronica de venta 1.9 (tablas 13.2.1 tipos de documento,
 * 13.2.3 tipo de organizacion, 13.2.6.1 responsabilidades, 13.2.2 tributos, 13.3.4.1 formas y
 * 13.3.4.2 medios de pago, 13.2.4 conceptos de correccion) y UN/ECE Rec. 20 para las unidades.
 * Lo que no esta confirmado contra el anexo vigente queda en `UNCONFIRMED` con `// confirmar`, y
 * `FiscalActivation::checklist()` no deja activar mientras se use.
 */
final class DianCatalog
{
    /** Clave del sistema (`customers.document_type`) => codigo DIAN. Las claves no llevan tilde. */
    public const ID_TYPES = [
        'CC' => '13',
        'CE' => '22',
        'NIT' => '31',
        'PA' => '41',
        'TI' => '12',
        'RC' => '11',
        'TE' => '21',
        'DIE' => '42',
        'NITE' => '50',
        'NUIP' => '91',
        'PEP' => '47',
        'PPT' => '48',
    ];

    public const PERSON_LEGAL = 'legal';

    public const PERSON_NATURAL = 'natural';

    /** Tipo de organizacion juridica. */
    public const PERSON_TYPES = [self::PERSON_LEGAL => '1', self::PERSON_NATURAL => '2'];

    public const PERSON_TYPE_LABELS = [
        self::PERSON_LEGAL => 'Persona jurídica',
        self::PERSON_NATURAL => 'Persona natural',
    ];

    /** Responsabilidades fiscales (casilla 53 del RUT). */
    public const RESPONSIBILITIES = [
        'O-13' => 'Gran contribuyente',
        'O-15' => 'Autorretenedor',
        'O-23' => 'Agente de retención en el impuesto sobre las ventas',
        'O-47' => 'Régimen simple de tributación',
        'R-99-PN' => 'No aplica (otros)',
    ];

    public const TAX_VAT = '01';

    public const TAX_INC = '04';

    public const TAX_NONE = 'ZZ';

    public const TAXES = [
        self::TAX_VAT => 'IVA',
        self::TAX_INC => 'INC',
        self::TAX_NONE => 'No aplica',
    ];

    public const PAYMENT_FORMS = ['cash' => '1', 'credit' => '2'];

    public const PAYMENT_FORM_LABELS = ['cash' => 'Contado', 'credit' => 'Crédito'];

    public const PAYMENT_MEANS = [
        '10' => 'Efectivo',
        '42' => 'Consignación bancaria',
        '47' => 'Transferencia débito bancaria',
        '48' => 'Tarjeta crédito',
        '49' => 'Tarjeta débito',
        'ZZZ' => 'Acuerdo mutuo',
    ];

    /** Unidad del articulo (`Product::UNITS`) => codigo UN/ECE Rec. 20. */
    public const UNITS = [
        Product::UNIT_UNIT => '94',
        Product::UNIT_KG => 'KGM',
        Product::UNIT_G => 'GRM',
        Product::UNIT_L => 'LTR',
        Product::UNIT_PACK => 'PA', // confirmar: «paquete» puede ir como PA o PK segun el anexo vigente
    ];

    /** Lo que se servicio y las lineas sin articulo usan: unidad. */
    public const UNIT_DEFAULT = '94';

    /**
     * Codigos sin confirmar contra el anexo vigente. Mientras se usen, no se activa.
     *
     * @var array<string, list<string>>
     */
    public const UNCONFIRMED = [
        'units' => [Product::UNIT_PACK],
    ];

    public const CORRECTION_RETURN = '1';

    public const CORRECTION_CANCEL = '2';

    public const CORRECTION_DISCOUNT = '3';

    public const CORRECTION_PRICE = '4';

    /**
     * Conceptos de correccion por tipo de nota (tabla 13.2.4). La nota de ajuste del documento
     * equivalente POS usa la misma tabla que la nota credito.
     *
     * @var array<string, array<string, string>>
     */
    public const CORRECTION_CONCEPTS = [
        'credit_note' => [
            self::CORRECTION_RETURN => 'Devolución parcial de los bienes o no aceptación parcial del servicio',
            self::CORRECTION_CANCEL => 'Anulación de la factura electrónica',
            self::CORRECTION_DISCOUNT => 'Rebaja o descuento parcial o total',
            self::CORRECTION_PRICE => 'Ajuste de precio',
        ],
        'pos_adjustment' => [
            self::CORRECTION_RETURN => 'Devolución de parte de los bienes o no aceptación de parte del servicio',
            self::CORRECTION_CANCEL => 'Anulación del documento equivalente electrónico',
            self::CORRECTION_DISCOUNT => 'Rebaja o descuento parcial o total',
            self::CORRECTION_PRICE => 'Ajuste de precio',
        ],
    ];

    /** El adquirente que no se identifica. */
    public const FINAL_CONSUMER = [
        'id_type' => 'CC',
        'id_type_dian' => '13',
        'id_number' => '222222222222',
        'name' => 'Consumidor final',
    ];

    /** Pesos del digito de verificacion, de derecha a izquierda. */
    private const CHECK_WEIGHTS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    /**
     * El digito de verificacion de un NIT, con el algoritmo de la DIAN (modulo 11). Ignora lo que
     * no sea digito.
     */
    public static function checkDigit(string $nit): string
    {
        $digits = preg_replace('/\D/', '', $nit) ?? '';

        if ($digits === '' || strlen($digits) > count(self::CHECK_WEIGHTS)) {
            return '';
        }

        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $index => $digit) {
            $sum += (int) $digit * self::CHECK_WEIGHTS[$index];
        }

        $remainder = $sum % 11;

        return (string) ($remainder > 1 ? 11 - $remainder : $remainder);
    }

    /** Si el codigo de unidad de ese articulo esta confirmado. */
    public static function unitConfirmed(?string $unit): bool
    {
        return ! in_array($unit, self::UNCONFIRMED['units'], true);
    }

    public static function unitCode(?string $unit): string
    {
        return self::UNITS[$unit] ?? self::UNIT_DEFAULT;
    }

    /**
     * Un mapa `clave => etiqueta` como lista para un select.
     *
     * @param  array<string, string>  $map
     * @return list<array{value: string, label: string}>
     */
    public static function options(array $map): array
    {
        return array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($map), array_values($map));
    }

    /**
     * Todo lo que las pantallas necesitan para pintar los datos fiscales.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public static function forScreens(): array
    {
        return [
            'person_types' => self::options(self::PERSON_TYPE_LABELS),
            'responsibilities' => self::options(array_combine(
                array_keys(self::RESPONSIBILITIES),
                array_map(fn (string $code, string $label) => "{$code} · {$label}", array_keys(self::RESPONSIBILITIES), self::RESPONSIBILITIES),
            )),
            'payment_means' => self::options(array_combine(
                array_keys(self::PAYMENT_MEANS),
                array_map(fn (string $code, string $label) => "{$label} ({$code})", array_keys(self::PAYMENT_MEANS), self::PAYMENT_MEANS),
            )),
        ];
    }
}

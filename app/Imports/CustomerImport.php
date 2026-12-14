<?php

namespace App\Imports;

use App\Fiscal\DianCatalog;
use App\Models\Customer;
use App\Models\CustomerBalance;
use App\Models\DaneMunicipality;
use App\Services\Fiscal\FiscalBuyerRules;
use App\Services\PaymentTermService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CustomerImport extends MasterImport
{
    public function module(): string
    {
        return 'customers';
    }

    public function title(): string
    {
        return 'Importar clientes';
    }

    public function description(): string
    {
        return 'Se reconoce por el numero de documento; si ya existe, se actualizan sus datos.';
    }

    public function model(): string
    {
        return Customer::class;
    }

    public function columns(): array
    {
        return [
            'documento' => 'Numero de cedula o NIT, sin puntos',
            'tipo_documento' => implode(' / ', Customer::DOCUMENT_TYPES),
            'nombre' => 'Nombre completo',
            'telefono' => 'Opcional',
            'correo' => 'Necesario si va a entrar a la tienda en linea',
            'direccion' => 'Para los domicilios',
            'barrio' => 'Opcional',
            'cupo' => 'Cuanto se le fia, en pesos. 0 es sin credito',
            'plazo_dias' => 'Cuantos dias tiene para pagar',
            // Facturacion electronica: opcionales; vacias no cambian lo que la ficha ya tenga.
            'dv' => 'Dígito de verificación del NIT. Vacío se calcula',
            'tipo_persona' => 'natural / jurídica',
            'nombres' => 'Persona natural: nombres',
            'apellidos' => 'Persona natural: apellidos',
            'responsable_iva' => 'Sí / No',
            'responsabilidades' => 'Códigos del RUT separados por espacio (O-13 O-15 o R-99-PN)',
            'municipio_dane' => 'Código DANE de cinco dígitos (05001 es Medellín)',
            'codigo_postal' => 'Opcional',
            'correo_factura' => 'Si la factura va a otro correo',
        ];
    }

    public function aliases(): array
    {
        return [
            'digito_de_verificacion' => 'dv',
            'digito_verificacion' => 'dv',
            'responsable_de_iva' => 'responsable_iva',
            'municipio' => 'municipio_dane',
            'codigo_dane' => 'municipio_dane',
            'correo_de_factura' => 'correo_factura',
            'correo_para_la_factura' => 'correo_factura',
        ];
    }

    public function required(): array
    {
        return ['documento', 'nombre'];
    }

    public function example(): array
    {
        return ['43112233', 'CC', 'Luz Marina Agudelo', '3123334455', 'luzma@correo.co', 'Calle 30 # 65-12', 'Laureles', '300000', '15', '', 'natural', 'Luz Marina', 'Agudelo', 'No', 'R-99-PN', '05001', '050031', ''];
    }

    public function notes(): array
    {
        return [
            'Un cupo mayor que cero habilita el credito; en cero el cliente paga de contado.',
            'La importacion no crea contrasenas: el cliente las define al registrarse en la tienda.',
            'Las columnas de facturación electrónica son opcionales: una celda vacía no borra lo que el cliente ya tenga, y una que no cumpla la regla de la DIAN rechaza la fila con su motivo.',
        ];
    }

    public function existing(array $row, int $companyId): ?Model
    {
        return Customer::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('document_number', $this->text($row, 'documento'))
            ->first();
    }

    public function payload(array $row, int $companyId): ?array
    {
        $type = mb_strtoupper((string) $this->text($row, 'tipo_documento'));
        $limit = $this->integer($row, 'cupo');
        $type = in_array($type, Customer::DOCUMENT_TYPES, true) ? $type : 'CC';

        return [
            ...$this->fiscalPayload($row, $type),
            'document_number' => $this->text($row, 'documento'),
            'document_type' => $type,
            'name' => $this->text($row, 'nombre'),
            'phone' => $this->text($row, 'telefono'),
            'email' => $this->text($row, 'correo'),
            'address' => $this->text($row, 'direccion'),
            'neighborhood' => $this->text($row, 'barrio'),
            'credit_limit' => $limit,
            'credit_term_days' => $this->integer($row, 'plazo_dias'),
            // El plazo con esos dias, si la empresa lo tiene; si no, queda el numero solo.
            'payment_term_id' => $limit > 0 ? app(PaymentTermService::class)->forDays($companyId, (int) $this->integer($row, 'plazo_dias'))?->id : null,
            'credit_enabled' => $limit > 0,
            'is_active' => true,
        ];
    }

    /**
     * Los datos de facturacion de la fila. Solo entra lo que trae valor, asi un archivo viejo (o una
     * celda vacia) no le borra a nadie lo que ya tenia. Lo que viene se valida como en la ficha.
     *
     * @param  array<string, string|null>  $row
     * @return array<string, mixed>
     */
    protected function fiscalPayload(array $row, string $type): array
    {
        $data = [];
        $number = (string) $this->text($row, 'documento');

        if ($type === 'NIT') {
            $digits = FiscalBuyerRules::nitDigits($number);
            $expected = $digits !== '' ? DianCatalog::checkDigit($digits) : '';
            $digit = $this->text($row, 'dv');

            if ($digit !== null && $digit !== $expected) {
                throw new \RuntimeException("el DV {$digit} no corresponde al NIT {$digits} (es {$expected})");
            }

            if ($expected !== '') {
                $data['check_digit'] = $expected;
            }
        }

        $person = $this->text($row, 'tipo_persona');

        if ($person !== null) {
            $data['person_type'] = match (Str::of($person)->lower()->ascii()->trim()->value()) {
                'natural', 'persona natural', '2' => DianCatalog::PERSON_NATURAL,
                'juridica', 'persona juridica', 'legal', '1' => DianCatalog::PERSON_LEGAL,
                default => throw new \RuntimeException("tipo_persona «{$person}» no se reconoce: natural o jurídica"),
            };
        }

        foreach (['nombres' => 'first_names', 'apellidos' => 'last_names', 'codigo_postal' => 'postal_code'] as $column => $attribute) {
            if (($value = $this->text($row, $column)) !== null) {
                $data[$attribute] = $value;
            }
        }

        if ($this->text($row, 'responsable_iva') !== null) {
            $data['vat_responsible'] = $this->boolean($row, 'responsable_iva');
        }

        if (($list = $this->text($row, 'responsabilidades')) !== null) {
            $codes = array_values(array_unique(array_filter(array_map(fn (string $code) => mb_strtoupper(trim($code)), preg_split('/[\s;,|]+/', $list) ?: []))));
            $unknown = array_diff($codes, array_keys(DianCatalog::RESPONSIBILITIES));

            if ($unknown !== []) {
                throw new \RuntimeException('responsabilidad desconocida: '.implode(', ', $unknown));
            }

            $data['responsibilities'] = $codes;
        }

        if (($municipality = $this->text($row, 'municipio_dane')) !== null) {
            // Excel se come el cero de la izquierda: 5001 es 05001.
            $code = str_pad(preg_replace('/\D/', '', $municipality) ?? '', 5, '0', STR_PAD_LEFT);

            if (! DaneMunicipality::known($code)) {
                throw new \RuntimeException("el municipio {$municipality} no está en la lista del DANE");
            }

            $data['municipality_code'] = $code;
        }

        if (($email = $this->text($row, 'correo_factura')) !== null) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException("correo_factura «{$email}» no es un correo");
            }

            $data['invoice_email'] = $email;
        }

        return $data;
    }

    /** Sin su fila de saldo el cliente no aparece en cartera. */
    public function created(Model $record): void
    {
        CustomerBalance::query()->firstOrCreate(
            ['customer_id' => $record->getKey()],
            ['balance' => 0, 'overdue_balance' => 0],
        );
    }
}

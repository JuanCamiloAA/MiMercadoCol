<?php

namespace App\Imports;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Catalog\ProductNormalizer;
use App\Services\Payments\PaymentMethodCatalog;
use App\Services\WarehouseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Importacion de documentos con movimiento: inventario inicial, saldos, ventas, devoluciones y
 * ordenes de compra que traia la empresa de su sistema anterior.
 *
 * A diferencia de una maestra, un documento ocupa varias filas (una por renglon) y entra entero o
 * no entra: `MasterImportService` junta las filas con la misma `documentKey()` y le entrega el
 * grupo a `storeDocument()` dentro de su propio punto de guardado. Lo que es del documento y no del
 * renglon (fecha, cliente, sede…) se toma de la primera fila que lo traiga; otra fila que diga algo
 * distinto tumba el documento con su motivo (`header()`).
 *
 * Ninguno se actualiza: un documento que ya entro se omite con «ya se importó», asi volver a subir
 * el mismo archivo no duplica nada.
 */
abstract class DocumentImport extends MasterImport
{
    /** Las dos columnas con que se nombra un articulo: basta una (`eitherOf()`). */
    public const PRODUCT_COLUMNS = ['sku', 'codigo_barras'];

    /** Llave que junta las filas de un mismo documento. Vacia: la fila va sola. */
    abstract public function documentKey(array $row, int $companyId): string;

    /** Como llegan las columnas del articulo desde otros sistemas. */
    public function aliases(): array
    {
        return [
            'codigo' => 'sku',
            'codigo_articulo' => 'sku',
            'codigo_del_articulo' => 'sku',
            'referencia' => 'sku',
            'codigo_de_barras' => 'codigo_barras',
            'ean' => 'codigo_barras',
        ];
    }

    /**
     * Guarda el documento. Devuelve `null` si entro, o el motivo por el que se omite (ya existia).
     * Lo que no se pueda guardar se lanza con un mensaje para la persona.
     *
     * @param  array<int, array<string, string|null>>  $lines  filas del documento, por numero de linea del archivo
     */
    abstract public function storeDocument(array $lines, int $companyId): ?string;

    /**
     * Columnas obligatorias que son del documento y no del renglon (la fecha, el proveedor): basta
     * con que una fila del documento las traiga. Las demas de `required()` van en cada fila.
     *
     * @return list<string>
     */
    public function headerColumns(): array
    {
        return [];
    }

    /**
     * Como se nombra el documento en la vista previa.
     *
     * @param  array<int, array<string, string|null>>  $lines
     */
    public function documentLabel(array $lines): string
    {
        $label = $this->rowLabel(reset($lines) ?: []);

        return count($lines) > 1 ? $label.' ('.count($lines).' renglones)' : $label;
    }

    // Lo de maestra no aplica: el documento lo guarda `storeDocument`.

    public function existing(array $row, int $companyId): ?Model
    {
        return null;
    }

    public function payload(array $row, int $companyId): ?array
    {
        return null;
    }

    public function allowsUpdate(): bool
    {
        return false;
    }

    // ---------------------------------------------------------------------------------------------
    // Lo comun del documento.

    /**
     * El valor de una columna del documento: el de la primera fila que lo traiga. Otra fila con un
     * valor distinto no se adivina: se rechaza el documento.
     *
     * @param  array<int, array<string, string|null>>  $lines
     */
    protected function header(array $lines, string $column, string $label): ?string
    {
        $value = null;
        $firstLine = null;

        foreach ($lines as $line => $row) {
            $current = $this->text($row, $column);

            if ($current === null) {
                continue;
            }

            if ($value === null) {
                $value = $current;
                $firstLine = $line;

                continue;
            }

            if (mb_strtolower($current) !== mb_strtolower($value)) {
                throw new RuntimeException("la fila {$line} no coincide con la fila {$firstLine} en {$label} ({$current} y {$value})");
            }
        }

        return $value;
    }

    /** Quien importa: queda como quien registro cada documento. */
    protected function actor(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User ? $user : null;
    }

    // ---------------------------------------------------------------------------------------------
    // Busquedas dentro de la empresa destino. Todas con `withoutGlobalScopes()` y la empresa a mano.

    protected function storeFor(?string $value, int $companyId): Store
    {
        if ($value !== null) {
            $store = Store::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where(fn ($query) => $query->where('code', mb_strtoupper($value))->orWhere('name', $value))
                ->first();

            if (! $store) {
                throw new RuntimeException("no encuentro la sede «{$value}»");
            }

            return $store;
        }

        $id = $this->fallbackStoreId($companyId);

        if (! $id) {
            throw new RuntimeException('la empresa no tiene ninguna sede');
        }

        return Store::query()->withoutGlobalScopes()->findOrFail($id);
    }

    /** La bodega por nombre o codigo dentro de la sede; sin decir, la de recibo. */
    protected function warehouseFor(Store $store, ?string $value): Warehouse
    {
        $warehouses = app(WarehouseService::class);

        if ($value === null) {
            return $warehouses->receivingDefaultFor($store->id);
        }

        $key = $this->key($value);
        $warehouse = $warehouses->forStore($store->id)->first(
            fn (Warehouse $warehouse) => $this->key($warehouse->name) === $key || ($warehouse->code && $this->key($warehouse->code) === $key)
        );

        if (! $warehouse) {
            throw new RuntimeException("la sede {$store->name} no tiene una bodega activa llamada «{$value}»");
        }

        return $warehouse;
    }

    /**
     * El articulo de la fila, por `sku` o por `codigo_barras` (basta uno). Con los dos, tienen que
     * ser del mismo articulo. Tambien los inactivos: el historico los nombra.
     *
     * Cada columna mira primero lo suyo y despues lo otro, porque en el sistema anterior el codigo
     * interno a veces es el mismo de barras y al reves.
     *
     * @param  array<string, string|null>  $row
     */
    protected function productFromRow(array $row, int $companyId, bool $onlyActive = false): Product
    {
        $sku = $this->text($row, 'sku');
        $barcode = $this->text($row, 'codigo_barras');

        if ($sku === null && $barcode === null) {
            throw new RuntimeException('falta sku o codigo_barras');
        }

        $bySku = $sku !== null ? ($this->productBySku($sku, $companyId) ?? $this->productByBarcode($sku, $companyId)) : null;

        if ($sku !== null && ! $bySku) {
            throw new RuntimeException("no encuentro el artículo con SKU «{$sku}»: impórtalo primero en Artículos");
        }

        $byBarcode = $barcode !== null ? ($this->productByBarcode($barcode, $companyId) ?? $this->productBySku($barcode, $companyId)) : null;

        if ($barcode !== null && ! $byBarcode) {
            throw new RuntimeException("no encuentro el artículo con código de barras «{$barcode}»: impórtalo primero en Artículos");
        }

        if ($bySku && $byBarcode && $bySku->id !== $byBarcode->id) {
            throw new RuntimeException("el SKU «{$sku}» es de {$bySku->name} y el código de barras «{$barcode}» es de {$byBarcode->name}");
        }

        /** @var Product $product */
        $product = $bySku ?? $byBarcode;

        if ($onlyActive && ! $product->is_active) {
            throw new RuntimeException("el artículo {$product->name} está inactivo");
        }

        return $product;
    }

    protected function productBySku(string $sku, int $companyId): ?Product
    {
        return Product::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('sku', $sku)->first();
    }

    /**
     * Por codigo de barras, perdonando lo que le hace Excel: los ceros de la izquierda que se come al
     * tratarlo como numero, y el UPC de doce digitos que el catalogo guarda como EAN-13. Una
     * notacion cientifica (7,7E+12) ya perdio digitos: no se adivina.
     */
    protected function productByBarcode(string $code, int $companyId): ?Product
    {
        $raw = preg_replace('/\s+/', '', trim($code, " \t'\"")) ?? '';

        if (preg_match('/^\d+([.,]\d+)?E\+?\d+$/i', $raw)) {
            throw new RuntimeException("el código de barras «{$code}» llegó en notación científica: en Excel formatea esa columna como texto");
        }

        $normalizer = app(ProductNormalizer::class);
        $candidates = [$raw];

        if ($ean = $normalizer->ean($raw)) {
            $candidates[] = $ean;
        }

        // Excel guarda 0036000291452 como 36000291452: rellenar con ceros no cambia el digito de
        // verificacion, asi que si el relleno es un GTIN valido es el mismo codigo.
        if (ctype_digit($raw) && strlen($raw) < 13) {
            $padded = str_pad($raw, 13, '0', STR_PAD_LEFT);

            if ($normalizer->hasValidCheckDigit($padded)) {
                $candidates[] = $padded;
                $candidates[] = substr($padded, 1);
            }
        }

        return Product::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('barcode', array_values(array_unique($candidates)))
            ->orderByRaw('barcode = ? DESC', [$raw])
            ->first();
    }

    protected function customerFor(?string $document, int $companyId): ?Customer
    {
        if ($document === null) {
            return null;
        }

        $customer = Customer::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('document_number', $document)
            ->first();

        if (! $customer) {
            throw new RuntimeException("no encuentro el cliente con documento {$document}: impórtalo primero en Clientes");
        }

        return $customer;
    }

    /** Por NIT (sin puntos, espacios ni guiones) o por nombre exacto. */
    protected function supplierFor(string $value, int $companyId): Supplier
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        $supplier = Supplier::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get()
            ->first(fn (Supplier $supplier) => ($digits !== '' && preg_replace('/\D+/', '', (string) $supplier->tax_id) === $digits)
                || $this->key($supplier->name) === $this->key($value));

        if (! $supplier) {
            throw new RuntimeException("no encuentro el proveedor «{$value}»: impórtalo primero en Proveedores");
        }

        return $supplier;
    }

    /** Palabras con que llega un medio cuando no es el nombre de uno configurado. */
    protected const METHOD_WORDS = [
        'efectivo' => PaymentMethod::KIND_CASH,
        'contado' => PaymentMethod::KIND_CASH,
        'tarjeta' => PaymentMethod::KIND_CARD,
        'datafono' => PaymentMethod::KIND_CARD,
        'transferencia' => PaymentMethod::KIND_TRANSFER,
        'credito' => PaymentMethod::KIND_CREDIT,
        'otro' => PaymentMethod::KIND_OTHER,
    ];

    /**
     * El medio por el nombre que tiene en la empresa (Nequi, Daviplata…) o por la palabra del tipo
     * (efectivo, tarjeta, transferencia, credito). Vacio: efectivo.
     */
    protected function paymentMethodFor(?string $value, int $companyId): PaymentMethod
    {
        $catalog = app(PaymentMethodCatalog::class);

        if ($value === null) {
            return $catalog->defaultFor($companyId, PaymentMethod::KIND_CASH);
        }

        $key = $this->key($value);

        $named = PaymentMethod::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get()
            ->first(fn (PaymentMethod $method) => $this->key($method->name) === $key);

        if ($named) {
            return $named;
        }

        $kind = self::METHOD_WORDS[$key] ?? null;

        if ($kind === null) {
            throw new RuntimeException("no reconozco el medio de pago «{$value}»: usa el nombre de uno configurado o efectivo, tarjeta, transferencia, crédito");
        }

        return $catalog->defaultFor($companyId, $kind);
    }

    // ---------------------------------------------------------------------------------------------
    // Lectores de celda propios de los documentos.

    /**
     * Cantidad con decimales: «2,5» y «2.5» son dos y medio; «1.250» y «1.250,5», mil doscientos
     * cincuenta (el punto con tres cifras detras es de miles, como lo escribe Excel en Colombia).
     *
     * @param  array<string, string|null>  $row
     */
    protected function decimal(array $row, string $key): ?float
    {
        return $this->number($this->text($row, $key), $key);
    }

    /**
     * Pesos enteros, o null si la celda esta vacia.
     *
     * @param  array<string, string|null>  $row
     */
    protected function money(array $row, string $key): ?int
    {
        return $this->pesos($this->text($row, $key), $key);
    }

    /** Lo mismo que `money()`, para un valor que ya salio de `header()`. */
    protected function pesos(?string $value, string $label): ?int
    {
        $number = $this->number($value, $label);

        return $number === null ? null : (int) round($number);
    }

    protected function number(?string $value, string $label): ?float
    {
        if ($value === null) {
            return null;
        }

        $clean = str_replace([' ', '$'], '', $value);

        if (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', str_replace('.', '', $clean));
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $clean)) {
            $clean = str_replace('.', '', $clean);
        }

        if (! is_numeric($clean)) {
            throw new RuntimeException("«{$value}» no es un número ({$label})");
        }

        return round((float) $clean, 3);
    }

    /**
     * Fecha con hora opcional, en la hora de Bogota: «31/10/2026», «31/10/2026 14:30», «2026-10-31».
     * Una fecha que no existe (31/02) se rechaza en vez de correrse al mes siguiente.
     */
    protected function moment(?string $value, string $label): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        $formats = ['d/m/Y H:i:s', 'd/m/Y H:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'd/m/Y', 'Y-m-d', 'd-m-Y'];

        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $value, new \DateTimeZone(config('app.timezone')));
            $errors = \DateTimeImmutable::getLastErrors();

            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return CarbonImmutable::instance($parsed);
            }
        }

        throw new RuntimeException("«{$value}» no es una fecha válida para {$label} (usa dd/mm/aaaa)");
    }

    /** Una fecha que ya paso: lo que se importa ocurrio en el sistema anterior. */
    protected function pastMoment(?string $value, string $label): ?CarbonImmutable
    {
        $moment = $this->moment($value, $label);

        if ($moment !== null && $moment->isAfter(now())) {
            throw new RuntimeException("la {$label} ({$value}) todavía no ha llegado");
        }

        return $moment;
    }

    /** Para comparar nombres: sin tildes, sin mayusculas y sin espacios de sobra. */
    protected function key(string $value): string
    {
        return preg_replace('/\s+/', ' ', Str::ascii(mb_strtolower(trim($value)))) ?? '';
    }
}

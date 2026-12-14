<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una equivalencia entre algo del sistema y su ID en el proveedor (el medio de pago «Nequi» es el
 * `17` en el software contable, la sede Centro es el centro de costo `002`...). Solo se usan si el
 * conector las pide en `mappings()`: asi se conecta un software que exige sus propios IDs sin
 * quemarlos en el codigo.
 */
class FiscalMapping extends Model
{
    use BelongsToCompany;

    public const TYPE_PAYMENT_METHOD = 'payment_method';

    public const TYPE_TAX = 'tax';

    public const TYPE_STORE = 'store';

    public const TYPE_REGISTER = 'register';

    public const TYPE_USER = 'user';

    public const TYPE_DOCUMENT_TYPE = 'document_type';

    public const TYPE_UNIT = 'unit';

    public const TYPES = [
        self::TYPE_PAYMENT_METHOD, self::TYPE_TAX, self::TYPE_STORE, self::TYPE_REGISTER, self::TYPE_USER,
        self::TYPE_DOCUMENT_TYPE, self::TYPE_UNIT,
    ];

    protected $fillable = ['company_id', 'provider_account_id', 'type', 'local_key', 'remote_value', 'remote_label'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FiscalProviderAccount::class, 'provider_account_id');
    }
}

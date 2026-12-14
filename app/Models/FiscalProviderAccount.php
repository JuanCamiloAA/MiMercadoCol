<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * La cuenta de una empresa en su proveedor tecnologico de facturacion electronica (o en el
 * conector de prueba). Calcada de `PaymentGatewayAccount`.
 *
 * Se usa una por ambiente (`is_current`); lo hace cumplir `FiscalActivation::useAccount()`, no un
 * indice. Cada documento queda amarrado a la cuenta con que nacio, asi que una cuenta con
 * documentos no se borra: se deja de usar.
 *
 * Las llaves secretas viven en `secret_fields`, cifradas en reposo, y nunca viajan al navegador:
 * para mostrarlas, `maskedSecrets()`.
 */
class FiscalProviderAccount extends Model
{
    use BelongsToCompany;

    public const ENV_TESTING = 'testing';

    public const ENV_PRODUCTION = 'production';

    public const ENVIRONMENTS = [self::ENV_TESTING, self::ENV_PRODUCTION];

    public const ENVIRONMENT_LABELS = [
        self::ENV_TESTING => 'Pruebas',
        self::ENV_PRODUCTION => 'Producción',
    ];

    protected $fillable = [
        'company_id', 'provider', 'environment', 'label', 'public_fields', 'secret_fields', 'webhook_token',
        'is_current', 'verified_at', 'last_error', 'created_by_user_id', 'updated_by_user_id',
    ];

    protected $hidden = ['secret_fields', 'webhook_token'];

    protected function casts(): array
    {
        return [
            'public_fields' => 'array',
            'secret_fields' => 'encrypted:array',
            'is_current' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (FiscalProviderAccount $account) {
            if (empty($account->webhook_token)) {
                $account->webhook_token = self::newWebhookToken();
            }
        });
    }

    public static function newWebhookToken(): string
    {
        do {
            $token = Str::random(48);
        } while (self::query()->withoutGlobalScopes()->where('webhook_token', $token)->exists());

        return $token;
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FiscalDocument::class, 'provider_account_id');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(FiscalMapping::class, 'provider_account_id');
    }

    /** Un valor publico (usuario, URL, id del software). */
    public function publicField(string $key): ?string
    {
        $value = ($this->public_fields ?? [])[$key] ?? null;

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** Un si/no de la cuenta (`own_numbering`, `sends_email`). */
    public function flag(string $key): bool
    {
        return filter_var($this->publicField($key), FILTER_VALIDATE_BOOLEAN);
    }

    /** Un valor secreto. Solo lo leen el conector y la verificacion del webhook. */
    public function secretField(string $key): ?string
    {
        $value = ($this->secret_fields ?? [])[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * Las secretas enmascaradas (`••••1a2b`), para que se sepa cual esta puesta sin revelarla.
     *
     * @return array<string, ?string>
     */
    public function maskedSecrets(): array
    {
        $masked = [];

        foreach (($this->secret_fields ?? []) as $key => $value) {
            $masked[$key] = PaymentGatewayCredential::mask(is_scalar($value) ? (string) $value : null);
        }

        return $masked;
    }

    public function isTesting(): bool
    {
        return $this->environment === self::ENV_TESTING;
    }

    public function environmentLabel(): string
    {
        return self::ENVIRONMENT_LABELS[$this->environment] ?? $this->environment;
    }

    /** La URL que se pega en el panel del proveedor para recibir sus avisos. */
    public function webhookUrl(): string
    {
        return route('webhooks.einvoicing', ['provider' => $this->provider, 'token' => $this->webhook_token]);
    }
}

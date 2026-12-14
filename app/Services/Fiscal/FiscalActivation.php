<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Fiscal\Providers\FiscalProvider;
use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Models\AccessLog;
use App\Models\Company;
use App\Models\DaneMunicipality;
use App\Models\FiscalDocument;
use App\Models\FiscalMapping;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Register;
use App\Models\Store;
use App\Models\User;
use App\Services\Membership\EntitlementService;
use App\Services\PlatformSettingsService;
use App\Services\SettingsService;
use App\Support\PlatformIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El estado de la facturacion electronica de una empresa y lo que hace falta para activarla.
 *
 * `off` (apagada) → `setup` (en preparacion) → `live` (activa), y de cualquiera a `off`. Solo
 * `live` emite, y solo si el plan incluye `einvoicing.*`: `emits()` es la unica pregunta que hacen
 * las ventas. A `off` siempre se puede ir; lo que ya esta numerado se sigue enviando.
 */
class FiscalActivation
{
    protected const MEMO_KEY = 'fiscal.emits';

    public function __construct(
        protected EntitlementService $entitlements,
        protected FiscalProviderRegistry $providers,
        protected SettingsService $settings,
        protected PlatformSettingsService $platform,
    ) {}

    public function profileFor(int $companyId): ?FiscalProfile
    {
        return FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $companyId)->first();
    }

    /**
     * Si las ventas de la empresa emiten documento: modulo activo y plan con `einvoicing.*`.
     * Memorizado por peticion: una consulta, no una por linea.
     */
    public function emits(int $companyId): bool
    {
        $memo = request()->attributes->get(self::MEMO_KEY, []);

        if (is_array($memo) && array_key_exists($companyId, $memo)) {
            return $memo[$companyId];
        }

        $status = FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $companyId)->value('status');
        $emits = $status === FiscalProfile::STATUS_LIVE && $this->planAllows($companyId);

        $memo = is_array($memo) ? $memo : [];
        $memo[$companyId] = $emits;
        request()->attributes->set(self::MEMO_KEY, $memo);

        return $emits;
    }

    public function planAllows(int $companyId): bool
    {
        // El emisor de la plataforma no tiene plan: factura sus membresias siempre que este activo.
        if (PlatformIssuer::is($companyId)) {
            return true;
        }

        return (bool) $this->entitlements->forCompanyId($companyId)?->allowsNode('einvoicing.*');
    }

    /** Olvida lo memorizado despues de cambiar el estado. */
    public function forget(?int $companyId = null): void
    {
        if ($companyId === null) {
            request()->attributes->remove(self::MEMO_KEY);

            return;
        }

        $memo = request()->attributes->get(self::MEMO_KEY, []);

        if (is_array($memo)) {
            unset($memo[$companyId]);
            request()->attributes->set(self::MEMO_KEY, $memo);
        }
    }

    /**
     * «Empezar»: crea la fila en preparacion con el NIT y el DV de Ajustes > Empresa. Si ya existia
     * apagada («Retomar»), vuelve a preparacion sin perder nada.
     */
    public function start(Company $company, User $user): FiscalProfile
    {
        $profile = $this->profileFor((int) $company->id);

        if ($profile) {
            return $profile->status === FiscalProfile::STATUS_OFF
                ? $this->moveTo($company, FiscalProfile::STATUS_SETUP, $user)
                : $profile;
        }

        [$taxNumber, $checkDigit] = self::splitTaxId($company->tax_id);

        $profile = FiscalProfile::query()->withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'status' => FiscalProfile::STATUS_SETUP,
            'person_type' => DianCatalog::PERSON_LEGAL,
            'tax_number' => $taxNumber,
            'check_digit' => $checkDigit,
            'address' => $company->address,
            'email' => $company->email,
            'phone' => $company->phone,
            'status_changed_at' => now(),
            'status_changed_by_user_id' => $user->id,
        ]);

        $this->log($company, FiscalProfile::STATUS_OFF, FiscalProfile::STATUS_SETUP, $user);
        $this->forget((int) $company->id);

        return $profile;
    }

    /**
     * Mueve el estado. A `live` solo con la lista de requisitos completa: si algo bloquea, lanza
     * una `ValidationException` con lo que falta.
     */
    public function moveTo(Company $company, string $status, User $user): FiscalProfile
    {
        if (! in_array($status, FiscalProfile::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => ['Estado desconocido.']]);
        }

        $profile = $this->profileFor((int) $company->id);

        if (! $profile) {
            throw ValidationException::withMessages(['status' => ['Primero hay que empezar la configuración.']]);
        }

        $from = $profile->status;

        if ($from === $status) {
            return $profile;
        }

        if ($status === FiscalProfile::STATUS_LIVE) {
            $blocking = array_values(array_filter($this->checklist($company), fn (array $item) => $item['blocking'] && ! $item['ok']));

            if ($blocking !== []) {
                throw ValidationException::withMessages([
                    'status' => array_map(fn (array $item) => $item['label'].($item['hint'] ? ': '.$item['hint'] : ''), $blocking),
                ]);
            }
        }

        $profile->forceFill([
            'status' => $status,
            'status_changed_at' => now(),
            'status_changed_by_user_id' => $user->id,
        ]);

        if ($status === FiscalProfile::STATUS_LIVE && $profile->activated_at === null) {
            $profile->activated_at = now();
            $profile->activated_by_user_id = $user->id;
        }

        $profile->save();

        $this->log($company, $from, $status, $user);
        $this->forget((int) $company->id);

        return $profile;
    }

    /**
     * La cuenta queda como la que se usa en su ambiente y las demas de ese ambiente se apagan. Una
     * sola por empresa y ambiente: lo hace cumplir esta transaccion, no la base.
     */
    public function useAccount(FiscalProviderAccount $account): void
    {
        if ($account->verified_at === null) {
            throw ValidationException::withMessages(['account' => ['Primero prueba la conexión de esta cuenta.']]);
        }

        if ($account->provider === FakeFiscalProvider::PROVIDER && $account->environment !== FiscalProviderAccount::ENV_TESTING) {
            throw ValidationException::withMessages(['account' => ['El conector de prueba solo se usa en el ambiente de pruebas.']]);
        }

        if (! $this->providers->isEnabled($account->provider)) {
            throw ValidationException::withMessages(['account' => ['La plataforma tiene este conector apagado por ahora.']]);
        }

        DB::transaction(function () use ($account) {
            FiscalProviderAccount::query()->withoutGlobalScopes()
                ->where('company_id', $account->company_id)
                ->where('environment', $account->environment)
                ->lockForUpdate()
                ->get(['id']);

            FiscalProviderAccount::query()->withoutGlobalScopes()
                ->where('company_id', $account->company_id)
                ->where('environment', $account->environment)
                ->whereKeyNot($account->id)
                ->update(['is_current' => false]);

            $account->forceFill(['is_current' => true])->save();
        });
    }

    public function currentAccount(int $companyId, string $environment): ?FiscalProviderAccount
    {
        return FiscalProviderAccount::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('environment', $environment)
            ->where('is_current', true)
            ->orderByDesc('id')
            ->first();
    }

    public function connector(FiscalProviderAccount $account): ?FiscalProvider
    {
        return $this->providers->exists($account->provider) ? $this->providers->for($account->provider) : null;
    }

    /**
     * La lista de requisitos para pasar a `live`: `{key, label, ok, blocking, hint, link}`. La pinta
     * el resumen y la devuelve `moveTo()` cuando algo falta.
     *
     * @return list<array{key: string, label: string, ok: bool, blocking: bool, hint: ?string, link: ?string}>
     */
    public function checklist(Company $company): array
    {
        if ($company->is_platform_issuer) {
            return $this->issuerChecklist($company);
        }

        $companyId = (int) $company->id;
        $profile = $this->profileFor($companyId);
        $production = $this->currentAccount($companyId, FiscalProviderAccount::ENV_PRODUCTION);
        $connector = $production ? $this->connector($production) : null;
        $ownNumbering = $production && $connector ? $connector->numbersFor($production) : false;
        $items = [];

        // Emisor.
        $missing = $profile ? $this->issuerMissing($profile) : ['todos los datos'];
        $items[] = $this->item('issuer', 'Datos fiscales de la empresa completos', $missing === [], true,
            $missing === [] ? null : 'Falta: '.implode(', ', $missing).'.', $this->setupLink('company'));

        // Plan.
        $items[] = $this->item('plan', 'El plan incluye facturación electrónica', $this->planAllows($companyId), true,
            'Cámbialo en Ajustes > Membresía.', $this->link('settings.index', ['pestana' => 'membresia']));

        // Cuenta de produccion.
        $accountProblem = match (true) {
            ! $production => 'Conecta la cuenta de producción de tu proveedor, pruébala y márcala «en uso».',
            $production->provider === FakeFiscalProvider::PROVIDER => 'El conector de prueba no sirve para producción.',
            ! $connector || ! $this->providers->isEnabled($production->provider) => 'La plataforma tiene este conector apagado.',
            $production->verified_at === null => 'Prueba la conexión de la cuenta de producción.',
            default => $this->unsupportedTypes($connector, $production),
        };
        $items[] = $this->item('account', 'Cuenta de producción del proveedor, probada y en uso', $accountProblem === null, true, $accountProblem, $this->setupLink('provider'));

        // Numeracion.
        $numberingProblem = $ownNumbering ? null : $this->numberingProblem($companyId);
        $items[] = $this->item('numbering', 'Numeración de producción vigente para cada caja', $numberingProblem === null, true,
            $ownNumbering ? 'Tu proveedor pone el número.' : $numberingProblem, $this->setupLink('numbering'));

        // Medios de pago.
        $withoutMeans = $this->paymentMethodsWithoutMeans($companyId, $production);
        $items[] = $this->item('payment_means', 'Medio de pago DIAN en cada medio de pago activo', $withoutMeans === [], true,
            $withoutMeans === [] ? null : 'Falta en: '.implode(', ', $withoutMeans).'.', $this->link('payment_methods.index'));

        // Equivalencias obligatorias.
        $mappingProblem = $production && $connector ? $this->mappingProblem($companyId, $production, $connector) : null;
        if ($production && $connector && $connector->mappings() !== []) {
            $items[] = $this->item('mappings', 'Equivalencias obligatorias del proveedor', $mappingProblem === null, true, $mappingProblem, $this->setupLink('mappings'));
        }

        // Pruebas aceptadas.
        $testsProblem = $production && $connector ? $this->testsProblem($companyId, $production, $connector) : 'Primero conecta la cuenta de producción.';
        $items[] = $this->item('tests', 'Documentos de prueba aceptados (POS, factura y una nota)', $testsProblem === null, true, $testsProblem, $this->setupLink('tests'));

        // UVT.
        $threshold = (int) $this->settings->get($companyId, 'einvoicing.invoice_threshold_uvt');
        if ($threshold > 0) {
            $uvtOk = (int) $this->platform->get('einvoicing.uvt_value') > 0 && (int) $this->platform->get('einvoicing.uvt_year') === (int) now()->year;
            $items[] = $this->item('uvt', 'UVT del año cargada (hay tope en UVT)', $uvtOk, true,
                $uvtOk ? null : 'La plataforma todavía no cargó la UVT de '.now()->year.'.', null);
        }

        // Codigos sin confirmar.
        $unconfirmed = Product::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
            ->whereIn('unit', DianCatalog::UNCONFIRMED['units'])->count();
        if ($unconfirmed > 0) {
            $items[] = $this->item('unconfirmed', 'Códigos DIAN confirmados', false, true,
                "{$unconfirmed} artículo".($unconfirmed === 1 ? '' : 's').' por paquete: el código de esa unidad está sin confirmar contra el anexo técnico vigente.', null);
        }

        // Avisos.
        [$companyNit] = self::splitTaxId($company->tax_id);
        $items[] = $this->item('nit_match', 'NIT de Ajustes > Empresa igual al del perfil fiscal',
            $profile !== null && $companyNit !== null && $companyNit === $profile->tax_number, false,
            'Si no coinciden, corrige uno de los dos.', $this->link('settings.index', ['pestana' => 'empresa']));

        $locations = $this->locationsProblem($companyId);
        $items[] = $this->item('locations', 'Sedes con municipio y cajas con identificación', $locations === null, false, $locations, $this->link('stores.index'));

        $zero = Product::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)->where('tax_rate', '<=', 0)->count();
        $items[] = $this->item('zero_rate', 'Artículos al 0 % revisados (exentos o excluidos)', $zero === 0, false,
            $zero === 0 ? null : "{$zero} artículo".($zero === 1 ? '' : 's').' al 0 %: revisa cuáles son exentos y cuáles excluidos.',
            $this->link('products.index', ['vat' => 'zero']));

        return $items;
    }

    /**
     * La lista del emisor de la plataforma: sin plan, cajas, sedes, medios de pago ni articulos.
     * Solo emite facturas y notas credito de membresia, a nombre de cada empresa.
     *
     * @return list<array{key: string, label: string, ok: bool, blocking: bool, hint: ?string, link: ?string}>
     */
    protected function issuerChecklist(Company $company): array
    {
        $companyId = (int) $company->id;
        $profile = $this->profileFor($companyId);
        $production = $this->currentAccount($companyId, FiscalProviderAccount::ENV_PRODUCTION);
        $connector = $production ? $this->connector($production) : null;
        $ownNumbering = $production && $connector ? $connector->numbersFor($production) : false;
        $types = [FiscalDocument::TYPE_INVOICE, FiscalDocument::TYPE_CREDIT_NOTE];
        $setup = fn (string $tab) => $this->link('platform.einvoicing.issuer.setup', ['tab' => $tab]);
        $items = [];

        $missing = $profile ? $this->issuerMissing($profile) : ['todos los datos'];
        $items[] = $this->item('issuer', 'Datos fiscales de la plataforma completos', $missing === [], true,
            $missing === [] ? null : 'Falta: '.implode(', ', $missing).'.', $setup('company'));

        $unsupported = $production && $connector
            ? array_filter($types, fn (string $type) => ! $connector->supportsFor($production, FiscalProvider::TYPE_CAPABILITY[$type]))
            : [];
        $accountProblem = match (true) {
            ! $production => 'Conecta la cuenta de producción del proveedor, pruébala y márcala «en uso».',
            $production->provider === FakeFiscalProvider::PROVIDER => 'El conector de prueba no sirve para producción.',
            ! $connector || ! $this->providers->isEnabled($production->provider) => 'Ese conector está apagado en Conectores.',
            $production->verified_at === null => 'Prueba la conexión de la cuenta de producción.',
            $unsupported !== [] => 'El conector no emite: '.implode(', ', array_map(fn (string $type) => FiscalDocument::TYPE_LABELS[$type], $unsupported)).'.',
            default => null,
        };
        $items[] = $this->item('account', 'Cuenta de producción del proveedor, probada y en uso', $accountProblem === null, true, $accountProblem, $setup('provider'));

        $gaps = [];

        if (! $ownNumbering) {
            foreach ($types as $type) {
                $covered = FiscalNumberingRange::query()->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('environment', FiscalProviderAccount::ENV_PRODUCTION)
                    ->where('document_type', $type)
                    ->where('is_active', true)
                    ->get()
                    ->contains(fn (FiscalNumberingRange $range) => $range->isValidOn(now()) && $range->remaining() > 0);

                if (! $covered) {
                    $gaps[] = FiscalDocument::TYPE_SHORT_LABELS[$type];
                }
            }
        }

        $items[] = $this->item('numbering', 'Numeración de producción vigente (factura y nota crédito)', $gaps === [], true,
            $ownNumbering ? 'El proveedor pone el número.' : 'Falta numeración para: '.implode(', ', $gaps).'.', $setup('numbering'));

        $testsProblem = null;

        if (! $production || ! $connector) {
            $testsProblem = 'Primero conecta la cuenta de producción.';
        } elseif ($connector->supports(FiscalProvider::CAP_SANDBOX)) {
            $accepted = FiscalDocument::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('is_test', true)
                ->where('provider', $production->provider)
                ->where('environment', FiscalProviderAccount::ENV_TESTING)
                ->where('status', FiscalDocument::STATUS_ACCEPTED)
                ->pluck('document_type')
                ->all();
            $pending = array_values(array_filter([
                in_array(FiscalDocument::TYPE_INVOICE, $accepted, true) ? null : 'factura',
                in_array(FiscalDocument::TYPE_CREDIT_NOTE, $accepted, true) ? null : 'nota crédito',
            ]));
            $testsProblem = $pending === [] ? null : 'Envía y logra aceptar con '.$connector->label().': '.implode(', ', $pending).'.';
        }

        $items[] = $this->item('tests', 'Documentos de prueba aceptados (factura y nota crédito)', $testsProblem === null, true, $testsProblem, $setup('tests'));

        return $items;
    }

    /**
     * Lo que le falta al perfil de la empresa.
     *
     * @return list<string>
     */
    public function issuerMissing(FiscalProfile $profile): array
    {
        $missing = [];

        if (! in_array($profile->person_type, array_keys(DianCatalog::PERSON_TYPES), true)) {
            $missing[] = 'tipo de persona';
        }

        if (! $profile->tax_number || ! ctype_digit((string) $profile->tax_number)) {
            $missing[] = 'NIT';
        } elseif ((string) $profile->check_digit !== DianCatalog::checkDigit((string) $profile->tax_number)) {
            $missing[] = 'dígito de verificación válido';
        }

        if ($profile->vat_responsible === null) {
            $missing[] = 'responsable de IVA';
        }

        if (! is_array($profile->responsibilities) || $profile->responsibilities === []) {
            $missing[] = 'responsabilidades fiscales';
        }

        if (! DaneMunicipality::known($profile->municipality_code)) {
            $missing[] = 'municipio';
        }

        if (! $profile->address) {
            $missing[] = 'dirección';
        }

        if (! $profile->email) {
            $missing[] = 'correo de facturación';
        }

        return $missing;
    }

    /**
     * `900111222-3` → [`900111222`, `3`]. Sin guion, el DV se calcula.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function splitTaxId(?string $taxId): array
    {
        $taxId = trim((string) $taxId);

        if ($taxId === '') {
            return [null, null];
        }

        $parts = explode('-', $taxId, 2);
        $number = preg_replace('/\D/', '', $parts[0]) ?: null;
        $digit = isset($parts[1]) ? (preg_replace('/\D/', '', $parts[1]) ?: null) : null;

        if ($number !== null && $digit === null) {
            $digit = DianCatalog::checkDigit($number) ?: null;
        }

        return [$number, $digit !== null ? substr($digit, 0, 1) : null];
    }

    protected function unsupportedTypes(FiscalProvider $connector, FiscalProviderAccount $account): ?string
    {
        $needed = [FiscalDocument::TYPE_INVOICE, FiscalDocument::TYPE_CREDIT_NOTE];

        if ($this->settings->get((int) $account->company_id, 'einvoicing.pos_document') === 'pos') {
            $needed[] = FiscalDocument::TYPE_POS;
            $needed[] = FiscalDocument::TYPE_POS_ADJUSTMENT;
        }

        $missing = array_filter($needed, fn (string $type) => ! $connector->supportsFor($account, FiscalProvider::TYPE_CAPABILITY[$type]));

        return $missing === [] ? null : 'El conector no emite: '.implode(', ', array_map(fn (string $type) => FiscalDocument::TYPE_LABELS[$type], $missing)).'.';
    }

    protected function numberingProblem(int $companyId): ?string
    {
        $ranges = FiscalNumberingRange::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('environment', FiscalProviderAccount::ENV_PRODUCTION)
            ->where('is_active', true)
            ->get()
            ->filter(fn (FiscalNumberingRange $range) => $range->isValidOn(now()) && $range->remaining() > 0);

        $registers = Register::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->get(['id', 'store_id', 'code', 'name']);

        $types = [FiscalDocument::TYPE_INVOICE, FiscalDocument::TYPE_CREDIT_NOTE];

        if ($this->settings->get($companyId, 'einvoicing.pos_document') === 'pos') {
            $types[] = FiscalDocument::TYPE_POS;
            $types[] = FiscalDocument::TYPE_POS_ADJUSTMENT;
        }

        $gaps = [];

        foreach ($types as $type) {
            $ofType = $ranges->where('document_type', $type);

            if ($registers->isEmpty() && $ofType->isEmpty()) {
                $gaps[] = FiscalDocument::TYPE_SHORT_LABELS[$type];

                continue;
            }

            foreach ($registers as $register) {
                $covered = $ofType->contains(fn (FiscalNumberingRange $range) => (int) $range->register_id === (int) $register->id
                    || ($range->register_id === null && (int) $range->store_id === (int) $register->store_id)
                    || ($range->register_id === null && $range->store_id === null));

                if (! $covered) {
                    $gaps[] = FiscalDocument::TYPE_SHORT_LABELS[$type].' en la caja '.($register->code ?: $register->name);
                }
            }
        }

        return $gaps === [] ? null : 'Falta numeración para: '.implode(', ', array_slice(array_unique($gaps), 0, 8)).'.';
    }

    /**
     * @return list<string>
     */
    protected function paymentMethodsWithoutMeans(int $companyId, ?FiscalProviderAccount $production): array
    {
        $mapped = $production
            ? FiscalMapping::query()->withoutGlobalScopes()->where('provider_account_id', $production->id)
                ->where('type', FiscalMapping::TYPE_PAYMENT_METHOD)->pluck('local_key')->all()
            : [];

        return PaymentMethod::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->get(['id', 'name', 'dian_means_code'])
            ->filter(fn (PaymentMethod $method) => ! $method->dian_means_code && ! in_array((string) $method->id, $mapped, true))
            ->pluck('name')
            ->values()
            ->all();
    }

    protected function mappingProblem(int $companyId, FiscalProviderAccount $account, FiscalProvider $connector): ?string
    {
        $missing = [];

        foreach ($connector->mappings() as $mapping) {
            if (! $mapping['required']) {
                continue;
            }

            $local = app(FiscalMappingCatalog::class)->localItems($companyId, $mapping['type']);
            $mapped = FiscalMapping::query()->withoutGlobalScopes()->where('provider_account_id', $account->id)
                ->where('type', $mapping['type'])->pluck('local_key')->all();

            if (array_diff(array_map('strval', array_keys($local)), $mapped) !== []) {
                $missing[] = $mapping['label'];
            }
        }

        return $missing === [] ? null : 'Faltan: '.implode(', ', $missing).'.';
    }

    protected function testsProblem(int $companyId, FiscalProviderAccount $production, FiscalProvider $connector): ?string
    {
        // Sin ambiente de pruebas en el proveedor, basta la prueba de conexion de produccion.
        if (! $connector->supports(FiscalProvider::CAP_SANDBOX)) {
            return $production->verified_at ? null : 'Prueba la conexión de la cuenta de producción.';
        }

        $accepted = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_test', true)
            ->where('provider', $production->provider)
            ->where('environment', FiscalProviderAccount::ENV_TESTING)
            ->where('status', FiscalDocument::STATUS_ACCEPTED)
            ->pluck('document_type')
            ->unique()
            ->all();

        $missing = [];

        if (! in_array(FiscalDocument::TYPE_POS, $accepted, true) && $this->settings->get($companyId, 'einvoicing.pos_document') === 'pos') {
            $missing[] = 'documento POS';
        }

        if (! in_array(FiscalDocument::TYPE_INVOICE, $accepted, true)) {
            $missing[] = 'factura';
        }

        if (array_intersect([FiscalDocument::TYPE_CREDIT_NOTE, FiscalDocument::TYPE_POS_ADJUSTMENT], $accepted) === []) {
            $missing[] = 'una nota';
        }

        return $missing === [] ? null : 'Envía y logra aceptar con '.$connector->label().': '.implode(', ', $missing).'.';
    }

    protected function locationsProblem(int $companyId): ?string
    {
        $stores = Store::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
            ->whereNull('municipality_code')->pluck('name')->all();
        $registers = Register::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
            ->whereNull('terminal_code')->pluck('name')->all();

        $parts = [];

        if ($stores !== []) {
            $parts[] = 'sedes sin municipio: '.implode(', ', array_slice($stores, 0, 5));
        }

        if ($registers !== []) {
            $parts[] = 'cajas sin identificación (se usará su código): '.implode(', ', array_slice($registers, 0, 5));
        }

        return $parts === [] ? null : ucfirst(implode('; ', $parts)).'.';
    }

    /**
     * @return array{key: string, label: string, ok: bool, blocking: bool, hint: ?string, link: ?string}
     */
    protected function item(string $key, string $label, bool $ok, bool $blocking, ?string $hint, ?string $link): array
    {
        return ['key' => $key, 'label' => $label, 'ok' => $ok, 'blocking' => $blocking, 'hint' => $ok ? null : $hint, 'link' => $link];
    }

    protected function setupLink(string $tab): ?string
    {
        return $this->link('einvoicing.setup', ['tab' => $tab]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function link(string $name, array $parameters = []): ?string
    {
        return app('router')->has($name) ? route($name, $parameters, false) : null;
    }

    protected function log(Company $company, string $from, string $to, User $user): void
    {
        AccessLog::log(AccessLog::ACTION_EINVOICING_STATUS, $user->id, [
            'from' => $from,
            'to' => $to,
        ], (int) $company->id);
    }
}

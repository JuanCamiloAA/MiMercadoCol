<?php

namespace Tests\Concerns;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DaneMunicipality;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Models\PaymentMethod;
use App\Services\Fiscal\FiscalActivation;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * La facturacion electronica de la empresa de pruebas. La fabrica deja la empresa activa con el
 * conector de prueba como cuenta de produccion; desde la pantalla eso no se puede, porque
 * `FiscalActivation` lo impide.
 *
 * Supone `CreatesCompanyEnvironment` (`$this->company`, `$this->store`, `$this->register`).
 */
trait CreatesFiscalSetup
{
    protected function seedMunicipalities(): void
    {
        foreach ([
            ['11001', 'Bogotá, D.C.', '11', 'Bogotá, D.C.'],
            ['05001', 'Medellín', '05', 'Antioquia'],
            ['76001', 'Cali', '76', 'Valle del Cauca'],
        ] as [$code, $name, $departmentCode, $department]) {
            DaneMunicipality::query()->updateOrCreate(['code' => $code], [
                'name' => $name,
                'department_code' => $departmentCode,
                'department_name' => $department,
            ]);
        }
    }

    protected function fiscalProfile(?Company $company = null, string $status = FiscalProfile::STATUS_LIVE, array $attributes = []): FiscalProfile
    {
        $this->seedMunicipalities();
        $company ??= $this->company;

        $profile = FiscalProfile::factory()->state(['company_id' => $company->id, 'status' => $status, ...$attributes])->create();
        app(FiscalActivation::class)->forget((int) $company->id);

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $secrets
     */
    protected function fiscalAccount(
        ?Company $company = null,
        string $provider = FakeFiscalProvider::PROVIDER,
        string $environment = FiscalProviderAccount::ENV_PRODUCTION,
        array $fields = [],
        array $secrets = [],
        bool $current = true,
    ): FiscalProviderAccount {
        $company ??= $this->company;

        if ($current) {
            FiscalProviderAccount::query()->withoutGlobalScopes()
                ->where('company_id', $company->id)->where('environment', $environment)
                ->update(['is_current' => false]);
        }

        return FiscalProviderAccount::query()->withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'provider' => $provider,
            'environment' => $environment,
            'label' => 'Cuenta de '.$provider,
            'public_fields' => $fields,
            'secret_fields' => $secrets,
            'is_current' => $current,
            'verified_at' => now(),
        ]);
    }

    protected function fiscalRange(string $type, array $attributes = []): FiscalNumberingRange
    {
        return FiscalNumberingRange::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'environment' => FiscalProviderAccount::ENV_PRODUCTION,
            'document_type' => $type,
            'resolution_number' => '18760000001',
            'resolution_date' => now()->subMonth()->toDateString(),
            'prefix' => match ($type) {
                FiscalDocument::TYPE_POS => 'POS',
                FiscalDocument::TYPE_INVOICE => 'FE',
                FiscalDocument::TYPE_CREDIT_NOTE => 'NC',
                default => 'NA',
            },
            'from_number' => 1,
            'to_number' => 5000,
            'valid_from' => now()->subMonth()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'is_active' => true,
            ...$attributes,
        ]);
    }

    /**
     * La empresa emitiendo con el conector de prueba: perfil activo, cuenta de produccion en uso,
     * numeracion para los cuatro tipos y medio DIAN en todos los medios de pago.
     *
     * @param  array<string, mixed>  $accountFields
     */
    protected function goLive(array $accountFields = [], bool $ranges = true): FiscalProviderAccount
    {
        Storage::fake('local');
        $this->fiscalProfile();
        $account = $this->fiscalAccount(fields: $accountFields);

        if ($ranges) {
            foreach (FiscalDocument::TYPES as $type) {
                $this->fiscalRange($type);
            }
        }

        PaymentMethod::query()->withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->whereNull('dian_means_code')
            ->update(['dian_means_code' => 'ZZZ']);

        return $account;
    }

    /** Un cliente con todos los datos para facturarle a su nombre. */
    protected function fiscalCustomer(array $attributes = []): Customer
    {
        $this->seedMunicipalities();

        return $this->makeCustomer([
            'document_type' => 'NIT',
            'document_number' => '800197268',
            'check_digit' => DianCatalog::checkDigit('800197268'),
            'person_type' => DianCatalog::PERSON_LEGAL,
            'name' => 'Distribuidora El Trébol',
            'business_name' => 'Distribuidora El Trébol S.A.S.',
            'email' => 'compras@eltrebol.co',
            'address' => 'Calle 10 # 20-30',
            'municipality_code' => '05001',
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
            ...$attributes,
        ]);
    }

    /** La URL del servicio del conector generico en las pruebas. */
    protected string $fiscalApiBase = 'https://fe.example.co/api';

    /** @var (callable(ClientRequest): mixed)|null */
    protected $fiscalApiReply = null;

    /** @var list<ClientRequest> */
    protected array $fiscalApiRequests = [];

    protected bool $fiscalApiFaked = false;

    /**
     * Respuestas del conector generico. Como `fakeWompi()`: `Http::fake` acumula y el primer fingido
     * que calza gana, asi que se finge una sola vez y lo que cambia es la respuesta.
     *
     * @param  callable(ClientRequest): mixed  $reply
     */
    protected function fakeFiscalApi(callable $reply): void
    {
        $this->fiscalApiReply = $reply;

        if ($this->fiscalApiFaked) {
            return;
        }

        $this->fiscalApiFaked = true;

        Http::fake(['fe.example.co/*' => function (ClientRequest $request) {
            $this->fiscalApiRequests[] = $request;

            return ($this->fiscalApiReply)($request);
        }]);
    }

    /**
     * Una cuenta del conector generico, en uso.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function genericAccount(array $fields = [], string $environment = FiscalProviderAccount::ENV_PRODUCTION): FiscalProviderAccount
    {
        return $this->fiscalAccount(
            provider: 'generic',
            environment: $environment,
            fields: ['base_url' => $this->fiscalApiBase, 'software_name' => 'Facturador de pruebas', 'own_numbering' => '0', 'provides_files' => '0', 'sends_email' => '0', ...$fields],
            secrets: ['secret' => 'secreto-de-pruebas'],
        );
    }
}

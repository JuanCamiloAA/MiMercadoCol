<?php

namespace Database\Factories;

use App\Fiscal\DianCatalog;
use App\Models\FiscalProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas. `live()` deja la empresa activa sin pasar por `FiscalActivation`, que en la
 * pantalla no lo permite con el conector de prueba.
 *
 * @extends Factory<FiscalProfile>
 */
class FiscalProfileFactory extends Factory
{
    protected $model = FiscalProfile::class;

    public function definition(): array
    {
        return [
            'status' => FiscalProfile::STATUS_SETUP,
            'person_type' => DianCatalog::PERSON_LEGAL,
            'tax_number' => '900111222',
            'check_digit' => DianCatalog::checkDigit('900111222'),
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
            'economic_activity' => '4711',
            'municipality_code' => '11001',
            'address' => 'Calle 1 # 2-3',
            'postal_code' => '110111',
            'email' => 'facturacion@lacanasta.co',
            'phone' => '6015550000',
        ];
    }

    public function live(): static
    {
        return $this->state(fn () => ['status' => FiscalProfile::STATUS_LIVE, 'activated_at' => now(), 'status_changed_at' => now()]);
    }

    public function off(): static
    {
        return $this->state(fn () => ['status' => FiscalProfile::STATUS_OFF]);
    }
}

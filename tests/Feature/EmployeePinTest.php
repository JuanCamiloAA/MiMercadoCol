<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Services\EmployeePinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\TestCase;

/**
 * PIN de caja de los empleados, con cuenta o sin ella, y la cuenta que se vincula a una ficha.
 *
 * Una persona tiene un solo PIN: el de su cuenta si la tiene, el de su ficha si no. Sin cuenta le
 * sirve para identificarse como vendedor al cobrar.
 */
class EmployeePinTest extends TestCase
{
    use CreatesCompanyEnvironment, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
    }

    public function test_se_define_el_pin_de_un_empleado_sin_cuenta(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();

        $this->actingAs($admin)
            ->post(route('employees.access.reset_pin', $employee), ['pin' => '1234'])
            ->assertSessionHasNoErrors();

        $employee->refresh();

        $this->assertNull($employee->user);
        $this->assertTrue(Hash::check('1234', $employee->pos_pin));
        $this->assertSame($this->pins()->digest($this->company->id, '1234'), $employee->pos_pin_digest);

        $this->actingAs($admin)
            ->get(route('employees.show', $employee))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('employee.has_pin', true)
                ->where('employee.user', null));
    }

    public function test_dos_personas_de_la_empresa_no_comparten_pin(): void
    {
        $admin = $this->makeUser('admin');
        $diana = $this->makeEmployee();
        $pedro = $this->makeEmployee(['first_name' => 'Pedro']);

        $this->actingAs($admin)->post(route('employees.access.reset_pin', $diana), ['pin' => '1234'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('employees.access.reset_pin', $pedro), ['pin' => '1234'])->assertSessionHasErrors('pin');

        $this->assertNull($pedro->refresh()->pos_pin_digest);

        // Cambiarse a si mismo el PIN por el mismo no choca con nadie.
        $this->actingAs($admin)->post(route('employees.access.reset_pin', $diana), ['pin' => '1234'])->assertSessionHasNoErrors();
    }

    public function test_crear_la_cuenta_le_pasa_a_la_cuenta_el_pin_de_la_ficha(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();
        $this->pins()->assign($employee, '4321');

        $this->actingAs($admin)->post(route('employees.access.store', $employee), [
            'email' => 'diana@lacanasta.co',
            'role' => 'cajero',
        ])->assertSessionHasNoErrors();

        $user = User::query()->where('email', 'diana@lacanasta.co')->firstOrFail();
        $employee->refresh();

        $this->assertTrue(Hash::check('4321', $user->pos_pin));
        $this->assertNull($employee->pos_pin);
        $this->assertSame($this->pins()->digest($this->company->id, '4321'), $employee->pos_pin_digest);
    }

    public function test_el_pin_repetido_al_crear_el_empleado_no_deja_la_ficha_a_medias(): void
    {
        $admin = $this->makeUser('admin');
        $this->pins()->assign($this->makeEmployee(), '1234');

        $this->actingAs($admin)->post(route('employees.store'), [
            'store_id' => $this->store->id,
            'first_name' => 'Laura',
            'last_name' => 'Restrepo',
            'document_type' => 'CC',
            'document_number' => '43111222',
            'position' => 'Asesora',
            'contract_type' => 'indefinido',
            'hired_at' => now()->toDateString(),
            'create_access' => true,
            'access_email' => 'laura@lacanasta.co',
            'access_role' => 'cajero',
            'access_pin' => '1234',
        ])->assertSessionHasErrors('access_pin');

        $this->assertFalse(Employee::query()->withoutGlobalScopes()->where('document_number', '43111222')->exists());
        $this->assertFalse(User::query()->where('email', 'laura@lacanasta.co')->exists());
    }

    public function test_se_vincula_un_usuario_existente_con_su_pin(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();
        $cashier = $this->makeUser('cajero', ['email' => 'caja@lacanasta.co']);

        $this->actingAs($admin)
            ->get(route('employees.show', $employee))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('linkableUsers', fn ($users) => collect($users)->pluck('value')->contains($cashier->id)));

        $this->actingAs($admin)->post(route('employees.access.link', $employee), [
            'user_id' => $cashier->id,
            'pin' => '2468',
        ])->assertSessionHasNoErrors();

        $cashier->refresh();

        $this->assertSame($employee->id, $cashier->employee_id);
        $this->assertTrue($cashier->hasRole('cajero'));
        $this->assertTrue(Hash::check('2468', $cashier->pos_pin));
        $this->assertSame($this->pins()->digest($this->company->id, '2468'), $employee->refresh()->pos_pin_digest);
    }

    public function test_vincular_sin_pin_conserva_el_de_la_cuenta(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();
        $this->pins()->assign($employee, '2222');
        $cashier = $this->makeUser('cajero', ['pos_pin' => Hash::make('1111')]);

        $this->actingAs($admin)
            ->post(route('employees.access.link', $employee), ['user_id' => $cashier->id])
            ->assertSessionHasNoErrors();

        $employee->refresh();

        $this->assertTrue(Hash::check('1111', $cashier->refresh()->pos_pin));
        $this->assertNull($employee->pos_pin);
        $this->assertNull($employee->pos_pin_digest);
    }

    public function test_vincular_sin_pin_a_una_cuenta_sin_pin_le_pasa_el_de_la_ficha(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();
        $this->pins()->assign($employee, '2222');
        $cashier = $this->makeUser('cajero');

        $this->actingAs($admin)
            ->post(route('employees.access.link', $employee), ['user_id' => $cashier->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('2222', $cashier->refresh()->pos_pin));
        $this->assertNull($employee->refresh()->pos_pin);
    }

    public function test_no_se_vincula_una_cuenta_ocupada_ni_una_de_otra_empresa(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();

        $taken = $this->makeUser('cajero', ['employee_id' => $this->makeEmployee(['first_name' => 'Pedro'])->id]);

        $other = $this->makeOtherCompany();
        $outsider = User::create([
            'company_id' => $other['company']->id,
            'name' => 'Ajeno',
            'email' => 'ajeno@vecino.co',
            'password' => Hash::make('Password123*'),
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('employees.show', $employee))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('linkableUsers', fn ($users) => ! collect($users)->pluck('value')->contains($taken->id)
                    && ! collect($users)->pluck('value')->contains($outsider->id)));

        $this->actingAs($admin)->post(route('employees.access.link', $employee), ['user_id' => $taken->id])->assertSessionHasErrors('user_id');
        $this->actingAs($admin)->post(route('employees.access.link', $employee), ['user_id' => $outsider->id])->assertSessionHasErrors('user_id');

        $this->assertNull($outsider->refresh()->employee_id);
        $this->assertNull(User::query()->where('employee_id', $employee->id)->first());
    }

    public function test_desvincular_deja_la_cuenta_y_quita_el_pin_de_la_ficha(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeEmployee();
        $cashier = $this->makeUser('cajero');

        $this->actingAs($admin)->post(route('employees.access.link', $employee), ['user_id' => $cashier->id, 'pin' => '2468']);
        $this->actingAs($admin)->delete(route('employees.access.unlink', $employee))->assertSessionHasNoErrors();

        $cashier->refresh();
        $employee->refresh();

        $this->assertNull($cashier->employee_id);
        $this->assertTrue($cashier->is_active);
        $this->assertTrue(Hash::check('2468', $cashier->pos_pin));
        $this->assertNull($employee->pos_pin_digest);
    }

    public function test_el_supervisor_no_vincula_cuentas(): void
    {
        $supervisor = $this->makeUser('supervisor');
        $employee = $this->makeEmployee();
        $cashier = $this->makeUser('cajero');

        $this->assertTrue($supervisor->can('employees.access.reset_pin'));

        $this->actingAs($supervisor)
            ->get(route('employees.show', $employee))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('linkableUsers', []));

        $this->actingAs($supervisor)
            ->post(route('employees.access.link', $employee), ['user_id' => $cashier->id])
            ->assertForbidden();
    }

    public function test_el_asesor_se_identifica_en_la_caja_con_su_pin(): void
    {
        $cashier = $this->makeUser('cajero');
        $advisor = $this->makeEmployee(['first_name' => 'Paola', 'last_name' => 'Ortiz', 'position' => 'Asesora']);
        $this->pins()->assign($advisor, '7531');

        $this->posAs($cashier)
            ->postJson(route('pos.seller'), ['pin' => '7531'])
            ->assertOk()
            ->assertJsonPath('seller.value', $advisor->id)
            ->assertJsonPath('seller.label', 'Paola Ortiz');

        $this->posAs($cashier)
            ->postJson(route('pos.seller'), ['pin' => '0000'])
            ->assertStatus(422);
    }

    public function test_el_pin_no_encuentra_a_alguien_de_otra_sede(): void
    {
        $cashier = $this->makeUser('cajero');
        $otherStore = Store::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'name' => 'Laureles',
            'code' => 'LAU',
            'opens_at' => '07:00:00',
            'closes_at' => '21:00:00',
            'is_active' => true,
        ]);
        $this->pins()->assign($this->makeEmployee(['store_id' => $otherStore->id]), '7531');

        $this->posAs($cashier)->postJson(route('pos.seller'), ['pin' => '7531'])->assertStatus(422);
    }

    public function test_el_pin_de_una_cuenta_anterior_identifica_y_se_completa_la_huella(): void
    {
        $cashier = $this->makeUser('cajero');
        $employee = $this->makeEmployee();
        // Una cuenta con PIN puesto antes de que la ficha guardara la huella.
        $this->makeUser('cajero', ['employee_id' => $employee->id, 'pos_pin' => Hash::make('5678')]);

        $this->posAs($cashier)
            ->postJson(route('pos.seller'), ['pin' => '5678'])
            ->assertOk()
            ->assertJsonPath('seller.value', $employee->id);

        $this->assertSame($this->pins()->digest($this->company->id, '5678'), $employee->refresh()->pos_pin_digest);
    }

    public function test_un_pin_que_tienen_dos_personas_no_elige_a_ninguna(): void
    {
        $cashier = $this->makeUser('cajero');
        $withAccount = $this->makeEmployee();
        $this->makeUser('cajero', ['employee_id' => $withAccount->id, 'pos_pin' => Hash::make('5678')]);
        $this->pins()->assign($this->makeEmployee(['first_name' => 'Pedro']), '5678');

        $this->posAs($cashier)
            ->postJson(route('pos.seller'), ['pin' => '5678'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'dos personas'));
    }

    public function test_adivinar_el_pin_tiene_tope(): void
    {
        $cashier = $this->makeUser('cajero');

        foreach (range(1, 5) as $attempt) {
            $this->posAs($cashier)->postJson(route('pos.seller'), ['pin' => sprintf('%04d', $attempt)])->assertStatus(422);
        }

        $this->posAs($cashier)->postJson(route('pos.seller'), ['pin' => '0006'])->assertStatus(429);
    }

    protected function pins(): EmployeePinService
    {
        return app(EmployeePinService::class);
    }

    protected function posAs(User $user): static
    {
        return $this->actingAs($user)->withSession($this->withActiveStore());
    }
}

<?php

namespace Tests\Feature;

use App\Imports\ProductImport;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\User;
use App\Services\MasterImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsVariants;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\TestCase;

/**
 * La descripcion general del articulo: se guarda al crear y al editar, tiene tope, en un articulo
 * con subarticulos es de la familia y se copia a cada uno, y la importacion la lee sin borrarla
 * cuando el archivo no trae la columna.
 */
class ProductGeneralDescriptionTest extends TestCase
{
    use BuildsVariants, CreatesCompanyEnvironment, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->seedAttributes();
        $this->admin = $this->makeUser('admin');
    }

    public function test_se_guarda_al_crear_y_al_editar_y_llega_al_formulario(): void
    {
        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->post(route('products.store'), $this->productData(['sku' => 'CAF-001', 'general_description' => 'Café tostado y molido, tueste medio']))
            ->assertSessionHasNoErrors();

        $product = Product::query()->withoutGlobalScopes()->where('sku', 'CAF-001')->firstOrFail();
        $this->assertSame('Café tostado y molido, tueste medio', $product->general_description);

        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('product.general_description', 'Café tostado y molido, tueste medio'));

        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->put(route('products.update', $product), $this->productData(['sku' => 'CAF-001', 'general_description' => 'Café de origen, tueste oscuro']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Café de origen, tueste oscuro', $product->refresh()->general_description);

        // Vaciarla la deja en nulo, no en una cadena vacia.
        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->put(route('products.update', $product), $this->productData(['sku' => 'CAF-001', 'general_description' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull($product->refresh()->general_description);
    }

    public function test_no_admite_mas_de_250_caracteres(): void
    {
        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->post(route('products.store'), $this->productData(['sku' => 'LARGO-1', 'general_description' => str_repeat('a', Product::GENERAL_DESCRIPTION_MAX + 1)]))
            ->assertSessionHasErrors('general_description');

        $this->assertFalse(Product::query()->withoutGlobalScopes()->where('sku', 'LARGO-1')->exists());

        // Justo en el tope si entra.
        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->post(route('products.store'), $this->productData(['sku' => 'LARGO-2', 'general_description' => str_repeat('ñ', Product::GENERAL_DESCRIPTION_MAX)]))
            ->assertSessionHasNoErrors();
    }

    public function test_en_un_articulo_con_subarticulos_es_de_la_familia_y_se_copia(): void
    {
        $family = $this->makeFamily('Aceite de girasol', 'Volumen', null, [['500 ml', null, 7900], ['900 ml', null, 13900]], [
            'general_description' => 'Aceite vegetal para cocinar',
        ], $this->admin);

        $this->assertSame('Aceite vegetal para cocinar', $family->general_description);
        $this->assertSame(['Aceite vegetal para cocinar'], $family->variants()->pluck('general_description')->unique()->values()->all());

        // Editarla en el principal la propaga.
        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->put(route('products.families.update', $family), $this->familyPayload($family, ['general_description' => 'Aceite de girasol alto oleico']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Aceite de girasol alto oleico', $family->refresh()->general_description);
        $this->assertSame(['Aceite de girasol alto oleico'], $family->variants()->pluck('general_description')->unique()->values()->all());

        // En el subarticulo no se cambia: es de lo comun.
        $variant = $family->variants()->firstOrFail();

        $this->actingAs($this->admin)
            ->withSession($this->withActiveStore())
            ->put(route('products.update', $variant), $this->productData([
                'sku' => $variant->sku,
                'name' => $variant->name,
                'tax_rate' => 19,
                'general_description' => 'Otra cosa',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Aceite de girasol alto oleico', $variant->refresh()->general_description);
    }

    public function test_la_importacion_la_lee_y_un_archivo_sin_la_columna_no_la_borra(): void
    {
        $result = $this->importLines([
            'sku;nombre;categoria;precio;descripcion_general',
            'ARR-001;Arroz blanco 1 kg;;5100;Arroz de grano largo',
            'LARGO;Otro;;100;'.str_repeat('x', Product::GENERAL_DESCRIPTION_MAX + 1),
        ]);

        $this->assertSame(1, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('la descripción general admite hasta 250 caracteres', $result['failures'][0]['reason']);
        $rice = Product::query()->withoutGlobalScopes()->where('sku', 'ARR-001')->firstOrFail();
        $this->assertSame('Arroz de grano largo', $rice->general_description);

        // Un archivo de antes, sin la columna, actualiza lo demas y la deja como estaba.
        $result = $this->importLines(['sku;nombre;categoria;precio', 'ARR-001;Arroz blanco 1 kg;;5300']);

        $this->assertSame(1, $result['updated'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $rice->refresh();
        $this->assertSame(5300, (int) $rice->price);
        $this->assertSame('Arroz de grano largo', $rice->general_description);
    }

    public function test_importar_subarticulos_la_toma_de_la_primera_fila_y_rechaza_la_que_contradice(): void
    {
        $header = 'sku;nombre;precio;articulo_principal;atributo_1;valor_1;descripcion_general';

        $result = $this->importLines([
            $header,
            'ACE-500;Aceite;8200;Aceite de girasol;Volumen;500 ml;Aceite vegetal',
            'ACE-900;Aceite;13900;Aceite de girasol;Volumen;900 ml;',
            'ACE-2L;Aceite;28500;Aceite de girasol;Volumen;2 L;Otra descripción',
        ]);

        $this->assertSame(2, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('la descripción general no coincide con la de «Aceite de girasol»', $result['failures'][0]['reason']);

        $family = ProductFamily::query()->withoutGlobalScopes()->where('name', 'Aceite de girasol')->firstOrFail();
        $this->assertSame('Aceite vegetal', $family->general_description);
        $this->assertSame(['Aceite vegetal'], $family->variants()->pluck('general_description')->unique()->values()->all());
    }

    public function test_exportar_la_incluye_y_volver_a_importar_la_conserva(): void
    {
        $this->makeProduct(['sku' => 'ARR-001', 'general_description' => 'Arroz de grano largo']);
        $this->makeFamily('Aceite de girasol', 'Volumen', null, [['500 ml', null, 7900]], ['general_description' => 'Aceite vegetal'], $this->admin);

        $csv = $this->actingAs($this->admin)->get(route('products.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Valor 2;Descripcion general', str_replace('"', '', (string) strtok($csv, "\n")));
        $this->assertStringContainsString('Arroz de grano largo', $csv);

        $path = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($path, $csv);
        $result = app(MasterImportService::class)->run(new ProductImport, $path, $this->company->id);

        $this->assertSame(0, $result['skipped'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(
            ['Aceite vegetal', 'Arroz de grano largo'],
            Product::query()->withoutGlobalScopes()->orderBy('general_description')->pluck('general_description')->all(),
        );
    }

    /** @return array<string, mixed> */
    protected function productData(array $overrides = []): array
    {
        return array_merge([
            'category_id' => $this->category->id,
            'name' => 'Café molido 500 g',
            'unit' => 'pack',
            'cost' => 16500,
            'price' => 22900,
            'tax_rate' => 5,
            'min_stock' => 10,
        ], $overrides);
    }

    /** La matriz tal como la manda el formulario al editar. */
    protected function familyPayload(ProductFamily $family, array $overrides = []): array
    {
        return array_merge([
            'name' => $family->name,
            'category_id' => $family->category_id,
            'tax_rate' => 19,
            'attribute_1_id' => $family->attribute_1_id,
            'is_active' => true,
            'is_online_visible' => true,
            'variants' => $family->variants()->get()->map(fn (Product $variant) => [
                'id' => $variant->id,
                'value_1_id' => $variant->variant_value_1_id,
                'sku' => $variant->sku,
                'price' => $variant->price,
                'cost' => $variant->cost,
                'min_stock' => 0,
                'is_active' => true,
                'is_online_visible' => true,
            ])->all(),
        ], $overrides);
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    protected function importLines(array $lines): array
    {
        $path = tempnam(sys_get_temp_dir(), 'prd');
        file_put_contents($path, implode("\n", $lines));

        return app(MasterImportService::class)->run(new ProductImport, $path, $this->company->id);
    }
}

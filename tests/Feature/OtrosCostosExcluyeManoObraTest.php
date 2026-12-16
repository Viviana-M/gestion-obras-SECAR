<?php

namespace Tests\Feature;

use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Models\User;
use App\Services\DistribucionService;
use App\Services\RedistribucionMoEspecialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * En el detalle/Excel de "Otros costos" NO deben aparecer las nóminas (cuentas de mano de obra, p. ej.
 * 14200506), porque esas se distribuyen por la bolsa de mano de obra, no como otros costos.
 */
class OtrosCostosExcluyeManoObraTest extends TestCase
{
    use RefreshDatabase;

    private function bolsaConLineas(): void
    {
        UnBolsa::create(['codigo' => 'MTO0001', 'nombre' => 'Bolsa Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        // Nómina (cuenta MO 14200506): NO debe salir en otros costos. estado_er negativo → saldo positivo.
        RegistroFinanciero::create(['codigo_proyecto' => 'MTO0001', 'nombre_proyecto' => 'Bolsa Mant',
            'cuenta_contable' => '14200506', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -1_000_000,
            'valor_debito' => 1_000_000, 'valor_credito' => 0, 'tercero_dcto' => '1062286197',
            'razon_social' => 'TRUJILLO MORALES JOHAN', 'documento' => 'NQ-93', 'mes' => 11, 'anio' => 2026]);

        // Otro costo real (telefonía, cuenta NO-MO 14203510): SÍ debe salir.
        RegistroFinanciero::create(['codigo_proyecto' => 'MTO0001', 'nombre_proyecto' => 'Bolsa Mant',
            'cuenta_contable' => '14203510', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -500_000,
            'valor_debito' => 500_000, 'valor_credito' => 0, 'tercero_dcto' => '800153993',
            'razon_social' => 'COMUNICACION CELULAR S A', 'documento' => 'FSP-26571', 'mes' => 11, 'anio' => 2026]);
    }

    #[Test]
    public function el_detalle_marca_las_cuentas_de_mano_de_obra_como_es_mo(): void
    {
        $this->assertContains('14200506', RedistribucionMoEspecialService::CUENTAS_MO);

        $this->bolsaConLineas();
        $svc = new DistribucionService();
        $det = $svc->detalleBolsaTerceros(['MTO0001'], 202611, 2026, 11);

        $lineas = collect($det['MTO0001']);
        $this->assertTrue((bool) $lineas->firstWhere('cuenta_14', '14200506')['es_mo'], 'La nómina debe marcarse es_mo.');
        $this->assertFalse((bool) $lineas->firstWhere('cuenta_14', '14203510')['es_mo'], 'La telefonía no es MO.');
    }

    #[Test]
    public function la_pantalla_de_otros_costos_no_muestra_las_nominas(): void
    {
        $this->bolsaConLineas();
        $op = User::factory()->create(['rol' => 'admin', 'activo' => true]);

        $det = $this->actingAs($op)
            ->get('/operativo/distribucion?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk()->viewData('detalleBolsas');

        $cuentas = collect($det['mantenimiento'] ?? [])->pluck('cuenta_14')->all();
        $this->assertNotContains('14200506', $cuentas, 'La nómina no debe aparecer en el detalle de otros costos.');
        $this->assertContains('14203510', $cuentas, 'El otro costo (telefonía) sí debe aparecer.');
    }
}

<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\ObraEstado;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * El panel "Estado del cierre" y el resumen cuentan como "Costos distribuidos" SOLO las obras
 * cerradas/parciales (lo que se contabiliza 14→61). Lo distribuido en obras ABIERTAS no suma.
 */
class CostosDistribuidosSoloCerradasParcialesTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre; // 7/2026

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function el_panel_no_cuenta_el_inventario_de_las_abiertas(): void
    {
        $d = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false,
        ]);
        // C-PAR: parcial, con inventario distribuido 1.000.000 → SÍ cuenta.
        ObraEstado::create(['codigo_proyecto' => 'C-PAR', 'estado' => 'parcial']);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'C-PAR',
            'cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'categoria' => 'MAT', 'nombre' => 'c',
            'monto_aplicar' => 1_000_000, 'es_provision' => false, 'estado' => 'ok']);
        // C-ABI: abierta (sin ObraEstado), con inventario distribuido 2.000.000 → NO debe contar.
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'C-ABI',
            'cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'categoria' => 'MAT', 'nombre' => 'c',
            'monto_aplicar' => 2_000_000, 'es_provision' => false, 'estado' => 'ok']);

        $resp = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk();

        $det = $resp->viewData('costoDetPorDepto');
        // Inventario distribuido de mantenimiento = solo C-PAR (1.000.000), NO incluye C-ABI (2.000.000).
        $this->assertEqualsWithDelta(1_000_000, (float) ($det['mantenimiento']['inventario'] ?? 0), 1);
    }
}

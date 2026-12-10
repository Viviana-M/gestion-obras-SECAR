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

    #[Test]
    public function por_distribuir_es_el_saldo_1420_original_congelado(): void
    {
        // Cargo ORIGINAL de la 1420 por 5.000.000 (lo que hay por distribuir).
        \App\Models\RegistroFinanciero::create([
            'codigo_proyecto' => 'C-700', 'nombre_proyecto' => 'o', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -5_000_000, 'valor_debito' => 5_000_000,
            'valor_credito' => 0, 'mes' => 7, 'anio' => 2026, 'origen' => 'biable',
        ]);
        // Una APLICACIÓN de plano que acredita la 1420 NO debe reducir el "por distribuir" (congelado).
        \App\Models\RegistroFinanciero::create([
            'codigo_proyecto' => 'C-700', 'nombre_proyecto' => 'o', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => 2_000_000, 'valor_debito' => 0,
            'valor_credito' => 2_000_000, 'mes' => 7, 'anio' => 2026, 'origen' => 'distribucion_plano',
        ]);

        $resp = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk();

        $pd = $resp->viewData('porDistribuirPorDepto');
        $this->assertEqualsWithDelta(5_000_000, (float) ($pd['mantenimiento'] ?? 0), 1);
    }

    #[Test]
    public function el_ingreso_de_vdt_se_expone_para_el_panel(): void
    {
        // Venta directa (VDT): overhead que no pertenece a ningún departamento. Su ingreso se expone para
        // sumarlo al "Ingreso del mes" del panel y cuadrar con el ERP.
        \App\Models\RegistroFinanciero::create([
            'codigo_proyecto' => 'VDT001', 'nombre_proyecto' => 'Venta directa', 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 200_000, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => 7, 'anio' => 2026,
        ]);

        $resp = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk();

        $this->assertEqualsWithDelta(200_000, (float) $resp->viewData('vdtIngreso'), 1);
    }

    #[Test]
    public function el_informe_congelado_lista_solo_cerradas_parciales(): void
    {
        $d = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false,
        ]);
        ObraEstado::create(['codigo_proyecto' => 'C-PAR', 'estado' => 'parcial']);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'C-PAR',
            'cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'categoria' => 'MAT', 'nombre' => 'c',
            'monto_aplicar' => 1_000_000, 'es_provision' => false, 'estado' => 'ok']);
        // C-ABI: abierta (sin estado, sin ingreso) con inventario distribuido → NO debe listarse.
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'C-ABI',
            'cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'categoria' => 'MAT', 'nombre' => 'c',
            'monto_aplicar' => 2_000_000, 'es_provision' => false, 'estado' => 'ok']);

        $v = \App\Models\DistribucionVersion::create([
            'distribucion_id' => $d->id, 'evento' => 'enviado', 'user_id' => $this->operador()->id, 'user_nombre' => 'X',
            'snapshot' => ['mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
                'todo' => ['ingreso' => 0, 'cat' => [], 'costo_total' => 0, 'mc_pesos' => 0, 'mc_pct' => null],
                'tabla' => [], 'tipos' => [], 'categorias' => []],
        ]);

        $resp = $this->actingAs($this->operador())
            ->get(route('operativo.distribucion.version', $v->id))->assertOk();

        $cods = collect($resp->viewData('detalleObras')['obras'] ?? [])->pluck('codigo')->all();
        $this->assertContains('C-PAR', $cods);
        $this->assertNotContains('C-ABI', $cods); // abierta: fuera del informe
    }
}

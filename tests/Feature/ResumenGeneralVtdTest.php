<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\Homologacion;
use App\Models\ObraEstado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Resumen GENERAL (consolidado de ambos departamentos) con la fila informativa de VTD, para conciliar
 * que el ingreso total cuadre con el sistema. VTD (ventas) no pertenece a ningún departamento ni se
 * distribuye: solo suma al ingreso como informativo. Los resúmenes por departamento NO llevan VTD.
 */
class ResumenGeneralVtdTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function ingreso(string $cod, float $monto): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => $monto, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => 10, 'anio' => 2026,
        ]);
    }

    private function escenario(int $uid): void
    {
        Homologacion::create(['cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'nombre' => 'Mat',
            'estructura' => 'EQU-MAT-SUM', 'vigente_desde' => 202001, 'version' => 1]);

        // Mantenimiento (C): ingreso 1.000.000, parcial, distribución enviada con inventario 300.000.
        $this->ingreso('C-900', 1_000_000);
        ObraEstado::create(['codigo_proyecto' => 'C-900', 'estado' => 'parcial', 'user_id' => $uid]);
        $dM = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);
        AplicacionCosto::create(['distribucion_id' => $dM->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'C-900', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 300_000, 'es_provision' => false, 'estado' => 'enviado']);

        // Instalaciones (O): ingreso 500.000, parcial, distribución enviada con inventario 100.000.
        $this->ingreso('O-900', 500_000);
        ObraEstado::create(['codigo_proyecto' => 'O-900', 'estado' => 'parcial', 'user_id' => $uid]);
        $dI = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);
        AplicacionCosto::create(['distribucion_id' => $dI->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-900', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 100_000, 'es_provision' => false, 'estado' => 'enviado']);

        // VTD (ventas, overhead): ingreso 200.000. No pertenece a ningún departamento.
        $this->ingreso('VTD001', 200_000);
    }

    #[Test]
    public function el_resumen_general_consolida_ambos_departamentos_y_muestra_vtd_informativo(): void
    {
        $uid = $this->operador()->id;
        $this->escenario($uid);

        $resp = $this->actingAs($this->operador())
            ->get(route('operativo.distribucion.resumen-general', ['mes' => 10, 'anio' => 2026]));
        $resp->assertOk();

        // El ingreso consolidado (ambos departamentos) NO incluye VTD.
        $this->assertEqualsWithDelta(1_500_000, $resp->viewData('todo')['ingreso'], 1);
        // VTD va aparte, informativo.
        $this->assertEqualsWithDelta(200_000, $resp->viewData('vtd_ingreso'), 1);
        // Lo distribuido (guardado) de ambos departamentos entra al consolidado: 300k + 100k = 400k.
        $this->assertEqualsWithDelta(400_000, $resp->viewData('todo')['costo_total'], 1);

        // La vista muestra la fila VTD y el total con VTD (1.500.000 + 200.000 = 1.700.000).
        $resp->assertSee('VTD', false);
        $resp->assertSee('Ingreso total + VTD', false);
        $resp->assertSee('1.700.000', false);
    }

    #[Test]
    public function el_resumen_por_departamento_no_incluye_vtd(): void
    {
        $uid = $this->operador()->id;
        $this->escenario($uid);

        $resp = $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.resumen'), ['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento']);
        $resp->assertOk();

        // El resumen por departamento no trae VTD (vtd_ingreso = 0) y no muestra la fila informativa.
        $this->assertEqualsWithDelta(0, $resp->viewData('vtd_ingreso') ?? 0, 1);
        $resp->assertDontSee('Ingreso total + VTD', false);
    }

    #[Test]
    public function el_excel_general_incluye_la_fila_de_vtd(): void
    {
        $uid = $this->operador()->id;
        $this->escenario($uid);

        Excel::fake();
        $this->actingAs($this->operador())
            ->get(route('operativo.distribucion.resumen-general', ['mes' => 10, 'anio' => 2026, 'descargar' => 1]))
            ->assertOk();

        Excel::assertDownloaded('Resumen_general_Octubre_2026.xlsx', function ($export) {
            $plano = json_encode($export->array(), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('VTD (ingreso informativo)', $plano);
            $this->assertStringContainsString('INGRESO TOTAL + VTD', $plano);
            return true;
        });
    }
}

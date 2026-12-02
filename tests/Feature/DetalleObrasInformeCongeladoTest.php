<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\ManoObraAsignacion;
use App\Models\ObservacionObra;
use App\Models\Provision;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El Informe de costos (congelado) muestra, además del resumen, el DETALLE POR OBRA del período enviado,
 * en solo lectura y con las cifras CONGELADAS: se reconstruye desde AplicacionCosto de la distribución
 * enviada + provisión / MO / notas del período, igual que el "Excel por obra". No se mueve aunque
 * contabilidad aplique el plano (que baja el saldo de la cuenta 14).
 */
class DetalleObrasInformeCongeladoTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function rf(string $cod, string $cm, float $er, string $cc, string $origen = 'biable'): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => $cc,
            'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
            'origen' => $origen, 'mes' => 10, 'anio' => 2026,
        ]);
    }

    #[Test]
    public function el_informe_congelado_muestra_el_detalle_por_obra_con_saldos_margen_y_notas(): void
    {
        // Instalaciones (prefijo O) oct-2026, obra con todas las piezas del costo.
        $this->rf('O-9001', 'Ingreso', 1_000_000, '41350100');
        $this->rf('O-9001', 'Costos por aplicar', -500_000, '14200105');  // pend 500k (rest = 500k - 300k = 200k)

        $d = Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false,
            'enviado_at' => now(),
        ]);
        // Inventario en tránsito propio (300k) + otros costos desde bolsa (200k).
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-9001', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 300_000, 'es_provision' => false, 'estado' => 'enviado']);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-9001', 'cuenta_14' => '14200530', 'cuenta_61' => '61350105',
            'categoria' => 'MAT', 'nombre' => 'otros', 'monto_aplicar' => 200_000, 'es_provision' => false,
            'origen_bolsa' => 'IN-UN1', 'estado' => 'enviado']);
        // Provisión (50k) y mano de obra (100k) del depto.
        Provision::create(['codigo_proyecto' => 'O-9001', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000, 'descripcion' => 'x',
            'mes' => 10, 'anio' => 2026, 'estado' => 'activa']);
        UnBolsa::create(['codigo' => 'IN-UN1', 'departamento' => 'instalaciones', 'nombre' => 'UN IN', 'activo' => true]);
        ManoObraAsignacion::create(['bolsa_un' => 'IN-UN1', 'cuenta_14' => '14200530', 'obra_destino' => 'O-9001',
            'monto' => 100_000, 'mes' => 10, 'anio' => 2026, 'persona' => '123', 'tercero' => '123',
            'tercero_nombre' => 'Juan', 'origen' => 'manual']);
        // Nota del coordinador del período.
        ObservacionObra::create(['codigo_proyecto' => 'O-9001', 'mes' => 10, 'anio' => 2026,
            'observacion' => 'Obra con retraso en materiales']);

        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'enviado',
            'user_nombre' => 'x', 'snapshot' => ['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'bolsas' => []]]);

        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();

        // Tabla de detalle por obra, en solo lectura, con la obra y su nota.
        $resp->assertSee('Detalle por obra (congelado al enviar)', false);
        $resp->assertSee('O-9001', false);
        $resp->assertSee('Obra con retraso en materiales', false);

        // TOTAL distribuido = inv(300k) + otros(200k) + MO(100k) + prov(50k) = 650k.
        $resp->assertSee('$650.000', false);
        // Margen del mes = ingreso(1.000.000) - costo(650.000) = 350.000.
        $resp->assertSee('$350.000', false);
    }

    #[Test]
    public function el_detalle_por_obra_no_se_calcula_para_un_evento_guardado_no_enviado(): void
    {
        // Un evento "guardado" (no enviado/reenviado) no es informe congelado: no trae detalle por obra.
        $d = Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false,
        ]);
        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'guardado',
            'user_nombre' => 'x', 'snapshot' => ['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones']]);

        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();
        $resp->assertDontSee('Detalle por obra (congelado al enviar)', false);
    }
}

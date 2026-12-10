<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\ObraEstado;
use App\Models\ObservacionObra;
use App\Models\Provision;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * El Informe de costos (congelado) muestra, además del resumen, el DETALLE POR OBRA del período enviado,
 * en solo lectura y con las cifras CONGELADAS: se reconstruye desde AplicacionCosto de la distribución
 * enviada + provisión / MO del período, y las NOTAS del coordinador quedan congeladas en el snapshot
 * tomado AL ENVIAR (no se mueven aunque después se editen las observaciones). No cambia aunque
 * contabilidad aplique el plano (que baja el saldo de la cuenta 14).
 */
class DetalleObrasInformeCongeladoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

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

        // Versión enviada CON snapshot de notas congeladas (la nota del envío).
        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'enviado',
            'user_nombre' => 'x', 'snapshot' => ['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones',
                'bolsas' => [], 'notas' => ['O-9001' => 'Obra con retraso en materiales']]]);

        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();

        // Tabla de detalle por obra, en solo lectura, con la obra y su nota congelada.
        $resp->assertSee('Detalle por obra (congelado al enviar)', false);
        $resp->assertSee('O-9001', false);
        $resp->assertSee('Obra con retraso en materiales', false);
        $resp->assertDontSee('Notas no congeladas', false);   // sí hay snapshot de notas

        // TOTAL distribuido = inv(300k) + otros(200k) + MO(100k) + prov(50k) = 650k.
        $resp->assertSee('$650.000', false);
        // Margen del mes = ingreso(1.000.000) - costo(650.000) = 350.000.
        $resp->assertSee('$350.000', false);
    }

    #[Test]
    public function las_notas_se_congelan_al_enviar_y_el_informe_no_cambia_si_luego_se_editan(): void
    {
        // Homologación mínima para que el envío (bolsasGrandes) corra sin problemas.
        Homologacion::create(['cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'nombre' => 'Mat',
            'estructura' => 'EQU-MAT-SUM', 'vigente_desde' => 202001, 'version' => 1]);
        // Obra de mantenimiento (prefijo C) con ingreso y saldo 14, y una nota del coordinador.
        RegistroFinanciero::create(['codigo_proyecto' => 'C-1', 'nombre_proyecto' => 'Obra C1', 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 5_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 10, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => 'C-1', 'nombre_proyecto' => 'Obra C1', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -2_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 10, 'anio' => 2026, 'origen' => 'biable']);
        ObservacionObra::create(['codigo_proyecto' => 'C-1', 'mes' => 10, 'anio' => 2026, 'observacion' => 'Nota original del envio']);

        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false]);

        $this->abrirCierre(10, 2026);

        // ENVIAR: debe congelar la nota en el snapshot de la versión.
        $this->actingAs($this->operador())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'enviar', 'dist' => $d->id, 'mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'aplicar' => ['C-1' => ['14200105' => 1_000_000]], 'estado_obra' => ['C-1' => 'parcial'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $ver = DistribucionVersion::where('distribucion_id', $d->id)->where('evento', 'enviado')->latest('id')->first();
        $this->assertNotNull($ver);
        $this->assertSame('Nota original del envio', $ver->snapshot['notas']['C-1'] ?? null,
            'Al enviar se debe congelar la observación de la obra en el snapshot.');

        // Después del envío, el coordinador EDITA la observación.
        ObservacionObra::where('codigo_proyecto', 'C-1')->where('mes', 10)->where('anio', 2026)
            ->update(['observacion' => 'Nota EDITADA despues del envio']);

        // El informe congelado sigue mostrando la nota del ENVÍO, no la editada.
        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();
        $resp->assertSee('Nota original del envio', false);
        $resp->assertDontSee('Nota EDITADA despues del envio', false);
        $resp->assertDontSee('Notas no congeladas', false);
    }

    #[Test]
    public function un_envio_sin_snapshot_de_notas_muestra_las_actuales_con_aviso(): void
    {
        // Envío previo al congelado de notas: el snapshot no trae 'notas'. Se muestran las actuales
        // del período y la vista avisa que no están congeladas.
        $this->rf('O-9500', 'Ingreso', 1_000_000, '41350100');
        $this->rf('O-9500', 'Costos por aplicar', -300_000, '14200105');

        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-9500', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 100_000, 'es_provision' => false, 'estado' => 'enviado']);
        ObservacionObra::create(['codigo_proyecto' => 'O-9500', 'mes' => 10, 'anio' => 2026, 'observacion' => 'Nota actual sin congelar']);

        // snapshot SIN 'notas'.
        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'enviado', 'user_nombre' => 'x',
            'snapshot' => ['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'bolsas' => []]]);

        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();
        $resp->assertSee('Detalle por obra (congelado al enviar)', false);
        $resp->assertSee('Nota actual sin congelar', false);        // cae a las actuales
        $resp->assertSee('Notas no congeladas', false);             // con el aviso
    }

    #[Test]
    public function el_excel_del_informe_congelado_trae_resumen_y_detalle_por_obra_como_en_pantalla(): void
    {
        // Obra enviada con ingreso y un inventario aplicado (para que aparezca en el detalle por obra).
        $this->rf('O-9001', 'Ingreso', 1_000_000, '41350100');
        $this->rf('O-9001', 'Costos por aplicar', -500_000, '14200105');
        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-9001', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 300_000, 'es_provision' => false, 'estado' => 'enviado']);

        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'enviado', 'user_nombre' => 'x',
            'snapshot' => [
                'mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones',
                'tabla'      => ['obras' => ['ingreso' => 1_000_000, 'cat' => [], 'costo_total' => 300_000, 'mc_pesos' => 700_000, 'mc_pct' => 70]],
                'todo'       => ['ingreso' => 1_000_000, 'cat' => [], 'costo_total' => 300_000, 'mc_pesos' => 700_000, 'mc_pct' => 70],
                'tipos'      => ['obras' => 'Obras'],
                'categorias' => ['EQU-MAT-SUM' => 'Equipos y materiales'],
                'notas'      => ['O-9001' => 'Nota del coordinador'],
            ]]);

        Excel::fake();
        $this->actingAs($this->operador())
            ->get(route('operativo.distribucion.version', ['version' => $ver->id, 'formato' => 'excel']))
            ->assertOk();

        Excel::assertDownloaded('Informe_Octubre_2026_v'.$ver->id.'.xlsx', function ($export) {
            $sheets = $export->sheets();
            $this->assertCount(2, $sheets); // Resumen + Por obra (sin la hoja de otros costos)
            $this->assertInstanceOf(\App\Exports\ResumenDistribucionExport::class, $sheets[0]);
            $this->assertInstanceOf(\App\Exports\ReporteObrasExport::class, $sheets[1]);

            // La hoja por obra tiene las MISMAS columnas que la pantalla (con Notas, sin Cliente ni Ajuste).
            $rows = $sheets[1]->array();
            $head = $rows[0];
            $this->assertSame(['Código', 'Proyecto', 'Estado', 'Ingreso del mes', 'Inventario en tránsito',
                'Otros costos', 'Mano de obra', 'Provisión', 'TOTAL distribuido', 'Costo total del mes',
                'Margen del mes ($)', 'Margen (%)', 'Inv. por aplicar', 'Saldo en tránsito', 'Notas del coordinador'], $head);
            $this->assertNotContains('Cliente', $head);
            $this->assertNotContains('Ajuste contable (reverso)', $head);
            // La obra y su nota aparecen.
            $plano = json_encode($rows);
            $this->assertStringContainsString('O-9001', $plano);
            $this->assertStringContainsString('Nota del coordinador', $plano);
            return true;
        });
    }

    #[Test]
    public function el_informe_lista_solo_las_obras_distribuidas_en_esa_distribucion(): void
    {
        $uid = $this->operador()->id;

        // O-100: distribuida en esta distribución (tiene AplicacionCosto) → debe aparecer.
        $this->rf('O-100', 'Ingreso', 1_000_000, '41350100');
        $this->rf('O-100', 'Costos por aplicar', -300_000, '14200105');
        // O-200: solo FACTURÓ este mes, sin distribución → NO debe aparecer.
        $this->rf('O-200', 'Ingreso', 500_000, '41350100');
        // O-300: cerrada SIN movimiento ($0), solo marcada cerrada → NO debe aparecer.
        ObraEstado::create(['codigo_proyecto' => 'O-300', 'estado' => 'cerrada', 'user_id' => $uid]);

        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'O-100', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'inv', 'monto_aplicar' => 300_000, 'es_provision' => false, 'estado' => 'enviado']);

        $ver = DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'enviado', 'user_nombre' => 'x',
            'snapshot' => ['mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'bolsas' => []]]);

        $resp = $this->actingAs($this->operador())->get(route('operativo.distribucion.version', $ver->id));
        $resp->assertOk();
        $resp->assertSee('O-100', false);       // distribuida → sí
        $resp->assertDontSee('O-200', false);    // solo facturó → no
        $resp->assertDontSee('O-300', false);    // cerrada en $0 → no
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

<?php

namespace Tests\Feature;

use App\Models\AutoliquidacionAporte;
use App\Models\FichaProyecto;
use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\ObraEstado;
use App\Models\PlanoAplicado;
use App\Models\RegistroFinanciero;
use App\Models\TerceroManoObra;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Mano de obra DIRECTA integrada en el grid de bolsas: costo completo por persona (maestro Mano de
 * obra directa) usando el mismo cruce por cédula del plano de MO de apoyo (salario cuenta 14 +
 * seguridad social de la autoliquidación), asignación por persona → obra, subtotales, resumen y
 * plano 14→61 preservando persona + obra destino.
 */
class DistribucionManoObraTest extends TestCase
{
    use RefreshDatabase;

    private function op(string $nivel = 'editar'): User
    {
        return User::factory()->create([
            'rol' => 'operacion', 'activo' => true, 'permisos_modulos' => ['operacion' => $nivel],
        ]);
    }

    private function homolog(string $c14, string $c61, string $estructura): void
    {
        Homologacion::create(['cuenta_14' => $c14, 'cuenta_61' => $c61, 'nombre' => 'H',
            'estructura' => $estructura, 'vigente_desde' => 202001, 'vigente_hasta' => null, 'version' => 1]);
    }

    /** Línea de la cuenta 14 de una bolsa con un tercero. estado_er negativo = pendiente. */
    private function rf(string $bolsa, string $c14, string $doc, string $nom, float $monto, int $mes = 5, int $anio = 2026): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $bolsa, 'nombre_proyecto' => 'Bolsa', 'cuenta_contable' => $c14,
            'cuenta_mayor' => 'Costos por aplicar', 'tercero_dcto' => $doc, 'razon_social' => $nom,
            'estado_er' => -abs($monto), 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => $mes, 'anio' => $anio, 'origen' => 'biable',
        ]);
    }

    /**
     * Escenario base: Juan (maestro Mano de obra directa) con salario 500k en la cuenta 14200530 de
     * MTO00099 y 100k de seguridad social en la autoliquidación (fondo 800100). Además materiales
     * 200k (no MO). Costo completo de Juan = 600k. Total bolsa = 800k.
     */
    private function base(): void
    {
        $this->homolog('14200530', '73950505', 'MOI');          // MO (está en CUENTAS_MO)
        $this->homolog('14209905', '61350105', 'EQU-MAT-SUM');  // materiales (resto) — bolsa = solo 1420xx
        TerceroManoObra::create(['cedula' => '111', 'nombre' => 'Juan Perez', 'departamento' => 'mantenimiento', 'activo' => true]);

        $this->rf('MTO00099', '14200530', '111', 'Juan Perez', 500000);  // salario de Juan
        $this->rf('MTO00099', '14200530', '800100', 'EPS SURA', 100000); // seguridad social (fondo) en la 14
        $this->rf('MTO00099', '14209905', '900', 'Ferreteria', 200000);  // materiales (resto), cuenta 1420

        AutoliquidacionAporte::create([
            'cedula' => '800100', 'razon_social' => 'EPS SURA', 'empleado' => '111', 'empleado_nombre' => 'Juan Perez',
            'id_cuenta' => '14200530', 'aporte_empresa' => 100000, 'aporte_empleado' => 0, 'mes' => 5, 'anio' => 2026,
        ]);

        FichaProyecto::create(['codigo_proyecto' => 'OB1', 'nombre_obra' => 'Obra 1', 'activa' => true]);
        FichaProyecto::create(['codigo_proyecto' => 'OB2', 'nombre_obra' => 'Obra 2', 'activa' => true]);
        // Obras en trabajo (parciales): la MO se reconoce como costo (14→61) en obras que contabilizan.
        ObraEstado::create(['codigo_proyecto' => 'OB1', 'estado' => 'parcial']);
        ObraEstado::create(['codigo_proyecto' => 'OB2', 'estado' => 'parcial']);
    }

    private function bolsaMto($resp)
    {
        return collect($resp->viewData('bolsas'))->firstWhere('codigo', 'mantenimiento');
    }

    // ─────────── Grid: costo por persona y subtotales ───────────

    #[Test]
    public function la_seguridad_social_no_cruza_de_departamento_en_la_vista_combinada(): void
    {
        // Juan es personal de MANTENIMIENTO con salario y SS (fondo Colpensiones) en la autoliquidación,
        // pero NO hay línea de ese fondo en mantenimiento. En cambio, una obra de INSTALACIONES tiene su
        // propia línea de Colpensiones. En la vista combinada (sin departamento) la SS de Juan NO debe
        // drenarse de la línea de instalaciones (antes se contaba como MO de instalaciones).
        $this->homolog('14200530', '73950505', 'MOI');
        TerceroManoObra::create(['cedula' => '111', 'nombre' => 'Juan Perez', 'departamento' => 'mantenimiento', 'activo' => true]);
        $this->rf('MTO00099', '14200530', '111', 'Juan Perez', 500000);   // salario de Juan (mantenimiento)
        AutoliquidacionAporte::create([
            'cedula' => '899999', 'razon_social' => 'COLPENSIONES', 'empleado' => '111', 'empleado_nombre' => 'Juan Perez',
            'id_cuenta' => '14200530', 'aporte_empresa' => 100000, 'aporte_empleado' => 0, 'mes' => 5, 'anio' => 2026,
        ]);
        $this->rf('INS00099', '14200530', '899999', 'COLPENSIONES', 300000); // Colpensiones en una obra de instalaciones

        $svc = app(\App\Services\DistribucionService::class);
        $periodo = \App\Models\Homologacion::periodo(2026, 5);
        $bolsas = collect($svc->bolsasGrandes(null, $periodo, 2026, 5))->keyBy('codigo');

        // Instalaciones: la SS de mantenimiento no cruza → MO = $0 y los $300k quedan como otros costos.
        $this->assertEqualsWithDelta(0, $bolsas['instalaciones']['mano_obra'], 1);
        $this->assertEqualsWithDelta(300000, $bolsas['instalaciones']['otros_neto'], 1);
        // Mantenimiento: se extrae el salario de Juan (500k); su SS no tiene línea en mantenimiento.
        $this->assertEqualsWithDelta(500000, $bolsas['mantenimiento']['mano_obra'], 1);
    }

    #[Test]
    public function instalaciones_no_tiene_mano_de_obra_aunque_un_costo_caiga_en_su_bolsa(): void
    {
        $this->base(); // Juan (maestro mantenimiento) con su MO en MTO00099.
        // Pedro, personal de MANTENIMIENTO, con un costo que cae en la bolsa de INSTALACIONES (INS00099)
        // —p. ej. por coincidencia de nombre con un tercero de esa bolsa—. NO debe contar como MO de
        // instalaciones (su maestro no tiene personal); el valor queda como "otros costos" de la bolsa.
        TerceroManoObra::create(['cedula' => '222', 'nombre' => 'Pedro Gomez', 'departamento' => 'mantenimiento', 'activo' => true]);
        $this->rf('INS00099', '14200530', '222', 'Pedro Gomez', 300000);

        $svc = app(\App\Services\DistribucionService::class);
        $periodo = \App\Models\Homologacion::periodo(2026, 5);

        // Instalaciones: MO por persona = $0 y sin personal en "Ver personal".
        $ins = collect($svc->bolsasGrandes('instalaciones', $periodo, 2026, 5))->firstWhere('codigo', 'instalaciones');
        $this->assertNotNull($ins);
        $this->assertEqualsWithDelta(0, $ins['mano_obra'], 1);
        $this->assertCount(0, $ins['mo_personas']);
        // El valor NO se pierde: queda dentro de la bolsa como otros costos.
        $this->assertEqualsWithDelta(300000, $ins['otros_neto'], 1);

        // Mantenimiento: su MO no cambia (Juan 600k; Pedro no tiene costo en bolsas de mantenimiento).
        $mto = collect($svc->bolsasGrandes('mantenimiento', $periodo, 2026, 5))->firstWhere('codigo', 'mantenimiento');
        $this->assertEqualsWithDelta(600000, $mto['mano_obra'], 1);
    }

    #[Test]
    public function el_grid_abre_por_persona_del_maestro_con_su_costo_completo(): void
    {
        $this->base();

        $b = $this->bolsaMto($this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento'));

        $this->assertNotNull($b);
        // Costo completo de Juan = salario 500k + seguridad social 100k = 600k.
        $personas = collect($b['mo_personas'])->keyBy('cedula');
        $this->assertCount(1, $personas);
        $this->assertEqualsWithDelta(600000, $personas['111']['total'], 1);
        $this->assertCount(2, $personas['111']['buckets']); // salario + SS

        // DOS pools distintos (no sumados): "Otros costos" = la bolsa MENOS la MO del personal
        // (800k − 600k = 200k, materiales); "Mano de obra" = 600k (Juan). El saldo de la cuenta 14 de
        // la bolsa sigue siendo 800k (la MO se reclasifica al distribuirla por persona).
        $this->assertEqualsWithDelta(800000, $b['total'], 1);        // saldo cuenta 14 de la bolsa
        $this->assertEqualsWithDelta(200000, $b['otros_costos'], 1); // otros costos = bolsa − MO
        $this->assertEqualsWithDelta(600000, $b['mano_obra'], 1);    // pool de MO del personal
        $this->assertEqualsWithDelta(600000, $b['total_mo'], 1);     // alias retrocompat
        $this->assertEqualsWithDelta(200000, $b['total_sinmo'], 1);  // alias retrocompat (otros costos)
    }

    #[Test]
    public function el_desglose_por_persona_trae_los_conceptos_que_suman_el_total(): void
    {
        $this->base();

        $porCed = app(\App\Services\DistribucionService::class)->manoObraDirectaPorPersona(['MTO00099'], 2026, 5);
        $this->assertArrayHasKey('111', $porCed);
        $conceptos = $porCed['111']['conceptos'] ?? [];

        // Hay desglose (salario + seguridad social) y la suma de conceptos = total de la persona (600k).
        $this->assertGreaterThanOrEqual(2, count($conceptos));
        $this->assertEqualsWithDelta(600000, collect($conceptos)->sum('monto'), 1);
        $this->assertTrue(collect($conceptos)->contains(fn ($c) => abs($c['monto'] - 500000) < 1)); // salario
        $this->assertTrue(collect($conceptos)->contains(fn ($c) => abs($c['monto'] - 100000) < 1)); // SS/parafiscal
    }

    #[Test]
    public function la_tarjeta_muestra_otros_costos_y_mano_de_obra_como_dos_subtemas(): void
    {
        $this->base();

        $resp = $this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento')->assertOk();
        $html = $resp->getContent();

        // Dos valores separados + total en la tarjeta de la bolsa.
        $this->assertStringContainsString('Otros costos', $html);
        $this->assertStringContainsString('Mano de obra', $html);
        $this->assertStringContainsString('Total del área', $html);
        // Otros costos neto 200.000 (materiales, sin reversado); MO 600.000; total 800.000.
        $this->assertStringContainsString('$200.000', $html);
        $this->assertStringContainsString('$600.000', $html);
        $this->assertStringContainsString('$800.000', $html);

        // Identidad: otros costos (neto) + mano de obra = total bolsa (neto).
        $b = $this->bolsaMto($resp);
        $this->assertEqualsWithDelta(200000, $b['otros_neto'], 1);
        $this->assertEqualsWithDelta(600000, $b['mano_obra'], 1);
        $this->assertEqualsWithDelta($b['otros_neto'] + $b['mano_obra'], $b['neto'], 1);
    }

    #[Test]
    public function la_mano_de_obra_se_abre_dentro_de_la_tarjeta_de_bolsa(): void
    {
        $this->base();

        $html = $this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // La caja "Mano de obra" de la tarjeta abre el panel del personal (ya no es un banner suelto).
        $this->assertStringContainsString("toggleMoPanel('mantenimiento')", $html);
        $this->assertStringContainsString('id="mo-panel-mantenimiento"', $html);
        // El panel arranca colapsado y trae el personal con su Total MO + total de la sección.
        $this->assertMatchesRegularExpression('/id="mo-panel-mantenimiento"[^>]*display:none/', $html);
        $this->assertStringContainsString('Juan Perez', $html);
        $this->assertStringContainsString('Total MO', $html);
        $this->assertStringContainsString('Total mano de obra del personal', $html);
        // Cada persona es una fila expandible a su desglose por concepto.
        $this->assertStringContainsString('toggleMoPersona(', $html);
        $this->assertStringContainsString('mo-pers-det', $html);
    }

    #[Test]
    public function la_tarjeta_del_proyecto_tiene_la_asignacion_de_mano_de_obra(): void
    {
        $this->base();
        \App\Models\CierrePeriodo::create(['mes' => 5, 'anio' => 2026, 'abierto' => true]);
        // Obra abierta de mantenimiento (con saldo en cuenta 1420) para que renderice como tarjeta.
        RegistroFinanciero::create([
            'codigo_proyecto' => 'C-500', 'nombre_proyecto' => 'Obra C', 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 1000000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 5, 'anio' => 2026,
        ]);
        RegistroFinanciero::create([
            'codigo_proyecto' => 'C-500', 'nombre_proyecto' => 'Obra C', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -300000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 5, 'anio' => 2026,
        ]);

        $html = $this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // Dentro de la tarjeta del proyecto hay la asignación de MO: persona + monto + Asignar.
        $this->assertStringContainsString('mo-obra-sec" data-cod="C-500"', $html);
        $this->assertStringContainsString("asignarMo('C-500')", $html);
        $this->assertStringContainsString('data-mo-sel', $html);
        // Va DESPUÉS de "Asignar desde Otros costos".
        $this->assertLessThan(
            strpos($html, 'mo-obra-sec" data-cod="C-500"'),
            strpos($html, 'Asignar desde Otros costos')
        );
        // "Costo aplicado del mes" tiene id para recalcularse en vivo al asignar (ya no queda estático).
        $this->assertStringContainsString('id="costomes-C-500"', $html);
        // Botón primario evidente para abrir la distribución.
        $this->assertStringContainsString('id="distbtn-C-500"', $html);
        $this->assertStringContainsString("toggleObra('C-500')", $html);
        $this->assertStringContainsString('Distribuir costos', $html);
    }

    #[Test]
    public function una_persona_fuera_del_maestro_no_entra(): void
    {
        $this->base();
        // Otro tercero con MO en la bolsa, pero NO está en el maestro: no debe aparecer.
        $this->rf('MTO00099', '14200530', '222', 'Pedro Ajeno', 300000);

        $b = $this->bolsaMto($this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento'));

        $personas = collect($b['mo_personas'])->pluck('cedula')->all();
        $this->assertSame(['111'], $personas);
        $this->assertEqualsWithDelta(600000, $b['total_mo'], 1); // solo Juan
    }

    #[Test]
    public function el_disponible_de_la_bolsa_coincide_con_el_total_del_detalle(): void
    {
        $this->base(); // bolsa MTO00099 con Juan (maestro de personal), su SS y materiales.

        $svc = app(\App\Services\DistribucionService::class);
        $periodo = \App\Models\Homologacion::periodo(2026, 5);

        $b = collect($svc->bolsasGrandes('mantenimiento', $periodo, 2026, 5))
            ->firstWhere('codigo', 'mantenimiento');

        $codes = \App\Models\UnBolsa::where('departamento', 'mantenimiento')->where('activo', true)->pluck('codigo')->all();
        $detTotal = collect($svc->detalleBolsaTerceros($codes, $periodo, 2026, 5))
            ->flatten(1)->sum('monto_distribuir');

        // Lo clave: el "a distribuir" del recuadro de asignación = el total del detalle (misma fuente).
        $this->assertEqualsWithDelta($detTotal, $b['a_distribuir'], 1);
        // La mano de obra del personal (Juan) sigue intacta en su propia sección.
        $this->assertEqualsWithDelta(600000, $b['mano_obra'], 1);
    }

    /**
     * Cuando un reverso de SECAR consume parte de la mano de obra en la bolsa, esa MO ya no está para
     * extraer: "Otros costos" sube y "Mano de obra" baja a lo realmente extraído, pero el detalle sigue
     * cuadrando con "Otros costos neto". Reproduce el caso de mantenimiento en producción.
     */
    #[Test]
    public function un_reverso_que_consume_mano_de_obra_mantiene_el_detalle_cuadrado(): void
    {
        $this->base(); // Juan 500k salario + 100k SS (= 600k MO) + 200k materiales. Total 800k.
        // SECAR reversa 300k en la cuenta de MO (estado_er POSITIVO = saldo negativo que consume la MO).
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Bolsa', 'cuenta_contable' => '14200530',
            'cuenta_mayor' => 'Costos por aplicar', 'tercero_dcto' => '890319324', 'razon_social' => 'SECAR',
            'estado_er' => 300000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 5, 'anio' => 2026, 'origen' => 'biable',
        ]);

        $svc = app(\App\Services\DistribucionService::class);
        $periodo = \App\Models\Homologacion::periodo(2026, 5);
        $b = collect($svc->bolsasGrandes('mantenimiento', $periodo, 2026, 5))->firstWhere('codigo', 'mantenimiento');

        // Total bolsa = netos positivos = (500k+100k−300k) MO + 200k materiales = 500k.
        $this->assertEqualsWithDelta(500000, $b['total'], 1);
        // El reverso consumió 300k de la MO: queda 300k de MO extraíble (y 200k de otros costos).
        $this->assertEqualsWithDelta(300000, $b['mano_obra'], 1);
        $this->assertEqualsWithDelta(200000, $b['otros_costos'], 1);
        // Identidad contable: otros neto + mano de obra = neto de la cuenta 14.
        $this->assertEqualsWithDelta($b['otros_neto'] + $b['mano_obra'], $b['neto'], 1);

        // Y lo esencial: el total del detalle (suma de saldos) = "Otros costos neto" de la tarjeta.
        $codes = \App\Models\UnBolsa::where('departamento', 'mantenimiento')->where('activo', true)->pluck('codigo')->all();
        $sumDet = collect($svc->detalleBolsaTerceros($codes, $periodo, 2026, 5))->flatten(1)->sum('saldo');
        $this->assertEqualsWithDelta($b['otros_neto'], $sumDet, 1);
    }

    // ─────────── Guardar / validación ───────────

    #[Test]
    public function guarda_la_asignacion_por_persona_a_varias_obras(): void
    {
        $this->base();

        $this->actingAs($this->op())->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [
                ['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 400000],
                ['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB2', 'monto' => 200000],
            ],
        ])->assertRedirect()->assertSessionHas('success');

        // Se reparte por obra y por bucket (salario + SS), preservando persona.
        $this->assertEqualsWithDelta(400000, ManoObraAsignacion::where('obra_destino', 'OB1')->sum('monto'), 1);
        $this->assertEqualsWithDelta(200000, ManoObraAsignacion::where('obra_destino', 'OB2')->sum('monto'), 1);
        $this->assertSame('111', ManoObraAsignacion::first()->persona);
        // Cada obra se explota en dos filas (salario + SS).
        $this->assertSame(2, ManoObraAsignacion::where('obra_destino', 'OB1')->count());
    }

    #[Test]
    public function no_deja_asignar_mas_del_costo_de_la_persona(): void
    {
        $this->base();

        $this->actingAs($this->op())->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 700000]],
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(0, ManoObraAsignacion::count());
    }

    // ─────────── Precargar ───────────

    #[Test]
    public function precarga_las_proporciones_del_mes_anterior_con_el_costo_actual(): void
    {
        $this->base();
        foreach ([['OB1', 300000], ['OB2', 100000]] as [$obra, $monto]) {
            ManoObraAsignacion::create(['bolsa_un' => 'MTO00099', 'cuenta_14' => '14200530', 'persona' => '111',
                'tercero' => '111', 'obra_destino' => $obra, 'monto' => $monto, 'mes' => 4, 'anio' => 2026, 'origen' => 'manual']);
        }

        $this->actingAs($this->op())->post(route('operativo.mano-obra.precargar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
        ])->assertRedirect()->assertSessionHas('success');

        // Costo actual de Juan (600k) repartido en 75/25 (proporción del mes anterior).
        $may = ManoObraAsignacion::where('mes', 5)->where('anio', 2026)->get()
            ->groupBy('obra_destino')->map(fn ($g) => $g->sum('monto'));
        $this->assertEqualsWithDelta(450000, $may['OB1'], 1);
        $this->assertEqualsWithDelta(150000, $may['OB2'], 1);
    }

    #[Test]
    public function el_boton_precargar_mes_anterior_se_renderiza_sin_romper_la_vista(): void
    {
        // Regresión del 500 "Undefined variable $mesAnteriorNombre": esa variable se usaba en el
        // formulario "Precargar mes anterior" ANTES de definirse en la vista. Solo se dispara cuando
        // hay personal de MO + permiso de editar + asignaciones del mes anterior (moHayMesAnterior),
        // combinación que ningún test previo renderizaba, por eso el bug llegó a producción.
        $this->base();
        // El botón "Precargar" solo aparece con el período abierto (puedeEditar = operación + abierto).
        \App\Models\CierrePeriodo::create(['mes' => 5, 'anio' => 2026, 'abierto' => true]);
        // Asignación del mes anterior (abril 2026) → moHayMesAnterior = true → se renderiza el form.
        ManoObraAsignacion::create(['bolsa_un' => 'MTO00099', 'cuenta_14' => '14200530', 'persona' => '111',
            'tercero' => '111', 'obra_destino' => 'OB1', 'monto' => 300000, 'mes' => 4, 'anio' => 2026, 'origen' => 'manual']);

        $html = $this->actingAs($this->op('editar'))
            ->get('/operativo/distribucion?mes=5&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // El formulario aparece y usa el nombre del mes anterior sin lanzar "Undefined variable".
        $this->assertStringContainsString('Precargar mes anterior', $html);
        $this->assertStringContainsString('Abril 2026', $html);
    }

    // ─────────── Resumen ───────────

    #[Test]
    public function el_resumen_por_obra_cuadra_por_persona(): void
    {
        $this->base();
        $this->actingAs($this->op())->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [
                ['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 400000],
                ['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB2', 'monto' => 200000],
            ],
        ])->assertRedirect();

        $resp = $this->actingAs($this->op('ver'))->get(route('operativo.mano-obra.resumen', ['departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026]));
        $this->assertEqualsWithDelta(600000, $resp->viewData('total'), 1);
        $porObra = collect($resp->viewData('resumen'))->keyBy('obra');
        $this->assertEqualsWithDelta(400000, $porObra['OB1']['total'], 1);
        // Desglose por persona (agrega salario + SS en una sola línea de Juan).
        $this->assertCount(1, $porObra['OB1']['detalle']);
        $this->assertSame('111', $porObra['OB1']['detalle'][0]['tercero']);
        $this->assertEqualsWithDelta(400000, $porObra['OB1']['detalle'][0]['monto'], 1);
    }

    // ─────────── Aplicar 14→61 ───────────

    #[Test]
    public function aplicar_preserva_persona_y_obra_y_baja_el_saldo(): void
    {
        $this->base();
        $c = $this->op();
        $this->actingAs($c)->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 600000]],
        ])->assertRedirect();

        $this->actingAs($c)->post(route('operativo.mano-obra.aplicar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026, 'documento' => 9,
        ])->assertRedirect()->assertSessionHas('success');

        $plano = PlanoAplicado::where('tipo', 'mo_distribucion')->sole();
        $this->assertSame('MTO00099', $plano->bolsa_un);

        // CR la 14 en la bolsa (con el tercero del ERP: persona en salario, fondo en SS).
        $cr = RegistroFinanciero::where('origen', 'distribucion_plano')->where('cuenta_contable', '14200530')->get();
        $this->assertEqualsWithDelta(600000, $cr->sum('valor_credito'), 1);
        $this->assertSame(['MTO00099'], $cr->pluck('codigo_proyecto')->unique()->values()->all());
        $this->assertEqualsContains(['111', '800100'], $cr->pluck('tercero_dcto')->all());

        // DB la 61 homologada en la obra destino, siempre con la PERSONA.
        $db = RegistroFinanciero::where('origen', 'distribucion_plano')->where('cuenta_contable', '73950505')->get();
        $this->assertEqualsWithDelta(600000, $db->sum('valor_debito'), 1);
        $this->assertSame(['OB1'], $db->pluck('codigo_proyecto')->unique()->values()->all());
        $this->assertSame(['111'], $db->pluck('tercero_dcto')->unique()->values()->all());

        // El saldo de la 14 en la bolsa quedó en cero (se aplicó el costo completo).
        $neto = RegistroFinanciero::where('codigo_proyecto', 'MTO00099')->where('cuenta_contable', '14200530')->sum('estado_er');
        $this->assertEqualsWithDelta(0, $neto, 1);
    }

    #[Test]
    public function reaplicar_reemplaza_no_acumula(): void
    {
        $this->base();
        $c = $this->op();
        $this->actingAs($c)->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 600000]],
        ])->assertRedirect();

        $this->actingAs($c)->post(route('operativo.mano-obra.aplicar'), ['departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026])->assertRedirect();
        $this->actingAs($c)->post(route('operativo.mano-obra.aplicar'), ['departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026])->assertRedirect();

        $this->assertSame(1, PlanoAplicado::where('tipo', 'mo_distribucion')->count());
        $this->assertSame(4, RegistroFinanciero::where('origen', 'distribucion_plano')->count()); // 2 CR + 2 DB
    }

    #[Test]
    public function un_usuario_solo_lectura_no_puede_guardar(): void
    {
        $this->base();

        $this->actingAs($this->op('ver'))->post(route('operativo.mano-obra.guardar'), [
            'departamento' => 'mantenimiento', 'mes' => 5, 'anio' => 2026,
            'asignaciones' => [['cedula' => '111', 'nombre' => 'Juan Perez', 'obra' => 'OB1', 'monto' => 100000]],
        ])->assertForbidden();
    }

    /** Helper: los valores esperados están todos presentes (en cualquier orden). */
    private function assertEqualsContains(array $esperados, array $reales): void
    {
        foreach ($esperados as $e) $this->assertContains($e, $reales);
    }

    #[Test]
    public function las_cuentas_de_mano_de_obra_incluyen_14200515_y_14200548(): void
    {
        // El cliente reportó que Diana (14200515) y Arley (14200548) no se llamaban en el plano porque
        // esas cuentas no estaban reconocidas como mano de obra. Deben estar en la lista para entrar al
        // cruce de MO y a su plano.
        $cuentas = \App\Services\RedistribucionMoEspecialService::CUENTAS_MO;
        $this->assertContains('14200515', $cuentas);
        $this->assertContains('14200548', $cuentas);
    }

    #[Test]
    public function una_linea_en_14200515_cuenta_como_mano_de_obra_en_la_bolsa(): void
    {
        // Una línea en la cuenta 14200515 (ahora reconocida como MO) de una persona del maestro entra como
        // mano de obra de la bolsa (no como otros costos), igual que el resto de cuentas de MO.
        $this->homolog('14200515', '73950505', 'MOI');
        TerceroManoObra::create(['cedula' => '111', 'nombre' => 'Diana', 'departamento' => 'mantenimiento', 'activo' => true]);
        $this->rf('MTO00099', '14200515', '111', 'Diana', 545_685);

        $svc = app(\App\Services\DistribucionService::class);
        $periodo = \App\Models\Homologacion::periodo(2026, 5);
        $bolsas = collect($svc->bolsasGrandes('mantenimiento', $periodo, 2026, 5))->keyBy('codigo');

        $this->assertEqualsWithDelta(545_685, $bolsas['mantenimiento']['mano_obra'], 1);
    }
}

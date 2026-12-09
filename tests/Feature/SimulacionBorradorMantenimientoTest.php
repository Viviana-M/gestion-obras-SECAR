<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * SIMULACIÓN con datos reales del Excel de mantenimiento (octubre 2026): se arma un borrador NUEVO y
 * dos personas reparten partes distintas AL MISMO TIEMPO, para comprobar si se guarda, se pisa o cómo
 * queda. Códigos de OT y cuentas 14 tomados del Excel; los montos son los del detalle de la bolsa.
 */
class SimulacionBorradorMantenimientoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private int $mes = 10;
    private int $anio = 2026;

    private function operador(string $nombre): User
    {
        return User::factory()->create([
            'name' => $nombre, 'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    /** Siembra una OT de mantenimiento: ingreso del mes + saldo 1420 (lo distribuible) en su cuenta 14. */
    private function sembrarOT(string $cod, string $cuenta14, float $monto): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'OT '.$cod,
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => max($monto * 2, 2000000),
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => $this->mes, 'anio' => $this->anio]);
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'OT '.$cod,
            'cuenta_contable' => $cuenta14, 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -$monto,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => $this->mes, 'anio' => $this->anio]);
    }

    private function totalObra(Distribucion $d, string $cod): float
    {
        return (float) AplicacionCosto::where('distribucion_id', $d->id)->where('codigo_proyecto', $cod)->sum('monto_aplicar');
    }

    /** Un guardado "como el navegador": manda solo las obras tocadas, su base y el candado. */
    private function guardar(User $u, array $aplicar, array $editadas, array $base, ?int $distId, ?int $lock)
    {
        $payload = [
            'accion' => 'guardar', 'mes' => $this->mes, 'anio' => $this->anio, 'departamento' => 'mantenimiento',
            'aplicar' => $aplicar, 'obras_editadas' => $editadas, 'obras_base' => $base,
        ];
        if ($distId !== null) $payload['dist'] = $distId;
        if ($lock !== null) $payload['lock_version'] = $lock;
        return $this->actingAs($u)->postJson(route('operativo.distribucion.guardar'), $payload);
    }

    #[Test]
    public function dos_personas_reparten_octubre_en_paralelo_sin_pisarse(): void
    {
        $this->abrirCierre($this->mes, $this->anio);

        // ── Datos REALES del Excel de octubre (código OT + cuenta 14 + monto a distribuir) ──
        // Parte de MANTENIMIENTO-A (la hace la persona 1) y parte de MANTENIMIENTO-B (la persona 2).
        $parteA = [
            ['MO008466', '14200506', 2500000],
            ['MO008474', '14200584', 1800000],
            ['MO008484', '14200570', 1567987],
            ['MO008485', '14200536',  797501],
            ['C1101401', '14200527',  793035],
            ['C1218701', '14203510',  769877],
        ];
        $parteB = [
            ['C1219101', '14204595',  755624],
            ['R0038135', '14200530',  706045],
            ['R0038391', '14208003',  600000],
            ['R0038470', '14200563',  581849],
            ['GM000002', '14200506',  450000],
            ['GM000006', '14200584',  400000],
        ];
        foreach (array_merge($parteA, $parteB) as [$cod, $cta, $monto]) $this->sembrarOT($cod, $cta, $monto);

        $ana  = $this->operador('Ana (persona 1)');
        $beto = $this->operador('Beto (persona 2)');

        // ── Persona 1 (Ana) abre un borrador NUEVO y guarda SU parte ──
        $aplA = []; $edA = []; $baseA = [];
        foreach ($parteA as [$cod, $cta, $monto]) { $aplA[$cod] = [$cta => $monto]; $edA[] = $cod; $baseA[$cod] = 0; }
        $r1 = $this->guardar($ana, $aplA, $edA, $baseA, null, null)->assertOk()->assertJson(['ok' => true]);
        $distId = $r1->json('dist');
        $this->assertNotNull($distId, 'El primer guardado debe crear el borrador.');

        // ── Persona 2 (Beto) entró ANTES de que existiera el borrador (sin dist ni candado) y guarda SU
        //    parte AL MISMO TIEMPO. Aquí es donde antes se pisaba el trabajo de Ana. ──
        $aplB = []; $edB = []; $baseB = [];
        foreach ($parteB as [$cod, $cta, $monto]) { $aplB[$cod] = [$cta => $monto]; $edB[] = $cod; $baseB[$cod] = 0; }
        $this->guardar($beto, $aplB, $edB, $baseB, null, null)->assertOk()->assertJson(['ok' => true]);

        // ── Resultado: debe haber UN solo borrador con las 12 OT (las 6 de Ana + las 6 de Beto) ──
        $borradores = Distribucion::where('mes', $this->mes)->where('anio', $this->anio)
            ->where('departamento', 'mantenimiento')->where('tipo', 'obras')->get();
        $this->assertCount(1, $borradores, 'Debe quedar UN solo borrador, no dos duplicados.');
        $d = $borradores->first();

        $lineas = "\n╔═══════════════════════════════════════════════════════════════════╗\n";
        $lineas .= "║  SIMULACIÓN · Borrador nuevo de mantenimiento 10/2026                ║\n";
        $lineas .= "║  Ana reparte 6 OT y Beto otras 6, AL MISMO TIEMPO                    ║\n";
        $lineas .= "╚═══════════════════════════════════════════════════════════════════╝\n";
        $totalEsperado = 0;
        foreach (['Ana' => $parteA, 'Beto' => $parteB] as $quien => $parte) {
            $lineas .= "\n  ── Lo que repartió $quien ──\n";
            foreach ($parte as [$cod, $cta, $monto]) {
                $guardado = $this->totalObra($d, $cod);
                $ok = abs($guardado - $monto) < 1 ? 'OK' : '✗ DIFERENTE';
                $lineas .= sprintf("   %-10s cta %-9s  esperado \$%s  →  guardado \$%s  [%s]\n",
                    $cod, $cta, number_format($monto, 0, ',', '.'), number_format($guardado, 0, ',', '.'), $ok);
                $totalEsperado += $monto;
            }
        }
        $totalGuardado = (float) AplicacionCosto::where('distribucion_id', $d->id)->sum('monto_aplicar');
        $obrasGuardadas = AplicacionCosto::where('distribucion_id', $d->id)->distinct('codigo_proyecto')->count('codigo_proyecto');
        $lineas .= sprintf("\n  TOTAL: %d OT guardadas · \$%s (esperado \$%s)\n",
            $obrasGuardadas, number_format($totalGuardado, 0, ',', '.'), number_format($totalEsperado, 0, ',', '.'));
        $lineas .= "  VEREDICTO: ".($obrasGuardadas === 12 && abs($totalGuardado - $totalEsperado) < 1
            ? "✓ No se pisó nada. Las 12 OT quedaron guardadas." : "✗ Se perdió trabajo.")."\n";
        fwrite(STDERR, $lineas);

        // Aserciones duras: las 12 OT con su monto exacto.
        foreach (array_merge($parteA, $parteB) as [$cod, $cta, $monto]) {
            $this->assertEqualsWithDelta($monto, $this->totalObra($d, $cod), 1, "La OT $cod no quedó bien guardada.");
        }
        $this->assertSame(12, $obrasGuardadas);
    }

    #[Test]
    public function si_dos_tocan_la_misma_ot_se_conserva_la_primera_y_se_avisa(): void
    {
        $this->abrirCierre($this->mes, $this->anio);
        $this->sembrarOT('MO008466', '14200506', 3000000);

        $ana  = $this->operador('Ana');
        $beto = $this->operador('Beto');

        // Ana guarda MO008466 = 2.500.000 (crea el borrador).
        $r1 = $this->guardar($ana, ['MO008466' => ['14200506' => 2500000]], ['MO008466'], ['MO008466' => 0], null, null)
            ->assertOk();
        $d = Distribucion::find($r1->json('dist'));

        // Beto cargó la pantalla con MO008466 en 2.500.000 (base), pero quiere dejarla en 1.000.000.
        // Como Ana ya la tiene guardada en 2.500.000 y el candado de Beto está desfasado, MO008466 entra
        // en CONFLICTO: NO se pisa, se conserva la de Ana y se le avisa a Beto.
        $ana->refresh();
        // Otra persona (Ana) sube el valor a 2.900.000 mientras Beto tenía la pantalla abierta en 2.500.000.
        $this->guardar($ana, ['MO008466' => ['14200506' => 2900000]], ['MO008466'], ['MO008466' => 2500000], $d->id, $d->fresh()->lock_version)
            ->assertOk();

        $resp = $this->guardar($beto, ['MO008466' => ['14200506' => 1000000]], ['MO008466'], ['MO008466' => 2500000], $d->id, 1);
        $resp->assertOk();

        $conflictos = $resp->json('conflictos') ?? [];
        $guardado = $this->totalObra($d, 'MO008466');

        $msg = "\n── Caso: misma OT tocada por dos ──\n";
        $msg .= "   Ana la dejó en \$2.900.000; Beto intentó \$1.000.000 con la pantalla desactualizada.\n";
        $msg .= "   Conflictos avisados: ".json_encode($conflictos)."\n";
        $msg .= "   Valor final MO008466: \$".number_format($guardado, 0, ',', '.')."\n";
        $msg .= "   VEREDICTO: ".(in_array('MO008466', $conflictos) && abs($guardado - 2900000) < 1
            ? "✓ No se pisó: se conservó \$2.900.000 y se le avisó a Beto." : "✗ Se pisó el valor.")."\n";
        fwrite(STDERR, $msg);

        $this->assertContains('MO008466', $conflictos, 'Debe avisar el conflicto en MO008466.');
        $this->assertEqualsWithDelta(2900000, $guardado, 1, 'No debe pisarse el valor de Ana.');
    }
}

<?php

namespace Tests\Feature;

use App\Models\RegistroFinanciero;
use App\Models\Homologacion;
use App\Services\DistribucionService;
use App\Support\AplicaPlanoCuenta14;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Garantiza el requerimiento de entrega: cuando Contabilidad APLICA EN EL SISTEMA una distribución
 * enviada, el crédito a la cuenta 14 debe BAJAR el "otros costos por distribuir" de la bolsa en el
 * MISMO mes de la aplicación (MTO e INS), y ese menor saldo se ARRASTRA al mes siguiente, que arranca
 * con (pendiente − distribuido) + lo nuevo que cargue el cierre.
 *
 * Es el mecanismo real: aplicarPlanoEnSistema escribe la partida doble (CR 1420 / DB 6130) en
 * registro_financieros, y saldosBolsasPorCuenta (vista 'todo') suma el saldo real de la 14 acumulado
 * al corte, de TODOS los orígenes (cierre + planos aplicados).
 */
class AplicarDistribucionBajaSaldoTest extends TestCase
{
    use RefreshDatabase;

    private int $anio = 2026;

    /** Harness que usa el trait real de aplicación, tal cual lo usan los controladores de Contabilidad. */
    private function aplicador(): object
    {
        return new class {
            use AplicaPlanoCuenta14;

            /** @param array<int,array<string,mixed>> $lineasPlano */
            public function aplicar(array $meta, array $lineasPlano): \App\Models\PlanoAplicado
            {
                // Se verifica el cuadre igual que en producción antes de aplicar.
                if (! $this->planoCuadra($lineasPlano)) {
                    throw new \RuntimeException('El plano de prueba no cuadra.');
                }
                return $this->aplicarPlanoEnSistema($meta, $this->lineasContablesDePlano($lineasPlano));
            }
        };
    }

    /** Carga de costo pendiente en una bolsa 1420 (como lo trae el cierre BIABLE). estado_er negativo = costo por distribuir. */
    private function pendiente(string $un, string $cuenta, string $tercero, float $monto, int $mes): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $un, 'nombre_proyecto' => $un,
            'cuenta_contable' => $cuenta, 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => $tercero, 'razon_social' => 'PROVEEDOR '.$tercero,
            'estado_er' => -$monto, 'valor_debito' => $monto, 'valor_credito' => 0,
            'mes' => $mes, 'anio' => $this->anio,
        ]);
    }

    /** Suma del "pendiente" (otros costos por distribuir) de una U.N. en un mes, vista acumulada. */
    private function porDistribuir(string $un, int $mes): float
    {
        $periodo = Homologacion::periodo($this->anio, $mes);
        $out = app(DistribucionService::class)->saldosBolsasPorCuenta([$un], $periodo, $this->anio, $mes, 'todo');
        return round(array_sum(array_map(fn ($l) => (float) $l['pendiente'], $out[$un] ?? [])), 2);
    }

    #[Test]
    public function aplicar_la_distribucion_baja_otros_costos_en_el_mes_y_se_arrastra_al_siguiente(): void
    {
        // --- Octubre: costo pendiente cargado por el cierre en dos bolsas (Mantenimiento e Instalaciones).
        $this->pendiente('MTO00099', '14209501', '900111', 1_000_000, 10);
        $this->pendiente('INS00099', '14209501', '900222',   400_000, 10);

        // Antes de aplicar, octubre muestra el pendiente completo.
        $this->assertEqualsWithDelta(1_000_000, $this->porDistribuir('MTO00099', 10), 1);
        $this->assertEqualsWithDelta(400_000,   $this->porDistribuir('INS00099', 10), 1);

        // --- Contabilidad APLICA la distribución de octubre (mismo mes). Distribuye 600k de MTO (parcial)
        //     y 400k de INS (total). Partida doble real: CR 1420 (baja la bolsa) / DB 6130 (costo a la obra).
        $lineasPlano = [
            ['cuenta' => '14209501', 'tercero' => '900111', 'unidad' => 'MTO00099', 'debito' => 0,       'credito' => 600_000],
            ['cuenta' => '61309501', 'tercero' => '900111', 'unidad' => 'OBRA0001', 'debito' => 600_000, 'credito' => 0],
            ['cuenta' => '14209501', 'tercero' => '900222', 'unidad' => 'INS00099', 'debito' => 0,       'credito' => 400_000],
            ['cuenta' => '61309501', 'tercero' => '900222', 'unidad' => 'OBRA0002', 'debito' => 400_000, 'credito' => 0],
        ];
        $this->aplicador()->aplicar([
            'tipo' => 'distribucion', 'distribucion_id' => 1, 'corte_mes' => null, 'corte_anio' => null,
            'mes' => 10, 'anio' => $this->anio, 'numero_documento' => 1,
            'referencia' => 'Distribución MANTENIMIENTO v1 — Octubre 2026',
            'origen' => 'distribucion_plano', 'user_id' => null,
        ], $lineasPlano);

        // --- Octubre ya refleja la baja: MTO 1.000.000 − 600.000 = 400.000 ; INS 400.000 − 400.000 = 0.
        $this->assertEqualsWithDelta(400_000, $this->porDistribuir('MTO00099', 10), 1,
            'Al aplicar, el otros costos por distribuir de Mantenimiento debe bajar por lo distribuido.');
        $this->assertEqualsWithDelta(0, $this->porDistribuir('INS00099', 10), 1,
            'Instalaciones quedó totalmente distribuida: su pendiente debe ser 0.');

        // --- Noviembre carga algo NUEVO en Mantenimiento (como haría el cierre del mes siguiente).
        $this->pendiente('MTO00099', '14209501', '900333', 250_000, 11);

        // Noviembre arranca con (pendiente − distribuido) + lo nuevo:
        //   MTO: 400.000 arrastrados + 250.000 nuevos = 650.000 ; INS sigue en 0.
        $this->assertEqualsWithDelta(650_000, $this->porDistribuir('MTO00099', 11), 1,
            'Noviembre debe heredar el saldo reducido de octubre y sumarle solo lo nuevo del mes.');
        $this->assertEqualsWithDelta(0, $this->porDistribuir('INS00099', 11), 1);
    }

    #[Test]
    public function reaplicar_la_misma_distribucion_no_duplica_la_baja(): void
    {
        // Idempotencia: si contabilidad aplica dos veces la misma distribución, el saldo no baja doble.
        $this->pendiente('MTO00099', '14209501', '900111', 1_000_000, 10);

        $lineasPlano = [
            ['cuenta' => '14209501', 'tercero' => '900111', 'unidad' => 'MTO00099', 'debito' => 0,       'credito' => 600_000],
            ['cuenta' => '61309501', 'tercero' => '900111', 'unidad' => 'OBRA0001', 'debito' => 600_000, 'credito' => 0],
        ];
        $meta = [
            'tipo' => 'distribucion', 'distribucion_id' => 1, 'corte_mes' => null, 'corte_anio' => null,
            'mes' => 10, 'anio' => $this->anio, 'numero_documento' => 1,
            'referencia' => 'Distribución MANTENIMIENTO v1 — Octubre 2026',
            'origen' => 'distribucion_plano', 'user_id' => null,
        ];

        $this->aplicador()->aplicar($meta, $lineasPlano);
        $this->aplicador()->aplicar($meta, $lineasPlano); // reaplicar

        // Sigue en 400.000 (una sola baja), no en -200.000 (doble baja).
        $this->assertEqualsWithDelta(400_000, $this->porDistribuir('MTO00099', 10), 1,
            'Reaplicar debe reemplazar la corrida anterior, no sumar una segunda baja.');
    }
}

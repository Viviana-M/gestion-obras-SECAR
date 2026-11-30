<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Support\AplicaPlanoCuenta14;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Aplicar un plano grande inserta por LOTES: un único INSERT con miles de filas revienta el límite de
 * variables ligadas del motor (SQLite / MySQL) → 502. Debe terminar y crear todas las líneas cuadradas.
 */
class PlanoAplicarLotesTest extends TestCase
{
    use RefreshDatabase;

    private function aplicador()
    {
        return new class {
            use AplicaPlanoCuenta14;
            public function run(array $meta, array $lineas)
            {
                return $this->aplicarPlanoEnSistema($meta, $lineas);
            }
        };
    }

    #[Test]
    public function aplica_un_plano_grande_sin_reventar_el_limite_de_variables(): void
    {
        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false]);

        // 800 obras × partida doble (14 crédito / 61 débito) = 1.600 líneas. Con ~22 columnas por fila,
        // un INSERT único sería ~35.200 variables → supera el tope de SQLite (32.766) y de paquete MySQL.
        $lineas = [];
        for ($i = 1; $i <= 800; $i++) {
            $obra = 'C-'.$i;
            $lineas[] = ['cuenta' => '14200105', 'unidad' => $obra, 'tercero' => null, 'debito' => 0,   'credito' => 100];
            $lineas[] = ['cuenta' => '61300105', 'unidad' => $obra, 'tercero' => null, 'debito' => 100, 'credito' => 0];
        }

        $plano = $this->aplicador()->run([
            'tipo' => 'distribucion', 'distribucion_id' => $d->id, 'corte_mes' => null, 'corte_anio' => null,
            'mes' => 10, 'anio' => 2026, 'numero_documento' => 1, 'referencia' => 'Test', 'origen' => 'ajuste_plano', 'user_id' => null,
        ], $lineas);

        // Todas las líneas se insertaron (partida doble completa) y cuadran débito = crédito.
        $this->assertSame(1600, $plano->n_lineas);
        $this->assertSame(1600, RegistroFinanciero::where('plano_aplicado_id', $plano->id)->count());
        $this->assertEqualsWithDelta(80_000, (float) $plano->total_debito, 1);
        $this->assertEqualsWithDelta(80_000, (float) $plano->total_credito, 1);
        $this->assertEqualsWithDelta((float) $plano->total_debito, (float) $plano->total_credito, 0.5);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\ObraEstado;
use App\Models\ProyectoCerrado;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Corrección puntual: pasar a PARCIAL las obras ya distribuidas (con reparto) que quedaron abiertas,
 * SOLO esas (no las abiertas sin reparto, ni las ya parciales/cerradas, ni las de otro departamento).
 */
class MarcarParcialesDistribuidasTest extends TestCase
{
    use RefreshDatabase;

    private function dist(): Distribucion
    {
        return Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false,
        ]);
    }

    private function aplicacion(int $distId, string $cod, float $monto): void
    {
        AplicacionCosto::create([
            'distribucion_id' => $distId, 'mes' => 10, 'anio' => 2026, 'codigo_proyecto' => $cod,
            'cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'categoria' => 'MAT', 'nombre' => 'c',
            'monto_aplicar' => $monto, 'es_provision' => false, 'estado' => 'ok',
        ]);
    }

    #[Test]
    public function marca_parcial_solo_las_abiertas_distribuidas_del_departamento(): void
    {
        $d = $this->dist();
        $this->aplicacion($d->id, 'GI-1', 30_000_000); // instalaciones, abierta, distribuida → candidata
        $this->aplicacion($d->id, 'GI-2', 10_000_000); // instalaciones, ya parcial → se respeta
        $this->aplicacion($d->id, 'GI-3', 5_000_000);  // instalaciones, cierre contable → se respeta
        $this->aplicacion($d->id, 'C-9',  7_000_000);  // mantenimiento → fuera del alcance

        ObraEstado::create(['codigo_proyecto' => 'GI-2', 'estado' => 'parcial']);
        ProyectoCerrado::create(['codigo_proyecto' => 'GI-3', 'tipo_cierre' => 'total',
            'user_id' => User::factory()->create()->id]);

        // DRY-RUN: no cambia nada.
        $this->artisan('distribucion:marcar-parciales 10 2026 instalaciones')
            ->assertExitCode(0);
        $this->assertDatabaseMissing('obras_estado', ['codigo_proyecto' => 'GI-1']);

        // APPLY: solo GI-1 pasa a parcial.
        $this->artisan('distribucion:marcar-parciales 10 2026 instalaciones --apply')
            ->assertExitCode(0);

        $this->assertSame('parcial', ObraEstado::where('codigo_proyecto', 'GI-1')->value('estado'));
        $this->assertSame('parcial', ObraEstado::where('codigo_proyecto', 'GI-2')->value('estado')); // intacta
        $this->assertNull(ObraEstado::where('codigo_proyecto', 'GI-3')->value('estado'));            // cerrada: sin ObraEstado
        $this->assertNull(ObraEstado::where('codigo_proyecto', 'C-9')->value('estado'));             // otro depto: no se tocó
    }

    #[Test]
    public function no_toca_una_abierta_sin_reparto(): void
    {
        $this->dist(); // sin AplicacionCosto para GI-5
        $this->artisan('distribucion:marcar-parciales 10 2026 instalaciones --apply')->assertExitCode(0);
        $this->assertDatabaseMissing('obras_estado', ['codigo_proyecto' => 'GI-5']);
    }
}

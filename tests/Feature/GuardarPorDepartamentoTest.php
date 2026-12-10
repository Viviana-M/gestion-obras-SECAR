<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\ManoObraAsignacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * El plano (y la mano de obra) se guardan POR DEPARTAMENTO. Si al trabajar "sin filtro" el guardado trae
 * obras de mantenimiento y de instalaciones a la vez, se bloquea: antes se mezclaban en un solo borrador
 * y la mano de obra del otro departamento se perdía en silencio (se guarda con el personal/bolsas del
 * departamento resuelto).
 */
class GuardarPorDepartamentoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function admin(): User
    {
        // Sin departamento asignado => departamentoUnico() null => trabaja "sin filtro".
        return User::factory()->create([
            'rol' => 'admin', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function no_permite_guardar_obras_de_dos_departamentos_a_la_vez(): void
    {
        $this->abrirCierre(11, 2026);

        // C-1 es mantenimiento (prefijo C); O-1 es instalaciones (prefijo O).
        $resp = $this->actingAs($this->admin())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 11, 'anio' => 2026, // sin departamento (sin filtro)
            'aplicar' => ['C-1' => ['14200105' => 100_000], 'O-1' => ['14200105' => 50_000]],
            'estado_obra' => ['C-1' => 'parcial', 'O-1' => 'parcial'],
            'mano_obra_activa' => 1,
            'mano_obra' => ['O-1' => [['cedula' => '111', 'monto' => '30000']]],
        ]);

        $resp->assertRedirect();
        $this->assertNotNull(session('error'));
        $this->assertStringContainsString('departamento', session('error'));

        // No se guardó nada (ni borrador mezclado ni mano de obra).
        $this->assertSame(0, Distribucion::where('tipo', 'obras')->count());
        $this->assertSame(0, ManoObraAsignacion::count());
    }
}

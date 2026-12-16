<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * En "Mis distribuciones" un usuario restringido a un departamento (p. ej. "Dir instalaciones") solo
 * debe VER y poder ELIMINAR las distribuciones de SU departamento, nunca las de otro.
 */
class ConsultasVisibilidadDepartamentoTest extends TestCase
{
    use RefreshDatabase;

    private function dirInstalaciones(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar', 'dep_instalaciones' => 'ver'],
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['rol' => 'admin', 'activo' => true]);
    }

    private function borrador(string $departamento): Distribucion
    {
        return Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => $departamento, 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
    }

    #[Test]
    public function un_usuario_de_instalaciones_no_ve_los_borradores_de_mantenimiento(): void
    {
        $this->borrador('mantenimiento');
        $this->borrador('instalaciones');

        $filas = $this->actingAs($this->dirInstalaciones())
            ->get(route('operativo.distribucion.consultas'))
            ->assertOk()->viewData('filas');

        $deptos = collect($filas)->pluck('departamento')->unique()->values()->all();
        $this->assertSame(['instalaciones'], $deptos);
    }

    #[Test]
    public function el_admin_ve_los_borradores_de_ambos_departamentos(): void
    {
        $this->borrador('mantenimiento');
        $this->borrador('instalaciones');

        $filas = $this->actingAs($this->admin())
            ->get(route('operativo.distribucion.consultas'))
            ->assertOk()->viewData('filas');

        $deptos = collect($filas)->pluck('departamento')->unique()->sort()->values()->all();
        $this->assertSame(['instalaciones', 'mantenimiento'], $deptos);
    }

    #[Test]
    public function un_usuario_de_instalaciones_no_puede_eliminar_un_borrador_de_mantenimiento(): void
    {
        $mant = $this->borrador('mantenimiento');

        $this->actingAs($this->dirInstalaciones())
            ->delete(route('operativo.distribucion.eliminar', $mant))
            ->assertRedirect();

        // No se borró: el guard de departamento lo impidió.
        $this->assertDatabaseHas('distribuciones', ['id' => $mant->id]);
    }

    #[Test]
    public function un_usuario_de_instalaciones_si_puede_eliminar_su_propio_borrador(): void
    {
        $inst = $this->borrador('instalaciones');

        $this->actingAs($this->dirInstalaciones())
            ->delete(route('operativo.distribucion.eliminar', $inst))
            ->assertRedirect();

        $this->assertDatabaseMissing('distribuciones', ['id' => $inst->id]);
    }
}

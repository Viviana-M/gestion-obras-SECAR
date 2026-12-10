<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * La versión de la distribución de OBRAS se numera independiente de la de "Otros costos" (areas): la
 * primera distribución de obras de un período es v1 aunque ya exista un borrador de otros costos. Antes
 * el contador era por departamento sin separar el tipo, y la obras salía como v2 sin historial que
 * desplegar (confundía: "voy en v2 pero no despliega").
 */
class VersionObrasNumeracionTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function la_primera_distribucion_de_obras_es_v1_aunque_exista_otros_costos(): void
    {
        // Ya existe un borrador de OTROS COSTOS (areas) del período (v1), como cuando se guarda primero.
        Distribucion::create(['mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'areas',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false]);

        // Obra con saldo en cuenta 14 para poder distribuir.
        RegistroFinanciero::create(['codigo_proyecto' => 'C-1', 'nombre_proyecto' => 'Obra C1', 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 1_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => 'C-1', 'nombre_proyecto' => 'Obra C1', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -500_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026, 'origen' => 'biable']);

        $this->abrirCierre(11, 2026);

        $this->actingAs($this->operador())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'aplicar' => ['C-1' => ['14200105' => 100_000]], 'estado_obra' => ['C-1' => 'parcial'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $obras = Distribucion::where('mes', 11)->where('anio', 2026)
            ->where('departamento', 'mantenimiento')->where('tipo', 'obras')->first();

        $this->assertNotNull($obras);
        $this->assertSame(1, (int) $obras->version); // v1, no v2 (otros costos no infla el contador)
    }
}

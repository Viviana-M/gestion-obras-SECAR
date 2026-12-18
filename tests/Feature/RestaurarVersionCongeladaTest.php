<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Botón "Restaurar": permite volver a dejar una versión CONGELADA (enviada) como la vigente del período.
 * Reglas del cliente:
 *   - Solo se restauran versiones congeladas (enviado/reenviado/restaurado), NUNCA borradores ('guardado').
 *   - La restaurada vuelve a ser la vigente (reemplazada=0) y la de mayor versión; las demás quedan
 *     reemplazadas. Queda registrada en la bitácora como evento 'restaurado'.
 *   - Respeta la visibilidad por departamento.
 */
class RestaurarVersionCongeladaTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function dirInstalaciones(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar', 'dep_instalaciones' => 'ver'],
        ]);
    }

    private function dist(string $dep, int $version, bool $reemplazada, string $estado = 'enviado'): Distribucion
    {
        return Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => $dep, 'tipo' => 'obras',
            'version' => $version, 'lock_version' => 1, 'estado' => $estado, 'reemplazada' => $reemplazada,
            'edicion_habilitada' => false,
        ]);
    }

    private function version(Distribucion $d, string $evento, array $snapshot = []): DistribucionVersion
    {
        return DistribucionVersion::create([
            'distribucion_id' => $d->id, 'evento' => $evento, 'user_nombre' => 'Tester',
            'snapshot' => $snapshot ?: ['mes' => 11, 'anio' => 2026, 'departamento' => $d->departamento],
        ]);
    }

    #[Test]
    public function restaurar_una_version_enviada_la_vuelve_a_dejar_vigente(): void
    {
        // v1 enviada (ya reemplazada por v2), v2 enviada vigente.
        $v1 = $this->dist('mantenimiento', 1, true);
        $v2 = $this->dist('mantenimiento', 2, false);
        // Foto congelada de v1 con una provisión conocida (415M), distinta de la que tendría hoy en vivo.
        $snapV1 = [
            'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'todo' => ['mc_pct' => 21.1],
            'detalle_obras' => ['obras' => [], 'totales' => ['prov' => 415_000_000.0, 'distTot' => 1_643_957_182.0]],
        ];
        $verV1 = $this->version($v1, 'enviado', $snapV1);
        $this->version($v2, 'enviado');

        $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.version.restaurar', $verV1))
            ->assertRedirect(route('operativo.distribucion.consultas'))
            ->assertSessionHasNoErrors();

        $v1->refresh();
        $v2->refresh();

        // v1 vuelve a ser la vigente y la de mayor versión (representativa).
        $this->assertFalse($v1->reemplazada);
        $this->assertSame('enviado', $v1->estado);
        $this->assertSame(3, (int) $v1->version); // max (2) + 1

        // v2 queda reemplazada.
        $this->assertTrue($v2->reemplazada);

        // Queda registrado el evento 'restaurado' en la bitácora de v1.
        $this->assertDatabaseHas('distribucion_versiones', [
            'distribucion_id' => $v1->id, 'evento' => 'restaurado',
        ]);

        // La foto restaurada COPIA el snapshot congelado de v1 (provisión incluida): no se recalcula en vivo.
        $restaurada = DistribucionVersion::where('distribucion_id', $v1->id)
            ->where('evento', 'restaurado')->latest('id')->first();
        $this->assertSame(415_000_000.0, (float) $restaurada->snapshot['detalle_obras']['totales']['prov']);
        $this->assertSame(1_643_957_182.0, (float) $restaurada->snapshot['detalle_obras']['totales']['distTot']);
    }

    #[Test]
    public function restaurar_un_borrador_lo_vuelve_a_dejar_borrador_vigente_editable(): void
    {
        // b1 borrador (reemplazado por b2), b2 borrador vigente.
        $b1 = $this->dist('mantenimiento', 1, true, 'borrador');
        $b2 = $this->dist('mantenimiento', 2, false, 'borrador');
        $verB1 = $this->version($b1, 'guardado');
        $this->version($b2, 'guardado');

        $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.version.restaurar', $verB1))
            ->assertRedirect(route('operativo.distribucion.consultas'))
            ->assertSessionHasNoErrors();

        $b1->refresh();
        $b2->refresh();

        // b1 vuelve como BORRADOR EDITABLE y vigente (NO se envía a contabilidad).
        $this->assertFalse($b1->reemplazada);
        $this->assertSame('borrador', $b1->estado);
        $this->assertTrue((bool) $b1->edicion_habilitada);
        $this->assertSame(3, (int) $b1->version); // max (2) + 1
        $this->assertTrue($b2->reemplazada);

        // Queda como un guardado normal, NO como 'restaurado' (no es un envío congelado).
        $this->assertDatabaseHas('distribucion_versiones', [
            'distribucion_id' => $b1->id, 'evento' => 'guardado',
        ]);
        $this->assertDatabaseMissing('distribucion_versiones', [
            'distribucion_id' => $b1->id, 'evento' => 'restaurado',
        ]);
    }

    #[Test]
    public function no_se_puede_restaurar_un_borrador_si_el_periodo_ya_esta_enviado(): void
    {
        // Borrador viejo (reemplazado) y un ENVÍO vigente del período.
        $borr = $this->dist('mantenimiento', 1, true, 'borrador');
        $env  = $this->dist('mantenimiento', 2, false, 'enviado');
        $verBorr = $this->version($borr, 'guardado');
        $this->version($env, 'enviado');

        $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.version.restaurar', $verBorr))
            ->assertStatus(422);

        // Nada cambió: el envío sigue vigente y el borrador reemplazado.
        $borr->refresh();
        $env->refresh();
        $this->assertTrue($borr->reemplazada);
        $this->assertFalse($env->reemplazada);
        $this->assertSame('enviado', $env->estado);
    }

    #[Test]
    public function un_envio_si_puede_restaurarse_aunque_haya_otro_envio_vigente(): void
    {
        // Dos envíos: el viejo reemplazado, el nuevo vigente. Restaurar el viejo SÍ se permite.
        $viejo = $this->dist('mantenimiento', 1, true, 'enviado');
        $nuevo = $this->dist('mantenimiento', 2, false, 'enviado');
        $verViejo = $this->version($viejo, 'enviado');
        $this->version($nuevo, 'enviado');

        $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.version.restaurar', $verViejo))
            ->assertRedirect()->assertSessionHasNoErrors();

        $viejo->refresh();
        $nuevo->refresh();
        $this->assertFalse($viejo->reemplazada);
        $this->assertTrue($nuevo->reemplazada);
    }

    #[Test]
    public function un_evento_no_restaurable_se_rechaza(): void
    {
        $d = $this->dist('mantenimiento', 1, false);
        $verReabierto = $this->version($d, 'reabierto'); // ni envío ni borrador

        $this->actingAs($this->operador())
            ->post(route('operativo.distribucion.version.restaurar', $verReabierto))
            ->assertStatus(422);
    }

    #[Test]
    public function un_usuario_de_instalaciones_no_puede_restaurar_una_version_de_mantenimiento(): void
    {
        $v1 = $this->dist('mantenimiento', 1, true);
        $verV1 = $this->version($v1, 'enviado');

        $this->actingAs($this->dirInstalaciones())
            ->post(route('operativo.distribucion.version.restaurar', $verV1))
            ->assertStatus(403);

        $v1->refresh();
        $this->assertTrue($v1->reemplazada); // intacta
    }
}

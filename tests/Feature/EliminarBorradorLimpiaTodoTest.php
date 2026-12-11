<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\BolsaAsignacion;
use App\Models\BolsaMonto;
use App\Models\Distribucion;
use App\Models\ManoObraAsignacion;
use App\Models\ObraEstado;
use App\Models\ObservacionObra;
use App\Models\UnBolsa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Al ELIMINAR un borrador de obras no basta con borrar AplicacionCosto: los "otros costos" (bolsa),
 * las notas del coordinador y la mano de obra sobrevivían y la pantalla los volvía a precargar al
 * arrancar un borrador nuevo. Eliminar debe dejar el período/departamento en blanco, sin tocar el
 * otro departamento ni versiones que sigan vigentes.
 */
class EliminarBorradorLimpiaTodoTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function sembrarDatos(Distribucion $d, string $cod, string $bolsaUn): void
    {
        AplicacionCosto::create([
            'distribucion_id' => $d->id, 'mes' => $d->mes, 'anio' => $d->anio, 'codigo_proyecto' => $cod,
            'cuenta_14' => '14200105', 'cuenta_61' => '61', 'monto_aplicar' => 100000, 'es_provision' => false,
            'estado' => 'borrador',
        ]);
        BolsaAsignacion::create([
            'distribucion_id' => $d->id, 'mes' => $d->mes, 'anio' => $d->anio, 'departamento' => $d->departamento,
            'bolsa_codigo' => $d->departamento, 'codigo_proyecto' => $cod, 'monto' => 50000, 'detalle' => [],
        ]);
        ObservacionObra::create([
            'codigo_proyecto' => $cod, 'mes' => $d->mes, 'anio' => $d->anio, 'observacion' => 'Nota de '.$cod,
        ]);
        ManoObraAsignacion::create([
            'bolsa_un' => $bolsaUn, 'cuenta_14' => '14200105', 'persona' => '123',
            'tercero' => '123', 'tercero_doc' => '123', 'tercero_nombre' => 'Fulano',
            'obra_destino' => $cod, 'monto' => 70000, 'mes' => $d->mes, 'anio' => $d->anio, 'origen' => 'manual',
        ]);
    }

    #[Test]
    public function eliminar_borrador_limpia_otros_costos_notas_y_mano_de_obra_del_departamento(): void
    {
        // Bolsas (UN) de cada departamento, para la mano de obra.
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);
        UnBolsa::create(['codigo' => 'INST-UN', 'nombre' => 'Inst', 'departamento' => 'instalaciones', 'activo' => true]);

        $dMant = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        $dInst = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);

        $this->sembrarDatos($dMant, 'C-1', 'MANT-UN');   // mantenimiento
        $this->sembrarDatos($dInst, 'O-1', 'INST-UN');   // instalaciones

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $dMant))
            ->assertRedirect();

        // El borrador de mantenimiento y TODO lo suyo desaparece.
        $this->assertDatabaseMissing('distribuciones', ['id' => $dMant->id]);
        $this->assertSame(0, AplicacionCosto::where('distribucion_id', $dMant->id)->count());
        $this->assertSame(0, BolsaAsignacion::where('distribucion_id', $dMant->id)->count());
        $this->assertSame(0, ObservacionObra::where('codigo_proyecto', 'C-1')->count());
        $this->assertSame(0, ManoObraAsignacion::where('bolsa_un', 'MANT-UN')->count());

        // Instalaciones queda intacto (no se pisa el otro departamento).
        $this->assertDatabaseHas('distribuciones', ['id' => $dInst->id]);
        $this->assertSame(1, BolsaAsignacion::where('distribucion_id', $dInst->id)->count());
        $this->assertSame(1, ObservacionObra::where('codigo_proyecto', 'O-1')->count());
        $this->assertSame(1, ManoObraAsignacion::where('bolsa_un', 'INST-UN')->count());
    }

    #[Test]
    public function eliminar_revierte_cierres_y_parciales_del_mes_pero_conserva_cierres_de_meses_anteriores(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        $d = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        $this->sembrarDatos($d, 'C-1', 'MANT-UN');   // obra trabajada en el borrador
        $this->sembrarDatos($d, 'C-2', 'MANT-UN');   // otra obra trabajada

        // C-1 cerrada EN este mes (julio 2026) → debe reabrirse.
        ObraEstado::create(['codigo_proyecto' => 'C-1', 'estado' => 'cerrada', 'fecha_cierre' => '2026-07-31']);
        // C-2 marcada parcial por este borrador → debe reabrirse.
        ObraEstado::create(['codigo_proyecto' => 'C-2', 'estado' => 'parcial', 'fecha_cierre' => null]);
        // C-9 cerrada en un mes ANTERIOR (junio) → NO debe tocarse.
        ObraEstado::create(['codigo_proyecto' => 'C-9', 'estado' => 'cerrada', 'fecha_cierre' => '2026-06-30']);

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $d))
            ->assertRedirect();

        // Lo marcado en julio se revirtió (las filas de estado se eliminan → vuelven al cálculo automático).
        $this->assertSame(0, ObraEstado::where('codigo_proyecto', 'C-1')->count());
        $this->assertSame(0, ObraEstado::where('codigo_proyecto', 'C-2')->count());
        // El cierre de junio se mantiene intacto.
        $this->assertDatabaseHas('obras_estado', ['codigo_proyecto' => 'C-9', 'estado' => 'cerrada']);
    }

    #[Test]
    public function eliminar_borrador_de_otros_costos_borra_tambien_su_detalle_de_bolsa_montos(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);
        UnBolsa::create(['codigo' => 'INST-UN', 'nombre' => 'Inst', 'departamento' => 'instalaciones', 'activo' => true]);

        // Encabezado "Otros costos" (tipo areas) + su detalle en bolsa_montos, por departamento.
        $areas = Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'areas',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        BolsaMonto::create(['mes' => 11, 'anio' => 2026, 'un_codigo' => 'MANT-UN', 'cuenta_14' => '14200105',
            'tercero' => '1', 'documento' => 'D1', 'monto_distribuir' => 38650322]);
        BolsaMonto::create(['mes' => 11, 'anio' => 2026, 'un_codigo' => 'INST-UN', 'cuenta_14' => '14200105',
            'tercero' => '2', 'documento' => 'D2', 'monto_distribuir' => 1000000]);

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $areas))
            ->assertRedirect();

        // El encabezado de Otros costos y su detalle del departamento desaparecen.
        $this->assertDatabaseMissing('distribuciones', ['id' => $areas->id]);
        $this->assertSame(0, BolsaMonto::where('un_codigo', 'MANT-UN')->count());
        // El detalle de instalaciones queda intacto (otro departamento).
        $this->assertSame(1, BolsaMonto::where('un_codigo', 'INST-UN')->count());
    }

    #[Test]
    public function eliminar_otros_costos_sin_borrador_de_obras_limpia_la_mano_de_obra_colgada(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        // Solo existe el borrador de Otros costos (no hay borrador de obras), pero quedó MO "colgada" del período.
        $areas = Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'areas',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        BolsaMonto::create(['mes' => 11, 'anio' => 2026, 'un_codigo' => 'MANT-UN', 'cuenta_14' => '14200105',
            'tercero' => '1', 'documento' => 'D1', 'monto_distribuir' => 38650322]);
        ManoObraAsignacion::create([
            'bolsa_un' => 'MANT-UN', 'cuenta_14' => '14200105', 'persona' => '123',
            'tercero' => '123', 'tercero_doc' => '123', 'tercero_nombre' => 'Fulano',
            'obra_destino' => 'C-1', 'monto' => 10315620, 'mes' => 11, 'anio' => 2026, 'origen' => 'manual',
        ]);

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $areas))
            ->assertRedirect();

        $this->assertDatabaseMissing('distribuciones', ['id' => $areas->id]);
        $this->assertSame(0, BolsaMonto::where('un_codigo', 'MANT-UN')->count());
        // La mano de obra colgada del período también se limpia (antes quedaba sin forma de borrarla).
        $this->assertSame(0, ManoObraAsignacion::where('bolsa_un', 'MANT-UN')->count());
    }

    #[Test]
    public function eliminar_otros_costos_conserva_la_mano_de_obra_si_hay_un_borrador_de_obras_vivo(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        // Hay un borrador de OBRAS vivo: la MO le pertenece y no debe borrarse al eliminar los Otros costos.
        Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        $areas = Distribucion::create([
            'mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'areas',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        BolsaMonto::create(['mes' => 11, 'anio' => 2026, 'un_codigo' => 'MANT-UN', 'cuenta_14' => '14200105',
            'tercero' => '1', 'documento' => 'D1', 'monto_distribuir' => 38650322]);
        ManoObraAsignacion::create([
            'bolsa_un' => 'MANT-UN', 'cuenta_14' => '14200105', 'persona' => '123',
            'tercero' => '123', 'tercero_doc' => '123', 'tercero_nombre' => 'Fulano',
            'obra_destino' => 'C-1', 'monto' => 10315620, 'mes' => 11, 'anio' => 2026, 'origen' => 'manual',
        ]);

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $areas))
            ->assertRedirect();

        // Los montos de otros costos se borran, pero la MO se conserva (es del borrador de obras vivo).
        $this->assertSame(0, BolsaMonto::where('un_codigo', 'MANT-UN')->count());
        $this->assertSame(1, ManoObraAsignacion::where('bolsa_un', 'MANT-UN')->count());
    }

    #[Test]
    public function no_se_pueden_eliminar_los_otros_costos_si_el_plano_de_obras_ya_fue_enviado(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        // Plano de OBRAS de ese mes/área ya ENVIADO a contabilidad.
        Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 2, 'estado' => 'enviado', 'reemplazada' => false,
        ]);
        // Encabezado de Otros costos (siempre borrador) + su detalle.
        $areas = Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'areas',
            'version' => 1, 'estado' => 'borrador', 'reemplazada' => false,
        ]);
        BolsaMonto::create(['mes' => 10, 'anio' => 2026, 'un_codigo' => 'MANT-UN', 'cuenta_14' => '14200105',
            'tercero' => '1', 'documento' => 'D1', 'monto_distribuir' => 35000000]);

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $areas))
            ->assertRedirect();

        // No se tocó nada: el plano enviado manda.
        $this->assertDatabaseHas('distribuciones', ['id' => $areas->id]);
        $this->assertSame(1, BolsaMonto::where('un_codigo', 'MANT-UN')->count());
    }

    #[Test]
    public function no_limpia_mano_de_obra_ni_notas_si_queda_otra_version_viva_del_periodo(): void
    {
        UnBolsa::create(['codigo' => 'MANT-UN', 'nombre' => 'Mant', 'departamento' => 'mantenimiento', 'activo' => true]);

        // Una versión ENVIADA (vigente) y un borrador nuevo del mismo mes/depto.
        $enviada = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'reemplazada' => false,
        ]);
        $borrador = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 2, 'estado' => 'borrador', 'reemplazada' => false,
        ]);

        $this->sembrarDatos($borrador, 'C-1', 'MANT-UN');

        $this->actingAs($this->operador())
            ->delete(route('operativo.distribucion.eliminar', $borrador))
            ->assertRedirect();

        // El borrador se borra, pero como la enviada sigue viva, la MO y las notas del período se conservan.
        $this->assertDatabaseMissing('distribuciones', ['id' => $borrador->id]);
        $this->assertSame(1, ObservacionObra::where('codigo_proyecto', 'C-1')->count());
        $this->assertSame(1, ManoObraAsignacion::where('bolsa_un', 'MANT-UN')->count());
    }
}

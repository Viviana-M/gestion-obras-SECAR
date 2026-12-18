<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\ObraEstado;
use App\Models\PlanoAplicado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El plano de MANO DE OBRA es un asiento 14→61 APARTE del plano de costos. Contabilidad debe poder
 * verlo (total), descargarlo y aplicarlo desde la pantalla de Plano contable, para que el cruce
 * 14→61 llegue completo al ERP (costos + MO). Antes solo era accesible desde Operaciones, por eso el
 * plano que viajaba a contabilidad quedaba corto (solo costos).
 */
class PlanoManoObraContabilidadTest extends TestCase
{
    use RefreshDatabase;

    private function contadora(string $nivel = 'editar'): User
    {
        return User::factory()->create([
            'rol' => 'contadora', 'activo' => true, 'permisos_modulos' => ['contabilidad' => $nivel],
        ]);
    }

    /** Escenario: distribución de costos enviada (1.000.000) + MO asignada en MTO00099 (300.000). */
    private function escenario(int $uid): void
    {
        // MTO00099 ya es una UN activa de mantenimiento (sembrada por la migración de un_bolsas).
        Homologacion::create(['cuenta_14' => '14200530', 'cuenta_61' => '73950505',
            'nombre' => 'MO', 'estructura' => 'MOI', 'vigente_desde' => 202001]);

        // La bolsa MTO00099 tiene saldo de cuenta 14 (para que el cruce tenga de dónde salir).
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Bolsa', 'cuenta_contable' => '14200530',
            'cuenta_mayor' => 'Costos por aplicar', 'tercero_dcto' => '111', 'razon_social' => 'Juan',
            'estado_er' => -300000, 'valor_debito' => 0, 'valor_credito' => 300000,
            'mes' => 10, 'anio' => 2026, 'origen' => 'biable',
        ]);

        // Mano de obra distribuida: Juan (300.000) a la obra OB1. OB1 contabiliza (parcial), que es cuando
        // la MO se reconoce como costo 14→61 en el plano (una obra abierta no la reconocería).
        ManoObraAsignacion::create(['bolsa_un' => 'MTO00099', 'cuenta_14' => '14200530', 'persona' => '111',
            'tercero' => '111', 'tercero_nombre' => 'Juan', 'obra_destino' => 'OB1', 'monto' => 300000,
            'mes' => 10, 'anio' => 2026, 'origen' => 'manual']);
        ObraEstado::create(['codigo_proyecto' => 'OB1', 'estado' => 'parcial', 'user_id' => $uid]);

        // Distribución de costos enviada (plano de costos = 1.000.000).
        ObraEstado::create(['codigo_proyecto' => 'C-900', 'estado' => 'parcial', 'user_id' => $uid]);
        $d = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false,
            'reemplazada' => false, 'enviado_por' => $uid]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'C-900', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'c', 'monto_aplicar' => 1000000, 'es_provision' => false,
            'estado' => 'enviado', 'user_id' => $uid]);
    }

    #[Test]
    public function el_encabezado_muestra_la_mano_de_obra_y_el_cruce_completo(): void
    {
        $uid = $this->contadora()->id;
        $this->escenario($uid);

        $fila = collect($this->actingAs($this->contadora())
            ->get(route('contable.plano-contable', ['mes' => 10, 'anio' => 2026]))->viewData('data'))
            ->firstWhere('departamento', 'mantenimiento');

        $this->assertNotNull($fila);
        $this->assertEqualsWithDelta(1000000, $fila['total'], 1);        // plano de costos
        $this->assertEqualsWithDelta(300000, $fila['mo_total'], 1);      // plano de mano de obra (aparte)
        $this->assertEqualsWithDelta(1300000, $fila['total_14_61'], 1);  // cruce 14→61 completo = costos + MO
    }

    #[Test]
    public function contabilidad_puede_descargar_el_plano_de_mano_de_obra(): void
    {
        $uid = $this->contadora()->id;
        $this->escenario($uid);

        $resp = $this->actingAs($this->contadora())->get(route('contable.plano-mano-obra.descargar', [
            'departamento' => 'mantenimiento', 'mes' => 10, 'anio' => 2026, 'documento' => 386,
        ]));

        $resp->assertOk();
        $resp->assertHeader('content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    #[Test]
    public function contabilidad_puede_aplicar_el_plano_de_mano_de_obra(): void
    {
        $uid = $this->contadora()->id;
        $this->escenario($uid);

        $resp = $this->actingAs($this->contadora())->post(route('contable.plano-mano-obra.aplicar'), [
            'departamento' => 'mantenimiento', 'mes' => 10, 'anio' => 2026, 'documento' => 386,
        ]);

        $resp->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));

        // Se creó el asiento de MO en el sistema (partida doble 14→61, origen distribucion_plano).
        $this->assertTrue(PlanoAplicado::where('tipo', 'mo_distribucion')->where('bolsa_un', 'MTO00099')->exists());
        $this->assertTrue(RegistroFinanciero::where('origen', 'distribucion_plano')->exists());
    }

    #[Test]
    public function un_usuario_sin_permiso_no_puede_aplicar_la_mano_de_obra(): void
    {
        $this->contadora(); // solo para tener el escenario con un uid
        $uid = User::first()->id;
        $this->escenario($uid);

        $soloLectura = $this->contadora('ver');
        $resp = $this->actingAs($soloLectura)->post(route('contable.plano-mano-obra.aplicar'), [
            'departamento' => 'mantenimiento', 'mes' => 10, 'anio' => 2026, 'documento' => 386,
        ]);

        $resp->assertForbidden();
    }
}

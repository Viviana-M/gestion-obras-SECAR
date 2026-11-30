<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\Homologacion;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * En la vista ENVIADA/congelada, las bolsas (Otros costos / MO) se pintan desde el SNAPSHOT tomado al
 * enviar, no en vivo. Así, aplicar el plano (que baja el saldo de la cuenta 14) no mueve las cifras
 * de la vista congelada.
 */
class BolsasCongeladasEnviadoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function contadora(): User
    {
        return User::factory()->create([
            'rol' => 'contadora', 'activo' => true, 'permisos_modulos' => ['contabilidad' => 'editar', 'operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function la_vista_bloqueada_pinta_las_bolsas_desde_el_snapshot_no_en_vivo(): void
    {
        // Distribución enviada (solo lectura).
        $d = Distribucion::create(['mes' => 7, 'anio' => 2026, 'departamento' => 'instalaciones', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'enviado', 'edicion_habilitada' => false, 'reemplazada' => false, 'enviado_at' => now()]);

        // Snapshot CONGELADO al enviar: Otros costos neto = 19.107.822.
        DistribucionVersion::create([
            'distribucion_id' => $d->id, 'evento' => 'enviado', 'user_nombre' => 'X',
            'snapshot' => ['bolsas' => [[
                'codigo' => 'instalaciones', 'nombre' => 'Instalaciones', 'departamento' => 'instalaciones',
                'total' => 19_107_822, 'neto' => 19_107_822, 'total_reversado' => 0,
                'otros_costos' => 19_107_822, 'otros_neto' => 19_107_822, 'mano_obra' => 0,
                'a_distribuir' => 19_107_822, 'lineas' => [],
            ]]],
        ]);

        // En vivo la bolsa ya "se movió" tras aplicar: su saldo real es mucho menor (2.750.796). Si la
        // vista usara el valor en vivo, mostraría este; debe usar el snapshot.
        UnBolsa::create(['codigo' => 'INSUN1', 'departamento' => 'instalaciones', 'nombre' => 'UN IN', 'activo' => true]);
        Homologacion::create(['cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'nombre' => 'Mat', 'estructura' => 'EQU-MAT-SUM', 'vigente_desde' => 202001, 'version' => 1]);
        RegistroFinanciero::create(['codigo_proyecto' => 'INSUN1', 'nombre_proyecto' => 'UN', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -2_750_796, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026, 'origen' => 'biable']);

        $resp = $this->actingAs($this->contadora())
            ->get('/operativo/distribucion?dist='.$d->id.'&mes=7&anio=2026&departamento=instalaciones');
        $resp->assertOk();
        $this->assertTrue((bool) $resp->viewData('bloqueado'));

        $bolsas = collect($resp->viewData('bolsas'));
        $ins = $bolsas->firstWhere('codigo', 'instalaciones');
        $this->assertNotNull($ins);
        // Muestra el valor CONGELADO del snapshot, no el saldo en vivo (2.750.796).
        $this->assertEqualsWithDelta(19_107_822, $ins['otros_neto'], 1);
    }

    #[Test]
    public function al_enviar_se_guarda_el_snapshot_de_bolsas(): void
    {
        // Una UN de bolsa con saldo en cuenta 14 (otros costos), para que bolsasGrandes devuelva algo.
        UnBolsa::create(['codigo' => 'MTOUN1', 'departamento' => 'mantenimiento', 'nombre' => 'UN MTO', 'activo' => true]);
        Homologacion::create(['cuenta_14' => '14200105', 'cuenta_61' => '61300105', 'nombre' => 'Mat', 'estructura' => 'EQU-MAT-SUM', 'vigente_desde' => 202001, 'version' => 1]);
        RegistroFinanciero::create(['codigo_proyecto' => 'MTOUN1', 'nombre_proyecto' => 'UN', 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -1_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026, 'origen' => 'biable']);
        // Una obra con ingreso para poder enviar.
        RegistroFinanciero::create(['codigo_proyecto' => 'C-1', 'nombre_proyecto' => 'Obra', 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 5_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026]);

        $d = Distribucion::create(['mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false]);

        $this->actingAs($this->contadora())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'enviar', 'dist' => $d->id, 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'aplicar' => ['C-1' => ['14200105' => 100]], 'estado_obra' => ['C-1' => 'parcial'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $ver = DistribucionVersion::where('distribucion_id', $d->id)->where('evento', 'enviado')->latest('id')->first();
        $this->assertNotNull($ver);
        $this->assertNotEmpty($ver->snapshot['bolsas'] ?? [], 'El envío debe congelar el snapshot de bolsas.');
        $snapIns = collect($ver->snapshot['bolsas'])->firstWhere('codigo', 'mantenimiento');
        $this->assertNotNull($snapIns);
        $this->assertEqualsWithDelta(1_000_000, $snapIns['otros_costos'], 1);
    }
}

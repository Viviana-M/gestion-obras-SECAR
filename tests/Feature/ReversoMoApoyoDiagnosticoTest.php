<?php

namespace Tests\Feature;

use App\Models\AutoliquidacionAporte;
use App\Models\ManoObraDirecta;
use App\Models\RegistroFinanciero;
use App\Services\RedistribucionMoEspecialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Diagnóstico del reverso de MO de apoyo (14→61): cuando sale vacío, el mensaje debe explicar la CAUSA
 * (terceros que no cruzan, saldo a favor, sin salario, PILA sin MO) en vez del genérico "no hay mano de
 * obra". Caso real: Arley Valencia (94043151) con SUELDOS/CESANTIAS en MTO00099.
 */
class ReversoMoApoyoDiagnosticoTest extends TestCase
{
    use RefreshDatabase;

    private int $mes = 10;
    private int $anio = 2026;

    private function svc(): RedistribucionMoEspecialService
    {
        return new RedistribucionMoEspecialService();
    }

    /** Línea de MO (salario) de una persona en la bolsa de apoyo MTO00099. $saldo negativo = costo pendiente. */
    private function salario(string $ced, string $nombre, string $cuenta14, float $saldo): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => $cuenta14, 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => $ced, 'razon_social' => $nombre,
            'estado_er' => $saldo, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => $this->mes, 'anio' => $this->anio,
        ]);
    }

    #[Test]
    public function sin_personal_de_apoyo_en_el_maestro_lo_dice(): void
    {
        $msg = $this->svc()->razonReversoVacio($this->mes, $this->anio);
        $this->assertStringContainsString('personal de apoyo activo en el maestro', $msg);
    }

    #[Test]
    public function los_terceros_que_no_cruzan_se_marcan_como_directa_no_como_apoyo_por_agregar(): void
    {
        // Personas con salario en la bolsa de apoyo pero que NO están en el maestro: son mano de obra
        // DIRECTA (operación), NO de apoyo. El mensaje NO debe pedir agregarlas; solo informarlas.
        ManoObraDirecta::create(['cedula' => '111', 'nombre' => 'Persona De Apoyo', 'activo' => true]);
        $this->salario('99999999', 'PAGUAY VALENZUELA ELI', '14200506', -1035000);
        $this->salario('88888888', 'SANCHEZ MINA HEBERTO', '14200530', -172500);

        $msg = $this->svc()->razonReversoVacio($this->mes, $this->anio);
        $this->assertStringContainsString('MANO DE OBRA DIRECTA', $msg);
        $this->assertStringContainsString('NO hay que agregarlos', $msg);
        $this->assertStringNotContainsString('Agrégalos', $msg); // ya NO se pide agregarlos
    }

    #[Test]
    public function salario_con_saldo_a_favor_positivo_lo_dice(): void
    {
        // La MO está y la persona cruza, pero el saldo es A FAVOR (positivo): el reverso no lo procesa.
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        $this->salario('94043151', 'VALENCIA VILLABONA ARLEY', '14200506', 1035000);  // positivo
        $this->salario('94043151', 'VALENCIA VILLABONA ARLEY', '14200530', 172500);   // positivo

        $msg = $this->svc()->razonReversoVacio($this->mes, $this->anio);
        $this->assertStringContainsString('SALDO A FAVOR', $msg);
    }

    #[Test]
    public function pila_cargada_pero_sin_salario_lo_dice(): void
    {
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        // PILA del mes cargada, pero NO hay salario de MO de apoyo en las bolsas.
        AutoliquidacionAporte::create([
            'cedula' => '800', 'razon_social' => 'FONDO X', 'empleado' => '94043151',
            'empleado_nombre' => 'ARLEY VALENCIA', 'un_codigo' => 'MTO00099', 'aporte_empresa' => 90000,
            'mes' => $this->mes, 'anio' => $this->anio,
        ]);

        $msg = $this->svc()->razonReversoVacio($this->mes, $this->anio);
        $this->assertStringContainsString('La PILA de 10/2026 está cargada', $msg);
        $this->assertStringContainsString('no tienen salario pendiente este mes', $msg);
    }

    #[Test]
    public function salario_con_fecha_del_mes_pero_periodo_viejo_lo_dice(): void
    {
        // Caso real de SECAR: Arley está en el maestro y su salario tiene FECHA 2026-10-31, pero quedó
        // grabado con período (mes/año) = 10/2025 (entró en una carga de saldos). El reverso va por período
        // → octubre sale vacío, pero por FECHA sí es de octubre.
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => '14200506', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => '94043151', 'razon_social' => 'VALENCIA VILLABONA ARLEY',
            'estado_er' => -1035000, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => 10, 'anio' => 2025,                 // período viejo
            'fecha_docto' => '2026-10-31',               // fecha del mes trabajado
        ]);

        $msg = $this->svc()->razonReversoVacio(10, 2026);
        $this->assertStringContainsString('FECHA de 10/2026', $msg);
        $this->assertStringContainsString('PERÍODO (mes/año) distinto', $msg);
    }

    #[Test]
    public function salario_acumulado_de_meses_anteriores_pero_no_del_mes_lo_dice(): void
    {
        // Arley está en el maestro y tiene salario pendiente, pero cargado en SEPTIEMBRE (mes 9), no en
        // octubre (mes 10). El reverso toma solo el mes exacto → octubre sale vacío, pero acumulado SÍ hay.
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => '14200506', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => '94043151', 'razon_social' => 'VALENCIA VILLABONA ARLEY',
            'estado_er' => -1035000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 9, 'anio' => 2026,
        ]);

        $msg = $this->svc()->razonReversoVacio($this->mes, $this->anio);
        $this->assertStringContainsString('ACUMULADO al corte', $msg);
        $this->assertStringContainsString('NADA en el mes 10/2026', $msg);
        $this->assertStringContainsString('Está en: 09/2026', $msg); // desglose: dice el mes exacto
    }

    #[Test]
    public function el_diagnostico_cuenta_bien_las_lineas(): void
    {
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        $this->salario('94043151', 'VALENCIA VILLABONA ARLEY', '14200506', -1035000); // pendiente, cruza
        $this->salario('99999999', 'PERSONA SIN MAESTRO', '14200530', -500000);        // pendiente, no cruza
        $this->salario('88888888', 'OTRO CON SALDO A FAVOR', '14200536', 300000);      // a favor

        $d = $this->svc()->diagnostico($this->mes, $this->anio);
        $this->assertSame(1, $d['pend_cruza']);
        $this->assertSame(1, $d['pend_nocruza']);
        $this->assertSame(1, $d['a_favor']);
        $this->assertEqualsWithDelta(1035000, $d['pend_cruza_monto'], 1);
    }

    #[Test]
    public function nivel_es_aviso_cuando_no_hay_nada_que_reversar_porque_ya_vino_cruzado(): void
    {
        // Caso de Viviana: el personal de apoyo está en el maestro pero el cierre ya los trajo cruzados
        // (neto 0, sin saldo pendiente). Darle "Aplicar" no debe salir en ROJO como error: es la
        // situación correcta (no hay nada que reversar), así que el nivel es informativo ('aviso').
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);

        $this->assertSame('aviso', $this->svc()->nivelReversoVacio($this->mes, $this->anio));
    }

    #[Test]
    public function nivel_es_error_solo_cuando_hay_algo_que_corregir(): void
    {
        // Sin maestro de apoyo → el usuario debe agregarlo: es accionable, va en ROJO.
        $this->assertSame('error', $this->svc()->nivelReversoVacio($this->mes, $this->anio));

        // Salario con FECHA del mes pero PERÍODO viejo → hay que corregir el período: también ROJO.
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => '14200506', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => '94043151', 'razon_social' => 'VALENCIA VILLABONA ARLEY',
            'estado_er' => -1035000, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => 10, 'anio' => 2025, 'fecha_docto' => '2026-10-31',
        ]);
        $this->assertSame('error', $this->svc()->nivelReversoVacio(10, 2026));
    }

    #[Test]
    public function nivel_es_aviso_cuando_hay_saldo_a_favor_o_pendiente_en_otros_meses(): void
    {
        // Saldo a favor (ya reversado) → informativo, no error.
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'Arley Valencia Villabona', 'activo' => true]);
        $this->salario('94043151', 'VALENCIA VILLABONA ARLEY', '14200506', 1035000); // a favor
        $this->assertSame('aviso', $this->svc()->nivelReversoVacio($this->mes, $this->anio));
    }
}

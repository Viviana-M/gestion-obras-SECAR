<?php

namespace Tests\Feature;

use App\Models\FichaProyecto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Importar responsables desde el Excel de gerencia (columnas con acento: "Código", "Responsable").
 * El encabezado se detecta sin importar acentos y el sentinela "— Sin asignar —" se guarda como vacío.
 */
class ImportarResponsablesTest extends TestCase
{
    use RefreshDatabase;

    private function gerencia(): User
    {
        return User::factory()->create(['rol' => 'admin', 'activo' => true]);
    }

    private function excel(array $filas, array $encabezados): UploadedFile
    {
        $ss = new Spreadsheet();
        $ws = $ss->getActiveSheet();
        $ws->fromArray($encabezados, null, 'A1');
        $ws->fromArray($filas, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'resp').'.xlsx';
        (new XlsxWriter($ss))->save($path);

        return new UploadedFile($path, 'responsables.xlsx', null, null, true);
    }

    #[Test]
    public function importa_el_excel_de_gerencia_con_encabezados_acentuados(): void
    {
        $archivo = $this->excel(
            [
                ['C1219101', 'AGRICOLA AUTOMOTRIZ', 'AGRICOLA AUTOMOTRIZ SAS', 'SANCHEZ VILLAN MICHAEL STIVEN', 'Contrato'],
                ['C2121301', 'JARAMILLO MORA', 'JARAMILLO MORA CONSTRUCTORA SA', 'MURIEL BALANTA FAUSTINO', 'Contrato'],
                ['C9999999', 'OBRA SIN RESP', 'CLIENTE X', '— Sin asignar —', 'Otro'],
            ],
            ['Código', 'Obra', 'Cliente', 'Responsable', 'Tipo'] // con acento, como el export real
        );

        $this->actingAs($this->gerencia())
            ->post(route('financiero.proyectos.importar-responsables'), ['archivo' => $archivo])
            ->assertRedirect();

        // Las dos con responsable quedaron asociadas.
        $this->assertSame('SANCHEZ VILLAN MICHAEL STIVEN', FichaProyecto::where('codigo_proyecto', 'C1219101')->value('responsable_obra'));
        $this->assertSame('MURIEL BALANTA FAUSTINO', FichaProyecto::where('codigo_proyecto', 'C2121301')->value('responsable_obra'));
        // El sentinela "— Sin asignar —" se guarda como vacío (null), no como texto literal.
        $this->assertNull(FichaProyecto::where('codigo_proyecto', 'C9999999')->value('responsable_obra'));
    }
}

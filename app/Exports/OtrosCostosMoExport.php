<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Hoja "Otros costos y mano de obra" del informe congelado: una fila por área (bolsa), con otros
 * costos (neto), disponible, reversado de más, mano de obra y total del área. Recibe las bolsas
 * CONGELADAS del snapshot (las mismas que muestra la pantalla), así el Excel cuadra con el informe.
 */
class OtrosCostosMoExport implements FromArray, WithTitle, WithEvents, WithColumnFormatting
{
    public function __construct(private array $bolsas) {}

    public function title(): string
    {
        return 'Otros costos y MO';
    }

    public function array(): array
    {
        $r = fn ($n) => round((float) $n);
        $filas = [['Área', 'Otros costos (neto)', 'Disponible', 'Reversado de más', 'Mano de obra', 'Total del área']];
        foreach ($this->bolsas as $b) {
            $disp = (float) ($b['otros_costos'] ?? $b['total'] ?? 0);
            $rev  = (float) ($b['total_reversado'] ?? 0);
            $neto = $b['otros_neto'] ?? ($disp - $rev);
            $filas[] = [
                $b['nombre'] ?? ($b['codigo'] ?? ''),
                $r($neto), $r($disp), $r($rev), $r($b['mano_obra'] ?? 0), $r($b['neto'] ?? $b['total'] ?? 0),
            ];
        }
        return $filas;
    }

    public function columnFormats(): array
    {
        return array_fill_keys(['B', 'C', 'D', 'E', 'F'], '#,##0');
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $cols  = $sheet->getHighestColumn();
                $sheet->getStyle('A1:'.$cols.'1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle('A1:'.$cols.'1')->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1B3F6E');
                foreach (range('A', 'F') as $c) $sheet->getColumnDimension($c)->setWidth(20);
            },
        ];
    }
}

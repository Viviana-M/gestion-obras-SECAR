<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * Consulta "Obras por corte": todas las obras del departamento a una fecha de corte, con sus valores
 * distribuidos, pendiente, estado y margen del mes. Rotulado para imprimir: título, corte y departamento,
 * encabezado azul SECAR, totales y el color de semáforo en la columna de Margen (%).
 */
class ConsultaCorteExport implements FromArray, WithTitle, WithEvents
{
    private const AZUL  = '1B3F6E';
    private const AZUL2 = '2A5C8A';
    private const GRIS  = 'EEF1F6';
    private const BORDE = 'D4DBE6';
    private const FILA_ENCABEZADO = 5;
    /** Columnas con formato de miles ($). */
    private const MONEY = ['D', 'E', 'F', 'G', 'H', 'I', 'K'];

    /**
     * @param array<int,array<int,mixed>> $filas    solo datos (12 columnas), sin encabezado ni totales.
     * @param array<int,mixed>            $totalRow fila de totales (12 columnas).
     * @param array<int,array{fila:int,col:string,bg:string,fg:string}> $pintar celdas con color de semáforo.
     */
    public function __construct(
        private string $titulo,
        private string $subtitulo,
        private array $headers,
        private array $filas,
        private array $totalRow,
        private array $pintar,
        private string $usuario,
        private \DateTimeInterface $extraidoEn,
    ) {}

    public function title(): string
    {
        return 'Obras por corte';
    }

    public function array(): array
    {
        $grid = [
            [$this->titulo],
            [$this->subtitulo],
            ['Extraído: '.$this->extraidoEn->format('d/m/Y H:i').'   ·   Obras: '.count($this->filas)],
            [''],
            $this->headers,
        ];
        foreach ($this->filas as $f) {
            $grid[] = array_values($f);
        }
        $grid[] = array_values($this->totalRow);

        return $grid;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $hEnc     = self::FILA_ENCABEZADO;
                $ultCol   = $sheet->getHighestColumn();            // 'L' (12 columnas)
                $primData = $hEnc + 1;
                $ultData  = $primData + count($this->filas) - 1;
                $filaTot  = $ultData + 1;
                if (empty($this->filas)) {
                    $ultData = $hEnc;
                    $filaTot = $hEnc + 1;
                }

                // Banda de título / subtítulo / extracción.
                $sheet->mergeCells('A1:'.$ultCol.'1');
                $sheet->mergeCells('A2:'.$ultCol.'2');
                $sheet->mergeCells('A3:'.$ultCol.'3');
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::AZUL);
                $sheet->getStyle('A1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getRowDimension(1)->setRowHeight(26);
                $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(11)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle('A2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::AZUL2);
                $sheet->getStyle('A2')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getRowDimension(2)->setRowHeight(18);
                $sheet->getStyle('A3')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('6B7686');

                // Encabezado de columnas.
                $rangoEnc = 'A'.$hEnc.':'.$ultCol.$hEnc;
                $sheet->getStyle($rangoEnc)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle($rangoEnc)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::AZUL);
                $sheet->getStyle($rangoEnc)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER)
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getRowDimension($hEnc)->setRowHeight(30);

                if (! empty($this->filas)) {
                    $rangoDatos = 'A'.$primData.':'.$ultCol.$ultData;
                    $sheet->getStyle($rangoDatos)->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::BORDE);
                    foreach (self::MONEY as $c) {
                        $sheet->getStyle($c.$primData.':'.$c.$ultData)->getNumberFormat()->setFormatCode('#,##0');
                        $sheet->getStyle($c.$primData.':'.$c.$ultData)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                    // Margen (%) con el signo de porcentaje (los '—' quedan como texto, sin afectarse).
                    $sheet->getStyle('L'.$primData.':L'.$ultData)->getNumberFormat()->setFormatCode('0.0"%"');
                    for ($r = $primData; $r <= $ultData; $r++) {
                        if (($r - $primData) % 2 === 1) {
                            $sheet->getStyle('A'.$r.':'.$ultCol.$r)->getFill()
                                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F6F9FD');
                        }
                    }
                }

                // Semáforo en la columna de Margen (%) (L).
                foreach ($this->pintar as $p) {
                    $ref = $p['col'].$p['fila'];
                    $sheet->getStyle($ref)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($p['bg']);
                    $sheet->getStyle($ref)->getFont()->setBold(true)->getColor()->setRGB($p['fg']);
                    $sheet->getStyle($ref)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }

                // Fila de totales.
                $rangoTot = 'A'.$filaTot.':'.$ultCol.$filaTot;
                $sheet->getStyle($rangoTot)->getFont()->setBold(true);
                $sheet->getStyle($rangoTot)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::GRIS);
                $sheet->getStyle($rangoTot)->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::AZUL);
                foreach (self::MONEY as $c) {
                    $sheet->getStyle($c.$filaTot)->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle($c.$filaTot)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
                $sheet->getStyle('L'.$filaTot)->getNumberFormat()->setFormatCode('0.0"%"');
                $sheet->getStyle('L'.$filaTot)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                // Anchos.
                $anchos = ['A' => 12, 'B' => 30, 'C' => 26, 'D' => 15, 'E' => 13, 'F' => 13, 'G' => 13,
                           'H' => 15, 'I' => 16, 'J' => 11, 'K' => 15, 'L' => 13];
                foreach ($anchos as $col => $w) {
                    $sheet->getColumnDimension($col)->setWidth($w);
                }

                $sheet->freezePane('A'.$primData);

                $ps = $sheet->getPageSetup();
                $ps->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
                $ps->setPaperSize(PageSetup::PAPERSIZE_A4);
                $ps->setFitToWidth(1);
                $ps->setFitToHeight(0);
                $ps->setRowsToRepeatAtTopByStartAndEnd($hEnc, $hEnc);
                $sheet->getPageMargins()->setTop(0.5)->setBottom(0.6)->setLeft(0.3)->setRight(0.3);

                $pie = 'Extraído por: '.$this->usuario.'   ·   '.$this->extraidoEn->format('d/m/Y H:i');
                $pie = str_replace('&', '&&', $pie);
                $sheet->getHeaderFooter()->setOddFooter('&L&8'.$pie.'&R&8Página &P de &N');
                $sheet->getHeaderFooter()->setEvenFooter('&L&8'.$pie.'&R&8Página &P de &N');
            },
        ];
    }
}

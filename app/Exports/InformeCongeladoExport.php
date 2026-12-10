<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Informe de costos CONGELADO completo, en un solo libro de varias hojas:
 *   1) "Resumen"           — ingreso/costos/rentabilidad por tipo de proyecto.
 *   2) "Otros costos y MO" — bolsas congeladas (otros costos, reversado, mano de obra) por área.
 *   3) "Por obra"          — detalle por obra (ingreso, componentes distribuidos, costo, margen, saldos).
 * Así la descarga trae TODO el informe, no solo la tabla superior.
 */
class InformeCongeladoExport implements WithMultipleSheets
{
    public function __construct(
        private array $tabla,
        private array $todo,
        private array $tipos,
        private array $categorias,
        private string $periodo,
        private array $bolsas,
        private array $obrasFilas,
        private array $obrasPintar = [],
        private array $obrasMoney = []
    ) {}

    public function sheets(): array
    {
        $sheets = [
            new ResumenDistribucionExport($this->tabla, $this->todo, $this->tipos, $this->categorias, $this->periodo),
        ];
        if (! empty($this->bolsas)) {
            $sheets[] = new OtrosCostosMoExport($this->bolsas);
        }
        $sheets[] = new ReporteObrasExport($this->obrasFilas, $this->obrasPintar, $this->obrasMoney);

        return $sheets;
    }
}

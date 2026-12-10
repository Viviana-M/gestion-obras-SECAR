<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Informe de costos CONGELADO en un solo libro de dos hojas:
 *   1) "Resumen" — ingreso/costos/rentabilidad por tipo de proyecto.
 *   2) "Por obra" — detalle por obra, con las MISMAS columnas que muestra la pantalla del informe.
 * Así la descarga trae el informe completo, no solo la tabla superior.
 */
class InformeCongeladoExport implements WithMultipleSheets
{
    public function __construct(
        private array $tabla,
        private array $todo,
        private array $tipos,
        private array $categorias,
        private string $periodo,
        private array $obrasFilas,
        private array $obrasPintar = [],
        private array $obrasMoney = []
    ) {}

    public function sheets(): array
    {
        return [
            new ResumenDistribucionExport($this->tabla, $this->todo, $this->tipos, $this->categorias, $this->periodo),
            new ReporteObrasExport($this->obrasFilas, $this->obrasPintar, $this->obrasMoney),
        ];
    }
}

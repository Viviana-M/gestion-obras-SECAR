<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renumera la versión de las distribuciones de OBRAS de forma secuencial por (mes, año, departamento),
 * en orden de creación. Antes el contador de versión era por departamento SIN separar el tipo, así que
 * cuando "Otros costos" (tipo areas) se guardaba antes que la primera "Distribución de costos", la obras
 * arrancaba en v2 (sin historial que desplegar). El código ya numera por tipo; esto corrige lo existente.
 *
 * `version` es solo informativo (badge e historial en "Mis distribuciones"); no afecta planos ni informes
 * (que usan el id de la versión congelada), por eso renumerar es seguro.
 */
return new class extends Migration
{
    public function up(): void
    {
        $filas = DB::table('distribuciones')->where('tipo', 'obras')
            ->orderBy('id')
            ->get(['id', 'mes', 'anio', 'departamento']);

        $seq = [];
        foreach ($filas as $r) {
            $k = $r->mes.'|'.$r->anio.'|'.($r->departamento ?? '');
            $seq[$k] = ($seq[$k] ?? 0) + 1;
            DB::table('distribuciones')->where('id', $r->id)->update(['version' => $seq[$k]]);
        }
    }

    public function down(): void
    {
        // Corrección de datos (renumeración informativa): no se revierte.
    }
};

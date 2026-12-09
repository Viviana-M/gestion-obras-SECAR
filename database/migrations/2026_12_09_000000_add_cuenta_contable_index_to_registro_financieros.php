<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índice compuesto para los agregados "obra-wide" de Distribución de costos, que filtran por
 * cuenta_mayor = 'Costos por aplicar' + cuenta_contable LIKE '1420%' + ventana de período, SIN
 * codigo_proyecto en el WHERE (por eso el índice (codigo_proyecto, anio, mes) no les sirve). Antes
 * hacían un scan de la partición "Costos por aplicar" de la tabla más grande en cada carga y filtro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registro_financieros', function (Blueprint $table) {
            $table->index(
                ['cuenta_mayor', 'cuenta_contable', 'anio', 'mes', 'codigo_proyecto'],
                'rf_cm_cc_periodo_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('registro_financieros', function (Blueprint $table) {
            $table->dropIndex('rf_cm_cc_periodo_idx');
        });
    }
};

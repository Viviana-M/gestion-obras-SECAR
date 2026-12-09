<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha de cierre en obras_estado: cuando una obra se cierra DESDE la distribución, se registra la
 * fecha (por defecto el último día del mes que se está distribuyendo). Así la distribución puede
 * mostrar las órdenes cerradas ESE mes (parte integral del proceso) y ocultarlas los meses siguientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('obras_estado', function (Blueprint $table) {
            $table->date('fecha_cierre')->nullable()->after('estado');
        });
    }

    public function down(): void
    {
        Schema::table('obras_estado', function (Blueprint $table) {
            $table->dropColumn('fecha_cierre');
        });
    }
};

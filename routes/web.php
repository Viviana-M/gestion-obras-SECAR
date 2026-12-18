<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PreferenciaController;
use App\Http\Controllers\Operativo\MaestroComercialController;
use App\Http\Controllers\Contable\HomologacionController;
use App\Http\Controllers\Contable\PlanoReversionController;
use App\Http\Controllers\Contable\PlanoContableController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Middleware\UsuarioActivo;
use App\Http\Controllers\Contable\PlanoReclasificacionController;

Route::get('/', function () {
    // Si ya inició sesión, llévalo a su página de inicio (primer módulo con permiso);
    // si no, la portada pública.
    if (auth()->check()) {
        return redirect(auth()->user()->paginaInicio());
    }
    return view('welcome');
});

Route::get('/dashboard', [\App\Http\Controllers\DashboardInicioController::class, 'index'])
    ->middleware(['auth', 'verified', UsuarioActivo::class])
    ->name('dashboard');

Route::middleware(['auth', UsuarioActivo::class])->group(function () {

    // Perfil (cualquier usuario autenticado)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Preferencias de la interfaz (cualquier usuario autenticado)
    Route::post('/preferencias/menu', [PreferenciaController::class, 'guardarMenu'])->name('preferencias.menu');

    // ══════════════════════ CONTABILIDAD ══════════════════════
    Route::middleware('modulo:contabilidad')->group(function () {

        // Homologaciones (plan de cuentas 14 ↔ 61)
        Route::get('/contable/homologaciones', [HomologacionController::class, 'index'])->name('contable.homologaciones.index');
        Route::post('/contable/homologaciones/importar', [HomologacionController::class, 'importar'])->name('contable.homologaciones.importar');
        Route::post('/contable/homologaciones/manual', [HomologacionController::class, 'guardar'])->name('contable.homologaciones.guardar');
        Route::put('/contable/homologaciones/{homologacion}', [HomologacionController::class, 'actualizar'])->name('contable.homologaciones.actualizar');
        Route::delete('/contable/homologaciones/{homologacion}', [HomologacionController::class, 'eliminar'])->name('contable.homologaciones.eliminar');

        // Cargas y cierres
        Route::get('/contable/carga', [\App\Http\Controllers\Financiero\CargaFinancieraController::class, 'index'])->name('contable.carga');
        Route::post('/contable/carga', [\App\Http\Controllers\Financiero\CargaFinancieraController::class, 'store'])->name('contable.carga.store');
        Route::post('/contable/carga/preparar', [\App\Http\Controllers\Financiero\CargaFinancieraController::class, 'preparar'])->name('contable.carga.preparar');
        Route::post('/contable/carga/procesar', [\App\Http\Controllers\Financiero\CargaFinancieraController::class, 'procesar'])->name('contable.carga.procesar');
        Route::delete('/contable/carga/{id}', [\App\Http\Controllers\Financiero\CargaFinancieraController::class, 'destroy'])->name('contable.carga.eliminar');
        Route::get('/contable/cierre-obras', [\App\Http\Controllers\Contable\CierreObrasController::class, 'index'])->name('contable.cierre-obras');
        Route::post('/contable/cierre-obras/excel', [\App\Http\Controllers\Contable\CierreObrasController::class, 'cargarExcel'])->name('contable.cierre-obras.excel');
        Route::post('/contable/cierre-obras/manual', [\App\Http\Controllers\Contable\CierreObrasController::class, 'cerrarManual'])->name('contable.cierre-obras.manual');
        Route::delete('/contable/cierre-obras/{id}', [\App\Http\Controllers\Contable\CierreObrasController::class, 'destroy'])->name('contable.cierre-obras.eliminar');
        // Plano de cuentas 14 con saldos contrarios (reversión): página + descarga + aplicar.
        Route::get('/contable/plano-reversion', [PlanoReversionController::class, 'index'])->name('contable.plano-reversion.index');
        Route::get('/contable/plano-reversion/excel', [PlanoReversionController::class, 'exportarPlano'])->name('contable.plano-reversion.excel');
        Route::post('/contable/plano-reversion/aplicar', [PlanoReversionController::class, 'aplicar'])->name('contable.plano-reversion.aplicar');

        // Plano 2 — Compensación entre cuentas 14 (14↔14): obras no cerradas con 1420 neto ≈ 0 pero
        // descuadrado por dentro (subcuentas opuestas). Compensa las subcuentas entre sí, sin tocar la 61.
        Route::get('/contable/compensacion-14', [\App\Http\Controllers\Contable\CompensacionCuentas14Controller::class, 'index'])->name('contable.compensacion-14.index');
        Route::get('/contable/compensacion-14/excel', [\App\Http\Controllers\Contable\CompensacionCuentas14Controller::class, 'exportarPlano'])->name('contable.compensacion-14.excel');
        Route::post('/contable/compensacion-14/aplicar', [\App\Http\Controllers\Contable\CompensacionCuentas14Controller::class, 'aplicar'])->name('contable.compensacion-14.aplicar');

        // Reclasificación 14→61 de la MO de apoyo. La pantalla propia (index) se retiró: el reverso se
        // hace desde «Planilla PILA» (Autoliquidación), que usa detalle/plano/aplicar de aquí.
        Route::get('/contable/redistribucion-mo/detalle', [\App\Http\Controllers\Contable\RedistribucionMoEspecialController::class, 'detalle'])->name('contable.redistribucion-mo.detalle');
        Route::get('/contable/redistribucion-mo/plano', [\App\Http\Controllers\Contable\RedistribucionMoEspecialController::class, 'plano'])->name('contable.redistribucion-mo.plano');
        Route::post('/contable/redistribucion-mo/aplicar', [\App\Http\Controllers\Contable\RedistribucionMoEspecialController::class, 'aplicar'])->name('contable.redistribucion-mo.aplicar');

        // Cierre / apertura del período de edición de la Distribución.
        Route::get('/contable/cierre', [\App\Http\Controllers\Contable\CierrePeriodoController::class, 'index'])->name('contable.cierre.index');
        Route::post('/contable/cierre', [\App\Http\Controllers\Contable\CierrePeriodoController::class, 'toggle'])->name('contable.cierre.toggle');

        // Autoliquidación de aportes (PILA) — carga y resumen (fase 1).
        Route::get('/contable/autoliquidacion', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'index'])->name('contable.autoliquidacion.index');
        Route::post('/contable/autoliquidacion', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'store'])->name('contable.autoliquidacion.store');
        Route::post('/contable/autoliquidacion/preparar', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'preparar'])->name('contable.autoliquidacion.preparar');
        Route::post('/contable/autoliquidacion/procesar', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'procesar'])->name('contable.autoliquidacion.procesar');
        // Vaciar (borrar) los aportes de un período, para recargar limpio.
        Route::post('/contable/autoliquidacion/vaciar', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'vaciar'])->name('contable.autoliquidacion.vaciar');
        // Descarga a Excel del costo de seguridad social por persona (pestaña del módulo).
        Route::get('/contable/autoliquidacion/personas/excel', [\App\Http\Controllers\Contable\AutoliquidacionController::class, 'personasExcel'])->name('contable.autoliquidacion.personas.excel');
        // Cargue del movimiento comercial (ítems → items_distribucion)
        Route::get('/contable/movimiento-comercial', [\App\Http\Controllers\Contable\MovimientoComercialController::class, 'index'])->name('contable.movimiento-comercial.index');
        Route::post('/contable/movimiento-comercial', [\App\Http\Controllers\Contable\MovimientoComercialController::class, 'store'])->name('contable.movimiento-comercial.store');
        Route::post('/contable/movimiento-comercial/preparar', [\App\Http\Controllers\Contable\MovimientoComercialController::class, 'preparar'])->name('contable.movimiento-comercial.preparar');
        Route::post('/contable/movimiento-comercial/procesar', [\App\Http\Controllers\Contable\MovimientoComercialController::class, 'procesar'])->name('contable.movimiento-comercial.procesar');

        // Plano contable (distribución 14 → 61)
        Route::get('/contable/plano-contable', [PlanoContableController::class, 'index'])->name('contable.plano-contable');
        Route::get('/contable/plano-contable/{distribucion}/descargar', [PlanoContableController::class, 'exportarPlano'])->name('contable.plano-contable.descargar');
        Route::post('/contable/plano-contable/{distribucion}/aplicar', [PlanoContableController::class, 'aplicar'])->name('contable.plano-contable.aplicar');
        Route::post('/contable/plano-contable/{distribucion}/habilitar', [PlanoContableController::class, 'habilitar'])->name('contable.plano-contable.habilitar');
        // Plano de MANO DE OBRA visible desde Contabilidad (asiento 14→61 de MO, aparte del de costos).
        // Reutiliza el controlador de Operaciones; el permiso de Contabilidad se verifica en el controlador.
        Route::get ('/contable/plano-mano-obra',         [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'plano'])  ->name('contable.plano-mano-obra.descargar');
        Route::post('/contable/plano-mano-obra/aplicar', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'aplicar'])->name('contable.plano-mano-obra.aplicar');
        Route::get   ('/contable/reclasificaciones',                    [PlanoReclasificacionController::class, 'index'])    ->name('contable.reclasificaciones.index');
        Route::get   ('/contable/reclasificaciones/{homologacion}',     [PlanoReclasificacionController::class, 'detalle'])  ->name('contable.reclasificaciones.detalle');
        Route::get   ('/contable/reclasificaciones/{homologacion}/plano',[PlanoReclasificacionController::class, 'descargar'])->name('contable.reclasificaciones.descargar');
        Route::post  ('/contable/reclasificaciones/{homologacion}/marcar',[PlanoReclasificacionController::class, 'marcar']) ->name('contable.reclasificaciones.marcar');

        // Plano de reclasificación de saldos de cuenta 14 al costo (cierre de proyectos inactivos),
        // en el formato de 4 hojas de SIESA. Filtrable por departamento/proyecto/monto.
        Route::get('/contable/plano-cierre-14', [\App\Http\Controllers\Contable\PlanoCierre14Controller::class, 'descargar'])->name('contable.plano-cierre-14.descargar');

        // Cruce cuenta 14 vs tercero SECAR (saldo real por aplicar contra terceros reales).
        Route::get('/contable/cruce-secar', [\App\Http\Controllers\Contable\CruceSecarController::class, 'index'])->name('contable.cruce-secar.index');
        Route::get('/contable/cruce-secar/excel', [\App\Http\Controllers\Contable\CruceSecarController::class, 'excel'])->name('contable.cruce-secar.excel');

        // Posibles duplicados en registro_financieros (solo lectura, para revisar).
        Route::get('/contable/duplicados', [\App\Http\Controllers\Contable\DuplicadosController::class, 'index'])->name('contable.duplicados.index');

        // Validación de sobre-reversión: reversiones (crédito) sin costo (débito) detrás. Permite
        // confirmar y eliminar el exceso con un clic (nunca en silencio al cargar).
        Route::get('/contable/sobre-reversion', [\App\Http\Controllers\Contable\SobreReversionController::class, 'index'])->name('contable.sobre-reversion.index');
        Route::post('/contable/sobre-reversion/eliminar', [\App\Http\Controllers\Contable\SobreReversionController::class, 'eliminar'])->name('contable.sobre-reversion.eliminar');

        // Planos aplicados por el sistema en la cuenta 14 (auditoría): ver y deshacer.
        Route::get('/contable/planos-aplicados', [\App\Http\Controllers\Contable\PlanosAplicadosController::class, 'index'])->name('contable.planos-aplicados.index');
        Route::post('/contable/planos-aplicados/{plano}/deshacer', [\App\Http\Controllers\Contable\PlanosAplicadosController::class, 'deshacer'])->name('contable.planos-aplicados.deshacer');

        // Conciliación y cierre de cuenta 14 (y 6) vs ERP, con bloqueo del período conciliado.
        Route::get('/contable/conciliacion-cierre', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'index'])->name('contable.conciliacion-cierre.index');
        Route::post('/contable/conciliacion-cierre/erp', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'subirErp'])->name('contable.conciliacion-cierre.erp');
        Route::post('/contable/conciliacion-cierre/limpiar', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'limpiar'])->name('contable.conciliacion-cierre.limpiar');
        Route::get('/contable/conciliacion-cierre/excel', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'excel'])->name('contable.conciliacion-cierre.excel');
        Route::post('/contable/conciliacion-cierre/cerrar', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'cerrar'])->name('contable.conciliacion-cierre.cerrar');
        Route::post('/contable/conciliacion-cierre/{cierre}/reabrir', [\App\Http\Controllers\Contable\ConciliacionCierreController::class, 'reabrir'])->name('contable.conciliacion-cierre.reabrir');

        // Reconciliación cuenta 14: sistema vs archivo del ERP.
        Route::get('/contable/recon14', [\App\Http\Controllers\Contable\ReconciliacionErpController::class, 'index'])->name('contable.recon14.index');
        Route::post('/contable/recon14', [\App\Http\Controllers\Contable\ReconciliacionErpController::class, 'store'])->name('contable.recon14.store');
        Route::get('/contable/recon14/excel', [\App\Http\Controllers\Contable\ReconciliacionErpController::class, 'excel'])->name('contable.recon14.excel');
        Route::post('/contable/recon14/limpiar', [\App\Http\Controllers\Contable\ReconciliacionErpController::class, 'limpiar'])->name('contable.recon14.limpiar');

        // Maestros de mano de obra (acceso Contabilidad y admin).
        Route::get('/contable/terceros-mano-obra', [\App\Http\Controllers\Admin\TerceroManoObraController::class, 'index'])->name('contable.terceros-mano-obra.index');
        Route::post('/contable/terceros-mano-obra', [\App\Http\Controllers\Admin\TerceroManoObraController::class, 'store'])->name('contable.terceros-mano-obra.store');
        Route::put('/contable/terceros-mano-obra/{terceroManoObra}', [\App\Http\Controllers\Admin\TerceroManoObraController::class, 'update'])->name('contable.terceros-mano-obra.update');
        Route::put('/contable/terceros-mano-obra/{terceroManoObra}/toggle', [\App\Http\Controllers\Admin\TerceroManoObraController::class, 'toggle'])->name('contable.terceros-mano-obra.toggle');
        Route::get('/contable/mano-obra-apoyo', [\App\Http\Controllers\Admin\ManoObraDirectaController::class, 'index'])->name('contable.mano-obra-apoyo.index');
        Route::post('/contable/mano-obra-apoyo', [\App\Http\Controllers\Admin\ManoObraDirectaController::class, 'store'])->name('contable.mano-obra-apoyo.store');
        Route::put('/contable/mano-obra-apoyo/{manoObraDirecta}', [\App\Http\Controllers\Admin\ManoObraDirectaController::class, 'update'])->name('contable.mano-obra-apoyo.update');
        Route::put('/contable/mano-obra-apoyo/{manoObraDirecta}/toggle', [\App\Http\Controllers\Admin\ManoObraDirectaController::class, 'toggle'])->name('contable.mano-obra-apoyo.toggle');
    });

    // ══════════════════════ FINANCIERO ══════════════════════
    Route::middleware('modulo:gestion_financiera')->group(function () {
        Route::get('/financiero/dashboard', [\App\Http\Controllers\Financiero\DashboardController::class, 'index'])->name('financiero.dashboard');
        Route::get('/financiero/detalle', [\App\Http\Controllers\Financiero\DashboardController::class, 'detalle'])->name('financiero.detalle');
        Route::get('/financiero/detalle-cuenta', [\App\Http\Controllers\Financiero\DashboardController::class, 'detalleCuenta'])->name('financiero.detalle.cuenta');
        Route::get('/financiero/historicos', [\App\Http\Controllers\Financiero\HistoricosController::class, 'index'])->name('financiero.historicos');
        Route::get('/financiero/historicos/detalle', [\App\Http\Controllers\Financiero\HistoricosController::class, 'detalle'])->name('financiero.historicos.detalle');
        Route::get('/financiero/historicos/detalle-cuenta', [\App\Http\Controllers\Financiero\HistoricosController::class, 'detalleCuenta'])->name('financiero.historicos.detalle.cuenta');
        Route::get('/financiero/estados-financieros', [\App\Http\Controllers\Financiero\EstadosFinancierosController::class, 'index'])->name('financiero.estados');
        // Consulta de proyectos para gerencia (solo lectura): margen y esquema de costos por obra.
        Route::get('/financiero/proyectos', [\App\Http\Controllers\Financiero\ConsultaProyectosController::class, 'index'])->name('financiero.proyectos');
        Route::get('/financiero/proyectos/excel', [\App\Http\Controllers\Financiero\ConsultaProyectosController::class, 'excel'])->name('financiero.proyectos.excel');
        // Proyectos cerrados: misma vista de tarjetas que Margen, pero consultando los cerrados.
        Route::get('/financiero/proyectos-cerrados', [\App\Http\Controllers\Financiero\ConsultaProyectosController::class, 'cerrados'])->name('financiero.proyectos.cerrados');
        Route::get('/financiero/proyectos-cerrados/excel', [\App\Http\Controllers\Financiero\ConsultaProyectosController::class, 'cerradosExcel'])->name('financiero.proyectos.cerrados.excel');
        // Importar responsables (carga masiva del maestro de OTs): actualiza responsable_obra y comercial.
        Route::post('/financiero/proyectos/importar-responsables', [\App\Http\Controllers\Financiero\ConsultaProyectosController::class, 'importarResponsables'])->name('financiero.proyectos.importar-responsables');
        Route::get('/financiero/comparativo', [\App\Http\Controllers\Financiero\DashboardController::class, 'comparativo'])->name('financiero.comparativo');
    });

    // ══════════════════════ OPERATIVO ══════════════════════
    Route::middleware('modulo:operacion')->group(function () {
        Route::get('/operativo/dashboard', function () {
            return view('operativo.dashboard');
        });

        // Distribución de costos
        Route::get('/operativo/distribucion/consultas', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultas'])->name('operativo.distribucion.consultas');
        Route::get('/operativo/distribucion/reporte-saldos', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'reporteSaldos'])->name('operativo.distribucion.reporte-saldos');
        Route::get('/operativo/distribucion/detalle-bolsa/excel', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'exportarDetalleBolsa'])->name('operativo.distribucion.detalle-bolsa.excel');

        // Distribución de mano de obra por tercero (acciones del grid de bolsas, por departamento).
        Route::post('/operativo/mano-obra/guardar', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'guardar'])->name('operativo.mano-obra.guardar');
        Route::post('/operativo/mano-obra/precargar', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'precargar'])->name('operativo.mano-obra.precargar');
        Route::get('/operativo/mano-obra/resumen', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'resumen'])->name('operativo.mano-obra.resumen');
        Route::get('/operativo/mano-obra/resumen/excel', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'resumenExcel'])->name('operativo.mano-obra.resumen.excel');
        Route::get('/operativo/mano-obra/plano', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'plano'])->name('operativo.mano-obra.plano');
        Route::post('/operativo/mano-obra/aplicar', [\App\Http\Controllers\Operativo\DistribucionManoObraController::class, 'aplicar'])->name('operativo.mano-obra.aplicar');
        // Consulta de obras (solo lectura) para ingenieros: réplica en vivo de las tarjetas de la
        // distribución. Requiere solo operación:ver (la pantalla editable exige operación:editar).
        Route::get('/operativo/consulta-obras', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultaObras'])->name('operativo.consulta-obras');
        // Consulta "Obras por corte": todas las obras del departamento a una fecha de corte, con valores y estado.
        Route::get('/operativo/consulta-corte', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultaCorte'])->name('operativo.consulta-corte');
        Route::get('/operativo/consulta-corte/excel', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultaCorteExcel'])->name('operativo.consulta-corte.excel');
        // Consulta de provisiones (cuenta 26) por tercero, solo lectura.
        Route::get('/operativo/consulta-provisiones', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultaProvisiones'])->name('operativo.consulta-provisiones');
        Route::get('/operativo/consulta-provisiones/excel', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultaProvisionesExcel'])->name('operativo.consulta-provisiones.excel');
        // La distribución editable queda para quien distribuye: exige operación:editar.
        Route::get('/operativo/distribucion', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'index'])->middleware('modulo:operacion,editar')->name('operativo.distribucion');
        Route::post('/operativo/distribucion/guardar', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'guardar'])->name('operativo.distribucion.guardar');
        Route::post('/operativo/distribucion/resumen', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'resumen'])->name('operativo.distribucion.resumen');
        Route::get ('/operativo/distribucion/resumen-general', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'resumenGeneral'])->name('operativo.distribucion.resumen-general');
        Route::post('/operativo/distribucion/bolsa-montos', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'guardarBolsaMontos'])->name('operativo.distribucion.bolsa-montos');
        Route::post('/operativo/provisiones', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'crearProvision'])->name('operativo.provisiones.crear');
        Route::post('/operativo/provisiones/{provision}/reversar', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'reversarProvision'])->name('operativo.provisiones.reversar');
        Route::delete('/operativo/provisiones/{provision}', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'eliminarProvision'])->name('operativo.provisiones.eliminar');
        // Informe: facturado por tipo de obra
        Route::get('/operativo/facturado', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'facturado'])->name('operativo.facturado');
        // Fase D: reasignar un ítem de una obra a otra
        Route::post('/operativo/items/{item}/reasignar', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'reasignarItem'])->name('operativo.items.reasignar');
        Route::get('/operativo/distribucion/{distribucion}/trazabilidad', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'trazabilidad'])->name('operativo.distribucion.trazabilidad');
        Route::get('/operativo/distribucion/version/{version}', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'verVersion'])->name('operativo.distribucion.version');
        Route::post('/operativo/distribucion/version/{version}/restaurar', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'restaurarVersion'])->name('operativo.distribucion.version.restaurar');
        Route::get('/operativo/distribucion/areas/{distribucion}/consultar', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'consultarAreas'])->name('operativo.distribucion.areas-consultar');
        Route::get('/operativo/distribucion/{distribucion}/reporte-obras', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'reporteObras'])->name('operativo.distribucion.reporte-obras');
        Route::delete('/operativo/distribucion/{distribucion}', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'eliminar'])->name('operativo.distribucion.eliminar');
        Route::get('/operativo/distribucion-areas', [\App\Http\Controllers\Operativo\DistribucionAreasController::class, 'index'])->name('operativo.distribucion-areas');

        // Maestro de proyectos (carga comercial)
        Route::get('/operativo/maestro-comercial', [MaestroComercialController::class, 'index'])->name('operativo.maestro.index');
        Route::post('/operativo/maestro-comercial/importar', [MaestroComercialController::class, 'importar'])->name('operativo.maestro.importar');
        Route::post('/operativo/maestro-comercial/manual', [MaestroComercialController::class, 'guardar'])->name('operativo.maestro.guardar');
        Route::put('/operativo/maestro-comercial/{ficha}', [MaestroComercialController::class, 'actualizar'])->name('operativo.maestro.actualizar');
        Route::delete('/operativo/maestro-comercial/{ficha}', [MaestroComercialController::class, 'eliminar'])->name('operativo.maestro.eliminar');

        // Solicitar autorización de gerencia para distribuir en un proyecto sin ingreso.
        Route::post('/operativo/autorizaciones/solicitar', [\App\Http\Controllers\Operativo\AutorizacionDistribucionController::class, 'solicitar'])->name('operativo.autorizaciones.solicitar');

        // Obras abiertas con costo pero sin saldo en cuenta 14 (lista de revisión).
        Route::get('/operativo/obras-revision', [\App\Http\Controllers\Operativo\ObrasRevisionController::class, 'index'])->name('operativo.obras-revision.index');
        Route::get('/operativo/obras-revision/excel', [\App\Http\Controllers\Operativo\ObrasRevisionController::class, 'exportarExcel'])->name('operativo.obras-revision.excel');
        Route::post('/operativo/obras-revision/observar', [\App\Http\Controllers\Operativo\ObrasRevisionController::class, 'observar'])->name('operativo.obras-revision.observar');
        // Cierre masivo: envía a cierre todas las obras que muestra la pantalla de revisión.
        Route::post('/operativo/obras-revision/cerrar-todas', [\App\Http\Controllers\Operativo\ObrasRevisionController::class, 'cerrarTodas'])->name('operativo.obras-revision.cerrar-todas');
    });

    // ══════════════════════ AUTORIZACIONES (solo gerencia, verificado en el controlador) ══════════════════════
    // No va bajo modulo:operacion: un director/gerente puede resolver aunque no tenga ese módulo.
    Route::get('/operativo/autorizaciones', [\App\Http\Controllers\Operativo\AutorizacionDistribucionController::class, 'index'])->name('operativo.autorizaciones.index');
    Route::post('/operativo/autorizaciones/{autorizacion}/aprobar', [\App\Http\Controllers\Operativo\AutorizacionDistribucionController::class, 'aprobar'])->name('operativo.autorizaciones.aprobar');
    Route::post('/operativo/autorizaciones/{autorizacion}/rechazar', [\App\Http\Controllers\Operativo\AutorizacionDistribucionController::class, 'rechazar'])->name('operativo.autorizaciones.rechazar');

    // Obras inactivas con saldo en cuenta 14 (revisión antes de cerrar). Fuera de
    // modulo:operacion: Contabilidad también debe poder verlo (permiso verificado en el controlador).
    Route::get('/operativo/obras-inactivas', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'obrasInactivas'])->name('operativo.obras-inactivas.index');
    Route::get('/operativo/obras-inactivas/excel', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'obrasInactivasExcel'])->name('operativo.obras-inactivas.excel');
    Route::get('/operativo/obras-inactivas/detalle', [\App\Http\Controllers\Operativo\DistribucionCostosController::class, 'obrasInactivasDetalle'])->name('operativo.obras-inactivas.detalle');

    // ══════════════════════ COMERCIAL ══════════════════════
    // ══════════════════════ ADMINISTRACIÓN (solo admin, verificado en el controlador) ══════════════════════
    Route::get('/admin/usuarios', [UsuarioController::class, 'index'])->name('admin.usuarios.index');
    Route::get('/admin/usuarios/crear', [UsuarioController::class, 'create'])->name('admin.usuarios.create');
    Route::post('/admin/usuarios', [UsuarioController::class, 'store'])->name('admin.usuarios.store');
    Route::get('/admin/usuarios/{usuario}/editar', [UsuarioController::class, 'edit'])->name('admin.usuarios.edit');
    Route::put('/admin/usuarios/{usuario}', [UsuarioController::class, 'update'])->name('admin.usuarios.update');
    Route::post('/admin/usuarios/{usuario}/estado', [UsuarioController::class, 'toggleActivo'])->name('admin.usuarios.estado');
    Route::get('/admin/un-bolsas', [\App\Http\Controllers\Admin\UnBolsaController::class, 'index'])->name('admin.un-bolsas.index');
    Route::post('/admin/un-bolsas', [\App\Http\Controllers\Admin\UnBolsaController::class, 'store'])->name('admin.un-bolsas.store');
    Route::put('/admin/un-bolsas/{unBolsa}', [\App\Http\Controllers\Admin\UnBolsaController::class, 'update'])->name('admin.un-bolsas.update');
    Route::put('/admin/un-bolsas/{unBolsa}/toggle', [\App\Http\Controllers\Admin\UnBolsaController::class, 'toggle'])->name('admin.un-bolsas.toggle');
    Route::get('/admin/llave-items', [\App\Http\Controllers\Admin\LlaveItemCuentaController::class, 'index'])->name('admin.llave-items.index');
    Route::post('/admin/llave-items', [\App\Http\Controllers\Admin\LlaveItemCuentaController::class, 'store'])->name('admin.llave-items.store');
    Route::post('/admin/llave-items/importar', [\App\Http\Controllers\Admin\LlaveItemCuentaController::class, 'importar'])->name('admin.llave-items.importar');
    Route::put('/admin/llave-items/{llaveItemCuenta}', [\App\Http\Controllers\Admin\LlaveItemCuentaController::class, 'update'])->name('admin.llave-items.update');
    Route::put('/admin/llave-items/{llaveItemCuenta}/toggle', [\App\Http\Controllers\Admin\LlaveItemCuentaController::class, 'toggle'])->name('admin.llave-items.toggle');
});
require __DIR__.'/auth.php';

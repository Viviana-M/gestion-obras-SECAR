@extends('layouts.app')

@section('title', $titulo ?? 'Margen por proyecto')

@section('content')
<style>
    @keyframes handBounce { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-7px)} }
    @keyframes esqPulse { 0%,100%{box-shadow:0 0 0 0 rgba(99,102,241,.0)} 50%{box-shadow:0 0 0 4px rgba(99,102,241,.22)} }
    .hint-hand{display:inline-block;animation:handBounce 1s ease-in-out infinite;font-size:20px;margin-left:6px}
    .btn-esquema.hint-on{animation:esqPulse 1.4s ease-in-out infinite;border-color:#6366F1}
    .guia-fade{animation:guiaFade .2s ease-out} @keyframes guiaFade{from{opacity:0}to{opacity:1}}
</style>
@php
    $meses = ['','Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
    $fmt = fn($n) => '$'.number_format((float) $n, 0, ',', '.');
    $pct = fn($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
    // Esquema (orden pedido por gerencia) y su etiqueta.
    $orden = ['MOI','EQU-MAT-SUM','MOE','MOFIJAOPER','OTROS COSTO'];
    $part = fn($v, $ing) => abs($ing) > 0.5 ? number_format($v / $ing * 100, 1, ',', '.').'%' : '—';
    // Semáforo financiero por departamento. Devuelve [fondo, texto].
    $sem = fn($v, $dep) => \App\Services\DistribucionService::COLORES_SEMAFORO[
        \App\Services\DistribucionService::nivelMargenCalor($v, $dep)
    ];
    $colSigno = fn($v) => $v === null ? '#6B7280' : ($v < 0 ? '#DC2626' : '#15803D');
    // Estado de la obra en el sistema (badge).
    $estLabel = ['abierta' => 'Abierta', 'parcial' => 'Parcial', 'cerrada' => 'Cerrado'];
    $estCol   = ['abierta' => ['#DCFCE7', '#15803D'], 'parcial' => ['#FEF3C7', '#B45309'], 'cerrada' => ['#F3F4F6', '#6B7280']];
    // Config de pantalla (Margen por proyecto vs Proyectos cerrados), reutilizando esta misma vista.
    $esCerrados = $esCerrados ?? false;
    $rutaIndex  = $rutaIndex ?? 'financiero.proyectos';
    $rutaExcel  = $rutaExcel ?? 'financiero.proyectos.excel';
    $titulo     = $titulo ?? 'Margen por proyecto';
    $guiaKey    = $esCerrados ? 'cerrados_guia_v1' : 'margen_guia_v1';
    // URL base del Excel (con filtros actuales, SIN códigos: el JS agrega los seleccionados).
    $excelBase = route($rutaExcel, ['mes'=>$mes,'anio'=>$anio,'departamento'=>$departamento,'tipo'=>$tipo,'responsable'=>$responsable,'q'=>$q,'ocultar_ceros'=>$ocultarCeros ? 1 : null]);
@endphp

<x-page-banner :title="$titulo" :icon="$esCerrados ? '🔒' : '📊'" :badge="$departamento ? ucfirst($departamento) : null">
    @if($esCerrados)
    Obras <b>cerradas</b> hasta el mes elegido · margen acumulado al corte · solo lectura.
    @else
    Margen real por obra: <b>del mes</b> y <b>acumulado al corte</b> · solo obras abiertas y parciales · solo lectura.
    @endif
    <x-slot:actions>
        {{-- Acciones en tarjeta blanca sobre el banner, para que se lean claro y no se pierdan abajo. --}}
        <div style="display:flex;gap:8px;align-items:center;background:#fff;border-radius:11px;padding:7px 9px;box-shadow:0 4px 14px rgba(0,0,0,.18);flex-wrap:wrap">
            <button type="button" onclick="abrirGuia()" title="Guía rápida"
                    style="padding:8px 12px;background:#fff;border:1px solid #C7D2FE;color:#4338CA;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap">❔ Guía</button>
            @if(count($obras) > 0)
            <button type="button" id="btn-todos-esq" onclick="toggleTodos()"
                    style="padding:8px 12px;background:#fff;border:1px solid #D1D5DB;color:#374151;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap">⬍ Expandir todos</button>
            <a href="{{ $excelBase }}"
               style="padding:8px 14px;background:#15803D;color:white;border-radius:8px;font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap">⬇ Excel</a>
            @endif
        </div>
    </x-slot:actions>
</x-page-banner>

@if(session('success'))
<div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:8px;padding:10px 14px;font-size:13px;color:#15803D;margin:1rem 0">{{ session('success') }}</div>
@endif
@if(session('error'))
<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:10px 14px;font-size:13px;color:#DC2626;margin:1rem 0">{{ session('error') }}</div>
@endif

@if(auth()->user()?->esGerencia() && ! $esCerrados)
<details class="card" style="margin:1rem 0;padding:14px 16px">
    <summary style="cursor:pointer;font-size:13px;font-weight:600;color:#1B3F6E;list-style:none;display:inline-flex;align-items:center;gap:6px">⬆ Importar responsables</summary>
    <form method="POST" action="{{ route('financiero.proyectos.importar-responsables') }}" enctype="multipart/form-data"
          style="margin-top:10px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        @csrf
        <input type="file" name="archivo" accept=".xlsx,.xls" required
               style="font-size:13px;border:1px solid #E5E7EB;border-radius:8px;padding:6px 8px;background:#fff">
        <button type="submit" style="padding:9px 16px;background:#1B3F6E;color:white;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer">Subir y actualizar</button>
    </form>
    <p style="font-size:11.5px;color:#6B7280;margin:8px 0 0">
        Sube el Excel con la relación de responsables. Debe traer una columna de código (<b>Código</b> u <b>OT</b>)
        y una de responsable (<b>Responsable</b>, <b>Supervisor responsable</b>) y/o <b>Comercial</b>.
        Sirve el mismo Excel que descargas aquí con «⬇ Excel» (Código · Obra · Cliente · Responsable · Tipo):
        lo llenas con los responsables y lo vuelves a subir. Las obras que queden como «— Sin asignar —» se guardan sin responsable.
    </p>
</details>
@endif

<x-filtros-panel>
    <form method="GET" action="{{ route($rutaIndex) }}" id="form-filtros"
          style="display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap">
        <button type="submit" class="btn-filtrar" style="order:-1">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
            Filtrar
        </button>
        <div class="filtro-field" style="flex:1 1 120px">
            <label class="filtro-label">Mes</label>
            <select name="mes" class="filtro-select">
                @for($i = 1; $i <= 12; $i++)<option value="{{ $i }}" {{ $i == $mes ? 'selected' : '' }}>{{ $meses[$i] }}</option>@endfor
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 90px">
            <label class="filtro-label">Año</label>
            <select name="anio" class="filtro-select">
                @for($y = env('ANIO_INICIO_SISTEMA', 2022); $y <= date('Y'); $y++)<option value="{{ $y }}" {{ $y == $anio ? 'selected' : '' }}>{{ $y }}</option>@endfor
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 150px">
            <label class="filtro-label">Departamento</label>
            <select name="departamento" class="filtro-select">
                <option value="">Todos</option>
                <option value="mantenimiento" {{ $departamento == 'mantenimiento' ? 'selected' : '' }}>Mantenimiento</option>
                <option value="instalaciones" {{ $departamento == 'instalaciones' ? 'selected' : '' }}>Instalaciones</option>
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 130px">
            <label class="filtro-label">Tipo</label>
            <select name="tipo" class="filtro-select">
                @foreach(['todos'=>'Todos','obras'=>'Obras','contrato'=>'Contratos','reparacion'=>'Reparaciones','garantia'=>'Garantías'] as $k => $v)
                    <option value="{{ $k }}" {{ $tipo == $k ? 'selected' : '' }}>{{ $v }}</option>
                @endforeach
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 180px">
            <label class="filtro-label">Responsable</label>
            <select name="responsable" class="filtro-select">
                <option value="">Todos</option>
                @foreach($responsables as $r)
                    <option value="{{ $r }}" {{ $responsable == $r ? 'selected' : '' }}>{{ $r }}</option>
                @endforeach
            </select>
        </div>
        <div class="filtro-field" style="flex:2 1 220px">
            <label class="filtro-label">Buscar proyecto</label>
            <input type="text" id="buscador" autocomplete="off" placeholder="🔎 Código, obra, cliente o responsable…" class="filtro-input">
        </div>
        <label class="filtro-field" style="flex:1 1 200px;flex-direction:row;align-items:center;gap:8px;cursor:pointer;font-size:12.5px;color:#374151">
            <input type="checkbox" name="ocultar_ceros" value="1" {{ $ocultarCeros ? 'checked' : '' }}
                   onchange="document.getElementById('form-filtros').submit()" style="width:16px;height:16px;cursor:pointer">
            Ocultar proyectos en $0 (sin ingreso ni costo)
        </label>
    </form>
</x-filtros-panel>

{{-- Resumen = TOTALES del conjunto de obras según el filtro (portafolio filtrado). --}}
@if(count($obras) > 0)
<div style="display:flex;gap:10px;flex-wrap:wrap;margin:1rem 0">
    <div style="flex:1 1 110px;background:#fff;border:1px solid #E5E9F0;border-radius:10px;padding:9px 13px">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Obras · {{ $meses[$mes] ?? $mes }} {{ $anio }}</div>
        <div style="font-size:15px;font-weight:800;color:#1B3F6E">{{ count($obras) }}</div>
    </div>
    <div style="flex:1 1 150px;background:#fff;border:1px solid #E5E9F0;border-radius:10px;padding:9px 13px">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Ingreso total <span style="color:#C7CDD6">· acum.</span></div>
        <div style="font-size:15px;font-weight:800;color:#1B3F6E">{{ $fmt($totales['ingreso']) }}</div>
        <div style="font-size:10.5px;color:#9CA3AF;margin-top:1px">Mes: {{ $fmt($totales['ingreso_mes'] ?? 0) }}</div>
    </div>
    <div style="flex:1 1 150px;background:#fff;border:1px solid #E5E9F0;border-radius:10px;padding:9px 13px">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Costo total <span style="color:#C7CDD6">· acum.</span></div>
        <div style="font-size:15px;font-weight:800;color:#374151">{{ $fmt($totales['total_costo']) }}</div>
        <div style="font-size:10.5px;color:#9CA3AF;margin-top:1px">Mes: {{ $fmt($totales['total_costo_mes'] ?? 0) }}</div>
    </div>
    <div style="flex:1 1 180px;background:#fff;border:1px solid #E5E9F0;border-radius:10px;padding:9px 13px">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Margen total <span style="color:#C7CDD6">· acum.</span></div>
        <div style="font-size:15px;font-weight:800;color:{{ $colSigno($totales['mc']) }}">{{ $fmt($totales['mc']) }} <span style="font-size:12px;font-weight:700">({{ $pct($totales['mc_pct']) }})</span></div>
        <div style="font-size:10.5px;color:#9CA3AF;margin-top:1px">Mes: <b style="color:{{ $colSigno($totales['mc_mes'] ?? 0) }}">{{ $fmt($totales['mc_mes'] ?? 0) }}</b> ({{ $pct($totales['mc_pct_mes'] ?? null) }})</div>
    </div>
</div>
@else
<div style="font-size:12.5px;color:#6B7280;margin:1rem 0">{{ $meses[$mes] ?? $mes }} {{ $anio }} · 0 obras</div>
@endif

@if(count($obras) === 0)
<div class="card" style="text-align:center;color:#9CA3AF;padding:2rem">No hay proyectos para este filtro{{ $ocultarCeros ? ' (con ingreso o costo)' : '' }}.</div>
@else
<div id="grid-proyectos" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:14px">
    @foreach($obras as $i => $o)
    @php
        $ing = $o['ingreso'];
        $s = $sem($o['mc_pct'], $o['departamento']);
        $buscable = strtolower($o['codigo'].' '.($o['nombre'] ?? '').' '.($o['cliente'] ?? '').' '.($o['responsable'] ?? ''));
    @endphp
    <div class="proj-card" data-text="{{ $buscable }}" data-ing="{{ $o['ingreso'] }}" data-costo="{{ $o['total_costo'] }}" data-mc="{{ $o['mc'] }}"
         style="background:#fff;border:1px solid #E5E9F0;border-left:5px solid {{ $s[1] }};border-radius:12px;padding:13px 15px;display:flex;flex-direction:column;gap:9px">

        {{-- Encabezado con banda de color: selección + código (badge) + tipo + nombre OT destacado --}}
        <div style="display:flex;align-items:flex-start;gap:10px;margin:-13px -15px 0;padding:11px 15px;
                    background:linear-gradient(100deg,#EAF1FB,#F6F9FD);border-bottom:1px solid #E3E9F2;border-radius:12px 12px 0 0">
            <input type="checkbox" class="sel-proj" value="{{ $o['codigo'] }}" title="Seleccionar"
                   style="width:17px;height:17px;margin-top:3px;cursor:pointer;flex:0 0 auto;accent-color:#1B3F6E">
            <div style="flex:1;min-width:0">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <span style="font-family:ui-monospace,monospace;font-weight:800;color:#fff;background:#1B3F6E;padding:2px 9px;border-radius:7px;font-size:12.5px;letter-spacing:.02em">{{ $o['codigo'] }}</span>
                    <span style="font-size:10px;color:#4B5563;background:#fff;border:1px solid #DDE3EC;border-radius:6px;padding:1px 7px;text-transform:uppercase;letter-spacing:.03em">{{ ucfirst($o['tipo']) }}</span>
                    @php $eb = $estCol[$o['estado_obra']] ?? $estCol['abierta']; @endphp
                    <span style="font-size:10px;font-weight:700;background:{{ $eb[0] }};color:{{ $eb[1] }};border-radius:6px;padding:1px 8px">{{ $estLabel[$o['estado_obra']] ?? 'Abierta' }}</span>
                </div>
                <div style="font-size:13px;font-weight:700;color:#1B3F6E;margin-top:6px;line-height:1.25">{{ \Illuminate\Support\Str::limit($o['nombre'] ?: '—', 52) }}</div>
                @if($o['cliente'])<div style="font-size:11px;color:#6B7280;margin-top:1px">{{ \Illuminate\Support\Str::limit($o['cliente'], 40) }}</div>@endif
            </div>
        </div>

        {{-- Responsable + inicio del proyecto --}}
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
            <div style="font-size:12px;color:{{ $o['responsable'] ? '#1B4C7A' : '#9CA3AF' }};display:flex;align-items:center;gap:6px">
                <span>👤</span><span>{{ $o['responsable'] ?: '— Sin asignar —' }}</span>
            </div>
            @if(!empty($o['inicio']))
            <div style="font-size:11px;color:#9CA3AF;display:flex;align-items:center;gap:5px" title="Primer movimiento registrado del proyecto">
                <span>📅</span><span>Desde {{ $o['inicio'] }}</span>
            </div>
            @endif
        </div>

        {{-- Métricas: ACUMULADO al corte --}}
        <div style="border-top:1px solid #F1F3F7;padding-top:9px">
            <div style="font-size:9.5px;color:#94A3B8;text-transform:uppercase;letter-spacing:.04em;font-weight:700;margin-bottom:5px">Acumulado al corte</div>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <div style="flex:1 1 90px">
                    <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Ingreso</div>
                    <div style="font-size:13.5px;font-weight:700;color:#1B3F6E">{{ $fmt($ing) }}</div>
                </div>
                <div style="flex:1 1 90px">
                    <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Costo</div>
                    <div style="font-size:13.5px;font-weight:700;color:#374151">{{ $fmt($o['total_costo']) }}</div>
                </div>
                <div style="flex:1 1 90px">
                    <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Margen</div>
                    <div style="display:flex;align-items:center;gap:6px">
                        <span style="font-weight:800;padding:2px 9px;border-radius:9px;background:{{ $s[0] }};color:{{ $s[1] }};font-size:12.5px">{{ $pct($o['mc_pct']) }}</span>
                        <span style="font-size:12px;font-weight:600;color:{{ $colSigno($o['mc']) }}">{{ $fmt($o['mc']) }}</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Métricas: SOLO DEL MES (cómo va el mes) --}}
        <div style="background:#F8FAFC;border:1px solid #EEF2F7;border-radius:9px;padding:7px 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span style="font-size:9.5px;color:#64748B;text-transform:uppercase;letter-spacing:.04em;font-weight:800">{{ $meses[$mes] ?? 'Mes' }}</span>
            <span style="font-size:11px;color:#6B7280">Ing. <b style="color:#1B3F6E">{{ $fmt($o['ingreso_mes']) }}</b></span>
            <span style="font-size:11px;color:#6B7280">Costo <b style="color:#374151">{{ $fmt($o['total_costo_mes']) }}</b></span>
            <span style="font-size:11px;color:#6B7280">Margen <b style="color:{{ $colSigno($o['mc_mes']) }}">{{ $fmt($o['mc_mes']) }}</b> ({{ $pct($o['mc_pct_mes']) }})</span>
        </div>

        <div style="font-size:11px;color:#9CA3AF">Ofertado: <b style="color:#6B7280">{{ $pct($o['ofertado']) }}</b></div>
        <button type="button" class="btn-esquema" data-esq="{{ $i }}" onclick="toggleEsq({{ $i }})"
                style="width:100%;display:flex;align-items:center;justify-content:center;gap:7px;background:#EEF2FF;border:1px solid #C7D2FE;color:#4338CA;font-size:12px;font-weight:700;border-radius:9px;padding:9px 10px;cursor:pointer">
            <span style="font-size:14px">📊</span>
            <span id="lbl-esq-{{ $i }}">Ver esquema de costos</span>
            <span id="caret-esq-{{ $i }}">▾</span>
            @if($i === 0)<span class="hint-hand" id="hint-hand">👆</span>@endif
        </button>

        {{-- Esquema de costos (expandible) --}}
        <div id="esq-{{ $i }}" style="display:none;border-top:1px dashed #E5E9F0;padding-top:8px">
            <table style="width:100%;border-collapse:collapse;font-size:11px">
                <tr style="color:#94A3B8;font-size:9.5px;text-transform:uppercase;letter-spacing:.03em">
                    <td style="padding:2px 4px"></td>
                    <td style="padding:2px 4px;text-align:right">{{ $meses[$mes] ?? 'Mes' }}</td>
                    <td style="padding:2px 4px;text-align:right">Acum.</td>
                    <td style="padding:2px 4px;text-align:right">% acum.</td>
                </tr>
                <tr style="color:#9CA3AF">
                    <td style="padding:3px 4px">Ingreso</td>
                    <td style="padding:3px 4px;text-align:right;color:#475569">{{ $fmt($o['ingreso_mes']) }}</td>
                    <td style="padding:3px 4px;text-align:right;font-weight:600;color:#1B3F6E">{{ $fmt($ing) }}</td>
                    <td style="padding:3px 4px;text-align:right">{{ abs($ing) > 0.5 ? '100,0%' : '—' }}</td>
                </tr>
                @foreach($orden as $ck)
                <tr>
                    <td style="padding:3px 4px 3px 12px;color:#374151">{{ $cats[$ck] }}</td>
                    <td style="padding:3px 4px;text-align:right;color:#64748B">{{ $fmt($o['cat_mes'][$ck] ?? 0) }}</td>
                    <td style="padding:3px 4px;text-align:right;color:#374151">{{ $fmt($o['cat'][$ck] ?? 0) }}</td>
                    <td style="padding:3px 4px;text-align:right;color:#9CA3AF">{{ $part($o['cat'][$ck] ?? 0, $ing) }}</td>
                </tr>
                @endforeach
                <tr style="border-top:1px solid #E5E7EB">
                    <td style="padding:3px 4px;font-weight:700;color:#374151">Total costo</td>
                    <td style="padding:3px 4px;text-align:right;font-weight:700;color:#64748B">{{ $fmt($o['total_costo_mes']) }}</td>
                    <td style="padding:3px 4px;text-align:right;font-weight:700">{{ $fmt($o['total_costo']) }}</td>
                    <td style="padding:3px 4px;text-align:right;color:#9CA3AF">{{ $part($o['total_costo'], $ing) }}</td>
                </tr>
                <tr style="border-top:2px solid #BEE3C9;background:#F3F8F4">
                    <td style="padding:4px;font-weight:800;color:#374151">Margen</td>
                    <td style="padding:4px;text-align:right;font-weight:800;color:{{ $colSigno($o['mc_mes']) }}">{{ $fmt($o['mc_mes']) }} <span style="font-weight:700">({{ $pct($o['mc_pct_mes']) }})</span></td>
                    <td style="padding:4px;text-align:right;font-weight:800;color:{{ $colSigno($o['mc']) }}">{{ $fmt($o['mc']) }}</td>
                    <td style="padding:4px;text-align:right;font-weight:800;color:{{ $colSigno($o['mc']) }}">{{ $pct($o['mc_pct']) }}</td>
                </tr>
            </table>
            @if($o['resp_comercial'])<div style="font-size:10.5px;color:#9CA3AF;margin-top:5px">Comercial: {{ $o['resp_comercial'] }}</div>@endif
        </div>
    </div>
    @endforeach
</div>

{{-- Barra de subtotal de seleccionados (aparece al marcar ≥1) --}}
<div id="barra-sel" style="display:none;position:sticky;bottom:12px;margin-top:16px;z-index:20;
     background:#1B3F6E;color:#fff;border-radius:12px;padding:12px 16px;box-shadow:0 6px 20px rgba(0,0,0,.18);
     align-items:center;gap:16px;flex-wrap:wrap">
    <div style="font-weight:700"><span id="sel-count">0</span> seleccionados</div>
    <div style="font-size:12.5px;opacity:.95">Ingreso <b id="sel-ing">$0</b></div>
    <div style="font-size:12.5px;opacity:.95">Costo <b id="sel-costo">$0</b></div>
    <div style="font-size:12.5px;opacity:.95">Margen <b id="sel-mc">$0</b> (<span id="sel-mcpct">—</span>)</div>
    <div style="margin-left:auto;display:flex;gap:8px">
        <a id="btn-excel-sel" href="#" style="padding:8px 14px;background:#15803D;color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;text-decoration:none">⬇ Descargar seleccionados</a>
        <button type="button" onclick="limpiarSel()" style="padding:8px 14px;background:rgba(255,255,255,.15);color:#fff;border:none;border-radius:8px;font-size:12.5px;font-weight:600;cursor:pointer">Limpiar</button>
    </div>
</div>
@endif

{{-- Guía rápida (tipo banco): se muestra la primera vez y con el botón «Guía». --}}
<div id="guia-overlay" style="display:none;position:fixed;inset:0;background:rgba(17,24,39,.55);z-index:60;align-items:center;justify-content:center;padding:18px">
    <div class="guia-fade" style="background:#fff;border-radius:16px;max-width:460px;width:100%;padding:24px;box-shadow:0 20px 60px rgba(0,0,0,.3)">
        <div style="font-size:34px;line-height:1;margin-bottom:8px">👋</div>
        <h2 style="font-size:18px;font-weight:800;color:#1B3F6E;margin:0 0 4px">Renovamos «{{ $titulo }}»</h2>
        <p style="font-size:13px;color:#6B7280;margin:0 0 14px">Acá vas a poder consultar, rápido y claro:</p>
        <ul style="list-style:none;padding:0;margin:0 0 16px;display:flex;flex-direction:column;gap:10px">
            <li style="display:flex;gap:10px;font-size:13px;color:#374151"><span style="font-size:16px">📊</span><span>El <b>esquema de costos</b> de cada obra: toca <b>«Ver esquema de costos»</b> en la tarjeta (o <b>«Expandir todos»</b> arriba).</span></li>
            <li style="display:flex;gap:10px;font-size:13px;color:#374151"><span style="font-size:16px">🟢</span><span>El <b>margen</b> con semáforo y el <b>estado</b> de la obra (Abierta / Parcial).</span></li>
            <li style="display:flex;gap:10px;font-size:13px;color:#374151"><span style="font-size:16px">✅</span><span>Marca <b>varios proyectos</b> para ver un subtotal y descargar a Excel solo esos.</span></li>
            <li style="display:flex;gap:10px;font-size:13px;color:#374151"><span style="font-size:16px">🧹</span><span>Usa <b>«Ocultar proyectos en $0»</b> para ver solo los que tienen movimiento.</span></li>
        </ul>
        <div style="display:flex;justify-content:flex-end;gap:8px">
            <button type="button" onclick="cerrarGuia()" style="padding:10px 20px;background:#1B3F6E;color:#fff;border:none;border-radius:9px;font-size:14px;font-weight:700;cursor:pointer">Entendido 👍</button>
        </div>
        <div style="font-size:11px;color:#9CA3AF;text-align:center;margin-top:10px">Puedes volver a abrir esta guía con el botón <b>❔ Guía</b>.</div>
    </div>
</div>

<script>
function setEsq(i, abrir) {
    var det = document.getElementById('esq-' + i);
    var car = document.getElementById('caret-esq-' + i);
    var lbl = document.getElementById('lbl-esq-' + i);
    if (!det) return;
    det.style.display = abrir ? 'block' : 'none';
    if (car) car.textContent = abrir ? '▴' : '▾';
    if (lbl) lbl.textContent = abrir ? 'Ocultar esquema' : 'Ver esquema de costos';
}
function toggleEsq(i) {
    var det = document.getElementById('esq-' + i);
    if (!det) return;
    setEsq(i, det.style.display === 'none');
    apagarPista();   // al primer clic, apaga la manito/pulso de ayuda
}

// Expandir / contraer TODOS los esquemas.
var todosAbiertos = false;
function toggleTodos() {
    todosAbiertos = !todosAbiertos;
    document.querySelectorAll('.btn-esquema').forEach(function (b) {
        setEsq(b.getAttribute('data-esq'), todosAbiertos);
    });
    var btn = document.getElementById('btn-todos-esq');
    if (btn) btn.innerHTML = todosAbiertos ? '⬍ Contraer todos' : '⬍ Expandir todos';
    apagarPista();
}

// Pista de ayuda (manito + pulso en el primer botón) hasta el primer clic.
function apagarPista() {
    var h = document.getElementById('hint-hand'); if (h) h.style.display = 'none';
    document.querySelectorAll('.btn-esquema.hint-on').forEach(function (b) { b.classList.remove('hint-on'); });
    try { localStorage.setItem('margen_pista_esq', '1'); } catch (e) {}
}

// Guía rápida (modal).
function abrirGuia() { var g = document.getElementById('guia-overlay'); if (g) g.style.display = 'flex'; }
function cerrarGuia() {
    var g = document.getElementById('guia-overlay'); if (g) g.style.display = 'none';
    try { localStorage.setItem(GUIA_KEY, '1'); } catch (e) {}
}

var EXCEL_BASE = @json($excelBase);
var GUIA_KEY = @json($guiaKey);

function fmtMoney(n) {
    try { return '$' + Math.round(n).toLocaleString('es-CO'); }
    catch (e) { return '$' + Math.round(n); }
}

function recalcSel() {
    var marcados = Array.prototype.slice.call(document.querySelectorAll('.sel-proj:checked'));
    var barra = document.getElementById('barra-sel');
    if (!barra) return;
    if (marcados.length === 0) { barra.style.display = 'none'; return; }

    var ing = 0, costo = 0, mc = 0, codigos = [];
    marcados.forEach(function (ch) {
        var card = ch.closest('.proj-card');
        ing   += parseFloat(card.getAttribute('data-ing')) || 0;
        costo += parseFloat(card.getAttribute('data-costo')) || 0;
        mc    += parseFloat(card.getAttribute('data-mc')) || 0;
        codigos.push(ch.value);
    });
    document.getElementById('sel-count').textContent = marcados.length;
    document.getElementById('sel-ing').textContent   = fmtMoney(ing);
    document.getElementById('sel-costo').textContent = fmtMoney(costo);
    document.getElementById('sel-mc').textContent    = fmtMoney(mc);
    document.getElementById('sel-mcpct').textContent = Math.abs(ing) > 0.5 ? (mc / ing * 100).toFixed(1).replace('.', ',') + '%' : '—';

    // URL de Excel con solo los seleccionados.
    var sep = EXCEL_BASE.indexOf('?') === -1 ? '?' : '&';
    var qs = codigos.map(function (c) { return 'codigos[]=' + encodeURIComponent(c); }).join('&');
    document.getElementById('btn-excel-sel').setAttribute('href', EXCEL_BASE + sep + qs);

    barra.style.display = 'flex';
}

function limpiarSel() {
    document.querySelectorAll('.sel-proj:checked').forEach(function (ch) { ch.checked = false; });
    recalcSel();
}

document.querySelectorAll('.sel-proj').forEach(function (ch) {
    ch.addEventListener('change', recalcSel);
});

// Buscador en vivo sobre las tarjetas.
(function () {
    var inp = document.getElementById('buscador');
    if (!inp) return;
    inp.addEventListener('input', function () {
        var term = this.value.trim().toLowerCase();
        document.querySelectorAll('#grid-proyectos .proj-card').forEach(function (card) {
            var show = term === '' || (card.getAttribute('data-text') || '').indexOf(term) !== -1;
            card.style.display = show ? '' : 'none';
        });
    });
})();

// Primera visita: muestra la guía y resalta el primer botón «Ver esquema» con la manito.
(function () {
    var vistoGuia, vistoPista;
    try { vistoGuia = localStorage.getItem(GUIA_KEY); vistoPista = localStorage.getItem('margen_pista_esq'); } catch (e) {}
    if (!vistoGuia) abrirGuia();
    if (!vistoPista) {
        var primer = document.querySelector('.btn-esquema');
        if (primer) primer.classList.add('hint-on');
    } else {
        var h = document.getElementById('hint-hand'); if (h) h.style.display = 'none';
    }
})();
</script>
@endsection

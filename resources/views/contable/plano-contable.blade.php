@extends('layouts.app')

@section('title', 'Plano contable')

@section('content')
@php
    $nombresMes = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
    $mesNombre  = mb_strtoupper($nombresMes[$mes - 1] ?? '');
    $fmt = fn($n) => '$'.number_format($n, 0, ',', '.');
@endphp

<x-page-banner title="Plano contable — Versiones enviadas" icon="📄">
    Revisa las versiones de costos enviadas a contabilidad por período y genera el plano para SIESA.
</x-page-banner>

<x-filtros-panel>
    <form method="GET" action="{{ route('contable.plano-contable') }}" style="display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap">
        <div class="filtro-field" style="flex:1 1 150px">
            <label class="filtro-label">Mes</label>
            <select name="mes" class="filtro-select">
                @foreach($nombresMes as $i => $m)
                    <option value="{{ $i+1 }}" {{ ($i+1) == $mes ? 'selected' : '' }}>{{ $m }}</option>
                @endforeach
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 120px">
            <label class="filtro-label">Año</label>
            <select name="anio" class="filtro-select">
                @for($y = env('ANIO_INICIO_SISTEMA', 2022); $y <= date('Y'); $y++)
                    <option value="{{ $y }}" {{ $y == $anio ? 'selected' : '' }}>{{ $y }}</option>
                @endfor
            </select>
        </div>
        <button type="submit" class="btn-filtrar">Filtrar</button>
    </form>
</x-filtros-panel>

@if(session('success'))
<div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:8px;padding:10px 14px;font-size:13px;color:#15803D;margin-bottom:1rem">{{ session('success') }}</div>
@endif
@if(session('error'))
<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:10px 14px;font-size:13px;color:#DC2626;margin-bottom:1rem">{{ session('error') }}</div>
@endif
@if($errors->any())
<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:10px 14px;font-size:13px;color:#DC2626;margin-bottom:1rem">{{ $errors->first() }}</div>
@endif

@if($data->count() == 0)
<div class="card" style="text-align:center;color:#9CA3AF;padding:2rem">No hay versiones enviadas para este período.</div>
@endif

@foreach($data as $v)
@php
    $depInfo = [
        'mantenimiento' => ['MT', 'Mantenimiento', '#EFF6FF', '#1B3F6E', '30020105'],
        'instalaciones' => ['IN', 'Instalaciones', '#F0FDF4', '#15803D', '30010103'],
    ];
    $di = $depInfo[$v['departamento'] ?? ''] ?? ['', '', '#F3F4F6', '#6B7280', '?'];
    $obsSugerida = 'CIERRE DE COSTOS OBRAS ' . mb_strtoupper($v['departamento'] ?? '') . ' MES DE ' . $mesNombre . ' ' . $anio;
@endphp
<div class="card" style="padding:0;overflow:hidden;margin-bottom:10px">
    <div onclick="toggleV('{{ $v['id'] }}')" style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;cursor:pointer;flex-wrap:wrap">
        <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                @if($di[1])
                    <span style="font-size:11px;font-weight:700;background:{{ $di[2] }};color:{{ $di[3] }};padding:3px 10px;border-radius:8px">{{ mb_strtoupper($di[1]) }}</span>
                @endif
                <span style="font-weight:600;color:#1B3F6E">Versión {{ $di[0] ? $di[0].'-' : '' }}v{{ $v['version'] }}</span>
                @if($v['habilitada'])
                    <span style="font-size:11px;background:#FEF9C3;color:#854D0E;padding:2px 8px;border-radius:8px">Habilitada para edición</span>
                @else
                    <span style="font-size:11px;background:#EFF6FF;color:#1B3F6E;padding:2px 8px;border-radius:8px">Enviado · bloqueado</span>
                @endif
            </div>
            <div style="font-size:11px;color:#9CA3AF;margin-top:3px">Enviado {{ $v['enviado_at']?->format('d/m/Y H:i') }} · por {{ $v['enviado_por'] }}</div>
        </div>
        <div style="text-align:right">
            <div style="font-size:13px;font-weight:700;color:#1B3F6E">{{ $fmt($v['total_14_61']) }}</div>
            <div style="font-size:10.5px;color:#6B7280">
                Costos {{ $fmt($v['total']) }}@if(($v['mo_total'] ?? 0) > 0) · Mano de obra {{ $fmt($v['mo_total']) }}@endif
            </div>
            @if(($v['provision'] ?? 0) > 0)
            <div style="font-size:10.5px;color:#9CA3AF">Inventario+Otros costos {{ $fmt($v['aplicado']) }} · Provisión {{ $fmt($v['provision']) }}</div>
            @endif
            <div style="font-size:11px;color:#6B7280">{{ $v['obras'] }} obra(s) cerrada(s) · cruce 14→61 completo</div>
        </div>
    </div>

    <div id="v-{{ $v['id'] }}" style="display:none;border-top:1px solid #F3F4F6;padding:12px 16px">

        {{-- ══════ GENERAR EL PLANO PARA SIESA ══════ --}}
        @if($v['lineas']->count() > 0)
        <div style="background:#F9FAFB;border:1px solid #E5E7EB;border-radius:8px;padding:12px 14px;margin-bottom:12px">
            <div style="font-size:12px;font-weight:600;color:#1B3F6E;margin-bottom:8px">Generar plano para SIESA</div>

            <form method="GET" action="{{ route('contable.plano-contable.descargar', $v['id']) }}"
                  style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">

                <div style="flex:0 0 150px">
                    <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">N.° de documento *</label>
                    <input type="number" name="documento" min="1" required placeholder="Ej: 385"
                        style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                </div>

                <div style="flex:1;min-width:260px">
                    <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">Observación del documento</label>
                    <input type="text" name="observacion" maxlength="255"
                        placeholder="{{ $obsSugerida }}"
                        style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:12.5px">
                </div>

                <button type="submit"
                    style="padding:8px 18px;background:#16A34A;color:white;border:none;border-radius:8px;font-size:13px;cursor:pointer;height:36px">
                    ⬇ Descargar plano
                </button>
            </form>

            <div style="font-size:11px;color:#9CA3AF;margin-top:8px;line-height:1.5">
                Tipo de documento <b>CCC</b> · Centro de costos <b>{{ $di[4] }}</b> ({{ $di[1] ?: '?' }}) ·
                Fecha: último día de {{ ucfirst(mb_strtolower($mesNombre)) }} {{ $anio }}.<br>
                El <b>tercero de cada línea es el proveedor real</b>, resuelto en FIFO contra las compras de la cuenta 14.
                Los costos de mano de obra y prestaciones no tienen proveedor: esos quedan a nombre de Secar.
                Si la observación se deja vacía, se usa la sugerida.
            </div>
        </div>

        {{-- ══════ APLICAR EN EL SISTEMA (cuenta 14) ══════ --}}
        <div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:8px;padding:12px 14px;margin-bottom:12px">
            <div style="font-size:12px;font-weight:600;color:#15803D;margin-bottom:8px">Aplicar en el sistema (cuenta 14)</div>
            <form method="POST" action="{{ route('contable.plano-contable.aplicar', $v['id']) }}"
                  onsubmit="return confirm('¿Aplicar esta distribución en el sistema? Se crearán los movimientos de cuenta 14 (origen distribucion_plano) en el período destino; el pendiente bajará de inmediato en Operaciones. Podrás deshacerlo desde «Planos aplicados».');"
                  style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                @csrf
                <div style="flex:0 0 140px">
                    <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">N.° de documento *</label>
                    <input type="number" name="documento" min="1" required placeholder="Ej: 385"
                        style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                </div>
                <div style="flex:0 0 150px">
                    <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">Período destino (mes)</label>
                    <select name="destino_mes" style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                        @foreach($nombresMes as $i => $m)
                        <option value="{{ $i+1 }}" {{ ($i+1) == $mes ? 'selected' : '' }}>{{ $m }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="flex:0 0 100px">
                    <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">Año</label>
                    <input type="number" name="destino_anio" min="2000" value="{{ $anio }}"
                        style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                </div>
                <button type="submit"
                    style="padding:8px 18px;background:#15803D;color:white;border:none;border-radius:8px;font-size:13px;cursor:pointer;height:36px">
                    ✓ Aplicar en el sistema
                </button>
            </form>
            <div style="font-size:11px;color:#6B7280;margin-top:8px;line-height:1.5">
                Crea sólo los movimientos que afectan la <b>cuenta 14</b> (origen <code>distribucion_plano</code>), para que el saldo
                cuadre con el ERP sin recargar BIABLE. Idempotente: re-aplicar reemplaza los movimientos de esta versión.
            </div>
        </div>
        @endif

        {{-- ══════ PLANO DE MANO DE OBRA (asiento 14→61 aparte del de costos) ══════ --}}
        @if(($v['mo_total'] ?? 0) > 0)
        <div style="background:#FAF5FF;border:1px solid #E9D5FF;border-radius:8px;padding:12px 14px;margin-bottom:12px">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px">
                <div style="font-size:12px;font-weight:600;color:#6D28D9">Plano de mano de obra (14→61)</div>
                <div style="font-size:12px;font-weight:700;color:#6D28D9">{{ $fmt($v['mo_total']) }}</div>
            </div>
            <div style="font-size:11px;color:#6B7280;margin-bottom:10px;line-height:1.5">
                La mano de obra es un <b>asiento aparte</b> del plano de costos. Descárgalo y aplícalo para que el
                cruce 14→61 llegue completo al ERP. Juntos suman el total: Costos {{ $fmt($v['total']) }} + MO
                {{ $fmt($v['mo_total']) }} = <b>{{ $fmt($v['total_14_61']) }}</b>.
            </div>

            <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                {{-- Descargar plano de MO --}}
                <form method="GET" action="{{ route('contable.plano-mano-obra.descargar') }}"
                      style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                    <input type="hidden" name="departamento" value="{{ $v['departamento'] }}">
                    <input type="hidden" name="mes" value="{{ $mes }}">
                    <input type="hidden" name="anio" value="{{ $anio }}">
                    <div style="flex:0 0 140px">
                        <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">N.° de documento *</label>
                        <input type="number" name="documento" min="1" required placeholder="Ej: 386"
                            style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                    </div>
                    <button type="submit"
                        style="padding:8px 18px;background:#7C3AED;color:white;border:none;border-radius:8px;font-size:13px;cursor:pointer;height:36px">
                        ⬇ Descargar plano de MO
                    </button>
                </form>

                {{-- Aplicar plano de MO en el sistema --}}
                <form method="POST" action="{{ route('contable.plano-mano-obra.aplicar') }}"
                      onsubmit="return confirm('¿Aplicar la mano de obra en el sistema? Se crea la partida doble 14→61 de MO del departamento (origen distribucion_plano). Es idempotente por UN y período: re-aplicar reemplaza sus movimientos. Podrás deshacerlo desde «Planos aplicados».');"
                      style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                    @csrf
                    <input type="hidden" name="departamento" value="{{ $v['departamento'] }}">
                    <input type="hidden" name="mes" value="{{ $mes }}">
                    <input type="hidden" name="anio" value="{{ $anio }}">
                    <div style="flex:0 0 150px">
                        <label style="font-size:11px;color:#6B7280;display:block;margin-bottom:4px">N.° de documento</label>
                        <input type="number" name="documento" min="1" placeholder="Opcional"
                            style="width:100%;padding:7px 10px;border:1px solid #E5E7EB;border-radius:8px;font-size:13px">
                    </div>
                    <button type="submit"
                        style="padding:8px 18px;background:#6D28D9;color:white;border:none;border-radius:8px;font-size:13px;cursor:pointer;height:36px">
                        ✓ Aplicar MO en el sistema
                    </button>
                </form>
            </div>
        </div>
        @endif

        <div style="display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;margin-bottom:12px">
            <form method="POST" action="{{ route('contable.plano-contable.habilitar', $v['id']) }}">
                @csrf
                <button type="submit" style="padding:8px 16px;border:1px solid #1B3F6E;border-radius:8px;font-size:13px;cursor:pointer;background:white;color:#1B3F6E">
                    {{ $v['habilitada'] ? 'Bloquear edición' : 'Habilitar edición a operaciones' }}
                </button>
            </form>
        </div>

        @if($v['lineas']->count() == 0)
            <div style="text-align:center;color:#9CA3AF;padding:1rem">Esta versión no tiene obras cerradas con costos aplicados.</div>
        @else
        <table style="width:100%;border-collapse:collapse;font-size:12px">
            <thead>
                <tr style="background:#1B3F6E;color:white">
                    <th style="padding:8px 10px;text-align:left">Proyecto</th>
                    <th style="padding:8px 10px;text-align:left">Cuenta 14</th>
                    <th style="padding:8px 10px;text-align:left">Cuenta 61</th>
                    <th style="padding:8px 10px;text-align:left">Concepto</th>
                    <th style="padding:8px 10px;text-align:right">Monto</th>
                </tr>
            </thead>
            <tbody>
                @foreach($v['lineas'] as $l)
                <tr style="border-bottom:1px solid #E5E7EB">
                    <td style="padding:6px 10px;font-weight:500;color:#1B3F6E">{{ $l->codigo_proyecto }}</td>
                    <td style="padding:6px 10px;font-family:monospace;color:#854D0E">{{ $l->cuenta_14 }}</td>
                    <td style="padding:6px 10px;font-family:monospace;color:{{ $l->cuenta_61 === 'SIN HOMOLOGAR' ? '#DC2626' : '#15803D' }}">{{ $l->cuenta_61 }}</td>
                    <td style="padding:6px 10px;color:#6B7280">{{ Str::limit($l->nombre, 40) }}{{ $l->es_provision ? ' (provisión)' : '' }}</td>
                    <td style="padding:6px 10px;text-align:right;font-weight:600">{{ $fmt($l->monto_aplicar) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endforeach

<script>
function toggleV(id){ const e=document.getElementById('v-'+id); if(e) e.style.display = e.style.display==='none'?'block':'none'; }
</script>
@endsection
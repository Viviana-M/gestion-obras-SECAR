@extends('layouts.app')

@section('title', 'Tablero gerencial')

@section('content')

<x-page-banner title="Tablero gerencial" icon="📈" badge="Mismo período ambos años">
    Comparativo Ene–{{ $nombreMesCorte }} · <b>{{ $anio1 }}</b> vs <b>{{ $anio2 }}</b>.
    <x-slot:actions>
        {{-- Comparador en tarjeta blanca: se lee claro sobre el banner y queda en una sola fila. --}}
        <form method="GET" action="{{ route('dashboard') }}"
              style="display:flex;align-items:center;gap:8px;background:#fff;border-radius:11px;padding:7px 9px;box-shadow:0 4px 14px rgba(0,0,0,.18)">
            <span style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.04em;font-weight:700;margin:0 2px">Años</span>
            <select name="anio1" style="padding:7px 10px;border:1px solid #D7DEE8;border-radius:9px;font-size:13px;background:#fff;color:#1B3F6E;font-weight:600;cursor:pointer">
                @foreach($aniosDisponibles as $a)
                    <option value="{{ $a }}" {{ $a == $anio1 ? 'selected' : '' }}>{{ $a }}</option>
                @endforeach
            </select>
            <span style="color:#9CA3AF;font-size:11px;font-weight:700">VS</span>
            <select name="anio2" style="padding:7px 10px;border:1px solid #D7DEE8;border-radius:9px;font-size:13px;background:#fff;color:#1B3F6E;font-weight:600;cursor:pointer">
                @foreach($aniosDisponibles as $a)
                    <option value="{{ $a }}" {{ $a == $anio2 ? 'selected' : '' }}>{{ $a }}</option>
                @endforeach
            </select>
            <button type="submit" style="padding:8px 16px;background:#1B3F6E;color:#fff;border:none;border-radius:9px;font-size:13px;cursor:pointer;font-weight:700">
                Comparar
            </button>
        </form>
    </x-slot:actions>
</x-page-banner>

{{-- KPI CARDS --}}
@php
    // Color tipo semáforo según si el cambio vs el año anterior es bueno (verde) o malo (rojo).
    $sem = fn($ok) => $ok ? ['#16A34A', '#F0FDF4'] : ['#DC2626', '#FEF2F2'];   // [color, fondo]
    $okIng = $totalIngreso2   >= $totalIngreso1;    // más ingreso = mejor
    $okCos = $totalCosto2      <= $totalCosto1;      // menos costo = mejor
    $okApl = $totalPorAplicar2 <= $totalPorAplicar1; // menos inventario en tránsito = mejor
    $okMar = $margen2          >= $margen1;          // más margen = mejor
    [$cIng, $bgIng] = $sem($okIng);
    [$cCos, $bgCos] = $sem($okCos);
    [$cApl, $bgApl] = $sem($okApl);
    [$cMar, $bgMar] = $sem($okMar);
@endphp
<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:1rem">

    <div style="background:{{ $bgIng }};border-radius:10px;padding:14px 16px;border:1px solid #E5E7EB;border-left:4px solid {{ $cIng }}">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Ingresos {{ $anio2 }}</div>
        <div style="font-size:19px;font-weight:700;color:{{ $cIng }}">${{ number_format($totalIngreso2/1000000, 1) }}M</div>
        <div style="font-size:11px;margin-top:4px;color:{{ $totalIngreso2 >= $totalIngreso1 ? '#16A34A' : '#DC2626' }}">
            {{ $totalIngreso2 >= $totalIngreso1 ? '▲' : '▼' }}
            {{ $totalIngreso1 > 0 ? number_format(abs(($totalIngreso2 - $totalIngreso1) / $totalIngreso1 * 100), 1) . '%' : '—' }}
            <span style="color:#9CA3AF">vs {{ $anio1 }} (${{ number_format($totalIngreso1/1000000, 1) }}M)</span>
        </div>
    </div>

    <div style="background:{{ $bgCos }};border-radius:10px;padding:14px 16px;border:1px solid #E5E7EB;border-left:4px solid {{ $cCos }}">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Costo reconocido {{ $anio2 }}</div>
        <div style="font-size:19px;font-weight:700;color:{{ $cCos }}">${{ number_format($totalCosto2/1000000, 1) }}M</div>
        <div style="font-size:11px;margin-top:4px;color:{{ $totalCosto2 <= $totalCosto1 ? '#16A34A' : '#DC2626' }}">
            {{ $totalCosto2 <= $totalCosto1 ? '▼' : '▲' }}
            {{ $totalCosto1 > 0 ? number_format(abs(($totalCosto2 - $totalCosto1) / $totalCosto1 * 100), 1) . '%' : '—' }}
            <span style="color:#9CA3AF">vs {{ $anio1 }} (${{ number_format($totalCosto1/1000000, 1) }}M)</span>
        </div>
    </div>

    <div style="background:{{ $bgApl }};border-radius:10px;padding:14px 16px;border:1px solid #E5E7EB;border-left:4px solid {{ $cApl }}">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Inventario en tránsito {{ $anio2 }}</div>
        <div style="font-size:19px;font-weight:700;color:{{ $cApl }}">${{ number_format($totalPorAplicar2/1000000, 1) }}M</div>
        <div style="font-size:11px;margin-top:4px;color:{{ $totalPorAplicar2 <= $totalPorAplicar1 ? '#16A34A' : '#DC2626' }}">
            {{ $totalPorAplicar2 <= $totalPorAplicar1 ? '▼' : '▲' }}
            {{ $totalPorAplicar1 > 0 ? number_format(abs(($totalPorAplicar2 - $totalPorAplicar1) / $totalPorAplicar1 * 100), 1) . '%' : '—' }}
            <span style="color:#9CA3AF">vs {{ $anio1 }} (${{ number_format($totalPorAplicar1/1000000, 1) }}M)</span>
        </div>
    </div>

    <div style="background:{{ $bgMar }};border-radius:10px;padding:14px 16px;border:1px solid #E5E7EB;border-left:4px solid {{ $cMar }}">
        <div style="font-size:10px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Margen tras aplicar inventario {{ $anio2 }}</div>
        <div style="font-size:19px;font-weight:700;color:{{ $cMar }}">{{ $margen2 }}%</div>
        <div style="font-size:9.5px;color:#9CA3AF;margin-top:1px">Descuenta ingreso − costo reconocido − inventario en tránsito</div>
        <div style="font-size:11px;margin-top:4px;color:{{ $margen2 >= $margen1 ? '#16A34A' : '#DC2626' }}">
            {{ $margen2 >= $margen1 ? '▲' : '▼' }}
            {{ number_format(abs($margen2 - $margen1), 1) }}pp
            <span style="color:#9CA3AF">vs {{ $anio1 }} ({{ $margen1 }}%)</span>
        </div>
    </div>
</div>

{{-- GRÁFICO PRINCIPAL APILADO --}}
<div style="background:white;border-radius:10px;padding:16px;border:1px solid #E5E7EB;margin-bottom:1rem">
    <div style="margin-bottom:12px">
        <div style="font-size:14px;font-weight:600;color:#1B3F6E">Composición financiera mensual — barras apiladas</div>
        <div style="font-size:11px;color:#9CA3AF">Haz clic en un mes para ver su detalle · puntos verdes = margen positivo, rojos = negativo</div>
    </div>
    <canvas id="grafico-principal" height="80"></canvas>
</div>

{{-- GRÁFICOS INFERIORES --}}
<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">

    {{-- Costos por aplicar --}}
    <div style="background:white;border-radius:10px;padding:16px;border:1px solid #E5E7EB">
        <div style="font-size:13px;font-weight:600;color:#1B3F6E;margin-bottom:2px">Inventario en tránsito</div>
        <div style="font-size:10px;color:#9CA3AF;margin-bottom:8px">Evolución mensual (costos por aplicar · 1420)</div>
        <div style="display:flex;gap:6px;margin-bottom:10px">
            <button onclick="toggleSerie('aplChart', 0)" id="btn-apl-0"
                style="padding:3px 10px;font-size:10px;border-radius:6px;border:2px solid #FCD34D;background:#FEF9C3;color:#92400E;cursor:pointer">
                {{ $anio1 }}
            </button>
            <button onclick="toggleSerie('aplChart', 1)" id="btn-apl-1"
                style="padding:3px 10px;font-size:10px;border-radius:6px;border:2px solid #D97706;background:#D97706;color:white;cursor:pointer">
                {{ $anio2 }}
            </button>
        </div>
        <canvas id="grafico-por-aplicar" height="150"></canvas>
    </div>

    {{-- Margen --}}
    <div style="background:white;border-radius:10px;padding:16px;border:1px solid #E5E7EB">
        <div style="font-size:13px;font-weight:600;color:#1B3F6E;margin-bottom:2px">% Margen mensual</div>
        <div style="font-size:10px;color:#9CA3AF;margin-bottom:8px">Mes a mes independiente · verde positivo, rojo negativo</div>
        <div style="display:flex;gap:6px;margin-bottom:10px">
            <button onclick="toggleSerie('marChart', 0)" id="btn-mar-0"
                style="padding:3px 10px;font-size:10px;border-radius:6px;border:2px solid #94A3B8;background:#F1F5F9;color:#475569;cursor:pointer">
                {{ $anio1 }}
            </button>
            <button onclick="toggleSerie('marChart', 1)" id="btn-mar-1"
                style="padding:3px 10px;font-size:10px;border-radius:6px;border:2px solid #1B3F6E;background:#1B3F6E;color:white;cursor:pointer">
                {{ $anio2 }}
            </button>
        </div>
        <canvas id="grafico-margen" height="150"></canvas>
    </div>
</div>

{{-- MODAL DETALLE DEL MES --}}
<div id="modal-grafico" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:1000;align-items:center;justify-content:center;padding:24px" onclick="cerrarGrafico(event)">
    <div style="background:white;border-radius:12px;padding:20px;width:min(560px,95vw);max-height:90vh;overflow:auto" onclick="event.stopPropagation()">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
            <div id="mes-titulo" style="font-size:15px;font-weight:600;color:#1B3F6E">Detalle del mes</div>
            <button onclick="cerrarGrafico()" style="border:none;background:#F3F4F6;width:32px;height:32px;border-radius:8px;cursor:pointer;font-size:16px;color:#6B7280">✕</button>
        </div>
        <div id="mes-contenido"></div>
    </div>
</div>

{{-- PANEL DE PROYECTOS EN RIESGO --}}
<div style="background:white;border-radius:10px;padding:16px;border:1px solid #E5E7EB;margin-top:1rem">
    <div style="margin-bottom:12px">
        <div style="font-size:14px;font-weight:600;color:#1B3F6E">Proyectos en riesgo · {{ $anio2 }}</div>
        <div style="font-size:11px;color:#9CA3AF">Margen acumulado al corte (igual que Margen por proyecto) · tocá un proyecto para abrirlo (abiertas en Margen, cerradas en Proyectos cerrados)</div>
    </div>

    @php
        // Cada proyecto enlaza a la ruta donde SÍ aparece: cerrada → Proyectos cerrados, abierta → Margen.
        $rutaProy = fn($p) => route($p['cerrada'] ? 'financiero.proyectos.cerrados' : 'financiero.proyectos', ['q' => $p['codigo']]);
        $maxCosto = max(1, (float) ($sinIngreso->max('costo_total') ?? 0));
        $maxNeg   = max(1, (float) ($margenNegativo->map(fn($p) => abs($p['utilidad'] ?? 0))->max() ?? 0));
    @endphp
    <style>
        .riesgo-card{transition:transform .08s ease, box-shadow .08s ease}
        .riesgo-card:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(0,0,0,.09)}
    </style>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">

        {{-- Con costo sin ingreso --}}
        <div style="border:1px solid #FDE68A;border-radius:10px;overflow:hidden">
            <div style="background:#FEF9C3;padding:10px 14px;border-bottom:1px solid #FDE68A">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <span style="font-size:12px;font-weight:600;color:#854D0E">Sin ingreso · costo reconocido + inventario en tránsito</span>
                    <span style="font-size:11px;color:#854D0E">{{ $sinIngresoCount }} obras</span>
                </div>
                <div style="font-size:11px;color:#9CA3AF;margin-top:2px">
                    Pendiente de facturar: <strong style="color:#B45309">${{ number_format($sinIngresoTotal, 0, ',', '.') }}</strong>
                    (costo reconocido + inventario en tránsito) · pueden tener ingreso en otros meses
                </div>
            </div>
            <div style="max-height:320px;overflow:auto;padding:10px 12px;display:flex;flex-direction:column;gap:8px">
                @forelse($sinIngreso as $p)
                @php $sev = min(100, round(($p['costo_total'] / $maxCosto) * 100)); @endphp
                <a href="{{ $rutaProy($p) }}" class="riesgo-card" title="{{ $p['cerrada'] ? 'Abrir en Proyectos cerrados' : 'Abrir en Margen por proyecto' }}"
                   style="display:block;text-decoration:none;background:#fff;border:1px solid #FDE68A;border-radius:10px;padding:9px 11px">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
                        <div style="min-width:0">
                            <span style="font-family:ui-monospace,monospace;font-weight:800;color:#fff;background:#1B3F6E;padding:1px 7px;border-radius:6px;font-size:11px">{{ $p['codigo'] }}</span>
                            @if($p['cerrada'])<span style="font-size:9px;font-weight:700;color:#6B7280;background:#F3F4F6;border:1px solid #E5E7EB;border-radius:5px;padding:0 5px;margin-left:4px">CERRADA</span>@endif
                            <div style="font-size:12px;font-weight:600;color:#374151;margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($p['nombre'], 30) }}</div>
                            @if(!empty($p['cliente']))<div style="font-size:10.5px;color:#9CA3AF;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($p['cliente'], 30) }}</div>@endif
                        </div>
                        <div style="text-align:right;white-space:nowrap;flex:0 0 auto">
                            <div style="font-size:9.5px;color:#9CA3AF;text-transform:uppercase;letter-spacing:.03em">Pend. de facturar</div>
                            <div style="font-size:14px;font-weight:800;color:#B45309">${{ number_format($p['costo_total'], 0, ',', '.') }}</div>
                        </div>
                    </div>
                    <div style="margin-top:7px;height:5px;background:#FEF3C7;border-radius:3px;overflow:hidden"><div style="height:100%;width:{{ $sev }}%;background:#F59E0B"></div></div>
                    <div style="font-size:10px;color:#9CA3AF;margin-top:5px;display:flex;gap:10px;flex-wrap:wrap">
                        <span>Reconocido (cta 6): <b style="color:#6B7280">${{ number_format($p['reconocido'], 0, ',', '.') }}</b></span>
                        <span>Inventario en tránsito (1420): <b style="color:#6B7280">${{ number_format($p['por_reconocer'], 0, ',', '.') }}</b></span>
                    </div>
                </a>
                @empty
                <div style="padding:1.5rem;text-align:center;color:#9CA3AF;font-size:12px">Sin obras en esta condición 🎉</div>
                @endforelse
            </div>
            @if($sinIngresoCount > 8)
            <div style="padding:6px 14px;font-size:10px;color:#9CA3AF;text-align:center;background:#FFFBEB">
                Mostrando las 8 de mayor monto · ver todas en Margen por proyecto
            </div>
            @endif
        </div>

        {{-- Margen negativo --}}
        <div style="border:1px solid #FECACA;border-radius:10px;overflow:hidden">
            <div style="background:#FEF2F2;padding:10px 14px;border-bottom:1px solid #FECACA">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <span style="font-size:12px;font-weight:600;color:#DC2626">Margen negativo</span>
                    <span style="font-size:11px;color:#DC2626">{{ $margenNegCount }} obras</span>
                </div>
                <div style="font-size:11px;color:#9CA3AF;margin-top:2px">
                    Facturaron pero están perdiendo
                </div>
            </div>
            <div style="max-height:320px;overflow:auto;padding:10px 12px;display:flex;flex-direction:column;gap:8px">
                @forelse($margenNegativo as $p)
                @php $sev = min(100, round((abs($p['utilidad'] ?? 0) / $maxNeg) * 100)); @endphp
                <a href="{{ $rutaProy($p) }}" class="riesgo-card" title="{{ $p['cerrada'] ? 'Abrir en Proyectos cerrados' : 'Abrir en Margen por proyecto' }}"
                   style="display:block;text-decoration:none;background:#fff;border:1px solid #FECACA;border-radius:10px;padding:9px 11px">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
                        <div style="min-width:0">
                            <span style="font-family:ui-monospace,monospace;font-weight:800;color:#fff;background:#1B3F6E;padding:1px 7px;border-radius:6px;font-size:11px">{{ $p['codigo'] }}</span>
                            @if($p['cerrada'])<span style="font-size:9px;font-weight:700;color:#6B7280;background:#F3F4F6;border:1px solid #E5E7EB;border-radius:5px;padding:0 5px;margin-left:4px">CERRADA</span>@endif
                            <div style="font-size:12px;font-weight:600;color:#374151;margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($p['nombre'], 30) }}</div>
                            @if(!empty($p['cliente']))<div style="font-size:10.5px;color:#9CA3AF;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($p['cliente'], 30) }}</div>@endif
                        </div>
                        <div style="text-align:right;white-space:nowrap;flex:0 0 auto">
                            <div style="font-size:15px;font-weight:800;color:#DC2626;line-height:1.1">${{ number_format($p['utilidad'], 0, ',', '.') }}</div>
                            <div style="font-size:11px;color:#9CA3AF;font-weight:600">{{ $p['margen'] }}%</div>
                        </div>
                    </div>
                    <div style="margin-top:7px;height:5px;background:#FEE2E2;border-radius:3px;overflow:hidden"><div style="height:100%;width:{{ $sev }}%;background:#EF4444"></div></div>
                </a>
                @empty
                <div style="padding:1.5rem;text-align:center;color:#9CA3AF;font-size:12px">Ninguna obra con margen negativo 🎉</div>
                @endforelse
            </div>
            @if($margenNegCount > 8)
            <div style="padding:6px 14px;font-size:10px;color:#9CA3AF;text-align:center;background:#FEF2F2">
                Mostrando las 8 de mayor pérdida en $ · ver todas en Margen por proyecto
            </div>
            @endif
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<script>
const meses = @json($meses);
// Gráficos usan datos sin corte
const datos1 = @json(array_values($datosGrafico1));
const datos2 = @json(array_values($datosGrafico2));
const anio1  = '{{ $anio1 }}';
const anio2  = '{{ $anio2 }}';

const ing1 = datos1.map(d => d.ingreso);
const ing2 = datos2.map(d => d.ingreso);
const cos1 = datos1.map(d => d.costo);
const cos2 = datos2.map(d => d.costo);
const apl1 = datos1.map(d => d.por_aplicar);
const apl2 = datos2.map(d => d.por_aplicar);

// Margen mes a mes independiente (no acumulado)
const mar1 = ing1.map((v,i) => v > 0 ? +((v - cos1[i] - apl1[i]) / v * 100).toFixed(1) : null);
const mar2 = ing2.map((v,i) => v > 0 ? +((v - cos2[i] - apl2[i]) / v * 100).toFixed(1) : null);

// Color del punto según el signo del margen
const VERDE = '#16A34A', ROJO = '#DC2626', GRIS = '#9CA3AF';
const colorPunto = v => (v === null || v === undefined) ? GRIS : (v >= 0 ? VERDE : ROJO);
const puntos1 = mar1.map(colorPunto);
const puntos2 = mar2.map(colorPunto);

const fmtM   = v => '$' + (v/1000000).toFixed(1) + 'M';
const fmtCOP = v => '$' + Math.round(v).toLocaleString('es-CO');

Chart.defaults.font.family = "'Segoe UI', system-ui, sans-serif";
Chart.defaults.font.size   = 11;
Chart.defaults.color       = '#9CA3AF';

// GRÁFICO PRINCIPAL — APILADO
const mainChart = new Chart(document.getElementById('grafico-principal'), {
    data: {
        labels: meses,
        datasets: [
            { type: 'bar', label: 'Ingreso ' + anio1,      data: ing1, backgroundColor: 'rgba(147,197,253,0.5)', stack: 'a1', borderRadius: 3 },
            { type: 'bar', label: 'Costo recon. ' + anio1,   data: cos1, backgroundColor: 'rgba(252,165,165,0.4)', stack: 'a1', borderRadius: 3 },
            { type: 'bar', label: 'Inv. tránsito ' + anio1,  data: apl1, backgroundColor: 'rgba(253,230,138,0.4)', stack: 'a1', borderRadius: 3 },
            { type: 'bar', label: 'Ingreso ' + anio2,      data: ing2, backgroundColor: 'rgba(27,63,110,0.85)',  stack: 'a2', borderRadius: 3 },
            { type: 'bar', label: 'Costo recon. ' + anio2,   data: cos2, backgroundColor: 'rgba(220,38,38,0.8)',  stack: 'a2', borderRadius: 3 },
            { type: 'bar', label: 'Inv. tránsito ' + anio2,  data: apl2, backgroundColor: 'rgba(217,119,6,0.8)',  stack: 'a2', borderRadius: 3 },
            { type: 'line', label: '% MC ' + anio1, data: mar1, borderColor: '#94A3B8', backgroundColor: 'transparent',
              tension: 0.4, pointRadius: 3, pointBackgroundColor: puntos1, pointBorderColor: puntos1, borderWidth: 2, yAxisID: 'y2', borderDash: [4,3] },
            { type: 'line', label: '% MC ' + anio2, data: mar2, borderColor: '#10B981', backgroundColor: 'transparent',
              tension: 0.4, pointRadius: 5, pointBackgroundColor: puntos2, pointBorderColor: puntos2, borderWidth: 2.5, yAxisID: 'y2' },
        ]
    },
    options: {
        responsive: true,
        interaction: { mode: 'index', intersect: false },
        onClick: (e, elements) => { if (elements.length > 0) abrirMes(elements[0].index); },
        plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, padding: 12, font: { size: 11 } } },
            tooltip: {
                callbacks: {
                    label: ctx => ctx.dataset.yAxisID === 'y2'
                        ? ctx.dataset.label + ': ' + (ctx.raw ?? 'N/A') + '%'
                        : ctx.dataset.label + ': ' + fmtCOP(ctx.raw)
                }
            }
        },
        scales: {
            y:  { stacked: false, ticks: { callback: v => fmtM(v) }, grid: { color: '#F9FAFB' } },
            y2: { position: 'right', ticks: { callback: v => v + '%' }, grid: { drawOnChartArea: false } }
        }
    }
});

// ── Detalle del mes al hacer clic en una barra ──
function filaDato(label, valor, color) {
    return `<div style="display:flex;justify-content:space-between;padding:6px 0;border-top:1px solid #F3F4F6;font-size:13px">
        <span style="color:#6B7280">${label}</span>
        <span style="font-weight:600;color:${color || '#374151'}">${valor}</span>
    </div>`;
}

function tarjetaAnio(anio, ing, cos, apl, colorTitulo) {
    const recon = ing - cos;        // margen RECONOCIDO (operativo del mes, sin restar inventario)
    const util  = ing - cos - apl;  // margen TRAS APLICAR INVENTARIO (descuenta el 1420 del mes)
    const pctR  = ing > 0 ? recon / ing * 100 : null;
    const pct   = ing > 0 ? util  / ing * 100 : null;
    const colR  = pctR === null ? GRIS : (pctR >= 0 ? VERDE : ROJO);
    const colU  = pct  === null ? GRIS : (pct  >= 0 ? VERDE : ROJO);
    const mar = (m, p) => fmtCOP(m) + (p === null ? '' : ' · ' + p.toFixed(1) + '%');
    return `<div style="flex:1;background:#F9FAFB;border-radius:10px;padding:12px 14px">
        <div style="font-size:12px;font-weight:600;color:${colorTitulo};margin-bottom:6px">${anio}</div>
        ${filaDato('Ingreso', fmtCOP(ing), '#1B3F6E')}
        ${filaDato('Costo aplicado', fmtCOP(cos), '#DC2626')}
        ${filaDato('Margen reconocido', mar(recon, pctR), colR)}
        ${filaDato('Inv. tránsito', fmtCOP(apl), '#D97706')}
        ${filaDato('Margen tras aplicar inv.', mar(util, pct), colU)}
    </div>`;
}

function abrirMes(i) {
    document.getElementById('mes-titulo').textContent = 'Detalle de ' + meses[i];
    document.getElementById('mes-contenido').innerHTML =
        `<div style="display:flex;gap:10px">
            ${tarjetaAnio(anio1, ing1[i], cos1[i], apl1[i], '#94A3B8')}
            ${tarjetaAnio(anio2, ing2[i], cos2[i], apl2[i], '#1B3F6E')}
        </div>
        <div style="font-size:10.5px;color:#9CA3AF;margin-top:10px;line-height:1.45">
            <b>Margen reconocido</b> = ingreso − costo aplicado (lo operativo del mes).
            <b>Tras aplicar inv.</b> descuenta además el inventario en tránsito que entró ese mes (saldo 1420
            que aún se está distribuyendo), por eso un mes con mucha carga puede verse negativo aunque lo
            operativo esté bien. El puntito verde/rojo del gráfico usa el margen "tras aplicar inv.".
        </div>`;
    document.getElementById('modal-grafico').style.display = 'flex';
}

function cerrarGrafico(e) {
    if (e && e.target && e.target.id !== 'modal-grafico') return;
    document.getElementById('modal-grafico').style.display = 'none';
}

// COSTOS POR APLICAR
const aplChart = new Chart(document.getElementById('grafico-por-aplicar'), {
    type: 'line',
    data: {
        labels: meses,
        datasets: [
            { label: anio1, data: apl1, borderColor: '#FCD34D', backgroundColor: 'rgba(252,211,77,0.15)', tension: 0.4, fill: true, pointRadius: 3, borderWidth: 2 },
            { label: anio2, data: apl2, borderColor: '#D97706', backgroundColor: 'rgba(217,119,6,0.15)',  tension: 0.4, fill: true, pointRadius: 3, borderWidth: 2 },
        ]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.dataset.label + ': ' + fmtCOP(ctx.raw) } }
        },
        scales: { y: { ticks: { callback: v => fmtM(v) }, grid: { color: '#F9FAFB' } } }
    }
});

// MARGEN MES A MES — puntos verde/rojo según signo
const marChart = new Chart(document.getElementById('grafico-margen'), {
    type: 'line',
    data: {
        labels: meses,
        datasets: [
            { label: anio1, data: mar1, borderColor: '#94A3B8', backgroundColor: 'rgba(148,163,184,0.1)', tension: 0.4, fill: true,
              pointRadius: 4, pointBackgroundColor: puntos1, pointBorderColor: puntos1, borderWidth: 2 },
            { label: anio2, data: mar2, borderColor: '#1B3F6E', backgroundColor: 'rgba(27,63,110,0.1)',   tension: 0.4, fill: true,
              pointRadius: 4, pointBackgroundColor: puntos2, pointBorderColor: puntos2, borderWidth: 2 },
        ]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.dataset.label + ': ' + (ctx.raw ?? 'N/A') + '%' } }
        },
        scales: { y: { ticks: { callback: v => v + '%' }, grid: { color: '#F9FAFB' } } }
    }
});

// Toggle series con botones
const charts   = { aplChart, marChart };
const btnPref  = { aplChart: 'btn-apl-', marChart: 'btn-mar-' };
const actBg    = { aplChart: ['#FEF9C3','#D97706'],   marChart: ['#F1F5F9','#1B3F6E'] };
const actBord  = { aplChart: ['#FCD34D','#D97706'],   marChart: ['#94A3B8','#1B3F6E'] };
const actTxt   = { aplChart: ['#92400E','white'],      marChart: ['#475569','white'] };

function toggleSerie(chartName, idx) {
    const chart = charts[chartName];
    const meta  = chart.getDatasetMeta(idx);
    meta.hidden = !meta.hidden;
    chart.update();

    const btn = document.getElementById(btnPref[chartName] + idx);
    if (meta.hidden) {
        btn.style.background   = 'white';
        btn.style.color        = '#9CA3AF';
        btn.style.borderColor  = '#E5E7EB';
    } else {
        btn.style.background   = actBg[chartName][idx];
        btn.style.color        = actTxt[chartName][idx];
        btn.style.borderColor  = actBord[chartName][idx];
    }
}
</script>
@endsection
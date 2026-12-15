<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Services\RRHH\PartidaPlanillaService;
use App\Services\RRHH\PlanillaLiquidacionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Planilla de liquidación por quincena (finiquitos). Solo nómina: admin RRHH y técnico de planillas. */
class PlanillaLiquidacionController extends Controller
{
    public function __construct(private PlanillaLiquidacionService $svc) {}

    private function periodo(Request $r): array
    {
        $v = $r->validate([
            'anio'     => 'required|integer|min:2020|max:2099',
            'mes'      => 'required|integer|min:1|max:12',
            'quincena' => 'required|integer|in:1,2',
        ]);
        return [(int) $v['anio'], (int) $v['mes'], (int) $v['quincena']];
    }

    /** GET /rrhh/planillas-liquidacion?anio&mes&quincena */
    public function show(Request $request): JsonResponse
    {
        [$a, $m, $q] = $this->periodo($request);
        $pl = $this->svc->sincronizar($a, $m, $q);
        return response()->json(['success' => true, 'data' => [
            'planilla' => $pl,
            'lineas'   => $pl->id ? $this->svc->lineas((int) $pl->id) : [],
        ]]);
    }

    /** POST /rrhh/planillas-liquidacion/aprobar {anio,mes,quincena} — la congela */
    public function aprobar(Request $request): JsonResponse
    {
        [$a, $m, $q] = $this->periodo($request);
        $pl = $this->svc->sincronizar($a, $m, $q);
        if (!$pl->id) return response()->json(['success' => false, 'message' => 'No hay liquidaciones en esta quincena.'], 422);
        if ($pl->estado !== 'borrador') return response()->json(['success' => false, 'message' => 'La planilla ya está aprobada.'], 422);
        $pend = DB::connection('rrhh')->table('planilla_liquidacion_lineas')->where('planilla_liquidacion_id', $pl->id)->where('registrada', false)->count();
        if ($pend) {
            return response()->json(['success' => false, 'message' => "Hay {$pend} liquidación(es) sin revisar por RRHH (montos propuestos). Guárdalas desde la baja antes de aprobar."], 422);
        }
        DB::connection('rrhh')->table('planillas_liquidacion')->where('id', $pl->id)->update([
            'estado' => 'aprobada', 'aprobada_por_id' => Auth::id(), 'aprobada_en' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['success' => true, 'message' => 'Planilla de liquidación aprobada.']);
    }

    /** POST /rrhh/planillas-liquidacion/reabrir {anio,mes,quincena} — solo admin RRHH */
    public function reabrir(Request $request): JsonResponse
    {
        [$a, $m, $q] = $this->periodo($request);
        DB::connection('rrhh')->table('planillas_liquidacion')->where(['anio' => $a, 'mes' => $m, 'quincena' => $q])
            ->update(['estado' => 'borrador', 'aprobada_por_id' => null, 'aprobada_en' => null, 'updated_at' => now()]);
        return response()->json(['success' => true, 'message' => 'Planilla de liquidación en borrador otra vez.']);
    }

    private function planilla(Request $request): object
    {
        [$a, $m, $q] = $this->periodo($request);
        $pl = $this->svc->sincronizar($a, $m, $q);
        abort_if(!$pl->id, 422, 'No hay liquidaciones en esta quincena.');
        return $pl;
    }

    /** GET /rrhh/planillas-liquidacion/partida?anio&mes&quincena */
    public function partida(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->svc->partida($this->planilla($request))]);
    }

    /** GET /rrhh/planillas-liquidacion/partida/csv?anio&mes&quincena */
    public function partidaCsv(Request $request)
    {
        $p = $this->svc->partida($this->planilla($request));
        return response(app(PartidaPlanillaService::class)->csv($p), 200, [
            'Content-Type'        => 'text/csv; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="partida_' . $p['numero'] . '.csv"',
        ]);
    }

    /**
     * GET /rrhh/planillas-liquidacion/bancos?anio&mes&quincena&fecha
     * Transacciones bancarias de BRILO: un cheque (CHE) por persona con el finiquito. A quien renunció
     * o abandonó se le suma en el mismo cheque el líquido de su última quincena de salarios u honorarios
     * (no va en la transferencia).
     */
    public function bancos(Request $request)
    {
        $v = $request->validate(['fecha' => 'required|date']);
        $pl = $this->planilla($request);
        $lineas = $this->svc->lineas((int) $pl->id);

        $cta = DB::connection('rrhh')->table('contab_cuentas')->whereIn('clave', ['cuenta_bancaria', 'tipo_cargo_cheque'])->pluck('cuenta', 'clave');
        $banco = trim((string) ($cta['cuenta_bancaria'] ?? ''));
        abort_if($banco === '', 422, 'Falta la cuenta bancaria en Configuración contable (Partida).');
        $che = trim((string) ($cta['tipo_cargo_cheque'] ?? '')) ?: 'CHE';

        // Líquido de la última quincena que se paga en el mismo cheque (renuncia / abandono)
        $ids = $lineas->whereIn('tipo', ['renuncia', 'abandono'])->pluck('empleado_id')->all();
        $sal = $ids ? DB::connection('rrhh')->table('planilla_lineas as pl')->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
            ->where(['p.anio' => $pl->anio, 'p.mes' => $pl->mes, 'p.quincena' => $pl->quincena, 'p.tipo_planilla' => 'salarios', 'pl.estado' => 'activo'])
            ->whereIn('pl.empleado_id', $ids)->groupBy('pl.empleado_id')->selectRaw('pl.empleado_id, SUM(pl.salario_neto) s')->pluck('s', 'empleado_id') : collect();
        $hon = $ids ? DB::connection('rrhh')->table('planilla_sp_lineas as l')->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
            ->where(['p.anio' => $pl->anio, 'p.mes' => $pl->mes, 'p.quincena' => $pl->quincena])
            ->whereIn('l.empleado_id', $ids)->groupBy('l.empleado_id')->selectRaw('l.empleado_id, SUM(l.liquido) s')->pluck('s', 'empleado_id') : collect();

        $fecha = Carbon::parse($v['fecha'])->format('d/m/Y');
        $meses = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
        $periodo = ($pl->quincena == 1 ? '1a' : '2a') . " quincena {$meses[$pl->mes - 1]} {$pl->anio}";
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Tipo de Transacción', 'Fecha', 'Fecha Aplicación Banco', 'Número Cuenta Bancaria', 'Código Tipo de Cargo/Tipo de Abono',
            'Número Documento', 'Monto', 'Nombre Acreedor (Cargos)', 'Motivo/Observaciones', 'Código Centro de Costo',
            'Codigo Sub-Centro de Costo', 'Cheque Entregado', 'Omitir Generar Contabilización']);
        $n = 0;
        foreach ($lineas as $l) {
            $ultima = round((float) ($sal[$l->empleado_id] ?? 0) + (float) ($hon[$l->empleado_id] ?? 0), 2);
            $monto = round((float) $l->liquido + $ultima, 2);
            if ($monto <= 0) continue;
            $motivo = "Liquidación por {$l->tipo} {$periodo} - código {$l->codigo}: finiquito " . number_format((float) $l->liquido, 2, '.', '')
                . ($ultima > 0 ? ' + última quincena ' . number_format($ultima, 2, '.', '') : '');
            fputcsv($out, ['C', $fecha, '', $banco, $che, '', number_format($monto, 2, '.', ''),
                mb_substr((string) $l->nombre, 0, 150), $motivo, '', '', 'No', 'No']);
            $n++;
        }
        abort_if(!$n, 422, 'No hay cheques que pagar en esta planilla de liquidación.');
        rewind($out);
        $csv = mb_convert_encoding(str_replace("\n", "\r\n", stream_get_contents($out)), 'Windows-1252', 'UTF-8');
        $nombre = "BAN_LIQUIDACION_{$pl->quincena}Q" . strtoupper($meses[$pl->mes - 1]) . "{$pl->anio}.csv";
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
        ]);
    }
}

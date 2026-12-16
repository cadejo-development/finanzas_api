<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Services\RRHH\PartidaPlanillaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PartidaContableController extends Controller
{
    public function __construct(private PartidaPlanillaService $svc) {}

    /** GET /rrhh/planillas/{id}/partida */
    public function show(int $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->svc->generar($id)]);
    }

    /** GET /rrhh/planillas/{id}/partida/csv */
    public function csv(int $id)
    {
        $p = $this->svc->generar($id);
        return response($this->svc->csv($p), 200, [
            'Content-Type'        => 'text/csv; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="partida_' . $p['numero'] . '.csv"',
        ]);
    }

    /**
     * GET /rrhh/contabilidad/partida?tipo=honorarios|propinas&anio&mes&quincena  ·  ?tipo=aguinaldo&id
     * Partida de las planillas que no son de salarios (vista previa).
     */
    public function otra(Request $request, \App\Services\RRHH\PartidaOtrasPlanillasService $otras): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->generarOtra($request, $otras)]);
    }

    /** GET /rrhh/contabilidad/partida/csv (mismos parámetros) */
    public function otraCsv(Request $request, \App\Services\RRHH\PartidaOtrasPlanillasService $otras)
    {
        $p = $this->generarOtra($request, $otras);
        return response($this->svc->csv($p), 200, [
            'Content-Type'        => 'text/csv; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="partida_' . $p['numero'] . '.csv"',
        ]);
    }

    private function generarOtra(Request $request, \App\Services\RRHH\PartidaOtrasPlanillasService $otras): array
    {
        $v = $request->validate([
            'tipo'     => 'required|in:honorarios,propinas,aguinaldo',
            'anio'     => 'required_unless:tipo,aguinaldo|integer|min:2020|max:2099',
            'mes'      => 'required_unless:tipo,aguinaldo|integer|min:1|max:12',
            'quincena' => 'required_unless:tipo,aguinaldo|integer|in:1,2',
            'id'       => 'required_if:tipo,aguinaldo|integer',
        ]);
        return match ($v['tipo']) {
            'honorarios' => $otras->honorarios((int) $v['anio'], (int) $v['mes'], (int) $v['quincena']),
            'propinas'   => $otras->propinas((int) $v['anio'], (int) $v['mes'], (int) $v['quincena']),
            'aguinaldo'  => $otras->aguinaldo((int) $v['id']),
        };
    }

    /** GET /rrhh/contabilidad/config */
    public function config(): JsonResponse
    {
        $rr = DB::connection('rrhh');
        $cecos = $rr->table('contab_ceco_departamento')->get()->keyBy('departamento_id');
        $ctaAcr = $rr->table('contab_cuenta_acreedor')->get()->keyBy('acreedor_id');

        $deptos = DB::connection('pgsql')->table('departamentos')->orderBy('nombre')->get(['id', 'codigo', 'nombre']);
        $emps   = DB::connection('pgsql')->table('empleados')->where('activo', true)
            ->groupBy('departamento_id')->selectRaw('departamento_id, COUNT(*) n')->pluck('n', 'departamento_id');

        $acr = DB::connection('pgsql')->table('acreedores as a')->leftJoin('tipos_acreedor as t', 't.id', '=', 'a.tipo_acreedor_id')
            ->where('a.activo', true)->orderBy('a.nombre')->get(['a.id', 'a.nombre', 't.nombre as tipo']);

        return response()->json(['success' => true, 'data' => [
            'cuentas' => $rr->table('contab_cuentas')->orderBy('orden')->get(['clave', 'grupo', 'nombre', 'cuenta']),
            'departamentos' => $deptos->map(fn($d) => [
                'id' => $d->id, 'codigo' => $d->codigo, 'nombre' => $d->nombre, 'empleados' => (int) ($emps[$d->id] ?? 0),
                'ceco' => $cecos[$d->id]->ceco ?? null, 'subceco' => $cecos[$d->id]->subceco ?? null,
            ])->values(),
            'acreedores' => $acr->map(fn($a) => [
                'id' => $a->id, 'nombre' => $a->nombre, 'tipo' => $a->tipo, 'cuenta' => $ctaAcr[$a->id]->cuenta ?? null,
                'auxiliar' => $ctaAcr[$a->id]->auxiliar ?? null,
            ])->values(),
        ]]);
    }

    /** PUT /rrhh/contabilidad/config */
    public function guardar(Request $request): JsonResponse
    {
        $v = $request->validate([
            'cuentas'                  => 'array',
            'cuentas.*.clave'          => 'required|string|max:60',
            'cuentas.*.cuenta'         => 'nullable|string|max:50',
            'departamentos'            => 'array',
            'departamentos.*.id'       => 'required|integer',
            'departamentos.*.ceco'     => 'nullable|string|max:50',
            'departamentos.*.subceco'  => 'nullable|string|max:50',
            'acreedores'               => 'array',
            'acreedores.*.id'          => 'required|integer',
            'acreedores.*.cuenta'      => 'nullable|string|max:50',
            'acreedores.*.auxiliar'    => 'nullable|string|max:50',
        ]);
        $rr = DB::connection('rrhh');
        $now = now();
        $conAux = \Illuminate\Support\Facades\Schema::connection('rrhh')->hasColumn('contab_cuenta_acreedor', 'auxiliar');
        $rr->transaction(function () use ($rr, $v, $now, $conAux) {
            foreach ($v['cuentas'] ?? [] as $c) {
                $rr->table('contab_cuentas')->where('clave', $c['clave'])
                    ->update(['cuenta' => trim((string) ($c['cuenta'] ?? '')) ?: null, 'updated_at' => $now]);
            }
            foreach ($v['departamentos'] ?? [] as $d) {
                $rr->table('contab_ceco_departamento')->updateOrInsert(['departamento_id' => $d['id']], [
                    'ceco' => trim((string) ($d['ceco'] ?? '')) ?: null, 'subceco' => trim((string) ($d['subceco'] ?? '')) ?: null,
                    'updated_at' => $now, 'created_at' => $now,
                ]);
            }
            foreach ($v['acreedores'] ?? [] as $a) {
                $fila = ['cuenta' => trim((string) ($a['cuenta'] ?? '')) ?: null, 'updated_at' => $now, 'created_at' => $now];
                if ($conAux && array_key_exists('auxiliar', $a)) $fila['auxiliar'] = trim((string) ($a['auxiliar'] ?? '')) ?: null;
                $rr->table('contab_cuenta_acreedor')->updateOrInsert(['acreedor_id' => $a['id']], $fila);
            }
        });
        return response()->json(['success' => true]);
    }
}

<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Centros de costo de BRILO: catálogo y asignación a cada unidad (departamento).
 * La partida contable usa el CECO / sub-CECO de la unidad de cada empleado.
 */
class CentrosCostoController extends Controller
{
    /** GET /rrhh/contabilidad/centros-costo */
    public function index(): JsonResponse
    {
        $rr = DB::connection('rrhh');
        return response()->json(['success' => true, 'data' => [
            'centros'  => $rr->table('contab_centros_costo')->where('activo', true)->orderBy('codigo')->get(['codigo', 'nombre', 'padre_codigo']),
            'unidades' => $rr->table('contab_ceco_departamento')->get(['departamento_id', 'ceco', 'subceco']),
        ]]);
    }

    /** POST /rrhh/contabilidad/centros-costo/importar  { filas: [{codigo, nombre, padre?}] } */
    public function importar(Request $request): JsonResponse
    {
        $v = $request->validate([
            'filas'          => 'required|array|min:1|max:5000',
            'filas.*.codigo' => 'required|string|max:50',
            'filas.*.nombre' => 'nullable|string|max:200',
            'filas.*.padre'  => 'nullable|string|max:50',
        ]);
        $now = now(); $n = 0;
        DB::connection('rrhh')->transaction(function () use ($v, $now, &$n) {
            foreach ($v['filas'] as $f) {
                $cod = trim($f['codigo']);
                if ($cod === '') continue;
                DB::connection('rrhh')->table('contab_centros_costo')->updateOrInsert(['codigo' => $cod], [
                    'nombre' => trim((string) ($f['nombre'] ?? '')) ?: $cod,
                    'padre_codigo' => trim((string) ($f['padre'] ?? '')) ?: null,
                    'activo' => true, 'updated_at' => $now, 'created_at' => $now,
                ]);
                $n++;
            }
        });
        return response()->json(['success' => true, 'message' => "$n centros de costo importados."]);
    }

    /** PUT /rrhh/contabilidad/unidades/{id}/ceco  { ceco, subceco } */
    public function asignar(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['ceco' => 'nullable|string|max:50', 'subceco' => 'nullable|string|max:50']);
        $now = now();
        DB::connection('rrhh')->table('contab_ceco_departamento')->updateOrInsert(['departamento_id' => $id], [
            'ceco' => trim((string) ($v['ceco'] ?? '')) ?: null,
            'subceco' => trim((string) ($v['subceco'] ?? '')) ?: null,
            'updated_at' => $now, 'created_at' => $now,
        ]);
        return response()->json(['success' => true]);
    }
}

<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use App\Models\BrewAuditoria;
use App\Models\BrewAuditoriaScore;
use App\Models\BrewAuditoriaFinding;
use App\Models\BrewAuditoriaSeguimiento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BrewAuditoriasController extends Controller
{
    // ── Lista de auditorías ──────────────────────────────────────────────────
    // GET /brew/auditorias
    public function index()
    {
        return BrewAuditoria::withCount('scores')
            ->orderBy('fecha', 'desc')
            ->get()
            ->map(function ($a) {
                $totalPuntos = BrewAuditoriaScore::where('brew_auditoria_id', $a->id)
                    ->sum('points');
                $criteriosEvaluados = BrewAuditoriaScore::where('brew_auditoria_id', $a->id)
                    ->count();
                return array_merge($a->toArray(), [
                    'total_puntos'       => round((float) $totalPuntos, 1),
                    'criterios_evaluados' => $criteriosEvaluados,
                ]);
            });
    }

    // ── Crear auditoría ──────────────────────────────────────────────────────
    // POST /brew/auditorias
    public function store(Request $request)
    {
        $request->validate([
            'ubicacion' => 'required|string|max:100',
            'fecha'     => 'required|date',
        ]);

        $auditoria = BrewAuditoria::create([
            'ubicacion'   => $request->ubicacion,
            'fecha'       => $request->fecha,
            'auditor'     => $request->auditor,
            'responsable' => $request->responsable,
        ]);

        return response()->json($auditoria, 201);
    }

    // ── Detalle completo de una auditoría ────────────────────────────────────
    // GET /brew/auditorias/{id}
    public function show($id)
    {
        $auditoria = BrewAuditoria::with(['scores', 'findings', 'seguimientos'])
            ->findOrFail($id);

        // Calcular puntaje total
        $total = $auditoria->scores->sum('points');
        $criteriosEvaluados = $auditoria->scores->count();

        // Mapear scores y findings a dicts por criterion_key para facilitar el frontend
        $scoresMap = $auditoria->scores->keyBy('criterion_key')->map(fn($s) => [
            'id'           => $s->id,
            'choice_index' => $s->choice_index,
            'points'       => $s->points,
        ]);

        $findingsMap = $auditoria->findings->keyBy('criterion_key')->map(fn($f) => [
            'id'          => $f->id,
            'corrective'  => $f->corrective,
            'owner_area'  => $f->owner_area,
            'owner_person' => $f->owner_person,
            'due_date'    => $f->due_date,
            'status'      => $f->status,
            'closed_at'   => $f->closed_at,
        ]);

        $seguimientosList = $auditoria->seguimientos->map(fn($s) => [
            'id'               => $s->id,
            'criterion_key'    => $s->criterion_key,
            'fecha_inspeccion' => $s->fecha_inspeccion,
            'resultado'        => $s->resultado,
            'nueva_fecha'      => $s->nueva_fecha,
            'notas'            => $s->notas,
        ]);

        return response()->json([
            'id'          => $auditoria->id,
            'ubicacion'   => $auditoria->ubicacion,
            'fecha'       => $auditoria->fecha,
            'auditor'     => $auditoria->auditor,
            'responsable' => $auditoria->responsable,
            'created_at'  => $auditoria->created_at,
            'updated_at'  => $auditoria->updated_at,
            'total_puntos'       => round((float) $total, 1),
            'criterios_evaluados' => $criteriosEvaluados,
            'scores'      => $scoresMap,
            'findings'    => $findingsMap,
            'seguimientos' => $seguimientosList,
        ]);
    }

    // ── Actualizar metadatos de auditoría ────────────────────────────────────
    // PUT /brew/auditorias/{id}
    public function update(Request $request, $id)
    {
        $auditoria = BrewAuditoria::findOrFail($id);
        $auditoria->update($request->only(['ubicacion', 'fecha', 'auditor', 'responsable']));
        return response()->json($auditoria);
    }

    // ── Guardar/actualizar scores (upsert masivo) ────────────────────────────
    // PUT /brew/auditorias/{id}/scores
    // Body: { scores: { "1.1.1-a": { choice_index: 0, points: 1 }, ... } }
    public function saveScores(Request $request, $id)
    {
        $auditoria = BrewAuditoria::findOrFail($id);
        // Acepta tanto { scores: {...} } como el objeto plano directamente
        $scores = $request->input('scores') ?? $request->all();

        DB::connection('compras')->beginTransaction();
        try {
            foreach ($scores as $key => $val) {
                if ($val === null) {
                    // null = borrar el score
                    BrewAuditoriaScore::where('brew_auditoria_id', $id)
                        ->where('criterion_key', $key)
                        ->delete();
                    continue;
                }

                BrewAuditoriaScore::updateOrCreate(
                    ['brew_auditoria_id' => $id, 'criterion_key' => $key],
                    [
                        'choice_index' => $val['choice_index'] ?? null,
                        'points'       => $val['points'] ?? null,
                    ]
                );
            }

            $auditoria->touch();
            DB::connection('compras')->commit();

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            DB::connection('compras')->rollBack();
            throw $e;
        }
    }

    // ── Guardar/actualizar findings ──────────────────────────────────────────
    // PUT /brew/auditorias/{id}/findings
    // Body: { findings: { "1.1.1-a": { corrective: "...", owner_area: "...", due_date: "...", ... } } }
    public function saveFindings(Request $request, $id)
    {
        $auditoria = BrewAuditoria::findOrFail($id);
        $findings = $request->input('findings') ?? $request->all();

        DB::connection('compras')->beginTransaction();
        try {
            foreach ($findings as $key => $val) {
                if ($val === null) {
                    BrewAuditoriaFinding::where('brew_auditoria_id', $id)
                        ->where('criterion_key', $key)
                        ->delete();
                    continue;
                }

                $data = array_intersect_key($val, array_flip([
                    'corrective', 'owner_area', 'owner_person',
                    'due_date', 'status', 'closed_at',
                ]));

                BrewAuditoriaFinding::updateOrCreate(
                    ['brew_auditoria_id' => $id, 'criterion_key' => $key],
                    $data
                );
            }

            $auditoria->touch();
            DB::connection('compras')->commit();

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            DB::connection('compras')->rollBack();
            throw $e;
        }
    }

    // ── Registrar seguimiento de un hallazgo ─────────────────────────────────
    // POST /brew/auditorias/{id}/seguimientos
    public function storeSeguimiento(Request $request, $id)
    {
        BrewAuditoria::findOrFail($id);

        $request->validate([
            'criterion_key'    => 'required|string',
            'fecha_inspeccion' => 'required|date',
            'resultado'        => 'required|in:Cumple,No cumple',
        ]);

        $seg = BrewAuditoriaSeguimiento::create([
            'brew_auditoria_id' => $id,
            'criterion_key'     => $request->criterion_key,
            'fecha_inspeccion'  => $request->fecha_inspeccion,
            'resultado'         => $request->resultado,
            'nueva_fecha'       => $request->nueva_fecha,
            'notas'             => $request->notas,
        ]);

        // Si cumple, marcar el finding como Cerrado
        if ($request->resultado === 'Cumple') {
            BrewAuditoriaFinding::where('brew_auditoria_id', $id)
                ->where('criterion_key', $request->criterion_key)
                ->update(['status' => 'Cerrado', 'closed_at' => $request->fecha_inspeccion]);
        } elseif ($request->filled('nueva_fecha')) {
            // Si no cumple, actualizar la fecha compromiso
            BrewAuditoriaFinding::where('brew_auditoria_id', $id)
                ->where('criterion_key', $request->criterion_key)
                ->update(['status' => 'Programada', 'due_date' => $request->nueva_fecha]);
        }

        return response()->json($seg, 201);
    }

    // ── Eliminar auditoría ────────────────────────────────────────────────────
    // DELETE /brew/auditorias/{id}
    public function destroy($id)
    {
        BrewAuditoria::findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }
}

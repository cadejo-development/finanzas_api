<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use App\Models\BrewLote;
use App\Models\BrewTastingBotella;
use App\Models\BrewTastingOffFlavor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BrewTastingController extends Controller
{
    // ── Lotes disponibles para tasting ───────────────────────────────────────
    // GET /brew/tasting/lotes
    // Retorna lotes que tienen registro de llenado de botellas (con fecha_llenada)
    public function lotesDisponibles()
    {
        $lotes = BrewLote::with(['receta:id,nombre,estilo', 'llenadoBotellas'])
            ->whereHas('llenadoBotellas', fn($q) => $q->whereNotNull('fecha'))
            ->orderBy('fecha_coccion', 'desc')
            ->get()
            ->map(function ($l) {
                return [
                    'id'           => $l->id,
                    'codigo_lote'  => $l->codigo_lote,
                    'cerveza'      => $l->receta?->nombre ?? '—',
                    'estilo'       => $l->receta?->estilo ?? '—',
                    'estado'       => $l->estado,
                    'fecha_coccion' => $l->fecha_coccion,
                    'fecha_llenada' => $l->llenadoBotellas?->fecha,
                    'anio'         => $l->llenadoBotellas?->fecha
                                        ? substr($l->llenadoBotellas->fecha, 0, 4)
                                        : null,
                    'semana'       => $l->llenadoBotellas?->fecha
                                        ? (int) date('W', strtotime($l->llenadoBotellas->fecha))
                                        : null,
                ];
            });

        return response()->json($lotes);
    }

    // ── Lista de tasting records ──────────────────────────────────────────────
    // GET /brew/tasting
    public function index(Request $request)
    {
        $q = BrewTastingBotella::with(['lote.receta:id,nombre', 'offFlavors'])
            ->orderBy('fecha_cata', 'desc');

        if ($request->filled('lote_id')) {
            $q->where('brew_lote_id', $request->lote_id);
        }

        return $q->get()->map(function ($t) {
            return array_merge($t->toArray(), [
                'codigo_lote' => $t->lote?->codigo_lote,
                'cerveza'     => $t->lote?->receta?->nombre,
            ]);
        });
    }

    // ── Hitos registrados para un lote ───────────────────────────────────────
    // GET /brew/tasting/lotes/{loteId}/hitos
    public function hitosLote($loteId)
    {
        $hitos = BrewTastingBotella::where('brew_lote_id', $loteId)
            ->pluck('hito')
            ->toArray();

        return response()->json($hitos);
    }

    // ── Crear registro de tasting ────────────────────────────────────────────
    // POST /brew/tasting
    public function store(Request $request)
    {
        $request->validate([
            'brew_lote_id' => 'required|exists:compras.brew_lotes,id',
            'hito'         => 'required|in:15d,1m,3m,6m',
            'fecha_cata'   => 'required|date',
        ]);

        // Verificar que no exista ya un tasting para este lote + hito
        $exists = BrewTastingBotella::where('brew_lote_id', $request->brew_lote_id)
            ->where('hito', $request->hito)
            ->exists();

        if ($exists) {
            return response()->json(
                ['error' => 'Ya existe un tasting para este lote y hito.'],
                422
            );
        }

        DB::connection('compras')->beginTransaction();
        try {
            $tasting = BrewTastingBotella::create([
                'brew_lote_id'   => $request->brew_lote_id,
                'hito'           => $request->hito,
                'pasteurizacion' => $request->pasteurizacion,
                'almacenamiento' => $request->almacenamiento,
                'fecha_cata'     => $request->fecha_cata,
                'catador'        => Auth::user()?->name ?? $request->catador,
                'cuerpo'         => $request->cuerpo,
                'co2'            => $request->co2,
                'textura'        => $request->textura,
                'claridad'       => $request->claridad,
                'espuma'         => $request->espuma,
                'aroma_lupulo'   => $request->aroma_lupulo,
                'aroma_ferm'     => $request->aroma_ferm,
                'dulce'          => $request->dulce,
                'acido'          => $request->acido,
                'amargo'         => $request->amargo,
                'frescura'       => $request->frescura,
                'sabor_ferm'     => $request->sabor_ferm,
                'venta'          => $request->venta,
                'nota_general'   => $request->nota_general,
            ]);

            // Off-flavors
            if ($request->filled('off_flavors') && is_array($request->off_flavors)) {
                foreach ($request->off_flavors as $of) {
                    BrewTastingOffFlavor::create([
                        'brew_tasting_botella_id' => $tasting->id,
                        'origen'    => $of['origen'] ?? null,
                        'off_flavor' => $of['off_flavor'] ?? null,
                    ]);
                }
            }

            DB::connection('compras')->commit();

            return response()->json(
                $tasting->load('offFlavors'),
                201
            );
        } catch (\Throwable $e) {
            DB::connection('compras')->rollBack();
            throw $e;
        }
    }

    // ── Detalle de un tasting ────────────────────────────────────────────────
    // GET /brew/tasting/{id}
    public function show($id)
    {
        $t = BrewTastingBotella::with(['lote.receta:id,nombre,estilo', 'offFlavors'])
            ->findOrFail($id);

        return response()->json(array_merge($t->toArray(), [
            'codigo_lote'  => $t->lote?->codigo_lote,
            'cerveza'      => $t->lote?->receta?->nombre,
            'fecha_llenada' => $t->lote?->llenadoBotellas?->fecha,
        ]));
    }

    // ── Eliminar tasting ────────────────────────────────────────────────────
    // DELETE /brew/tasting/{id}
    public function destroy($id)
    {
        BrewTastingBotella::findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }
}

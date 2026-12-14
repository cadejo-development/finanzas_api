<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use App\Models\BrewLote;
use App\Models\BrewLoteIngrediente;
use App\Models\BrewLoteFermPitchAdicional;
use App\Models\BrewReceta;
use App\Models\BrewLevaduraLote;
use App\Models\BrewLevaduraPitch;
use App\Models\Empleado;
use App\Models\Departamento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BrewLotesController extends Controller
{
    public function index(Request $request)
    {
        $paraRepatch = $request->boolean('para_repatch');
        $with = ['receta:id,nombre,estilo,codigo'];
        if ($paraRepatch) {
            $with[] = 'fermentacion:brew_lote_id,levadura_nombre,levadura_cantidad_g';
        }
        $q = BrewLote::with($with);
        if ($request->filled('estado')) {
            $q->where('estado', $request->estado);
        }
        if ($request->filled('receta_id')) {
            $q->where('brew_receta_id', $request->receta_id);
        }
        if ($request->filled('q')) {
            $q->where(function ($sq) use ($request) {
                $sq->whereRaw('LOWER(codigo_lote) LIKE ?', ['%' . strtolower($request->q) . '%'])
                   ->orWhereRaw('LOWER(cervecero) LIKE ?', ['%' . strtolower($request->q) . '%']);
            });
        }
        if ($paraRepatch) {
            // Solo lotes que tienen fermentacion registrada con levadura seca
            $q->whereHas('fermentacion', fn($fq) =>
                $fq->whereNotNull('levadura_cantidad_g')->where('levadura_cantidad_g', '>', 0)
            );
        }
        return $q->orderBy('fecha_coccion', 'desc')->get();
    }

    public function show($id)
    {
        $lote = BrewLote::with([
            'receta.maltas', 'receta.lupulos', 'receta.minerales',
            'receta.levaduras', 'receta.maceradoPasos', 'receta.boilPasos', 'receta.diasObjetivo',
            'cocciones', 'maceradoPasos', 'boilPasos',
            'filtracion', 'filtracionCorridas',
            'fermentacion', 'fermSeguimiento',
            'llenadoBotellas', 'llenadoBarriles',
            'llenadoBotellasCorridas', 'llenadoBarrilesCorridas',
            'levaduraPitches.levaduraLote',
            'pitchesAdicionales',
            'ingredientes',
        ])->findOrFail($id);

        $this->syncPasosDesdeReceta($lote);
        $this->syncIngredientesDesdeReceta($lote);
        $lote->load('ingredientes');

        $escala = $this->calcularEscalaBatch($lote);

        return array_merge($lote->toArray(), [
            'escala_batch' => round($escala, 4),
            'reporte'      => $this->calcularReporte($lote),
        ]);
    }

    /**
     * Mantiene los pasos del lote sincronizados con la receta.
     * Crea pasos que falten, actualiza config (nombre/temp/tiempo) sin tocar mediciones,
     * y elimina pasos que ya no existan en la receta.
     */
    private function syncPasosDesdeReceta(BrewLote $lote): void
    {
        $numCocciones = (int) ($lote->num_cocciones ?? 1);
        $recetaPasos  = $lote->receta->maceradoPasos->keyBy('orden');
        $recetaBoil   = $lote->receta->boilPasos->keyBy('orden');

        for ($n = 1; $n <= $numCocciones; $n++) {
            // ── Macerado ────────────────────────────────────────────────────
            $lotePasos = $lote->maceradoPasos->where('coccion_numero', $n)->keyBy('orden');

            foreach ($recetaPasos as $orden => $rp) {
                if ($lotePasos->has($orden)) {
                    $lotePasos[$orden]->update([
                        'nombre'         => $rp->nombre,
                        'temp_objetivo'  => $rp->temp_objetivo,
                        'tiempo_min'     => $rp->tiempo_min,
                        'ph_objetivo'    => $rp->ph_objetivo,
                        'adicion_agua_l' => $rp->adicion_agua_l,
                    ]);
                } else {
                    $lote->maceradoPasos()->create([
                        'coccion_numero' => $n,
                        'orden'          => $orden,
                        'nombre'         => $rp->nombre,
                        'temp_objetivo'  => $rp->temp_objetivo,
                        'tiempo_min'     => $rp->tiempo_min,
                        'ph_objetivo'    => $rp->ph_objetivo,
                        'adicion_agua_l' => $rp->adicion_agua_l,
                    ]);
                }
            }
            foreach ($lotePasos as $orden => $lp) {
                if (!$recetaPasos->has($orden)) $lp->delete();
            }

            // ── Boil pasos ──────────────────────────────────────────────────
            $loteBoil = $lote->boilPasos->where('coccion_numero', $n)->keyBy('orden');

            foreach ($recetaBoil as $orden => $rb) {
                $boilObj = [
                    'descripcion'       => $rb->descripcion,
                    'tiempo_min'        => $rb->tiempo_min,
                    'fase'              => $rb->fase ?? 'hervor',
                    'cantidad_objetivo' => $rb->cantidad_objetivo,
                    'unidad'            => $rb->unidad,
                    'plato_objetivo'    => $rb->plato_objetivo,
                    'vol_objetivo_l'    => $rb->vol_objetivo_l,
                ];
                if ($loteBoil->has($orden)) {
                    $loteBoil[$orden]->update($boilObj);
                } else {
                    $lote->boilPasos()->create(array_merge($boilObj, [
                        'coccion_numero' => $n,
                        'orden'          => $orden,
                        'completado'     => false,
                    ]));
                }
            }
            foreach ($loteBoil as $orden => $lb) {
                if (!$recetaBoil->has($orden)) $lb->delete();
            }
        }

        $lote->load('maceradoPasos', 'boilPasos');
    }

    /**
     * Devuelve el factor de escala del lote respecto al vol_preboil de la receta.
     * Escala = vol_preboil_real_total / vol_preboil_receta.
     * Retorna 1.0 si no hay datos suficientes (batch completo asumido).
     */
    private function calcularEscalaBatch(BrewLote $lote): float
    {
        $volReceta = (float) ($lote->receta->vol_preboil ?? 0);
        if ($volReceta <= 0) return 1.0;

        $cocciones = $lote->relationLoaded('cocciones') ? $lote->cocciones : $lote->cocciones()->get();
        $volReal = $cocciones->sum(fn($c) => (float) ($c->vol_preboil_real ?? 0));
        if ($volReal <= 0) return 1.0;

        return $volReal / $volReceta;
    }

    /**
     * Sincroniza brew_lote_ingredientes con la receta actual.
     * - Crea ingredientes que falten (con cantidad escalada al batch real).
     * - Actualiza cantidad_objetivo en ingredientes en estado 'pendiente'
     *   cuando la escala del batch cambia (vol_preboil_real registrado).
     * - Nunca toca ingredientes en proceso/parcial/agregado ni las notas.
     */
    private function syncIngredientesDesdeReceta(BrewLote $lote): void
    {
        $escala     = $this->calcularEscalaBatch($lote);
        $existentes = $lote->ingredientes->keyBy(fn($i) => $i->tipo . ':' . $i->nombre);
        $insertar   = [];
        $now        = now();

        $items = [
            ...collect($lote->receta->maltas)->map(fn($m) => [
                'tipo'    => 'malta',
                'nombre'  => $m->nombre,
                'cant'    => $m->cantidad_lb,
                'unidad'  => 'lb',
                'detalle' => $m->proveedor,
            ]),
            ...collect($lote->receta->lupulos)->map(fn($l) => [
                'tipo'    => 'lupulo',
                'nombre'  => $l->nombre,
                'cant'    => $l->cantidad_g,
                'unidad'  => 'g',
                'detalle' => trim(($l->uso ?? '') . ($l->tiempo_min ? ' ' . $l->tiempo_min . ' min' : '')),
            ]),
            ...collect($lote->receta->minerales)->map(fn($mn) => [
                'tipo'    => 'mineral',
                'nombre'  => $mn->nombre,
                'cant'    => $mn->cantidad_g,
                'unidad'  => 'g',
                'detalle' => $mn->fase,
            ]),
            ...collect($lote->receta->levaduras)->map(fn($lv) => [
                'tipo'    => 'levadura',
                'nombre'  => $lv->nombre,
                'cant'    => $lv->cantidad_g,
                'unidad'  => 'g',
                'detalle' => $lv->proveedor,
            ]),
        ];

        foreach ($items as $item) {
            if (empty($item['nombre'])) continue;
            $key          = $item['tipo'] . ':' . $item['nombre'];
            $cantEscalada = $item['cant'] !== null ? round($item['cant'] * $escala, 3) : null;

            if (!$existentes->has($key)) {
                $insertar[] = [
                    'brew_lote_id'      => $lote->id,
                    'tipo'              => $item['tipo'],
                    'nombre'            => $item['nombre'],
                    'cantidad_objetivo' => $cantEscalada,
                    'unidad'            => $item['unidad'],
                    'detalle'           => $item['detalle'],
                    'estado'            => 'pendiente',
                    'notas'             => null,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];
            } elseif ($existentes[$key]->estado === 'pendiente' && $cantEscalada !== null) {
                // Actualizar solo si el trabajo no ha comenzado y la cantidad cambió
                if ((float) $existentes[$key]->cantidad_objetivo !== $cantEscalada) {
                    $existentes[$key]->update(['cantidad_objetivo' => $cantEscalada]);
                }
            }
        }

        if (!empty($insertar)) {
            DB::connection('compras')->table('brew_lote_ingredientes')->insert($insertar);
        }
    }

    public function updateIngrediente(Request $request, $loteId, $ingId)
    {
        $ing = BrewLoteIngrediente::where('brew_lote_id', $loteId)->findOrFail($ingId);
        $data = $request->validate([
            'estado'          => 'sometimes|in:pendiente,en_proceso,parcial,agregado',
            'notas'           => 'nullable|string|max:500',
            'cantidad_real'   => 'nullable|numeric|min:0',
            'precio_unitario' => 'nullable|numeric|min:0',
        ]);
        $ing->update($data);
        return response()->json($ing);
    }

    public function createIngrediente(Request $request, $loteId)
    {
        $lote = BrewLote::findOrFail($loteId);
        $data = $request->validate([
            'tipo'              => 'required|string|max:30',
            'nombre'            => 'required|string|max:200',
            'cantidad_objetivo' => 'nullable|numeric|min:0',
            'unidad'            => 'nullable|string|max:20',
            'detalle'           => 'nullable|string|max:200',
        ]);

        $ing = BrewLoteIngrediente::create(array_merge($data, [
            'brew_lote_id' => $lote->id,
            'estado'       => 'pendiente',
        ]));

        return response()->json($ing, 201);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'brew_receta_id' => 'required|exists:compras.brew_recetas,id',
            'codigo_lote'    => 'required|string|max:30|unique:compras.brew_lotes,codigo_lote',
            'fecha_coccion'  => 'required|date',
            'cervecero'      => 'nullable|string|max:100',
            'planta'         => 'nullable|string|max:20',
            'num_cocciones'  => 'nullable|integer|min:1|max:10',
            'notas'          => 'nullable|string',
        ]);

        DB::connection('compras')->transaction(function () use ($data, &$lote) {
            $lote = BrewLote::create(array_merge($data, ['estado' => 'coccion']));
            $receta       = BrewReceta::with(['maceradoPasos', 'boilPasos'])->find($data['brew_receta_id']);
            $numCocciones = (int) ($data['num_cocciones'] ?? 1);
            // Crear un juego de pasos macerado+boil por cada cocción
            for ($n = 1; $n <= $numCocciones; $n++) {
                foreach ($receta->maceradoPasos as $paso) {
                    $lote->maceradoPasos()->create([
                        'coccion_numero' => $n,
                        'orden'          => $paso->orden,
                        'nombre'         => $paso->nombre,
                        'temp_objetivo'  => $paso->temp_objetivo,
                        'tiempo_min'     => $paso->tiempo_min,
                        'ph_objetivo'    => $paso->ph_objetivo,
                        'adicion_agua_l' => $paso->adicion_agua_l,
                    ]);
                }
                foreach ($receta->boilPasos as $paso) {
                    $lote->boilPasos()->create([
                        'coccion_numero'    => $n,
                        'orden'             => $paso->orden,
                        'descripcion'       => $paso->descripcion,
                        'tiempo_min'        => $paso->tiempo_min,
                        'fase'              => $paso->fase ?? 'hervor',
                        'completado'        => false,
                        'cantidad_objetivo' => $paso->cantidad_objetivo,
                        'unidad'            => $paso->unidad,
                        'plato_objetivo'    => $paso->plato_objetivo,
                        'vol_objetivo_l'    => $paso->vol_objetivo_l,
                    ]);
                }
            }
        });

        return $lote->load(['receta:id,nombre,estilo,codigo']);
    }

    public function update(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'codigo_lote' => "required|string|max:30|unique:compras.brew_lotes,codigo_lote,{$id}",
        ]);
        $lote->update($data);
        return response()->json(['codigo_lote' => $lote->codigo_lote]);
    }

    // ─── Gestión de número de cocciones ─────────────────────────────────────

    public function cambiarNumCocciones(Request $request, $id)
    {
        $data = $request->validate(['action' => 'required|in:add,remove']);
        $lote = BrewLote::with(['receta.maceradoPasos', 'receta.boilPasos', 'maceradoPasos', 'boilPasos'])->findOrFail($id);
        $actual = (int) ($lote->num_cocciones ?? 1);

        if ($data['action'] === 'add') {
            if ($actual >= 10) return response()->json(['message' => 'Máximo 10 cocciones.'], 422);
            $nuevo = $actual + 1;
            $lote->update(['num_cocciones' => $nuevo]);
            $lote->num_cocciones = $nuevo;
            $this->syncPasosDesdeReceta($lote);
        } else {
            if ($actual <= 1) return response()->json(['message' => 'El lote debe tener al menos 1 cocción.'], 422);
            DB::connection('compras')->transaction(function () use ($lote, $actual) {
                $lote->cocciones()->where('numero', $actual)->delete();
                $lote->maceradoPasos()->where('coccion_numero', $actual)->delete();
                $lote->boilPasos()->where('coccion_numero', $actual)->delete();
                $lote->update(['num_cocciones' => $actual - 1]);
            });
        }

        return $this->show($id);
    }

    // ─── Etapas del wizard ───────────────────────────────────────────────────

    public function guardarCoccion(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'coccion_numero'        => 'nullable|integer|min:1|max:10',
            'vol_preboil_obj'       => 'nullable|numeric|min:0',
            'vol_postboil_obj'      => 'nullable|numeric|min:0',
            'og_real'               => 'nullable|numeric',
            'vol_preboil_real'      => 'nullable|numeric|min:0',
            'vol_postboil_real'     => 'nullable|numeric|min:0',
            'temp_mash_real'        => 'nullable|numeric',
            'tiempo_boil_min'       => 'nullable|integer|min:0',
            'notas'                 => 'nullable|string',
            // proceso completo
            'ph_mash_real'          => 'nullable|numeric|min:0|max:14',
            'ph_postboil'           => 'nullable|numeric|min:0|max:14',
            'molino_kg_real'        => 'nullable|numeric|min:0',
            'molino_tiempo_min'     => 'nullable|integer|min:0',
            'molino_hora_inicio'    => 'nullable|string|max:8',
            'molino_hora_fin'       => 'nullable|string|max:8',
            'molino_notas'          => 'nullable|string',
            'macerado_tiempo_min'   => 'nullable|integer|min:0',
            'whirlpool_hora'        => 'nullable|string|max:8',
            'whirlpool_temp'        => 'nullable|numeric',
            'enf_temp_entrada'      => 'nullable|numeric',
            'enf_temp_refrigerante' => 'nullable|numeric',
            'enf_temp_salida'       => 'nullable|numeric',
            'enf_tiempo_min'        => 'nullable|integer|min:0',
            'oxig_temp'             => 'nullable|numeric',
            'macerado_hora_inicio'  => 'nullable|string|max:8',
            'macerado_hora_fin'     => 'nullable|string|max:8',
            'hervor_hora_inicio'    => 'nullable|string|max:8',
            'hervor_hora_fin'       => 'nullable|string|max:8',
            'enf_hora_inicio'       => 'nullable|string|max:8',
            'enf_hora_fin'          => 'nullable|string|max:8',
            'wp_tiempo_min'         => 'nullable|integer|min:0',
            'wp_hora_inicio'        => 'nullable|string|max:8',
            'wp_hora_fin'           => 'nullable|string|max:8',
            'hora_inicio_general'   => 'nullable|string|max:8',
            'hora_fin_general'      => 'nullable|string|max:8',
            'oxig_nivel'            => 'nullable',
            'molino_maltas_json'    => 'nullable|string',
            'macerado_pasos'        => 'array',
            'boil_pasos'            => 'array',
        ]);

        $coccionNumero = (int) ($data['coccion_numero'] ?? 1);

        DB::connection('compras')->transaction(function () use ($lote, $data, $coccionNumero) {
            $lote->cocciones()->updateOrCreate(
                ['brew_lote_id' => $lote->id, 'numero' => $coccionNumero],
                collect($data)->except(['coccion_numero', 'macerado_pasos', 'boil_pasos'])->toArray()
            );

            if (isset($data['macerado_pasos'])) {
                Log::info('[guardarCoccion] macerado_pasos recibido', [
                    'lote_id' => $lote->id,
                    'count'   => count($data['macerado_pasos']),
                    'pasos'   => array_map(fn($r) => [
                        'id'             => $r['id'] ?? 'NO-ID',
                        'temp_real'      => $r['temp_real'] ?? 'NULL',
                        'ph_real'        => $r['ph_real'] ?? 'NULL',
                        'vol_agua_real_l'=> $r['vol_agua_real_l'] ?? 'NULL',
                    ], $data['macerado_pasos']),
                ]);
                foreach ($data['macerado_pasos'] as $row) {
                    $affected = $lote->maceradoPasos()->where('id', $row['id'])->update([
                        'temp_real'       => is_numeric($row['temp_real']       ?? null) ? $row['temp_real']       : null,
                        'hora_inicio'     => ($row['hora_inicio']     ?? '') !== '' ? $row['hora_inicio']     : null,
                        'hora_fin'        => ($row['hora_fin']        ?? '') !== '' ? $row['hora_fin']        : null,
                        'ph_real'         => is_numeric($row['ph_real']         ?? null) ? $row['ph_real']         : null,
                        'vol_agua_real_l' => is_numeric($row['vol_agua_real_l'] ?? null) ? $row['vol_agua_real_l'] : null,
                        'adiciones_reales'=> ($row['adiciones_reales'] ?? '') !== '' ? $row['adiciones_reales'] : null,
                        'notas'           => ($row['notas']           ?? '') !== '' ? $row['notas']           : null,
                    ]);
                    if ($affected === 0) {
                        Log::warning('[guardarCoccion] 0 filas actualizadas para paso', [
                            'lote_id' => $lote->id,
                            'row_id'  => $row['id'] ?? null,
                        ]);
                    }
                }
            }
            if (isset($data['boil_pasos'])) {
                foreach ($data['boil_pasos'] as $row) {
                    $lote->boilPasos()->where('id', $row['id'])->update([
                        'hora'              => $row['hora']              ?? null,
                        'completado'        => $row['completado']        ?? false,
                        'timestamp_adicion' => $row['timestamp_adicion'] ?? null,
                        'ingrediente_real'  => $row['ingrediente_real']  ?? null,
                        't_transcu_real'    => $row['t_transcu_real']    ?? null,
                        'cantidad_real'     => $row['cantidad_real']     ?? null,
                        'plato_real'        => $row['plato_real']        ?? null,
                        'vol_real_l'        => $row['vol_real_l']        ?? null,
                        'notas'             => $row['notas']             ?? null,
                    ]);
                }
            }

            // Avanzar estado solo cuando se guarda la última cocción
            if ($lote->estado === 'coccion' && $coccionNumero >= ($lote->num_cocciones ?? 1)) {
                $lote->update(['estado' => 'fermentacion']);
            }
        });

        return response()->json(['ok' => true, 'estado' => $lote->fresh()->estado]);
    }

    public function guardarFiltracion(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'vol_bbt_real'                => 'nullable|numeric|min:0',
            'og_bbt'                      => 'nullable|numeric',
            'temp_transfer'               => 'nullable|numeric',
            'num_corridas'                => 'nullable|integer|min:1',
            'notas'                       => 'nullable|string',
            'corridas'                    => 'array',
            'corridas.*.vol_litros'       => 'nullable|numeric|min:0',
            'corridas.*.vol_inicial'      => 'nullable|numeric|min:0',
            'corridas.*.vol_final'        => 'nullable|numeric|min:0',
            'corridas.*.tierra_blanca'    => 'nullable|numeric|min:0',
            'corridas.*.tierra_roja'      => 'nullable|numeric|min:0',
            'corridas.*.densidad'         => 'nullable|numeric',
            'corridas.*.hora'             => 'nullable|string|max:8',
            'corridas.*.timestamp_inicio' => 'nullable|string|max:20',
            'corridas.*.notas'            => 'nullable|string',
        ]);

        DB::connection('compras')->transaction(function () use ($lote, $data) {
            $lote->filtracion()->updateOrCreate(
                ['brew_lote_id' => $lote->id],
                collect($data)->except('corridas')->toArray()
            );

            if (isset($data['corridas'])) {
                $lote->filtracionCorridas()->delete();
                foreach ($data['corridas'] as $i => $row) {
                    $lote->filtracionCorridas()->create(array_merge(
                        collect($row)->only([
                            'vol_litros', 'vol_inicial', 'vol_final',
                            'tierra_blanca', 'tierra_roja',
                            'densidad', 'hora', 'timestamp_inicio', 'notas',
                        ])->toArray(),
                        ['numero_corrida' => $i + 1]
                    ));
                }
            }

            if ($lote->estado === 'filtracion') {
                $lote->update(['estado' => 'llenado']);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function guardarFermentacion(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'fecha_pitch'           => 'nullable|date',
            'temp_pitch'            => 'nullable|numeric',
            'og_pitch'              => 'nullable|numeric',
            'vol_pitch'             => 'nullable|numeric',
            'levadura_nombre'       => 'nullable|string|max:100',
            'levadura_cantidad_g'   => 'nullable|numeric',
            'levadura_vol_pitch_ml' => 'nullable|numeric|min:0',
            'levadura_lote_id'      => 'nullable|exists:compras.brew_levadura_lotes,id',
            'notas'                 => 'nullable|string',
            'drest_inicio_dia'      => 'nullable|integer|min:1',
            'drest_temp'            => 'nullable|numeric',
            'drest_resultado'       => 'nullable|string|max:500',
            'pitch_tiempo_min'      => 'nullable|integer|min:0',
            'pitch_hora_inicio'     => 'nullable|string|max:8',
            'pitch_hora_fin'        => 'nullable|string|max:8',
        ]);

        // Si no viene fecha_pitch, usar la fecha actual en El Salvador (UTC-6)
        if (empty($data['fecha_pitch'])) {
            $data['fecha_pitch'] = now()->subHours(6)->toDateString();
        }

        $lote->fermentacion()->updateOrCreate(
            ['brew_lote_id' => $lote->id],
            collect($data)->except(['levadura_lote_id', 'levadura_vol_pitch_ml'])->toArray()
        );

        // Registrar pitch en inventario de levadura si se seleccionó un lote
        $levLoteId = $data['levadura_lote_id'] ?? null;
        if ($levLoteId) {
            $levLote = BrewLevaduraLote::find($levLoteId);
            if ($levLote) {
                $volPitchMl = $data['levadura_vol_pitch_ml'] ?? $data['levadura_cantidad_g'] ?? null;
                $costoEstimado = null;
                if ($levLote->precio_total_usd && $levLote->vol_total_ml && $volPitchMl) {
                    $costoEstimado = round(
                        ((float) $volPitchMl / (float) $levLote->vol_total_ml) * (float) $levLote->precio_total_usd,
                        4
                    );
                }
                // Actualizar o crear el pitch de este lote cervecero
                BrewLevaduraPitch::updateOrCreate(
                    ['brew_levadura_lote_id' => $levLote->id, 'brew_lote_id' => $lote->id],
                    [
                        'fecha'               => $data['fecha_pitch'],
                        'vol_pitch_ml'        => $volPitchMl,
                        'og_pitch'            => $data['og_pitch'] ?? null,
                        'temp_pitch'          => $data['temp_pitch'] ?? null,
                        'costo_estimado_usd'  => $costoEstimado,
                    ]
                );
            }
        }

        if ($lote->estado === 'fermentacion') {
            $lote->update(['estado' => 'seguimiento']);
        }

        return response()->json(['ok' => true]);
    }

    public function guardarSeguimiento(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'dias'                    => 'required|array',
            'dias.*.dia'              => 'required|integer|min:1',
            'dias.*.fecha'            => 'required|date',
            'dias.*.gravedad'         => 'nullable|numeric',
            'dias.*.temp'             => 'nullable|numeric',
            'dias.*.ph'               => 'nullable|numeric',
            'dias.*.gravedad_obj'     => 'nullable|numeric',
            'dias.*.temp_obj'         => 'nullable|numeric',
            'dias.*.ph_obj'           => 'nullable|numeric',
            'dias.*.accion_ajuste'    => 'nullable|string|max:1000',
            'dias.*.notas'            => 'nullable|string',
            'cerrar_seguimiento'      => 'boolean',
        ]);

        $cerrar = $request->boolean('cerrar_seguimiento', false);

        DB::connection('compras')->transaction(function () use ($lote, $data, $cerrar) {
            foreach ($data['dias'] as $dia) {
                $lote->fermSeguimiento()->updateOrCreate(
                    ['brew_lote_id' => $lote->id, 'dia' => $dia['dia']],
                    collect($dia)->only([
                        'dia', 'fecha', 'gravedad', 'temp', 'ph',
                        'gravedad_obj', 'temp_obj', 'ph_obj', 'accion_ajuste', 'notas',
                    ])->toArray()
                );
            }
            if ($lote->estado === 'seguimiento' && $cerrar) {
                $lote->update(['estado' => 'filtracion']);
            }
        });

        return response()->json(['ok' => true, 'estado' => $lote->fresh()->estado]);
    }

    public function guardarLlenado(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            // ── Nuevo: corridas multi-run ──────────────────────────────────
            'botellas_corridas'                        => 'nullable|array',
            'botellas_corridas.*.fecha'                => 'nullable|date',
            'botellas_corridas.*.bbt_vol_inicio'       => 'nullable|numeric|min:0',
            'botellas_corridas.*.bbt_vol_fin'          => 'nullable|numeric|min:0',
            'botellas_corridas.*.botellas_peracético'  => 'nullable|integer|min:0',
            'botellas_corridas.*.botellas_buenas'      => 'nullable|integer|min:0',
            'botellas_corridas.*.bajo_nivel'           => 'nullable|integer|min:0',
            'botellas_corridas.*.derrame'              => 'nullable|integer|min:0',
            'botellas_corridas.*.vol_llenado_l'        => 'nullable|numeric|min:0',
            'botellas_corridas.*.eficiencia'           => 'nullable|numeric',
            'botellas_corridas.*.cajas'                => 'nullable|integer|min:0',
            'botellas_corridas.*.fg_real'              => 'nullable|numeric',
            'botellas_corridas.*.co2_vol'              => 'nullable|numeric',
            'botellas_corridas.*.notas'                => 'nullable|string',
            'barriles_corridas'                        => 'nullable|array',
            'barriles_corridas.*.fecha'                => 'nullable|date',
            'barriles_corridas.*.bbt_vol_inicio'       => 'nullable|numeric|min:0',
            'barriles_corridas.*.bbt_vol_fin'          => 'nullable|numeric|min:0',
            'barriles_corridas.*.barriles_6th'         => 'nullable|integer|min:0',
            'barriles_corridas.*.barriles_half'        => 'nullable|integer|min:0',
            'barriles_corridas.*.derrame'              => 'nullable|numeric|min:0',
            'barriles_corridas.*.eficiencia'           => 'nullable|numeric',
            'barriles_corridas.*.fg_real'              => 'nullable|numeric',
            'barriles_corridas.*.co2_psi'              => 'nullable|numeric',
            'barriles_corridas.*.notas'                => 'nullable|string',
            // ── Legado: registro único (backward compat) ───────────────────
            'botellas'                                 => 'nullable|array',
            'barriles'                                 => 'nullable|array',
            // ── Control de flujo ───────────────────────────────────────────
            'finalizar'                                => 'nullable|boolean',
        ]);

        DB::connection('compras')->transaction(function () use ($lote, $data) {

            // ── Botellas corridas ──────────────────────────────────────────
            if (isset($data['botellas_corridas'])) {
                $lote->llenadoBotellasCorridas()->delete();
                $totalBuenas = 0;
                $firstFg = null; $firstCo2 = null;
                $firstFecha = null; $firstVolInicio = null; $lastVolFin = null;

                foreach ($data['botellas_corridas'] as $i => $corrida) {
                    $bbtIni   = isset($corrida['bbt_vol_inicio']) ? (float) $corrida['bbt_vol_inicio'] : null;
                    $bbtFin   = isset($corrida['bbt_vol_fin'])    ? (float) $corrida['bbt_vol_fin']    : null;
                    $buenas   = (int) ($corrida['botellas_buenas'] ?? 0);
                    $volUtil  = ($bbtIni !== null && $bbtFin !== null && $bbtIni > $bbtFin) ? round($bbtIni - $bbtFin, 2) : null;
                    $efBot    = ($volUtil !== null && $volUtil > 0 && $buenas > 0)
                                ? round(($buenas * 0.33) / $volUtil, 4) : null;

                    $lote->llenadoBotellasCorridas()->create(array_merge(
                        collect($corrida)->only([
                            'fecha', 'bbt_vol_inicio', 'bbt_vol_fin',
                            'botellas_peracético',
                            'botellas_buenas', 'bajo_nivel', 'derrame',
                            'cajas', 'fg_real', 'co2_vol', 'notas',
                        ])->toArray(),
                        [
                            'numero_corrida' => $i + 1,
                            'vol_llenado_l'  => $volUtil,
                            'eficiencia'     => $efBot,
                        ]
                    ));
                    $totalBuenas += (int) ($corrida['botellas_buenas'] ?? 0);
                    if ($i === 0) {
                        $firstFg        = $corrida['fg_real'] ?? null;
                        $firstCo2       = $corrida['co2_vol'] ?? null;
                        $firstFecha     = $corrida['fecha'] ?? null;
                        $firstVolInicio = $corrida['bbt_vol_inicio'] ?? null;
                    }
                    $lastVolFin = $corrida['bbt_vol_fin'] ?? null;
                }

                // Actualizar tabla legacy para compatibilidad con reporte
                $lote->llenadoBotellas()->updateOrCreate(
                    ['brew_lote_id' => $lote->id],
                    [
                        'fecha'          => $firstFecha ?? now()->toDateString(),
                        'botellas_buenas'=> $totalBuenas,
                        'vol_inicio'     => $firstVolInicio,
                        'vol_fin'        => $lastVolFin,
                        'fg_real'        => $firstFg,
                        'co2_vol'        => $firstCo2,
                    ]
                );
            } elseif (!empty($data['botellas'])) {
                $lote->llenadoBotellas()->updateOrCreate(
                    ['brew_lote_id' => $lote->id],
                    $data['botellas']
                );
            }

            // ── Barriles corridas ──────────────────────────────────────────
            if (isset($data['barriles_corridas'])) {
                $lote->llenadoBarrilesCorridas()->delete();
                $totalSixth = 0; $totalHalf = 0; $firstFecha = null;
                $firstFg = null; $firstPsi = null;

                foreach ($data['barriles_corridas'] as $i => $corrida) {
                    $bbtIni  = isset($corrida['bbt_vol_inicio']) ? (float) $corrida['bbt_vol_inicio'] : null;
                    $bbtFin  = isset($corrida['bbt_vol_fin'])    ? (float) $corrida['bbt_vol_fin']    : null;
                    $b6th    = (int) ($corrida['barriles_6th']  ?? 0);
                    $bHalf   = (int) ($corrida['barriles_half'] ?? 0);
                    $volLlen = ($b6th > 0 || $bHalf > 0) ? round($b6th * 19.8 + $bHalf * 58.7, 2) : null;
                    $volUtil = ($bbtIni !== null && $bbtFin !== null && $bbtIni > $bbtFin) ? round($bbtIni - $bbtFin, 2) : null;
                    $efBar   = ($volUtil !== null && $volUtil > 0 && $volLlen !== null && $volLlen > 0)
                                ? round($volLlen / $volUtil, 4) : null;

                    $lote->llenadoBarrilesCorridas()->create(array_merge(
                        collect($corrida)->only([
                            'fecha', 'bbt_vol_inicio', 'bbt_vol_fin',
                            'barriles_6th', 'barriles_half', 'derrame',
                            'fg_real', 'co2_psi', 'notas',
                        ])->toArray(),
                        [
                            'numero_corrida' => $i + 1,
                            'eficiencia'     => $efBar,
                        ]
                    ));
                    $totalSixth += (int) ($corrida['barriles_6th'] ?? 0);
                    $totalHalf  += (int) ($corrida['barriles_half'] ?? 0);
                    if ($i === 0) {
                        $firstFecha = $corrida['fecha'] ?? null;
                        $firstFg    = $corrida['fg_real'] ?? null;
                        $firstPsi   = $corrida['co2_psi'] ?? null;
                    }
                }

                $volTotal = $totalSixth * 19.8 + $totalHalf * 58.7;
                $lote->llenadoBarriles()->updateOrCreate(
                    ['brew_lote_id' => $lote->id],
                    [
                        'fecha'               => $firstFecha ?? now()->toDateString(),
                        'barriles_6th'        => $totalSixth,
                        'barriles_half'       => $totalHalf,
                        'vol_total_barriles'  => $volTotal,
                        'fg_real'             => $firstFg,
                        'co2_psi'             => $firstPsi,
                    ]
                );
            } elseif (!empty($data['barriles'])) {
                $lote->llenadoBarriles()->updateOrCreate(
                    ['brew_lote_id' => $lote->id],
                    $data['barriles']
                );
            }

            if ($data['finalizar'] ?? false) {
                $lote->update(['estado' => 'completo']);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function reporte($id)
    {
        $lote = BrewLote::with([
            'receta', 'cocciones', 'filtracion', 'filtracionCorridas', 'fermentacion',
            'fermSeguimiento', 'llenadoBotellas', 'llenadoBarriles',
            'llenadoBotellasCorridas', 'llenadoBarrilesCorridas',
        ])->findOrFail($id);

        return $this->calcularReporte($lote);
    }

    // ─── Cálculo de eficiencias ───────────────────────────────────────────────

    private function calcularReporte(BrewLote $lote): array
    {
        $cocciones = $lote->relationLoaded('cocciones')
            ? $lote->cocciones
            : $lote->cocciones()->get();
        $filtrCorridas = $lote->relationLoaded('filtracionCorridas')
            ? $lote->filtracionCorridas
            : $lote->filtracionCorridas()->get();
        $filtr    = $lote->filtracion;
        $botellas = $lote->llenadoBotellas;
        $barriles = $lote->llenadoBarriles;

        // Volúmenes reales — suma de todas las cocciones
        $volPreboil  = $cocciones->sum(fn($c) => (float) ($c->vol_preboil_real  ?? 0));
        $volPostboil = $cocciones->sum(fn($c) => (float) ($c->vol_postboil_real ?? 0));
        // Vol. BBT = suma de lo realmente recibido en BBT (corridas vol_final); fallback a vol_bbt_real
        $volBbtCorridas = $filtrCorridas->sum(fn($c) => (float) ($c->vol_final ?? 0));
        $volBbt = $volBbtCorridas > 0 ? $volBbtCorridas : (float) ($filtr->vol_bbt_real ?? 0);

        // Llenado — volumen desde tablas legacy (resumen multi-corrida)
        $volBotellas = 0;
        $volBarriles = 0;
        if ($botellas) {
            $volBotellas = ($botellas->botellas_buenas ?? 0) * 0.330;
        }
        if ($barriles) {
            $volBarriles = (($barriles->barriles_6th ?? 0) * 19.8)
                         + (($barriles->barriles_half ?? 0) * 58.7);
        }
        $volTotal = $volBotellas + $volBarriles;

        // Eficiencias de proceso (%)
        $ef_coccion    = ($volPreboil > 0  && $volPostboil > 0) ? ($volPostboil / $volPreboil * 100)  : null;
        $ef_filtracion = ($volPostboil > 0 && $volBbt > 0)      ? ($volBbt / $volPostboil * 100)      : null;
        $ef_total      = ($volPreboil > 0  && $volTotal > 0)    ? ($volTotal / $volPreboil * 100)     : null;

        // Eficiencias de envasado — separadas por tipo y total
        $ef_envasado_botellas = ($volBbt > 0 && $volBotellas > 0) ? ($volBotellas / $volBbt * 100) : null;
        $ef_envasado_barriles = ($volBbt > 0 && $volBarriles > 0) ? ($volBarriles / $volBbt * 100) : null;
        $ef_envasado_total    = ($volBbt > 0 && $volTotal > 0)    ? ($volTotal    / $volBbt * 100) : null;

        // Eficiencia de barriles por corrida (volumen llenado / volumen BBT consumido)
        $eficiencias_barriles_corridas = [];
        $barrilesCorridasRel = $lote->relationLoaded('llenadoBarrilesCorridas')
            ? $lote->llenadoBarrilesCorridas
            : $lote->llenadoBarrilesCorridas()->get();
        foreach ($barrilesCorridasRel as $corrida) {
            $volRun    = ($corrida->barriles_6th ?? 0) * 19.8 + ($corrida->barriles_half ?? 0) * 58.7;
            $volUsado  = ($corrida->bbt_vol_inicio ?? 0) - ($corrida->bbt_vol_fin ?? 0);
            $eficiencias_barriles_corridas[] = [
                'numero_corrida' => $corrida->numero_corrida,
                'vol_barriles'   => round($volRun, 2),
                'vol_bbt_usado'  => round($volUsado, 2),
                'eficiencia'     => ($volUsado > 0) ? round($volRun / $volUsado * 100, 1) : null,
            ];
        }

        // Rendimiento de embotellado (botellas buenas / litro neto usado en llenado)
        $rend_botellas = null;
        if ($botellas && ($botellas->vol_inicio ?? 0) > 0) {
            $litrosNetos = ($botellas->vol_inicio - ($botellas->vol_fin ?? 0)) * 1000 / 330;
            $rend_botellas = $litrosNetos > 0
                ? round(($botellas->botellas_buenas ?? 0) / $litrosNetos * 100, 1)
                : null;
        }

        // ABV calculado desde OG/FG reales
        $coccion1 = $cocciones->first();
        $og       = (float) ($lote->fermentacion->og_pitch ?? $coccion1?->og_real ?? 0);
        $fg       = (float) ($botellas->fg_real ?? $barriles->fg_real ?? 0);
        $abv_real = ($og > 0 && $fg > 0) ? round(($og - $fg) * 131.25, 2) : null;

        return [
            'vol_preboil'               => $volPreboil,
            'vol_postboil'              => $volPostboil,
            'vol_bbt'                   => $volBbt,
            'vol_botellas'              => round($volBotellas, 2),
            'vol_barriles'              => round($volBarriles, 2),
            'vol_total'                 => round($volTotal, 2),
            'ef_coccion'                => $ef_coccion    ? round($ef_coccion, 1)    : null,
            'ef_filtracion'             => $ef_filtracion ? round($ef_filtracion, 1) : null,
            'ef_envasado_botellas'      => $ef_envasado_botellas ? round($ef_envasado_botellas, 1) : null,
            'ef_envasado_barriles'      => $ef_envasado_barriles ? round($ef_envasado_barriles, 1) : null,
            'ef_envasado_total'         => $ef_envasado_total    ? round($ef_envasado_total, 1)    : null,
            'ef_llenado'                => $ef_envasado_total    ? round($ef_envasado_total, 1)    : null, // alias backward compat
            'ef_total'                  => $ef_total      ? round($ef_total, 1)      : null,
            'eficiencias_barriles_corridas' => $eficiencias_barriles_corridas,
            'rend_botellas'             => $rend_botellas,
            'abv_real'                  => $abv_real,
            'og_real'                   => $og ?: null,
            'fg_real'                   => $fg ?: null,
        ];
    }

    // ─── Pitches adicionales de levadura ─────────────────────────────────────

    public function storeAdicionLevadura(Request $request, $id)
    {
        $lote = BrewLote::findOrFail($id);
        $data = $request->validate([
            'fecha'                 => 'required|date',
            'tipo'                  => 'required|in:seca,repitch,liquida',
            'levadura_nombre'       => 'required|string|max:120',
            'cantidad'              => 'nullable|numeric|min:0',
            'unidad'                => 'nullable|string|max:10',
            'brew_levadura_lote_id' => 'nullable|exists:compras.brew_levadura_lotes,id',
            'motivo'                => 'nullable|string|max:1000',
            'notas'                 => 'nullable|string|max:1000',
        ]);

        $adicion = BrewLoteFermPitchAdicional::create(array_merge($data, [
            'brew_lote_id' => $lote->id,
            'unidad'       => $data['unidad'] ?? 'g',
        ]));

        return response()->json($adicion, 201);
    }

    public function destroyAdicionLevadura($id, $pid)
    {
        $adicion = BrewLoteFermPitchAdicional::where('brew_lote_id', $id)->findOrFail($pid);
        $adicion->delete();
        return response()->json(['ok' => true]);
    }

    // ─── Siguiente código de lote automático ─────────────────────────────────

    public function siguienteCodigo(Request $request)
    {
        $recetaId = $request->query('receta_id');
        $planta   = $request->query('planta', 'sivar');

        $plantaCod = $planta === 'zr' ? 'ZR' : 'SV';
        $yymm      = now()->setTimezone('America/El_Salvador')->format('ym');

        $prefijo = null;
        if ($recetaId) {
            $receta = BrewReceta::find($recetaId);
            if ($receta) {
                // Generar abreviatura de 4 letras del nombre de cerveza
                $palabras = preg_split('/\s+/', strtoupper(preg_replace('/[^a-zA-Z\s]/', '', $receta->nombre)));
                if (count($palabras) === 1) {
                    $prefijo = substr($palabras[0], 0, 4);
                } else {
                    $prefijo = collect($palabras)->map(fn($p) => substr($p, 0, 2))->implode('');
                    $prefijo = substr($prefijo, 0, 4);
                }
            }
        }
        $prefijo = $prefijo ?? 'BREW';

        // Buscar el último número correlativo del mes actual para esta cerveza+planta
        $patron = "CAD-{$prefijo}-{$yymm}-";
        $ultimo = DB::connection('compras')
            ->table('brew_lotes')
            ->where('codigo_lote', 'like', $patron . '%')
            ->orderBy('codigo_lote', 'desc')
            ->value('codigo_lote');

        $seq = 1;
        if ($ultimo) {
            $partes = explode('-', $ultimo);
            $seq = (int) end($partes) + 1;
        }

        return response()->json([
            'codigo' => sprintf('CAD-%s-%s-%02d', $prefijo, $yymm, $seq),
        ]);
    }

    // ─── Empleados activos de una planta ─────────────────────────────────────

    public function empleadosPlanta(Request $request)
    {
        $planta = $request->query('planta', 'sivar');
        // Los codigos de departamento: PROD_SV = Planta Sivar, PROD_ZR = Planta ZR
        $codigoDpto = $planta === 'zr' ? 'PROD_ZR' : 'PROD_SV';

        try {
            $dpto = DB::connection('pgsql')
                ->table('departamentos')
                ->where('codigo', $codigoDpto)
                ->where('activo', true)
                ->first();

            if (!$dpto) {
                return response()->json([]);
            }

            $ids = DB::connection('pgsql')
                ->table('empleados')
                ->where('departamento_id', $dpto->id)
                ->where('activo', true)
                ->pluck('id')
                ->toArray();

            // Incluir también al jefe del departamento aunque no esté asignado al depto
            if ($dpto->jefe_empleado_id && !in_array($dpto->jefe_empleado_id, $ids)) {
                $ids[] = $dpto->jefe_empleado_id;
            }

            $empleados = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('id', $ids)
                ->where('activo', true)
                ->select('id', 'nombres', 'apellidos')
                ->orderBy('nombres')
                ->get()
                ->map(fn($e) => [
                    'id'     => $e->id,
                    'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                ]);

            return response()->json($empleados);
        } catch (\Exception $e) {
            return response()->json([]);
        }
    }

    // ─── Estadísticas de producción ──────────────────────────────────────────

    public function estadisticas(Request $request)
    {
        $query = BrewLote::with([
                'receta:id,nombre,estilo',
                'cocciones',
                'filtracion',
                'fermentacion',
                'fermSeguimiento',
                'llenadoBotellas',
                'llenadoBarriles',
                'llenadoBotellasCorridas',
                'llenadoBarrilesCorridas',
            ])
            ->orderBy('fecha_coccion', 'desc');

        if ($request->filled('desde'))  $query->whereDate('fecha_coccion', '>=', $request->desde);
        if ($request->filled('hasta'))  $query->whereDate('fecha_coccion', '<=', $request->hasta);
        if ($request->filled('estado')) $query->where('estado', $request->estado);
        if ($request->filled('planta')) $query->where('planta',  $request->planta);

        $lotes = $query->get();

        // ── Métricas por lote ──────────────────────────────────────────────
        // Volúmenes guardados en Litros; 1 HL = 100 L
        $lotes->each(function ($l) {
            $volBrewL = $l->cocciones->sum('vol_postboil_real');
            $volBbtL  = $l->filtracion?->vol_bbt_real;

            $l->_ef_filtro  = ($volBrewL > 0 && $volBbtL > 0)
                ? round($volBbtL / $volBrewL, 4) : null;
            $l->_vol_brew_hl = $volBrewL > 0 ? round($volBrewL / 100, 2) : null;
            $l->_vol_bbt_hl  = $volBbtL  > 0 ? round($volBbtL  / 100, 2) : null;

            $botBuenas = $l->llenadoBotellas?->botellas_buenas ?? 0;
            $botRotas  = $l->llenadoBotellas?->botellas_rotas  ?? 0;
            $totBot    = $botBuenas + $botRotas;
            $l->_calidad_bot = $totBot > 0 ? round($botBuenas / $totBot, 4) : null;

            // HL producidos: botellas (0.33 L/bot) + barriles
            $botHL    = $botBuenas * 0.33 / 100;
            $barrilHL = ($l->llenadoBarriles?->vol_total_barriles ?? 0) / 100;
            $l->_vol_prod_hl = round($botHL + $barrilHL, 2);

            // Días en fermentación: conteo de días con registro en ferm_seguimiento
            $diasRegistrados = $l->fermSeguimiento->count();
            $l->_dias_ferm = $diasRegistrados > 0 ? $diasRegistrados : null;

            // Eficiencia Botella:
            // 1. corridas con eficiencia guardada (fracción 0-1)
            // 2. corridas sin eficiencia → usa bbt_ini - bbt_fin por corrida
            // 3. legacy → usa (vol_inicio - vol_fin) = vol consumido para botellas
            $corrBot = $l->llenadoBotellasCorridas->whereNotNull('eficiencia');
            if ($corrBot->count()) {
                $l->_ef_botella = round($corrBot->avg('eficiencia'), 4);
            } else {
                $volConsBot = $l->llenadoBotellasCorridas
                    ->filter(fn($c) => ($c->bbt_vol_inicio ?? 0) > ($c->bbt_vol_fin ?? 0))
                    ->sum(fn($c) => $c->bbt_vol_inicio - $c->bbt_vol_fin);

                if ($volConsBot <= 0 && ($l->llenadoBotellas?->vol_inicio ?? 0) > 0) {
                    $volFin     = (float) ($l->llenadoBotellas->vol_fin ?? 0);
                    $volConsBot = $volFin > 0
                        ? ($l->llenadoBotellas->vol_inicio - $volFin)
                        : $l->llenadoBotellas->vol_inicio;
                }
                $botBuenas = (int) ($l->llenadoBotellas?->botellas_buenas ?? 0);
                $l->_ef_botella = ($volConsBot > 0 && $botBuenas > 0)
                    ? round(min(($botBuenas * 0.33) / $volConsBot, 1.0), 4)
                    : null;
            }

            // Eficiencia Barril:
            // 1. corridas con eficiencia guardada (fracción 0-1)
            // 2. corridas sin eficiencia → usa bbt_ini - bbt_fin por corrida
            // 3. legacy → usa vol_fin de botellas (lo que quedó para barriles); sino vol_bbt_real
            $corrBarril = $l->llenadoBarrilesCorridas->whereNotNull('eficiencia');
            if ($corrBarril->count()) {
                $l->_ef_barril = round($corrBarril->avg('eficiencia'), 4);
            } else {
                $volConsBar = $l->llenadoBarrilesCorridas
                    ->filter(fn($c) => ($c->bbt_vol_inicio ?? 0) > ($c->bbt_vol_fin ?? 0))
                    ->sum(fn($c) => $c->bbt_vol_inicio - $c->bbt_vol_fin);

                if ($volConsBar <= 0) {
                    $volFinBot  = (float) ($l->llenadoBotellas?->vol_fin ?? 0);
                    $volConsBar = $volFinBot > 0 ? $volFinBot : $volBbtL;
                }
                $volTotBar = (float) ($l->llenadoBarriles?->vol_total_barriles ?? 0);
                $l->_ef_barril = ($volConsBar > 0 && $volTotBar > 0)
                    ? round(min($volTotBar / $volConsBar, 1.0), 4)
                    : null;
            }

            // Eficiencia Planta: vol producido / vol brew (pérdidas totales)
            $l->_ef_planta = ($volBrewL > 0 && $l->_vol_prod_hl > 0)
                ? round(($l->_vol_prod_hl * 100) / $volBrewL, 4) : null;
        });

        // ── KPIs globales ─────────────────────────────────────────────────────
        // Excluye lotes con datos de cocción incompletos (ef_filtro/planta >110%)
        // para que los outliers no distorsionen el promedio del card
        $conFiltro  = $lotes->filter(fn($l) => $l->_ef_filtro  !== null && $l->_ef_filtro  <= 1.1);
        $conCalidad = $lotes->filter(fn($l) => $l->_calidad_bot !== null);
        $conDias    = $lotes->filter(fn($l) => $l->_dias_ferm   !== null);
        $conBarril  = $lotes->filter(fn($l) => $l->_ef_barril   !== null);
        $conBotella = $lotes->filter(fn($l) => $l->_ef_botella  !== null);
        $conPlanta  = $lotes->filter(fn($l) => $l->_ef_planta   !== null && $l->_ef_planta  <= 1.1);

        // ── Tendencia mensual ───────────────────────────────────────────────
        $tendencia = $lotes->groupBy(fn($l) => substr($l->fecha_coccion ?? '', 0, 7))
            ->map(function ($g, $mes) {
                $cf  = $g->filter(fn($l) => $l->_ef_filtro  !== null && $l->_ef_filtro  <= 1.1);
                $cc  = $g->filter(fn($l) => $l->_calidad_bot !== null);
                $cb  = $g->filter(fn($l) => $l->_ef_barril  !== null);
                $cbt = $g->filter(fn($l) => $l->_ef_botella !== null);
                $cp  = $g->filter(fn($l) => $l->_ef_planta  !== null && $l->_ef_planta  <= 1.1);
                return [
                    'mes'          => $mes,
                    'lotes'        => $g->count(),
                    'vol_prod_hl'  => round($g->sum('_vol_prod_hl'), 1),
                    'ef_filtro'    => $cf->count()  ? round($cf->avg('_ef_filtro')  * 100, 1) : null,
                    'ef_barril'    => $cb->count()  ? round($cb->avg('_ef_barril')  * 100, 1) : null,
                    'ef_botella'   => $cbt->count() ? round($cbt->avg('_ef_botella') * 100, 1) : null,
                    'ef_planta'    => $cp->count()  ? round($cp->avg('_ef_planta')  * 100, 1) : null,
                    'calidad_bot'  => $cc->count()  ? round($cc->avg('_calidad_bot') * 100, 1) : null,
                ];
            })
            ->sortBy('mes')
            ->values();

        // ── Por cerveza (enriquecido) ────────────────────────────────────────
        $porCerveza = $lotes->groupBy('receta.nombre')->map(function ($g, $nombre) {
            $cf  = $g->filter(fn($l) => $l->_ef_filtro  !== null && $l->_ef_filtro  <= 1.1);
            $cc  = $g->filter(fn($l) => $l->_calidad_bot !== null);
            $cb  = $g->filter(fn($l) => $l->_ef_barril  !== null);
            $cbt = $g->filter(fn($l) => $l->_ef_botella !== null);
            $cp  = $g->filter(fn($l) => $l->_ef_planta  !== null && $l->_ef_planta  <= 1.1);
            return [
                'nombre'      => $nombre ?? '—',
                'totalLotes'  => $g->count(),
                'completados' => $g->where('estado', 'completo')->count(),
                'vol_prod_hl' => round($g->sum('_vol_prod_hl'), 1),
                'ef_filtro'   => $cf->count()  ? round($cf->avg('_ef_filtro')  * 100, 1) : null,
                'ef_barril'   => $cb->count()  ? round($cb->avg('_ef_barril')  * 100, 1) : null,
                'ef_botella'  => $cbt->count() ? round($cbt->avg('_ef_botella') * 100, 1) : null,
                'ef_planta'   => $cp->count()  ? round($cp->avg('_ef_planta')  * 100, 1) : null,
                'calidad_bot' => $cc->count()  ? round($cc->avg('_calidad_bot') * 100, 1) : null,
            ];
        })->sortByDesc('vol_prod_hl')->values();

        // ── Por mes (básico — retrocompat) ───────────────────────────────────
        $porMes = $tendencia->map(fn($t) => ['mes' => $t['mes'], 'lotes' => $t['lotes']]);

        // ── Estados ─────────────────────────────────────────────────────────
        $estados = $lotes->groupBy('estado')
            ->map(fn($g, $k) => ['estado' => $k, 'count' => $g->count()])
            ->values();

        // ── Por planta ───────────────────────────────────────────────────────
        $porPlanta = $lotes->groupBy(fn($l) => $l->planta ?? 'sivar')
            ->map(fn($g, $k) => ['planta' => $k, 'count' => $g->count()])
            ->values();

        // ── Últimos 30 lotes con eficiencias y detalle llenado ──────────────
        $resumenLotes = $lotes->take(30)->map(fn($l) => [
            'codigo_lote'        => $l->codigo_lote,
            'cerveza'            => $l->receta?->nombre ?? '—',
            'fecha'              => $l->fecha_coccion,
            'estado'             => $l->estado,
            'planta'             => $l->planta ?? 'sivar',
            'vol_brew_hl'        => $l->_vol_brew_hl,
            'vol_bbt_hl'         => $l->_vol_bbt_hl,
            'ef_filtro'          => $l->_ef_filtro  !== null ? round($l->_ef_filtro  * 100, 1) : null,
            'ef_barril'          => $l->_ef_barril  !== null ? round($l->_ef_barril  * 100, 1) : null,
            'ef_botella'         => $l->_ef_botella !== null ? round($l->_ef_botella * 100, 1) : null,
            'ef_planta'          => $l->_ef_planta  !== null ? round($l->_ef_planta  * 100, 1) : null,
            'calidad_bot'        => $l->_calidad_bot !== null ? round($l->_calidad_bot * 100, 1) : null,
            'vol_prod_hl'        => $l->_vol_prod_hl ?: null,
            'dias_ferm'          => $l->_dias_ferm,
            // Detalle botellas
            'botellas_buenas'    => $l->llenadoBotellas?->botellas_buenas,
            'botellas_rotas'     => $l->llenadoBotellas?->botellas_rotas,
            'vol_inicio_bot'     => $l->llenadoBotellas?->vol_inicio,
            'vol_fin_bot'        => $l->llenadoBotellas?->vol_fin,
            'fg_real_bot'        => $l->llenadoBotellas?->fg_real,
            'co2_vol'            => $l->llenadoBotellas?->co2_vol,
            // Detalle barriles
            'barriles_6th'       => $l->llenadoBarriles?->barriles_6th,
            'barriles_half'      => $l->llenadoBarriles?->barriles_half,
            'vol_total_barriles' => $l->llenadoBarriles?->vol_total_barriles,
            'fg_real_bar'        => $l->llenadoBarriles?->fg_real,
        ])->values();

        return response()->json([
            'total_lotes'         => $lotes->count(),
            'en_proceso'          => $lotes->where('estado', '!=', 'completo')->count(),
            'completados'         => $lotes->where('estado', 'completo')->count(),
            'vol_total_hl'        => round($lotes->sum('_vol_prod_hl'), 1),
            'ef_filtro_prom'      => $conFiltro->count()
                                        ? round($conFiltro->avg('_ef_filtro')  * 100, 1) : null,
            'ef_barril_prom'      => $conBarril->count()
                                        ? round($conBarril->avg('_ef_barril')  * 100, 1) : null,
            'ef_botella_prom'     => $conBotella->count()
                                        ? round($conBotella->avg('_ef_botella') * 100, 1) : null,
            'ef_planta_prom'      => $conPlanta->count()
                                        ? round($conPlanta->avg('_ef_planta')  * 100, 1) : null,
            'calidad_bot_prom'    => $conCalidad->count()
                                        ? round($conCalidad->avg('_calidad_bot') * 100, 1) : null,
            'dias_ferm_prom'      => $conDias->count()
                                        ? round($conDias->avg('_dias_ferm'), 1) : null,
            'por_cerveza'         => $porCerveza,
            'por_mes'             => $porMes,
            'tendencia'           => $tendencia,
            'estados'             => $estados,
            'por_planta'          => $porPlanta,
            'resumen_lotes'       => $resumenLotes,
        ]);
    }
}

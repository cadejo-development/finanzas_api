<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use App\Models\BrewKpiCatalog;
use App\Models\BrewKpiRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BrewKpiController extends Controller
{
    // ── Catálogo de estilos ───────────────────────────────────────────────────

    // GET /brew/kpi/catalog
    public function catalogIndex()
    {
        return response()->json(BrewKpiCatalog::orderBy('name')->get());
    }

    // POST /brew/kpi/catalog
    public function catalogStore(Request $request)
    {
        $data = $request->validate([
            'code'        => 'required|string|max:10|unique:compras.brew_kpi_catalog,code',
            'name'        => 'required|string|max:100|unique:compras.brew_kpi_catalog,name',
            'og_expected' => 'nullable|numeric|min:0',
            'fg_expected' => 'nullable|numeric|min:0',
            'ph_expected' => 'nullable|numeric|min:0|max:14',
        ]);

        return response()->json(BrewKpiCatalog::create($data), 201);
    }

    // PUT /brew/kpi/catalog/{id}
    public function catalogUpdate(Request $request, $id)
    {
        $item = BrewKpiCatalog::findOrFail($id);

        $data = $request->validate([
            'code'        => 'sometimes|string|max:10|unique:compras.brew_kpi_catalog,code,' . $id,
            'name'        => 'sometimes|string|max:100|unique:compras.brew_kpi_catalog,name,' . $id,
            'og_expected' => 'nullable|numeric|min:0',
            'fg_expected' => 'nullable|numeric|min:0',
            'ph_expected' => 'nullable|numeric|min:0|max:14',
        ]);

        $item->update($data);

        return response()->json($item);
    }

    // DELETE /brew/kpi/catalog/{id}
    public function catalogDestroy($id)
    {
        BrewKpiCatalog::findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }

    // ── Registros KPI ─────────────────────────────────────────────────────────

    // GET /brew/kpi/records
    public function index(Request $request)
    {
        $q = BrewKpiRecord::query();

        if ($request->year) {
            $years = is_array($request->year) ? $request->year : explode(',', $request->year);
            $q->whereIn('year', $years);
        }
        if ($request->exit_month) {
            $months = is_array($request->exit_month) ? $request->exit_month : explode(',', $request->exit_month);
            $q->whereIn('exit_month', $months);
        }
        if ($request->style) {
            $styles = is_array($request->style) ? $request->style : explode(',', $request->style);
            $q->whereIn('style', $styles);
        }
        if ($request->yeast) {
            $yeasts = is_array($request->yeast) ? $request->yeast : explode(',', $request->yeast);
            $q->whereIn('yeast', $yeasts);
        }

        return response()->json($q->orderBy('year')->orderByRaw("ARRAY_POSITION(ARRAY['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'], exit_month)")->orderBy('lot_code')->get());
    }

    // POST /brew/kpi/records
    public function store(Request $request)
    {
        $data = $request->validate([
            'brew_lote_id' => 'nullable|integer|exists:compras.brew_lotes,id',
            'lot_code'     => 'required|string|max:50',
            'year'         => 'required|integer|min:2020|max:2100',
            'exit_month'   => 'nullable|string|max:20',
            'style'        => 'required|string|max:100',
            'yeast'        => 'nullable|string|max:50',
            'og'           => 'nullable|numeric',
            'og_expected'  => 'nullable|numeric',
            'fg'           => 'nullable|numeric',
            'fg_expected'  => 'nullable|numeric',
            'ph'           => 'nullable|numeric',
            'ph_expected'  => 'nullable|numeric',
            'tasting'      => 'nullable|numeric|min:0|max:10',
            'attenuation'  => 'nullable|numeric',
            'abv'          => 'nullable|numeric',
        ]);

        $data = array_merge($data, $this->calcScores($data));

        return response()->json(BrewKpiRecord::create($data), 201);
    }

    // PUT /brew/kpi/records/{id}
    public function update(Request $request, $id)
    {
        $record = BrewKpiRecord::findOrFail($id);

        $data = $request->validate([
            'brew_lote_id' => 'nullable|integer|exists:compras.brew_lotes,id',
            'lot_code'     => 'sometimes|string|max:50',
            'year'         => 'sometimes|integer|min:2020|max:2100',
            'exit_month'   => 'nullable|string|max:20',
            'style'        => 'sometimes|string|max:100',
            'yeast'        => 'nullable|string|max:50',
            'og'           => 'nullable|numeric',
            'og_expected'  => 'nullable|numeric',
            'fg'           => 'nullable|numeric',
            'fg_expected'  => 'nullable|numeric',
            'ph'           => 'nullable|numeric',
            'ph_expected'  => 'nullable|numeric',
            'tasting'      => 'nullable|numeric|min:0|max:10',
            'attenuation'  => 'nullable|numeric',
            'abv'          => 'nullable|numeric',
        ]);

        $merged = array_merge($record->toArray(), $data);
        $data   = array_merge($data, $this->calcScores($merged));

        $record->update($data);

        return response()->json($record->fresh());
    }

    // DELETE /brew/kpi/records/{id}
    public function destroy($id)
    {
        BrewKpiRecord::findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }

    // POST /brew/kpi/records/bulk  — importar lote semilla (desde frontend localStorage)
    public function bulkStore(Request $request)
    {
        $rows = $request->validate(['records' => 'required|array|max:500'])['records'];

        $created = 0;
        DB::connection('compras')->transaction(function () use ($rows, &$created) {
            foreach ($rows as $row) {
                $data = [
                    'lot_code'    => $row['lot'] ?? ($row['lot_code'] ?? ''),
                    'year'        => (int)($row['year'] ?? date('Y')),
                    'exit_month'  => $row['exitMonth'] ?? ($row['exit_month'] ?? null),
                    'style'       => $row['style'] ?? '',
                    'yeast'       => $row['yeast'] ?? null,
                    'og'          => isset($row['og']) ? (float)$row['og'] : null,
                    'og_expected' => isset($row['ogExpected']) ? (float)$row['ogExpected'] : (isset($row['og_expected']) ? (float)$row['og_expected'] : null),
                    'fg'          => isset($row['fg']) ? (float)$row['fg'] : null,
                    'fg_expected' => isset($row['fgExpected']) ? (float)$row['fgExpected'] : (isset($row['fg_expected']) ? (float)$row['fg_expected'] : null),
                    'ph'          => isset($row['ph']) ? (float)$row['ph'] : null,
                    'ph_expected' => isset($row['phExpected']) ? (float)$row['phExpected'] : (isset($row['ph_expected']) ? (float)$row['ph_expected'] : null),
                    'tasting'     => isset($row['tasting']) ? (float)$row['tasting'] : null,
                    'attenuation' => isset($row['attenuation']) ? (float)$row['attenuation'] : null,
                    'abv'         => isset($row['abv']) ? (float)$row['abv'] : null,
                    'score_og'    => isset($row['scoreOg']) ? (float)$row['scoreOg'] : (isset($row['score_og']) ? (float)$row['score_og'] : null),
                    'score_fg'    => isset($row['scoreFg']) ? (float)$row['scoreFg'] : (isset($row['score_fg']) ? (float)$row['score_fg'] : null),
                    'score_ph'    => isset($row['scorePh']) ? (float)$row['scorePh'] : (isset($row['score_ph']) ? (float)$row['score_ph'] : null),
                    'score_tasting' => isset($row['scoreTasting']) ? (float)$row['scoreTasting'] : (isset($row['score_tasting']) ? (float)$row['score_tasting'] : null),
                    'total'       => isset($row['total']) ? (float)$row['total'] : null,
                ];

                if (!$data['lot_code'] || !$data['style']) continue;

                // Recalcular si faltan puntajes
                if ($data['score_og'] === null) {
                    $data = array_merge($data, $this->calcScores($data));
                } else {
                    $data['total'] ??= round(
                        ($data['score_og'] ?? 0) + ($data['score_fg'] ?? 0) +
                        ($data['score_ph'] ?? 0) + ($data['score_tasting'] ?? 0), 2
                    );
                }

                BrewKpiRecord::create($data);
                $created++;
            }
        });

        return response()->json(['created' => $created]);
    }

    // ── Lógica de puntaje ─────────────────────────────────────────────────────

    private function calcScores(array $data): array
    {
        $scoreOg      = $this->gravityScore($data['og'] ?? null, $data['og_expected'] ?? null, 0.2);
        $scoreFg      = $this->gravityScore($data['fg'] ?? null, $data['fg_expected'] ?? null, 0.3);
        $scorePh      = $this->phScore($data['ph'] ?? null, $data['ph_expected'] ?? null);
        $scoreTasting = $this->tastingScore($data['tasting'] ?? null);

        return [
            'score_og'      => $scoreOg,
            'score_fg'      => $scoreFg,
            'score_ph'      => $scorePh,
            'score_tasting' => $scoreTasting,
            'total'         => round(($scoreOg ?? 0) + ($scoreFg ?? 0) + ($scorePh ?? 0) + ($scoreTasting ?? 0), 2),
        ];
    }

    private function gravityScore($actual, $expected, float $weight): ?float
    {
        if ($actual === null || $expected === null) return null;
        $dev = abs((float)$actual - (float)$expected);
        if ($dev <= 0.00001)      $note = 10;
        elseif ($dev <= 0.10001)  $note = 8;
        elseif ($dev <= 0.20001)  $note = 6;
        else                      $note = 0;
        return round($note * $weight, 2);
    }

    private function phScore($actual, $expected): ?float
    {
        if ($actual === null || $expected === null) return null;
        return abs((float)$actual - (float)$expected) <= 0.20001 ? 2.0 : 0.0;
    }

    private function tastingScore($tasting): ?float
    {
        if ($tasting === null) return null;
        $v = (float)$tasting;
        if ($v >= 8) return 3.0;
        if ($v >= 6) return 2.0;
        return 0.0;
    }
}

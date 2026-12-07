<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use App\Models\BrewMedicionDiaria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BrewMedicionesController extends Controller
{
    // GET /brew/mediciones  — historial con filtros de fecha
    public function index(Request $request)
    {
        $q = BrewMedicionDiaria::orderBy('fecha', 'desc');

        if ($request->filled('desde')) {
            $q->whereDate('fecha', '>=', $request->desde);
        }
        if ($request->filled('hasta')) {
            $q->whereDate('fecha', '<=', $request->hasta);
        }

        return $q->get();
    }

    // POST /brew/mediciones  — crea o actualiza el registro del día
    public function store(Request $request)
    {
        $request->validate(['fecha' => 'required|date']);

        $datos = $request->only([
            'fecha',
            'agua', 'diesel', 'diesel_recarga',
            'glicol_inicial', 'glicol_final', 'cuarto_frio',
            'co2_ini_t1', 'co2_ini_t2', 'co2_fin_t1', 'co2_fin_t2',
            'co2_t1_recarga', 'co2_t2_recarga',
            'ph_antes', 'ph_despues', 'cloro_antes', 'cloro_despues',
        ]);

        $datos['registrado_por'] = Auth::user()?->name ?? 'Sistema';

        $medicion = BrewMedicionDiaria::updateOrCreate(
            ['fecha' => $datos['fecha']],
            $datos
        );

        return response()->json($medicion, 201);
    }

    // DELETE /brew/mediciones/{fecha}  — elimina un día completo
    public function destroy($fecha)
    {
        $med = BrewMedicionDiaria::where('fecha', $fecha)->firstOrFail();
        $med->delete();
        return response()->json(['ok' => true]);
    }
}

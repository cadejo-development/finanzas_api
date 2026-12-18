<?php

namespace App\Http\Controllers\Api\IT;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Consulta de correos enviados (tabla email_logs). Solo lectura y solo para Informática (GEN_INF).
 */
class EmailLogsController extends Controller
{
    private function esIT(): bool
    {
        $user = Auth::user();
        if (! $user) return false;
        return DB::connection('pgsql')->table('empleados as e')
            ->join('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->where('e.user_id', $user->id)->where('e.activo', true)
            ->where('d.codigo', 'GEN_INF')->exists();
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($this->esIT(), 403, 'Solo Informática puede consultar los correos enviados.');

        $q = DB::connection('pgsql')->table('email_logs')->orderByDesc('created_at')->orderByDesc('id');

        if ($request->filled('desde'))   $q->where('created_at', '>=', $request->date('desde')->startOfDay());
        if ($request->filled('hasta'))   $q->where('created_at', '<=', $request->date('hasta')->endOfDay());
        if ($request->filled('sistema')) $q->where('sistema', $request->sistema);
        if ($request->filled('tipo'))    $q->where('tipo', $request->tipo);
        if ($request->filled('estado'))  $q->where('estado', $request->estado);
        if ($request->filled('buscar')) {
            $b = '%' . trim($request->buscar) . '%';
            $q->where(fn($w) => $w->where('destinatario', 'ilike', $b)->orWhere('asunto', 'ilike', $b)
                ->orWhere('referencia_numero', 'ilike', $b)->orWhere('enviado_por', 'ilike', $b));
        }

        $page = $q->select('id', 'created_at', 'sistema', 'tipo', 'destinatario', 'asunto', 'estado', 'error_mensaje',
                'referencia_tipo', 'referencia_id', 'referencia_numero', 'enviado_por')
            ->paginate(min((int) $request->input('per_page', 50), 200));

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function catalogos(): JsonResponse
    {
        abort_unless($this->esIT(), 403, 'Solo Informática puede consultar los correos enviados.');
        $db = DB::connection('pgsql')->table('email_logs');
        return response()->json(['success' => true, 'data' => [
            'sistemas' => (clone $db)->distinct()->orderBy('sistema')->pluck('sistema'),
            'tipos'    => (clone $db)->distinct()->orderBy('tipo')->pluck('tipo'),
        ]]);
    }
}

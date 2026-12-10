<?php

namespace App\Http\Controllers\Api\Compras;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class TipoCambioController extends Controller
{
    /**
     * GET /api/compras/tipo-cambio
     * Retorna el tipo de cambio GTQ ↔ USD en tiempo real (frankfurter.app).
     * Cachea por 1 hora para no saturar la API externa.
     */
    public function index(): JsonResponse
    {
        $data = Cache::remember('tipo_cambio_gtq_usd', 3600, function () {
            try {
                $response = Http::timeout(5)->get('https://api.frankfurter.app/latest', [
                    'from' => 'USD',
                    'to'   => 'GTQ',
                ]);

                if ($response->successful()) {
                    $json         = $response->json();
                    $gtqPerUsd    = (float) ($json['rates']['GTQ'] ?? 7.75);
                    return [
                        'gtq_per_usd' => $gtqPerUsd,
                        'usd_per_gtq' => round(1 / $gtqPerUsd, 6),
                        'fecha'       => $json['date'] ?? now()->toDateString(),
                        'fuente'      => 'frankfurter.app',
                    ];
                }
            } catch (\Throwable) {
                // fallback si la API externa falla
            }

            return [
                'gtq_per_usd' => 7.75,
                'usd_per_gtq' => round(1 / 7.75, 6),
                'fecha'       => now()->toDateString(),
                'fuente'      => 'fallback',
            ];
        });

        return response()->json(['data' => $data]);
    }
}

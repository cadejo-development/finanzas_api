<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'compras';

    public function up(): void
    {
        $exists = DB::connection('compras')
            ->table('estaciones')
            ->where('nombre', 'BAR MALCRIADA AE')
            ->where('sucursal_id', 16)
            ->exists();

        if (!$exists) {
            DB::connection('compras')->table('estaciones')->insert([
                'nombre'      => 'BAR MALCRIADA AE',
                'codigo'      => 'BAR-AE-16',
                'sucursal_id' => 16,
                'activa'      => true,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::connection('compras')
            ->table('estaciones')
            ->where('nombre', 'BAR MALCRIADA AE')
            ->where('sucursal_id', 16)
            ->delete();
    }
};

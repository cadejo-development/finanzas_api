<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection(): string
    {
        return 'rrhh';
    }

    public function up(): void
    {
        $existe = DB::connection('rrhh')
            ->table('tipos_incapacidad')
            ->where('codigo', 'ACCIDENTE_COMUN')
            ->exists();

        if (! $existe) {
            DB::connection('rrhh')->table('tipos_incapacidad')->insert([
                'codigo'     => 'ACCIDENTE_COMUN',
                'nombre'     => 'Accidente Común',
                'activo'     => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::connection('rrhh')
            ->table('tipos_incapacidad')
            ->where('codigo', 'ACCIDENTE_COMUN')
            ->delete();
    }
};

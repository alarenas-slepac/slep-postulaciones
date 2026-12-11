<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tabla = 'dotacion_sobredotacion_justificaciones';
        if (! Schema::hasColumn($tabla, 'destinos_propuestos')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->json('destinos_propuestos')->nullable());
        }
    }

    public function down(): void
    {
        // Conserva los destinos y las horas al revertir el código.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tabla = 'dotacion_sobredotacion_justificaciones';

        if (! Schema::hasColumn($tabla, 'decision')) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->string('decision', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Conserva las decisiones registradas si se revierte el código.
    }
};

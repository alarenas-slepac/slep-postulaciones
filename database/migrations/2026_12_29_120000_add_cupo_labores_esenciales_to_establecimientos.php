<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('establecimientos', 'labores_seis_cupos_2027')) {
            Schema::table('establecimientos', function (Blueprint $table): void {
                $table->boolean('labores_seis_cupos_2027')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Conservar las habilitaciones si se revierte el código del proceso.
    }
};

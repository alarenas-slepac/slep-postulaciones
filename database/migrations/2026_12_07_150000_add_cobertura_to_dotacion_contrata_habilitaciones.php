<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dotacion_contrata_habilitaciones', 'cobertura_2027')) {
            Schema::table('dotacion_contrata_habilitaciones', function (Blueprint $table): void {
                $table->json('cobertura_2027')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('dotacion_contrata_habilitaciones', 'cobertura_2027')) {
            Schema::table('dotacion_contrata_habilitaciones', function (Blueprint $table): void {
                $table->dropColumn('cobertura_2027');
            });
        }
    }
};

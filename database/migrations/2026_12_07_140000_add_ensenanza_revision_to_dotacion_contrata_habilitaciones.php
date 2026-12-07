<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLA = 'dotacion_contrata_habilitaciones';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLA, 'ensenanza_revision')) {
            Schema::table(self::TABLA, function (Blueprint $table): void {
                $table->json('ensenanza_revision')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(self::TABLA, 'ensenanza_revision')) {
            Schema::table(self::TABLA, function (Blueprint $table): void {
                $table->dropColumn('ensenanza_revision');
            });
        }
    }
};

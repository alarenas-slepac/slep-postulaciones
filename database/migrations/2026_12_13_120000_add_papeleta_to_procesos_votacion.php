<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('procesos_votacion', 'papeleta')) {
            Schema::table('procesos_votacion', function (Blueprint $table): void {
                // TEXT conserva el orden de las alternativas en MySQL.
                $table->text('papeleta')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('procesos_votacion', 'papeleta')) {
            Schema::table('procesos_votacion', fn (Blueprint $table) => $table->dropColumn('papeleta'));
        }
    }
};

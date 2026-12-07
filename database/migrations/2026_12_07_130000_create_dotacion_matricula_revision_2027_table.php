<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dotacion_matricula_revision_2027')) {
            return;
        }

        Schema::create('dotacion_matricula_revision_2027', function (Blueprint $table): void {
            $table->unsignedInteger('rbd');
            $table->string('comuna', 100);
            $table->string('equipo', 80);
            $table->string('matricula', 12);
            $table->primary('rbd', 'dot_mat_2027_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dotacion_matricula_revision_2027');
    }
};

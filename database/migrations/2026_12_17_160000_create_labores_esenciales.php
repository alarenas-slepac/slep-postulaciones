<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tabla = 'labores_esenciales';
        if (! Schema::hasTable($tabla)) {
            Schema::create($tabla, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('establecimiento_id');
                $table->unsignedSmallInteger('verano');
                $table->string('rut', 20);
                $table->string('nombre');
                $table->string('categoria', 24);
                $table->string('labor', 24);
                $table->unsignedInteger('periodo_padron');
                $table->unsignedInteger('revision');
                $table->foreignId('registrado_por')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex($tabla, 'le_ee_verano_rut_uk', 'unique')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->unique(['establecimiento_id', 'verano', 'rut'], 'le_ee_verano_rut_uk'));
        }
        if (! Schema::hasIndex($tabla, 'le_verano_labor_idx')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->index(['verano', 'labor'], 'le_verano_labor_idx'));
        }
        if (! Schema::hasIndex($tabla, 'le_usuario_idx')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->index('registrado_por', 'le_usuario_idx'));
        }

        // En MySQL cada restricción puede quedar pendiente tras una interrupción.
        $claves = collect(Schema::getForeignKeys($tabla));
        $prefijo = Schema::getConnection()->getTablePrefix();
        foreach ([
            'establecimiento_id' => ['establecimientos', 'le_ee_fk', 'restrict'],
            'registrado_por' => ['users', 'le_usuario_fk', 'set null'],
        ] as $columna => [$destino, $nombre, $borrado]) {
            if (! $claves->contains(fn ($fk) => $fk['columns'] === [$columna]
                && $fk['foreign_table'] === $prefijo.$destino && $fk['foreign_columns'] === ['id'])) {
                Schema::table($tabla, fn (Blueprint $table) => $table->foreign($columna, $nombre)
                    ->references('id')->on($destino)->onDelete($borrado));
            }
        }
    }

    public function down(): void
    {
        // Un rollback de código debe conservar las nóminas informadas.
    }
};

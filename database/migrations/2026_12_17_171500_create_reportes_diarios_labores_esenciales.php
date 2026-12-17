<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Las nóminas anteriores no tienen día asignado. No se infieren envíos a partir de ellas.
        $reportes = 'labores_esenciales_reportes';
        if (! Schema::hasTable($reportes)) {
            Schema::create($reportes, function (Blueprint $t): void {
                $t->id();
                $t->foreignId('establecimiento_id');
                $t->date('fecha');
                $t->unsignedTinyInteger('cantidad');
                $t->unsignedInteger('revision');
                $t->foreignId('registrado_por')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasIndex($reportes, 'ler_ee_fecha_uk', 'unique')) {
            Schema::table($reportes, fn (Blueprint $t) => $t->unique(['establecimiento_id', 'fecha'], 'ler_ee_fecha_uk'));
        }
        if (! Schema::hasIndex($reportes, 'ler_fecha_idx')) {
            Schema::table($reportes, fn (Blueprint $t) => $t->index('fecha', 'ler_fecha_idx'));
        }
        if (! Schema::hasIndex($reportes, 'ler_usuario_idx')) {
            Schema::table($reportes, fn (Blueprint $t) => $t->index('registrado_por', 'ler_usuario_idx'));
        }
        $this->clave($reportes, 'establecimiento_id', 'establecimientos', 'ler_ee_fk');
        $this->clave($reportes, 'registrado_por', 'users', 'ler_usuario_fk', 'set null');

        $detalle = 'labores_esenciales_diarias';
        if (! Schema::hasTable($detalle)) {
            Schema::create($detalle, function (Blueprint $t): void {
                $t->id();
                $t->foreignId('reporte_id');
                $t->string('rut', 20);
                $t->string('nombre');
                $t->string('categoria', 24);
                $t->string('labor', 24);
                $t->unsignedInteger('periodo_padron');
            });
        }
        if (! Schema::hasIndex($detalle, 'led_reporte_rut_uk', 'unique')) {
            Schema::table($detalle, fn (Blueprint $t) => $t->unique(['reporte_id', 'rut'], 'led_reporte_rut_uk'));
        }
        if (! Schema::hasIndex($detalle, 'led_labor_idx')) {
            Schema::table($detalle, fn (Blueprint $t) => $t->index('labor', 'led_labor_idx'));
        }
        $this->clave($detalle, 'reporte_id', $reportes, 'led_reporte_fk');
    }

    private function clave(string $tabla, string $columna, string $destino, string $nombre, string $borrado = 'restrict'): void
    {
        $prefijo = Schema::getConnection()->getTablePrefix();
        foreach (Schema::getForeignKeys($tabla) as $fk) {
            if ($fk['columns'] === [$columna] && $fk['foreign_table'] === $prefijo.$destino && $fk['foreign_columns'] === ['id']) {
                return;
            }
        }
        Schema::table($tabla, fn (Blueprint $t) => $t->foreign($columna, $nombre)
            ->references('id')->on($destino)->onDelete($borrado));
    }

    public function down(): void
    {
        // Conservar los envíos y sus detalles ante una reversión del código.
    }
};

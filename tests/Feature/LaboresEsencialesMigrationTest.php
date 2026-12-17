<?php

namespace Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedSecurityTestCase;

class LaboresEsencialesMigrationTest extends IsolatedSecurityTestCase
{
    private const ARCHIVO = 'migrations/2026_12_17_160000_create_labores_esenciales.php';
    private const TABLA = 'labores_esenciales';

    public function test_reanuda_un_fallo_parcial_sin_perder_asignaciones(): void
    {
        (require database_path('migrations/2026_01_23_000001_create_establecimientos_table.php'))->up();
        $migracion = require database_path(self::ARCHIVO);
        $migracion->up();
        DB::table('establecimientos')->insert(['id' => 1, 'rbd' => 99999, 'cod_estab' => 1, 'nombre_establecimiento' => 'Escuela de prueba']);
        DB::table(self::TABLA)->insert([
            'establecimiento_id' => 1, 'rut' => '99000001K', 'nombre' => 'Asistente de prueba',
            'verano' => 2027, 'labor' => 'seguridad', 'categoria' => 'Auxiliar', 'periodo_padron' => 202612, 'revision' => 1,
        ]);
        Schema::table(self::TABLA, fn (Blueprint $t) => $t->dropForeign(['registrado_por']));
        Schema::table(self::TABLA, fn (Blueprint $t) => $t->dropIndex('le_verano_labor_idx'));
        Schema::table(self::TABLA, fn (Blueprint $t) => $t->dropUnique('le_ee_verano_rut_uk'));
        $migracion->up();
        $migracion->up();

        $this->assertSame('99000001K', DB::table(self::TABLA)->sole()->rut);
        $this->assertTrue(Schema::hasIndex(self::TABLA, 'le_ee_verano_rut_uk', 'unique'));
        $this->assertTrue(Schema::hasIndex(self::TABLA, 'le_verano_labor_idx'));
        $this->assertTrue(Schema::hasIndex(self::TABLA, 'le_usuario_idx'));
        $this->assertEqualsCanonicalizing(['users', 'establecimientos'], array_column(Schema::getForeignKeys(self::TABLA), 'foreign_table'));
    }

    public function test_compila_sql_mysql_con_prefijo_y_nombres_explicitos_cortos(): void
    {
        $mysql = new MySqlConnection(null, 'sga_pruebas', 'sga_', ['driver' => 'mysql', 'prefix_indexes' => true]);
        $mysql->useDefaultSchemaGrammar();
        $sql = [];
        $compilar = function ($nombre, $definicion, bool $crear) use ($mysql, &$sql): void {
            $tabla = new Blueprint($mysql, $nombre);
            if ($crear) {
                $tabla->create();
            }
            $definicion($tabla);
            array_push($sql, ...$tabla->toSql());
        };
        Schema::shouldReceive('hasTable')->with(self::TABLA)->andReturn(false);
        Schema::shouldReceive('hasIndex')->times(3)->andReturn(false);
        Schema::shouldReceive('getForeignKeys')->with(self::TABLA)->andReturn([]);
        Schema::shouldReceive('getConnection')->andReturn($mysql);
        Schema::shouldReceive('create')->once()->andReturnUsing(fn ($nombre, $def) => $compilar($nombre, $def, true));
        Schema::shouldReceive('table')->times(5)->andReturnUsing(fn ($nombre, $def) => $compilar($nombre, $def, false));
        (require database_path(self::ARCHIVO))->up();

        $this->assertCount(6, $sql);
        $ddl = implode("\n", $sql);
        foreach (['sga_labores_esenciales', 'le_ee_verano_rut_uk', 'le_verano_labor_idx', 'le_usuario_idx',
            'le_ee_fk', 'le_usuario_fk', 'sga_establecimientos', 'sga_users'] as $nombre) {
            $this->assertStringContainsString($nombre, $ddl);
        }
        preg_match_all('/\x60([^\x60]+)\x60/', $ddl, $identificadores);
        foreach ($identificadores[1] as $identificador) {
            $this->assertLessThanOrEqual(64, strlen($identificador));
        }
    }
}

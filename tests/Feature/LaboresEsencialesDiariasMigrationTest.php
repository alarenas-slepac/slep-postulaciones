<?php

namespace Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedSecurityTestCase;

class LaboresEsencialesDiariasMigrationTest extends IsolatedSecurityTestCase
{
    private const ARCHIVO = 'migrations/2026_12_17_171500_create_reportes_diarios_labores_esenciales.php';
    private const REPORTES = 'labores_esenciales_reportes';
    private const DETALLE = 'labores_esenciales_diarias';

    public function test_recupera_indices_y_claves_sin_reemplazar_envios_ni_personas(): void
    {
        (require database_path('migrations/2026_01_23_000001_create_establecimientos_table.php'))->up();
        $migracion = require database_path(self::ARCHIVO);
        $migracion->up();
        DB::table('establecimientos')->insert(['id' => 1, 'rbd' => 99999, 'cod_estab' => 1, 'nombre_establecimiento' => 'Escuela de prueba']);
        DB::table(self::REPORTES)->insert([
            ['id' => 1, 'establecimiento_id' => 1, 'fecha' => '2027-01-01', 'cantidad' => 0, 'revision' => 1],
            ['id' => 2, 'establecimiento_id' => 1, 'fecha' => '2027-01-02', 'cantidad' => 1, 'revision' => 2],
        ]);
        DB::table(self::DETALLE)->insert([
            'reporte_id' => 2, 'rut' => '99000001K', 'nombre' => 'Asistente de prueba',
            'labor' => 'seguridad', 'categoria' => 'Auxiliar', 'periodo_padron' => 202612,
        ]);
        Schema::table(self::REPORTES, fn (Blueprint $t) => $t->dropForeign(['registrado_por']));
        Schema::table(self::REPORTES, fn (Blueprint $t) => $t->dropIndex('ler_fecha_idx'));
        Schema::table(self::DETALLE, fn (Blueprint $t) => $t->dropForeign(['reporte_id']));
        Schema::table(self::DETALLE, fn (Blueprint $t) => $t->dropUnique('led_reporte_rut_uk'));
        $migracion->up();
        $migracion->up();

        $this->assertSame([0, 1], DB::table(self::REPORTES)->orderBy('id')->pluck('cantidad')->all());
        $this->assertSame('99000001K', DB::table(self::DETALLE)->sole()->rut);
        $this->assertTrue(Schema::hasIndex(self::REPORTES, 'ler_ee_fecha_uk', 'unique'));
        $this->assertTrue(Schema::hasIndex(self::REPORTES, 'ler_fecha_idx'));
        $this->assertTrue(Schema::hasIndex(self::REPORTES, 'ler_usuario_idx'));
        $this->assertTrue(Schema::hasIndex(self::DETALLE, 'led_reporte_rut_uk', 'unique'));
        $this->assertTrue(Schema::hasIndex(self::DETALLE, 'led_labor_idx'));
        $this->assertEqualsCanonicalizing(['users', 'establecimientos'], array_column(Schema::getForeignKeys(self::REPORTES), 'foreign_table'));
        $this->assertSame([self::REPORTES], array_column(Schema::getForeignKeys(self::DETALLE), 'foreign_table'));
    }

    public function test_compila_los_identificadores_mysql_con_prefijo_y_los_limita_a_64_caracteres(): void
    {
        $pdo = \Mockery::mock(\PDO::class);
        $pdo->shouldReceive('getAttribute')->with(\PDO::ATTR_SERVER_VERSION)->andReturn('8.4.3');
        $mysql = new MySqlConnection($pdo, 'sga_pruebas', 'sga_', ['driver' => 'mysql', 'prefix_indexes' => true]);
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
        Schema::shouldReceive('hasTable')->twice()->andReturn(false);
        Schema::shouldReceive('hasIndex')->times(5)->andReturn(false);
        Schema::shouldReceive('getForeignKeys')->times(3)->andReturn([]);
        Schema::shouldReceive('getConnection')->andReturn($mysql);
        Schema::shouldReceive('create')->twice()->andReturnUsing(fn ($nombre, $def) => $compilar($nombre, $def, true));
        Schema::shouldReceive('table')->times(8)->andReturnUsing(fn ($nombre, $def) => $compilar($nombre, $def, false));
        (require database_path(self::ARCHIVO))->up();

        $this->assertCount(10, $sql);
        $ddl = implode("\n", $sql);
        foreach (['sga_'.self::REPORTES, 'sga_'.self::DETALLE, 'ler_ee_fecha_uk', 'ler_fecha_idx', 'ler_usuario_idx',
            'ler_ee_fk', 'ler_usuario_fk', 'led_reporte_rut_uk', 'led_labor_idx', 'led_reporte_fk'] as $nombre) {
            $this->assertStringContainsString($nombre, $ddl);
        }
        preg_match_all('/\x60([^\x60]+)\x60/', $ddl, $identificadores);
        foreach ($identificadores[1] as $identificador) {
            $this->assertLessThanOrEqual(64, strlen($identificador));
        }
    }
}

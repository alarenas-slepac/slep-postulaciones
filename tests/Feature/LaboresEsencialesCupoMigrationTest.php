<?php

namespace Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedSecurityTestCase;

class LaboresEsencialesCupoMigrationTest extends IsolatedSecurityTestCase
{
    private const ARCHIVO = 'migrations/2026_12_29_120000_add_cupo_labores_esenciales_to_establecimientos.php';

    public function test_por_defecto_no_amplia_cupos_y_al_reintentar_conserva_la_seleccion(): void
    {
        (require database_path('migrations/2026_01_23_000001_create_establecimientos_table.php'))->up();
        DB::table('establecimientos')->insert(['cod_estab' => 1, 'rbd' => 99991, 'nombre_establecimiento' => 'Liceo de prueba']);
        $migracion = require database_path(self::ARCHIVO);
        $migracion->up();
        $this->assertDatabaseHas('establecimientos', ['rbd' => 99991, 'labores_seis_cupos_2027' => false]);
        DB::table('establecimientos')->where('rbd', 99991)->update(['labores_seis_cupos_2027' => true]);
        $migracion->up();
        $this->assertDatabaseHas('establecimientos', ['rbd' => 99991, 'labores_seis_cupos_2027' => true]);
    }

    public function test_mysql_agrega_una_sola_columna_con_identificadores_cortos(): void
    {
        $mysql = new MySqlConnection(\Mockery::mock(\PDO::class), 'sga_pruebas', 'sga_', ['driver' => 'mysql']);
        $mysql->useDefaultSchemaGrammar();
        Schema::shouldReceive('hasColumn')->once()->with('establecimientos', 'labores_seis_cupos_2027')->andReturn(false);
        Schema::shouldReceive('table')->once()->andReturnUsing(function ($nombre, $definicion) use ($mysql): void {
            $tabla = new Blueprint($mysql, $nombre);
            $definicion($tabla);
            $sql = $tabla->toSql();
            $this->assertCount(1, $sql);
            $this->assertStringContainsString('alter table `sga_establecimientos` add `labores_seis_cupos_2027`', $sql[0]);
            preg_match_all('/\x60([^\x60]+)\x60/', $sql[0], $identificadores);
            foreach ($identificadores[1] as $identificador) {
                $this->assertLessThanOrEqual(64, strlen($identificador));
            }
        });
        (require database_path(self::ARCHIVO))->up();
    }
}

<?php

namespace Tests\Feature;

use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionDocenteDistribucion;
use App\Models\DotacionNoRenovacion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Models\User;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Services\Dotacion\DotacionRevisionService;
use App\Services\Dotacion\DotacionVacanteCobertura2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionDisposicionCupos;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IsolatedSecurityTestCase;

class DotacionDisposicionTest extends IsolatedSecurityTestCase
{
    private Establecimiento $origen;
    private Establecimiento $destino;
    private array $fuentes = [];
    private array $necesidades = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Estas pruebas cambian explícitamente fuentes sintéticas entre lecturas.
        config(['dotacion_disposicion.cache_seconds' => 0]);
        foreach (['2026_01_23_000001_create_establecimientos_table.php',
            '2026_09_28_140000_create_dotacion_contrata_habilitaciones_table.php',
            '2026_09_29_190000_create_dotacion_sobredotacion_justificaciones_table.php',
            '2026_10_13_200000_add_dotacion_no_renovaciones.php',
            '2026_11_06_170000_create_dotacion_docente_distribuciones_table.php',
            '2026_11_06_170100_create_dotacion_establecimiento_revisiones_table.php',
            '2026_12_07_130000_create_dotacion_matricula_revision_2027_table.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::create('modules', fn (Blueprint $t) => [$t->id(), $t->string('key')]);
        $this->origen = Establecimiento::create(['rbd' => 99990, 'cod_estab' => 'SYNTHETIC-1', 'nombre_establecimiento' => 'Origen sintético']);
        $this->destino = Establecimiento::create(['rbd' => 99991, 'cod_estab' => 'SYNTHETIC-2', 'nombre_establecimiento' => 'Destino sintético']);
        $this->actingAs($this->testUser(1, 3))->withSession(['active_role' => 'admin']);
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2028, auth()->id());
        }
        $this->fuentes = [$this->fila()];
        $this->necesidades[$this->destino->id] = $this->referenciasCupo();
        $mock = \Mockery::mock(DotacionDisposicionDatos::class);
        $mock->shouldReceive('datos')->andReturnUsing(function ($ee, $anio): array {
            return ['filas' => collect($this->fuentes)->where('origen_id', $ee->id)->where('anio', $anio)->values(),
                'necesidades' => $this->necesidades[$ee->id] ?? array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), ['cupos' => 0, 'contrata' => 0, 'horas' => 0, 'personas' => 0])];
        });
        $mock->shouldReceive('referenciasDestino')->andReturnUsing(fn ($ee, $anio) => $this->necesidades[$ee->id]
            ?? array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), ['cupos' => 0, 'contrata' => 0, 'horas' => 0, 'personas' => 0]));
        $this->app->instance(DotacionDisposicionDatos::class, $mock);
        // Aislar la vista nueva de las tablas de menú ajenas a esta funcionalidad.
        $path = Storage::disk('local')->path('disposicion-vistas');
        File::ensureDirectoryExists($path.'/layouts');
        File::put($path.'/layouts/app.blade.php', '<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width, initial-scale=1">@stack("styles")</head><body>@yield("content")</body></html>');
        View::getFinder()->prependLocation($path);
        $this->withoutVite();
    }

    private function fila(array $cambios = []): array
    {
        return array_replace(['anio' => 2028, 'origen_id' => $this->origen->id, 'rut' => '99000001K', 'bloque' => 'plan_estudio',
            'tipo_horas' => 'titular', 'nombre' => 'Docente sintético', 'titulo' => 'Pedagogía sintética', 'funcion' => 'DOCENTE',
            'prelacion' => '4. Titular Acceso, Inicial, Temprano', 'prioridad' => 4, 'tramo' => 'Inicial', 'fecha_antiguedad' => '2010-01-01',
            'contrato' => 44, 'horas' => 20.0, 'tipo' => 'Supresión parcial', 'justificacion' => 'Fundamento sintético completo.',
            'estado_justificacion' => 'Vigente', 'situacion' => 'Propuesta en revisión', 'fuente' => 'sobredotacion', 'fuente_id' => null,
            'rbd' => $this->origen->rbd, 'establecimiento' => $this->origen->nombre_establecimiento], $cambios);
    }

    private function payload(array $cambios = []): array
    {
        return array_replace(array_intersect_key($this->fila(), array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas'])),
            ['destino_id' => $this->destino->id, 'destino_cupo' => $this->claveCupo(), 'horas' => '12.25', 'solicitud_uuid' => (string) Str::uuid(), 'observacion' => 'Distribución sintética.'], $cambios);
    }

    private function claveCupo(string $bloque = 'plan_estudio', string $persona = 'VACANTE_1'): string
    {
        return DotacionDisposicionCupos::clave($bloque, 'cupos', $persona);
    }

    private function referenciasCupo(float $horas = 44, string $bloque = 'plan_estudio', string $persona = 'VACANTE_1'): array
    {
        $refs = array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), ['detalles' => []]);
        $refs[$bloque]['detalles'][] = ['persona' => $persona, 'nombre' => 'Cupo sintético #1', 'tipo' => 'cupos',
            'titulo' => 'Pedagogía sintética', 'horas' => $horas, 'niveles' => [$bloque === 'pie' ? 'pie' : 'basica'], 'area' => 'Área sintética'];
        return DotacionDisposicionDatos::filtrarReferenciasDestino($refs);
    }

    private function url(string $accion = 'store', array $params = []): string
    {
        return route('admin.dotacion-establecimiento.disposicion.'.$accion, $params);
    }

    public function test_tablas_3_y_6_concilian_supresion_titular_y_destinaciones_en_todos_los_bloques(): void
    {
        $this->get($this->url('revision-2027', ['vista' => 'justificados', 'establecimiento_id' => $this->destino->id]))
            ->assertOk()->assertSee('Tabla 3 · Supresiones titulares')->assertSee('Tabla 6 · Destinaciones')->assertSee('Info Funcionario (docente)');
        $this->origen->update(['comuna' => 'Comuna origen']);
        $this->destino->update(['comuna' => 'Comuna destino']);
        $otro = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'SYNTHETIC-3', 'nombre_establecimiento' => 'Otro destino', 'comuna' => 'Otra comuna']);
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'horas' => 20, 'justificacion' => '=Texto literal']),
            $this->fila(['anio' => 2027, 'bloque' => 'parvularia', 'horas' => 3.5, 'justificacion' => 'Ajuste adicional']),
            $this->fila(['anio' => 2027, 'tipo_horas' => 'contrata', 'horas' => 2, 'justificacion' => 'No renovación']),
            $this->fila(['anio' => 2027, 'bloque' => 'pie', 'horas' => 12, 'tipo' => 'Destinación',
                'destinos_propuestos' => [
                    ['id' => $this->destino->id, 'nombre' => 'Destino', 'horas' => 7],
                    ['id' => $otro->id, 'nombre' => 'Otro', 'horas' => 5],
                ]]),
            $this->fila(['anio' => 2027, 'rut' => '99000002K', 'horas' => 44]),
            $this->fila(['anio' => 2027, 'rut' => '99000003K', 'nombre' => 'Por definir', 'tipo' => 'Destinación', 'horas' => 4]),
        ];
        foreach ([[0, 4, null], [3, 2, null], [3, 5, now()]] as [$indice, $horas, $anulada]) {
            $fuente = $this->fuentes[$indice];
            DotacionDocenteDistribucion::create(['solicitud_uuid' => (string) Str::uuid(), 'anio' => 2027,
                'origen_id' => $this->origen->id, 'destino_id' => $this->destino->id, 'docente_rut_normalizado' => $fuente['rut'],
                'bloque' => $fuente['bloque'], 'tipo_horas' => $fuente['tipo_horas'], 'horas' => $horas, 'antecedente' => $fuente,
                'observacion' => $anulada ? 'Distribución anulada' : 'Motivo de destinación', 'anulada_at' => $anulada]);
        }
        $leer = function (int $tabla, array $filtros = []) {
            $nombre = $tabla === 3 ? 'tabla_3_supresiones_titulares_2027.xlsx' : 'tabla_6_destinaciones_2027.xlsx';
            $respuesta = $this->get($this->url('revision-2027', $filtros + ['vista' => 'justificados', 'tabla' => $tabla,
                'bloque' => 'pie', 'page' => 99, 'comuna' => 'Comuna origen']))->assertOk()->assertDownload($nombre);
            Storage::disk('local')->put($nombre, $respuesta->streamedContent());
            return IOFactory::load(Storage::disk('local')->path($nombre))->getActiveSheet();
        };
        $tres = $leer(3);
        $this->assertSame('H', $tres->getHighestDataColumn());
        $this->assertSame(4, $tres->getHighestDataRow());
        $ajustes = collect($tres->rangeToArray('A3:H4'))->keyBy(4);
        $this->assertEquals(19.5, $ajustes['Supresión parcial'][5]);
        $this->assertEquals(6.5, $ajustes['Supresión parcial'][6]);
        $this->assertStringContainsString('=Texto literal', $ajustes['Supresión parcial'][7]);
        $this->assertStringNotContainsString('No renovación', $ajustes['Supresión parcial'][7]);
        $this->assertEquals(44, $ajustes['Supresión total'][5]);
        $this->assertEquals(0, $ajustes['Supresión total'][6]);
        $this->assertSame('Supresión total', $leer(3, ['supresion' => 'total'])->getCell('E3')->getValue());
        $seis = $leer(6);
        $this->assertSame('F', $seis->getHighestDataColumn());
        $destinos = collect($seis->rangeToArray('A3:F5'))->keyBy(3);
        $destino = $destinos["Destino sintético\nRBD 99991 · Comuna destino"];
        $this->assertSame("Origen sintético\nRBD 99990 · Comuna origen", $destino[2]);
        $this->assertEquals(11, $destino[4]);
        $this->assertStringContainsString('Motivo de destinación', $destino[5]);
        $this->assertStringNotContainsString('Distribución anulada', $destino[5]);
        $this->assertEquals(5, $destinos["Otro destino\nRBD 99992 · Otra comuna"][4]);
        $this->assertEquals(4, $destinos['Destino por definir'][4]);
        $this->assertSame('Sin registros para la selección.', $leer(6, ['comuna' => 'Sin resultados'])->getCell('A3')->getValue());
    }

    private function guardar(array $cambios = [])
    {
        return $this->post($this->url(), $this->payload($cambios))->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_distribuye_en_varios_destinos_y_limita_saldo_acumulado_sin_usar_horas_destino_como_tope(): void
    {
        $antes = DB::table('establecimientos')->get()->toJson();
        $this->guardar();
        $this->guardar(['horas' => '7.75']);
        $this->post($this->url(), $this->payload(['horas' => '0.01']))->assertSessionHasErrors('horas');
        $this->assertSame(2, DotacionDocenteDistribucion::count());
        $this->assertEquals(20, DotacionDocenteDistribucion::sum('horas'));
        $fila = app(DocentesDisposicionService::class)->listado(2028)->sole();
        $this->assertSame('asignado', $fila['estado']);
        $this->assertEquals(0, $fila['saldo']);
        $this->assertSame($antes, DB::table('establecimientos')->get()->toJson());
        $this->assertSame(0, DB::table('dotacion_contrata_habilitaciones')->count());
    }

    public function test_peticion_repetida_es_idempotente_y_cambio_de_payload_con_mismo_uuid_se_rechaza(): void
    {
        $p = $this->payload();
        $this->post($this->url(), $p)->assertRedirect();
        $this->post($this->url(), $p)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($this->url(), array_replace($p, ['horas' => 1]))->assertStatus(409);
        $this->assertSame(1, DotacionDocenteDistribucion::count());
    }

    public function test_corrige_con_nueva_version_y_anula_con_historial_restituyendo_saldo(): void
    {
        $this->guardar(); $anterior = DotacionDocenteDistribucion::sole();
        $p = $this->payload(['horas' => 10, 'motivo_correccion' => 'Ajuste sintético de la distribución.']);
        $this->put($this->url('update', [$anterior->id]), $p)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($anterior->fresh()->anulada_at);
        $nuevo = DotacionDocenteDistribucion::whereNull('anulada_at')->sole();
        $this->assertSame($anterior->id, $nuevo->reemplaza_id);
        $this->post($this->url('anular', [$nuevo->id]), ['anio' => 2028, 'motivo' => 'Anulación sintética debidamente fundada.'])->assertRedirect();
        $this->assertSame(2, DotacionDocenteDistribucion::count());
        $this->assertSame(0, DotacionDocenteDistribucion::whereNull('anulada_at')->count());
        $this->assertEquals(20, app(DocentesDisposicionService::class)->listado(2028)->sole()['saldo']);
        $this->assertSame(auth()->id(), $nuevo->fresh()->anulada_by);
    }

    public function test_cambio_de_origen_se_detecta_conserva_snapshot_y_permite_regularizar(): void
    {
        $this->guardar(); $r = DotacionDocenteDistribucion::sole();
        $this->fuentes[0]['horas'] = 5;
        $fila = app(DocentesDisposicionService::class)->listado(2028)->sole();
        $this->assertSame('regularizar', $fila['estado']); $this->assertEquals(7.25, $fila['exceso']);
        $this->post($this->url(), $this->payload(['horas' => 1]))->assertSessionHasErrors('horas');
        $this->put($this->url('update', [$r->id]), $this->payload(['horas' => 5, 'motivo_correccion' => 'Regularización del saldo de origen.']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(20, $r->fresh()->antecedente['horas']);
        $this->assertEquals(5, DotacionDocenteDistribucion::whereNull('anulada_at')->sole()->antecedente['horas']);
    }

    public function test_origen_desaparecido_conserva_historial_y_anulacion_sin_recrear_horas(): void
    {
        $this->withoutExceptionHandling();
        $this->guardar(); $this->fuentes = [];
        $fila = app(DocentesDisposicionService::class)->listado(2028)->sole();
        $this->assertTrue($fila['sin_origen']); $this->assertEquals(0, $fila['horas']);
        $this->get($this->url('gestionar', $this->payload()))->assertOk()->assertSee('Origen sin saldo actual')->assertSee('Destinos e historial');
        $this->post($this->url('anular', [1]), ['anio' => 2028, 'motivo' => 'Origen retirado según revisión sintética.'])->assertRedirect();
        $this->assertEquals(0, app(DocentesDisposicionService::class)->listado(2028)->sole()['saldo']);
    }

    public function test_no_cruza_anos_bloques_calidades_o_docentes_por_formularios_alterados(): void
    {
        foreach ([['anio' => 2027], ['bloque' => 'pie'], ['tipo_horas' => 'contrata'], ['rut' => '99000002K']] as $c) {
            $this->post($this->url(), $this->payload($c))->assertSessionHasErrors(isset($c['anio']) ? 'origen_id' : 'horas');
        }
        $this->guardar();
        $this->post($this->url('anular', [1]), ['anio' => 2027, 'motivo' => 'Solicitud sintética de otro año.'])->assertNotFound();
        $this->put($this->url('update', [1]), $this->payload(['rut' => '99000002K', 'motivo_correccion' => 'Corrección sintética de otro docente.']))->assertStatus(409);
        $this->assertNull(DotacionDocenteDistribucion::sole()->anulada_at);
    }

    public function test_rechaza_origen_como_destino_sala_cuna_y_horas_invalidas(): void
    {
        $sala = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'SYNTHETIC-3', 'nombre_establecimiento' => 'Sala sintética', 'sala_cuna' => true]);
        foreach ([$this->origen->id, $sala->id, 999999] as $destino) {
            $this->post($this->url(), $this->payload(['destino_id' => $destino]))->assertSessionHasErrors('destino_id');
        }
        foreach (['-1', '0', '1.234', 'texto', '999999999'] as $horas) {
            $this->post($this->url(), $this->payload(['horas' => $horas]))->assertSessionHasErrors('horas');
        }
        $this->assertSame(0, DotacionDocenteDistribucion::count());
    }

    public static function rolesPermitidos(): array
    {
        return array_map(fn ($r) => [$r], DocentesDisposicionService::ROLES);
    }

    #[DataProvider('rolesPermitidos')]
    public function test_cuatro_roles_pueden_consultar_crear_corregir_y_anular(string $rol): void
    {
        if ($rol !== 'admin') {
            DB::table('roles')->insert(['id' => 20, 'name' => $rol, 'guard_name' => 'web']);
            DB::table('model_has_roles')->where('model_id', auth()->id())->update(['role_id' => 20]);
            auth()->user()->unsetRelation('roles');
        }
        $this->withSession(['active_role' => $rol]);
        $this->get($this->url('index', ['anio' => 2028]))->assertOk()->assertSee('Docentes a disposición');
        $this->guardar();
        $this->put($this->url('update', [1]), $this->payload(['horas' => 5, 'motivo_correccion' => 'Corrección sintética por rol autorizado.']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url('anular', [2]), ['anio' => 2028, 'motivo' => 'Anulación sintética por rol autorizado.'])->assertRedirect();
        $this->post(route('admin.dotacion-establecimiento.revision.finalizar', $this->origen->id), ['anio' => 2026, 'confirmacion' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $revision = \App\Models\DotacionEstablecimientoRevision::where('anio', 2026)->sole();
        $this->post(route('admin.dotacion-establecimiento.revision.reabrir', $this->origen->id),
            ['anio' => 2026, 'revision_id' => $revision->id, 'motivo' => 'Reapertura sintética por rol autorizado.'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_denegacion_a_directivo_y_admin_con_rol_activo_no_autorizado(): void
    {
        DB::table('roles')->insert(['id' => 21, 'name' => 'funcionario_directivo_estab', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => 21, 'model_type' => User::class, 'model_id' => auth()->id()]);
        auth()->user()->unsetRelation('roles'); $this->withSession(['active_role' => 'funcionario_directivo_estab']);
        $this->get($this->url('index'))->assertForbidden();
        $this->get($this->url('revision-2027'))->assertForbidden();
        $this->patch($this->url('vacantes.ensenanza.update', [1]))->assertForbidden();
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => 1, 'grupo' => 'extension']))->assertForbidden();
        $this->post($this->url('vacantes.cobertura.store', [1]))->assertForbidden();
        $this->patch($this->url('vacantes.cobertura.update', [1, 1]))->assertForbidden();
        $this->delete($this->url('vacantes.cobertura.destroy', [1]))->assertForbidden();
        $this->getJson($this->url('contratas.cobertura.opciones', [1, str_repeat('a', 64), 'grupo' => 'destinacion']))->assertForbidden();
        $this->post($this->url('contratas.cobertura.store', [1, str_repeat('a', 64)]))->assertForbidden();
        $this->patch($this->url('contratas.cobertura.update', [1, str_repeat('a', 64), 1]))->assertForbidden();
        $this->delete($this->url('contratas.cobertura.destroy', [1, str_repeat('a', 64)]))->assertForbidden();
        $this->post($this->url('matricula.importar'))->assertForbidden();
        $this->get($this->url('gestionar', $this->payload()))->assertForbidden();
        $this->post($this->url(), $this->payload())->assertForbidden();
        $this->put($this->url('update', [1]), $this->payload())->assertForbidden();
        $this->post($this->url('anular', [1]), ['anio' => 2028, 'motivo' => 'Motivo de prueba suficientemente largo.'])->assertForbidden();
        $this->post(route('admin.dotacion-establecimiento.revision.finalizar', $this->origen->id), ['anio' => 2026, 'confirmacion' => 1])->assertForbidden();
        $this->post(route('admin.dotacion-establecimiento.revision.reabrir', $this->origen->id), ['anio' => 2028, 'revision_id' => 1, 'motivo' => 'Reapertura sintética no autorizada.'])->assertForbidden();
    }

    public function test_supervisor_plani_puede_editar_una_vacante_y_asignar_un_docente_a_disposicion(): void
    {
        $this->prepararTablasCalculo();
        (require database_path('migrations/2026_12_07_140000_add_ensenanza_revision_to_dotacion_contrata_habilitaciones.php'))->up();
        foreach ([$this->origen, $this->destino] as $establecimiento) {
            app(DotacionRevisionService::class)->finalizar($establecimiento->id, 2027, auth()->id());
        }
        $this->fuentes = [$this->fila(['anio' => 2027])];
        $cupo = DB::table('dotacion_contrata_habilitaciones')->insertGetId(['establecimiento_id' => $this->destino->id,
            'anio' => 2027, 'bloque' => 'plan_estudio', 'horas' => 25]);

        Schema::create('module_role', function (Blueprint $tabla): void {
            $tabla->unsignedBigInteger('module_id');
            $tabla->unsignedBigInteger('role_id');
        });
        $rol = DB::table('roles')->insertGetId(['name' => 'supervisor_plani', 'guard_name' => 'web']);
        $modulo = DB::table('modules')->insertGetId(['key' => 'admin.dotacion-establecimiento', 'name' => 'Dotación establecimiento']);
        DB::table('module_role')->insert(['module_id' => $modulo, 'role_id' => $rol]);
        $supervisor = $this->testUser(2, $rol);
        $this->actingAs($supervisor)->withSession(['active_role' => 'supervisor_plani']);

        $this->get(route('admin.dotacion-establecimiento.index', ['anio' => 2027]))
            ->assertOk()->assertSee('Contratas y vacantes 2027')->assertSee('Docentes a disposición');
        $this->get($this->url('revision-2027'))->assertOk()->assertSee('Horas a contrata que se mantienen');
        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'editar' => $cupo]))
            ->assertOk()->assertSee('Editar enseñanza del cupo');
        $this->patch($this->url('vacantes.ensenanza.update', [$cupo]), ['niveles' => ['basica']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dotacion_contrata_habilitaciones', ['id' => $cupo, 'ensenanza_revision' => '{"niveles":["basica"],"areas":[]}']);

        $this->get($this->url('index', ['anio' => 2027]))->assertOk()->assertSee('Asignar establecimiento');
        $this->get($this->url('gestionar', $this->fila(['anio' => 2027])))->assertOk()->assertSee('Establecimiento de destino');
        $this->guardar(['anio' => 2027]);
        $this->assertDatabaseHas('dotacion_docente_distribuciones', ['anio' => 2027,
            'destino_id' => $this->destino->id, 'created_by' => $supervisor->id]);
    }

    public function test_nomina_aplica_prelacion_global_antiguedad_y_nombre_con_filtros(): void
    {
        $this->fuentes = [
            $this->fila(['rut' => '99000001K', 'nombre' => 'Contrata sintética', 'prioridad' => 5]),
            $this->fila(['rut' => '99000002K', 'nombre' => 'Titular reciente', 'prioridad' => 3, 'fecha_antiguedad' => '2018-01-01']),
            $this->fila(['rut' => '99000003K', 'nombre' => 'Titular antigua', 'prioridad' => 3, 'fecha_antiguedad' => '2000-01-01']),
        ];
        $this->get($this->url('index', ['anio' => 2028]))->assertOk()->assertSeeInOrder(['Titular antigua', 'Titular reciente', 'Contrata sintética']);
        $this->get($this->url('index', ['anio' => 2028, 'q' => 'SIN COINCIDENCIAS']))->assertOk()->assertDontSee('Titular antigua');
        $this->get($this->url('index', ['anio' => 2028, 'q' => 'KINDER SIN COINCIDENCIAS']))->assertOk()->assertDontSee('Titular antigua');
        $this->get($this->url('index', ['anio' => 2028, 'q' => '99.000.003-K']))->assertOk()->assertSee('Titular antigua')->assertDontSee('Titular reciente');
        $this->get($this->url('index', ['anio' => 2027]))->assertOk()->assertDontSee('Titular antigua');
    }

    public function test_importa_equipos_y_filtra_ajuste_y_destinacion_por_rbd_en_2027(): void
    {
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'nombre' => 'Docente para ajuste']),
            $this->fila(['anio' => 2027, 'nombre' => 'Docente para destinación', 'origen_id' => $this->destino->id,
                'rbd' => $this->destino->rbd, 'establecimiento' => $this->destino->nombre_establecimiento]),
        ];

        $libro = new Spreadsheet;
        $libro->getActiveSheet()->setTitle('EQUIPOS')->fromArray([
            ['N°', 'COMUNA', 'RBD', 'ESTABLECIMIENTO', 'EQUIPO', null, 'MATRÍCULA', null, 'EQUIPO'],
            [1, 'Comuna sintética A', $this->origen->rbd, 'Origen sintético', 'GDP', null, '=IF(1=1,"Baja","Sube")', null, 'Otro dato'],
            [2, 'Comuna sintética B', $this->destino->rbd, 'Destino sintético', 'UATP', null, 'Se mantiene'],
        ]);
        $ruta = tempnam(sys_get_temp_dir(), 'dotacion_equipos_');
        try {
            (new Xlsx($libro))->save($ruta);
            foreach (range(1, 2) as $intento) {
                $this->post($this->url('matricula.importar'), ['archivo' => new UploadedFile($ruta, 'equipos.xlsx', null, null, true)])
                    ->assertSessionHasNoErrors()->assertRedirect($this->url('index', ['anio' => 2027]));
            }
        } finally {
            $libro->disconnectWorksheets();
            unlink($ruta);
        }

        $this->assertDatabaseCount('dotacion_matricula_revision_2027', 2);
        $this->assertDatabaseHas('dotacion_matricula_revision_2027', ['rbd' => $this->origen->rbd, 'matricula' => 'baja', 'equipo' => 'GDP']);
        $this->get($this->url('index', ['anio' => 2027, 'matricula' => 'baja', 'comuna' => 'Comuna sintética A']))
            ->assertOk()->assertSee('Docente para ajuste')->assertSee('Para revisión de ajuste')->assertDontSee('Docente para destinación');
        $this->get($this->url('index', ['anio' => 2027, 'matricula' => 'destinacion']))
            ->assertOk()->assertSee('Docente para destinación')->assertSee('Para revisión de destinación')->assertDontSee('Docente para ajuste');
    }

    public function test_nomina_de_vacantes_usa_cupos_de_2027_y_separa_los_tres_bloques(): void
    {
        $this->withoutExceptionHandling();
        $this->prepararTablasCalculo();
        $this->get($this->url('revision-2027'))->assertOk()->assertSee('Horas a contrata que se mantienen');
        $titulos = ['plan_estudio' => 'Título plan sintético', 'pie' => 'Título PIE sintético', 'parvularia' => 'Título parvularia sintético'];
        foreach ($titulos as $bloque => $titulo) {
            DB::table('dotacion_contrata_habilitaciones')->insert(['establecimiento_id' => $this->origen->id,
                'anio' => 2027, 'bloque' => $bloque, 'horas' => 25, 'titulo' => $titulo, 'funcion' => 'Función de origen']);
        }
        DB::table('dotacion_contrata_habilitaciones')->insert(['establecimiento_id' => $this->origen->id,
            'anio' => 2026, 'bloque' => 'pie', 'horas' => 20, 'titulo' => 'Cupo anterior']);

        foreach ($titulos as $bloque => $titulo) {
            $respuesta = $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'bloque' => $bloque]));
            $respuesta->assertOk()->assertSee('1 cupo(s)')->assertSee('DOCENTE')->assertSee($titulo)
                ->assertSee('Sin asignaturas ni funciones asignadas')->assertDontSee('Editar enseñanza')
                ->assertDontSee('Función de origen')->assertDontSee('Cupo anterior');
        }
    }

    private function habilitarCoberturaVacantes(): void
    {
        $this->prepararTablasCalculo();
        (require database_path('migrations/2026_12_07_150000_add_cobertura_to_dotacion_contrata_habilitaciones.php'))->up();
    }

    private function vacanteParaCobertura(float $horas, string $bloque = 'plan_estudio'): int
    {
        return DB::table('dotacion_contrata_habilitaciones')->insertGetId([
            'establecimiento_id' => $this->destino->id, 'anio' => 2027, 'bloque' => $bloque, 'horas' => $horas,
        ]);
    }

    public function test_extension_de_vacante_considera_titulares_contratas_y_tope_acumulado_en_el_slep(): void
    {
        $this->habilitarCoberturaVacantes();
        (require database_path('migrations/2026_01_30_173934_create_areas_desempeno_tables.php'))->up();
        $area = DB::table('areas_desempeno')->insertGetId(['nombre' => 'Matemática', 'estamento' => 'docente']);
        foreach ([
            [$this->destino, '99000001-K', 'Titular disponible', 'PLANTA', 18, 'Pedagogía en Educación Básica'],
            [$this->origen, '99000001-K', 'Titular disponible', 'PLANTA', 14, 'Pedagogía en Educación Básica'],
            [$this->destino, '99000002-K', 'Contrata disponible', 'CONTRATA', 30, 'Pedagogía en Educación Básica'],
            [$this->destino, '99000003-K', 'Supera el máximo', 'PLANTA', 33, 'Pedagogía en Educación Básica'],
            [$this->destino, '99000004-K', 'Educadora de párvulos', 'CONTRATA', 30, 'Pedagogía en Educación de Párvulos'],
            [$this->destino, '99000005-K', 'Docente diferencial', 'PLANTA', 30, 'Pedagogía en Educación Diferencial'],
        ] as [$ee, $rut, $nombre, $contrato, $horas, $titulo]) {
            DB::table('reemplazos_personal')->insert(['establecimiento_id' => $ee->id, 'rbd' => $ee->rbd, 'rut' => $rut,
                'nombre' => $nombre, 'tipocontrato' => $contrato, 'anio' => 2026, 'mes' => 11, 'jornada' => $horas,
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => $rut.'-'.$ee->id]);
            DB::table('declaracion_sostenedores')->insert(['rbd' => $ee->rbd, 'rut' => $rut, 'nombres' => $nombre,
                'nombre_titulo' => $titulo, 'nombre_funcion' => 'DOCENTE', 'estamento' => 'DOCENTE']);
        }
        DotacionDocenteAsignacion::create(['establecimiento_id' => $this->destino->id, 'anio' => 2027, 'estado' => 'activa',
            'docente_rut' => '99000001-K', 'docente_rut_normalizado' => '99000001K', 'docente_nombre' => 'Titular disponible',
            'tipo_asignacion' => 'plan_estudio', 'asignatura_nombre' => 'Matemática', 'horas_contrato' => 4]);
        $id = $this->vacanteParaCobertura(12);
        $otro = $this->vacanteParaCobertura(3);
        $parvularia = $this->vacanteParaCobertura(12, 'parvularia');
        $pie = $this->vacanteParaCobertura(12, 'pie');
        $this->destino->update(['comuna' => 'Comuna de destino']);
        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'asignar' => $id]))->assertOk()
            ->assertSeeInOrder(array_values(DotacionVacanteCobertura2027::GRUPOS))
            ->assertSee('data-cobertura-comuna="comuna de destino"', false)->assertDontSee('Titular disponible')->assertDontSee('Contrata disponible');
        $this->app->make(DotacionDisposicionDatos::class)->shouldNotHaveReceived('datos');
        $extension = $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension', 'comunas' => ['Comuna de destino']]))
            ->assertOk()->assertJsonPath('horas_pendientes', 1200)->assertJsonCount(3, 'opciones');
        $this->assertEqualsCanonicalizing(['Titular disponible', 'Contrata disponible', 'Supera el máximo'], array_column($extension->json('opciones'), 'nombre'));
        $this->assertStringContainsString('44 h con extensión', implode(' ', array_column($extension->json('opciones'), 'detalle')));
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'nueva']))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.horas_maximas', 1200);
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'confianza_adp']))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.opcion', 'confianza_adp');
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension', 'area' => $area]))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Titular disponible');
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension', 'area' => $area + 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('area');
        $this->app->make(DotacionDisposicionDatos::class)->shouldNotHaveReceived('datos');
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension', 'comunas' => ['Otra comuna']]))
            ->assertOk()->assertJsonCount(0, 'opciones');
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $parvularia, 'grupo' => 'extension', 'nivel' => 'parvularia']))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Educadora de párvulos');
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $pie, 'grupo' => 'extension']))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Docente diferencial');

        $opcion = hash('sha256', 'extension|99000001K');
        $this->post($this->url('vacantes.cobertura.store', [$id]), ['grupo' => 'extension', 'opcion' => $opcion, 'horas_pendientes' => 1200])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($this->url('vacantes.cobertura.store', [$otro]), ['opcion' => $opcion, 'horas_pendientes' => 300])
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->get($this->url('revision-2027', ['vista' => 'vacantes']))->assertOk()->assertSee('12 h de extensión');
        $vacantes = DB::table('dotacion_contrata_habilitaciones');
        $planAnterior = json_decode((clone $vacantes)->where('id', $id)->value('cobertura_2027'), true);
        $liberar = $this->url('vacantes.cobertura.destroy', [$id]);
        $guardar = $this->url('vacantes.cobertura.store', [$id]);
        $this->delete($liberar, ['cobertura' => $planAnterior['id']])->assertRedirect();
        $this->post($guardar, ['grupo' => 'extension', 'opcion' => $opcion, 'horas_pendientes' => 1200, 'horas' => '4.25'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $opcionParcial = hash('sha256', 'extension|99000003K');
        $segundaExtension = ['grupo' => 'extension', 'opcion' => $opcionParcial, 'horas_pendientes' => 775];
        $this->postJson($guardar, ['horas' => '7.76'] + $segundaExtension)->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->post($guardar, ['horas' => '7.75'] + $segundaExtension)->assertRedirect()->assertSessionHasNoErrors();
        $planes = json_decode((clone $vacantes)->where('id', $id)->value('cobertura_2027'), true);
        $this->assertSame([4.25, 7.75], array_column($planes, 'horas'));
        $this->delete($liberar, ['cobertura' => $planes[0]['id']])->assertRedirect();
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension']))
            ->assertOk()->assertJsonPath('horas_pendientes', 425);
        $this->assertDatabaseHas('reemplazos_personal', ['rut' => '99000001-K', 'jornada' => 18]);
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 0);
    }

    public function test_cobertura_por_destinacion_prioriza_matricula_prelacion_y_antiguedad_y_consume_el_saldo(): void
    {
        $this->habilitarCoberturaVacantes();
        (require database_path('migrations/2026_01_30_173934_create_areas_desempeno_tables.php'))->up();
        $area = DB::table('areas_desempeno')->insertGetId(['nombre' => 'Matemática', 'estamento' => 'docente']);
        $this->origen->update(['comuna' => 'San Pedro de la Paz']);
        $this->destino->update(['comuna' => 'SAN PEDRO']);
        $baja = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'COB-BAJA', 'nombre_establecimiento' => 'Origen a la baja', 'comuna' => 'STA. JUANA']);
        $sube = Establecimiento::create(['rbd' => 99993, 'cod_estab' => 'COB-SUBE', 'nombre_establecimiento' => 'Origen que sube', 'comuna' => 'Santa Juana']);
        foreach ([$this->origen, $this->destino, $baja, $sube] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        DB::table('dotacion_matricula_revision_2027')->insert([
            ['rbd' => $this->origen->rbd, 'comuna' => 'San Pedro de la Paz', 'equipo' => 'UATP', 'matricula' => 'mantiene'],
            ['rbd' => $baja->rbd, 'comuna' => 'Santa Juana', 'equipo' => 'UATP', 'matricula' => 'baja'],
            ['rbd' => $sube->rbd, 'comuna' => 'Sta Juana', 'equipo' => 'UATP', 'matricula' => 'sube'],
        ]);
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'rut' => '99000001K', 'nombre' => 'Titular antigua', 'prioridad' => 3, 'fecha_antiguedad' => '2000-01-01',
                'nivel_ensenanza' => 'basica', 'areas_ensenanza' => [['id' => $area, 'nombre' => 'Matemática']]]),
            $this->fila(['anio' => 2027, 'rut' => '99000002K', 'nombre' => 'Titular reciente', 'prioridad' => 3, 'fecha_antiguedad' => '2012-01-01']),
            $this->fila(['anio' => 2027, 'rut' => '99000003K', 'nombre' => 'Contrata con prelación posterior', 'tipo_horas' => 'contrata',
                'prioridad' => 5, 'fecha_antiguedad' => '1998-01-01']),
            $this->fila(['anio' => 2027, 'rut' => '99000004K', 'nombre' => 'Docente de matrícula a la baja', 'origen_id' => $baja->id, 'rbd' => $baja->rbd, 'prioridad' => 2]),
            $this->fila(['anio' => 2027, 'rut' => '99000005K', 'nombre' => 'Docente con saldo parcial', 'horas' => 8]),
            $this->fila(['anio' => 2027, 'rut' => '99000006K', 'nombre' => 'Bloque diferente', 'bloque' => 'pie']),
            $this->fila(['anio' => 2027, 'rut' => '99000007K', 'nombre' => 'Justificación desactualizada', 'estado_justificacion' => 'Desactualizada']),
            $this->fila(['anio' => 2027, 'rut' => '99000008K', 'nombre' => 'Docente de matrícula que sube', 'origen_id' => $sube->id, 'rbd' => $sube->rbd,
                'prioridad' => 6, 'nivel_ensenanza' => 'basica', 'areas_ensenanza' => [['id' => $area, 'nombre' => 'Matemática']]]),
        ];
        $id = $this->vacanteParaCobertura(12);
        $otro = $this->vacanteParaCobertura(12);
        $url = fn ($grupo, $filtros = []) => $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => $grupo] + $filtros);
        $html = $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'asignar' => $id]))->assertOk()
            ->assertSee('data-cobertura-comuna="san pedro de la paz"', false)->getContent();
        $selector = Str::between($html, 'id="vacante-cobertura-comunas"', '</select>');
        $this->assertSame(1, substr_count($selector, '<option value="san pedro de la paz">San Pedro de la Paz</option>'));
        $this->assertSame(1, substr_count($selector, '<option value="santa juana">Santa Juana</option>'));
        $destinacion = $this->getJson($url('destinacion', ['comunas' => ['SAN PEDRO']]))->assertOk()->assertJsonCount(4, 'opciones');
        $this->assertSame(['Titular antigua', 'Titular reciente', 'Docente con saldo parcial', 'Contrata con prelación posterior'], array_column($destinacion->json('opciones'), 'nombre'));
        $this->assertEqualsCanonicalizing(['opcion', 'nombre', 'detalle', 'horas_maximas'], array_keys($destinacion->json('opciones.0')));
        $destinacion->assertJsonPath('opciones.2.horas_maximas', 800);
        $filtrado = $this->getJson($url('destinacion', ['comunas' => ['San Pedro de la Paz', 'Santa Juana'], 'nivel' => 'basica', 'area' => $area]))
            ->assertOk()->assertJsonCount(2, 'opciones');
        $this->assertSame(['Titular antigua', 'Docente de matrícula que sube'], array_column($filtrado->json('opciones'), 'nombre'));
        $this->getJson($url('destinacion', ['nivel' => 'media', 'area' => $area]))->assertOk()->assertJsonCount(0, 'opciones');
        $this->getJson($url('baja', ['comunas' => ['STA. JUANA']]))->assertOk()->assertJsonCount(1, 'opciones')
            ->assertJsonPath('opciones.0.nombre', 'Docente de matrícula a la baja');
        $this->getJson($url(DotacionVacanteCobertura2027::DESTINACION_CONTRATA, ['comunas' => ['SAN PEDRO']]))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Contrata con prelación posterior');
        $this->getJson($url('nueva', ['comunas' => ['Comuna inexistente']]))->assertOk()
            ->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.opcion', 'nueva');
        $opcion = hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]));
        $this->postJson($this->url('vacantes.cobertura.store', [$id]), ['grupo' => 'baja', 'opcion' => $opcion, 'horas_pendientes' => 1200])
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->post($this->url('vacantes.cobertura.store', [$id]), ['grupo' => 'destinacion', 'opcion' => $opcion, 'horas_pendientes' => 1200])
            ->assertSessionHasNoErrors()->assertRedirect();
        $destinacion = DotacionDocenteDistribucion::sole();
        $this->assertSame($this->destino->id, (int) $destinacion->destino_id);
        $this->assertSame('12.00', $destinacion->horas);
        $this->assertSame($this->claveCupo('plan_estudio', 'VACANTE_'.$id), $destinacion->antecedente['destino_cupo']['clave']);
        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'asignar' => $otro]))->assertOk()->assertSee('12 h destinadas');
        $this->postJson($this->url('vacantes.cobertura.store', [$otro]), ['opcion' => $opcion, 'horas_pendientes' => 1200])
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 1);
    }

    public function test_diferencial_con_supresion_total_en_pie_cubre_plan_de_educacion_especial(): void
    {
        $this->habilitarCoberturaVacantes();
        (require database_path('migrations/2026_01_30_173934_create_areas_desempeno_tables.php'))->up();
        $nombreArea = 'Educador(a) Diferencial';
        $area = DB::table('areas_desempeno')->insertGetId(['nombre' => $nombreArea, 'estamento' => 'docente']);
        $this->origen->update(['comuna' => 'Comuna histórica']);
        $this->destino->update(['comuna' => 'COMUNA A', 'especial' => true]);
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        DB::table('dotacion_matricula_revision_2027')->insert([
            'rbd' => $this->origen->rbd, 'comuna' => 'Comuna Á', 'equipo' => 'GDP', 'matricula' => 'baja',
        ]);
        $perfil = ['anio' => 2027, 'bloque' => 'pie', 'titulo' => 'Pedagogía en Educación Diferencial', 'tipo' => 'Supresión total',
            'nivel_ensenanza' => 'pie', 'areas_ensenanza' => [['id' => $area, 'nombre' => $nombreArea]]];
        $this->fuentes = [
            $this->fila(['rut' => '99000001K', 'nombre' => 'Docente diferencial disponible', 'horas' => 40.0, 'contrato' => 40] + $perfil),
            $this->fila(['rut' => '99000002K', 'nombre' => 'Docente con 35 horas', 'horas' => 35.0, 'contrato' => 35] + $perfil),
            $this->fila(['rut' => '99000003K', 'nombre' => 'Docente de otra profesión', 'horas' => 40.0, 'contrato' => 40,
                'titulo' => 'Pedagogía en Educación Básica'] + $perfil),
        ];
        $id = $this->vacanteParaCobertura(38);
        $otra = $this->vacanteParaCobertura(38);
        $filtros = ['grupo' => 'baja', 'comunas' => ['COMUNA A'], 'area' => $area];
        $url = $this->url('vacantes.cobertura.opciones', ['cupo' => $id] + $filtros);
        $opcion = hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]));
        $guardar = $this->url('vacantes.cobertura.store', [$id]);
        $datos = ['grupo' => 'baja', 'opcion' => $opcion, 'horas_pendientes' => 3800];

        $this->get($this->url('index', ['anio' => 2027, 'bloque' => 'pie', 'comuna' => 'Comuna Á', 'area' => $area]))
            ->assertOk()->assertSee('Docente diferencial disponible');
        $respuesta = $this->getJson($url)->assertOk()->assertJsonCount(2, 'opciones');
        $elegibles = collect($respuesta->json('opciones'))->keyBy('nombre');
        $this->assertSame($opcion, $elegibles['Docente diferencial disponible']['opcion']);
        $this->assertSame(3500, $elegibles['Docente con 35 horas']['horas_maximas']);
        $this->assertStringContainsString('Horas de origen: PIE', $elegibles['Docente diferencial disponible']['detalle']);
        $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'nueva']))
            ->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.opcion', 'nueva');

        $this->destino->update(['especial' => false]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'opciones');
        $this->postJson($guardar, $datos)->assertUnprocessable()->assertJsonValidationErrors('opcion');

        $this->destino->update(['especial' => true]);
        $this->post($guardar, $datos)->assertSessionHasNoErrors()->assertRedirect();
        $distribucion = DotacionDocenteDistribucion::sole();
        $this->assertSame('38.00', $distribucion->horas);
        $this->assertSame('pie', $distribucion->bloque);
        $this->assertSame('plan_estudio', $distribucion->antecedente['destino_cupo']['bloque']);
        $this->assertSame($this->claveCupo('plan_estudio', 'VACANTE_'.$id), $distribucion->antecedente['destino_cupo']['clave']);
        $this->getJson($url)->assertOk()->assertJsonPath('horas_pendientes', 0);
        $restantes = $this->getJson($this->url('vacantes.cobertura.opciones', ['cupo' => $otra] + $filtros))
            ->assertOk()->assertJsonCount(2, 'opciones')->json('opciones');
        $this->assertSame(200, collect($restantes)->firstWhere('opcion', $opcion)['horas_maximas']);
        $restante = app(DocentesDisposicionService::class)->detalle($this->fuentes[0]);
        $this->assertEquals(2, $restante['saldo']);
    }

    #[DataProvider('bloquesVacantes')]
    public function test_nueva_contratacion_se_puede_registrar_y_liberar_con_docentes_disponibles(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        $id = $this->vacanteParaCobertura(30, $bloque);
        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'bloque' => $bloque, 'asignar' => $id]))
            ->assertOk()->assertSee('Nueva contratación 2027');
        $guardar = $this->url('vacantes.cobertura.store', [$id]);
        $opciones = $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'nueva']);
        $this->getJson($opciones)->assertOk()->assertJsonPath('opciones.0.opcion', 'nueva');

        foreach ([$this->origen, $this->destino] as $escuela) {
            app(DotacionRevisionService::class)->finalizar($escuela->id, 2027, auth()->id());
        }
        DB::table('dotacion_matricula_revision_2027')->insert([
            'rbd' => $this->origen->rbd, 'comuna' => 'Comuna sintética', 'equipo' => 'UATP', 'matricula' => 'sube',
        ]);
        $this->fuentes = [$this->fila(['anio' => 2027, 'bloque' => $bloque, 'horas' => 35])];
        $destinacion = $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'destinacion']);
        $this->getJson($destinacion)->assertOk()->assertJsonPath('opciones.0.horas_maximas', 3500);
        $this->getJson($opciones)->assertOk()->assertJsonCount(1, 'opciones')
            ->assertJsonPath('opciones.0.opcion', 'nueva')->assertJsonPath('opciones.0.horas_maximas', 3000);
        $this->postJson($guardar, ['opcion' => 'nueva', 'horas_pendientes' => 2900])->assertUnprocessable();
        $datos = ['grupo' => 'nueva', 'opcion' => 'nueva', 'horas_pendientes' => 3000];
        $this->postJson($guardar, $datos + ['horas' => 29])->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->post($guardar, $datos)->assertSessionHasNoErrors()->assertRedirect();
        $plan = json_decode(DB::table('dotacion_contrata_habilitaciones')->where('id', $id)->value('cobertura_2027'), true);
        $this->assertSame('nueva', $plan['tipo']);
        $this->assertEquals(30, $plan['horas']);
        $this->assertNull($plan['rut']);
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 0);
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 0)->assertJsonCount(0, 'opciones');
        $this->delete($this->url('vacantes.cobertura.destroy', [$id]), ['cobertura' => $plan['id']])->assertRedirect();
        $this->assertDatabaseHas('dotacion_contrata_habilitaciones', ['id' => $id, 'cobertura_2027' => null]);
        $this->getJson($destinacion)->assertOk()->assertJsonPath('opciones.0.horas_maximas', 3500);
    }

    public function test_cargo_de_confianza_adp_cubre_solo_el_saldo_y_puede_liberarse(): void
    {
        $this->habilitarCoberturaVacantes();
        $cupo = $this->vacanteParaCobertura(44);
        $lista = ['vista' => 'vacantes', 'bloque' => 'plan_estudio'];
        $forma = 'confianza_adp';
        $nombre = 'Cargo de confianza del director ADP';
        $opciones = $this->url('vacantes.cobertura.opciones', ['cupo' => $cupo, 'grupo' => $forma]);
        $guardar = $this->url('vacantes.cobertura.store', [$cupo]);
        $datos = ['grupo' => $forma, 'opcion' => $forma, 'horas_pendientes' => 4400];

        $this->get($this->url('revision-2027', $lista + ['asignar' => $cupo]))->assertOk()->assertSee($nombre);
        $this->getJson($opciones)->assertOk()->assertJsonPath('opciones.0.nombre', $nombre)
            ->assertJsonPath('opciones.0.horas_maximas', 4400);
        $this->postJson($guardar, ['horas' => '44.01'] + $datos)->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->postJson($guardar, ['grupo' => 'nueva'] + $datos)->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->post($guardar, ['horas' => '18.25'] + $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($guardar, $datos)->assertUnprocessable()->assertJsonValidationErrors('opcion');

        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 2575)->assertJsonPath('opciones.0.horas_maximas', 2575);
        $this->get($this->url('revision-2027', $lista))->assertOk()->assertSee($nombre.' · 18,25 h')->assertSee('25,75 h pendientes');
        $this->post($guardar, ['grupo' => 'nueva', 'opcion' => 'nueva', 'horas_pendientes' => 2575])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 0)->assertJsonCount(0, 'opciones');

        $vacante = DB::table('dotacion_contrata_habilitaciones')->where('id', $cupo);
        $planes = json_decode($vacante->value('cobertura_2027'), true);
        $this->assertSame([$forma, 'nueva'], array_column($planes, 'tipo'));
        $this->assertNull($planes[0]['rut']);
        $this->delete($this->url('vacantes.cobertura.destroy', [$cupo]), ['cobertura' => $planes[0]['id']])->assertRedirect();
        $this->assertSame($planes[1], json_decode($vacante->value('cobertura_2027'), true));
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 1825);
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 0);
        $this->assertDatabaseCount('dotacion_docente_asignaciones', 0);
    }

    public static function bloquesVacantes(): array
    {
        return array_map(fn ($bloque) => [$bloque], array_keys(DotacionDisposicionDatos::BLOQUES));
    }

    #[DataProvider('bloquesVacantes')]
    public function test_cobertura_y_pendientes_usan_las_horas_asignadas_al_cupo(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        $cupo = $this->vacanteParaCobertura(7, $bloque);
        $sinAsignaciones = $this->vacanteParaCobertura(7, $bloque);
        $plan = ['id' => (string) Str::uuid(), 'tipo' => 'extension', 'nombre' => 'Docente de prueba', 'horas' => 5];
        DB::table('dotacion_contrata_habilitaciones')->where('id', $cupo)->update(['cobertura_2027' => json_encode($plan)]);
        $asignacion = [
            'establecimiento_id' => $this->destino->id, 'anio' => 2027, 'estado' => 'activa',
            'docente_rut' => 'VACANTE-'.$cupo, 'docente_rut_normalizado' => 'VACANTE_'.$cupo,
            'tipo_asignacion' => match ($bloque) {
                'plan_estudio' => 'plan_estudio',
                'parvularia' => 'acompanamiento_parvularia',
                'pie' => 'pie_educadora_diferencial',
            },
            'asignatura_nombre' => 'Asignación sintética', 'horas_contrato' => 5,
        ];
        foreach ([[], ['estado' => 'anulada'], ['anio' => 2026], ['establecimiento_id' => $this->origen->id]] as $atributos) {
            DotacionDocenteAsignacion::create($atributos + $asignacion);
        }

        $filtros = ['establecimiento_id' => $this->destino->id, 'bloque' => $bloque];
        $lista = $this->url('revision-2027', ['vista' => 'vacantes'] + $filtros);
        $opciones = fn ($id) => $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'nueva']);
        $guardar = $this->url('vacantes.cobertura.store', [$cupo]);
        $respuesta = $this->get($lista)->assertOk()->assertSee('5 h requeridas')->assertSee('7 h habilitadas')
            ->assertSee('5 h cubiertas')->assertSee('Cobertura completa')->assertSee('7 h pendientes de destinar')
            ->assertDontSee('id="asignar-vacante-'.$cupo.'"', false);
        $this->assertSame(0, $respuesta->viewData('coberturas')[$cupo]['saldo']);
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 0)->assertJsonCount(0, 'opciones');
        $this->getJson($opciones($sinAsignaciones))->assertOk()->assertJsonPath('horas_pendientes', 700);

        $informe = $this->get($this->url('revision-2027', ['vista' => 'informe-dotacion'] + $filtros))->assertOk()->viewData('informeDotacion');
        $fila = $informe[$bloque]['vacantes']['filas']->firstWhere('id', $cupo);
        $this->assertSame(5.0, $fila['horas']);
        $this->assertSame(0.0, $fila['sin_cobertura']);

        DB::table('dotacion_contrata_habilitaciones')->where('id', $cupo)
            ->update(['cobertura_2027' => json_encode(array_replace($plan, ['horas' => 3]))]);
        $this->get($lista)->assertOk()->assertSee('2 h pendientes de destinar')->assertSee('id="asignar-vacante-'.$cupo.'"', false);
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 200)->assertJsonPath('opciones.0.horas_maximas', 200);
        $this->postJson($guardar, ['grupo' => 'nueva', 'opcion' => 'nueva', 'horas_pendientes' => 400])
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->post($guardar, ['grupo' => 'nueva', 'opcion' => 'nueva', 'horas_pendientes' => 200])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 0);
        $this->assertDatabaseHas('dotacion_contrata_habilitaciones', ['id' => $cupo, 'horas' => 7]);
    }

    #[DataProvider('bloquesVacantes')]
    public function test_extension_ofrece_contratas_de_otros_establecimientos_con_y_sin_justificacion(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        $this->origen->update(['comuna' => 'SAN PEDRO']);
        $this->destino->update(['comuna' => 'Comuna de destino']);
        $tercero = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'EXT-TERCERO',
            'nombre_establecimiento' => 'Tercer establecimiento sintético', 'comuna' => 'STA. JUANA']);
        $titulo = match ($bloque) {
            'plan_estudio' => 'Pedagogía en Educación Básica',
            'parvularia' => 'Pedagogía en Educación de Párvulos',
            'pie' => 'Pedagogía en Educación Diferencial',
        };
        foreach ([
            [$this->origen, '99000001-K', 'Contrata externa sin justificación', 'CONTRATA', 26.0],
            [$tercero, '99000001-K', 'Contrata externa sin justificación', 'PLANTA', 10.0],
            [$this->origen, '99000002-K', 'Contrata externa con justificación', 'CONTRATA', 28.0],
            [$this->origen, '99000003-K', 'Contrata sin margen', 'CONTRATA', 44.0],
            [$this->origen, '99000004-K', 'Titular externo', 'PLANTA', 20.0],
            [$tercero, '99000005-K', 'Contrata de Santa Juana', 'CONTRATA', 31.0],
        ] as [$ee, $rut, $nombre, $tipo, $horas]) {
            DB::table('reemplazos_personal')->insert([
                'establecimiento_id' => $ee->id, 'rbd' => $ee->rbd, 'rut' => $rut, 'nombre' => $nombre,
                'tipocontrato' => $tipo, 'anio' => 2026, 'mes' => 11, 'jornada' => $horas,
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'extension-externa-'.$ee->id.'-'.$rut,
            ]);
            DB::table('declaracion_sostenedores')->insert([
                'rbd' => $ee->rbd, 'rut' => $rut, 'nombres' => $nombre,
                'nombre_titulo' => $titulo, 'nombre_funcion' => 'DOCENTE', 'estamento' => 'DOCENTE',
            ]);
        }
        DotacionSobredotacionJustificacion::create([
            'establecimiento_id' => $this->origen->id, 'anio' => 2027, 'docente_rut_normalizado' => '99000002K',
            'bloque' => $bloque, 'tipo_horas' => 'contrata', 'horas_detectadas' => 28,
            'justificacion' => 'Justificación sintética para el bloque.',
        ]);
        $cupo = $this->vacanteParaCobertura(12, $bloque);
        $otro = $this->vacanteParaCobertura(12, $bloque);
        $opciones = fn ($id, array $filtros = []) => $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension'] + $filtros);
        $resultado = $this->getJson($opciones($cupo, ['comunas' => ['San Pedro de la Paz']]))
            ->assertOk()->assertJsonCount(2, 'opciones')->assertJsonPath('horas_pendientes', 1200);
        $docentes = collect($resultado->json('opciones'))->keyBy('nombre');
        $sinJustificacion = $docentes['Contrata externa sin justificación'];
        $this->assertSame(800, $sinJustificacion['horas_maximas']);
        $this->assertStringContainsString($this->origen->nombre_establecimiento, $sinJustificacion['detalle']);
        $this->assertSame(1200, $docentes['Contrata externa con justificación']['horas_maximas']);
        $this->getJson($opciones($cupo, ['comunas' => ['Santa Juana']]))->assertOk()
            ->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Contrata de Santa Juana');
        $this->getJson($opciones($cupo, ['comunas' => ['SAN PEDRO', 'STA JUANA']]))->assertOk()->assertJsonCount(3, 'opciones');
        $this->getJson($opciones($cupo, ['comunas' => ['Comuna de destino']]))->assertOk()->assertJsonCount(0, 'opciones');

        $payload = ['grupo' => 'extension', 'opcion' => $sinJustificacion['opcion'], 'horas_pendientes' => 1200];
        $guardar = $this->url('vacantes.cobertura.store', [$cupo]);
        $this->postJson($guardar, ['horas' => '8.01'] + $payload)->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->post($guardar, ['horas' => '8'] + $payload)->assertRedirect()->assertSessionHasNoErrors();
        $plan = json_decode(DotacionVacanteCobertura2027::cargarVacante($cupo)->cobertura_2027, true);
        $this->assertSame('extension', $plan['tipo']);
        $this->assertSame('99000001K', $plan['rut']);
        $this->assertEquals(8, $plan['horas']);
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 0);
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 400);
        $this->getJson($opciones($otro))->assertOk()->assertJsonMissing(['opcion' => $sinJustificacion['opcion']]);
        $this->postJson($this->url('vacantes.cobertura.store', [$otro]), ['horas' => '1'] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->delete($this->url('vacantes.cobertura.destroy', [$cupo]), ['cobertura' => $plan['id']])->assertRedirect();
        $this->getJson($opciones($otro))->assertOk()->assertJsonFragment(['opcion' => $sinJustificacion['opcion'], 'horas_maximas' => 800]);
    }

    #[DataProvider('bloquesVacantes')]
    public function test_destina_contrata_de_otro_establecimiento_con_saldo_suficiente_y_permite_ajustar_y_liberar(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        $this->origen->update(['comuna' => 'Comuna de origen']);
        $this->destino->update(['comuna' => 'Comuna de destino']);
        $sinRevision = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'COB-SIN-REV', 'nombre_establecimiento' => 'Revisión pendiente']);
        app(DotacionRevisionService::class)->finalizar($this->origen->id, 2027, auth()->id());
        $contrata = ['anio' => 2027, 'bloque' => $bloque, 'tipo_horas' => 'contrata', 'tipo' => 'Destinación'];
        $this->fuentes = [
            $this->fila(['nombre' => 'Contrata externa disponible', 'horas' => 20.25] + $contrata),
            $this->fila(['rut' => '99000002K', 'horas' => 12.24] + $contrata),
            $this->fila(['rut' => '99000003K', 'tipo_horas' => 'titular'] + $contrata),
            $this->fila(['rut' => '99000004K', 'estado_justificacion' => 'Desactualizada'] + $contrata),
            $this->fila(['rut' => '99000005K', 'origen_id' => $this->destino->id, 'rbd' => $this->destino->rbd] + $contrata),
            $this->fila(['rut' => '99000006K', 'origen_id' => $sinRevision->id, 'rbd' => $sinRevision->rbd] + $contrata),
            $this->fila(['rut' => '99000007K', 'bloque' => $bloque === 'pie' ? 'parvularia' : 'pie'] + $contrata),
        ];
        $cupo = $this->vacanteParaCobertura(12.25, $bloque);
        $otro = $this->vacanteParaCobertura(12.25, $bloque);
        $grupo = DotacionVacanteCobertura2027::DESTINACION_CONTRATA;
        $opciones = fn ($id, array $filtros = []) => $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => $grupo] + $filtros);
        $this->getJson($opciones($cupo))->assertOk()->assertJsonCount(0, 'opciones');
        app(DotacionRevisionService::class)->finalizar($this->destino->id, 2027, auth()->id());

        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'bloque' => $bloque, 'asignar' => $cupo]))
            ->assertOk()->assertSee('Destinación de docente a contrata de otro establecimiento');
        $this->getJson($opciones($cupo, ['comunas' => ['Comuna de destino']]))->assertOk()->assertJsonCount(0, 'opciones');
        $resultado = $this->getJson($opciones($cupo, ['comunas' => ['COMUNA DE ORIGEN']]))
            ->assertOk()->assertJsonPath('horas_pendientes', 1225)->assertJsonCount(1, 'opciones')
            ->assertJsonPath('opciones.0.nombre', 'Contrata externa disponible')->assertJsonPath('opciones.0.horas_maximas', 2025);
        $opcion = $resultado->json('opciones.0.opcion');
        $payload = ['grupo' => $grupo, 'opcion' => $opcion, 'horas_pendientes' => 1225, 'horas' => '12.25'];

        $this->postJson($this->url('vacantes.cobertura.store', [$cupo]), ['horas' => '20.26'] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->post($this->url('vacantes.cobertura.store', [$cupo]), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $registro = DotacionDocenteDistribucion::sole();
        $this->assertSame('contrata', $registro->tipo_horas);
        $this->assertSame($this->origen->id, (int) $registro->origen_id);
        $this->assertSame($this->destino->id, (int) $registro->destino_id);
        $this->assertSame('12.25', $registro->horas);
        $this->assertSame(0, DotacionVacanteCobertura2027::resumen(collect([DotacionVacanteCobertura2027::cargarVacante($cupo)]))[$cupo]['saldo']);
        $this->getJson($opciones($otro))->assertOk()->assertJsonCount(0, 'opciones');
        $this->postJson($this->url('vacantes.cobertura.store', [$otro]), $payload)->assertUnprocessable()->assertJsonValidationErrors('opcion');

        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'bloque' => $bloque, 'ajustar' => $registro->id]))
            ->assertOk()->assertSee('Modificar horas destinadas al cupo #'.$cupo)->assertSee('12,25 h destinadas · Contrata');
        $this->patch($this->url('vacantes.cobertura.update', [$cupo, $registro->id]), [
            'horas' => '14.50', 'solicitud_uuid' => (string) Str::uuid(), 'motivo_correccion' => 'Ajuste sintético de horas.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $ajustada = DotacionDocenteDistribucion::whereNull('anulada_at')->sole();
        $this->assertSame('contrata', $ajustada->tipo_horas);
        $this->assertSame('14.50', $ajustada->horas);
        $this->delete($this->url('vacantes.cobertura.destroy', [$cupo]), ['cobertura' => $ajustada->solicitud_uuid])->assertRedirect();
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 1225)->assertJsonPath('opciones.0.opcion', $opcion);
    }

    #[DataProvider('bloquesVacantes')]
    public function test_titular_destinado_puede_completar_el_mismo_cupo_con_extension(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        $otroEstablecimiento = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'SYNTHETIC-3', 'nombre_establecimiento' => 'Tercer establecimiento sintético']);
        foreach ([[$this->origen, 31], [$otroEstablecimiento, 4]] as [$ee, $horas]) {
            DB::table('reemplazos_personal')->insert(['establecimiento_id' => $ee->id, 'rbd' => $ee->rbd,
                'rut' => '99000001-K', 'nombre' => 'Titular sintético destinado', 'tipocontrato' => 'PLANTA',
                'anio' => 2026, 'mes' => 11, 'jornada' => $horas, 'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE',
                'row_hash' => 'synthetic-extension-'.$ee->id]);
        }
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        $grupo = $bloque === 'pie' ? 'baja' : 'destinacion';
        DB::table('dotacion_matricula_revision_2027')->insert(['rbd' => $this->origen->rbd, 'comuna' => 'Comuna sintética',
            'equipo' => 'UATP', 'matricula' => $grupo === 'baja' ? 'baja' : 'mantiene']);
        $nivel = $bloque === 'plan_estudio' ? 'basica' : $bloque;
        $this->fuentes = [$this->fila(['anio' => 2027, 'bloque' => $bloque, 'nivel_ensenanza' => $nivel,
            'nombre' => 'Titular sintético destinado', 'horas' => 13])];

        $cupo = $this->vacanteParaCobertura(12, $bloque);
        $otroCupo = $this->vacanteParaCobertura(12, $bloque);
        $guardar = fn ($id) => $this->url('vacantes.cobertura.store', [$id]);
        $opciones = fn ($id, $filtros = []) => $this->url('vacantes.cobertura.opciones', ['cupo' => $id, 'grupo' => 'extension'] + $filtros);
        $destinacion = ['grupo' => $grupo, 'horas_pendientes' => 1200, 'horas' => '7.50',
            'opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]))];

        $this->getJson($opciones($cupo))->assertOk()->assertJsonCount(0, 'opciones');
        $this->post($guardar($cupo), $destinacion)->assertRedirect()->assertSessionHasNoErrors();
        $respuesta = $this->getJson($opciones($cupo, ['nivel' => $nivel]))->assertOk()->assertJsonPath('horas_pendientes', 450)
            ->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.nombre', 'Titular sintético destinado')
            ->assertJsonPath('opciones.0.horas_maximas', 450);
        $this->assertStringContainsString('Titular destinado a este cupo', $respuesta->json('opciones.0.detalle'));
        $this->getJson($opciones($cupo, ['nivel' => 'media']))->assertOk()->assertJsonCount(0, 'opciones');
        $this->getJson($opciones($otroCupo))->assertOk()->assertJsonCount(0, 'opciones');

        $extension = ['grupo' => 'extension', 'opcion' => $respuesta->json('opciones.0.opcion'), 'horas_pendientes' => 450, 'horas' => '4.50'];
        $this->post($guardar($cupo), $extension)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('7.50', DotacionDocenteDistribucion::sole()->horas);
        $this->get($this->url('revision-2027', ['vista' => 'vacantes', 'bloque' => $bloque]))->assertOk()
            ->assertSee('7,50 h destinadas')->assertSee('4,50 h de extensión');
        $this->getJson($opciones($cupo))->assertOk()->assertJsonPath('horas_pendientes', 0);

        $this->post($guardar($otroCupo), ['horas' => '5.50'] + $destinacion)->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($opciones($otroCupo))->assertOk()->assertJsonPath('horas_pendientes', 650)
            ->assertJsonPath('opciones.0.horas_maximas', 450);
        $this->postJson($guardar($otroCupo), ['horas' => '4.51', 'horas_pendientes' => 650] + $extension)
            ->assertUnprocessable()->assertJsonValidationErrors('horas');

        $ultimaDestinacion = DotacionDocenteDistribucion::query()->latest('id')->firstOrFail();
        $this->delete($this->url('vacantes.cobertura.destroy', [$otroCupo]), ['cobertura' => $ultimaDestinacion->solicitud_uuid])->assertRedirect();
        $this->getJson($opciones($otroCupo))->assertOk()->assertJsonCount(0, 'opciones');
    }

    #[DataProvider('bloquesVacantes')]
    public function test_cobertura_por_horas_ajuste_y_liberacion_de_destinaciones(string $bloque): void
    {
        $this->habilitarCoberturaVacantes();
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        DB::table('dotacion_matricula_revision_2027')->insert([
            'rbd' => $this->origen->rbd, 'comuna' => 'Comuna sintética', 'equipo' => 'UATP', 'matricula' => 'mantiene',
        ]);
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'bloque' => $bloque, 'horas' => 7.5]),
            $this->fila(['anio' => 2027, 'bloque' => $bloque, 'rut' => '99000002K', 'nombre' => 'Segundo docente sintético']),
        ];
        $cupo = $this->vacanteParaCobertura(12, $bloque);
        $otro = $this->vacanteParaCobertura(12, $bloque);
        $lista = ['vista' => 'vacantes', 'bloque' => $bloque, 'establecimiento_id' => $this->destino->id];
        $opciones = $this->url('vacantes.cobertura.opciones', ['cupo' => $cupo, 'grupo' => 'destinacion']);
        $guardar = $this->url('vacantes.cobertura.store', [$cupo]);
        $liberar = $this->url('vacantes.cobertura.destroy', [$cupo]);
        $primera = ['grupo' => 'destinacion', 'horas_pendientes' => 1200, 'horas' => '4.25',
            'opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]))];
        $this->getJson($opciones)->assertOk()->assertJsonCount(2, 'opciones')
            ->assertJsonPath('opciones.0.horas_maximas', 750);
        $this->post($guardar, $primera)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($guardar, $primera)->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 775);
        $this->get($this->url('revision-2027', $lista))->assertOk()->assertSee('7,75 h pendientes')->assertSee('Asignar docente');

        $segunda = ['grupo' => 'destinacion', 'horas_pendientes' => 775, 'horas' => '14.00',
            'opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[1]))];
        $this->postJson($guardar, ['horas' => '20.01'] + $segunda)->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->post($guardar, $segunda)->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 0);
        [$primera, $segunda] = DotacionDocenteDistribucion::orderBy('id')->get()->all();

        $this->get($this->url('revision-2027', $lista + ['ajustar' => $primera->id]))
            ->assertOk()->assertSee('Modificar horas destinadas al cupo')->assertSee('7,50 h, incluidas las ya registradas')
            ->assertSee('6,25 h sobre lo requerido')->assertSee('Liberar');
        $cambio = ['horas' => '7.50', 'solicitud_uuid' => (string) Str::uuid(), 'motivo_correccion' => 'Aumento de horas justificadas.'];
        $ajustar = $this->url('vacantes.cobertura.update', [$cupo, $primera->id]);
        $this->patchJson($this->url('vacantes.cobertura.update', [$otro, $primera->id]), $cambio)->assertNotFound();
        $this->patchJson($ajustar, ['horas' => '7.51'] + $cambio)->assertUnprocessable()->assertJsonValidationErrors('horas');
        $this->patch($ajustar, $cambio)->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($ajustar, $cambio)->assertRedirect()->assertSessionHasNoErrors();
        $actual = DotacionDocenteDistribucion::where('reemplaza_id', $primera->id)->sole();
        $this->assertSame('7.50', $actual->horas);
        $this->assertNotNull($primera->fresh()->anulada_at);

        $this->delete($this->url('vacantes.cobertura.destroy', [$otro]), ['cobertura' => $segunda->solicitud_uuid])->assertStatus(409);
        $this->delete($liberar, ['cobertura' => $segunda->solicitud_uuid])->assertRedirect();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 450)
            ->assertJsonPath('opciones.0.horas_maximas', 2000);
        $this->assertSame(auth()->id(), $segunda->fresh()->anulada_by);
        $this->assertNull($actual->fresh()->anulada_at);
        $this->assertDatabaseCount('dotacion_docente_distribuciones', 3);

        $plan = ['id' => (string) Str::uuid(), 'tipo' => 'extension', 'horas' => 4.5, 'rut' => '99000003K', 'nombre' => 'Extensión sintética'];
        DB::table('dotacion_contrata_habilitaciones')->where('id', $cupo)->update(['cobertura_2027' => json_encode($plan)]);
        $this->necesidades[$this->destino->id] = $this->referenciasCupo(12, $bloque, 'VACANTE_'.$cupo);
        $destinos = app(DocentesDisposicionService::class)->destinos(2027, $bloque, $this->origen->id);
        $referencia = $destinos->sole()['cupos_destino'][0];
        $this->assertEquals(4.5, $referencia['planificadas']);
        $this->assertEquals(0, $referencia['disponibles']);
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 0);
        $this->delete($liberar, ['cobertura' => $plan['id']])->assertRedirect();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 450);
    }

    public function test_reemplaza_contrata_mantenida_y_muestra_destinos_vigentes_de_justificados(): void
    {
        $this->habilitarCoberturaVacantes();
        $rut = '99000010-K';
        DB::table('reemplazos_personal')->insert([
            'establecimiento_id' => $this->destino->id, 'rbd' => $this->destino->rbd, 'rut' => $rut,
            'nombre' => 'Contrata sintética vigente', 'anio' => 2026, 'mes' => 11, 'jornada' => 20,
            'tipocontrato' => 'CONTRATA', 'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'synthetic-reemplazo',
        ]);
        DotacionDocenteAsignacion::create(['establecimiento_id' => $this->destino->id, 'anio' => 2027, 'estado' => 'activa',
            'docente_rut' => $rut, 'docente_rut_normalizado' => '99000010K', 'docente_nombre' => 'Contrata sintética vigente',
            'tipo_asignacion' => 'otra_funcion', 'asignatura_nombre' => 'Apoyo sintético', 'horas_contrato' => 12]);
        $this->origen->update(['comuna' => 'STA. JUANA']);
        $this->destino->update(['comuna' => 'SAN PEDRO']);
        $otro = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'SYNTHETIC-3', 'nombre_establecimiento' => 'Origen a la baja sintético', 'comuna' => 'STA. JUANA']);
        DB::table('dotacion_matricula_revision_2027')->insert([
            ['rbd' => $this->origen->rbd, 'comuna' => 'Santa Juana', 'equipo' => 'UATP', 'matricula' => 'sube'],
            ['rbd' => $this->destino->rbd, 'comuna' => 'San Pedro de la Paz', 'equipo' => 'UATP', 'matricula' => 'mantiene'],
            ['rbd' => $otro->rbd, 'comuna' => 'Santa Juana', 'equipo' => 'UATP', 'matricula' => 'baja'],
        ]);
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'nombre' => 'Titular con destinación sintética', 'contrato_total' => 40, 'contrato' => 38, 'horas' => 20]),
            $this->fila(['anio' => 2027, 'rut' => '99000002K', 'nombre' => 'Contrata de origen sintética', 'tipo_horas' => 'contrata']),
            $this->fila(['anio' => 2027, 'rut' => '99000003K', 'nombre' => 'Titular sin justificación vigente', 'estado_justificacion' => 'Desactualizada']),
            $this->fila(['anio' => 2027, 'rut' => '99000004K', 'nombre' => 'Supresión total sintética', 'origen_id' => $otro->id,
                'rbd' => $otro->rbd, 'establecimiento' => $otro->nombre_establecimiento, 'contrato' => 16, 'horas' => 16]),
            $this->fila(['anio' => 2027, 'rut' => '99000005K', 'nombre' => 'Supresión parcial sintética', 'origen_id' => $otro->id,
                'rbd' => $otro->rbd, 'establecimiento' => $otro->nombre_establecimiento, 'contrato' => 16, 'horas' => 4]),
        ];
        $clave = DotacionDisposicionCupos::clave('plan_estudio', 'contrata', '99000010K');
        $params = ['establecimiento' => $this->destino->id, 'clave' => $clave];
        $guardar = $this->url('contratas.cobertura.store', $params);
        $opciones = $this->url('contratas.cobertura.opciones', $params + ['grupo' => 'destinacion', 'comunas' => ['STA. JUANA']]);
        $revision = $this->url('revision-2027');
        $this->get($revision)->assertOk()->assertSeeInOrder([
            'label="Matrícula al alza"', 'label="Matrícula a la baja"', 'label="Matrícula estable"',
        ], false)->assertSee('Asignar reemplazo')->assertSee('data-cobertura-comuna="san pedro de la paz"', false);
        $vistaComuna = $this->get($this->url('revision-2027', ['comuna' => 'STA. JUANA']))->assertOk()->getContent();
        $selectorConComuna = Str::between($vistaComuna, '<select id="revision-ee"', '</select>');
        $this->assertStringContainsString('Origen a la baja sintético', $selectorConComuna);
        $this->assertStringNotContainsString('Destino sintético', $selectorConComuna);

        $datos = ['grupo' => 'destinacion', 'horas' => '4.25', 'horas_pendientes' => 1200,
            'opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]))];
        $this->getJson($opciones)->assertOk()->assertJsonCount(1, 'opciones')->assertJsonPath('opciones.0.horas_maximas', 2000);
        $this->postJson($guardar, ['opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[1]))] + $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $padron = DB::table('reemplazos_personal')->get()->toJson();
        $asignaciones = DB::table('dotacion_docente_asignaciones')->get()->toJson();
        $this->post($guardar, $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 775);
        $this->postJson($guardar, $datos)->assertUnprocessable()->assertJsonValidationErrors('opcion');
        $registro = DotacionDocenteDistribucion::sole();
        $this->assertTrue($registro->antecedente['destino_cupo']['reemplazo_contrata']);
        $this->get($revision)->assertOk()->assertSeeInOrder(['4,25 h destinadas', 'data-label="Acción"', 'Modificar horas', 'slep-listing__button--danger', 'Liberar'], false);

        $vacante = $this->vacanteParaCobertura(5);
        $this->post($this->url('vacantes.cobertura.store', [$vacante]), ['horas' => '5.00', 'horas_pendientes' => 500] + $datos)
            ->assertRedirect()->assertSessionHasNoErrors();
        $justificados = $this->url('revision-2027', ['vista' => 'justificados']);
        $reporte = $this->get($justificados)->assertOk()->assertSee('Reemplazo de contrata')->assertSee('Cobertura de vacante o cupo por contratar')
            ->assertSee('4,25 h titulares (planta)')
            ->assertDontSee('Titular sin justificación vigente')->viewData('justificados')->keyBy('nombre');
        $titular = $reporte['Titular con destinación sintética'];
        $this->assertSame(['Destinación'], $titular['tipos']);
        $this->assertSame(40, $titular['contrato']);
        $this->assertSame(18.0, $titular['mantenidas']);
        $this->assertSame(20.0, $titular['horas']);
        $this->assertCount(2, $titular['destinaciones']);
        $this->assertSame(['Supresión total'], $reporte['Supresión total sintética']['tipos']);
        $this->assertSame(['Supresión parcial'], $reporte['Supresión parcial sintética']['tipos']);
        $this->assertSame(['No renovación'], $reporte['Contrata de origen sintética']['tipos']);

        $cambio = ['horas' => '14.00', 'solicitud_uuid' => (string) Str::uuid(), 'motivo_correccion' => 'Ajuste sintético del reemplazo.'];
        $this->patch($this->url('contratas.cobertura.update', $params + ['distribucion' => $registro->id]), $cambio)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($revision)->assertOk()->assertSee('2 h sobre lo requerido');
        $nuevo = DotacionDocenteDistribucion::where('reemplaza_id', $registro->id)->sole();
        $this->delete($this->url('contratas.cobertura.destroy', $params), ['cobertura' => $nuevo->solicitud_uuid])->assertRedirect();
        $this->getJson($opciones)->assertOk()->assertJsonPath('horas_pendientes', 1200)->assertJsonPath('opciones.0.horas_maximas', 1500);
        $this->get($justificados)->assertOk()->assertDontSee('Reemplazo de contrata')->assertSee('Cobertura de vacante o cupo por contratar');
        $this->assertSame($padron, DB::table('reemplazos_personal')->get()->toJson());
        $this->assertSame($asignaciones, DB::table('dotacion_docente_asignaciones')->get()->toJson());
    }

    public function test_justificados_desglosa_contratos_mixtos_y_horas_sin_tipo_informado(): void
    {
        $this->prepararTablasCalculo();
        $mixta = ['anio' => 2027, 'nombre' => 'Docente mixta sintética', 'contrato' => 38, 'contrato_total' => 40,
            'contrato_por_tipo' => ['titular' => 24, 'contrata' => 16]];
        $this->fuentes = [
            $this->fila(['horas' => 15.5] + $mixta),
            $this->fila(['horas' => 4.5, 'bloque' => 'pie'] + $mixta),
            $this->fila(['horas' => 5.25, 'tipo_horas' => 'contrata'] + $mixta),
            $this->fila(['anio' => 2027, 'rut' => '99000005K', 'nombre' => 'Docente sin desglose sintético', 'contrato' => 18, 'horas' => 6]),
        ];
        $respuesta = $this->get($this->url('revision-2027', ['vista' => 'justificados']))->assertOk()
            ->assertSeeInOrder(['aria-current="page"', 'Docentes a Suprimir', '<h2 id="justificados-2027">Docentes a Suprimir</h2>'], false)
            ->assertSeeInOrder(['Contrato total por tipo', '24 h titulares (planta)', '16 h a contrata', '38 h consideradas',
                '4 h titulares (planta)', '8,75 h a contrata', '15,50 h titulares (planta)', '5,25 h a contrata'])
            ->assertSee('18 h sin tipo informado');
        $justificados = $respuesta->viewData('justificados')->keyBy('nombre');
        $this->assertSame([
            'contrato' => ['titular' => 24.0, 'contrata' => 16.0, 'sin_tipo' => 0],
            'mantenidas' => ['titular' => 4.0, 'contrata' => 8.75, 'sin_tipo' => 0.0],
            'horas' => ['titular' => 15.5, 'contrata' => 5.25],
        ], $justificados['Docente mixta sintética']['horas_por_tipo']);
        $sinDesglose = $justificados['Docente sin desglose sintético']['horas_por_tipo'];
        $this->assertEquals(12, $sinDesglose['mantenidas']['sin_tipo']);
        $this->assertSame(6.0, $sinDesglose['horas']['titular']);
        $pie = $this->get($this->url('revision-2027', ['vista' => 'justificados', 'bloque' => 'pie']))->assertOk()
            ->viewData('justificados')->sole();
        $this->assertSame(['titular' => 4.5, 'contrata' => 0.0], $pie['horas_por_tipo']['horas']);
        $this->assertSame(12.75, $pie['mantenidas']);
        $this->assertSame(['Supresión parcial'], $pie['tipos']);
    }

    public function test_justificados_separa_las_horas_a_destinar_de_las_horas_a_desvincular(): void
    {
        $this->prepararTablasCalculo();
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'horas' => 40, 'decision' => 'destinacion', 'tipo' => 'Destinación',
                'destino_propuesto_id' => $this->destino->id, 'destino_propuesto' => '99991 · Destino sintético']),
            $this->fila(['anio' => 2027, 'horas' => 4, 'tipo_horas' => 'contrata', 'decision' => 'ajuste', 'tipo' => 'No renovación']),
        ];

        $respuesta = $this->get($this->url('revision-2027', ['vista' => 'justificados']))->assertOk()
            ->assertSeeInOrder(['A destinar', '40 h titulares (planta)', 'A suprimir o no renovar', '4 h a contrata'])
            ->assertSee('Destino propuesto · 99991 · Destino sintético');
        $fila = $respuesta->viewData('justificados')->sole();
        $this->assertSame(['Destinación', 'No renovación'], $fila['tipos']);
        $this->assertSame(['titular' => 40.0, 'contrata' => 0.0], $fila['por_destinar']);
        $this->assertSame(['titular' => 0.0, 'contrata' => 4.0], $fila['por_desvincular']);

        $this->fuentes[1] = array_replace($this->fuentes[1], ['decision' => 'destinacion', 'tipo' => 'Destinación']);
        $respuesta = $this->get($this->url('revision-2027', ['vista' => 'justificados']))->assertOk()
            ->assertDontSee('A suprimir o no renovar');
        $this->assertSame(['Destinación'], $respuesta->viewData('justificados')->sole()['tipos']);
        $filtrada = $this->get($this->url('revision-2027', ['vista' => 'justificados', 'supresion' => 'no_renovacion']))->assertOk();
        $this->assertEmpty($filtrada->viewData('justificados'));
        $destinacion = $this->get($this->url('revision-2027', ['vista' => 'justificados', 'supresion' => 'destinacion']))
            ->assertOk()->assertSee('value="destinacion" selected', false)->viewData('justificados')->sole();
        $this->assertSame(['Destinación'], $destinacion['tipos']);
        $this->assertSame(['titular' => 40.0, 'contrata' => 4.0], $destinacion['por_destinar']);
    }

    public function test_docentes_a_suprimir_filtra_matricula_y_area_vigente_del_bloque(): void
    {
        $this->prepararTablasCalculo();
        (require database_path('migrations/2026_01_30_173934_create_areas_desempeno_tables.php'))->up();
        $matematica = DB::table('areas_desempeno')->insertGetId(['nombre' => 'Matemática sintética', 'estamento' => 'docente']);
        $lenguaje = DB::table('areas_desempeno')->insertGetId(['nombre' => 'Lenguaje sintético', 'estamento' => 'docente']);
        $comuna = 'Comuna sintética para supresión';
        $this->origen->update(['comuna' => $comuna, 'nombre_establecimiento' => 'Z Escuela al alza']);
        $this->destino->update(['comuna' => $comuna, 'nombre_establecimiento' => 'Z Escuela a la baja']);
        $estable = Establecimiento::create(['rbd' => 99992, 'cod_estab' => 'SUPRESION-MANTIENE',
            'nombre_establecimiento' => 'Z Escuela que se mantiene', 'comuna' => $comuna]);
        for ($numero = 1; $numero <= 8; $numero++) {
            Establecimiento::create(['rbd' => 99700 + $numero, 'cod_estab' => 'SUPRESION-'.$numero,
                'nombre_establecimiento' => 'A Escuela sintética '.$numero, 'comuna' => $comuna]);
        }
        foreach ([[$this->origen, 'sube'], [$this->destino, 'baja'], [$estable, 'mantiene']] as [$ee, $matricula]) {
            DB::table('dotacion_matricula_revision_2027')->insert(['rbd' => $ee->rbd, 'comuna' => $comuna, 'equipo' => 'UATP', 'matricula' => $matricula]);
        }
        $areaMatematica = [['id' => $matematica, 'nombre' => 'Matemática sintética']];
        $areaLenguaje = [['id' => $lenguaje, 'nombre' => 'Lenguaje sintético']];
        $fila = fn (Establecimiento $ee, string $nombre, array $areas) => ['anio' => 2027, 'origen_id' => $ee->id,
            'rbd' => $ee->rbd, 'establecimiento' => $ee->nombre_establecimiento, 'nombre' => $nombre, 'areas_ensenanza' => $areas];
        $alAlza = $fila($this->origen, 'Docente al alza', $areaMatematica);
        $this->fuentes = [
            $this->fila($alAlza),
            $this->fila(['tipo_horas' => 'contrata', 'horas' => 4, 'areas_ensenanza' => $areaLenguaje] + $alAlza),
            $this->fila(['horas' => 44] + $fila($this->destino, 'Docente a la baja', $areaMatematica)),
            $this->fila($fila($estable, 'Docente que se mantiene', $areaLenguaje)),
            $this->fila(['bloque' => 'pie'] + $fila($estable, 'Docente que se mantiene', $areaMatematica)),
            $this->fila(['rut' => '99000002K', 'estado_justificacion' => 'Desactualizada'] + $fila($estable, 'Docente con área desactualizada', $areaMatematica)),
        ];

        $consulta = fn (array $filtros = []) => $this->get($this->url('revision-2027', $filtros + ['vista' => 'justificados', 'comuna' => $comuna]))->assertOk();
        $this->assertEmpty($consulta()->viewData('justificados'));
        $porArea = $consulta(['area' => $matematica]);
        $this->assertEqualsCanonicalizing(['Docente al alza', 'Docente a la baja'], $porArea->viewData('justificados')->pluck('nombre')->all());
        $this->assertSame(2, $porArea->viewData('escuelas')->total());
        $porArea->assertSee('Docentes a Suprimir')->assertSee('Área de enseñanza · Matemática sintética');

        foreach (['sube' => 'Docente al alza', 'mantiene' => 'Docente que se mantiene', 'baja' => 'Docente a la baja'] as $matricula => $nombre) {
            $respuesta = $consulta(['matricula' => $matricula])->assertSee('value="'.$matricula.'" selected', false);
            $this->assertSame($nombre, $respuesta->viewData('justificados')->sole()['nombre']);
        }
        $this->assertEmpty($consulta(['matricula' => 'mantiene', 'area' => $matematica])->viewData('justificados'));
        $this->assertSame('Docente que se mantiene', $consulta(['matricula' => 'mantiene', 'area' => $matematica, 'bloque' => 'pie'])
            ->viewData('justificados')->sole()['nombre']);
        $coincidencia = $consulta(['matricula' => 'sube', 'area' => $matematica])->viewData('justificados')->sole();
        $this->assertSame(24.0, $coincidencia['horas']);

        $total = $consulta(['supresion' => 'total', 'area' => $matematica])->assertSee('value="total" selected', false)
            ->viewData('justificados')->sole();
        $this->assertSame('Docente a la baja', $total['nombre']);
        $this->assertSame(['Supresión total'], $total['tipos']);
        $parcial = $consulta(['supresion' => 'parcial', 'matricula' => 'mantiene', 'area' => $lenguaje])->assertSee('value="parcial" selected', false)
            ->viewData('justificados')->sole();
        $this->assertSame('Docente que se mantiene', $parcial['nombre']);
        $this->assertSame(['Supresión parcial'], $parcial['tipos']);
        $this->assertEmpty($consulta(['supresion' => 'parcial', 'matricula' => 'baja'])->viewData('justificados'));
        $noRenovacion = $consulta(['supresion' => 'no_renovacion', 'matricula' => 'sube', 'area' => $lenguaje])
            ->assertSee('value="no_renovacion" selected', false)->viewData('justificados')->sole();
        $this->assertSame('Docente al alza', $noRenovacion['nombre']);
        $this->assertSame(['Destinación', 'No renovación'], $noRenovacion['tipos']);
        $this->assertEmpty($consulta(['supresion' => 'no_renovacion', 'matricula' => 'baja'])->viewData('justificados'));
        $destinacion = $consulta(['supresion' => 'destinacion', 'matricula' => 'sube', 'area' => $matematica])
            ->viewData('justificados')->sole();
        $this->assertSame('Docente al alza', $destinacion['nombre']);
        $this->assertSame(['Destinación', 'No renovación'], $destinacion['tipos']);
        $this->assertEmpty($consulta(['supresion' => 'destinacion', 'matricula' => 'baja'])->viewData('justificados'));
    }

    #[DataProvider('bloquesVacantes')]
    public function test_docentes_a_suprimir_permite_destinar_sin_cupo_con_motivo(string $bloque): void
    {
        $this->prepararTablasCalculo();
        foreach ([$this->origen, $this->destino] as $escuela) {
            app(DotacionRevisionService::class)->finalizar($escuela->id, 2027, auth()->id());
        }
        $this->fuentes = [$this->fila(['anio' => 2027, 'bloque' => $bloque])];
        unset($this->necesidades[$this->destino->id]);

        $nomina = $this->url('revision-2027', ['vista' => 'justificados', 'bloque' => $bloque, 'establecimiento_id' => $this->origen->id]);
        $origen = ['anio' => 2027, 'origen_id' => $this->origen->id, 'rut' => '99000001K', 'bloque' => $bloque,
            'tipo_horas' => 'titular', 'desde_supresiones' => 1];
        $formulario = $this->url('gestionar', $origen);
        $this->get($nomina)->assertOk()->assertSee('Destinar docente')->assertSee($formulario);
        $formularioRespuesta = $this->get($formulario)->assertOk()->assertSee('Destino sintético')
            ->assertSee('Cupo de destino (opcional)')->assertSee('Observaciones *')->assertSee('Guardar destinación');
        $this->assertEmpty($formularioRespuesta->viewData('destinos')->sole()['cupos_destino']);

        $motivo = 'Apoyo pedagógico temporal solicitado por el establecimiento.';
        $datos = $this->payload($origen + ['destino_cupo' => null, 'horas' => 20, 'observacion' => $motivo]);
        $this->from($formulario)->post($this->url(), array_replace($datos, ['observacion' => '   ']))
            ->assertRedirect($formulario)->assertSessionHasErrors('observacion');
        $this->post($this->url(), array_replace($datos, ['horas' => 20.01]))->assertSessionHasErrors('horas');
        $this->post($this->url(), $datos)->assertRedirect($nomina)->assertSessionHasNoErrors()
            ->assertSessionHas('cobertura_guardada', 'Destinación registrada.');
        $this->post($this->url(), $datos)->assertRedirect($nomina)->assertSessionHasNoErrors();
        $this->post($this->url(), array_replace($datos, ['observacion' => 'Otro motivo.']))->assertConflict();

        $registro = DotacionDocenteDistribucion::sole();
        $this->assertSame($bloque, $registro->bloque);
        $this->assertSame($this->destino->id, $registro->destino_id);
        $this->assertSame('20.00', $registro->horas);
        $this->assertSame($motivo, $registro->observacion);
        $this->assertTrue($registro->antecedente['desde_supresiones']);
        $this->assertArrayNotHasKey('destino_cupo', $registro->antecedente);
        $this->get($nomina)->assertOk()->assertSee('Destino sintético')
            ->assertSee('Destinación sin cupo vinculado')->assertSee($motivo)->assertSee('Sin horas disponibles')->assertDontSee('Destinar docente');
    }

    public function test_docentes_a_suprimir_permite_elegir_si_vincula_un_cupo_disponible(): void
    {
        $this->prepararTablasCalculo();
        foreach ([$this->origen, $this->destino] as $escuela) {
            app(DotacionRevisionService::class)->finalizar($escuela->id, 2027, auth()->id());
        }
        $this->fuentes = [$this->fila(['anio' => 2027])];

        $datos = ['anio' => 2027, 'desde_supresiones' => 1, 'horas' => 5, 'observacion' => 'Apoyo a la nueva sección.'];
        $this->guardar($datos + ['destino_cupo' => null]);
        $this->guardar($datos);
        $cupo = app(DocentesDisposicionService::class)->destinos(2027, 'plan_estudio', $this->origen->id)->sole()['cupos_destino'][0];
        $this->assertEquals(5, $cupo['destinadas']);
        $this->assertEquals(39, $cupo['disponibles']);

        $registroSinCupo = DotacionDocenteDistribucion::orderBy('id')->firstOrFail();
        $this->assertArrayNotHasKey('destino_cupo', $registroSinCupo->antecedente);
        $this->get($this->url('gestionar', $this->payload(['anio' => 2027, 'corregir' => $registroSinCupo->id])))
            ->assertOk()->assertSee('Cupo de destino (opcional)')->assertSee('Destinación sin cupo vinculado.');
        $this->put($this->url('update', [$registroSinCupo->id]), $this->payload([
            'anio' => 2027, 'horas' => 3, 'destino_cupo' => null, 'observacion' => null, 'motivo_correccion' => 'Ajuste de las horas destinadas.',
        ]))->assertSessionHasErrors('observacion');
    }

    public function test_contratas_reparte_horas_entre_bloques_y_conserva_el_bloque_tras_reemplazar(): void
    {
        $this->prepararTablasCalculo();
        foreach ([
            ['99000010-K', 'Contrata mixta por bloque sintética', 'Pedagogía en Educación Básica'],
            ['99000011-K', 'Contrata de párvulos sintética', 'Pedagogía en Educación de Párvulos'],
        ] as [$rut, $nombre, $titulo]) {
            DB::table('reemplazos_personal')->insert([
                'establecimiento_id' => $this->destino->id, 'rbd' => $this->destino->rbd, 'rut' => $rut,
                'nombre' => $nombre, 'anio' => 2026, 'mes' => 11, 'jornada' => 30, 'tipocontrato' => 'CONTRATA',
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'synthetic-bloque-'.$rut,
            ]);
            DB::table('declaracion_sostenedores')->insert([
                'rbd' => $this->destino->rbd, 'rut' => $rut, 'nombres' => $nombre,
                'nombre_titulo' => $titulo, 'nombre_funcion' => 'DOCENTE', 'estamento' => 'DOCENTE',
            ]);
        }
        foreach ([
            ['99000010-K', 'otra_funcion', 8],
            ['99000010-K', 'pie_educadora_diferencial', 12],
            ['99000011-K', 'reserva_no_normativa', 7],
        ] as [$rut, $tipo, $horas]) {
            DotacionDocenteAsignacion::create([
                'establecimiento_id' => $this->destino->id, 'anio' => 2027, 'estado' => 'activa', 'docente_rut' => $rut,
                'docente_rut_normalizado' => str_replace('-', '', $rut), 'tipo_asignacion' => $tipo,
                'horas_contrato' => $horas, 'asignatura_nombre' => 'Asignación sintética',
            ]);
        }
        foreach ([$this->origen, $this->destino] as $ee) {
            app(DotacionRevisionService::class)->finalizar($ee->id, 2027, auth()->id());
        }
        DB::table('dotacion_matricula_revision_2027')->insert([
            'rbd' => $this->origen->rbd, 'comuna' => 'Comuna A', 'equipo' => 'UATP', 'matricula' => 'sube',
        ]);
        $this->fuentes = [$this->fila(['anio' => 2027, 'bloque' => 'pie'])];
        $filtros = ['vista' => 'contratas', 'establecimiento_id' => $this->destino->id];
        foreach (['plan_estudio' => ['99000010K', 8], 'pie' => ['99000010K', 12], 'parvularia' => ['99000011K', 7]] as $bloque => [$rut, $horas]) {
            $respuesta = $this->get($this->url('revision-2027', $filtros + ['bloque' => $bloque]))->assertOk()
                ->assertSee('name="bloque" value="'.$bloque.'"', false);
            $docente = $respuesta->viewData('contratas')->sole()['docentes']->sole();
            $this->assertSame($rut, $docente['rut_normalizado']);
            $this->assertEquals($horas, $docente['contrata_mantenida_bloque']);
            $this->assertSame($bloque === 'parvularia' ? [] : [$bloque], $docente['reemplazos']->pluck('bloque')->all());
        }
        $clave = DotacionDisposicionCupos::clave('pie', 'contrata', '99000010K');
        $params = ['establecimiento' => $this->destino->id, 'clave' => $clave];
        $datos = ['grupo' => 'destinacion', 'horas' => '4.00', 'horas_pendientes' => 1200,
            'opcion' => hash('sha256', 'destino|'.DocentesDisposicionService::clave($this->fuentes[0]))];
        $volver = $this->url('revision-2027', ['vista' => 'contratas', 'bloque' => 'pie']).'#contrata-'.$this->destino->id.'-'.$clave;
        $this->post($this->url('contratas.cobertura.store', $params), $datos)->assertRedirect($volver)->assertSessionHasNoErrors();
        $registro = DotacionDocenteDistribucion::sole();
        $this->delete($this->url('contratas.cobertura.destroy', $params), ['cobertura' => $registro->solicitud_uuid])->assertRedirect($volver);
    }

    public function test_contratas_muestra_asignaturas_y_cursos_imputados_y_filtra_antes_de_paginar(): void
    {
        $this->withoutExceptionHandling();
        $this->prepararTablasCalculo();
        (require database_path('migrations/2026_07_23_160000_create_dotacion_cursos_combinados_tables.php'))->up();
        $comuna = 'Comuna sintética de contratas';
        $this->destino->update(['comuna' => $comuna, 'nombre_establecimiento' => 'Z Escuela de contrata sintética']);
        for ($numero = 1; $numero <= 8; $numero++) {
            Establecimiento::create(['rbd' => 99800 + $numero, 'cod_estab' => 'SINTETICO-'.$numero,
                'nombre_establecimiento' => 'A Escuela sin coincidencias '.$numero, 'comuna' => $comuna]);
        }
        foreach (['PLANTA' => 6, 'CONTRATA' => 20] as $contrato => $horas) {
            DB::table('reemplazos_personal')->insert(['establecimiento_id' => $this->destino->id, 'rbd' => $this->destino->rbd,
                'rut' => '99000020-K', 'nombre' => 'Docente de la contrata sintética', 'anio' => 2026, 'mes' => 11,
                'jornada' => $horas, 'tipocontrato' => $contrato, 'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE',
                'row_hash' => 'contrata-asignaturas-'.$contrato]);
        }
        $cursos = collect(['1B' => ['1° Básico A', 'A'], '2B' => ['2° Básico B', 'B'], '3B' => ['3° Básico C', 'C']])
            ->map(fn ($seccion, $codigo) => DB::table('establecimiento_cursos')->insertGetId([
                'establecimiento_id' => $this->destino->id, 'anio' => 2027,
                'curso_id' => DB::table('cursos')->where('codigo', $codigo)->value('id'),
                'nombre_seccion' => $seccion[0], 'letra' => $seccion[1], 'regimen_jec' => 'jec',
            ]));
        $combinado = DB::table('dotacion_cursos_combinados')->insertGetId(['establecimiento_id' => $this->destino->id,
            'anio' => 2027, 'nombre' => 'Curso combinado de prueba']);
        foreach ($cursos->only(['1B', '2B']) as $curso) {
            DB::table('dotacion_curso_combinado_miembros')->insert(['dotacion_curso_combinado_id' => $combinado, 'establecimiento_curso_id' => $curso]);
        }
        $base = ['establecimiento_id' => $this->destino->id, 'anio' => 2027, 'docente_rut' => '99000020-K',
            'docente_rut_normalizado' => '99000020K', 'tipo_asignacion' => 'plan_estudio', 'estado' => 'activa'];
        foreach ([
            ['asignatura_nombre' => 'Historia titular', 'establecimiento_curso_id' => $cursos['3B'], 'horas_contrato' => 6],
            ['asignatura_nombre' => 'Matemática sintética', 'establecimiento_curso_id' => $cursos['1B'], 'horas_contrato' => 8],
            ['asignatura_nombre' => 'Lenguaje sintético', 'dotacion_curso_combinado_id' => $combinado, 'horas_contrato' => 4],
            ['asignatura_nombre' => 'Ciencias del año anterior', 'anio' => 2026, 'horas_contrato' => 4],
            ['asignatura_nombre' => 'Música anulada', 'estado' => 'anulada', 'horas_contrato' => 4],
        ] as $campos) {
            DotacionDocenteAsignacion::create($campos + $base);
        }
        app(DotacionRevisionService::class)->finalizar($this->destino->id, 2027, auth()->id());

        $filtros = ['vista' => 'contratas', 'comuna' => $comuna];
        $this->get($this->url('revision-2027', $filtros))->assertOk()->assertDontSee('Docente de la contrata sintética');
        $respuesta = $this->get($this->url('revision-2027', $filtros + ['asignatura' => 'matematica']))->assertOk()
            ->assertSee('name="asignatura" value="matematica"', false)
            ->assertSee('Docente de la contrata sintética')->assertSee('Matemática sintética, Lenguaje sintético')
            ->assertSee('Curso combinado de prueba (1° Básico A + 2° Básico B)')
            ->assertDontSee('Historia titular')->assertDontSee('Ciencias del año anterior')->assertDontSee('Música anulada');
        $this->assertSame(1, $respuesta->viewData('escuelas')->total());
        $docente = $respuesta->viewData('contratas')->sole()['docentes']->sole();
        $this->assertEquals(12, $docente['contrata_mantenida_bloque']);
        $this->assertSame(['Matemática sintética', 'Lenguaje sintético'], $docente['asignaturas_bloque']);
        $this->assertSame(['1° Básico A', 'Curso combinado de prueba (1° Básico A + 2° Básico B)'], $docente['cursos_bloque']);
        $this->assertMatchesRegularExpression('/data-cobertura-guardar="[^"]*asignatura=matematica/', $respuesta->getContent());

        $this->get($this->url('revision-2027', $filtros + ['asignatura' => 'Historia']))->assertOk()
            ->assertSee('No hay contratas que coincidan')->assertDontSee('Docente de la contrata sintética');
        $this->get($this->url('revision-2027', $filtros + ['asignatura' => 'matematica', 'bloque' => 'pie']))->assertOk()
            ->assertSee('No hay contratas que coincidan');
    }

    public function test_informe_por_bloque_concilia_cupos_ajustes_y_renovaciones_con_sus_detalles(): void
    {
        $this->habilitarCoberturaVacantes();
        Schema::table('reemplazos_personal', function (Blueprint $table): void {
            $table->date('fecha_antiguedad')->nullable();
            $table->string('tramo')->nullable();
        });
        $comuna = 'Comuna sintética & del informe';
        foreach ([$this->origen, $this->destino] as $escuela) {
            $escuela->update(['comuna' => $comuna]);
        }
        $mixto = $this->vacanteParaCobertura(12);
        $concurso = $this->vacanteParaCobertura(9);
        $pendiente = $this->vacanteParaCobertura(5);
        $pie = $this->vacanteParaCobertura(20, 'pie');
        $this->vacanteParaCobertura(7, 'parvularia');
        $fueraDeComuna = Establecimiento::create(['rbd' => 99996, 'cod_estab' => 'INFORME-FUERA',
            'nombre_establecimiento' => 'Escuela fuera del informe', 'comuna' => 'Otra comuna']);
        DB::table('dotacion_contrata_habilitaciones')->insert([
            'establecimiento_id' => $fueraDeComuna->id, 'anio' => 2027, 'bloque' => 'pie', 'horas' => 5,
        ]);
        foreach ([
            $mixto => [['tipo' => 'extension', 'horas' => 2, 'nombre' => 'Docente de extensión sintético'], ['tipo' => 'confianza_adp', 'horas' => 3]],
            $concurso => ['id' => 'plan-anterior', 'tipo' => 'nueva', 'horas' => 9],
            $pendiente => [['tipo' => 'confianza_adp', 'horas' => 2]],
            $pie => [['tipo' => 'confianza_adp', 'horas' => 10]],
        ] as $id => $planes) {
            DB::table('dotacion_contrata_habilitaciones')->where('id', $id)->update(['cobertura_2027' => json_encode($planes)]);
        }
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'nombre' => 'Docente destinado al cupo sintético', 'horas' => 10, 'contrato' => 10, 'decision' => 'ajuste']),
            $this->fila(['anio' => 2027, 'nombre' => 'Docente en supresión total', 'rut' => '99000002K', 'horas' => 9, 'contrato' => 9]),
            $this->fila(['anio' => 2027, 'nombre' => 'Docente de no renovación', 'rut' => '99000003K', 'tipo_horas' => 'contrata', 'horas' => 6]),
            $this->fila(['anio' => 2027, 'nombre' => 'Docente de reemplazo sintético', 'rut' => '99000004K', 'horas' => 4, 'contrato' => 10]),
            $this->fila(['anio' => 2027, 'nombre' => '=1+1', 'rut' => '99000005K', 'bloque' => 'pie', 'horas' => 5,
                'tipo' => 'Destinación', 'destino_propuesto' => 'Destinos propuestos',
                'destinos_propuestos' => [
                    ['id' => 91, 'nombre' => 'Destino propuesto sintético', 'horas' => 2.25],
                    ['id' => 92, 'nombre' => 'Segundo destino propuesto', 'horas' => 2.75],
                ]]),
            $this->fila(['anio' => 2027, 'nombre' => 'Docente en ajuste parvulario', 'rut' => '99000006K', 'bloque' => 'parvularia', 'horas' => 6,
                'fecha_antiguedad' => null, 'tramo' => null]),
        ];
        foreach ([
            [0, 8, ['tipo' => 'cupos', 'clave' => $this->claveCupo('plan_estudio', 'VACANTE_'.$mixto)]],
            [3, 4, ['tipo' => 'contrata', 'persona' => '99000020K', 'reemplazo_contrata' => true]],
        ] as [$indice, $horas, $cupo]) {
            $fuente = $this->fuentes[$indice];
            DotacionDocenteDistribucion::create([
                'solicitud_uuid' => (string) Str::uuid(), 'anio' => 2027, 'origen_id' => $this->origen->id,
                'destino_id' => $this->destino->id, 'docente_rut_normalizado' => $fuente['rut'],
                'bloque' => 'plan_estudio', 'tipo_horas' => 'titular', 'horas' => $horas,
                'antecedente' => $fuente + ['destino_cupo' => $cupo + ['bloque' => 'plan_estudio']],
                'observacion' => 'Motivo sintético para el informe.', 'created_by' => auth()->id(),
            ]);
        }
        foreach (['PLANTA' => 6, 'CONTRATA' => 20] as $tipo => $horas) {
            DB::table('reemplazos_personal')->insert([
                'establecimiento_id' => $this->destino->id, 'rbd' => $this->destino->rbd, 'rut' => '99000020-K',
                'nombre' => 'Contrata sintética a renovar', 'anio' => 2026, 'mes' => 11, 'jornada' => $horas, 'tipocontrato' => $tipo,
                'fecha_antiguedad' => '2014-03-17', 'tramo' => 'Avanzado',
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'informe-renovacion-'.$tipo,
            ]);
        }
        DotacionDocenteAsignacion::create([
            'establecimiento_id' => $this->destino->id, 'anio' => 2027, 'docente_rut' => '99000020-K',
            'docente_rut_normalizado' => '99000020K', 'tipo_asignacion' => 'plan_estudio', 'estado' => 'activa',
            'asignatura_nombre' => 'Matemática sintética', 'horas_contrato' => 18,
        ]);

        $filtros = ['vista' => 'informe-dotacion', 'comuna' => $comuna];
        $respuesta = $this->get($this->url('revision-2027', $filtros))->assertOk()
            ->assertSee('Total de cupos y horas')->assertSee('Horas registradas sobre lo requerido')
            ->assertSee('Docente destinado al cupo sintético')->assertSee('Contrata sintética a renovar')
            ->assertSee('Motivo sintético para el informe.');
        $informe = $respuesta->viewData('informeDotacion');
        $vacantes = $informe['plan_estudio']['vacantes'];
        $this->assertSame([
            'horas' => [3, 26.0], 'nueva' => [1, 9.0], 'confianza_adp' => [2, 5.0], 'extension' => [1, 2.0],
            'otras' => [0, 0.0], 'destinacion' => [1, 7.0], 'sin_cobertura' => [1, 3.0],
        ], array_map('array_values', $vacantes['resumen']));
        $this->assertSame(1.0, $vacantes['exceso']);
        $this->assertSame(10.0, $informe['pie']['vacantes']['resumen']['sin_cobertura']['horas']);
        $this->assertSame(7.0, $informe['parvularia']['vacantes']['resumen']['sin_cobertura']['horas']);
        $docentes = $informe['plan_estudio']['docentes'];
        $this->assertSame([
            'horas' => [4, 29.0], 'destinacion' => [2, 12.0], 'pendiente_destinacion' => [0, 0.0], 'total' => [1, 9.0], 'parcial' => [1, 2.0],
            'renovar' => [1, 8.0], 'no_renovacion' => [1, 6.0], 'sin_clasificar' => [0, 0.0],
        ], array_map('array_values', $docentes['resumen']));
        $this->assertCount(2, $docentes['destinaciones']);
        $this->assertSame(6.0, $informe['parvularia']['docentes']['resumen']['parcial']['horas']);
        $this->assertSame(5.0, $informe['pie']['docentes']['resumen']['destinacion']['horas']);
        $this->assertSame(5.0, $informe['pie']['docentes']['resumen']['pendiente_destinacion']['horas']);
        $this->assertCount(0, $informe['pie']['docentes']['destinaciones']);

        $this->get($this->url('revision-2027', $filtros + ['bloque' => 'pie']))->assertOk()
            ->assertSee('Detalle de cupos · PIE')->assertSee('Destino propuesto sintético · 2,25 h propuestas')
            ->assertSee('Segundo destino propuesto · 2,75 h propuestas')->assertDontSee('Docente de no renovación');
        $filtrosOrigen = $filtros + ['establecimiento_id' => $this->origen->id];
        $urlExcel = $this->url('revision-2027', ['vista' => 'informe-dotacion', 'descargar' => 1] + $filtrosOrigen);
        $urlLaminaOrigen = $this->url('revision-2027', ['vista' => 'informe-dotacion', 'descargar_lamina' => 1] + $filtrosOrigen);
        $origen = $this->get($this->url('revision-2027', $filtrosOrigen))->assertOk()
            ->assertSee('Descargar informe Excel')->assertSee('href="'.e($urlExcel).'"', false)
            ->assertSee('Descargar lámina PowerPoint')->assertSee('href="'.e($urlLaminaOrigen).'"', false);
        $this->assertSame(0, $origen->viewData('detalleDotacion')['vacantes']->total());
        $this->assertSame(4, $origen->viewData('detalleDotacion')['docentes']->total());
        $vacio = $this->get($this->url('revision-2027', ['vista' => 'informe-dotacion', 'comuna' => 'Comuna sin coincidencias']))->assertOk();
        $this->assertSame(0, $vacio->viewData('detalleDotacion')['docentes']->total());

        $descarga = $this->get($this->url('revision-2027', $filtros + ['descargar' => 1, 'bloque' => 'pie', 'pagina_vacantes' => 99]))
            ->assertOk()->assertDownload('informe_contratas_y_vacantes_2027.xlsx')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $descarga->headers->get('Cache-Control'));
        $archivo = 'informe-contratas-vacantes.xlsx';
        Storage::disk('local')->put($archivo, $descarga->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path($archivo));
        try {
            $this->assertSame(['Resumen', 'Vacantes', 'Docentes'], $libro->getSheetNames());
            $resumen = $libro->getSheet(0);
            $this->assertStringContainsString($comuna, $resumen->getCell('A2')->getValue());
            $this->assertEquals(3, $resumen->getCell('D5')->getValue());
            $this->assertEquals(26, $resumen->getCell('F5')->getValue());

            $cupos = $libro->getSheet(1);
            $this->assertSame(9, $cupos->getHighestDataRow());
            $this->assertEquals($mixto, $cupos->getCell('A5')->getValue());
            $this->assertEquals(7, $cupos->getCell('K5')->getValue());
            $this->assertEquals(1, $cupos->getCell('M5')->getValue());
            $this->assertSame('Educación Parvularia', $cupos->getCell('D8')->getValue());
            $this->assertSame('PIE', $cupos->getCell('D9')->getValue());

            $hojaDocentes = $libro->getSheet(2);
            $docentesExcel = collect($hojaDocentes->toArray(null, false, false))->keyBy(fn ($fila) => $fila[1]);
            $this->assertSame('Fecha de antigüedad', $hojaDocentes->getCell('Q4')->getValue());
            $this->assertSame('Tramo', $hojaDocentes->getCell('R4')->getValue());
            $this->assertSame('A4:R'.$hojaDocentes->getHighestDataRow(), $hojaDocentes->getAutoFilter()->getRange());
            $this->assertSame('dd-mm-yyyy', $hojaDocentes->getStyle('Q5')->getNumberFormat()->getFormatCode());
            $this->assertSame('2010-01-01', Date::excelToDateTimeObject($docentesExcel['99000001K'][16])->format('Y-m-d'));
            $this->assertSame('Inicial', $docentesExcel['99000001K'][17]);
            $this->assertSame('2014-03-17', Date::excelToDateTimeObject($docentesExcel['99000020K'][16])->format('Y-m-d'));
            $this->assertSame('Avanzado', $docentesExcel['99000020K'][17]);
            $this->assertNull($docentesExcel['99000006K'][16]);
            $this->assertNull($docentesExcel['99000006K'][17]);
            $this->assertEquals(8, $docentesExcel['99000020K'][10]);
            $this->assertStringContainsString('Motivo sintético para el informe.', $docentesExcel['99000001K'][15]);
            $this->assertStringContainsString('Destino propuesto sintético · 2,25 h propuestas', $docentesExcel['99000005K'][15]);
            $this->assertStringContainsString('Segundo destino propuesto · 2,75 h propuestas', $docentesExcel['99000005K'][15]);
            $ultimaDocente = $hojaDocentes->getHighestDataRow();
            $this->assertSame('=1+1', $hojaDocentes->getCell('A'.$ultimaDocente)->getValue());
            $this->assertSame(DataType::TYPE_STRING, $hojaDocentes->getCell('A'.$ultimaDocente)->getDataType());
        } finally {
            $libro->disconnectWorksheets();
        }

        $descargaLamina = $this->get($this->url('revision-2027', $filtros + ['descargar_lamina' => 1, 'bloque' => 'pie', 'pagina_vacantes' => 99]));
        $lamina = $this->xmlLamina($descargaLamina);
        $this->assertSame($comuna, $lamina->evaluate("string(//p:sp[p:nvSpPr/p:cNvPr[@name='Alcance']]//a:t)"));
        $this->assertSame('62,3 %', $lamina->evaluate("string(//p:sp[p:nvSpPr/p:cNvPr[@name='Cobertura horaria']]//a:t)"));
        $this->assertSame('5 / 53', $lamina->evaluate('string((//a:tbl)[1]/a:tr[2]/a:tc[5]//a:t)'));
        $this->assertSame('1 / 3', $lamina->evaluate('string((//a:tbl)[1]/a:tr[8]/a:tc[2]//a:t)'));
        $this->assertSame('3 / 20', $lamina->evaluate('string((//a:tbl)[1]/a:tr[8]/a:tc[5]//a:t)'));
        $this->assertSame('1 / 8', $lamina->evaluate('string((//a:tbl)[2]/a:tr[8]/a:tc[5]//a:t)'));
        $this->assertStringNotContainsString('99000001K', $lamina->evaluate('string(//p:sld)'));

        $laminaOrigen = $this->xmlLamina($this->get($urlLaminaOrigen));
        $this->assertStringContainsString($this->origen->nombre_establecimiento,
            $laminaOrigen->evaluate("string(//p:sp[p:nvSpPr/p:cNvPr[@name='Alcance']]//a:t)"));
        $this->assertSame('0 / 0', $laminaOrigen->evaluate('string((//a:tbl)[1]/a:tr[2]/a:tc[5]//a:t)'));
        $this->assertSame('Sin horas de cupos en la selección',
            $laminaOrigen->evaluate("string(//p:sp[p:nvSpPr/p:cNvPr[@name='Base del porcentaje']]//a:t)"));
    }

    private function xmlLamina(TestResponse $respuesta): \DOMXPath
    {
        $respuesta->assertOk()->assertDownload('lamina_ejecutiva_contratas_vacantes_2027.pptx')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $archivo = 'lamina-del-informe.pptx';
        Storage::disk('local')->put($archivo, $respuesta->streamedContent());
        $paquete = new \ZipArchive;
        $this->assertTrue($paquete->open(Storage::disk('local')->path($archivo)));
        $doc = new \DOMDocument;
        try {
            $this->assertTrue($doc->loadXML($paquete->getFromName('ppt/slides/slide1.xml'), LIBXML_NONET));
            $this->assertFalse($paquete->getFromName('ppt/slides/slide2.xml'));
        } finally {
            $paquete->close();
        }
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');

        return $xpath;
    }

    public function test_justificados_compara_aula_2026_y_2027_aunque_se_quiten_las_asignaciones(): void
    {
        $this->prepararTablasCalculo();
        foreach (['99000001-K', '99000002-K'] as $rut) {
            DB::table('reemplazos_personal')->insert([
                'establecimiento_id' => $this->origen->id, 'rbd' => $this->origen->rbd, 'rut' => $rut,
                'nombre' => 'Docente sintético', 'anio' => 2026, 'mes' => 11, 'jornada' => 44, 'tipocontrato' => 'PLANTA',
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'synthetic-variacion-'.$rut,
            ]);
        }
        foreach ([
            [2026, '99000001-K', 'plan_estudio', 18, 12],
            [2027, '99000001-K', 'otra_funcion', 8, null],
            [2026, '99000002-K', 'plan_estudio', 15, 10],
        ] as [$anio, $rut, $tipo, $contrato, $aula]) {
            DotacionDocenteAsignacion::create([
                'establecimiento_id' => $this->origen->id, 'anio' => $anio, 'estado' => 'activa',
                'docente_rut' => $rut, 'docente_rut_normalizado' => str_replace('-', '', $rut),
                'tipo_asignacion' => $tipo, 'horas_contrato' => $contrato, 'horas_plan_pedagogicas' => $aula,
            ]);
        }
        $this->fuentes = [
            $this->fila(['anio' => 2027, 'nombre' => 'De aula a funciones sintético']),
            $this->fila(['anio' => 2027, 'rut' => '99000002K', 'nombre' => 'Sin aula sintético']),
        ];
        $respuesta = $this->get($this->url('revision-2027', ['vista' => 'justificados', 'bloque' => 'plan_estudio']))
            ->assertOk()->assertSee('Variación de funciones 2026–2027')->assertSee('Sin aula asignada en 2027')->assertSee('2026 12 · 2027 0');
        $filas = $respuesta->viewData('justificados')->keyBy('rut');
        $this->assertSame('De aula a funciones', $filas['99000001K']['variacion']['estado']);
        $this->assertSame(-12.0, $filas['99000001K']['variacion']['cambios']['aula']['diferencia']);
        $this->assertSame(8.0, $filas['99000001K']['variacion']['cambios']['otras']['ahora']);
        $this->assertSame(-10.0, $filas['99000002K']['variacion']['cambios']['aula']['diferencia']);
        $this->get($this->url('revision-2027', ['vista' => 'justificados', 'bloque' => 'parvularia']))->assertOk()
            ->assertSee('No hay docentes con justificación vigente en este bloque')->assertDontSee('Sin aula sintético');
    }

    public function test_vacante_muestra_cursos_y_asignaturas_vigentes_y_guarda_el_perfil_docente(): void
    {
        $this->prepararTablasCalculo();
        foreach (['2026_01_30_173934_create_areas_desempeno_tables.php',
            '2026_07_23_160000_create_dotacion_cursos_combinados_tables.php',
            '2026_12_07_140000_add_ensenanza_revision_to_dotacion_contrata_habilitaciones.php'] as $archivo) {
            (require database_path('migrations/'.$archivo))->up();
        }

        $cupos = DB::table('dotacion_contrata_habilitaciones');
        $id = $cupos->insertGetId(['establecimiento_id' => $this->origen->id, 'anio' => 2027, 'bloque' => 'plan_estudio',
            'horas' => 25, 'titulo' => 'Título original sintético', 'funcion' => 'Función histórica sintética']);
        $curso = DB::table('establecimiento_cursos')->insertGetId(['establecimiento_id' => $this->origen->id, 'anio' => 2027,
            'curso_id' => DB::table('cursos')->where('codigo', '1B')->value('id'), 'letra' => 'A',
            'nombre_seccion' => '1° Básico A', 'regimen_jec' => 'jec']);
        $otroCurso = DB::table('establecimiento_cursos')->insertGetId(['establecimiento_id' => $this->origen->id, 'anio' => 2027,
            'curso_id' => DB::table('cursos')->where('codigo', '1M')->value('id'), 'letra' => 'B',
            'nombre_seccion' => '1° Medio B', 'regimen_jec' => 'jec']);
        $combinado = DB::table('dotacion_cursos_combinados')->insertGetId(['establecimiento_id' => $this->origen->id,
            'anio' => 2027, 'nombre' => 'Curso combinado sintético']);
        foreach ([$curso, $otroCurso] as $miembro) {
            DB::table('dotacion_curso_combinado_miembros')->insert(['dotacion_curso_combinado_id' => $combinado, 'establecimiento_curso_id' => $miembro]);
        }

        $asignacion = ['establecimiento_id' => $this->origen->id, 'anio' => 2027, 'docente_rut' => 'VACANTE-'.$id,
            'docente_rut_normalizado' => 'VACANTE_'.$id, 'establecimiento_curso_id' => $curso, 'tipo_asignacion' => 'plan_estudio',
            'asignatura_nombre' => 'Matemática sintética', 'estado' => 'activa', 'horas_contrato' => 5];
        foreach ([[], ['asignatura_nombre' => 'MATEMÁTICA SINTÉTICA'],
            ['dotacion_curso_combinado_id' => $combinado, 'asignatura_nombre' => 'Lenguaje sintético'],
            ['estado' => 'anulada', 'asignatura_nombre' => 'Asignatura anulada sintética'],
            ['anio' => 2026, 'asignatura_nombre' => 'Asignatura anterior sintética'],
            ['horas_contrato' => 0, 'asignatura_nombre' => 'Asignatura sin horas sintética'],
            ['establecimiento_id' => $this->destino->id, 'asignatura_nombre' => 'Asignatura de otro RBD sintética']] as $cambios) {
            DotacionDocenteAsignacion::create(array_replace($asignacion, $cambios));
        }
        DB::table('areas_desempeno')->insert([
            ['id' => 1, 'estamento' => 'docente', 'activo' => true, 'nombre' => 'Área docente sintética A'],
            ['id' => 2, 'estamento' => 'docente', 'activo' => true, 'nombre' => 'Área docente sintética B'],
            ['id' => 3, 'estamento' => 'asistente', 'activo' => true, 'nombre' => 'Área asistente sintética'],
        ]);

        $filtros = ['vista' => 'vacantes', 'bloque' => 'plan_estudio', 'establecimiento_id' => $this->origen->id, 'page' => 1];
        $editar = $this->url('revision-2027', $filtros + ['editar' => $id]);
        $guardar = $this->url('vacantes.ensenanza.update', ['cupo' => $id, 'establecimiento_id' => $this->origen->id, 'page' => 1]);
        $lista = $this->url('revision-2027', $filtros);
        $respuesta = $this->get($editar)->assertOk()->assertSee('1° Básico A')->assertSee('Curso combinado sintético')
            ->assertSee('Matemática sintética, Lenguaje sintético')->assertSee('Enseñanza Básica, Enseñanza Media')
            ->assertSee('Área docente sintética A')->assertDontSee('Área asistente sintética');
        $perfil = $respuesta->viewData('perfiles')[$id];
        $this->assertSame(['basica', 'media'], $perfil['niveles']);
        $this->assertSame(['1° Básico A', 'Curso combinado sintético (1° Básico A + 1° Medio B)'], $perfil['cursos']);
        $this->assertSame(['Matemática sintética', 'Lenguaje sintético'], $perfil['asignaturas']);

        $this->from($editar)->patch($guardar, ['niveles' => ['inventado'], 'areas' => [3]])
            ->assertRedirect($editar)->assertSessionHasErrors(['niveles.0', 'areas.0']);
        $this->get($editar)->assertOk()->assertSee('vacante-areas-error');
        $this->patch($guardar, ['niveles' => ['media', 'pie'], 'areas' => [1, 2], 'titulo' => 'Alterado'])
            ->assertSessionHasNoErrors()->assertRedirect($lista.'#vacante-'.$id);
        $this->get($lista)->assertOk()->assertSee('Enseñanza Media, PIE')->assertSee('Área docente sintética A, Área docente sintética B')
            ->assertSee('Detectado por las horas asignadas: Enseñanza Básica, Enseñanza Media')->assertSee('Título original sintético');
        $this->assertDatabaseHas('dotacion_contrata_habilitaciones', ['id' => $id, 'titulo' => 'Título original sintético',
            'funcion' => 'Función histórica sintética', 'horas' => 25]);
        $this->assertDatabaseCount('dotacion_docente_asignaciones', 7);

        $this->patch($guardar, [])->assertSessionHasNoErrors()->assertRedirect();
        $this->get($lista)->assertOk()->assertSee('Sin nivel asignado')->assertSee('Sin área asignada')->assertSee('Lenguaje sintético');
        $this->assertSame(['niveles' => [], 'areas' => []], json_decode($cupos->where('id', $id)->value('ensenanza_revision'), true));
    }

    public function test_vacante_muestra_funciones_asignadas_cuando_no_hay_asignaturas(): void
    {
        $this->prepararTablasCalculo();
        (require database_path('migrations/2026_12_07_140000_add_ensenanza_revision_to_dotacion_contrata_habilitaciones.php'))->up();
        $cupo = DB::table('dotacion_contrata_habilitaciones')->insertGetId(['establecimiento_id' => $this->origen->id,
            'anio' => 2027, 'bloque' => 'plan_estudio', 'horas' => 44]);
        $curso = DB::table('establecimiento_cursos')->insertGetId(['establecimiento_id' => $this->origen->id, 'anio' => 2027,
            'curso_id' => DB::table('cursos')->where('codigo', '1B')->value('id'), 'nombre_seccion' => '1° Básico A', 'regimen_jec' => 'jec']);
        $asignacion = ['establecimiento_id' => $this->origen->id, 'anio' => 2027, 'docente_rut' => 'VACANTE-'.$cupo,
            'docente_rut_normalizado' => 'VACANTE_'.$cupo, 'estado' => 'activa', 'horas_contrato' => 4];
        foreach ([
            ['tipo_asignacion' => 'plan_normativo', 'asignatura_nombre' => 'Plan de convivencia sintético'],
            ['tipo_asignacion' => 'funcion_directiva', 'asignatura_nombre' => 'Inspectoría sintética'],
            ['tipo_asignacion' => 'funcion_tecnico_pedagogica', 'asignatura_nombre' => 'Coordinación PIE sintética'],
            ['tipo_asignacion' => 'otra_funcion', 'asignatura_nombre' => 'Biblioteca sintética'],
            ['tipo_asignacion' => 'funcion_tecnico_pedagogica', 'asignatura_nombre' => 'Taller comunitario sintético', 'dotacion_funcion_id' => 12],
            ['tipo_asignacion' => 'funcion_directiva', 'asignatura_nombre' => 'INSPECTORÍA SINTÉTICA'],
            ['tipo_asignacion' => 'pie_colaborativo', 'asignatura_nombre' => 'Trabajo colaborativo PIE', 'establecimiento_curso_id' => $curso],
            ['tipo_asignacion' => 'reserva_no_normativa', 'asignatura_nombre' => 'Horas reservadas sintéticas'],
            ['tipo_asignacion' => 'otra_funcion', 'asignatura_nombre' => 'Función anulada sintética', 'estado' => 'anulada'],
            ['tipo_asignacion' => 'otra_funcion', 'asignatura_nombre' => 'Función de otro año sintética', 'anio' => 2026],
            ['tipo_asignacion' => 'otra_funcion', 'asignatura_nombre' => 'Función de otro RBD sintética', 'establecimiento_id' => $this->destino->id],
        ] as $campos) {
            DotacionDocenteAsignacion::create(array_replace($asignacion, $campos));
        }

        $lista = ['vista' => 'vacantes'];
        $respuesta = $this->get($this->url('revision-2027', $lista))->assertOk();
        $respuesta->assertSeeInOrder(['data-label="Horas por contratar"', 'data-label="Acción"', 'Editar enseñanza'], false)
            ->assertSee('Funciones asignadas')->assertDontSee('Horas reservadas sintéticas')->assertDontSee('Trabajo colaborativo PIE');
        $perfil = $respuesta->viewData('perfiles')[$cupo];
        $this->assertSame([], $perfil['asignaturas']);
        $this->assertSame([
            'Plan normativo · Plan de convivencia sintético',
            'Función directiva · Inspectoría sintética',
            'Función técnico-pedagógica · Coordinación PIE sintética',
            'Función no normativa · Biblioteca sintética',
            'Función no normativa · Taller comunitario sintético',
        ], $perfil['funciones']);

        $editar = $this->url('revision-2027', $lista + ['editar' => $cupo]);
        $formulario = $this->get($editar)->assertOk()->assertSee('Editar enseñanza del cupo');
        $this->assertSame(2, substr_count($formulario->getContent(), 'Función no normativa · Biblioteca sintética'));

        DotacionDocenteAsignacion::create($asignacion + ['tipo_asignacion' => 'plan_estudio', 'asignatura_nombre' => 'Matemática sintética']);
        $this->get($editar)->assertOk()->assertSee('Asignaturas: Matemática sintética')->assertDontSee('Biblioteca sintética');
    }

    public function test_edicion_de_ensenanza_exige_migracion_y_un_cupo_de_2027_visible(): void
    {
        $cupo = DB::table('dotacion_contrata_habilitaciones')->insertGetId(['establecimiento_id' => $this->origen->id,
            'anio' => 2026, 'bloque' => 'plan_estudio', 'horas' => 25]);
        $editar = $this->url('vacantes.ensenanza.update', [$cupo]);
        $this->patch($editar)->assertStatus(503);

        $migracion = require database_path('migrations/2026_12_07_140000_add_ensenanza_revision_to_dotacion_contrata_habilitaciones.php');
        $migracion->up();
        $migracion->up();
        $this->patch($editar)->assertNotFound();
        $this->assertDatabaseHas('dotacion_contrata_habilitaciones', ['id' => $cupo, 'anio' => 2026, 'ensenanza_revision' => null]);
    }

    public function test_selector_muestra_referencia_separada_y_permanece_disponible_con_cero(): void
    {
        $this->withoutExceptionHandling();
        $this->necesidades[$this->destino->id] = array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), ['cupos' => 3, 'contrata' => 7, 'horas' => 10, 'personas' => 2]);
        $this->get($this->url('gestionar', $this->payload()))->assertOk()
            ->assertSee('Por contratar: 9 h asignadas')->assertSee('Horas renovables: 21 h')->assertSee('fuero maternal o gremial')
            ->assertSee('Docentes a contrata por renovar')->assertSee('Buscar establecimientos de destino')
            ->assertSee('plan_estudio.personas_contrata')->assertSee('parvularia.personas_contrata')->assertSee('pie.personas_contrata');
        $this->necesidades = [];
        $this->get($this->url('gestionar', $this->payload()))->assertOk()->assertSee('Horas renovables: 0 h');
        $this->withExceptionHandling();
        $this->post($this->url(), $this->payload(['horas' => 20]))->assertSessionHasErrors('destino_cupo');
    }

    public function test_rollback_de_correccion_conserva_version_activa_ante_fallo_de_insert(): void
    {
        $this->guardar();
        DotacionDocenteDistribucion::creating(fn () => throw new \RuntimeException('Fallo sintético.'));
        try {
            app(DocentesDisposicionService::class)->guardar($this->payload(['horas' => 5, 'motivo_correccion' => 'Ajuste sintético de prueba.']), auth()->id(), 1);
            $this->fail('Debe revertir la corrección.');
        } catch (\RuntimeException $e) { $this->assertSame('Fallo sintético.', $e->getMessage()); }
        finally { DotacionDocenteDistribucion::flushEventListeners(); }
        $this->assertNull(DotacionDocenteDistribucion::sole()->anulada_at);
    }

    public function test_migracion_repetible_y_reversion_preservan_historial(): void
    {
        $this->guardar(); $m = require database_path('migrations/2026_11_06_170000_create_dotacion_docente_distribuciones_table.php');
        $m->up(); $m->down();
        $this->assertSame(1, DotacionDocenteDistribucion::count());
    }

    public function test_fuentes_por_bloque_distinguen_total_parcial_y_retiro_sin_duplicar_horas(): void
    {
        $base = ['rut' => '99000001-K', 'nombre' => 'Docente sintético', 'titulo' => 'Título sintético', 'contrato_considerado' => 44,
            'prelacion' => '3. Titular · Avanzado', 'estado_titular' => 'Vigente', 'estado_contrata' => 'Vigente'];
        $informe = ['bloques' => ['plan_estudio' => ['filas' => [array_replace($base, ['horas_titular' => 20, 'horas_contrata' => 4])]],
            'pie' => ['filas' => [array_replace($base, ['horas_titular' => 20, 'horas_contrata' => 0])]]]];
        $datos = new DotacionDisposicionDatos;
        $filas = $datos->filas($this->origen, 2028, $informe);
        $this->assertCount(3, $filas); $this->assertSame(2, $filas->where('tipo', 'Supresión total')->count());
        $informe['bloques']['pie']['filas'] = [];
        $this->assertSame('Supresión parcial', $datos->filas($this->origen, 2028, $informe)->first()['tipo']);
        $nr = DotacionNoRenovacion::create(['establecimiento_id' => $this->origen->id, 'anio' => 2028, 'docente_rut_normalizado' => '99000001K',
            'docente_nombre' => 'Docente sintético', 'titulo' => 'Título sintético', 'bloque' => 'plan_estudio', 'horas_contrata' => 44,
            'justificacion' => 'No renovación sintética.', 'asignaciones_anteriores' => []]);
        DB::table('dotacion_contrata_habilitaciones')->insert([
            ['establecimiento_id' => $this->origen->id, 'anio' => 2028, 'bloque' => 'plan_estudio', 'horas' => 10, 'no_renovacion_id' => $nr->id],
            ['establecimiento_id' => $this->origen->id, 'anio' => 2028, 'bloque' => 'pie', 'horas' => 34, 'no_renovacion_id' => $nr->id],
        ]);
        $filas = $datos->filas($this->origen, 2028, $informe);
        $this->assertCount(2, $filas); $this->assertEquals(44, $filas->sum('horas'));
        $this->assertSame(['no_renovacion'], $filas->pluck('fuente')->unique()->values()->all());
        $this->assertEquals(0, $datos->filas($this->origen, 2027, ['bloques' => []])->count());
    }

    public function test_filtros_separan_supresion_total_parcial_y_conservan_enlaces_historicos(): void
    {
        $this->fuentes = [
            $this->fila(['rut' => '99000001K', 'nombre' => 'Parcial sintética']),
            $this->fila(['rut' => '99000002K', 'nombre' => 'Total sintética', 'tipo' => 'Supresión total', 'horas' => 44]),
            $this->fila(['rut' => '99000003K', 'nombre' => 'Contrata sintética', 'tipo_horas' => 'contrata', 'tipo' => 'No renovación']),
            $this->fila(['rut' => '99000004K', 'nombre' => 'Destinación sintética', 'tipo_horas' => 'contrata', 'tipo' => 'Destinación',
                'destino_propuesto_id' => $this->destino->id, 'destino_propuesto' => '99991 · Destino sintético']),
        ];
        foreach (['supresion_parcial' => 'Parcial sintética', 'supresion_total' => 'Total sintética', 'contrata' => 'Contrata sintética',
            'destinacion' => 'Destinación sintética'] as $tipo => $nombre) {
            $response = $this->get($this->url('index', ['anio' => 2028, 'tipo' => $tipo]))->assertOk();
            $this->assertSame([$nombre], $response->viewData('items')->pluck('nombre')->all());
            $response->assertDontSee('Supresión total o parcial');
        }
        $this->assertCount(2, $this->get($this->url('index', ['anio' => 2028, 'tipo' => 'titular']))->viewData('items'));

        $origen = array_intersect_key($this->fuentes[3], array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']));
        $gestion = $this->get($this->url('gestionar', $origen))->assertOk();
        $documento = new \DOMDocument();
        @$documento->loadHTML($gestion->getContent());
        $selector = new \DOMXPath($documento);
        $this->assertSame((string) $this->destino->id, $selector->evaluate('string(//select[@id="dis-destino"]/option[@selected]/@value)'));
    }

    public function test_filtros_de_titulo_nivel_y_area_se_combinan_y_no_inventan_antecedentes(): void
    {
        $this->fuentes = [
            $this->fila(['nivel_ensenanza' => 'basica', 'areas_ensenanza' => [['id' => 4, 'nombre' => 'Ciencias sintéticas']]]),
            $this->fila(['rut' => '99000002K', 'bloque' => 'pie', 'nivel_ensenanza' => 'pie',
                'areas_ensenanza' => [['id' => 5, 'nombre' => 'Apoyo sintético']]]),
            $this->fila(['rut' => '99000003K', 'titulo' => 'Título histórico']),
        ];
        $response = $this->get($this->url('index', ['anio' => 2028, 'titulo' => 'Pedagogía sintética', 'nivel' => 'basica', 'area' => '4']))->assertOk();
        $this->assertSame(['99000001K'], $response->viewData('items')->pluck('rut')->all());
        $response->assertSee('nivel=basica')->assertSee('area=4');
        $this->assertSame(0, $response->viewData('conteos')->get('pie', 0));
        $response = $this->get($this->url('index', ['anio' => 2028, 'nivel' => 'sin_informar', 'area' => 'sin_informar']))->assertOk();
        $this->assertSame(['99000003K'], $response->viewData('items')->pluck('rut')->all());
        $this->get($this->url('index', ['anio' => 2028, 'nivel' => 'inventado']))->assertSessionHasErrors('nivel');
    }

    public function test_destinos_filtran_horas_antes_de_contar_contratas_y_separan_tres_bloques(): void
    {
        $base = ['persona' => '99000002K', 'tipo' => 'contrata', 'titulo' => 'Pedagogía sintética', 'niveles' => ['basica'], 'area' => 'Ciencias sintéticas'];
        $referencias = array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), ['detalles' => []]);
        $referencias['plan_estudio']['detalles'] = [array_replace($base, ['horas' => 4]), array_replace($base, ['horas' => 3]),
            array_replace($base, ['persona' => 'VACANTE_1', 'tipo' => 'cupos', 'horas' => 6]),
            array_replace($base, ['persona' => '99000003K', 'horas' => 8, 'area' => 'Matemática sintética'])];
        $referencias['pie']['detalles'] = [array_replace($base, ['horas' => 5, 'niveles' => ['pie']])];
        $this->necesidades[$this->destino->id] = DotacionDisposicionDatos::filtrarReferenciasDestino($referencias);
        $response = $this->get($this->url('gestionar', $this->payload() + ['destino_titulo' => 'Pedagogía sintética',
            'destino_nivel' => 'basica', 'destino_area' => 'Ciencias sintéticas']))->assertOk();
        $destino = $response->viewData('destinos')->sole();
        $this->assertSame(7.0, $destino['bloques']['plan_estudio']['contrata']);
        $this->assertSame(6.0, $destino['bloques']['plan_estudio']['cupos']);
        $this->assertSame(1, $destino['bloques']['plan_estudio']['personas_contrata']);
        $this->assertSame(1, $destino['bloques']['plan_estudio']['personas_cupos']);
        $this->assertSame(0.0, $destino['bloques']['pie']['contrata']);
        $response->assertSee('Contratas: 1')->assertSee('Horas renovables: 7 h')->assertSee('Por contratar: 6 h asignadas');
        $this->assertSame(0, $this->get($this->url('gestionar', $this->payload() + ['destino_area' => 'Sin coincidencias']))->viewData('destinos')->count());
    }

    public function test_cache_reutiliza_fuentes_al_cambiar_de_pestana_y_abrir_detalle_pero_guardado_es_actual(): void
    {
        config(['dotacion_disposicion.cache_seconds' => 120]);
        $lecturas = 0;
        $mock = \Mockery::mock(DotacionDisposicionDatos::class);
        $mock->shouldReceive('datos')->andReturnUsing(function ($ee, $anio) use (&$lecturas): array {
            $lecturas++;
            return ['filas' => collect($this->fuentes)->where('origen_id', $ee->id)->where('anio', $anio)->values()];
        });
        $this->app->instance(DotacionDisposicionDatos::class, $mock);
        $service = app(DocentesDisposicionService::class);
        $service->listado(2028, true);
        $this->assertSame(2, $lecturas);
        $service->listado(2028, true);
        $service->detalle($this->payload(), true);
        $this->assertSame(2, $lecturas, 'La navegación no debe reconstruir la dotación de todos los establecimientos.');
        $this->fuentes[0]['horas'] = 5;
        $this->post($this->url(), $this->payload(['horas' => 10]))->assertSessionHasErrors('horas');
        $this->assertSame(3, $lecturas, 'Guardar consulta otra vez la fuente dentro de la transacción.');
        $this->assertSame(0, DotacionDocenteDistribucion::count());
    }

    public function test_cache_se_invalida_despues_del_commit_y_no_publica_cambios_revertidos(): void
    {
        config(['dotacion_disposicion.cache_seconds' => 120]);
        $cache = app(\App\Services\Dotacion\DisposicionLecturaCache::class);
        $llamadas = 0;
        $leer = function () use ($cache, &$llamadas) {
            return $cache->recordar('prueba-confirmacion', function () use (&$llamadas) { return ++$llamadas; });
        };
        $this->assertSame(1, $leer());
        DB::beginTransaction();
        DB::table('establecimientos')->where('id', $this->origen->id)->update(['nombre_establecimiento' => 'Cambio que se revierte']);
        $this->assertSame(1, $leer());
        DB::rollBack();
        $this->assertSame(1, $leer());
        DB::beginTransaction();
        DB::table('establecimientos')->where('id', $this->origen->id)->update(['nombre_establecimiento' => 'Cambio confirmado']);
        $this->assertSame(1, $leer());
        DB::commit();
        $this->assertSame(2, $leer());
        $cache->invalidar();
        $this->assertSame(3, $leer());
    }

    public function test_periodos_del_padron_se_consultan_una_vez_en_el_calculo_compartido(): void
    {
        $this->prepararTablasCalculo();
        DB::table('reemplazos_personal')->insert(['establecimiento_id' => $this->origen->id, 'rbd' => $this->origen->rbd,
            'rut' => '99000001K', 'nombre' => 'Dato sintético', 'anio' => 2026, 'mes' => 10, 'row_hash' => 'periodo-sintetico']);
        $lecturas = 0;
        DB::listen(function ($event) use (&$lecturas): void {
            if (str_contains(strtolower($event->sql), 'select distinct') && str_contains($event->sql, 'reemplazos_personal')) { $lecturas++; }
        });
        $padron = app(\App\Services\Padron\PadronPeriodoService::class);
        \App\Support\DotacionLecturaCache::ejecutar(function () use ($padron): void {
            $this->assertSame(2026, $padron->anioDisponibleParaDotacion(2027));
            $padron->periodos()->pop();
            $padron->periodos()->first()->anio = 2000;
            $this->assertSame(2026, $padron->anioDisponibleParaDotacion(2027));
        });
        $this->assertSame(1, $lecturas);
        $padron->periodos();
        $this->assertSame(2, $lecturas, 'La memoria de cálculo se descarta al terminar.');
    }

    public function test_fuentes_conservan_nivel_y_areas_de_la_justificacion_para_filtrar(): void
    {
        (require database_path('migrations/2026_11_11_140000_add_ensenanza_to_dotacion_justificaciones.php'))->up();
        DotacionSobredotacionJustificacion::create(['establecimiento_id' => $this->origen->id, 'anio' => 2028,
            'docente_rut_normalizado' => '99000001K', 'bloque' => 'plan_estudio', 'tipo_horas' => 'titular',
            'horas_detectadas' => 5, 'justificacion' => 'Antecedente sintético.', 'nivel_ensenanza' => 'basica',
            'areas_ensenanza' => [['id' => 4, 'nombre' => 'Área histórica sintética']]]);
        $informe = ['bloques' => ['plan_estudio' => ['filas' => [['rut' => '99000001K', 'nombre' => 'Docente sintético',
            'contrato_considerado' => 44, 'horas_titular' => 5, 'horas_contrata' => 0]]]]];
        $fila = (new DotacionDisposicionDatos)->filas($this->origen, 2028, $informe)->sole();
        $this->assertSame('basica', $fila['nivel_ensenanza']);
        $this->assertSame([['id' => 4, 'nombre' => 'Área histórica sintética']], $fila['areas_ensenanza']);
    }

    protected function prepararTablasCalculo(): void
    {
        Schema::table('modules', function (Blueprint $t): void {
            foreach (['name', 'section', 'icon'] as $c) { $t->string($c)->nullable(); }
            $t->integer('sort')->default(0); $t->timestamps();
        });
        foreach (['2026_01_29_000001_create_reemplazos_personal_table.php', '2026_05_18_130000_create_cursos_table.php',
            '2026_05_18_140000_create_planes_estudio_tables.php', '2026_05_18_160000_create_planes_estudio_bloques_table.php',
            '2026_05_18_190000_create_establecimiento_cursos_table.php', '2026_05_25_160000_create_establecimiento_curso_pie_table.php',
            '2026_05_25_183000_create_docente_horas_proporciones_table.php', '2026_05_26_190000_create_dotacion_funciones_tables.php',
            '2026_05_28_210000_create_dotacion_docente_asignaciones_table.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::create('declaracion_sostenedores', function (Blueprint $t): void {
            $t->id(); foreach (['rbd', 'rut', 'nombres', 'nombre_titulo', 'nombre_funcion', 'estamento'] as $c) { $t->string($c); }
        });
    }

    public function test_integracion_con_calculo_real_sin_alterar_personal_ni_asignaciones(): void
    {
        $this->prepararTablasCalculo();
        foreach ([$this->origen, $this->destino] as $ee) {
            DB::table('reemplazos_personal')->insert(['establecimiento_id' => $ee->id, 'rbd' => $ee->rbd, 'rut' => '99000001-K', 'nombre' => 'Docente sintético',
                'anio' => 2026, 'mes' => 10, 'jornada' => 44, 'tipocontrato' => $ee->id === $this->origen->id ? 'PLANTA' : 'CONTRATA',
                'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'synthetic-'.$ee->id]);
            DB::table('declaracion_sostenedores')->insert(['rbd' => $ee->rbd, 'rut' => '99000001-K', 'nombres' => 'Docente sintético',
                'nombre_titulo' => 'Pedagogía en Educación Básica', 'nombre_funcion' => 'DOCENTE', 'estamento' => 'DOCENTE']);
        }
        $cupo = DB::table('dotacion_contrata_habilitaciones')->insertGetId(['establecimiento_id' => $this->destino->id, 'anio' => 2026, 'bloque' => 'plan_estudio', 'horas' => 20]);
        foreach ([['99000001-K', '99000001K', 8], ['VACANTE-'.$cupo, 'VACANTE_'.$cupo, 6]] as [$rut, $normalizado, $horas]) {
            \App\Models\DotacionDocenteAsignacion::create(['establecimiento_id' => $this->destino->id, 'anio' => 2026, 'docente_rut' => $rut,
                'docente_rut_normalizado' => $normalizado, 'docente_nombre' => 'Docente sintético', 'tipo_asignacion' => 'otra_funcion', 'horas_contrato' => $horas, 'estado' => 'activa']);
        }
        foreach ([\App\Support\DotacionEstablecimientoCalculator::class, \App\Support\DotacionAsignacionCalculator::class] as $class) {
            foreach (['schemaTableCache', 'schemaColumnCache'] as $p) { (new \ReflectionProperty($class, $p))->setValue(null, []); }
        }
        try {
            $datos = new DotacionDisposicionDatos;
            $fuentes = $datos->datos($this->origen, 2026)['filas'];
            $this->assertSame('Supresión total', $fuentes->sole()['tipo']); $this->assertEquals(44, $fuentes->sole()['horas']);
            $this->assertSame(['titular' => 44.0, 'contrata' => 0.0], $fuentes->sole()['contrato_por_tipo']);
            $referencias = $datos->referenciasDestino($this->destino, 2026);
            $this->assertSame(6.0, $referencias['plan_estudio']['cupos']);
            $this->assertSame(8.0, $referencias['plan_estudio']['contrata']);
            $antes = DB::table('reemplazos_personal')->get()->toJson(); $asignadas = DB::table('dotacion_docente_asignaciones')->get()->toJson();
            foreach ([$this->origen, $this->destino] as $ee) { app(DotacionRevisionService::class)->finalizar($ee->id, 2026, auth()->id()); }
            $claveCupo = DotacionDisposicionCupos::opciones($referencias, collect())->firstWhere('tipo', 'cupos')['clave'];
            (new DocentesDisposicionService($datos))->guardar($this->payload(['anio' => 2026, 'horas' => 30, 'destino_cupo' => $claveCupo]), auth()->id());
            $this->assertSame($antes, DB::table('reemplazos_personal')->get()->toJson());
            $this->assertSame($asignadas, DB::table('dotacion_docente_asignaciones')->get()->toJson());
        } finally {
            foreach ([\App\Support\DotacionEstablecimientoCalculator::class, \App\Support\DotacionAsignacionCalculator::class] as $class) {
                foreach (['schemaTableCache', 'schemaColumnCache'] as $p) { (new \ReflectionProperty($class, $p))->setValue(null, []); }
            }
        }
    }

    public function test_revisiones_por_ano_limitan_nomina_destinos_y_guardado_aun_con_formulario_antiguo(): void
    {
        $this->fuentes[] = $this->fila(['anio' => 2027]);
        $this->assertCount(0, app(DocentesDisposicionService::class)->listado(2027));
        $this->guardar();
        $revision = \App\Models\DotacionEstablecimientoRevision::where('establecimiento_id', $this->destino->id)->sole();
        app(DotacionRevisionService::class)->reabrir($this->destino->id, 2028, $revision->id, 'Revisión sintética pendiente de ajuste.', auth()->id());
        $this->assertCount(0, app(DocentesDisposicionService::class)->destinos(2028, 'plan_estudio', $this->origen->id));
        $this->post($this->url(), $this->payload(['horas' => 1]))->assertSessionHasErrors('destino_id');
        $revision = \App\Models\DotacionEstablecimientoRevision::where('establecimiento_id', $this->origen->id)->sole();
        app(DotacionRevisionService::class)->reabrir($this->origen->id, 2028, $revision->id, 'Revisión sintética pendiente del origen.', auth()->id());
        $this->get($this->url('index', ['anio' => 2028]))->assertOk()->assertDontSee('Docente sintético');
        $this->post($this->url(), $this->payload(['horas' => 1]))->assertSessionHasErrors('origen_id');
        $this->get($this->url('gestionar', $this->payload()))->assertOk()->assertSee('no está revisado y finalizado')->assertDontSee('Guardar distribución');
        $this->post($this->url('anular', [1]), ['anio' => 2028, 'motivo' => 'Anulación permitida tras reapertura.'])->assertRedirect();
        $this->assertNotNull(DotacionDocenteDistribucion::sole()->anulada_at);
        $this->assertFalse(DotacionRevisionService::finalizado($this->origen->id, 2027));
    }

    public function test_revision_http_exige_confirmacion_motivo_ano_y_conserva_ciclos(): void
    {
        $finalizar = route('admin.dotacion-establecimiento.revision.finalizar', $this->origen->id);
        $reabrir = route('admin.dotacion-establecimiento.revision.reabrir', $this->origen->id);
        $this->post($finalizar, ['anio' => 2027])->assertSessionHasErrors('confirmacion');
        $this->post($finalizar, ['anio' => 2027, 'confirmacion' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($finalizar, ['anio' => 2027, 'confirmacion' => 1])->assertRedirect();
        $revision = \App\Models\DotacionEstablecimientoRevision::where('anio', 2027)->sole();
        $this->post($reabrir, ['anio' => 2028, 'revision_id' => $revision->id, 'motivo' => 'Otro año sintético.'])->assertNotFound();
        $this->post($reabrir, ['anio' => 2027, 'revision_id' => $revision->id])->assertSessionHasErrors('motivo');
        $this->post($reabrir, ['anio' => 2027, 'revision_id' => $revision->id, 'motivo' => 'Reapertura sintética para nueva revisión.'])->assertRedirect();
        $this->assertFalse(DotacionRevisionService::finalizado($this->origen->id, 2027));
        $this->post($finalizar, ['anio' => 2027, 'confirmacion' => 1])->assertRedirect();
        $this->assertSame(2, \App\Models\DotacionEstablecimientoRevision::where('anio', 2027)->count());
        $this->assertTrue(DotacionRevisionService::finalizado($this->origen->id, 2028));
        $this->assertNotNull($revision->fresh()->reabierta_at);
        $this->assertSame(auth()->id(), $revision->finalizada_by);
        $m = require database_path('migrations/2026_11_06_170100_create_dotacion_establecimiento_revisiones_table.php');
        $m->up(); $m->down();
        $this->assertSame(4, \App\Models\DotacionEstablecimientoRevision::count());
    }

    public function test_permite_24_horas_en_cupo_de_19_y_bloquea_otro_docente_con_formulario_antiguo(): void
    {
        $this->fuentes = [$this->fila(['horas' => 24]), $this->fila(['rut' => '99000002K'])];
        $this->necesidades[$this->destino->id] = $this->referenciasCupo(19, 'pie');
        $this->guardar(['horas' => 24, 'destino_cupo' => $this->claveCupo('pie')]);
        $registro = DotacionDocenteDistribucion::sole();
        $this->assertEquals(19, $registro->antecedente['destino_cupo']['horas']);
        $this->assertEquals(19, $registro->antecedente['destino_cupo']['disponibles']);
        $this->assertEquals(24, $registro->horas);
        $response = $this->get($this->url('gestionar', $this->payload(['rut' => '99000002K'])))->assertOk()
            ->assertSee('Ya destinado')->assertSee('Cupo de destino')->assertSee('data-disposicion-cupos-lista', false);
        $cupo = $response->viewData('destinos')->sole()['cupos_destino'][0];
        $this->assertEquals(24, $cupo['destinadas']); $this->assertEquals(0, $cupo['disponibles']);
        $this->assertSame($registro->id, $cupo['destinaciones'][0]['id']);
        $this->post($this->url(), $this->payload(['rut' => '99000002K', 'horas' => 1, 'destino_cupo' => $this->claveCupo('pie')]))
            ->assertSessionHasErrors('destino_cupo');
        $this->assertSame(1, DotacionDocenteDistribucion::count());
    }

    public function test_destinacion_parcial_descuenta_solo_horas_vinculadas_y_anular_libera_el_cupo(): void
    {
        $this->necesidades[$this->destino->id] = $this->referenciasCupo(19);
        $this->guardar(['horas' => 12.25]);
        $service = app(DocentesDisposicionService::class);
        $cupo = $service->destinos(2028, 'plan_estudio', $this->origen->id)->sole()['cupos_destino'][0];
        $this->assertSame('Parcialmente destinado', $cupo['estado']); $this->assertEquals(6.75, $cupo['disponibles']);
        $this->guardar(['horas' => 6.75]);
        $this->assertEquals(0, $service->destinos(2028, 'plan_estudio', $this->origen->id)->sole()['cupos_destino'][0]['disponibles']);
        $this->post($this->url(), $this->payload(['horas' => 0.01]))->assertSessionHasErrors('destino_cupo');
        $this->post($this->url('anular', [1]), ['anio' => 2028, 'motivo' => 'Liberación sintética de horas vinculadas.'])->assertRedirect();
        $this->assertEquals(12.25, $service->destinos(2028, 'plan_estudio', $this->origen->id)->sole()['cupos_destino'][0]['disponibles']);
        $this->guardar(['horas' => 12.25]);
    }

    public function test_correccion_libera_su_version_y_cambia_cupo_conservando_historial(): void
    {
        $refs = $this->referenciasCupo(20);
        $refs['pie'] = $this->referenciasCupo(10, 'pie')['pie'];
        $this->necesidades[$this->destino->id] = $refs;
        $this->guardar(['horas' => 20]);
        $response = $this->get($this->url('gestionar', $this->payload(['corregir' => 1])))->assertOk();
        $this->assertEquals(20, collect($response->viewData('destinos')->sole()['cupos_destino'])->firstWhere('bloque', 'plan_estudio')['disponibles']);
        $this->put($this->url('update', [1]), $this->payload(['horas' => 20, 'destino_cupo' => $this->claveCupo('pie'),
            'motivo_correccion' => 'Cambio sintético al cupo PIE seleccionado.']))->assertSessionHasNoErrors()->assertRedirect();
        $cupos = collect(app(DocentesDisposicionService::class)->destinos(2028, 'plan_estudio', $this->origen->id)->sole()['cupos_destino']);
        $this->assertEquals(20, $cupos->firstWhere('bloque', 'plan_estudio')['disponibles']);
        $this->assertEquals(20, $cupos->firstWhere('bloque', 'pie')['destinadas']);
        $this->assertEquals(0, $cupos->firstWhere('bloque', 'pie')['disponibles']);
        $this->assertSame($this->claveCupo(), DotacionDocenteDistribucion::find(1)->antecedente['destino_cupo']['clave']);
        $this->assertSame($this->claveCupo('pie'), DotacionDocenteDistribucion::find(2)->antecedente['destino_cupo']['clave']);
    }

    public function test_no_se_puede_omitir_falsificar_o_cambiar_cupo_con_mismo_uuid(): void
    {
        foreach ([null, str_repeat('a', 64)] as $clave) {
            $this->post($this->url(), $this->payload(['destino_cupo' => $clave]))->assertSessionHasErrors('destino_cupo');
        }
        $this->post($this->url(), $this->payload(['destino_cupo' => ['alterado']]))->assertSessionHasErrors('destino_cupo');
        $payload = $this->payload();
        $this->post($this->url(), $payload)->assertSessionHasNoErrors();
        $this->post($this->url(), $payload)->assertSessionHasNoErrors();
        $this->post($this->url(), array_replace($payload, ['destino_cupo' => str_repeat('a', 64)]))->assertStatus(409);
        $this->assertSame(1, DotacionDocenteDistribucion::count());
    }

    public function test_ocupacion_actual_no_se_guarda_en_cache_ni_cambia_con_filtros(): void
    {
        config(['dotacion_disposicion.cache_seconds' => 120]);
        $refs = $this->referenciasCupo(10);
        $refs['plan_estudio']['detalles'][] = array_replace($refs['plan_estudio']['detalles'][0], ['horas' => 9, 'area' => 'Otra área']);
        $this->necesidades[$this->destino->id] = DotacionDisposicionDatos::filtrarReferenciasDestino($refs);
        $service = app(DocentesDisposicionService::class);
        $this->assertEquals(19, $service->destinos(2028, 'plan_estudio', $this->origen->id, true)->sole()['cupos_destino'][0]['disponibles']);
        $this->guardar(['horas' => 12]);
        $this->assertEquals(7, $service->destinos(2028, 'plan_estudio', $this->origen->id, true)->sole()['cupos_destino'][0]['disponibles']);
        $response = $this->get($this->url('gestionar', $this->payload() + ['destino_area' => 'Otra área']))->assertOk();
        $this->assertEquals(7, $response->viewData('destinos')->sole()['cupos_destino'][0]['disponibles']);
        $this->assertEquals(19, $response->viewData('destinos')->sole()['cupos_destino'][0]['horas']);
    }

    public function test_disponibilidad_se_separa_por_destino_y_ano_y_rechaza_cupo_de_otro_destino(): void
    {
        $otro = Establecimiento::create(['rbd' => 99993, 'cod_estab' => 'SYNTHETIC-4', 'nombre_establecimiento' => 'Otro destino sintético']);
        app(DotacionRevisionService::class)->finalizar($otro->id, 2028, auth()->id());
        $this->necesidades[$otro->id] = $this->referenciasCupo(19, 'pie', 'VACANTE_2');
        $this->post($this->url(), $this->payload(['destino_id' => $otro->id]))->assertSessionHasErrors('destino_cupo');
        $this->guardar(['horas' => 10]);
        $this->guardar(['horas' => 10, 'destino_id' => $otro->id, 'destino_cupo' => $this->claveCupo('pie', 'VACANTE_2')]);
        foreach ([$this->origen, $this->destino] as $ee) { app(DotacionRevisionService::class)->finalizar($ee->id, 2029, auth()->id()); }
        $this->assertEquals(44, app(DocentesDisposicionService::class)->destinos(2029, 'plan_estudio', $this->origen->id)->sole()['cupos_destino'][0]['disponibles']);
    }

    public function test_historico_sin_cupo_se_puede_consultar_corregir_y_anular(): void
    {
        $this->guardar();
        $registro = DotacionDocenteDistribucion::sole();
        $antecedente = $registro->antecedente; unset($antecedente['destino_cupo']);
        $registro->forceFill(['antecedente' => $antecedente])->save();
        $this->get($this->url('gestionar', $this->payload(['corregir' => $registro->id])))->assertOk()->assertSee('Registro histórico sin cupo vinculado.');
        $this->put($this->url('update', [$registro->id]), $this->payload(['horas' => 5, 'destino_cupo' => null,
            'motivo_correccion' => 'Corrección sintética de registro histórico.']))->assertSessionHasNoErrors();
        $nuevo = DotacionDocenteDistribucion::whereNull('anulada_at')->sole();
        $this->assertArrayNotHasKey('destino_cupo', $nuevo->antecedente);
        $this->post($this->url('anular', [$nuevo->id]), ['anio' => 2028, 'motivo' => 'Anulación sintética de registro histórico.'])->assertRedirect();
    }

    public function test_cupo_que_desaparece_rechaza_altas_y_permite_regularizar_vinculacion_existente(): void
    {
        $this->guardar();
        $this->necesidades[$this->destino->id] = $this->referenciasCupo(19, 'pie');
        $this->get($this->url('gestionar', $this->payload(['corregir' => 1])))->assertOk()->assertSee('Cupo de la distribución actual');
        $this->put($this->url('update', [1]), $this->payload(['horas' => 5,
            'motivo_correccion' => 'Regularización sintética de cupo retirado.']))->assertSessionHasNoErrors();
        $this->post($this->url(), $this->payload(['horas' => 1]))->assertSessionHasErrors('destino_cupo');
    }

    public function test_exceder_destino_mantiene_limite_del_saldo_de_origen(): void
    {
        $this->necesidades[$this->destino->id] = $this->referenciasCupo(19);
        $this->post($this->url(), $this->payload(['horas' => 21]))->assertSessionHasErrors('horas');
        $this->assertSame(0, DotacionDocenteDistribucion::count());
    }

    public function test_vista_general_presenta_marcas_anuales_y_establecimientos_pendientes(): void
    {
        $this->prepararTablasCalculo();
        $this->withoutExceptionHandling();
        $this->get(route('admin.dotacion-establecimiento.index', ['anio' => 2028]))->assertOk()
            ->assertSee('Revisión 2028')->assertSee('Revisado y finalizado')->assertSee('Reabrir revisión')->assertSee('Cuenta de prueba');
        $this->get(route('admin.dotacion-establecimiento.index', ['anio' => 2026]))->assertOk()
            ->assertSee('Pendiente de revisión')->assertSee('Guardar revisión finalizada')->assertDontSee('Confirmar reapertura');
    }
}

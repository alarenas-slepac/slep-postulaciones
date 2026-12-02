<?php

namespace Tests\Feature;

use App\Jobs\ProcesarCostosMaeReemplazo;
use App\Models\SolicitudReemplazoJornada;
use App\Services\MaeCostoReemplazoReader;
use App\Support\TipoReemplazo;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedSecurityTestCase;

class InformeSolicitudesReemplazoTest extends IsolatedSecurityTestCase
{
    private const RUTA = 'gestion.informes.solicitudes-reemplazo';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        (require database_path('migrations/2026_12_02_120000_create_reemplazo_mae_costos.php'))->up();
        (require database_path('migrations/2026_02_03_144224_create_modules_table.php'))->up();
        Schema::create('establecimientos', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre_establecimiento')->nullable();
            $table->string('comuna')->nullable();
            $table->boolean('sala_cuna')->default(false);
        });
        Schema::create('reemplazos_personal', function (Blueprint $table): void {
            $table->id();
            $table->string('estatuto');
        });
        Schema::create('areas_desempeno', function (Blueprint $table): void {
            $table->id();
            $table->string('slug');
            $table->string('estamento');
        });
        Schema::create('solicitudes_reemplazo', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('establecimiento_id')->nullable();
            $table->unsignedBigInteger('reemplazo_personal_id')->nullable();
            $table->unsignedBigInteger('area_desempeno_id')->nullable();
            $table->string('tipo_reemplazo');
            $table->string('estado');
            $table->date('fecha_inicio');
            $table->date('fecha_inicio_trabajo')->nullable();
            $table->date('fecha_termino')->nullable();
            $table->timestamp('reemplazo_ajuste_at')->nullable();
            $table->string('rut_reemplazo_normalizado')->nullable();
            $table->unsignedBigInteger('postulant_profile_id')->nullable();
            $table->unsignedBigInteger('contrato_trabajo_postulant_profile_id')->nullable();
            $table->string('aaee_categoria')->nullable();
            $table->string('contrato_trabajo_docx_path')->nullable();
            $table->string('resolucion_docente_docx_path')->nullable();
            $table->string('resolucion_docente_firmada_pdf_path')->nullable();
            $table->timestamps();
        });
        Schema::create('solicitud_reemplazo_jornadas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('solicitud_reemplazo_id');
            $table->string('financiamiento');
            $table->decimal('titular_total', 8, 2)->default(0);
            $table->decimal('reemplazo_total', 8, 2)->default(0);
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_02_140000_add_solicitado_total_to_solicitud_reemplazo_jornadas.php'))->up();

        DB::table('establecimientos')->insert([
            ['id' => 1, 'comuna' => 'SAN PEDRO', 'sala_cuna' => false],
            ['id' => 2, 'comuna' => 'San Pedro de la Paz', 'sala_cuna' => false],
            ['id' => 3, 'comuna' => 'Lota', 'sala_cuna' => true],
        ]);
        DB::table('reemplazos_personal')->insert([
            ['id' => 1, 'estatuto' => 'DOCENTE'], ['id' => 2, 'estatuto' => 'A.A.E.E.'],
        ]);
        DB::table('areas_desempeno')->insert(['id' => 1, 'slug' => 'educadora', 'estamento' => 'docente']);

        $tipo = TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN;
        $maternidad = TipoReemplazo::LICENCIA_MATERNAL;
        $registros = [
            [1, 1, null, $tipo, '2026-01-01 00:00:00', 'pendiente_uatp'],
            [2, 1, null, TipoReemplazo::LICENCIA_MEDICA_GENERAL_ANTERIOR, '2026-01-31 23:59:59', 'rechazada_uatp'],
            [1, 2, null, $tipo, '2026-01-22 09:00:00', 'aceptada'],
            [3, null, 1, $maternidad, '2026-02-06 10:00:00', 'pendiente_uatp'],
            [2, 2, null, $maternidad, '2026-02-08 10:00:00', 'cerrado'],
            [null, null, null, 'Otras', '2026-03-22 10:00:00', 'anulada'],
            [1, 1, null, $tipo, '2027-01-01 00:00:00', 'pendiente_uatp'],
        ];
        foreach ($registros as [$establecimiento, $personal, $area, $tipo, $fecha, $estado]) {
            DB::table('solicitudes_reemplazo')->insert([
                'establecimiento_id' => $establecimiento, 'reemplazo_personal_id' => $personal,
                'area_desempeno_id' => $area, 'tipo_reemplazo' => $tipo, 'created_at' => $fecha,
                'fecha_inicio' => '2026-11-10', 'estado' => $estado,
            ]);
        }
        DB::table('solicitud_reemplazo_jornadas')->insert([
            ['solicitud_reemplazo_id' => 5, 'financiamiento' => 'JUNJI'],
            ['solicitud_reemplazo_id' => 5, 'financiamiento' => 'VTF'],
        ]);
    }

    public function test_cuenta_por_mes_de_ingreso_y_distingue_tipo_comuna_estamento_y_junji(): void
    {
        $this->actingAs($this->testUser(role: 3))->get(route(self::RUTA, ['anio' => 2026, 'desde' => 1, 'hasta' => 12]))
            ->assertOk()
            ->assertViewHas('total', 6)
            ->assertViewHas('grafico', fn ($grafico) => $grafico['meses']->pluck('total')->all() === [3, 2, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0])
            ->assertViewHas('paginador', function ($detalle): bool {
                $docente = $detalle->getCollection()->firstWhere('grupo', 'Docentes');
                return $docente['total'] === 2 && $docente['comuna'] === 'San Pedro de la Paz';
            })
            ->assertSee('JUNJI · Docentes')->assertSee('JUNJI · Asistentes de la Educación')
            ->assertSee('Sin comuna informada')->assertSee('Descargar gráfico PDF')->assertSee('Descargar tabla Excel');
    }

    public function test_exportaciones_respetan_los_filtros_y_validan_el_acceso(): void
    {
        DB::table('solicitudes_reemplazo')->where('id', 5)->update([
            'fecha_inicio' => '2026-02-25',
            'fecha_inicio_trabajo' => '2026-03-02',
            'fecha_termino' => '2026-03-04',
        ]);
        $filtros = [
            'anio' => 2026, 'desde' => 2, 'hasta' => 2, 'tipo' => TipoReemplazo::LICENCIA_MATERNAL, 'comuna' => 'San Pedro de la Paz',
            'ambito' => 'junji', 'estamento' => 'aaee', 'desglose' => 'comuna',
        ];
        $this->actingAs($this->testUser(role: 3))->get(route(self::RUTA, $filtros))
            ->assertOk()->assertViewHas('total', 1)
            ->assertSee('Días solicitados')->assertSee('Días autorizados')
            ->assertViewHas('grafico', fn ($grafico) => $grafico['meses'][0]['dias_solicitados'] === 8
                && $grafico['meses'][0]['dias_autorizados'] === 3);
        $excel = $this->get(route(self::RUTA, $filtros + ['formato' => 'excel']))
            ->assertOk()->assertDownload('solicitudes-reemplazo-2026.xlsx');
        $ruta = $excel->baseResponse->getFile()->getPathname();
        try {
            $libro = IOFactory::createReader('Xlsx')->load($ruta);
            $hoja = $libro->getActiveSheet();
            $this->assertSame(['2026-02', $filtros['tipo'], $filtros['comuna'], 'Asistentes de la Educación', 'JUNJI', 1],
                $hoja->rangeToArray('A2:F2', null, true, false)[0]);
            $this->assertSame('Total', (string) $hoja->getCell('A3')->getValue());
            $this->assertSame(1, $hoja->getCell('F3')->getValue());
            $this->assertSame([[8, 3], [8, 3]], $hoja->rangeToArray('J2:K3', null, true, false));
            $this->assertSame([[8, 3], [8, 3]], $libro->getSheetByName('Resumen mensual')->rangeToArray('L2:M3', null, true, false));
            $libro->disconnectWorksheets();
        } finally {
            File::delete($ruta);
        }

        Storage::disk('local')->makeDirectory('fuentes-informe');
        $fuentes = Storage::disk('local')->path('fuentes-informe');
        config(['dompdf.options.font_dir' => $fuentes, 'dompdf.options.font_cache' => $fuentes]);
        $pdf = $this->withoutExceptionHandling()->get(route(self::RUTA, $filtros + ['formato' => 'pdf']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->withExceptionHandling();
        $this->actingAs($this->testUser(2))->get(route(self::RUTA, ['formato' => 'excel']))->assertForbidden();
    }

    public function test_las_duraciones_son_inclusivas_y_omiten_fechas_faltantes_o_invertidas(): void
    {
        $zonaAnterior = date_default_timezone_get();
        date_default_timezone_set('America/Santiago');
        try {
            foreach ([
                [1, '2026-09-06', null, '2026-09-07'],
                [2, '2026-09-07', '2026-09-08', '2026-09-06'],
                [3, '2026-09-07', '2026-09-07', '2026-09-07'],
                [4, '2026-09-07', '2026-09-07', null],
            ] as [$id, $inicio, $inicioTrabajo, $termino]) {
                DB::table('solicitudes_reemplazo')->where('id', $id)->update([
                    'fecha_inicio' => $inicio, 'fecha_inicio_trabajo' => $inicioTrabajo, 'fecha_termino' => $termino,
                ]);
            }

            $this->actingAs($this->testUser(role: 3))
                ->get(route(self::RUTA, ['anio' => 2026, 'desde' => 1, 'hasta' => 2]))
                ->assertOk()
                ->assertViewHas('grafico', fn ($grafico) =>
                    $grafico['meses']->pluck('dias_solicitados')->all() === [3, 0]
                    && $grafico['meses']->pluck('dias_autorizados')->all() === [1, 0])
                ->assertViewHas('paginador', function ($detalle): bool {
                    $docentes = $detalle->getCollection()->firstWhere('grupo', 'Docentes');

                    return $docentes['dias_solicitados'] === 2 && $docentes['dias_autorizados'] === 0;
                });
        } finally {
            date_default_timezone_set($zonaAnterior);
        }
    }

    public function test_jornadas_solicitadas_y_reemplazadas_con_promedios_por_solicitud_y_cobertura_historica(): void
    {
        DB::table('solicitud_reemplazo_jornadas')->insert([
            ['solicitud_reemplazo_id' => 1, 'financiamiento' => 'SEP', 'titular_total' => 30, 'reemplazo_total' => 23.5],
            ['solicitud_reemplazo_id' => 1, 'financiamiento' => 'PIE', 'titular_total' => 14, 'reemplazo_total' => 10],
        ]);
        $jornada = SolicitudReemplazoJornada::query()->create([
            'solicitud_reemplazo_id' => 3, 'financiamiento' => 'SUBV GRAL', 'titular_total' => 35, 'reemplazo_total' => 30.25,
        ]);
        $jornada->update(['reemplazo_total' => 29.75]);
        $this->assertSame('30.25', $jornada->fresh()->solicitado_total);
        DB::table('solicitudes_reemplazo')->whereIn('id', [3, 5])->update(['reemplazo_ajuste_at' => '2026-02-09 14:00:00']);
        DB::table('solicitud_reemplazo_jornadas')->where('solicitud_reemplazo_id', 5)
            ->update(['titular_total' => 20, 'reemplazo_total' => 14]);

        $rango = ['anio' => 2026, 'desde' => 1, 'hasta' => 2];
        $this->actingAs($this->testUser(role: 3))->get(route(self::RUTA, $rango))
            ->assertOk()->assertSee('Horas solicitadas')->assertSee('Horas reemplazadas')
            ->assertViewHas('horasContrato', fn ($horas) =>
                $horas['titular']['promedio'] === 39.67
                && $horas['solicitadas'] === ['total' => 63.75, 'casos' => 2, 'promedio' => 31.88]
                && $horas['reemplazadas'] === ['total' => 57.75, 'casos' => 2, 'promedio' => 28.88])
            ->assertViewHas('grafico', fn ($grafico) =>
                $grafico['meses'][0]['horas_contrato']['titular']['promedio'] === 39.5
                && $grafico['meses'][1]['horas_contrato']['solicitadas']['total'] === null);

        $excel = $this->get(route(self::RUTA, $rango + ['formato' => 'excel', 'estamento' => 'aaee']))
            ->assertOk()->assertDownload('solicitudes-reemplazo-2026.xlsx');
        $ruta = $excel->baseResponse->getFile()->getPathname();
        try {
            $libro = IOFactory::load($ruta);
            $filas = $libro->getSheetByName('Resumen mensual')->rangeToArray('N2:T4', null, true, false);
            $this->assertSame([
                [35, 30.25, 30.25, 29.75, 29.75, 1, 1],
                [40, null, null, 28, 28, 0, 1],
                [37.5, 30.25, 30.25, 57.75, 28.88, 1, 2],
            ], $filas);
            $libro->disconnectWorksheets();
        } finally {
            File::delete($ruta);
        }
    }

    public function test_rango_predeterminado_mensual_y_estados_reales(): void
    {
        $usuario = $this->testUser(role: 3);
        foreach (['aceptado', 'cerrada', 'pendiente_uatp'] as $estado) {
            DB::table('solicitudes_reemplazo')->insert([
                'estado' => $estado, 'tipo_reemplazo' => 'Otras', 'fecha_inicio' => '2026-12-18', 'created_at' => '2026-12-18 10:00:00',
            ]);
        }
        $this->actingAs($usuario)->get(route(self::RUTA, ['anio' => 2026]))->assertOk()
            ->assertViewHas('total', 4)->assertViewHas('reales', 2)->assertSee('4 (2 reales)')->assertSee('Sin MAE');
        $this->get(route(self::RUTA, ['anio' => 2026, 'desde' => 12, 'hasta' => 12]))->assertOk()
            ->assertViewHas('total', 3)->assertViewHas('reales', 2)
            ->assertViewHas('grafico', fn ($g) => $g['meses']->count() === 1);
        $this->get(route(self::RUTA, ['desde' => 12, 'hasta' => 3]))->assertSessionHasErrors('hasta');
        $this->actingAs($this->testUser(2))->post(route(self::RUTA.'.mae'))->assertForbidden();
    }

    public function test_carga_en_segundo_plano_reconcilia_rut_recargas_y_solicitudes_ambiguas(): void
    {
        (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
        config(['queue.default' => 'sync']);
        DB::table('establecimientos')->where('id', 1)->update(['nombre_establecimiento' => 'Escuela de prueba']);
        $solicitud = [
            'establecimiento_id' => 1, 'reemplazo_personal_id' => 1, 'fecha_inicio' => '2026-03-01',
            'fecha_termino' => '2026-03-31', 'estado' => 'aceptada', 'tipo_reemplazo' => 'Otras',
            'created_at' => '2026-03-02 10:00:00', 'rut_reemplazo_normalizado' => '123456785',
        ];
        DB::table('solicitudes_reemplazo')->insert($solicitud);
        $this->actingAs($this->testUser(role: 3));
        $archivo = $this->archivoMae();
        try {
            $subir = fn ($periodo) => $this->post(route(self::RUTA.'.mae'), ['periodo' => $periodo, 'mae' =>
                new UploadedFile($archivo, 'mae.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)]);
            $subir('2026-03')->assertSessionHasNoErrors()->assertRedirect();
            $subir('2026-03')->assertSessionHasNoErrors();
            $subir('2026-04')->assertSessionHasNoErrors();
            $this->assertDatabaseCount('jobs', 3);
            $this->assertDatabaseHas('jobs', ['queue' => 'mae-reemplazos']);
            $this->assertDatabaseCount('reemplazo_mae_hojas', 0);
            $this->artisan('queue:work', ['connection' => ProcesarCostosMaeReemplazo::CONEXION, '--queue' => ProcesarCostosMaeReemplazo::COLA, '--stop-when-empty' => true, '--sleep' => 0])->assertExitCode(0);
            $this->assertDatabaseHas('reemplazo_mae_cargas', ['id' => 2, 'estado' => 'procesada', 'filas' => 4]);
            $this->assertDatabaseHas('reemplazo_mae_cargas', ['id' => 3, 'estado' => 'fallida']);
            $this->assertDatabaseCount('reemplazo_mae_hojas', 2);
            $this->assertEmpty(Storage::disk('local')->allFiles('imports/costos-reemplazos'));
            $filtros = ['anio' => 2026, 'desde' => 3, 'hasta' => 4];
            $this->get(route(self::RUTA, $filtros))->assertOk()->assertViewHas('resumenCosto', fn ($r) =>
                $r['meses'] === 1 && $r['lineas'] === 4 && $r['haberes'] === 4000 && $r['empleador'] === 4332
                && $r['vinculadas'] === 4 && $r['empleador_periodo'] === 4332);
            $this->get(route(self::RUTA, $filtros + ['tipo' => 'Otras', 'comuna' => 'San Pedro de la Paz']))->assertOk()
                ->assertViewHas('reales', 1)->assertViewHas('resumenCosto', fn ($r) => $r['vinculadas'] === 4)
                ->assertViewHas('paginador', fn ($p) => $p->getCollection()->first()['costo']['empleador'] === 4332);
            $xlsx = $this->get(route(self::RUTA, $filtros + ['formato' => 'excel']))->assertOk()->baseResponse->getFile()->getPathname();
            try {
                $libro = IOFactory::load($xlsx);
                $hoja = $libro->getSheetByName('Resumen mensual');
                $this->assertEquals(4332, $hoja->getCell('F2')->getValue());
                $this->assertNull($hoja->getCell('F3')->getValue());
                $this->assertSame('Sin MAE', (string) $hoja->getCell('D3')->getValue());
                $this->assertSame(5, $libro->getSheetByName('Conciliación MAE')->getHighestDataRow());
                $libro->disconnectWorksheets();
            } finally {
                File::delete($xlsx);
            }
            DB::table('solicitudes_reemplazo')->insert($solicitud);
            $this->get(route(self::RUTA, $filtros))->assertOk()->assertViewHas('reales', 2)
                ->assertViewHas('resumenCosto', fn ($r) => $r['lineas'] === 4 && $r['vinculadas'] === 0 && $r['haberes_periodo'] === 0);
        } finally {
            File::delete($archivo);
        }
    }

    public function test_hoja_posterior_prevalece_y_los_costos_incompletos_se_distinguen_del_cero(): void
    {
        $fila = [
            'rut' => '12345678-5', 'nombre' => 'Persona de prueba', 'contrato' => 'Suplencia',
            'lugar' => 'Lugar de prueba', 'estamento' => 'docente', 'haberes' => 180, 'empleador' => null,
            'inicio' => null, 'termino' => null,
        ];
        foreach ([[2, 'SPP', [$fila]], [1, 'SPP', []], [1, 'LOTA', []]] as [$cargaId, $hoja, $registros]) {
            DB::table('reemplazo_mae_hojas')->insert(['carga_id' => $cargaId, 'periodo' => '2026-03', 'hoja' => $hoja, 'registros' => json_encode($registros)]);
        }
        DB::table('roles')->insert(['id' => 4, 'name' => 'coordinador_uatp', 'guard_name' => 'web']);
        $this->actingAs($this->testUser(role: 4));
        $rango = ['anio' => 2026, 'desde' => 3, 'hasta' => 3];
        $this->get(route(self::RUTA, $rango))->assertOk()->assertSee('Incompleto')->assertDontSee('Encolar MAE')
            ->assertViewHas('resumenCosto', fn ($r) => $r['meses'] === 1 && $r['haberes'] === 180 && $r['faltantes'] === 1);
        $this->get(route(self::RUTA, $rango + ['comuna' => 'Lota']))->assertOk()->assertViewHas('resumenCosto',
            fn ($r) => $r['meses'] === 1 && $r['haberes'] === 0 && $r['faltantes'] === 0);
        $this->post(route(self::RUTA.'.mae'))->assertForbidden();
        $xlsx = $this->get(route(self::RUTA, $rango + ['formato' => 'excel']))->assertOk()->baseResponse->getFile()->getPathname();
        try {
            $libro = IOFactory::load($xlsx);
            $this->assertNull($libro->getSheetByName('Conciliación MAE'));
            $this->assertNull($libro->getSheetByName('Resumen mensual')->getCell('F2')->getValue());
            $libro->disconnectWorksheets();
        } finally {
            File::delete($xlsx);
        }
    }

    public function test_migracion_repara_indice_si_el_ddl_quedo_incompleto(): void
    {
        Schema::table('reemplazo_mae_hojas', fn (Blueprint $table) => $table->dropUnique('rmh_periodo_hoja_carga'));
        DB::table('reemplazo_mae_hojas')->insert(['carga_id' => 1, 'hoja' => 'SPP', 'periodo' => '2026-03', 'registros' => '[]']);
        $migracion = require database_path('migrations/2026_12_02_120000_create_reemplazo_mae_costos.php');
        $migracion->up();
        $migracion->up();
        $this->assertTrue(Schema::hasIndex('reemplazo_mae_hojas', 'rmh_periodo_hoja_carga'));
        $this->assertDatabaseCount('reemplazo_mae_hojas', 1);
    }

    public function test_junji_usa_departamento_laboral_y_distingue_aportes_ausentes(): void
    {
        $libro = new Spreadsheet;
        $libro->getActiveSheet()->setTitle('JUNJI')->fromArray([
            ['rut', 'nombre', 'Tipo_de_Contrato', 'Ano_Remun', 'Mes_Remun', 'TOTAL HABERES', 'planta', 'departamento', 'comuna'],
            ['12345678-5', 'Persona de prueba', 'Reemplazo', 2026, 3, 3000, 'EDUCADORA DE PARVULOS', 'JUNJI SAN PEDRO', 'LOTA'],
        ]);
        $archivo = tempnam(sys_get_temp_dir(), 'junji-test-');
        try {
            (new Xlsx($libro))->save($archivo);
            $fila = app(MaeCostoReemplazoReader::class)->leer($archivo, '2026-03')['JUNJI'][0];
            $this->assertSame('San Pedro de la Paz', $fila['comuna_laboral']);
            $this->assertSame('docente', $fila['estamento']);
            $this->assertSame(3000, $fila['haberes']);
            $this->assertNull($fila['empleador']);
        } finally {
            $libro->disconnectWorksheets();
            File::delete($archivo);
        }
    }

    private function archivoMae(): string
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet()->setTitle('SPP');
        $hoja->fromArray([['rut', 'nombre', 'Tipo_Contrato', 'Ano_Remun', 'Mes_Remun', 'TOTAL HABERES', 'COSTO TOTAL',
            'planta', 'Ubicación', 'Seg.Inv.Sob.(Emp)', 'Seg.Cesantia (Emp)', 'ACHS', 'Aporte Adicional AFP', 'Cotización Expectativa de Vi']]);
        foreach (['Suplencia', 'Reemplazo', '(s) Contrata', 'Plazo Fijo SEP(S)', 'Contrato (s) PIE', 'Planta'] as $i => $tipo) {
            $hoja->fromArray([['12345678-5', 'Persona de prueba', $tipo, 2026, 3, 1000, $i === 0 ? 1152 : null,
                'Docente', 'Esc. de prueba', 10, 20, 10, 10, 10]], null, 'A'.($i + 2));
        }
        $archivo = tempnam(sys_get_temp_dir(), 'mae-test-');
        (new Xlsx($libro))->save($archivo);
        $libro->disconnectWorksheets();
        return $archivo;
    }
}

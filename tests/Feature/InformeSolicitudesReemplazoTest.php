<?php

namespace Tests\Feature;

use App\Support\TipoReemplazo;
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
        (require database_path('migrations/2026_02_03_144224_create_modules_table.php'))->up();
        Schema::create('establecimientos', function (Blueprint $table): void {
            $table->id();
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
        });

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
        $this->actingAs($this->testUser(role: 3))->get(route(self::RUTA, ['anio' => 2026]))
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
        $filtros = [
            'anio' => 2026, 'tipo' => TipoReemplazo::LICENCIA_MATERNAL, 'comuna' => 'San Pedro de la Paz',
            'ambito' => 'junji', 'estamento' => 'aaee', 'desglose' => 'comuna',
        ];
        $this->actingAs($this->testUser(role: 3))->get(route(self::RUTA, $filtros))
            ->assertOk()->assertViewHas('total', 1);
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
            $libro->disconnectWorksheets();
        } finally {
            File::delete($ruta);
        }

        Storage::disk('local')->makeDirectory('fuentes-informe');
        $fuentes = Storage::disk('local')->path('fuentes-informe');
        config(['dompdf.options.font_dir' => $fuentes, 'dompdf.options.font_cache' => $fuentes]);
        $pdf = $this->get(route(self::RUTA, $filtros + ['formato' => 'pdf']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->actingAs($this->testUser(2))->get(route(self::RUTA, ['formato' => 'excel']))->assertForbidden();
    }
}

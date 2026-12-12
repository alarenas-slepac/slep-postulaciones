<?php

namespace Tests\Feature;

use App\Exports\DotacionPal2027ConsolidadoExport;
use App\Exports\DotacionPal2027Export;
use App\Models\Establecimiento;
use App\Support\DotacionCursosPlanesResumenCalculator;
use App\Support\DotacionPal2027;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedSecurityTestCase;

class DotacionPalResumenesRbd2027Test extends IsolatedSecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('establecimientos', function (Blueprint $t) {
            $t->id(); $t->integer('rbd');
        });
        Schema::create('establecimiento_cursos', function (Blueprint $t) {
            $t->id(); $t->integer('establecimiento_id'); $t->integer('anio'); $t->boolean('activo'); $t->string('nombre_seccion');
        });
        Schema::create('establecimiento_curso_pie', function (Blueprint $t) {
            $t->id(); $t->integer('establecimiento_id'); $t->integer('establecimiento_curso_id'); $t->integer('anio');
            $t->integer('total_pie'); $t->integer('necesidades_transitorias'); $t->integer('necesidades_permanentes');
            $t->integer('pae_minutos')->nullable(); $t->integer('prof_educ_dif_minutos')->nullable();
        });
        (require database_path('migrations/2026_05_25_183000_create_docente_horas_proporciones_table.php'))->up();
        Schema::create('alumnos_prioritarios_porcentajes', function (Blueprint $t) {
            $t->id(); $t->integer('establecimiento_id'); $t->integer('anio'); $t->integer('porcentaje');
        });
        DB::table('alumnos_prioritarios_porcentajes')->insert(['establecimiento_id' => 1, 'anio' => 2027, 'porcentaje' => 80]);
        DB::table('establecimientos')->insert([['id' => 1, 'rbd' => 99001], ['id' => 2, 'rbd' => 99002], ['id' => 3, 'rbd' => 99003]]);
    }

    public function test_ambas_descargas_concilian_el_pal_docente_y_redondean_paec_una_vez_por_rbd(): void
    {
        $this->curso(1, 61, neep: 2, minutosDocente: 1575, seccion: '1 básico');
        $this->curso(1, 61, minutosDocente: 1710);
        $this->curso(2, 1);
        $this->curso(1, 900, activo: false);
        $this->curso(1, 900, anio: 2026);
        $this->curso(1, 900, matricula: 0);
        $this->curso(1, 900, establecimientoPie: 2);

        $primero = $this->reporte(99001, [
            ['A' => '99000001-K', 'C' => '99001', 'K' => 8, 'M' => '60/40'],
            ['A' => '99000001K', 'C' => '99001', 'R' => 3.5, 'P' => 4, 'Q' => 2.5],
        ]);
        $segundo = $this->reporte(99002, [['A' => '99000001K', 'C' => '99002', 'R' => 6]]);
        $vacio = $this->reporte(99003, []);

        foreach ([false, true] as $consolidado) {
            $path = Storage::disk('local')->path($consolidado ? 'resumenes-global.xlsx' : 'resumenes-individual.xlsx');
            if ($consolidado) {
                app(DotacionPal2027ConsolidadoExport::class)->guardarTodos([$segundo, $primero, $vacio], $path);
            } else {
                app(DotacionPal2027Export::class)->guardar($primero, $path, [$segundo, $vacio]);
            }
            $book = IOFactory::createReader('Xlsx')->setLoadSheetsOnly(['Info Funcionario (DOCENTE)', 'Tabla 60-40',
                'Tabla 65-35', 'Subvención docente por RBD', 'Profesional de apoyo PIE'])->load($path);
            try {
                $subvencion = $book->getSheetByName('Subvención docente por RBD');
                $paec = $book->getSheetByName('Profesional de apoyo PIE');
                $this->assertSame('Tabla 39: Dotación Docente preliminar 2027 por subvención.', (string) $subvencion->getCell('A1')->getValue());
                $this->assertSame(['RBD', 'Establecimiento', 'N.º docentes Subv. General', 'N.º horas Subv. General', 'N.º docentes SEP',
                    'N.º horas SEP', 'N.º docentes PIE', 'N.º horas PIE', 'N.º total de docentes', 'Total de horas docentes'],
                    $subvencion->rangeToArray('A2:J2')[0]);
                $this->assertSame('99001', (string) $subvencion->getCell('A3')->getValue());
                $this->assertSame('#,##0.0', $subvencion->getStyle('C3')->getNumberFormat()->getFormatCode());
                $this->assertSame('#,##0.00', $subvencion->getStyle('D3')->getNumberFormat()->getFormatCode());
                $this->assertEqualsWithDelta([13.5 / 26, 13.5, 2.5 / 26, 2.5, 4 / 26, 4, 20 / 26, 20],
                    $subvencion->rangeToArray('C3:J3', null, true, false)[0], 0.000001);
                $this->assertSame(['N.º', 'RBD', 'Nombre del establecimiento educacional', 'N.º cursos', 'Matrícula NEET',
                    'Matrícula NEEP', 'Horas Apoyo Docente', 'Horas Apoyo Profesional A.E.'], $paec->rangeToArray('A2:H2')[0]);
                $this->assertEquals([1, '99001', 'Escuela de prueba 99001', 2, 2, 2, 88, 3], $paec->rangeToArray('A3:H3', null, true, false)[0]);
                $total = $consolidado ? 5 : 3;
                if ($consolidado) {
                    $this->assertEqualsWithDelta([6 / 26, 6, 0, 0, 0, 0, 6 / 26, 6], $subvencion->rangeToArray('C4:J4', null, true, false)[0], 0.000001);
                    $this->assertEquals(array_fill(0, 8, 0), $subvencion->rangeToArray('C5:J5', null, true, false)[0]);
                    $this->assertEquals([2, '99002', 'Escuela de prueba 99002', 1, 1, 0, 1, 1], $paec->rangeToArray('A4:H4', null, true, false)[0]);
                }
                $this->assertEqualsWithDelta($consolidado ? 1 : 20 / 26, $subvencion->getCell('I'.($total + 1))->getCalculatedValue(), 0.000001);
                $this->assertEquals($consolidado ? 26 : 20, $subvencion->getCell('J'.($total + 1))->getCalculatedValue());
                $detalle = $book->getSheetByName('Info Funcionario (DOCENTE)');
                $ultimaFila = $consolidado ? 5 : 4;
                $horasContrato = array_sum(array_column($detalle->rangeToArray('J3:J'.$ultimaFila, null, true, false), 0));
                $this->assertEquals($horasContrato, $subvencion->getCell('J'.($total + 1))->getCalculatedValue());
                $totalPie = $consolidado ? 5 : 4;
                $this->assertSame('Total', (string) $paec->getCell('A'.$totalPie)->getValue());
                $this->assertEquals($consolidado ? [3, 3, 2, 89, 4] : [2, 2, 2, 88, 3], $paec->rangeToArray("D$totalPie:H$totalPie", null, true, false)[0]);
            } finally { $book->disconnectWorksheets(); }
        }
    }

    public function test_un_curso_con_minutos_pendientes_impide_publicar_un_total_parcial(): void
    {
        $this->curso(1, 75);
        $this->curso(1, null);
        $this->curso(2, 60, minutosDocente: null);
        $path = Storage::disk('local')->path('paec-pendiente.xlsx');
        app(DotacionPal2027ConsolidadoExport::class)->guardarTodos([$this->reporte(99001, []), $this->reporte(99002, [])], $path);
        $book = IOFactory::createReader('Xlsx')->setLoadSheetsOnly(['Profesional de apoyo PIE'])->load($path);
        try {
            $this->assertEquals([[1, 'Pendiente'], ['Pendiente', 1], ['Pendiente', 'Pendiente']],
                $book->getActiveSheet()->rangeToArray('G3:H5', null, true, false));
        } finally { $book->disconnectWorksheets(); }
    }

    public function test_tabla39_incorpora_proretencion_real_en_sep_y_en_todos_los_totales(): void
    {
        $ee = Establecimiento::findOrFail(1);
        $asignaciones = [];
        foreach (['General' => 12, 'SEP' => 6, 'PRO-RETENCIÓN' => 4, 'PIE' => 8] as $fuente => $horas) {
            $asignaciones[] = ['id' => count($asignaciones) + 1, 'tipo_asignacion' => 'otra_funcion', 'estado' => 'activa',
                'subvencion' => $fuente, 'horas_contrato' => $horas];
        }
        $export = app(DotacionPal2027Export::class);
        $docente = ['rut' => '99000001-K', 'nombre' => 'Docente de prueba', 'horas_contrato' => 30, 'horas_planta' => 30, 'asignaciones' => $asignaciones];
        $cobertura = array_replace($docente, ['rut' => '99000002-K', 'pal_cobertura' => 'Cobertura de prueba']);
        $reporte = app(DotacionPal2027::class)->construir($ee, ['docentes' => [$docente, $cobertura]], $export->tablas());
        $path = Storage::disk('local')->path('tabla39-proretencion.xlsx');
        $export->guardar($reporte, $path);
        $book = IOFactory::createReader('Xlsx')->setLoadSheetsOnly('Subvención docente por RBD')->load($path);
        try {
            $sheet = $book->getActiveSheet();
            $esperado = [24 / 30, 24, 20 / 30, 20, 16 / 30, 16, 2, 60];
            $this->assertEqualsWithDelta([$esperado, $esperado], $sheet->rangeToArray('C3:J4', null, true, false), 0.000001);
            $this->assertSame('Total', (string) $sheet->getCell('A4')->getValue());
        } finally { $book->disconnectWorksheets(); }
    }

    public function test_tabla48_muestra_modalidad_mixta_cuenta_un_curso_combinado_y_totaliza(): void
    {
        $cursos = ['rows' => [['label' => 'Básica', 'cursos' => 2, 'detalles' => [
            ['establecimiento_curso_id' => 1, 'regimen_jec' => 'Con JEC', 'matricula' => 15, 'horas' => 38, 'trabajo_colaborativo_pie' => 3],
            ['establecimiento_curso_id' => 2, 'regimen_jec' => 'Sin JEC', 'matricula' => 10, 'horas' => 38, 'trabajo_colaborativo_pie' => 3],
        ]]]];
        $grupos = [['id' => 1, 'nombre' => 'Grupo de prueba', 'activo' => true,
            'miembros' => [['id' => 1, 'matricula' => 15], ['id' => 2, 'matricula' => 10]],
            'totales' => ['horas_requeridas' => 38, 'horas_contrato' => 44.5]]];
        $cursos['resumen_cursos_planes'] = DotacionCursosPlanesResumenCalculator::build($cursos, $grupos);
        $reportes = [];
        foreach ([1, 2] as $id) {
            $ee = Establecimiento::findOrFail($id);
            $ee->nombre_establecimiento = 'Escuela de prueba '.$id;
            $ee->comuna = 'Comuna de prueba';
            $reportes[] = app(DotacionPal2027::class)->construir($ee, ['cursos' => $cursos, 'cursos_combinados' => ['grupos' => $grupos]], []);
        }
        foreach ([false, true] as $consolidado) {
            $path = Storage::disk('local')->path('tabla48-'.(int) $consolidado.'.xlsx');
            if ($consolidado) { app(DotacionPal2027ConsolidadoExport::class)->guardarTodos($reportes, $path); }
            else { app(DotacionPal2027Export::class)->guardar($reportes[0], $path); }
            $book = IOFactory::createReader('Xlsx')->setLoadSheetsOnly('Oferta educativa')->load($path);
            try {
                $sheet = $book->getActiveSheet();
                $this->assertStringStartsWith('Tabla 48', (string) $sheet->getCell('A1')->getValue());
                $this->assertEquals(['99001', 'Escuela de prueba 1', 'Comuna de prueba', 'Con JEC / Sin JEC', 25, 1, 38, 44.5, 3, 47.5],
                    $sheet->rangeToArray('A3:J3', null, true, false)[0]);
                $n = $consolidado ? 5 : 4;
                $this->assertSame('Total', (string) $sheet->getCell('A'.$n)->getValue());
                $this->assertEquals($consolidado ? [50, 2, 76, 89, 6, 95] : [25, 1, 38, 44.5, 3, 47.5],
                    $sheet->rangeToArray("E$n:J$n", null, true, false)[0]);
            } finally { $book->disconnectWorksheets(); }
        }
    }

    private function curso(int $establecimiento, ?int $minutos, int $anio = 2027, bool $activo = true, int $matricula = 1,
        ?int $establecimientoPie = null, int $neep = 0, ?int $minutosDocente = 1, string $seccion = '5 básico'): void
    {
        $id = DB::table('establecimiento_cursos')->insertGetId(['establecimiento_id' => $establecimiento, 'anio' => $anio, 'activo' => $activo, 'nombre_seccion' => $seccion]);
        DB::table('establecimiento_curso_pie')->insert(['establecimiento_id' => $establecimientoPie ?? $establecimiento,
            'establecimiento_curso_id' => $id, 'anio' => $anio, 'total_pie' => 0, 'necesidades_transitorias' => $matricula,
            'necesidades_permanentes' => $neep, 'prof_educ_dif_minutos' => $minutosDocente, 'pae_minutos' => $minutos]);
    }

    private function reporte(int $rbd, array $docentes): array
    {
        return ['rbd' => (string) $rbd, 'establecimiento' => 'Escuela de prueba '.$rbd, 'cursos' => [], 'docentes' => $docentes,
            'asistentes' => [['D' => (string) $rbd, 'I' => 44, 'K' => 10, 'L' => 12]]];
    }
}

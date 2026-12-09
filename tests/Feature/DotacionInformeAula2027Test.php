<?php

namespace Tests\Feature;

use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionDocenteDistribucion;
use App\Models\Establecimiento;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedSecurityTestCase;

class DotacionInformeAula2027Test extends IsolatedSecurityTestCase
{
    private Establecimiento $origen;
    private Establecimiento $destino;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_01_23_000001_create_establecimientos_table.php',
            '2026_05_28_210000_create_dotacion_docente_asignaciones_table.php',
            '2026_07_22_150000_add_estamento_cobertura_to_dotacion_docente_asignaciones_table.php',
            '2026_09_28_140000_create_dotacion_contrata_habilitaciones_table.php',
            '2026_11_06_170000_create_dotacion_docente_distribuciones_table.php',
            '2026_12_07_150000_add_cobertura_to_dotacion_contrata_habilitaciones.php'] as $migracion) {
            (require database_path('migrations/'.$migracion))->up();
        }
        Schema::create('modules', fn (Blueprint $tabla) => [$tabla->id(), $tabla->string('key')]);
        $this->origen = Establecimiento::create(['rbd' => 99993, 'cod_estab' => 'INFORME-1', 'nombre_establecimiento' => 'Centro sintético de origen', 'comuna' => 'Comuna A']);
        $this->destino = Establecimiento::create(['rbd' => 99994, 'cod_estab' => 'INFORME-2', 'nombre_establecimiento' => 'Centro sintético de destino', 'comuna' => 'Comuna B']);
        $this->actingAs($this->testUser(1, 3))->withSession(['active_role' => 'admin']);
        $vistas = Storage::disk('local')->path('informe-aula');
        File::ensureDirectoryExists($vistas.'/layouts');
        File::put($vistas.'/layouts/app.blade.php', '<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width, initial-scale=1">@stack("styles")</head><body>@yield("content")</body></html>');
        View::getFinder()->prependLocation($vistas);
        $this->withoutVite();
    }

    public function test_informe_incluye_ambos_grupos_y_cruza_establecimientos_antes_de_filtrar(): void
    {
        $this->asignacion(1, 2026, 'plan_normativo', ['horas_contrato' => 7]);
        $this->asignacion(1, 2026, 'otra_funcion', ['dotacion_funcion_id' => 20, 'horas_contrato' => 12]);
        $this->asignacion(1, 2027, 'acompanamiento_parvularia', ['establecimiento_id' => $this->destino->id,
            'docente_rut_normalizado' => '', 'horas_plan_pedagogicas' => 10]);
        $this->asignacion(1, 2027, 'plan_estudio', ['establecimiento_id' => $this->destino->id, 'horas_plan_pedagogicas' => 2.5]);
        $this->asignacion(2, 2026, 'plan_estudio', ['horas_plan_pedagogicas' => 15]);
        $this->asignacion(2, 2027, 'plan_estudio', ['estado' => 'inactiva', 'horas_plan_pedagogicas' => 10]);
        $this->asignacion(3, 2026, 'plan_estudio', ['horas_plan_pedagogicas' => 8]);
        $this->asignacion(3, 2027, 'pie_colaborativo', ['establecimiento_id' => $this->destino->id]);
        $this->asignacion(4, 2026, 'plan_normativo');
        $this->asignacion(4, 2026, 'plan_estudio', ['establecimiento_id' => $this->destino->id]);
        $this->asignacion(4, 2027, 'plan_estudio', ['horas_plan_pedagogicas' => 9]);
        $this->asignacion(5, 2026, 'otra_funcion', ['docente_rut' => 'VACANTE-5', 'docente_rut_normalizado' => 'VACANTE_5']);
        $this->asignacion(5, 2027, 'plan_estudio', ['docente_rut' => 'VACANTE-5', 'docente_rut_normalizado' => 'VACANTE_5', 'horas_plan_pedagogicas' => 10]);
        $this->asignacion(6, 2026, 'plan_estudio', ['estamento_cobertura' => 'asistente', 'horas_plan_pedagogicas' => 6]);
        $this->asignacion(7, 2026, 'plan_estudio');
        $this->asignacion(8, 2026, 'plan_estudio');
        $this->asignacion(8, 2027, 'otra_funcion', ['estamento_cobertura' => 'asistente', 'establecimiento_id' => $this->destino->id]);

        $respuesta = $this->get($this->url())->assertOk()
            ->assertSee('Informe de variación de aula')->assertSee('De funciones a aula')->assertSee('Sin asignación en 2027')
            ->assertSee('Funciones normativas')->assertSee('Funciones no normativas')->assertSee('12,50 h pedagógicas de aula')
            ->assertSee('15 h pedagógicas de aula')->assertSee('Aula con horas pedagógicas sin informar');
        $grupos = $respuesta->viewData('variacionesAula');
        $this->assertSame([$this->origen->id], $grupos['a-aula']->items()[0]['establecimientos_2026']);
        $this->assertSame([$this->destino->id], $grupos['a-aula']->items()[0]['establecimientos_2027']);
        $this->assertSame(['99000001-K'], $grupos['a-aula']->getCollection()->pluck('rut')->all());
        $this->assertSame(['99000002-K', '99000007-K'], $grupos['sin-asignacion']->getCollection()->pluck('rut')->all());

        $filtrado = $this->get($this->url(['comuna' => $this->destino->comuna, 'establecimiento_id' => $this->destino->id]))->assertOk()
            ->assertSee('Perfil sintético 01')->assertDontSee('Perfil sintético 02')->viewData('variacionesAula');
        $this->assertSame(1, $filtrado['a-aula']->total());
        $this->assertSame(0, $filtrado['sin-asignacion']->total());
        $this->get($this->url(['comuna' => $this->origen->comuna, 'establecimiento_id' => $this->origen->id]))->assertOk()
            ->assertSee('Perfil sintético 02')->assertDontSee('Perfil sintético 03');
    }

    public function test_informe_excluye_destinaciones_y_extensiones_vigentes_y_respeta_paginacion_y_permisos(): void
    {
        foreach (range(1, 28) as $docente) {
            $this->asignacion($docente, 2026, 'plan_estudio', ['horas_plan_pedagogicas' => 5]);
        }
        foreach ([27 => null, 26 => now()] as $docente => $anulada) {
            DotacionDocenteDistribucion::create([
                'solicitud_uuid' => (string) Str::uuid(), 'anio' => 2027,
                'origen_id' => $this->origen->id, 'destino_id' => $this->destino->id, 'docente_rut_normalizado' => '990000'.$docente.'K',
                'bloque' => 'plan_estudio', 'tipo_horas' => 'titular', 'horas' => 12, 'antecedente' => [], 'anulada_at' => $anulada,
            ]);
        }
        DB::table('dotacion_contrata_habilitaciones')->insert([
            'establecimiento_id' => $this->destino->id, 'anio' => 2027, 'bloque' => 'plan_estudio', 'horas' => 4,
            'cobertura_2027' => json_encode(['id' => 'extension-sintetica', 'tipo' => 'extension', 'horas' => 4, 'rut' => '99000028K']),
        ]);
        $filtros = ['establecimiento_id' => $this->origen->id, 'comuna' => $this->origen->comuna];
        $respuesta = $this->get($this->url($filtros))->assertOk()->assertSee('26 docentes')->assertSee('Página siguiente');
        $paginador = $respuesta->viewData('variacionesAula')['sin-asignacion'];
        $this->assertCount(25, $paginador->items());
        $this->get($paginador->nextPageUrl())->assertOk()->assertSee('Perfil sintético 26')
            ->assertDontSee('Perfil sintético 27')->assertDontSee('Perfil sintético 28');

        $this->actingAs($this->testUser(2, 1))->withSession(['active_role' => 'postulante']);
        $this->get($this->url())->assertForbidden();
        $this->get($this->url(['descargar' => 1]))->assertForbidden();
    }

    public function test_descarga_excel_con_ambos_grupos_filtrados_y_sin_limite_de_pagina(): void
    {
        $this->asignacion(0, 2026, 'plan_normativo', ['horas_contrato' => 7]);
        $this->asignacion(0, 2027, 'plan_estudio', ['establecimiento_id' => $this->destino->id,
            'docente_nombre' => '=1+1', 'horas_plan_pedagogicas' => 12.5]);
        foreach (range(1, 26) as $docente) {
            $this->asignacion($docente, 2026, 'plan_estudio', ['horas_plan_pedagogicas' => $docente === 26 ? null : 5]);
        }
        $this->asignacion(27, 2026, 'plan_estudio', ['establecimiento_id' => $this->destino->id, 'horas_plan_pedagogicas' => 9]);

        $filtros = ['comuna' => $this->origen->comuna, 'establecimiento_id' => $this->origen->id];
        $urlDescarga = $this->url(['descargar' => 1] + $filtros);
        $this->get($this->url($filtros))->assertOk()->assertSee('Descargar nómina Excel')
            ->assertSee('href="'.e($urlDescarga).'"', false);
        $respuesta = $this->get($this->url(['descargar' => 1, 'pagina_sin-asignacion' => 2] + $filtros))->assertOk()
            ->assertDownload('nomina_variacion_aula_2026_2027.xlsx')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        Storage::disk('local')->put('nomina-variacion-aula.xlsx', $respuesta->streamedContent());

        $libro = IOFactory::load(Storage::disk('local')->path('nomina-variacion-aula.xlsx'));
        try {
            $this->assertSame(['De funciones a aula', 'Sin asignación en 2027'], $libro->getSheetNames());
            $aAula = $libro->getSheet(0);
            $this->assertSame('=1+1', $aAula->getCell('A4')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $aAula->getCell('A4')->getDataType());
            $this->assertSame('99000000-K', $aAula->getCell('B4')->getValue());
            $this->assertSame('Centro sintético de origen · RBD 99993', $aAula->getCell('C4')->getValue());
            $this->assertSame('Centro sintético de destino · RBD 99994', $aAula->getCell('D4')->getValue());
            $this->assertSame(12.5, $aAula->getCell('F4')->getValue());
            $this->assertEquals(7, $aAula->getCell('G4')->getValue());

            $sinAsignacion = $libro->getSheet(1);
            $this->assertSame(29, $sinAsignacion->getHighestDataRow());
            $this->assertSame('Perfil sintético 01', $sinAsignacion->getCell('A4')->getValue());
            $this->assertSame('Perfil sintético 26', $sinAsignacion->getCell('A29')->getValue());
            $this->assertSame('Sin asignación registrada', $sinAsignacion->getCell('D29')->getValue());
            $this->assertNull($sinAsignacion->getCell('E29')->getValue());
            $this->assertEquals(0, $sinAsignacion->getCell('F29')->getValue());
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    private function asignacion(int $docente, int $anio, string $tipo, array $datos = []): void
    {
        $identificador = '990000'.sprintf('%02d', $docente);
        DotacionDocenteAsignacion::create(array_replace([
            'anio' => $anio, 'establecimiento_id' => $this->origen->id, 'estado' => 'activa',
            'docente_rut' => $identificador.'-K', 'docente_rut_normalizado' => $identificador.'K',
            'docente_nombre' => sprintf('Perfil sintético %02d', $docente), 'tipo_asignacion' => $tipo, 'horas_contrato' => 6,
        ], $datos));
    }

    private function url(array $filtros = []): string
    {
        return route('admin.dotacion-establecimiento.disposicion.revision-2027', ['vista' => 'variacion-aula'] + $filtros);
    }
}

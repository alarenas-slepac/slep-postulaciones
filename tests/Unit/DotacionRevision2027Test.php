<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\DotacionRevision2027Controller;
use App\Support\DotacionComparacionDocentes2027;
use PHPUnit\Framework\TestCase;

class DotacionRevision2027Test extends TestCase
{
    public function test_compara_aula_y_funciones_en_ambas_direcciones_y_distingue_base_ausente(): void
    {
        $funciones = DotacionComparacionDocentes2027::horas(collect([
            ['tipo_asignacion' => 'plan_normativo', 'horas_contrato' => 7],
            ['tipo_asignacion' => 'funcion_directiva', 'horas_contrato' => 5],
            ['tipo_asignacion' => 'otra_funcion', 'dotacion_funcion_id' => 1, 'horas_contrato' => 2],
            ['tipo_asignacion' => 'otra_funcion', 'horas_contrato' => 3],
            ['tipo_asignacion' => 'reserva_no_normativa', 'horas_contrato' => 4],
        ]), []);
        $aula = DotacionComparacionDocentes2027::horas(collect([
            ['tipo_asignacion' => 'plan_estudio', 'horas_contrato' => 17, 'horas_plan_pedagogicas' => 14],
            ['tipo_asignacion' => 'pie_educadora_diferencial', 'horas_contrato' => 3],
            ['tipo_asignacion' => 'plan_estudio', 'horas_contrato' => 99, 'horas_plan_pedagogicas' => 99, 'estamento_cobertura' => 'asistente'],
        ]), []);

        $ingresa = DotacionComparacionDocentes2027::comparar($funciones, $aula);
        $this->assertSame('De funciones a aula', $ingresa['estado']);
        $this->assertSame('incorpora-aula', $ingresa['filtro']);
        $this->assertSame(14.0, $ingresa['cambios']['aula']['diferencia']);
        $this->assertSame(0.0, $ingresa['cambios']['plan_estudio']['diferencia']);
        $this->assertSame(3.0, $ingresa['cambios']['pie']['diferencia']);
        $this->assertSame(-7.0, $ingresa['cambios']['normativa']['diferencia']);
        $this->assertSame(-5.0, $ingresa['cambios']['directiva']['diferencia']);
        $this->assertSame(-2.0, $ingresa['cambios']['no_normativa']['diferencia']);
        $this->assertSame(-3.0, $ingresa['cambios']['otras']['diferencia']);
        $this->assertSame(-4.0, $ingresa['cambios']['reserva']['diferencia']);
        $this->assertSame('De aula a funciones', DotacionComparacionDocentes2027::comparar($aula, $funciones)['estado']);
        $this->assertSame('Disminuye aula y aumentan funciones', DotacionComparacionDocentes2027::comparar($aula,
            array_replace($aula, ['aula' => 8.0, 'normativa' => 4.0]))['estado']);
        $this->assertNull(DotacionComparacionDocentes2027::comparar(null, $aula)['cambios']['aula']['diferencia']);
    }

    public function test_contrata_mantenida_usa_el_remanente_tras_planta_y_excluye_no_renovados(): void
    {
        $docente = ['nombre' => 'Docente synthetic', 'horas_planta' => 20, 'horas_contrata' => 24,
            'horas_contrato' => 40, 'horas_asignadas_total' => 34];
        $resultado = DotacionRevision2027Controller::contratasMantenidas(collect([
            $docente,
            $docente + ['no_renovacion_activa' => true],
            array_replace($docente, ['horas_contrata' => 0]),
        ]));

        $this->assertCount(1, $resultado);
        $this->assertSame(20.0, $resultado->first()['contrata_considerada']);
        $this->assertSame(14.0, $resultado->first()['contrata_mantenida']);
    }
}

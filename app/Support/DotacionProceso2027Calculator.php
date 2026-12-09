<?php

namespace App\Support;

use App\Models\DotacionDocenteExclusion;
use App\Models\DotacionFuncionEstablecimiento;
use App\Models\DotacionProceso2027Configuracion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Models\EstablecimientoCurso;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Reglas operativas exclusivas del proceso de dotación 2027.
 * Los cálculos históricos siguen usando sus reglas habituales.
 */
class DotacionProceso2027Calculator
{
    public const ANIO = 2027;

    public const ETAPAS = [
        'planes' => 'Planes de estudio',
        'subsectores' => 'Docentes por asignatura',
        'combinaciones' => 'Combinación de cursos',
        'normativas' => 'Definición de funciones normativas',
        'maximos' => 'Máximos por bloque',
        'asignacion' => 'Asignación obligatoria',
        'justificaciones' => 'Horas por justificar',
    ];

    private const ESTADOS_PLAN_CONFIGURADO = ['enviado', 'aprobado', 'cerrado'];

    public const BLOQUES = [
        'bloque_1' => 'Plan general, trabajo colaborativo PIE y funciones normativas',
        'bloque_2' => 'Educación Parvularia y trabajo colaborativo PIE NT1/NT2',
        'bloque_3' => 'PIE especializado: coordinación PIE y educadoras diferenciales',
    ];

    public static function aplica(int $anio): bool
    {
        return $anio === self::ANIO;
    }

    public static function contratoComprometidoParaMaximo(float $requeridas, float $asignadas, float $noNormativas): float
    {
        return round(max($requeridas, $asignadas - $noNormativas) + $noNormativas, 2);
    }

    public static function horasImputablesAlMaximo(string $tipoAsignacion, float $horas): float
    {
        // La misma hora aula ya ocupa el cupo del plan mediante el docente que
        // la imparte. La presencia simultánea de la Educadora consume su
        // contrato individual, pero no un segundo cupo de necesidad del bloque.
        return $tipoAsignacion === 'acompanamiento_parvularia' ? 0.0 : max(0.0, $horas);
    }

    /** @return array<string, mixed> */
    public static function resumen(Establecimiento $establecimiento, int $anio, ?array $data = null): array
    {
        if (! self::aplica($anio)) {
            return ['aplica' => false];
        }

        $data ??= DotacionEstablecimientoCalculator::build($establecimiento, $anio);
        $config = self::configuracion($establecimiento, $anio);
        $necesidades = collect(data_get($data, 'asignacion.necesidades', []));
        $cursosNt = self::cursosNt($data);
        $needBlocks = [];
        $needKeysObligatorias = [];
        $needBlocksPorAsignacion = [];
        $needKeysConCoberturaCalculada = [];
        $needIdsConCoberturaCalculada = [];
        $seleccionNormativas = (array) ($config?->funciones_normativas ?? []);
        $funcionesNormativas = collect();
        $resumenContractual = (array) data_get($data, 'resumen', []);
        $usarResumenContractualPorComponente = array_key_exists('contrato_plan_general_mas_trabajo_colaborativo_pie', $resumenContractual)
            && array_key_exists('contrato_educacion_parvularia_mas_trabajo_colaborativo_pie', $resumenContractual);
        $bloques = collect(self::BLOQUES)->mapWithKeys(fn ($label, $key) => [$key => [
            'key' => $key,
            'label' => $label,
            'requeridas' => 0.0,
            'asignadas' => 0.0,
            'asignadas_para_maximo' => 0.0,
            'asignadas_obligatorias' => 0.0,
            'asignadas_asistentes_obligatorias' => 0.0,
            'asignadas_plan_obligatorias' => 0.0,
            'asignadas_no_normativas' => 0.0,
            'reservadas_no_normativas' => 0.0,
            'titulares_otras_funciones_global' => 0.0,
            'titulares_otras_funciones_por_asignacion' => [],
            'asignadas_acompanamiento' => 0.0,
            'asignadas_libre_disposicion_nt_otro_docente' => 0.0,
            'horas_aula_libre_disposicion_nt_otro_docente' => 0.0,
            'contrato_necesario_libre_disposicion_nt_otro_docente' => 0.0,
            'ajuste_cobertura_plan' => 0.0,
            'titulares_asignadas' => 0.0,
            'contrata_asignadas' => 0.0,
            'sin_calidad_asignadas' => 0.0,
            'sin_padron_asignadas' => 0.0,
            'por_asumir_asignadas' => 0.0,
            'redondeo_parvularia' => 0.0,
            'redondeo_parvularia_titular' => 0.0,
            'redondeo_parvularia_contrata' => 0.0,
            'horas_normativas_potenciales' => 0.0,
            'horas_normativas_definidas' => 0.0,
            'maximo' => $config ? self::numero($config->{'max_horas_'.$key}) : null,
        ]])->all();

        $bloques['bloque_1']['horas_aula_libre_disposicion_nt_otro_docente'] = round(
            (float) data_get($data, 'cursos.totales.horas_plan_refuerzo_ld_otro_docente', 0), 2
        );
        $bloques['bloque_1']['contrato_necesario_libre_disposicion_nt_otro_docente'] = round(
            (float) data_get($data, 'cursos.totales.horas_contrato_refuerzo_ld_otro_docente', 0), 2
        );

        foreach ($necesidades as $groupKey => $items) {
            foreach (collect($items) as $item) {
                $bloque = self::bloqueNecesidad($groupKey, $item, $cursosNt);
                if (! $bloque) {
                    continue;
                }
                $key = trim((string) data_get($item, 'key', ''));
                if ($key !== '') {
                    $needBlocks[$key] = $bloque;
                }
                $esNormativaDefinible = self::esFuncionNormativaDefinible($groupKey, $item);
                if ($esNormativaDefinible) {
                    $horasDefinidas = max(0.0, (float) data_get($item, 'horas_contrato_requeridas', 0));
                    $horasPotenciales = max(0.0, (float) data_get($item, 'horas_potenciales', $horasDefinidas));
                    $horasAsignadas = (float) data_get($item, 'horas_contrato_asignadas', 0);
                    $tieneAsignacion = (float) data_get($item, 'horas_contrato_asignadas', 0) > 0.01
                        || (bool) data_get($item, 'asignacion_automatica', false);
                    $definida = array_key_exists($key, $seleccionNormativas) || $tieneAsignacion;
                    $seUtilizara = $tieneAsignacion || (bool) ($seleccionNormativas[$key] ?? false);
                    $funcionesNormativas->push([
                        'key' => $key,
                        'codigo' => data_get($item, 'codigo') ?: $key,
                        'titulo' => (string) data_get($item, 'titulo', 'Función normativa'),
                        'subtipo' => (string) data_get($item, 'subtipo_asignacion', ''),
                        'horas' => round($horasDefinidas, 2),
                        'horas_potenciales' => round($horasPotenciales, 2),
                        'horas_asignadas' => round($horasAsignadas, 2),
                        'exceso_asignado' => round(max(0.0, $horasAsignadas - $horasDefinidas), 2),
                        'definida' => $definida,
                        'se_utilizara' => $seUtilizara,
                        'asignacion_existente' => $tieneAsignacion,
                    ]);
                    $bloques[$bloque]['horas_normativas_potenciales'] += $horasPotenciales;
                    if (! $seUtilizara) {
                        continue;
                    }
                    $bloques[$bloque]['horas_normativas_definidas'] += $horasDefinidas;
                }
                if (! self::esNecesidadObligatoria($groupKey, $item)) {
                    continue;
                }
                $horasRequeridas = $esNormativaDefinible
                    ? max(0.0, (float) data_get($item, 'horas_contrato_requeridas', 0))
                    : DotacionAsignacionCalculator::horasContratoRequeridasParaCalculo($item);
                // Las necesidades ya consolidan docentes y AAEE. En plan de
                // estudios se mantiene la acreditación contractual por curso.
                $horasAsignadasCalculadas = data_get($item, 'horas_contrato_asignadas_calculo',
                    data_get($item, 'horas_contrato_asignadas'));
                $tieneCoberturaCalculada = $groupKey !== 'plan_estudio'
                    && $horasAsignadasCalculadas !== null;
                if ($tieneCoberturaCalculada) {
                    $coberturaCalculada = min($horasRequeridas, max(0.0, (float) $horasAsignadasCalculadas));
                    $bloques[$bloque]['asignadas_obligatorias'] += $coberturaCalculada;
                    if ($key !== '') {
                        $needKeysConCoberturaCalculada[$key] = true;
                    }
                }
                if ($tieneCoberturaCalculada) {
                    $vinculadas = collect(data_get($item, 'asignaciones', []))
                        ->filter(fn ($row) => (string) data_get($row, 'estado', 'activa') === 'activa');
                    $horasDocentes = (float) $vinculadas
                        ->filter(fn ($row) => DotacionAsignacionCalculator::esAsignacionDocenteReal($row))
                        ->sum(fn ($row) => max(0.0, (float) data_get($row, 'horas_contrato', 0)));
                    $horasAsistentes = (float) $vinculadas
                        ->filter(fn ($row) => DotacionAsignacionCalculator::coverageEstamento($row) === 'asistente')
                        ->sum(fn ($row) => max(0.0, (float) data_get($row, 'horas_contrato', 0)));
                    // La cobertura AAEE completa la misma necesidad normativa,
                    // sin convertirse en contrato docente ni duplicar cobertura.
                    $creditoAsistentes = max(0.0,
                        min($coberturaCalculada, $horasDocentes + $horasAsistentes)
                        - min($coberturaCalculada, $horasDocentes)
                    );
                    $bloques[$bloque]['asignadas_asistentes_obligatorias'] += $creditoAsistentes;
                }
                if ($key !== '') {
                    $needKeysObligatorias[$key] = true;
                }
                // La necesidad ya vinculó asignaciones históricas por regla o función,
                // aunque su necesidad_key guardada sea distinta de la clave vigente.
                foreach (collect(data_get($item, 'asignaciones', [])) as $asignacionVinculada) {
                    $asignacionId = (int) data_get($asignacionVinculada, 'id', 0);
                    if ($asignacionId > 0 && DotacionAsignacionCalculator::esAsignacionDocenteReal($asignacionVinculada)) {
                        $needBlocksPorAsignacion[$asignacionId] ??= $bloque;
                        if ($tieneCoberturaCalculada) {
                            $needIdsConCoberturaCalculada[$asignacionId] = true;
                        }
                    }
                }
                if ($usarResumenContractualPorComponente
                    && in_array($groupKey, ['plan_estudio', 'pie_colaborativo'], true)) {
                    continue;
                }
                $bloques[$bloque]['requeridas'] += $horasRequeridas;
            }
        }

        if ($usarResumenContractualPorComponente) {
            // Esta base ya aplica la consolidación y el redondeo contractual de
            // cursos combinados. Evita que el proceso guiado sume conversiones
            // por asignatura que la tarjeta contractual ya redujo correctamente.
            $bloques['bloque_1']['requeridas'] += max(0.0, (float) $resumenContractual['contrato_plan_general_mas_trabajo_colaborativo_pie']);
            $bloques['bloque_2']['requeridas'] += max(0.0, (float) $resumenContractual['contrato_educacion_parvularia_mas_trabajo_colaborativo_pie']);
        }

        $registrosJustificaciones = DotacionSobredotacionJustificacion::registrosPara((int) $establecimiento->id, $anio);
        $rutsJustificados = array_fill_keys(DotacionSobredotacionJustificacion::rutsJustificados(
            (int) $establecimiento->id, $anio, $registrosJustificaciones
        ), true);
        $docentes = self::docentesPriorizados(collect(data_get($data, 'asignacion.docentes', $data['docentes'] ?? [])))
            ->map(function (array $docente) use ($rutsJustificados): array {
                $rut = DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'] ?? ''));
                $docente['sobredotacion_justificada'] = isset($rutsJustificados[$rut]);
                $docente['redondeo_parvularia'] = isset($docente['cupo_contrata_id'])
                    ? 0.0 : DotacionSobredotacionCalculator::redondeoParvulariaDocente($docente);

                return $docente;
            });
        $docentesPorRut = $docentes->keyBy('rut_normalizado');
        $asignaciones = DotacionContratoPlanCalculator::consolidar(collect(data_get($data, 'asignacion.asignaciones', [])))
            ->filter(fn ($row) => DotacionAsignacionCalculator::esAsignacionDocenteReal($row))
            ->sortBy(fn ($row) => DotacionHorasPorCalidad::origen($row) !== null ? 0
                : (data_get($row, 'tipo_asignacion') === 'reserva_no_normativa' ? 1 : 2));
        $saldosPorRut = $docentesPorRut->map(fn ($docente) => $docente['jornada_por_calidad']['consideradas'])->all();
        $horasParvulariaPorRut = [];
        $asignacionesParaMaximo = DotacionContratoParvulariaCalculator::consolidarParaMaximo($asignaciones);
        foreach ($asignaciones as $indice => $asignacion) {
            $rut = DotacionEstablecimientoCalculator::normalizeRut((string) (data_get($asignacion, 'docente_rut_normalizado') ?: data_get($asignacion, 'docente_rut', '')));
            $docente = $docentesPorRut->get($rut);
            $keyNecesidad = (string) data_get($asignacion, 'necesidad_key', '');
            $asignacionId = (int) data_get($asignacion, 'id', 0);
            $bloqueObligatorio = isset($needKeysObligatorias[$keyNecesidad])
                ? ($needBlocks[$keyNecesidad] ?? null)
                : ($needBlocksPorAsignacion[$asignacionId] ?? null);
            $bloqueNecesidad = $bloqueObligatorio ?? ($needBlocks[$keyNecesidad] ?? null);
            $bloqueDocenteExterno = self::bloqueLibreDisposicionNtOtroDocente($asignacion, $bloqueNecesidad);
            if ($bloqueDocenteExterno && $bloqueObligatorio) {
                $bloqueObligatorio = $bloqueDocenteExterno;
            }
            $bloque = ($docente ? self::bloqueFuncionPorDocente($asignacion, $docente) : null)
                ?? $bloqueDocenteExterno
                ?? $bloqueNecesidad
                ?? self::bloqueParaAsignacion($asignacion);
            if (! $bloque || ! isset($bloques[$bloque])) {
                continue;
            }
            $horas = max(0.0, (float) data_get($asignacion, 'horas_contrato', 0));
            $horasCurso = max(0.0, (float) data_get($asignacionesParaMaximo->get($indice), 'horas_contrato', $horas));
            $bloques[$bloque]['asignadas'] += $horas;
            $bloques[$bloque]['asignadas_para_maximo'] += self::horasImputablesAlMaximo(
                (string) data_get($asignacion, 'tipo_asignacion', ''), $horasCurso
            );
            if ($bloque === 'bloque_2' && $docente) {
                $horasParvulariaPorRut[$rut] = ($horasParvulariaPorRut[$rut] ?? 0.0) + $horas;
            }
            if ($bloqueDocenteExterno) {
                $bloques[$bloque]['asignadas_libre_disposicion_nt_otro_docente'] += $horas;
            }
            if ((string) data_get($asignacion, 'tipo_asignacion', '') === 'acompanamiento_parvularia') {
                $bloques[$bloque]['asignadas_acompanamiento'] += $horas;
            }
            if ((int) data_get($asignacion, 'dotacion_funcion_id', 0) > 0
                || in_array((string) data_get($asignacion, 'tipo_asignacion', ''), ['otra_funcion', 'reserva_no_normativa'], true)) {
                $bloques[$bloque]['asignadas_no_normativas'] += $horas;
            }
            if ((string) data_get($asignacion, 'tipo_asignacion', '') === 'reserva_no_normativa') {
                $bloques[$bloque]['reservadas_no_normativas'] += $horas;
            }
            if ((string) data_get($asignacion, 'tipo_asignacion', '') !== 'acompanamiento_parvularia'
                && $bloqueObligatorio
                && ! isset($needKeysConCoberturaCalculada[$keyNecesidad])
                && ! isset($needIdsConCoberturaCalculada[$asignacionId])) {
                // La cobertura de la necesidad conserva su bloque de origen;
                // las horas de contrato respetan el estamento del docente.
                $bloques[$bloqueObligatorio]['asignadas_obligatorias'] += $horasCurso;
                if ((string) data_get($asignacion, 'tipo_asignacion', '') === 'plan_estudio') {
                    $bloques[$bloqueObligatorio]['asignadas_plan_obligatorias'] += $horasCurso;
                }
            }
            if ($docente) {
                $imputadas = DotacionHorasPorCalidad::imputar($saldosPorRut[$rut], $horas, DotacionHorasPorCalidad::origen($asignacion));
                $saldosPorRut[$rut] = DotacionHorasPorCalidad::restar($saldosPorRut[$rut], $imputadas);
                $titular = $imputadas['titular'];
                if ($bloque === 'bloque_2'
                    && ((string) data_get($asignacion, 'tipo_asignacion') !== 'reserva_no_normativa'
                        || (string) data_get($asignacion, 'subtipo_asignacion') === 'titular')
                    && ((int) data_get($asignacion, 'dotacion_funcion_id', 0) > 0
                        || in_array((string) data_get($asignacion, 'tipo_asignacion'), ['otra_funcion', 'reserva_no_normativa'], true))) {
                    // Conserva el bloque contractual de la educadora. Estas
                    // horas titulares consumen el cupo no normativo global.
                    $bloques[$bloque]['titulares_otras_funciones_global'] += $titular;
                    if ($asignacionId > 0) {
                        $bloques[$bloque]['titulares_otras_funciones_por_asignacion'][$asignacionId] = $titular;
                    }
                }
                $bloques[$bloque]['titulares_asignadas'] += $titular;
                $bloques[$bloque]['contrata_asignadas'] += $imputadas['contrata'];
                $bloques[$bloque]['sin_calidad_asignadas'] += max(0.0, $horas - $titular - $imputadas['contrata']);
            } else {
                // Un registro sin contrato vigente no acredita calidad de
                // contrata; se informa aparte para revisar su origen.
                $bloques[$bloque]['sin_padron_asignadas'] += $horas;
            }
        }

        // Las plazas automáticas cubren su función y comprometen contrato, pero
        // no son personas del padrón ni acreditan horas titulares o a contrata.
        foreach (collect(data_get($data, 'asignacion.asignaciones', [])) as $plaza) {
            if (! (bool) data_get($plaza, 'asignacion_automatica', false)
                || DotacionAsignacionCalculator::coverageEstamento($plaza) !== 'docente'
                || data_get($plaza, 'estado', 'activa') !== 'activa') {
                continue;
            }
            $bloque = self::bloqueParaAsignacion($plaza);
            if ($bloque && isset($bloques[$bloque])) {
                $horas = max(0.0, (float) data_get($plaza, 'horas_contrato', 0));
                $bloques[$bloque]['asignadas'] += $horas;
                $bloques[$bloque]['asignadas_para_maximo'] += $horas;
                $bloques[$bloque]['por_asumir_asignadas'] += $horas;
            }
        }

        // Muestra la jornada NT completada por redondeo individual, sin sumar
        // horas ficticias a las asignaciones ni a los topes operativos.
        foreach ($docentes as $docente) {
            $rut = (string) ($docente['rut_normalizado'] ?? '');
            $redondeo = min(
                (float) ($docente['redondeo_parvularia'] ?? 0),
                (float) ($horasParvulariaPorRut[$rut] ?? 0)
            );
            if ($redondeo <= 0.01) {
                continue;
            }
            $titular = min($redondeo, (float) ($docente['horas_titulares_disponibles'] ?? 0));
            $contrata = min($redondeo - $titular, (float) ($docente['horas_contrata_disponibles'] ?? 0));
            $bloques['bloque_2']['redondeo_parvularia'] += $redondeo;
            $bloques['bloque_2']['redondeo_parvularia_titular'] += $titular;
            $bloques['bloque_2']['redondeo_parvularia_contrata'] += $contrata;
            $bloques['bloque_2']['sin_calidad_asignadas'] += $redondeo - $titular - $contrata;
        }

        if ($usarResumenContractualPorComponente) {
            $desglose = (array) ($resumenContractual['contrato_plan_por_ensenanza_desglose'] ?? []);
            $necesidadesPlan = collect(data_get($data, 'asignacion.necesidades.plan_estudio', []))
                ->filter(fn ($item) => (float) data_get($item, 'horas_plan_requeridas', 0) > 0.01);
            $planCompleto = $necesidadesPlan->isNotEmpty() && $necesidadesPlan->every(fn ($item) =>
                (float) data_get($item, 'horas_plan_asignadas', 0) + 0.01
                    >= (float) data_get($item, 'horas_plan_requeridas', 0));
            if ($planCompleto) {
                // El plan se cubre en horas aula. Su contrato necesario se
                // consolida por curso. El contrato asignado se convierte por
                // docente; este ajuste acredita la necesidad institucional
                // sin alterar su contrato asignado ni reescribir las filas.
                // El desglose también traslada a Plan General la libre
                // disposición NT1/NT2 impartida por otro docente.
                foreach (['bloque_1' => 'contrato_plan_general', 'bloque_2' => 'contrato_plan_parvularia'] as $bloqueKey => $campo) {
                    if (! array_key_exists($campo, $desglose)) {
                        continue;
                    }
                    $contratoPlan = max(0.0, (float) $desglose[$campo]);
                    $ajuste = $contratoPlan - $bloques[$bloqueKey]['asignadas_plan_obligatorias'];
                    $bloques[$bloqueKey]['asignadas_obligatorias'] += $ajuste;
                    $bloques[$bloqueKey]['ajuste_cobertura_plan'] = $ajuste;
                }
            }
        }

        foreach ($bloques as &$bloque) {
            $bloque['requeridas'] = round((float) $bloque['requeridas'], 2);
            $bloque['asignadas'] = round((float) $bloque['asignadas'], 2);
            $bloque['asignadas_para_maximo'] = round((float) $bloque['asignadas_para_maximo'], 2);
            $bloque['asignadas_obligatorias'] = round((float) $bloque['asignadas_obligatorias'], 2);
            $bloque['asignadas_asistentes_obligatorias'] = round((float) $bloque['asignadas_asistentes_obligatorias'], 2);
            $bloque['asignadas_plan_obligatorias'] = round((float) $bloque['asignadas_plan_obligatorias'], 2);
            $bloque['asignadas_no_normativas'] = round((float) $bloque['asignadas_no_normativas'], 2);
            $bloque['reservadas_no_normativas'] = round((float) $bloque['reservadas_no_normativas'], 2);
            $bloque['titulares_otras_funciones_global'] = round((float) $bloque['titulares_otras_funciones_global'], 2);
            $bloque['asignadas_acompanamiento'] = round((float) $bloque['asignadas_acompanamiento'], 2);
            $bloque['asignadas_libre_disposicion_nt_otro_docente'] = round((float) $bloque['asignadas_libre_disposicion_nt_otro_docente'], 2);
            $bloque['ajuste_cobertura_plan'] = round((float) $bloque['ajuste_cobertura_plan'], 2);
            $bloque['titulares_asignadas'] = round((float) $bloque['titulares_asignadas'], 2);
            $bloque['contrata_asignadas'] = round((float) $bloque['contrata_asignadas'], 2);
            $bloque['sin_calidad_asignadas'] = round((float) $bloque['sin_calidad_asignadas'], 2);
            $bloque['sin_padron_asignadas'] = round((float) $bloque['sin_padron_asignadas'], 2);
            $bloque['redondeo_parvularia'] = round((float) $bloque['redondeo_parvularia'], 2);
            $bloque['titulares_con_redondeo'] = round($bloque['titulares_asignadas'] + $bloque['redondeo_parvularia_titular'], 2);
            $bloque['contrata_con_redondeo'] = round($bloque['contrata_asignadas'] + $bloque['redondeo_parvularia_contrata'], 2);
            $bloque['asignadas_con_redondeo'] = round($bloque['asignadas'] + $bloque['redondeo_parvularia'], 2);
            $bloque['horas_normativas_potenciales'] = round((float) $bloque['horas_normativas_potenciales'], 2);
            $bloque['horas_normativas_definidas'] = round((float) $bloque['horas_normativas_definidas'], 2);
            $bloque['pendientes'] = max(0.0, round($bloque['requeridas'] - $bloque['asignadas_obligatorias'], 2));
            $bloque['contrato_comprometido'] = self::contratoComprometidoParaMaximo(
                $bloque['requeridas'],
                max(0.0, $bloque['asignadas_para_maximo'] - $bloque['titulares_otras_funciones_global']),
                max(0.0, $bloque['asignadas_no_normativas'] - $bloque['titulares_otras_funciones_global'])
            );
            $bloque['saldo_maximo'] = $bloque['maximo'] === null ? null : round(max(0.0, $bloque['maximo'] - $bloque['contrato_comprometido']), 2);
            $bloque['maximo_insuficiente'] = $bloque['maximo'] !== null && $bloque['maximo'] + 0.01 < $bloque['requeridas'];
        }
        unset($bloque);

        $estadoPlanes = self::estadoPlanesEstudio($establecimiento, $anio, $data);
        $planesCompletos = $estadoPlanes['completo'];
        $docentesSubsector = DotacionDocentesSubsector::resumen(
            $establecimiento, $anio,
            collect($necesidades->get('plan_estudio', [])), $docentes
        );
        $gruposActivos = (int) data_get($data, 'cursos_combinados.resumen.grupos_activos', 0);
        $combinacionDeclarada = $config && in_array($config->decision_combinacion, array_keys(DotacionProceso2027Configuracion::COMBINACIONES), true)
            && ($config->decision_combinacion !== 'combinaciones_configuradas' || $gruposActivos > 0);
        $maximosConfigurados = $config
            && collect($bloques)->every(fn ($bloque) => $bloque['maximo'] !== null);
        $funcionesNormativasDefinidas = $funcionesNormativas->every(fn ($funcion) => $funcion['definida']);
        $necesidadesCubiertas = collect($bloques)->every(fn ($bloque) => $bloque['pendientes'] <= 0.01);
        $topesSuficientes = collect($bloques)->every(fn ($bloque) => ! $bloque['maximo_insuficiente']);
        $asignacionHabilitada = $planesCompletos && $docentesSubsector['completo']
            && $combinacionDeclarada && $funcionesNormativasDefinidas && $maximosConfigurados && $topesSuficientes;
        $horasDisponiblesDocentes = round((float) $docentes->sum('horas_disponibles'), 2);
        $capacidadNoNormativas = min(
            max(0.0, (float) collect($bloques)->sum(fn (array $bloque) => max(0.0, (float) ($bloque['saldo_maximo'] ?? 0)))
                - (float) collect($bloques)->sum('titulares_otras_funciones_global')),
            $horasDisponiblesDocentes
        );
        $capacidadReservaNoNormativa = min(
            $capacidadNoNormativas,
            max(0.0, $horasDisponiblesDocentes - (float) collect($bloques)->sum('pendientes'))
        );

        $justificaciones = DotacionJustificacionesAvanceCalculator::resumen(
            (int) $establecimiento->id,
            $anio,
            DotacionSobredotacionCalculator::build(
                $docentes->reject(fn (array $docente) => isset($docente['cupo_contrata_id'])),
                $resumenContractual,
                $necesidades->get('funciones', [])
            ),
            $registrosJustificaciones
        );

        return [
            'aplica' => true,
            'configuracion' => $config,
            'estado_planes' => $estadoPlanes,
            'docentes_subsector' => $docentesSubsector,
            'bloques' => $bloques,
            'need_blocks' => $needBlocks,
            'plazas_por_asumir' => collect(data_get($data, 'asignacion.asignaciones', []))
                ->filter(fn ($row) => (bool) data_get($row, 'asignacion_automatica', false)
                    && DotacionAsignacionCalculator::coverageEstamento($row) === 'docente'
                    && data_get($row, 'estado', 'activa') === 'activa')->values(),
            'funciones_normativas' => $funcionesNormativas->values(),
            'docentes' => $docentes->values(),
            'justificaciones' => $justificaciones,
            'pasos' => [
                'planes' => [
                    'label' => 'Planes de estudio',
                    'completo' => $planesCompletos,
                    'detalle' => $estadoPlanes['detalle'],
                ],
                'subsectores' => [
                    'label' => 'Docentes por asignatura',
                    'completo' => $docentesSubsector['completo'],
                    'detalle' => $docentesSubsector['completas'].' de '.$docentesSubsector['total'].' asignatura(s) con docentes asociados.',
                ],
                'combinaciones' => ['label' => 'Combinación de cursos', 'completo' => $combinacionDeclarada],
                'normativas' => ['label' => 'Definición de funciones normativas', 'completo' => $funcionesNormativasDefinidas],
                'maximos' => ['label' => 'Máximos por bloque', 'completo' => $maximosConfigurados && $topesSuficientes],
                'asignacion' => ['label' => 'Asignación obligatoria', 'completo' => $necesidadesCubiertas],
                'justificaciones' => [
                    'label' => self::ETAPAS['justificaciones'],
                    'completo' => $justificaciones['completo'],
                    'detalle' => $justificaciones['detalle'],
                ],
            ],
            'asignacion_habilitada' => $asignacionHabilitada,
            'funciones_no_normativas_habilitadas' => $asignacionHabilitada && $necesidadesCubiertas,
            'capacidad_no_normativas' => round($capacidadNoNormativas, 2),
            'capacidad_reserva_no_normativa' => round($capacidadReservaNoNormativa, 2),
            'horas_disponibles_docentes' => $horasDisponiblesDocentes,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    public static function docentesPriorizados(Collection $docentes): Collection
    {
        return $docentes->map(function (array $docente): array {
            $motivo = (string) data_get($docente, 'exclusion_docente.motivo', '');
            $tramo = self::normalizar((string) ($docente['tramo'] ?? ''));
            $planta = max(0.0, (float) ($docente['horas_planta'] ?? 0));
            $asignadas = max(0.0, (float) ($docente['horas_asignadas_total'] ?? 0));
            $jornada = DotacionHorasPorCalidad::jornada($docente);
            $saldos = DotacionHorasPorCalidad::saldos($jornada, $asignadas);
            $tramoPreferente = preg_match('/\b(?:AVANZADO|EXPERTO (?:II|I|2|1))\b/', $tramo) === 1;
            $prioridad = match (true) {
                DotacionDocenteExclusion::tieneFueroMaternal($docente['exclusion_docente'] ?? null)
                    || $motivo === 'horas_gremiales' => 1,
                TramoDocente::esNoRegidoLey20903($docente['tramo'] ?? null) => 2,
                $planta > 0 && $tramoPreferente => 3,
                $planta > 0 => 4,
                default => 5,
            };
            $label = match ($prioridad) {
                1 => '1. Fuero maternal u horas gremiales',
                2 => '2. No Regido Ley 20903 · Fuera de carrera docente',
                3 => '3. Titular · Avanzado / Experto 1 / Experto 2',
                4 => '4. Titular Acceso, Inicial, Temprano',
                default => '5. Horas a contrata',
            };

            $docente['prioridad_2027'] = $prioridad;
            $docente['prioridad_2027_label'] = $label;
            $docente['tramo'] = $docente['tramo'] ?? null;
            $docente['fecha_antiguedad'] = $docente['fecha_antiguedad'] ?? null;
            $docente['jornada_por_calidad'] = $jornada;
            $docente['horas_disponibles'] = max(0.0, round((float) ($docente['horas_contrato'] ?? 0) - $asignadas, 2));
            $docente['horas_titulares_disponibles'] = $saldos['titular'];
            $docente['horas_contrata_disponibles'] = $saldos['contrata'];
            if ($docente['no_renovacion_activa'] ?? false) {
                $docente['horas_disponibles'] = 0.0;
                $docente['horas_titulares_disponibles'] = 0.0;
                $docente['horas_contrata_disponibles'] = 0.0;
            }

            return $docente;
        })->sort(fn (array $a, array $b) => ($a['prioridad_2027'] <=> $b['prioridad_2027'])
            ?: (self::fechaOrden($a) <=> self::fechaOrden($b))
            ?: strcmp((string) ($a['nombre'] ?? ''), (string) ($b['nombre'] ?? '')))->values();
    }

    /** @param Collection<int, array<string, mixed>> $docentes */
    public static function docentesPrelacionParaAsignacion(
        Collection $docentes,
        array $persona,
        array $payload,
        ?string $bloque
    ): Collection {
        if ($bloque !== 'bloque_2'
            || ! in_array((string) ($payload['tipo_asignacion'] ?? ''), ['plan_estudio', 'acompanamiento_parvularia'], true)
            || ! DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_parvulos']) {
            return $docentes;
        }

        return $docentes->filter(fn (array $docente) =>
            DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos']
        )->values();
    }

    /** @param Collection<int, array<string, mixed>> $docentes */
    public static function hayPrelacionAnteriorDisponible(Collection $docentes, array $seleccionado, float $horasRequeridas = 0.0): bool
    {
        $prioridad = (int) ($seleccionado['prioridad_2027'] ?? 6);
        $rut = (string) ($seleccionado['rut_normalizado'] ?? '');

        return $docentes->contains(function (array $docente) use ($prioridad, $rut, $seleccionado, $horasRequeridas): bool {
            if ((string) ($docente['rut_normalizado'] ?? '') === $rut) {
                return false;
            }

            $prioridadDocente = (int) ($docente['prioridad_2027'] ?? 6);
            $saldo = in_array($prioridadDocente, [3, 4], true)
                ? min(
                    (float) ($docente['horas_disponibles'] ?? 0),
                    (float) ($docente['horas_titulares_disponibles'] ?? $docente['horas_disponibles'] ?? 0)
                )
                : (float) ($docente['horas_disponibles'] ?? 0);
            if ($saldo <= 0.01 || round($saldo, 2) < round(max(0.0, $horasRequeridas), 2)) {
                return false;
            }

            return $prioridadDocente < $prioridad
                || ($prioridadDocente === $prioridad
                    && in_array($prioridad, [2, 3, 4], true)
                    && self::fechaOrden($docente) < self::fechaOrden($seleccionado));
        });
    }

    private static function fechaOrden(array $docente): string
    {
        return trim((string) ($docente['fecha_antiguedad'] ?? '')) ?: '9999-12-31';
    }

    /**
     * El plan oficial asociado permite calcular horas, pero no acredita que el
     * establecimiento haya completado su propia configuración. Para avanzar en
     * 2027 se exige una configuración enviada por cada curso con matrícula y
     * las horas completas en los bloques flexibles, especialmente Libre
     * disposición.
     *
     * @return array{completo: bool, total: int, configurados: int, pendientes: array<int, string>, libre_disposicion_pendiente: int, detalle: string}
     */
    private static function estadoPlanesEstudio(Establecimiento $establecimiento, int $anio, array $data): array
    {
        $inyectado = (array) data_get($data, 'cursos.configuracion_planes', []);
        if (array_key_exists('completo', $inyectado)) {
            $total = (int) ($inyectado['total'] ?? data_get($data, 'cursos.totales.cursos', 0));
            $configurados = (int) ($inyectado['configurados'] ?? 0);
            $pendientes = array_values((array) ($inyectado['pendientes'] ?? []));
            $librePendiente = (int) ($inyectado['libre_disposicion_pendiente'] ?? 0);

            return [
                'completo' => (bool) $inyectado['completo'],
                'total' => $total,
                'configurados' => $configurados,
                'pendientes' => $pendientes,
                'libre_disposicion_pendiente' => $librePendiente,
                'detalle' => (string) ($inyectado['detalle'] ?? self::detallePlanes($configurados, $total, $pendientes, $librePendiente)),
            ];
        }

        if (! Schema::hasTable('establecimiento_planes_estudio')
            || ! Schema::hasTable('establecimiento_planes_estudio_asignaturas')
            || ! Schema::hasTable('planes_estudio_bloques')) {
            $total = (int) data_get($data, 'cursos.totales.cursos', 0);
            $sinHoras = (int) data_get($data, 'cursos.totales.sin_horas_plan', 0);
            $completo = $total > 0 && $sinHoras === 0;
            $pendientes = $completo ? [] : ['Cursos sin horas de plan'];

            return [
                'completo' => $completo,
                'total' => $total,
                'configurados' => $completo ? $total : max(0, $total - $sinHoras),
                'pendientes' => $pendientes,
                'libre_disposicion_pendiente' => 0,
                'detalle' => self::detallePlanes($completo ? $total : max(0, $total - $sinHoras), $total, $pendientes, 0),
            ];
        }

        $cursos = EstablecimientoCurso::query()
            ->with(['curso', 'planEstudio.bloques'])
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->where('activo', true)
            ->where('matricula', '>', 0)
            ->orderBy('curso_id')
            ->orderBy('letra')
            ->get();
        $total = $cursos->count();
        if ($total === 0) {
            return [
                'completo' => false,
                'total' => 0,
                'configurados' => 0,
                'pendientes' => ['No hay cursos con matrícula'],
                'libre_disposicion_pendiente' => 0,
                'detalle' => 'No hay cursos con matrícula para configurar.',
            ];
        }

        $configuraciones = DB::table('establecimiento_planes_estudio')
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->whereIn('establecimiento_curso_id', $cursos->pluck('id'))
            ->get(['id', 'establecimiento_curso_id', 'estado'])
            ->keyBy('establecimiento_curso_id');
        $configuracionIds = $configuraciones->pluck('id')->filter()->values();
        $horasPorBloque = [];

        if ($configuracionIds->isNotEmpty()) {
            foreach (DB::table('establecimiento_planes_estudio_asignaturas as detalle')
                ->join('planes_estudio_bloques as bloque', 'bloque.id', '=', 'detalle.plan_estudio_bloque_id')
                ->whereIn('detalle.establecimiento_plan_estudio_id', $configuracionIds)
                ->groupBy('detalle.establecimiento_plan_estudio_id', 'bloque.tipo_bloque')
                ->selectRaw('detalle.establecimiento_plan_estudio_id, bloque.tipo_bloque, SUM(detalle.horas_semanales) as horas')
                ->get() as $detalle) {
                $horasPorBloque[(int) $detalle->establecimiento_plan_estudio_id][(string) $detalle->tipo_bloque] = (float) $detalle->horas;
            }
        }

        $configurados = 0;
        $pendientes = [];
        $librePendiente = 0;
        foreach ($cursos as $curso) {
            $label = trim((string) ($curso->nombre_seccion ?: (($curso->curso?->nombre ?? 'Curso').' '.($curso->letra ?? ''))));
            $plan = $curso->planEstudio;
            $configuracion = $configuraciones->get($curso->id);
            if (! $plan || ! $configuracion || ! in_array((string) $configuracion->estado, self::ESTADOS_PLAN_CONFIGURADO, true)) {
                $pendientes[] = $label;
                continue;
            }

            $bloquesActivos = collect($plan->bloques ?? [])->filter(fn ($bloque) => (bool) $bloque->activo);
            $requeridosPorBloque = $bloquesActivos
                ->filter(fn ($bloque) => ($bloque->permite_asignaturas_establecimiento || $bloque->permite_asignaturas_personalizadas)
                    && (float) $bloque->horas_semanales > 0)
                ->mapWithKeys(fn ($bloque) => [(string) $bloque->tipo_bloque => (float) $bloque->horas_semanales])
                ->all();
            $libreRequerida = max(0.0, (float) ($plan->horas_semanales_libre_disposicion ?? 0));
            // En TP, la cabecera incluye el electivo ya exigido por separado.
            // El bloque define la libre disposición restante, incluso en cero.
            // La cabecera sólo respalda planes sin un bloque activo explícito.
            if ($libreRequerida > 0 && ! $bloquesActivos->contains('tipo_bloque', 'libre_disposicion')) {
                $requeridosPorBloque['libre_disposicion'] = $libreRequerida;
            }

            $bloquesIncompletos = collect($requeridosPorBloque)
                ->filter(fn (float $horasRequeridas, string $tipo) => (float) data_get($horasPorBloque, $configuracion->id.'.'.$tipo, 0) + 0.01 < $horasRequeridas)
                ->keys()
                ->all();
            if ($bloquesIncompletos !== []) {
                $pendientes[] = $label;
                if (in_array('libre_disposicion', $bloquesIncompletos, true)) {
                    $librePendiente++;
                }
                continue;
            }

            $configurados++;
        }

        return [
            'completo' => $configurados === $total,
            'total' => $total,
            'configurados' => $configurados,
            'pendientes' => $pendientes,
            'libre_disposicion_pendiente' => $librePendiente,
            'detalle' => self::detallePlanes($configurados, $total, $pendientes, $librePendiente),
        ];
    }

    /** @param array<int, string> $pendientes */
    private static function detallePlanes(int $configurados, int $total, array $pendientes, int $librePendiente): string
    {
        if ($total === 0) {
            return 'No hay cursos con matrícula para configurar.';
        }
        if ($pendientes === []) {
            return "{$configurados} de {$total} curso(s) con plan enviado y bloques flexibles completos.";
        }

        $detalle = "{$configurados} de {$total} curso(s) listos; ".count($pendientes).' pendiente(s).';
        if ($librePendiente > 0) {
            $detalle .= " {$librePendiente} pendiente(s) incluyen horas de libre disposición.";
        }

        return $detalle;
    }

    private static function configuracion(Establecimiento $establecimiento, int $anio): ?DotacionProceso2027Configuracion
    {
        if (! Schema::hasTable('dotacion_proceso_2027_configuraciones')) {
            return null;
        }

        return DotacionProceso2027Configuracion::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->first();
    }

    /** @param array<int, bool> $cursosNt */
    private static function bloqueNecesidad(string $groupKey, mixed $item, array $cursosNt): ?string
    {
        if ($groupKey === 'plan_estudio' || $groupKey === 'pie_colaborativo') {
            $cursoId = (int) data_get($item, 'establecimiento_curso_id', 0);

            return ($cursosNt[$cursoId] ?? false) || self::esNt(data_get($item, 'curso'))
                ? 'bloque_2'
                : 'bloque_1';
        }
        if ($groupKey === 'pie_educadora_diferencial') {
            return 'bloque_3';
        }
        if ($groupKey === 'funciones') {
            return (string) data_get($item, 'subtipo_asignacion') === 'pie' ? 'bloque_3' : 'bloque_1';
        }

        return null;
    }

    private static function esNecesidadObligatoria(string $groupKey, mixed $item): bool
    {
        return $groupKey !== 'funciones'
            || ((int) data_get($item, 'dotacion_funcion_id', 0) <= 0
                && (string) data_get($item, 'tipo_asignacion', '') !== 'otra_funcion');
    }

    private static function esFuncionNormativaDefinible(string $groupKey, mixed $item): bool
    {
        return $groupKey === 'funciones'
            && (bool) data_get($item, 'necesidad_condicionada_por_asignacion_docente', false)
            && trim((string) data_get($item, 'key', '')) !== '';
    }

    public static function bloqueParaAsignacion(object|array $asignacion): ?string
    {
        return match ((string) data_get($asignacion, 'tipo_asignacion')) {
            'plan_estudio', 'pie_colaborativo', 'acompanamiento_parvularia' => self::esNt(data_get($asignacion, 'establecimientoCurso')) ? 'bloque_2' : 'bloque_1',
            'pie_educadora_diferencial' => 'bloque_3',
            'funcion_tecnico_pedagogica' => DotacionAsignacionCalculator::esAsignacionCoordinacionPie($asignacion) ? 'bloque_3' : 'bloque_1',
            'funcion_directiva', 'plan_normativo', 'otra_funcion', 'reserva_no_normativa' => 'bloque_1',
            default => null,
        };
    }

    /** La libre disposición NT impartida por otro docente corresponde a Plan general. */
    public static function bloqueLibreDisposicionNtOtroDocente(
        object|array $asignacion,
        ?string $bloqueNecesidad,
        ?array $docente = null
    ): ?string {
        if ((string) data_get($asignacion, 'tipo_asignacion') !== 'plan_estudio'
            || (string) data_get($asignacion, 'subtipo_asignacion') !== 'libre_disposicion'
            || ($bloqueNecesidad !== 'bloque_2' && ! self::esNt(data_get($asignacion, 'establecimientoCurso')))) {
            return null;
        }

        $perfil = $docente ? DotacionProfesionDocenteResolver::perfilTitulo($docente) : null;
        $esEducadora = $perfil && $perfil['titulo_declarado'] !== ''
            ? $perfil['es_educacion_parvulos']
            : DotacionProfesionDocenteResolver::esAsignacionParvularia($asignacion);

        return $esEducadora ? null : 'bloque_1';
    }

    /** Imputa funciones al bloque contractual del docente, sin alterar la necesidad que cubren. */
    public static function bloqueFuncionPorDocente(object|array $asignacion, array $docente): ?string
    {
        if (! in_array((string) data_get($asignacion, 'tipo_asignacion'), [
            'funcion_directiva', 'funcion_tecnico_pedagogica', 'plan_normativo', 'otra_funcion', 'reserva_no_normativa',
        ], true)) {
            return null;
        }

        $perfil = DotacionProfesionDocenteResolver::perfilTitulo($docente);
        $esDiferencial = (bool) $perfil['es_educacion_diferencial'];
        $esParvularia = (bool) $perfil['es_educacion_parvulos'];
        if (! $esDiferencial && ! $esParvularia) {
            return null;
        }

        if (DotacionAsignacionCalculator::esAsignacionNormativaAula($asignacion, $esDiferencial)) {
            return 'bloque_1';
        }

        return $esDiferencial ? 'bloque_3' : 'bloque_2';
    }

    private static function esNt(mixed $curso): bool
    {
        return $curso instanceof \App\Models\EstablecimientoCurso
            && DotacionProfesionDocenteResolver::esCursoNt($curso);
    }

    /**
     * Las necesidades de trabajo colaborativo guardan el identificador del curso,
     * no su relación Eloquent. Se conserva este índice desde la estructura ya
     * calculada de cursos para no consultar cada fila y clasificar NT1/NT2 bien.
     *
     * @return array<int, bool>
     */
    private static function cursosNt(array $data): array
    {
        $cursosNt = [];

        foreach ((array) data_get($data, 'cursos.rows', []) as $nivelKey => $nivel) {
            $esNt = in_array((string) $nivelKey, ['NT1', 'NT2'], true);
            foreach ((array) data_get($nivel, 'detalles', []) as $detalle) {
                $cursoId = (int) data_get($detalle, 'establecimiento_curso_id', 0);
                if ($cursoId > 0) {
                    $cursosNt[$cursoId] = $esNt;
                }
            }
        }

        return $cursosNt;
    }

    private static function normalizar(string $value): string
    {
        return Str::of($value)->ascii()->upper()->replaceMatches('/\s+/', ' ')->trim()->toString();
    }

    private static function numero(mixed $value): ?float
    {
        return $value === null ? null : max(0.0, round((float) $value, 2));
    }
}

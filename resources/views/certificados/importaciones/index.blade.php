@extends('layouts.app')

@section('content')
<div class="cl-page py-4">
    <div class="cl-hero">
        <div class="cl-hero-main">
            <span class="cl-hero-icon" aria-hidden="true"><i class="bi bi-database-check"></i></span>
            <div>
                <div class="cl-eyebrow">Certificados laborales · Administración</div>
                <h1 class="cl-hero-title">Bases históricas de contratos</h1>
                <p class="cl-hero-subtitle">
                    Administra los contratos que se usan para calcular la vigencia y la antigüedad laboral.
                </p>
            </div>
        </div>
        <div class="cl-hero-actions">
            <a href="{{ route('certificados.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Volver</a>
        </div>
    </div>

    @if (session('status'))
        <div class="alert alert-success cl-alert" role="status"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ session('status') }}</div>
    @endif

    @error('base')
        <div class="alert alert-warning cl-alert" role="alert">{{ $message }}</div>
    @enderror

    <section class="card cl-panel mb-4" aria-labelledby="titulo-base-vigente">
        <div class="card-header">
            <h2 class="cl-panel-title" id="titulo-base-vigente">Base vigente</h2>
        </div>
        <div class="card-body">
            @if ($baseVigente)
                <p class="mb-3">
                    <a href="{{ route('certificados.importaciones.show', $baseVigente) }}">{{ $baseVigente->nombre_archivo }}</a>
                    · {{ number_format($baseVigente->contratos_count, 0, ',', '.') }} contratos
                </p>
                <div class="cl-actions">
                    <a href="{{ route('certificados.importaciones.registro') }}" class="btn btn-primary">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i> Registrar contrato
                    </a>
                    <a href="{{ route('certificados.importaciones.carga-masiva') }}" class="btn btn-outline-primary">
                        <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Carga masiva de contratos
                    </a>
                </div>
            @else
                <p class="mb-0">Activa una base histórica para incorporar contratos.</p>
            @endif
        </div>
    </section>

    <div class="card cl-panel">
        <div class="card-header">
            <div class="d-flex flex-wrap gap-3 justify-content-between align-items-center">
                <h2 class="cl-panel-title">Historial de cargas y registros</h2>
                <a href="{{ route('certificados.importaciones.create') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-upload" aria-hidden="true"></i> Importar base completa
                </a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table cl-table align-middle">
                <thead>
                    <tr>
                        <th>Origen</th>
                        <th>Estado</th>
                        <th>Tipo de carga</th>
                        <th>Registros</th>
                        <th>Subida por</th>
                        <th class="text-end">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($importaciones as $importacion)
                        @php
                            $estadoClase = match ($importacion->estado) {
                                'procesado' => 'is-success',
                                'procesado_con_observaciones' => 'is-warning',
                                'pendiente', 'procesando' => 'is-info',
                                default => 'is-danger',
                            };
                        @endphp
                        <tr>
                            <td>
                                <div class="cl-table-primary">{{ $importacion->nombre_archivo }}</div>
                                <div class="cl-table-meta">
                                    {{ $importacion->created_at?->format('d-m-Y H:i') }}
                                </div>
                            </td>
                            <td><span class="cl-chip {{ $estadoClase }}">{{ ucfirst(str_replace('_', ' ', $importacion->estado)) }}</span></td>
                            <td>
                                @if ($importacion->base_destino_id)
                                    <span class="cl-chip {{ $importacion->filas_incorporadas !== null ? 'is-success' : '' }}">
                                        {{ $importacion->filas_incorporadas !== null ? 'Complemento aplicado' : 'Complemento' }}
                                    </span>
                                @elseif ($importacion->es_vigente)
                                    <span class="cl-chip is-success">Activa</span>
                                @else
                                    <span class="cl-chip">Histórica</span>
                                @endif
                            </td>
                            <td class="cl-table-meta">
                                @if ($importacion->filas_incorporadas !== null)
                                    <div>{{ number_format($importacion->filas_incorporadas, 0, ',', '.') }} incorporados</div>
                                @else
                                    <div>{{ number_format($importacion->filas_validas, 0, ',', '.') }} válidos</div>
                                @endif
                                <div>{{ number_format($importacion->filas_omitidas, 0, ',', '.') }} omitidos en el archivo</div>
                                <div>{{ number_format($importacion->filas_duplicadas, 0, ',', '.') }} duplicados en el archivo</div>
                            </td>
                            <td>{{ $importacion->subidaPor?->nombre_completo ?: '—' }}</td>
                            <td><div class="cl-row-actions">
                                <a
                                    href="{{ route('certificados.importaciones.show', $importacion) }}"
                                    class="btn btn-sm btn-outline-primary"
                                >Ver detalle</a>
                            </div></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="cl-empty">
                                <i class="bi bi-database" aria-hidden="true"></i>
                                No existen bases históricas importadas.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($importaciones->hasPages())
            <div class="card-footer">{{ $importaciones->links() }}</div>
        @endif
    </div>
</div>
@endsection

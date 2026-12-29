@extends('layouts.app')

@push('styles')
    @vite('resources/js/slep-listados.js')
@endpush

@section('content')
<div class="slep-listing py-4" data-slep-listing>
    <header class="slep-listing__header">
        <div>
            <p class="slep-listing__eyebrow"><i class="bi bi-envelope-check me-1" aria-hidden="true"></i> Administración</p>
            <h1 class="h3 mb-1">Historial de notificaciones</h1>
            <p class="text-muted mb-0">Consulta el estado de los correos y las notificaciones del SGA.</p>
        </div>
    </header>

    <div class="slep-listing__panel">
        <div class="slep-listing__filters">
            <form method="GET" action="{{ route('admin.notification-logs.index') }}" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label" for="notification-search">Buscar</label>
                    <input id="notification-search" type="text" name="q" value="{{ $q }}" class="form-control" placeholder="Correo, asunto, descripción o clase">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="notification-status">Estado</label>
                    <select id="notification-status" name="status" class="form-select">
                        <option value="">Todos</option>
                        @foreach(\App\Models\NotificationDispatchLog::STATUS_LABELS as $value => $label)
                            <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="notification-channel">Canal</label>
                    <select id="notification-channel" name="channel" class="form-select">
                        <option value="">Todos</option>
                        <option value="mail" @selected($channel==='mail')>Correo</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="notification-event">Evento</label>
                    <select id="notification-event" name="event" class="form-select" data-slep-select="search">
                        <option value="">Todos</option>
                        @foreach($events as $eventKey)
                            <option value="{{ $eventKey }}" @selected($event===$eventKey)>{{ $eventKey }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="notification-from">Desde</label>
                    <input id="notification-from" type="date" name="date_from" value="{{ $dateFrom }}" class="form-control">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="notification-to">Hasta</label>
                    <input id="notification-to" type="date" name="date_to" value="{{ $dateTo }}" class="form-control">
                </div>
                <div class="col-md-8 d-flex gap-2">
                    <button type="submit" class="slep-listing__button slep-listing__button--primary">Filtrar</button>
                    <a href="{{ route('admin.notification-logs.index') }}" class="slep-listing__button slep-listing__button--secondary">Limpiar</a>
                </div>
            </form>
        </div>
    </div>

    <div class="slep-listing__panel overflow-hidden">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Fecha</th>
                        <th>Estado</th>
                        <th>Destinatario</th>
                        <th>Asunto / evento</th>
                        <th>Relacionado</th>
                        <th>Disparado por</th>
                        <th class="text-end">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($items as $item)
                    <tr>
                        <td>{{ $item->id }}</td>
                        <td class="text-nowrap">{{ cl_datetime($item->created_at) }}</td>
                        <td>@include('admin.notification-logs.status')</td>
                        <td>
                            <div class="fw-semibold">{{ $item->recipient_name ?: '—' }}</div>
                            <div class="small text-muted">{{ $item->recipient_email ?: '—' }}</div>
                        </td>
                        <td>
                            <div class="fw-semibold">{{ $item->subject ?: 'Sin asunto registrado' }}</div>
                            <div class="small text-muted">{{ $item->event_key ?: ($item->mailable_class ?: $item->notification_class ?: '—') }}</div>
                        </td>
                        <td>
                            @if($item->related)
                                <div class="fw-semibold">{{ class_basename($item->related_type) }}</div>
                                <div class="small text-muted">ID {{ $item->related_id }}</div>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td>
                            @if($item->triggeredBy)
                                <div class="fw-semibold">{{ $item->triggeredBy->nombre_completo ?: $item->triggeredBy->email }}</div>
                                <div class="small text-muted">{{ $item->triggeredBy->email }}</div>
                            @else
                                <span class="text-muted">Sistema</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <a href="{{ route('admin.notification-logs.show', $item) }}" class="btn btn-sm btn-outline-primary">Ver</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">No hay notificaciones registradas con los filtros aplicados.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($items->hasPages())
            <div class="p-3">{{ $items->links() }}</div>
        @endif
    </div>
</div>
@endsection

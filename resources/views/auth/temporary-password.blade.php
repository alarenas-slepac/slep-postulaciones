@extends('layouts.app')

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6 col-xl-5">
            <div class="card sga-auth-card">
                <div class="card-body">
                    <div class="sga-auth-eyebrow text-primary"><i class="bi bi-key me-1" aria-hidden="true"></i> Acceso al SGA</div>
                    <h1 class="h4 sga-auth-section-title mb-3">Cambiar contraseña</h1>

                    @if (! $valid)
                        <div class="alert alert-warning" role="alert">
                            El enlace ya no está disponible. Revisa el último correo recibido o solicita un nuevo enlace.
                        </div>
                        @guest
                            <a href="{{ route('password.request') }}" class="btn btn-primary">Solicitar otro enlace</a>
                            <a href="{{ route('login') }}" class="btn btn-link">Iniciar sesión</a>
                        @else
                            <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary">Volver al inicio</a>
                        @endguest
                    @elseif ($otherAccount)
                        <p>Has iniciado sesión con otra cuenta. Cierra esa sesión y vuelve a abrir el enlace del correo.</p>
                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button class="btn btn-outline-secondary" type="submit">Cerrar sesión</button>
                        </form>
                    @else
                        <p class="sga-auth-muted">Ingresa la clave temporal del último correo y elige una contraseña diferente para iniciar sesión.</p>
                        <form method="POST" action="{{ route('password.temporary.update', [$account, $token]) }}">
                            @csrf
                            <div class="mb-3">
                                <label class="form-label" for="temporary">Clave temporal <span class="text-danger">*</span></label>
                                <input type="password" id="temporary" name="current_password" autocomplete="one-time-code" required
                                    class="form-control @error('current_password') is-invalid @enderror" maxlength="64">
                                @error('current_password')
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="new-password">Nueva contraseña <span class="text-danger">*</span></label>
                                <input type="password" id="new-password" name="password" autocomplete="new-password" required
                                    class="form-control @error('password') is-invalid @enderror" minlength="8" maxlength="72" aria-describedby="new-password-help">
                                <div id="new-password-help" class="form-text">Usa al menos 8 caracteres.</div>
                                @error('password')
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="confirm-password">Confirmar nueva contraseña <span class="text-danger">*</span></label>
                                <input type="password" id="confirm-password" name="password_confirmation" autocomplete="new-password"
                                    class="form-control" minlength="8" maxlength="72" required>
                            </div>
                            <div class="sga-auth-actions d-flex flex-wrap justify-content-end gap-2">
                                <a href="{{ auth()->check() ? route('dashboard') : route('login') }}" class="btn btn-outline-secondary">Cancelar</a>
                                <button type="submit" class="btn btn-primary">Guardar contraseña</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

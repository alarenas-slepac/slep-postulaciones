<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TemporaryPasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class AssignTemporaryPasswordController extends Controller
{
    public function __invoke(Request $request, User $user, TemporaryPasswordReset $resets): RedirectResponse
    {
        abort_if($request->session()->has('tutorial_postulante_impersonation'), 403);

        $data = $request->validate([
            'password' => ['bail', 'required', 'string', 'min:8', 'max:64', 'regex:/\A[^\s\p{C}]+\z/u', 'regex:/\A.{1,72}\z/s', 'confirmed'],
        ], [
            'password.required' => 'Ingresa la clave temporal.',
            'password.min' => 'Usa al menos 8 caracteres.',
            'password.max' => 'Usa hasta 64 caracteres.',
            'password.regex' => 'Usa una clave más corta, sin espacios ni caracteres invisibles.',
            'password.confirmed' => 'La confirmación de la clave temporal no coincide.',
        ]);

        try {
            $resets->issue($user, $data['password']);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            logger()->error('No se pudo emitir una clave temporal.', ['exception_type' => get_class($exception)]);

            return to_route('admin.users.show', $user)->withErrors([
                'password' => 'No se pudo programar el correo. Revisa la cuenta y vuelve a intentarlo.',
            ]);
        }

        return to_route('admin.users.show', $user)
            ->with('status', 'Se programó el envío de la clave temporal y el enlace de cambio al correo registrado.');
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TemporaryPasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class TemporaryPasswordController extends Controller
{
    public function edit(Request $request, int $account, string $token, TemporaryPasswordReset $resets): Response
    {
        $user = User::find($account);
        $valid = $user && $resets->validFor($user, $token);
        $otherAccount = $request->user() && $request->user()->getKey() !== $account;

        return response()->view('auth.temporary-password', compact('valid', 'otherAccount', 'account', 'token'), $valid ? 200 : 410)
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function update(Request $request, int $account, string $token, TemporaryPasswordReset $resets): RedirectResponse
    {
        abort_if($request->user() && $request->user()->getKey() !== $account, 403);

        $data = $request->validate([
            'current_password' => ['bail', 'required', 'string', 'max:64', 'regex:/\A[^\x00]{1,72}\z/'],
            'password' => ['bail', 'required', 'string', 'different:current_password', 'confirmed', 'regex:/\A[^\x00]{1,72}\z/', Password::defaults()],
        ], [
            'current_password.required' => 'Ingresa la clave temporal que recibiste por correo.',
            'current_password.max' => 'Revisa la clave temporal.',
            'current_password.regex' => 'Revisa la clave temporal.',
            'password.required' => 'Ingresa una nueva contraseña.',
            'password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
            'password.different' => 'La nueva contraseña debe ser distinta de la clave temporal.',
            'password.regex' => 'La contraseña es demasiado larga o contiene caracteres no válidos.',
        ]);

        if (! $resets->reset($account, $token, $data['current_password'], $data['password'])) {
            return to_route('password.temporary.edit', [$account, $token])
                ->withErrors(['current_password' => 'Clave temporal incorrecta o enlace vencido. Revisa el último correo recibido.']);
        }

        if ($request->user()) {
            Auth::guard('web')->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with('status', 'Tu contraseña se actualizó. Inicia sesión con tu nueva contraseña.');
    }
}

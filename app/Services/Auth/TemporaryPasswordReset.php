<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\Auth\TemporaryPasswordAssigned;
use App\Support\NotificationAudit;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TemporaryPasswordReset
{
    private const TABLE = 'temporary_password_resets';
    private const MAX_ATTEMPTS = 5;

    public static function minutes(): int
    {
        return (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
    }

    public function issue(User $account, #[\SensitiveParameter] string $temporary): void
    {
        if (! TemporaryPasswordAssigned::canDeliverPrivately()) {
            throw ValidationException::withMessages(['password' => 'El correo no está configurado para enviar claves de forma privada. Contacta al administrador técnico del SGA.']);
        }

        DB::transaction(function () use ($account, $temporary) {
            $user = User::query()->lockForUpdate()->findOrFail($account->getKey());
            if (! filter_var($user->email, FILTER_VALIDATE_EMAIL) || $user->email !== $account->email) {
                throw ValidationException::withMessages(['password' => 'Revisa el correo registrado en la ficha antes de enviar la clave.']);
            }
            if (Hash::check($temporary, $user->getAuthPassword())) {
                throw ValidationException::withMessages(['password' => 'Elige otra clave temporal.']);
            }

            $token = Str::random(64);
            $expires = now()->addMinutes(self::minutes());
            DB::table(self::TABLE)->updateOrInsert(['user_id' => $user->getKey()], [
                'token_hash' => $this->digest($user, $token),
                'password_hash' => Hash::make($temporary),
                'attempts' => 0,
                'expires_at' => $expires,
            ]);

            NotificationAudit::dispatchNotification($user, new TemporaryPasswordAssigned($token, $temporary, $expires), [
                'event_key' => 'auth.temporary_password',
                'description' => 'Asignación de clave temporal por un administrador',
                'subject' => TemporaryPasswordAssigned::SUBJECT,
                'related' => $user,
            ]);
        });
    }

    public function validFor(User $user, string $token): bool
    {
        return $this->pending($user, $token) !== null;
    }

    public function reset(int $id, string $token, #[\SensitiveParameter] string $temporary, #[\SensitiveParameter] string $password): bool
    {
        $updated = DB::transaction(function () use ($id, $token, $temporary, $password) {
            // Al igual que al emitir, bloquear primero la cuenta para serializar envíos y consumos.
            $user = User::query()->lockForUpdate()->find($id);
            if (! $user || ! ($pending = $this->pending($user, $token))) {
                return null;
            }

            $row = DB::table(self::TABLE)->where('user_id', $id);
            if (! Hash::check($temporary, $pending->password_hash)) {
                if ($pending->attempts + 1 >= self::MAX_ATTEMPTS) {
                    $row->delete();
                } else {
                    $row->increment('attempts');
                }

                return null;
            }

            $user->forceFill(['password' => Hash::make($password)]);
            $user->setRememberToken(Str::random(60));
            $user->saveOrFail();
            $row->delete();
            Password::broker()->deleteToken($user);
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $id)->delete();
            }

            return $user;
        });

        if (! $updated) {
            return false;
        }

        event(new PasswordReset($updated));

        return true;
    }

    private function pending(User $user, string $token): ?object
    {
        $row = DB::table(self::TABLE)->where('user_id', $user->getKey())
            ->where('expires_at', '>', now())->first();

        return $row && hash_equals($row->token_hash, $this->digest($user, $token)) ? $row : null;
    }

    private function digest(User $user, string $token): string
    {
        // Cambiar el correo o la contraseña por cualquier otra vía invalida también el enlace.
        return hash('sha256', $token."\0".$user->email."\0".$user->getAuthPassword());
    }
}

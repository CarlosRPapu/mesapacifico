<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    public function showForgot()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
        ], [
            'email.required' => 'El correo es obligatorio. Escríbelo para continuar.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.max' => 'El correo es demasiado largo. Máximo 190 caracteres.',
        ], [
            'email' => 'correo',
        ]);

        $data['email'] = Str::lower(trim($data['email']));

        try {
            $status = Password::sendResetLink($data);
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'No se pudo enviar el correo en este momento. Revisa la configuración de correo e intenta de nuevo.']);
        }

        if ($status === Password::RESET_LINK_SENT) {
            $message = (string) config('mail.default') === 'log'
                ? 'Solicitud registrada en modo local. El enlace quedó en storage/logs/mail.log; configura MAIL_MAILER=smtp para recibirlo en tu correo.'
                : 'Te enviamos un enlace para restablecer tu contraseña. Revisa tu bandeja de entrada y spam.';

            return back()->with('status', $message);
        }

        $message = match ($status) {
            Password::INVALID_USER => 'No encontramos una cuenta con ese correo.',
            Password::RESET_THROTTLED => 'Espera un momento antes de solicitar otro enlace.',
            default => 'No se pudo enviar el enlace. Intenta de nuevo.',
        };

        return back()->withInput($request->only('email'))->withErrors(['email' => $message]);
    }

    public function showReset(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'token.required' => 'El enlace no es válido. Solicita uno nuevo.',
            'email.required' => 'El correo es obligatorio.',
            'email.email' => 'El correo no tiene un formato válido.',
            'password.required' => 'La nueva contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
        ], [
            'email' => 'correo',
            'password' => 'nueva contraseña',
        ]);

        $data['email'] = Str::lower(trim($data['email']));

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();

            event(new PasswordReset($user));
        });

        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with('status', 'Contraseña actualizada. Inicia sesión con tu nueva contraseña.');
        }

        $message = match ($status) {
            Password::INVALID_TOKEN => 'El enlace de recuperación no es válido o ya venció. Solicita uno nuevo.',
            Password::INVALID_USER => 'No encontramos una cuenta con ese correo.',
            default => 'No se pudo restablecer la contraseña. Intenta de nuevo.',
        };

        throw ValidationException::withMessages(['email' => $message]);
    }
}

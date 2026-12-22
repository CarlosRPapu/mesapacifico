<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function edit(Request $request)
    {
        $user = $request->user();

        return view($user->role === 'superadmin' ? 'admin.account' : 'account.edit', [
            'user' => $user,
        ]);
    }

    public function updateEmail(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => ['required', 'current_password'],
        ], [
            'email.required' => 'El nuevo correo es obligatorio.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.max' => 'El correo es demasiado largo. Máximo 190 caracteres.',
            'email.unique' => 'Ese correo ya está registrado en otra cuenta.',
            'current_password.required' => 'Escribe tu contraseña actual para confirmar el cambio.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ], [
            'email' => 'nuevo correo',
            'current_password' => 'contraseña actual',
        ]);

        $user->forceFill([
            'email' => Str::lower(trim($data['email'])),
            'email_verified_at' => null,
        ])->save();

        return back()->with('ok', 'Correo actualizado a '.$user->email.'. Úsalo para iniciar sesión y recuperar tu contraseña.');
    }

    public function updatePassword(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.required' => 'Escribe tu contraseña actual para confirmar el cambio.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
            'password.required' => 'La nueva contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
        ], [
            'current_password' => 'contraseña actual',
            'password' => 'nueva contraseña',
        ]);

        $user->forceFill([
            'password' => $data['password'],
            'remember_token' => Str::random(60),
        ])->save();

        return back()->with('ok', 'Contraseña actualizada. La próxima vez inicia sesión con tu nueva contraseña.');
    }
}

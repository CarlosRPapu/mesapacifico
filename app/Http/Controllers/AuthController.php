<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'El correo es obligatorio. Escríbelo para continuar.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'password.required' => 'La contraseña es obligatoria. Escríbela para continuar.',
        ], [
            'email' => 'correo',
            'password' => 'contraseña',
        ]);

        if (!Auth::attempt($data, true)) {
            return back()->withErrors(['email' => 'Las credenciales no coinciden con nuestro registro. Revisa el correo y la contraseña, o usa los accesos de tu cuenta.'])->onlyInput('email');
        }

        $request->session()->regenerate();

        if (!$request->user()->active) {
            Auth::logout();
            return back()->withErrors(['email' => 'Esta cuenta está desactivada. Contacta al administrador para reactivarla.']);
        }

        if ($request->user()->role === 'superadmin') {
            return redirect()->intended(route('admin.dashboard'));
        }

        // El correo/contraseña identifica el dispositivo. El uso cotidiano continúa con PIN.
        $request->session()->forget(['pin_verified', 'pin_verified_at']);

        return redirect()->route('pin.show');
    }

    public function showPin(Request $request)
    {
        if ($request->session()->get('pin_verified')) {
            return redirect()->intended(route('restaurant.dashboard'));
        }

        return view('auth.pin');
    }

    public function verifyPin(Request $request)
    {
        $data = $request->validate([
            'pin' => ['required', 'digits:4'],
        ], [
            'pin.required' => 'El PIN es obligatorio. Escribe tus 4 dígitos para continuar.',
            'pin.digits' => 'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
        ], [
            'pin' => 'PIN',
        ]);

        if (!$request->user()->verifyPin($data['pin'])) {
            return back()->withErrors(['pin' => 'El PIN no es correcto. Verifica tus 4 dígitos e inténtalo nuevamente.']);
        }

        $request->session()->put('pin_verified', true);
        $request->session()->put('pin_verified_at', now()->timestamp);

        return redirect()->intended(route('restaurant.dashboard'));
    }

    public function lock(Request $request)
    {
        $request->session()->forget(['pin_verified', 'pin_verified_at']);
        return redirect()->route('pin.show');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}

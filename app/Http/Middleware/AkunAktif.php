<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Akun yang dinonaktifkan langsung keluar, walau masih punya sesi / "ingat saya" (masuknya ditolak di LoginRequest). */
class AkunAktif
{
    public const PESAN = 'Akun ini sudah dinonaktifkan. Hubungi Owner atau admin untuk mengaktifkannya lagi.';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_active === false) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => self::PESAN], 401)
                : redirect()->route('login')->withErrors(['email' => self::PESAN]);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountApproved
{
    /**
     * Memastikan pengguna yang terautentikasi memiliki status akun aktif ('approved').
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check() && ! Auth::user()->isApproved()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Akun Anda belum disetujui atau telah dinonaktifkan oleh Admin PUSTIKOM.',
                ], 403);
            }

            return redirect()->route('login')
                ->with('error', 'Akun Anda belum disetujui atau telah dinonaktifkan oleh Admin PUSTIKOM.');
        }

        return $next($request);
    }
}

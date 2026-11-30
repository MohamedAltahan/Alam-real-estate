<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * المستخدم الذي أُوقف وهو داخل (بجلسة أو بـ «تذكّرني») يُخرَج مع أول طلب:
 * تُنهى الجلسة ويُبطَل رمز التذكّر، ويعود لشاشة الدخول برسالة الإيقاف.
 */
class SignOutSuspendedUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isSuspended()) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $request->expectsJson()
            ? response()->json(['message' => User::SUSPENDED_MESSAGE], 401)
            : redirect()->route('login')->withErrors(['email' => User::SUSPENDED_MESSAGE]);
    }
}

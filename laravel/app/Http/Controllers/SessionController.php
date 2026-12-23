<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/** Signing in and out. Users are created on the command line; there is no public registration. */
class SessionController
{
    private const int ATTEMPTS_PER_MINUTE = 5;

    public function create(): Response
    {
        return response()->view('sign_in', ['error' => null]);
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $email = mb_strtolower(trim((string) $request->string('email')));
        $password = (string) $request->string('password');

        $key = 'sign-in:'.sha1($email.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            return response()->view('sign_in', ['error' => 'Too many attempts. Wait a minute.'], 429);
        }
        if (! Auth::attempt(['email' => $email, 'password' => $password])) {
            RateLimiter::hit($key);

            return response()->view('sign_in', ['error' => 'Wrong email or password.'], 401);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/sign-in');
    }
}

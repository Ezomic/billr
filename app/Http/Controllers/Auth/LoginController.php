<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Concerns\InteractsWithCurrentUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    use InteractsWithCurrentUser;

    public function show(): Response
    {
        return Inertia::render('auth/Login', [
            'devLogin' => app()->isLocal(),
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->ensureIsNotRateLimited();

        if (! Auth::attempt($request->only('email', 'password'), $request->boolean('remember'))) {
            $request->hitRateLimiter();

            return back()->withErrors(['email' => 'These credentials do not match our records.']);
        }

        $request->clearRateLimiter();
        $request->session()->regenerate();

        $user = $this->currentUser();

        // Intended first, so an invitation that sent its invitee here gets accepted after sign-in.
        if ($user->isClient()) {
            return redirect()->intended(route('portal.dashboard'));
        }

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(): RedirectResponse
    {
        Auth::logout();

        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('login');
    }
}

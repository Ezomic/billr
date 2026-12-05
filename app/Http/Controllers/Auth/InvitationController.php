<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\AcceptClientInvitation;
use App\Actions\AcceptWorkspaceInvitation;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    public function show(string $token): Response|RedirectResponse
    {
        $invitation = Invitation::where('token', $token)->firstOrFail();

        if (! $invitation->isPending()) {
            return redirect()->route('login')->withErrors(['invitation' => 'This invitation is no longer valid.']);
        }

        $existingUser = User::where('email', $invitation->email)->first();

        if ($existingUser !== null) {
            return $this->acceptForExistingAccount($invitation, $existingUser);
        }

        return Inertia::render('auth/AcceptInvitation', [
            'token' => $token,
            'email' => $invitation->email,
            'type' => $invitation->workspace_id ? 'workspace' : 'client',
            'workspaceName' => $invitation->workspace?->name,
            'clientName' => $invitation->client?->name,
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invitation = Invitation::where('token', $token)->firstOrFail();

        if (! $invitation->isPending()) {
            return redirect()->route('login')->withErrors(['invitation' => 'This invitation is no longer valid.']);
        }

        $existingUser = User::where('email', $invitation->email)->first();

        if ($existingUser !== null) {
            return $this->acceptForExistingAccount($invitation, $existingUser);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        /** @var string $name */
        $name = $request->input('name');
        /** @var string $password */
        $password = $request->input('password');

        $user = $this->accept($invitation, $name, $password);
        Auth::login($user);

        return $this->redirectAfterAccepting($invitation);
    }

    // The token alone must never sign anyone into an account that already exists:
    // its owner signs in first, and the invitation is accepted on the way back.
    private function acceptForExistingAccount(Invitation $invitation, User $existingUser): RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->guest(route('login'))->withErrors([
                'invitation' => "Sign in as {$invitation->email} to accept this invitation.",
            ]);
        }

        abort_unless(Auth::id() === $existingUser->id, 403, 'This invitation is for a different account.');

        // The actions only use name and password to create an account, and this one exists.
        $this->accept($invitation, $existingUser->name, '');

        return $this->redirectAfterAccepting($invitation)->with('success', 'Invitation accepted.');
    }

    private function accept(Invitation $invitation, string $name, string $password): User
    {
        if ($invitation->workspace_id) {
            return app(AcceptWorkspaceInvitation::class)->handle(
                invitation: $invitation,
                name: $name,
                password: $password,
            );
        }

        return app(AcceptClientInvitation::class)->handle(
            invitation: $invitation,
            name: $name,
            password: $password,
        );
    }

    private function redirectAfterAccepting(Invitation $invitation): RedirectResponse
    {
        return redirect()->route($invitation->workspace_id ? 'dashboard' : 'portal.dashboard');
    }
}

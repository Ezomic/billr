<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserObserver
{
    /**
     * id-client links a first ID sign-in to the row that holds the same email.
     * Registration and email changes here never prove an address, so whoever
     * set the row up may not be the person ID just vouched for: every local way
     * in goes before the ID user takes it over.
     */
    public function updating(User $user): void
    {
        if (! $user->isDirty('idp_id') || $user->getAttribute('idp_id') === null) {
            return;
        }

        if ($user->email_verified_at !== null && $user->getOriginal('idp_id') === null) {
            return;
        }

        $this->revokeLocalSignIns($user);

        $user->forceFill(['email_verified_at' => Date::now()]);
    }

    /**
     * This runs while id-client saves the user, before Auth::login, which moves
     * the callback's session to a fresh id, so that sign-in survives.
     */
    private function revokeLocalSignIns(User $user): void
    {
        $user->tokens()->delete();

        $connection = Config::get('session.connection');

        DB::connection(is_string($connection) ? $connection : null)
            ->table(Config::string('session.table'))
            ->where('user_id', $user->id)
            ->delete();

        // Replaced rather than nulled: Laravel refuses a remember-me cookie for a
        // user whose password is not a string, which would end the ID sign-in.
        $user->forceFill([
            'password' => Str::random(64),
            'remember_token' => Str::random(60),
        ]);
    }
}

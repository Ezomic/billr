<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class AcceptClientInvitation
{
    public function handle(Invitation $invitation, string $name, string $password): User
    {
        $user = User::firstOrCreate(
            ['email' => $invitation->email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'type' => 'client',
            ],
        );

        // The token was mailed to this address, so using it proves the address.
        if ($user->wasRecentlyCreated) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $client = $invitation->client;

        if ($client === null) {
            throw new InvalidArgumentException("Invitation {$invitation->id} has no client.");
        }

        if (! $client->portalUsers()->where('user_id', $user->id)->exists()) {
            $client->portalUsers()->attach($user->id);
        }

        $invitation->update(['accepted_at' => now()]);

        return $user;
    }
}

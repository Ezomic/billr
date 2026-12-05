<?php

declare(strict_types=1);

namespace App\Actions;

use App\Mail\ClientPortalAccessMail;
use App\Models\Client;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class SendClientPortalAccess
{
    public const EXPIRES_AFTER_DAYS = 30;

    public function handle(Client $client): void
    {
        $token = Str::random(64);

        // Only the hash is kept: the plain token goes out in this mail and nowhere else.
        $client->forceFill([
            'portal_token' => Client::hashPortalToken($token),
            'portal_token_expires_at' => now()->addDays(self::EXPIRES_AFTER_DAYS),
        ])->save();

        Mail::to($client->email)->send(new ClientPortalAccessMail($client, $token));
    }
}

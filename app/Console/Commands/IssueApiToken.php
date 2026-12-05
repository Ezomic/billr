<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class IssueApiToken extends Command
{
    protected $signature = 'billr:token {email} {--name=api} {--ability=time-entries:create}';

    protected $description = 'Mint a scoped API token for another app to report time entries';

    public function handle(): int
    {
        $email = $this->argument('email');
        $email = is_string($email) ? $email : '';

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user with email {$email}.");

            return self::FAILURE;
        }

        $name = $this->option('name');
        $ability = $this->option('ability');
        $ability = is_string($ability) ? $ability : 'time-entries:create';

        $token = $user->createToken(is_string($name) ? $name : 'api', [$ability]);

        $this->info("Token for {$user->email} (ability: {$ability}), shown once:");
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}

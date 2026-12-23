<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('user:create {email}')]
#[Description('Create a user and print a random password')]
class CreateUser extends Command
{
    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        if (! str_contains($email, '@')) {
            $this->error('That is not an email address.');

            return self::FAILURE;
        }
        if (User::where('email', $email)->exists()) {
            $this->error('This user exists already.');

            return self::FAILURE;
        }
        // Generated instead of passed in, so it does not end up in the shell history.
        $password = Str::random(24);
        User::create(['email' => $email, 'password' => $password]);
        $this->line("Created {$email}");
        $this->line("Password: {$password}");

        return self::SUCCESS;
    }
}

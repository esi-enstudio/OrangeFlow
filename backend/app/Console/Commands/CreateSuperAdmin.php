<?php

namespace App\Console\Commands;

use App\Models\Scopes\UserHouseScope;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateSuperAdmin extends Command
{
    protected $signature = 'admin:create {email} {--name=Super Admin}';

    protected $description = 'Create the initial super-admin account and print its temporary password.';

    public function handle(): int
    {
        if (User::withoutGlobalScope(UserHouseScope::class)->where('legacy_role', 'super_admin')->exists()) {
            $this->error('A super-admin account already exists.');

            return self::FAILURE;
        }

        $email = (string) $this->argument('email');
        $validator = Validator::make(
            ['email' => $email],
            ['email' => ['required', 'email', 'max:255', 'unique:users,email']],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first('email'));

            return self::FAILURE;
        }

        $password = Str::password(40);
        $user = new User;
        $user->name = (string) $this->option('name');
        $user->email = $email;
        $user->password = $password;
        $user->legacy_role = 'super_admin';
        $user->save();

        $this->info("Super-admin created: {$user->email}");
        $this->line("Temporary password: {$password}");
        $this->warn('Save this password securely; it will not be shown again.');

        return self::SUCCESS;
    }
}

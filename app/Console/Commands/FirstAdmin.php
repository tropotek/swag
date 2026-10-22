<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class FirstAdmin extends Command
{
    protected $signature = 'swag:first-admin';

    protected $description = 'On a fresh install, create the first admin from SWAG_ADMIN_* env vars (container entrypoint)';

    /**
     * Always succeeds: a missing or bad setting is reported, never allowed to stop the container.
     */
    public function handle(): int
    {
        if (User::where('is_admin', true)->exists()) {
            return self::SUCCESS;
        }

        $email = mb_strtolower(trim((string) config('swag.first_admin.email')));
        if ($email === '') {
            $this->components->warn('No admin yet. Set SWAG_ADMIN_EMAIL and restart, or run: php artisan swag:create-admin');

            return self::SUCCESS;
        }

        $password = (string) config('swag.first_admin.password');
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(20, symbols: false);
        }

        $input = [
            'name' => (string) (config('swag.first_admin.name') ?: 'Admin'),
            'email' => $email,
            'password' => $password,
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error("First admin not created: {$message}");
            }

            return self::SUCCESS;
        }

        User::forceCreate([...$input, 'is_admin' => true, 'must_change_password' => $generated]);

        if ($generated) {
            $this->components->warn("First admin {$email} password (shown once): {$password}");
        } else {
            $this->components->info("First admin {$email} created.");
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateAdminUser extends Command
{
    protected $signature = 'attendance:make-admin';

    protected $description = 'Create the first Daymark administrator account';

    public function handle(): int
    {
        if (User::query()->where('role', 'admin')->exists()) {
            $this->error('An administrator account already exists.');

            return self::FAILURE;
        }

        $name = trim($this->ask('Administrator name'));
        $email = mb_strtolower(trim($this->ask('Administrator email')));
        $password = $this->secret('Administrator password (at least 12 characters)');

        $validator = Validator::make(
            compact('name', 'email', 'password'),
            [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'email', 'max:254', 'unique:users,email'],
                'password' => [
                    'required',
                    'string',
                    'min:12',
                    'max:72',
                    fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                        ? $fail('The password may not exceed 72 UTF-8 bytes.')
                        : null,
                ],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'admin',
        ]);

        $this->info("Administrator account created for {$email}.");

        return self::SUCCESS;
    }
}

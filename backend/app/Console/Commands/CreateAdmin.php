<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\Regex;
use MongoDB\Driver\Exception\Exception as MongoException;
use Throwable;

class CreateAdmin extends Command
{
    protected $signature = 'slpa:create-admin {--name= : Administrator full name} {--email= : Administrator email address}';

    protected $description = 'Provision an active administrator using a securely prompted SLPA Login Password';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command interactively. The SLPA Login Password must be entered at a hidden prompt, never as a command-line argument.');

            return self::FAILURE;
        }
        $name = $this->option('name') ?? $this->ask('Full Name');
        $email = $this->option('email') ?? $this->ask('Admin Email');
        $data = ['name' => is_string($name) ? trim($name) : $name, 'email' => is_string($email) ? mb_strtolower(trim($email)) : $email];
        $validator = Validator::make($data, ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'string', 'email', 'max:254']]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        if (User::where('email', new Regex('^'.preg_quote($data['email'], '/').'$', 'i'))->exists()) {
            $this->error('An account already uses this email. No account was overwritten.');

            return self::FAILURE;
        }
        $this->line('Create a password only for SLPA sign-in. Do not enter a Gmail password or Google App Password.');
        $data['password'] = $this->secret('SLPA Login Password');
        $data['password_confirmation'] = $this->secret('Confirm SLPA Login Password');
        $validator = Validator::make($data, ['password' => ['required', 'string', 'min:12', 'max:128', 'confirmed']]);
        if ($validator->fails()) {
            $this->error('Use a matching SLPA Login Password of 12 to 128 characters.');

            return self::FAILURE;
        }
        try {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'username' => 'admin.'.bin2hex(random_bytes(12)),
                'password' => $data['password'], 'role' => 'admin', 'is_active' => true,
                'approval_status' => 'approved', 'email_verified_at' => now(),
            ]);
        } catch (MongoException $exception) {
            if ($exception->getCode() !== 11000) {
                throw $exception;
            }
            $this->error('An account already uses this identity. No account was overwritten.');

            return self::FAILURE;
        } finally {
            unset($data['password'], $data['password_confirmation']);
        }
        try {
            AuditService::log(Request::create('/artisan/slpa:create-admin', 'POST'), 'ADMIN_CREATED', 'user', $user->id, ['source' => 'artisan', 'role' => 'admin']);
        } catch (Throwable $exception) {
            $user->delete();
            throw $exception;
        }
        $this->info('Administrator created. Sign in with the SLPA Login Password, then verify the code sent to the administrator email.');

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\ApiToken;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

class ResetAdmin extends Command
{
    protected $signature = 'slpa:reset-admin {--email= : Existing administrator email} {--name= : Administrator full name}';

    protected $description = 'Development only: reset an existing administrator SLPA Login Password and revoke all sessions';

    public function handle(): int
    {
        $database = DB::connection('mongodb')->getDatabase()->getDatabaseName();
        $testDatabase = app()->runningUnitTests() && str_starts_with($database, 'slpa_admin_test_');
        if (! app()->environment(['local', 'testing']) || ($database !== 'slpa_letter_system_v2' && ! $testDatabase)) {
            $this->error('Administrator reset is restricted to the development database.');

            return self::FAILURE;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Run interactively to confirm the reset and enter an SLPA Login Password securely.');

            return self::FAILURE;
        }
        $email = mb_strtolower(trim((string) ($this->option('email') ?? $this->ask('Existing admin email'))));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:254']])->fails()) {
            $this->error('Enter a valid administrator email.');

            return self::FAILURE;
        }
        $user = User::where('email', new Regex('^'.preg_quote($email, '/').'$', 'i'))->where('role', 'admin')->first();
        if (! $user) {
            $this->error('No administrator uses this email. No account was changed.');

            return self::FAILURE;
        }
        $name = $this->option('name') ?? $this->ask('Full Name', $user->name);
        if (Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:255']])->fails()) {
            $this->error('Enter the administrator full name.');

            return self::FAILURE;
        }
        if (! $this->confirm('Reset this administrator and revoke all existing sessions?', false)) {
            return self::FAILURE;
        }
        $password = $this->secret('New SLPA Login Password');
        $confirmation = $this->secret('Confirm New SLPA Login Password');
        if (Validator::make(['password' => $password, 'password_confirmation' => $confirmation], ['password' => ['required', 'string', 'min:12', 'max:128', 'confirmed']])->fails()) {
            $this->error('Use a matching SLPA Login Password of 12 to 128 characters.');

            return self::FAILURE;
        }
        $hash = Hash::make($password);
        unset($password, $confirmation);
        $disabled = User::whereKey($user->id)->where('role', 'admin')->where('updated_at', $user->updated_at)->update(['is_active' => false]);
        if ($disabled !== 1) {
            $this->error('The administrator changed. Review the account before retrying.');

            return self::FAILURE;
        }
        ApiToken::where('user_id', $user->id)->delete();
        LoginChallenge::where('user_id', (string) $user->id)->delete();
        DB::connection('mongodb')->getCollection('personal_access_tokens')->deleteMany(['tokenable_type' => User::class, 'tokenable_id' => ['$in' => [(string) $user->id, new ObjectId((string) $user->id)]]]);
        AuditService::log(Request::create('/artisan/slpa:reset-admin', 'POST'), 'ADMIN_RESET', 'user', $user->id, ['source' => 'artisan']);
        User::whereKey($user->id)->where('role', 'admin')->update([
            'name' => trim($name), 'email' => $email, 'password' => $hash, 'is_active' => true,
            'approval_status' => 'approved', 'email_verified_at' => now(), 'development_reset_at' => null, 'otp_generation_at' => null,
        ]);
        $this->info('Administrator reset. Previous sessions are revoked; the new SLPA Login Password and email OTP are required.');

        return self::SUCCESS;
    }
}

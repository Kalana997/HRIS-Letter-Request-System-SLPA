<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

class ReleaseDevelopmentEmail extends Command
{
    protected $signature = 'slpa:release-development-email {email : Email owned by an inactive development account} {--apply : Back up and retire the old login identity}';

    protected $description = 'Development only: release one inactive login email while retaining employee and audit relationships';

    public function handle(): int
    {
        $db = DB::connection('mongodb')->getDatabase();
        $database = $db->getDatabaseName();
        $testDatabase = app()->runningUnitTests() && str_starts_with($database, 'slpa_release_test_');
        if (! app()->environment(['local', 'testing']) || ($database !== 'slpa_letter_system_v2' && ! $testDatabase)) {
            $this->error('Email release is restricted to the development database.');

            return self::FAILURE;
        }
        $email = mb_strtolower(trim($this->argument('email')));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:254']])->fails()) {
            $this->error('Enter a valid email.');

            return self::FAILURE;
        }
        $users = User::where('email', new Regex('^'.preg_quote($email, '/').'$', 'i'))->get();
        if ($users->count() !== 1 || $users->first()->is_active) {
            $this->error('Exactly one inactive account must own this email. No account was changed.');

            return self::FAILURE;
        }
        $user = $users->first();
        $refs = [(string) $user->id, new ObjectId((string) $user->id)];
        $employeeRefs = $user->employee_id ? [(string) $user->employee_id, new ObjectId((string) $user->employee_id)] : [];
        $requestFilter = ['$or' => [['employee_id' => ['$in' => $employeeRefs]], ['reviewed_by' => ['$in' => $refs]], ['user_id' => ['$in' => $refs]], ['created_by' => ['$in' => $refs]]]];
        $documentFilter = ['$or' => [['employee_id' => ['$in' => $employeeRefs]], ['generated_by' => ['$in' => $refs]], ['user_id' => ['$in' => $refs]]]];
        if ($db->selectCollection('letter_requests')->countDocuments($requestFilter) !== 0 || $db->selectCollection('letter_documents')->countDocuments($documentFilter) !== 0) {
            $this->error('STOP: this account is linked to business letter records. No changes were made.');

            return self::FAILURE;
        }
        $filters = [
            'users' => ['_id' => new ObjectId((string) $user->id)],
            'api_tokens' => ['user_id' => ['$in' => $refs]],
            'login_challenges' => ['user_id' => ['$in' => $refs]],
            'personal_access_tokens' => ['tokenable_type' => User::class, 'tokenable_id' => ['$in' => $refs]],
            'notifications' => ['type' => ['$in' => ['employee_registration_pending', 'employee_account_approved', 'employee_account_rejected']], 'letter_request_id' => null,
                '$or' => [['user_id' => ['$in' => $refs]], ['account_user_id' => ['$in' => $refs]]]],
            'mail_deliveries' => ['user_id' => ['$in' => $refs], 'kind' => ['$in' => ['registration_approved', 'registration_rejected']]],
        ];
        $this->line('Account: '.$user->id.'; role: '.$user->role.'; inactive; no linked business letters.');
        $this->line('Retain the user ID, employee profile, and audit history; retire the email and invalidate the old password.');
        foreach ($filters as $name => $filter) {
            $this->line($name.': '.$db->selectCollection($name)->countDocuments($filter));
        }
        if (! $this->option('apply')) {
            $this->info('Dry run only. Repeat with --apply to create an encrypted backup and release the email.');

            return self::SUCCESS;
        }
        $snapshot = ['database' => $database, 'created_at' => now()->toIso8601String(), 'collections' => []];
        foreach ($filters as $name => $filter) {
            $snapshot['collections'][$name] = iterator_to_array($db->selectCollection($name)->find($filter), false);
        }
        $path = 'account-reset-backups/email-release_'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(8)).'.json.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)))) {
            $this->error('Backup failed. No changes were made.');

            return self::FAILURE;
        }
        $changed = User::whereKey($user->id)->where('email', $user->email)->where('is_active', false)->where('updated_at', $user->updated_at)->update([
            'email' => 'retired.'.$user->id.'.'.bin2hex(random_bytes(4)).'@accounts.invalid',
            'password' => Hash::make(bin2hex(random_bytes(32))), 'email_verified_at' => null,
            'verification_sent_at' => null, 'otp_generation_at' => null, 'development_reset_at' => now(),
        ]);
        if ($changed !== 1) {
            $this->error('Account changed. No email was released; inspect the encrypted backup before retrying.');

            return self::FAILURE;
        }
        foreach ($filters as $name => $filter) {
            if ($name !== 'users') {
                $db->selectCollection($name)->deleteMany($filter);
            }
        }
        AuditService::log(Request::create('/artisan/slpa:release-development-email', 'POST'), 'DEVELOPMENT_EMAIL_RELEASED', 'user', $user->id);
        $this->info('Email released. Old account remains inactive; employee and business data were preserved.');
        $this->info('Encrypted backup: '.$path);

        return self::SUCCESS;
    }
}

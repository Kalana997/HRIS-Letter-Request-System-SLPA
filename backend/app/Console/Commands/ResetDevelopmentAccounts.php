<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MongoDB\BSON\ObjectId;
use Throwable;

class ResetDevelopmentAccounts extends Command
{
    protected $signature = 'slpa:reset-development-accounts {--user=* : Explicit user ID to deactivate; repeat for each old account} {--apply : Back up and apply the displayed account reset}';

    protected $description = 'Back up and deactivate selected development accounts while preserving employee profiles and letter history';

    public function handle(): int
    {
        $db = DB::connection('mongodb')->getDatabase();
        $database = $db->getDatabaseName();
        $testDatabase = app()->runningUnitTests() && str_starts_with($database, 'slpa_reset_test_');
        if (! app()->environment(['local', 'testing']) || ($database !== 'slpa_letter_system_v2' && ! $testDatabase)) {
            $this->error('Reset refused: this command is restricted to the slpa_letter_system_v2 development database.');

            return self::FAILURE;
        }
        $ids = array_values(array_unique($this->option('user')));
        if ($ids === [] || array_filter($ids, fn ($id) => ! is_string($id) || ! preg_match('/^[a-f0-9]{24}$/', $id)) !== []) {
            $this->error('Provide explicit valid --user IDs. No broad database reset is supported.');

            return self::FAILURE;
        }
        $users = User::whereIn('id', $ids)->get();
        if ($users->count() !== count($ids)) {
            $this->error('An account was not found. No changes were made.');

            return self::FAILURE;
        }
        $references = [...$ids, ...array_map(fn ($id) => new ObjectId($id), $ids)];
        $filters = [
            'users' => ['_id' => ['$in' => array_map(fn ($id) => new ObjectId($id), $ids)]],
            'api_tokens' => ['user_id' => ['$in' => $references]],
            'personal_access_tokens' => ['tokenable_type' => User::class, 'tokenable_id' => ['$in' => $references]],
            'login_challenges' => ['user_id' => ['$in' => $references]],
            'notifications' => ['type' => ['$in' => ['employee_registration_pending', 'employee_account_approved', 'employee_account_rejected']], 'letter_request_id' => null,
                '$or' => [['user_id' => ['$in' => $references]], ['account_user_id' => ['$in' => $references]]]],
            'mail_deliveries' => ['user_id' => ['$in' => $references], 'kind' => ['$in' => ['registration_approved', 'registration_rejected']]],
        ];
        $counts = [];
        foreach ($filters as $collection => $filter) {
            $counts[$collection] = $db->selectCollection($collection)->countDocuments($filter);
        }
        $this->line('Database: '.$database);
        foreach ($users as $user) {
            $this->line('Deactivate: '.$user->id.' '.$user->username.' ('.$user->role.')');
        }
        foreach ($counts as $collection => $count) {
            $this->line($collection.': '.$count.($collection === 'users' ? ' deactivated; records retained' : ' removed'));
        }
        $this->line('Preserved: employee profiles, letter requests, documents, letter notifications, templates, official DOCX files, configuration, counters, and existing audit history.');
        if (! $this->option('apply')) {
            $this->info('Dry run only. Repeat with --apply to create an encrypted backup and reset these accounts.');

            return self::SUCCESS;
        }
        $snapshot = ['database' => $database, 'created_at' => now()->toIso8601String(), 'collections' => []];
        foreach ($filters as $collection => $filter) {
            $snapshot['collections'][$collection] = iterator_to_array($db->selectCollection($collection)->find($filter), false);
        }
        $path = 'account-reset-backups/'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(8)).'.json.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)))) {
            $this->error('Backup failed. No account data was changed.');

            return self::FAILURE;
        }
        $this->info('Encrypted backup: '.$path);
        try {
            User::whereIn('id', $ids)->update(['is_active' => false, 'development_reset_at' => now()]);
            foreach ($filters as $collection => $filter) {
                if ($collection !== 'users') {
                    $db->selectCollection($collection)->deleteMany($filter);
                }
            }
            AuditService::log(Request::create('/artisan/slpa:reset-development-accounts', 'POST'), 'DEVELOPMENT_ACCOUNTS_RESET', 'user', null, ['user_ids' => $ids, 'counts' => $counts]);
        } catch (Throwable) {
            $this->error('Reset stopped before completion. The encrypted backup is retained; inspect the selected records before retrying.');

            return self::FAILURE;
        }
        $this->info('Selected accounts deactivated and their authentication data removed. Business records were preserved.');

        return self::SUCCESS;
    }
}

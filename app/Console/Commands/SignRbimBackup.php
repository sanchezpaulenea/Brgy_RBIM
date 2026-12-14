<?php

namespace App\Console\Commands;

use App\Support\BackupSigner;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Lets an administrator correct a downloaded SQL backup and restore it
 * through Settings > Database Backup. The file must be signed with the
 * APP_KEY of the system that will restore it.
 */
class SignRbimBackup extends Command
{
    protected $signature = 'rbim:sign-backup
        {input : The corrected .sql backup}
        {output? : Where to write the signed copy (default: <input>-signed.sql)}
        {--current-key : Sign with this installation\'s APP_KEY instead of asking}';

    protected $description = 'Re-sign a corrected RBIM SQL backup so the Restore page accepts it.';

    public function handle(): int
    {
        $input = (string) $this->argument('input');

        if (! is_file($input) || ! is_readable($input)) {
            $this->components->error("Cannot read {$input}.");

            return self::FAILURE;
        }

        $output = (string) ($this->argument('output')
            ?: preg_replace('/\.sql$/i', '', $input).'-signed.sql');

        $key = $this->option('current-key')
            ? (string) config('app.key')
            : (string) $this->secret('APP_KEY of the system that will restore this file (input is hidden)');

        try {
            $signed = BackupSigner::sign((string) file_get_contents($input), trim($key));
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if (file_put_contents($output, $signed) === false) {
            $this->components->error("Cannot write {$output}.");

            return self::FAILURE;
        }

        $this->components->info("Signed backup written to {$output}");
        $this->line('Restore it from Settings > Database Backup. Records added after the backup was downloaded will be replaced.');

        return self::SUCCESS;
    }
}

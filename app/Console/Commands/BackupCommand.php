<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Nightly encrypted backup of Postgres and uploaded files, shipped off the VPS.
 *
 * Encryption: openssl AES-256-CBC with PBKDF2 using BACKUP_PASSPHRASE.
 * Off-site target: BACKUP_DESTINATION — any rclone remote ("remote:bucket/path") or an
 * scp target ("user@host:/path"). Without a destination the archive stays in storage/app/backups.
 */
class BackupCommand extends Command
{
    protected $signature = 'workspace:backup {--keep=14 : Local archives to keep}';

    protected $description = 'Create an encrypted Postgres + files backup and ship it off the VPS';

    public function handle(): int
    {
        $passphrase = config('workspace.backup.passphrase');
        if (! $passphrase) {
            $this->error('Set BACKUP_PASSPHRASE before running backups.');

            return self::FAILURE;
        }
        $dir = storage_path('app/backups');
        @mkdir($dir, 0700, true);
        $stamp = now()->format('Ymd-His');
        $work = "{$dir}/{$stamp}";
        @mkdir($work, 0700, true);

        $db = config('database.connections.pgsql');
        $this->step(['pg_dump', '--format=custom', '--no-owner', '--file', "{$work}/database.dump",
            '--host', $db['host'], '--port', (string) $db['port'], '--username', $db['username'], $db['database']],
            ['PGPASSWORD' => (string) $db['password']]);
        $this->step(['tar', '-czf', "{$work}/files.tar.gz", '-C', storage_path('app'), '--exclude=backups', '.']);

        $archive = "{$dir}/workspace-{$stamp}.tar.gz.enc";
        $this->step(['sh', '-c', 'tar -czf - -C "$1" . | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass env:BACKUP_PASSPHRASE -out "$2"', 'sh', $work, $archive],
            ['BACKUP_PASSPHRASE' => $passphrase]);
        Process::run(['rm', '-rf', $work]);
        chmod($archive, 0600);
        $this->info("Encrypted archive: {$archive}");

        if ($dest = config('workspace.backup.destination')) {
            $cmd = str_contains($dest, '@') ? ['scp', '-q', $archive, $dest] : ['rclone', 'copy', $archive, $dest];
            $this->step($cmd);
            $this->info("Shipped to {$dest}");
        } else {
            $this->warn('BACKUP_DESTINATION is not set: the archive is still on the VPS.');
        }

        $archives = glob("{$dir}/workspace-*.tar.gz.enc") ?: [];
        rsort($archives);
        foreach (array_slice($archives, (int) $this->option('keep')) as $old) {
            unlink($old);
        }

        return self::SUCCESS;
    }

    protected function step(array $command, array $env = []): void
    {
        $result = Process::timeout(3600)->env($env)->run($command);
        if ($result->failed()) {
            throw new RuntimeException('Backup step failed: '.$command[0].': '.trim($result->errorOutput()));
        }
    }
}

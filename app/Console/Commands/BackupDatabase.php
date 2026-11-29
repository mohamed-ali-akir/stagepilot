<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

#[Signature('stagepilot:backup {--connection= : connexion à sauvegarder (par défaut celle du site)}')]
#[Description('Sauvegarde la base de données (fichier .sql.gz daté) et garde les 14 dernières')]
class BackupDatabase extends Command
{
    public function handle(): int
    {
        $name = $this->option('connection');
        $connection = DB::connection(is_string($name) && $name !== '' ? $name : null);
        $folder = config('stagepilot.backup.path');
        File::ensureDirectoryExists($folder);
        $base = $folder.'/stagepilot-'.now()->format('Y-m-d-Hi');

        if ($connection->getDriverName() === 'sqlite') {
            if ($connection->getDatabaseName() === ':memory:') {
                $this->error('Base en mémoire : rien à sauvegarder.');

                return self::FAILURE;
            }
            // VACUUM INTO writes a consistent copy, even while the site is using the database
            $connection->statement('VACUUM INTO ?', [$base.'.sqlite']);
            $file = $this->compress($base.'.sqlite');
        } else {
            $config = $connection->getConfig();
            // the password goes through the environment, never on the command line (visible in the process list)
            $dump = Process::env(['MYSQL_PWD' => (string) ($config['password'] ?? '')])
                ->timeout(300)
                ->run([
                    config('stagepilot.backup.dump_binary'), '--single-transaction', '--quick', '--no-tablespaces',
                    '--host='.$config['host'], '--port='.$config['port'], '--user='.$config['username'],
                    // written straight to a file: the dump never sits whole in memory
                    '--result-file='.$base.'.sql', $config['database'],
                ]);
            if ($dump->failed() || ! is_file($base.'.sql')) {
                File::delete($base.'.sql');
                $this->error('La sauvegarde a échoué : '.trim($dump->errorOutput()));

                return self::FAILURE;
            }
            $file = $this->compress($base.'.sql');
        }

        $removed = $this->keepLatest($folder, (int) config('stagepilot.backup.keep'));
        $this->info('Sauvegarde : '.basename($file).' ('.round(filesize($file) / 1024).' Ko)'.($removed ? ", {$removed} ancienne(s) supprimée(s)" : ''));

        return self::SUCCESS;
    }

    /** Compresses the file 1 MB at a time (never the whole database in memory), then deletes the original. */
    private function compress(string $path): string
    {
        $in = fopen($path, 'rb');
        $out = gzopen($path.'.gz', 'wb9');
        if ($in === false || $out === false) {
            throw new \RuntimeException("Impossible de compresser $path");
        }
        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 1024));
        }
        fclose($in);
        gzclose($out);
        File::delete($path);

        return $path.'.gz';
    }

    /** Deletes the oldest backups beyond $keep. Returns how many were deleted. */
    private function keepLatest(string $folder, int $keep): int
    {
        $old = collect(File::glob($folder.'/stagepilot-*.gz'))->sort()->reverse()->slice($keep);
        File::delete($old->all());

        return $old->count();
    }
}

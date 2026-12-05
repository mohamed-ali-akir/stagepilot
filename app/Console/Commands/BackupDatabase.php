<?php

namespace App\Console\Commands;

use App\Services\GzipArchive;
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
    private const CHUNK = 1024 * 1024;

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
            $dumpFile = $base.'.sqlite';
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
            $dumpFile = $base.'.sql';
        }

        $file = $this->compress($dumpFile);
        $this->deleteOlderDumps($folder, $dumpFile);
        if ($file === null) {
            $this->error("La compression a échoué (disque plein ?) : la copie non compressée est gardée ($dumpFile).");

            return self::FAILURE;
        }

        $removed = $this->keepLatest($folder, (int) config('stagepilot.backup.keep'));
        $this->info('Sauvegarde : '.basename($file).' ('.round(filesize($file) / 1024).' Ko)'.($removed ? ", {$removed} ancienne(s) supprimée(s)" : ''));

        return self::SUCCESS;
    }

    /**
     * Compresses the file 1 MB at a time (never the whole database in memory). The original is deleted only once
     * the archive is known to be whole; otherwise the archive is deleted, the original kept, and null returned.
     */
    private function compress(string $path): ?string
    {
        $archive = $path.'.gz';
        $in = fopen($path, 'rb');
        $out = gzopen($archive, 'wb9');
        if ($in === false || $out === false) {
            throw new \RuntimeException("Impossible de compresser $path");
        }
        $written = true;
        while ($written && ! feof($in)) {
            $chunk = fread($in, self::CHUNK);
            $written = $chunk !== false && ($chunk === '' || gzwrite($out, $chunk) === strlen($chunk));
        }
        fclose($in);
        $written = gzclose($out) && $written;

        // the end of the archive is written when it is closed, and a failure there is not always reported:
        // the whole archive is read back (content, CRC-32 and length) before the original is deleted
        if (! $written || ! GzipArchive::isWhole($archive, (int) filesize($path))) {
            File::delete($archive);

            return null;
        }
        File::delete($path);

        return $archive;
    }

    /**
     * A dump is only kept when its compression failed. Failing night after night must not fill the disk with
     * them: only the latest one ($latest) is kept, and none once an archive is whole again.
     */
    private function deleteOlderDumps(string $folder, string $latest): void
    {
        $dumps = [...File::glob($folder.'/stagepilot-[0-9]*.sql'), ...File::glob($folder.'/stagepilot-[0-9]*.sqlite')];
        File::delete(array_values(array_filter($dumps, fn (string $dump) => $dump !== $latest)));
    }

    /** Deletes the oldest backups beyond $keep. Returns how many were deleted. */
    private function keepLatest(string $folder, int $keep): int
    {
        $old = collect(File::glob($folder.'/stagepilot-*.gz'))->sort()->reverse()->slice($keep);
        File::delete($old->all());

        return $old->count();
    }
}

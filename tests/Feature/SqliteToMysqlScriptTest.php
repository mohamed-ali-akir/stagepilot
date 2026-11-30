<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// deploy/sqlite_to_mysql.php empties each target table before copying: only its guard is played here (L94),
// never a real copy.
beforeAll(function () {
    require_once dirname(__DIR__, 2).'/deploy/sqlite_to_mysql.php';
});

it('refuses a target that is not MySQL or MariaDB', function () {
    expect(sqliteToMysqlRefusal('sqlite', fn () => [], false))->toContain('MySQL ou MariaDB');
});

it('refuses to empty a MySQL database that already holds rows, unless asked on purpose', function () {
    $counts = fn () => ['users' => 3, 'companies' => 0, 'job_applications' => 12];

    expect(sqliteToMysqlRefusal('mariadb', $counts, false))->toContain('users (3)')->toContain('job_applications (12)')->not->toContain('companies')
        ->and(sqliteToMysqlRefusal('mariadb', $counts, true))->toBeNull()
        ->and(sqliteToMysqlRefusal('mysql', fn () => ['users' => 0], false))->toBeNull();
});

it('leaves an SQLite target untouched when run with the wrong settings', function () {
    $target = tempnam(sys_get_temp_dir(), 'stagepilot-target');
    $pdo = new PDO('sqlite:'.$target);
    $pdo->exec('create table users (id integer primary key, name text)');
    $pdo->exec("insert into users (name) values ('Camille')");

    $result = Process::path(base_path())
        ->env(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $target, 'DB_URL' => ''])
        ->run([PHP_BINARY, 'deploy/sqlite_to_mysql.php']);

    expect($result->exitCode())->toBe(2)
        ->and($result->output())->toContain("Rien n'a été copié ni effacé")
        ->and((int) $pdo->query('select count(*) from users')->fetchColumn())->toBe(1);
    $pdo = null;
    File::delete($target);
});

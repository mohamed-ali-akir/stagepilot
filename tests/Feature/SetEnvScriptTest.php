<?php

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// deploy/set_env.php changes the server's .env from STDIN (a secret never goes on a command line).
// It is run on a copy, next to a throwaway .env.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/stagepilot-set-env-'.uniqid();
    File::ensureDirectoryExists($this->dir.'/deploy');
    File::copy(base_path('deploy/set_env.php'), $this->dir.'/deploy/set_env.php');
    File::put($this->dir.'/.env', "APP_NAME=StagePilot\nGROQ_API_KEY=ancienne\n");
    $this->setEnv = fn (string $name, string $value) => Process::path($this->dir)->input($value)->run([PHP_BINARY, 'deploy/set_env.php', $name]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('replaces an existing variable and adds a new one', function () {
    expect(($this->setEnv)('GROQ_API_KEY', "gsk_nouvelle\n")->successful())->toBeTrue()
        ->and(($this->setEnv)('TRUSTED_PROXIES', '10.0.0.0/8')->successful())->toBeTrue();

    expect(File::get($this->dir.'/.env'))->toBe("APP_NAME=StagePilot\nGROQ_API_KEY='gsk_nouvelle'\nTRUSTED_PROXIES='10.0.0.0/8'\n");
});

it('keeps $ and backslashes as they are, and removes the BOM added by PowerShell', function () {
    ($this->setEnv)('GROQ_API_KEY', "\u{FEFF}a\$1b\c");

    expect(File::get($this->dir.'/.env'))->toContain("GROQ_API_KEY='a\$1b\c'\n")->not->toContain("\u{FEFF}");
});

it('writes a value that Laravel reads back exactly, ${...} and # included', function (string $value) {
    expect(($this->setEnv)('GROQ_API_KEY', $value)->successful())->toBeTrue();

    expect(Dotenv::parse(File::get($this->dir.'/.env')))->toMatchArray(['APP_NAME' => 'StagePilot', 'GROQ_API_KEY' => $value]);
})->with([
    'another variable' => ['a${APP_NAME}b'],
    'a comment sign' => ['mot#passe'],
    'a backslash' => ['a\b$1'],
]);

it('refuses an invalid name or value without touching the file', function (string $name, string $value) {
    $result = ($this->setEnv)($name, $value);

    expect($result->failed())->toBeTrue()
        ->and(File::get($this->dir.'/.env'))->toBe("APP_NAME=StagePilot\nGROQ_API_KEY=ancienne\n");
})->with([
    'lower-case name' => ['groq_api_key', 'x'],
    'name with a regex' => ['A.*', 'x'],
    'empty value' => ['GROQ_API_KEY', '   '],
    'value with a space' => ['GROQ_API_KEY', 'a b'],
    'value with a quote' => ['GROQ_API_KEY', 'a"b'],
]);

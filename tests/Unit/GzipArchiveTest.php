<?php

use App\Services\GzipArchive;

beforeEach(function () {
    $this->content = str_repeat("INSERT INTO companies VALUES (1, 'Entreprise');\n", 2000).random_bytes(5000);
    $this->archive = tempnam(sys_get_temp_dir(), 'stagepilot-gz-');
    file_put_contents($this->archive, gzencode($this->content, 9));
});

afterEach(function () {
    @unlink($this->archive);
});

it('accepts an archive that decompresses whole to the expected size', function () {
    expect(GzipArchive::isWhole($this->archive, strlen($this->content)))->toBeTrue();
});

it('refuses an archive whose content is damaged, even with the right size', function () {
    $bytes = file_get_contents($this->archive);
    // the last 8 bytes are the CRC-32 and the length: one byte of the content is changed, not the length
    $middle = intdiv(strlen($bytes), 2);
    $bytes[$middle] = chr(ord($bytes[$middle]) ^ 0xFF);
    file_put_contents($this->archive, $bytes);

    expect(GzipArchive::isWhole($this->archive, strlen($this->content)))->toBeFalse();
});

it('refuses an archive whose CRC-32 is wrong, although its content has the right size', function () {
    $bytes = file_get_contents($this->archive);
    $crc = strlen($bytes) - 8;
    $bytes[$crc] = chr(ord($bytes[$crc]) ^ 0xFF);
    file_put_contents($this->archive, $bytes);

    expect(GzipArchive::isWhole($this->archive, strlen($this->content)))->toBeFalse();
});

it('refuses a cut archive (end never written)', function () {
    $bytes = file_get_contents($this->archive);
    file_put_contents($this->archive, substr($bytes, 0, -8));

    expect(GzipArchive::isWhole($this->archive, strlen($this->content)))->toBeFalse();
});

it('refuses an archive of another size, or a missing one', function () {
    expect(GzipArchive::isWhole($this->archive, strlen($this->content) + 1))->toBeFalse()
        ->and(GzipArchive::isWhole($this->archive, strlen($this->content) - 1))->toBeFalse()
        ->and(GzipArchive::isWhole($this->archive.'-absent', 0))->toBeFalse();
});

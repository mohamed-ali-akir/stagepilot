<?php

namespace App\Services;

/** Checks a .gz file from end to end before the file it was made from is deleted. */
class GzipArchive
{
    /** Read a little at a time: a very repetitive SQL dump can inflate a thousand times. */
    private const CHUNK = 16 * 1024;

    /**
     * True only if the whole archive decompresses without error, up to its last byte: the gzip end (CRC-32 and
     * length of the content) is checked by zlib, and the content has the expected size. A size check alone
     * would accept an archive whose content is damaged.
     */
    public static function isWhole(string $archive, int $expectedSize): bool
    {
        if (! is_file($archive) || ($in = fopen($archive, 'rb')) === false) {
            return false;
        }
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            fclose($in);

            return false;
        }

        $size = 0;
        $whole = true;
        while ($whole && ! feof($in)) {
            $chunk = fread($in, self::CHUNK);
            // a damaged archive makes zlib fail with a warning ("data error"): the false result is the answer
            $content = $chunk === false ? false : @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
            if ($content === false) {
                $whole = false;
            } else {
                $size += strlen($content);
                $whole = $size <= $expectedSize;
            }
        }
        fclose($in);

        return $whole && inflate_get_status($inflate) === ZLIB_STREAM_END && $size === $expectedSize;
    }
}

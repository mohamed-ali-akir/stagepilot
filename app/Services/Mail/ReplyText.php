<?php

namespace App\Services\Mail;

/**
 * The text a company really wrote in a reply. Our application is often quoted below it: it is cut off, so that
 * a model trained on replies never learns our own words. The result is bounded to MAX_CHARS characters.
 */
class ReplyText
{
    public const MAX_CHARS = 10_000;

    /** A line on its own that starts the quoted email. */
    private const QUOTE_LINES = [
        '/^\s*>/u',                                                 // "> quoted line"
        '/^\s*Le\s.+\sa\s+[ée]crit\s*:\s*$/iu',                     // Le mar. 13 oct. 2026, Marie <m@x.fr> a écrit :
        '/^\s*On\s.+\swrote\s*:\s*$/iu',                            // On Tue, Oct 13, 2026, Marie <m@x.fr> wrote:
        '/^\s*-{2,}\s*Original Message\s*-{2,}\s*$/iu',
        '/^\s*-{2,}\s*Message d[\'’]origine\s*-{2,}\s*$/iu',
        '/^\s*_{20,}\s*$/u',                                        // Outlook's line above the quoted email
    ];

    /** Gmail cuts a long "Le … a écrit :" line in two: the first half starts like this. */
    private const ATTRIBUTION_START = '/^\s*(Le|On)\s/iu';

    /** Outlook's block: "De : …" (or "From: …"), then "Envoyé : …" (or "Sent: …") a few lines below. */
    private const OUTLOOK_FROM = '/^\s*\*?(De|From)\s*:/iu';

    private const OUTLOOK_SENT = '/^\s*\*?(Envoy[ée]|Sent)\s*:/iu';

    /** Text written above the quoted email, trimmed and cut to MAX_CHARS ('' when the whole email is quoted). */
    public static function clean(string $text): string
    {
        // invalid UTF-8 could not be stored nor exported; no-break spaces (French typography) become spaces
        $text = str_replace(["\r\n", "\r", "\u{00A0}", "\u{202F}"], ["\n", "\n", ' ', ' '], mb_scrub($text, 'UTF-8'));
        $lines = explode("\n", $text);

        $kept = [];
        foreach ($lines as $i => $line) {
            if (self::startsQuote($lines, $i)) {
                break;
            }
            $kept[] = rtrim($line);
        }
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)));

        return rtrim(mb_substr($text, 0, self::MAX_CHARS));
    }

    /** Text of an HTML email: one line per block, quoted blocks marked with ">", entities decoded. */
    public static function fromHtml(string $html): string
    {
        // invalid UTF-8 would make every /u pattern fail: cleaned first
        $html = mb_scrub($html, 'UTF-8');
        $html = self::replace('#<(head|style|script)\b[^>]*>.*?</\1\s*>#isu', '', $html);
        // spaces and line breaks of the HTML source mean nothing: the tags give the lines
        $html = self::replace('/\s+/u', ' ', $html);
        $html = self::replace('#<blockquote\b[^>]*>#iu', "\n> ", $html);
        $html = self::replace('#<br\s*/?>|</(p|div|li|tr|h[1-6]|blockquote|table)\s*>#iu', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return implode("\n", array_map('trim', explode("\n", $text)));
    }

    /** preg_replace that keeps the text unchanged when PCRE gives up (backtrack limit on a huge email). */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }

    /** @param  list<string>  $lines */
    private static function startsQuote(array $lines, int $i): bool
    {
        $line = $lines[$i];
        foreach (self::QUOTE_LINES as $pattern) {
            if (preg_match($pattern, $line)) {
                return true;
            }
        }

        $next = $lines[$i + 1] ?? null;
        // a line cut in two by Gmail; when the next line is a whole attribution by itself, this one is the reply
        $nextIsAttribution = $next !== null && (preg_match(self::QUOTE_LINES[1], $next) || preg_match(self::QUOTE_LINES[2], $next));
        if ($next !== null && ! $nextIsAttribution && preg_match(self::ATTRIBUTION_START, $line)) {
            $joined = $line.' '.$next;
            if (preg_match(self::QUOTE_LINES[1], $joined) || preg_match(self::QUOTE_LINES[2], $joined)) {
                return true;
            }
        }

        if (preg_match(self::OUTLOOK_FROM, $line)) {
            foreach (array_slice($lines, $i + 1, 3) as $below) {
                if (preg_match(self::OUTLOOK_SENT, $below)) {
                    return true;
                }
            }
        }

        return false;
    }
}

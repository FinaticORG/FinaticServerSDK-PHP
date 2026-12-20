<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/**
 * json_decode() for payloads that carry money: a JSON number that is not a plain integer
 * (it has a fraction or an exponent, or more than 15 digits) is returned as its exact
 * source text instead of a float, so "0.1234567890123456789012" is not rounded. Plain
 * integers stay int; everything else decodes like json_decode($json, true).
 */
final class ExactJson
{
    /** @throws \JsonException on invalid JSON */
    public static function decode(string $json): mixed
    {
        return json_decode(self::quoteNumbers($json), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Wraps fractional/exponent/long number tokens (outside strings) in quotes; leaves the rest untouched. */
    private static function quoteNumbers(string $json): string
    {
        $length = strlen($json);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $c = $json[$i];
            if ($c === '"') {
                $start = $i;
                $i++;
                while ($i < $length && $json[$i] !== '"') {
                    $i += $json[$i] === '\\' ? 2 : 1;
                }
                $i++;
                $out .= substr($json, $start, $i - $start);
                continue;
            }
            if ($c === '-' || ($c >= '0' && $c <= '9')) {
                $start = $i;
                $i++;
                while ($i < $length && strpbrk($json[$i], '0123456789.eE+-') !== false) {
                    $i++;
                }
                $token = substr($json, $start, $i - $start);
                $digits = strlen(ltrim($token, '-'));
                $exact = strpbrk($token, '.eE') !== false || $digits > 15;
                $out .= $exact && preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $token) === 1
                    ? '"' . $token . '"'
                    : $token;
                continue;
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }
}

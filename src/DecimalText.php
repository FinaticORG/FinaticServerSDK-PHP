<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/**
 * Decimal text for a JSON number that arrived where the contract says string.
 *
 * Money fields (quantity, price, commission, market value, cost basis...) are
 * strings in the generated models. The API may send them as JSON numbers, which
 * json_decode() has already turned into int or float; this gives back the
 * shortest plain decimal that reads as the same float ("187.25", "0.000000000000000001"),
 * never an exponent and independent of the precision ini settings. Values with more
 * than about 15-17 significant digits were already rounded by json_decode().
 */
final class DecimalText
{
    public static function fromNumber(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_finite($value)) {
            throw new \InvalidArgumentException('not a finite number');
        }
        $text = sprintf('%.17e', $value);
        for ($digits = 0; $digits <= 16; $digits++) {
            $candidate = sprintf("%.{$digits}e", $value);
            if ((float) $candidate === $value) {
                $text = $candidate;
                break;
            }
        }
        return self::expand($text);
    }

    /** "1.8725e+02" -> "187.25"; "-1e-18" -> "-0.000000000000000001". */
    public static function fromScientific(string $scientific): string
    {
        return self::expand($scientific);
    }

    private static function expand(string $scientific): string
    {
        [$mantissa, $exponent] = explode('e', strtolower($scientific));
        $negative = str_starts_with($mantissa, '-');
        $mantissa = ltrim($mantissa, '+-');
        [$int, $frac] = array_pad(explode('.', $mantissa), 2, '');
        $digits = $int . $frac;
        $point = strlen($int) + (int) $exponent;
        if ($point <= 0) {
            $out = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $out = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $out = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        if (str_contains($out, '.')) {
            $out = rtrim(rtrim($out, '0'), '.');
        }
        $out = ltrim($out, '0');
        if ($out === '' || $out[0] === '.') {
            $out = '0' . $out;
        }
        return $negative && $out !== '0' ? '-' . $out : $out;
    }
}

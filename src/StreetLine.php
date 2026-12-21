<?php

declare(strict_types=1);

namespace SilverShop\AddressFormats;

/**
 * Takes a street and house number on one line apart ("Dorpsstraat 12a"), only when it's certain where the street ends.
 * The same as `splitStreetLine()` in AddressFormatScript.ss.
 */
class StreetLine
{
    /**
     * Words that don't start with a digit, one that does, and at most one short addition ("12 bis"). Another word with a
     * digit makes it uncertain: "Plein 1944 5", "Kerkstraat 12 2".
     */
    private const PATTERN = '/^([^\d ][^ ]*(?: +[^\d ][^ ]*)*) +(\d[^ ]*(?: +[^\d ][^ ]{0,4})?)$/u';

    /**
     * Shorter ones are left alone: "t/o 12" and "bij 12" are house numbers (opposite, near).
     */
    private const MIN_STREET_LENGTH = 4;

    /**
     * @param string $line what the house-number field has
     * @param string $street what the street field has
     * @return array{0: string, 1: string}|null the street and the number, or null to leave both as they are
     */
    public static function split(string $line, string $street): ?array
    {
        $line = trim($line);
        $street = trim($street);
        if ($street !== '' && mb_stripos($line, $street) === 0) {
            $rest = mb_substr($line, mb_strlen($street));
            if (preg_match('/^[ ,]+(\d.*)$/u', $rest, $match)) {
                return [$street, $match[1]];
            }
        }
        // Another street than the one given: not ours to change.
        if (($street !== '' && $street !== $line) || !preg_match(self::PATTERN, $line, $match)) {
            return null;
        }
        $name = rtrim($match[1], ',');

        return mb_strlen($name) >= self::MIN_STREET_LENGTH ? [$name, $match[2]] : null;
    }
}

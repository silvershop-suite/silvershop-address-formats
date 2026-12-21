<?php

declare(strict_types=1);

namespace SilverShop\AddressFormats\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\AddressFormats\StreetLine;
use SilverShop\Model\Address;
use SilverStripe\Dev\SapphireTest;

/**
 * Safari fills in "Dorpsstraat 12a" in the house-number field: only the number stays there, and a real house number is
 * never changed.
 */
class StreetLineTest extends SapphireTest
{
    protected $usesDatabase = true;

    /**
     * @param array{0: string, 1: string}|null $expected
     */
    #[DataProvider('provideLines')]
    public function testSplit(string $line, string $street, ?array $expected): void
    {
        $this->assertSame($expected, StreetLine::split($line, $street));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array{0: string, 1: string}|null}>
     */
    public static function provideLines(): array
    {
        return [
            'no street yet' => ['Dorpsstraat 12', '', ['Dorpsstraat', '12']],
            'a letter' => ['Dorpsstraat 12a', '', ['Dorpsstraat', '12a']],
            'an addition' => ['Dorpsstraat 12 bis', '', ['Dorpsstraat', '12 bis']],
            'a range' => ['Dorpsstraat 12-3', '', ['Dorpsstraat', '12-3']],
            'more words' => ['Laan van Meerdervoort 7', '', ['Laan van Meerdervoort', '7']],
            'a comma' => ['Dorpsstraat, 12', '', ['Dorpsstraat', '12']],
            'an accent' => ['Königstraße 7', 'königstraße', ['königstraße', '7']],
            'the street is there' => ['Dorpsstraat 12a', 'Dorpsstraat', ['Dorpsstraat', '12a']],
            'the same line in both' => ['Dorpsstraat 12', 'Dorpsstraat 12', ['Dorpsstraat', '12']],
            'a year in the street' => ['Plein 1944 5', 'Plein 1944', ['Plein 1944', '5']],
            'a street that starts with a digit' => ['1e Oosterstraat 5', '1e Oosterstraat', ['1e Oosterstraat', '5']],
            'a short street, given' => ['Dam 1', 'Dam', ['Dam', '1']],
            'a number' => ['12', '', null],
            'a number with an addition' => ['12 bis', '', null],
            'a number with a floor' => ['12 2', 'Dorpsstraat', null],
            'opposite' => ['t/o 12', '', null],
            'near' => ['bij 12', 'Dorpsstraat', null],
            'uncertain without the street' => ['Plein 1944 5', '', null],
            'another street' => ['Kerkstraat 5', 'Dorpsstraat', null],
            'half a street' => ['Kerkstraat 5', 'Kerk', null],
            'no number' => ['Dorpsstraat', '', null],
            'empty' => ['', '', null],
        ];
    }

    public function testASavedAddressHasTheStreetOnce(): void
    {
        $address = Address::create([
            'Country' => 'NL', 'Address' => 'Dorpsstraat', 'HouseNumber' => 'Dorpsstraat 12a',
            'PostalCode' => '1234ab', 'City' => 'Utrecht',
        ]);
        $address->write();

        $this->assertSame('Dorpsstraat', $address->Address);
        $this->assertSame('12a', $address->HouseNumber);
        $this->assertSame('1234 AB', $address->PostalCode);
        $this->assertStringContainsString('Dorpsstraat 12a', $address->toString());
        $this->assertStringNotContainsString('Dorpsstraat Dorpsstraat', $address->toString());
    }

    public function testACountryWithoutASeparateNumberIsLeftAlone(): void
    {
        $address = Address::create([
            'Country' => 'BE', 'Address' => 'Kerkstraat', 'HouseNumber' => 'Kerkstraat 5',
            'PostalCode' => '1000', 'City' => 'Brussel',
        ]);
        $address->write();

        $this->assertSame('Kerkstraat 5', $address->HouseNumber);
    }
}

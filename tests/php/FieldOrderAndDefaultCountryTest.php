<?php

declare(strict_types=1);

namespace SilverShop\AddressFormats\Tests;

use SilverShop\AddressFormats\AddressFormatRegistry;
use SilverShop\Model\Address;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\i18n\i18n;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The address form follows the country's field order (NL: postcode and house number first, the country after the
 * address), a new address starts on the shop's own country, and the switcher finds hints in other form markup.
 */
class FieldOrderAndDefaultCountryTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sellTo(['NL', 'BE', 'DE', 'US']);
        i18n::set_locale('nl_NL');
    }

    /**
     * @param string[] $countries
     */
    private function sellTo(array $countries): void
    {
        $config = SiteConfig::current_site_config();
        $config->AllowedCountries = json_encode($countries);
        $config->write();
    }

    private function fields(string $country = ''): FieldList
    {
        return Address::create($country !== '' ? ['Country' => $country] : [])->getFrontEndFields();
    }

    /**
     * @return string[] the names of the form's fields, in order
     */
    private function names(FieldList $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            $names[] = (string) $field->getName();
        }

        return $names;
    }

    public function testADutchAddressStartsWithPostcodeAndHouseNumber(): void
    {
        $this->assertSame(
            ['FirstName', 'Surname', 'Company', 'PostalCode', 'HouseNumber', 'Address', 'City', 'AddressLine2', 'State',
                'Country', 'Phone', 'AddressFormatScript'],
            $this->names($this->fields('NL'))
        );
    }

    public function testOtherCountriesKeepTheirOrderWithTheCountryAfterTheAddress(): void
    {
        $this->assertSame(
            ['FirstName', 'Surname', 'Company', 'Address', 'HouseNumber', 'AddressLine2', 'City', 'State', 'PostalCode',
                'Country', 'Phone', 'AddressFormatScript'],
            $this->names($this->fields('BE'))
        );
    }

    public function testFieldsAreTaggedForTheSwitcherToReSort(): void
    {
        $fields = $this->fields('NL');

        $this->assertSame('Country', $fields->dataFieldByName('Country')->getAttribute('data-addressformat-order'));
        $this->assertSame('PostalCode', $fields->dataFieldByName('PostalCode')->getAttribute('data-addressformat-order'));
        $this->assertSame(
            ['FirstName', 'Surname', 'Company', 'PostalCode', 'HouseNumber', 'Address', 'City', 'AddressLine2', 'State',
                'Country', 'Phone'],
            AddressFormatRegistry::singleton()->rulesForJs()['NL']['order']
        );
    }

    public function testAnEmptyOrderLeavesTheFormAsItIs(): void
    {
        $formats = (array) Config::inst()->get(AddressFormatRegistry::class, 'formats');
        $formats['default']['field_order'] = [];
        Config::modify()->set(AddressFormatRegistry::class, 'formats', $formats);

        $names = $this->names($this->fields('BE'));

        $this->assertLessThan(array_search('Address', $names, true), array_search('Country', $names, true));
    }

    public function testANewAddressStartsOnTheCountryOfTheShopsLocale(): void
    {
        $fields = $this->fields();

        $this->assertSame('NL', $fields->dataFieldByName('Country')->getValue());
        $this->assertSame('PostalCode', $this->names($fields)[3], 'and opens in that country\'s layout');
        $this->assertSame('', (string) $fields->dataFieldByName('Address')->getDescription());
    }

    public function testASavedCountryIsKept(): void
    {
        $this->assertNotSame('NL', $this->fields('BE')->dataFieldByName('Country')->getValue());
        $this->assertSame('Address', $this->names($this->fields('BE'))[3]);
    }

    public function testNoDefaultWhenTheShopDoesNotSellThere(): void
    {
        $this->sellTo(['BE', 'DE']);

        $this->assertEmpty($this->fields()->dataFieldByName('Country')->getValue());
    }

    public function testTheDefaultCountryCanBeSetOrTurnedOff(): void
    {
        Config::modify()->set(AddressFormatRegistry::class, 'default_country', 'be');
        $this->assertSame('BE', $this->fields()->dataFieldByName('Country')->getValue());

        Config::modify()->set(AddressFormatRegistry::class, 'default_country', '');
        $this->assertEmpty($this->fields()->dataFieldByName('Country')->getValue());
    }

    public function testALocaleWithoutARegionGivesNoDefault(): void
    {
        i18n::set_locale('nl');

        $this->assertEmpty($this->fields()->dataFieldByName('Country')->getValue());
    }

    public function testTheSwitcherIsToldHowTheFormMarksHints(): void
    {
        $this->assertStringContainsString(
            'data-addressformat-hint=".description, .form-text-description"',
            $this->switcherHtml()
        );

        Config::modify()->set(AddressFormatRegistry::class, 'description_selector', '.help-block');
        $this->assertStringContainsString('data-addressformat-hint=".help-block"', $this->switcherHtml());
    }

    private function switcherHtml(): string
    {
        $script = $this->fields()->fieldByName('AddressFormatScript');
        $this->assertNotNull($script);

        return (string) $script->getContent();
    }
}

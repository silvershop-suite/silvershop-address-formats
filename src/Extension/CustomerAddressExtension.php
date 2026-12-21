<?php

declare(strict_types=1);

namespace SilverShop\AddressFormats\Extension;

use SilverShop\AddressFormats\AddressFormat;
use SilverShop\AddressFormats\AddressFormatRegistry;
use SilverShop\AddressFormats\AddressFormatter;
use SilverShop\AddressFormats\AddressLabels;
use SilverShop\AddressFormats\StreetLine;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPageController;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextField;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\i18n\i18n;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Applied to {@link \SilverShop\Model\Address}. Makes the customer address form country-aware: relabels and hides
 * fields, drives the required fields from {@link AddressFormatRegistry} (fixing the State-always-required core
 * default), enforces the per-country postcode pattern, and normalises the postcode on save. When
 * `live_country_switching` is on (default) the form keeps every field and ships a small client script that
 * re-labels / shows-hides / re-requires fields as the customer changes Country.
 *
 * @property \SilverShop\Model\Address $owner
 */
class CustomerAddressExtension extends Extension
{
    /** Address fields this extension manages on the front-end form (HouseNumber is created by this extension). */
    private const MANAGED_FIELDS = ['Address', 'HouseNumber', 'AddressLine2', 'City', 'State', 'PostalCode'];

    /**
     * Optional separate house-number field, used by countries configured with `house_number: true` (e.g. NL, DE).
     * Nullable + off by default, so existing installs are unaffected until a country opts in.
     */
    private static array $db = [
        'HouseNumber' => 'Varchar(20)',
    ];

    /**
     * Relabel / hide address fields per the address's country. With live switching on, hidden fields are kept in the
     * DOM (marked, not removed) and the client switcher script is injected so the form adapts without a round-trip.
     */
    public function updateFormFields(FieldList $fields): void
    {
        // A new address starts on the shop's own country (default_country), so the form opens in that layout.
        $countryField = $fields->dataFieldByName('Country');
        $default = $this->defaultCountry();
        if ($countryField instanceof DropdownField && $default !== null && (string) $countryField->getValue() === ''
            && trim((string) $this->getOwner()->Country) === ''
        ) {
            $countryField->setValue($default);
        }

        $format = AddressFormatRegistry::singleton()->formatFor($this->formCountry());
        $live = (bool) AddressFormatRegistry::config()->get('live_country_switching');

        // Core doesn't provide a HouseNumber field; add it next to Address when any country could use it.
        if (!$fields->dataFieldByName('HouseNumber')
            && $fields->dataFieldByName('Address')
            && ($live || $format->hasHouseNumber())
        ) {
            $fields->insertAfter('Address', TextField::create(
                'HouseNumber',
                $format->labelFor('HouseNumber', AddressLabels::translate('HouseNumber'))
            ));
        }

        foreach (self::MANAGED_FIELDS as $name) {
            $field = $fields->dataFieldByName($name);
            if (!$field) {
                continue;
            }

            // HouseNumber is shown only where the country opts in (inverse of the explicit `hidden` list).
            $hidden = $name === 'HouseNumber' ? !$format->hasHouseNumber() : $format->isHidden($name);

            if (!$live && $hidden) {
                $fields->removeByName($name);
                continue;
            }

            // With live switching, keep the generic label on the input: the switcher restores it for a country that
            // doesn't relabel the field (else a switch from NL to BE would keep "Straat").
            if ($live) {
                $field->setAttribute('data-addressformat-label', (string) $field->Title());
            }
            $field->setTitle($format->labelFor($name, (string) $field->Title()));

            // Core's hint, e.g. "street / thoroughfare number, name, and type or P.O. Box" under Address, doesn't fit a
            // country with a separate house-number field. With live switching the text is kept on the input, so the
            // switcher can bring it back when the customer picks a country without one.
            $description = (string) $field->getDescription();
            if ($description !== '') {
                if ($live) {
                    $field->setAttribute('data-addressformat-description', $description);
                }
                if ($format->hidesDescription($name)) {
                    $field->setDescription('');
                }
            }

            if (!$live) {
                continue;
            }

            $field->setAttribute('data-addressformat-field', $name);
            if ($hidden) {
                $field->addExtraClass('addressformat-hidden');
            }
            if ($name === 'PostalCode' && ($pattern = $format->htmlPostcodePattern()) !== '') {
                $field->setAttribute('pattern', $pattern);
            }
        }

        // The country's field order (e.g. NL: postcode + house number first, the country after the address), so the
        // form reads right without script. With live switching every field is tagged, so the switcher can re-sort them
        // when the customer picks a country with another order.
        $this->orderFields($fields, $format->fieldOrder());
        if ($live) {
            foreach ($fields as $field) {
                $key = $this->orderKey($field);
                if ($key !== '') {
                    $field->setAttribute('data-addressformat-order', $key);
                }
            }
        }

        // NB: the row grouping (e.g. NL: postcode + house number, street + city) is NOT built here: the checkout
        // component's namespacing doesn't keep server-built CompositeField wrappers. So the rows are built client-side
        // by the switcher (from AddressFormatRegistry::rulesForJs()'s `groups`/`narrow`), keyed on the
        // `data-addressformat-field` attributes set above, which survive both the checkout component and switching.
        if ($live) {
            $fields->push($this->switcherField());
        }
    }

    /**
     * Sort the listed fields into the given order. They take the places the listed fields had, so a field the order
     * doesn't name (another module's, a literal) stays where it was. The same field instances are moved, not recreated.
     *
     * @param string[] $order field names
     */
    private function orderFields(FieldList $fields, array $order): void
    {
        if ($order === []) {
            return;
        }

        $items = $fields->toArray();
        $slots = [];
        $listed = [];
        foreach ($items as $i => $field) {
            $rank = array_search($this->orderKey($field), $order, true);
            if ($rank !== false) {
                $slots[] = $i;
                $listed[] = ['rank' => $rank, 'field' => $field];
            }
        }
        if (count($listed) < 2) {
            return;
        }

        usort($listed, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
        foreach ($slots as $k => $i) {
            $items[$i] = $listed[$k]['field'];
        }

        foreach ($fields->toArray() as $field) {
            $fields->remove($field);
        }
        foreach ($items as $field) {
            $fields->push($field);
        }
    }

    /**
     * The name a field goes by in `field_order` ('' for an unnamed field). A single-country shop's read-only country
     * field (`Country_readonly`) counts as `Country`.
     */
    private function orderKey(FormField $field): string
    {
        $name = (string) $field->getName();

        return $name === 'Country_readonly' ? 'Country' : $name;
    }

    /**
     * Give the Address CMS edit form a conventional field order: name, company, street + house number, address line 2,
     * postcode + city, state, country, phone. Core scaffolds the raw $db order (Country / State / City first, name
     * last) and the extension's HouseNumber lands at the very end, which reads oddly for an address form. The field
     * instances are moved (removed + re-added), not recreated, so any decoration (Fluent, etc.) is preserved. Applies
     * everywhere Address::getCMSFields() is used — member addresses and the order-admin clone-on-write edit.
     */
    public function updateCMSFields(FieldList $fields): void
    {
        $order = [
            'FirstName', 'Surname', 'Company',
            'Address', 'HouseNumber', 'AddressLine2',
            'PostalCode', 'City', 'State', 'Country',
            'Phone',
        ];

        $ordered = [];
        foreach ($order as $name) {
            $field = $fields->dataFieldByName($name);
            if ($field) {
                $ordered[] = $field;
                $fields->removeByName($name);
            }
        }

        foreach ($ordered as $field) {
            $fields->addFieldToTab('Root.Main', $field);
        }

        // Core scaffolds HouseNumber (added as $db by this extension) with the raw "House Number" label; give it a
        // translated admin-locale title like every other address field. (The front-end uses the country-specific
        // labelFor(); the CMS form is a single static form, so an admin-locale label is the right fit here.)
        $houseNumber = $fields->dataFieldByName('HouseNumber');
        if ($houseNumber) {
            $houseNumber->setTitle(_t(self::class . '.HouseNumber', 'House number'));
        }
    }

    /**
     * Replace the per-country address requirements: drop State where it isn't used, and ensure the country's required
     * address fields are present. Non-address requirements set elsewhere are left untouched.
     *
     * @param array<string, string> $fields combined (key == value) required-field map, by reference
     */
    public function updateRequiredFields(array &$fields): void
    {
        // During a checkout submit, follow the country the customer chose on the form, not the one saved on the address:
        // otherwise a country switch requires fields that are hidden for the new country (NL house number after
        // switching to BE), and the new country's own fields are only checked when the address is written.
        // A shop that sells to one country has no Country input (core shows it read-only and sets it on save), so
        // nothing is posted and the address may not have a country yet: use the shop's country, as the form does.
        $submitted = $this->submittedCheckoutCountry();
        $format = AddressFormatRegistry::singleton()->formatFor($submitted ?? $this->formCountry());

        if (!$format->isRequired('State') || $format->isHidden('State')) {
            unset($fields['State']);
        }
        foreach ($format->getRequired() as $name) {
            $fields[$name] = $name;
        }
        if (!$format->hasHouseNumber()) {
            unset($fields['HouseNumber']);
        }
    }

    /**
     * Compose the separate house number back into the address line for single-string rendering (toString/getTitle),
     * so stored/displayed addresses stay whole for countries that split it.
     *
     * @param array<int, string|int|null> $fields the flat address values core joins into a string, by reference
     */
    public function updateToString(array &$fields): void
    {
        $owner = $this->getOwner();
        $houseNumber = trim((string) $owner->HouseNumber);
        $street = (string) $owner->Address;
        if ($houseNumber === '' || $street === '' || !$this->formatFor()->hasHouseNumber()) {
            return;
        }

        foreach ($fields as $i => $value) {
            if ((string) $value === $street) {
                $fields[$i] = trim($street . ' ' . $houseNumber);
                break;
            }
        }
    }

    /**
     * Enforce the per-country postcode pattern on the model (mirrors the client-side `pattern`). Presence is handled
     * by the required-fields rules, so an empty postcode is left to those.
     */
    public function updateValidate(ValidationResult $result): void
    {
        $postcode = (string) $this->getOwner()->PostalCode;
        if (trim($postcode) === '' || $this->formatFor()->postcodeValid($postcode)) {
            return;
        }

        $result->addFieldError(
            'PostalCode',
            _t(self::class . '.InvalidPostcode', 'Please enter a valid postcode for the selected country.')
        );
    }

    /**
     * On save: only the number in the house-number field, and the postcode in the country's canonical form
     * (e.g. NL "1234ab" → "1234 AB").
     */
    public function onBeforeWrite(): void
    {
        $this->tidyHouseNumber();

        $owner = $this->getOwner();
        $postcode = (string) $owner->PostalCode;
        if (trim($postcode) === '') {
            return;
        }

        $normalised = $this->formatFor()->normalisePostcode($postcode);
        if ($normalised !== $postcode) {
            $owner->PostalCode = $normalised;
        }
    }

    /**
     * A browser that doesn't know a separate house number (Safari) fills in the whole first address line there
     * ("Dorpsstraat 12a"), and the address would then say "Dorpsstraat Dorpsstraat 12a". The script on the form corrects
     * it at once; this is for a form sent without script.
     */
    private function tidyHouseNumber(): void
    {
        $owner = $this->getOwner();
        $line = (string) $owner->HouseNumber;
        if (trim($line) === '' || !$this->formatFor()->hasHouseNumber()) {
            return;
        }

        $parts = StreetLine::split($line, (string) $owner->Address);
        if ($parts !== null) {
            [$owner->Address, $owner->HouseNumber] = $parts;
        }
    }

    /**
     * The address body in this country's layout (e.g. NL "Straat 1" / "1234 AB Plaats"), one item per line with a
     * `Line` value. Used by this module's `SilverShop/Model/Address.ss`, which replaces core's field-by-field template
     * (core shows no house number and puts city and postcode on separate lines).
     */
    public function FormattedAddressLines(): ArrayList
    {
        $lines = ArrayList::create();
        foreach (AddressFormatter::create()->linesFor($this->getOwner()) as $line) {
            $lines->push(ArrayData::create(['Line' => $line]));
        }

        return $lines;
    }

    /**
     * The country posted for this address by the checkout form being submitted, or null (not a checkout POST, no country
     * posted, or delivery and billing posted different countries and this address can't be told apart).
     *
     * Single-page checkout posts namespaced fields (`…ShippingAddress_Country`, `…BillingAddress_Country`), the stepped
     * checkout's address steps post `Country`.
     */
    private function submittedCheckoutCountry(): ?string
    {
        $controller = Controller::curr();
        if (!$controller instanceof CheckoutPageController) {
            return null;
        }
        $request = $controller->getRequest();
        if (!$request->isPOST()) {
            return null;
        }

        $countries = [];
        foreach ((array) $request->postVars() as $name => $value) {
            if (!is_string($name) || !is_string($value) || trim($value) === '') {
                continue;
            }
            if ($name === 'Country' || str_ends_with($name, 'Address_Country')) {
                $countries[$name] = strtoupper(trim($value));
            }
        }
        if ($countries === []) {
            return null;
        }
        if (count(array_unique($countries)) === 1) {
            return (string) reset($countries);
        }

        $type = $this->addressTypeInCart();
        if ($type !== null) {
            foreach ($countries as $name => $code) {
                if (str_ends_with($name, $type . 'Address_Country')) {
                    return $code;
                }
            }
        }

        return null;
    }

    /**
     * 'Shipping' or 'Billing' when this (saved) address is only one of the two on the current cart, else null.
     */
    private function addressTypeInCart(): ?string
    {
        $id = (int) $this->getOwner()->ID;
        $order = ShoppingCart::curr();
        if ($id <= 0 || !$order instanceof Order) {
            return null;
        }
        $shipping = (int) $order->getField('ShippingAddressID') === $id;
        $billing = (int) $order->getField('BillingAddressID') === $id;
        if ($shipping === $billing) {
            return null;
        }

        return $shipping ? 'Shipping' : 'Billing';
    }

    /**
     * The format of the address's own country, or of the shop's single country while the address has none yet.
     */
    private function formatFor(): AddressFormat
    {
        $country = trim((string) $this->getOwner()->Country);

        return AddressFormatRegistry::singleton()->formatFor($country !== '' ? $country : (string) $this->singleCountry());
    }

    /**
     * The country the front-end form is for: the shop's single country when it sells to one (core then has no Country
     * input and sets that country on save), otherwise the address's own country.
     */
    private function formCountry(): string
    {
        $country = trim((string) $this->getOwner()->Country);

        return $this->singleCountry() ?? ($country !== '' ? $country : (string) $this->defaultCountry());
    }

    /**
     * The country a new address starts on (`default_country`): the current locale's region or a configured code, and
     * only when the shop sells to it. Null when not configured, or when the locale has no region the shop sells to.
     */
    private function defaultCountry(): ?string
    {
        $setting = trim((string) AddressFormatRegistry::config()->get('default_country'));
        if ($setting === '') {
            return null;
        }

        $code = $setting;
        if (strtolower($setting) === 'locale') {
            $parts = explode('_', str_replace('-', '_', (string) i18n::get_locale()));
            $code = $parts[1] ?? '';
        }
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }

        $countries = SiteConfig::current_site_config()->getCountriesList();

        return array_key_exists($code, $countries) ? $code : null;
    }

    private function singleCountry(): ?string
    {
        $country = SiteConfig::current_site_config()->getSingleCountry();

        return is_string($country) && $country !== '' ? strtoupper($country) : null;
    }

    /**
     * The injected rules JSON + client switcher (style + script). Overridable by a project/theme template at
     * `SilverShop/AddressFormats/Includes/AddressFormatScript.ss`.
     */
    private function switcherField(): LiteralField
    {
        $json = json_encode(
            AddressFormatRegistry::singleton()->rulesForJs(),
            JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        // FixedCountry is used by the script only when the form has no Country input (a single-country shop).
        $html = (string) ArrayData::create([
            'RulesJson' => $json,
            'FixedCountry' => $this->formCountry(),
            'DescriptionSelector' => (string) AddressFormatRegistry::config()->get('description_selector'),
            'LayoutCss' => (bool) AddressFormatRegistry::config()->get('layout_css'),
        ])->renderWith('SilverShop/AddressFormats/Includes/AddressFormatScript');

        return LiteralField::create('AddressFormatScript', $html);
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\AddressFormats;

use SilverShop\AddressFormats\Provider\AddressingRuleProvider;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Resolves per-country address rules from the `formats` config. Every country's entry is merged over the `default`
 * entry, so a country only needs to declare what differs. Configure additional countries in YAML under
 * {@link self}::formats.
 */
class AddressFormatRegistry
{
    use Configurable;
    use Injectable;

    /**
     * Per-country rules keyed by ISO 3166-1 alpha-2, plus a `default` fallback. Each entry may set: required (string[]),
     * hidden (string[]), labels (map), postcode_regex (string), postcode_transform (string), format (string[] lines).
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $formats = [];

    /**
     * When true, the front-end address form keeps every field in the DOM (hidden ones marked, not removed) and ships
     * the client script that re-labels / shows-hides / re-requires fields live as the customer changes Country. When
     * false, hidden fields are removed server-side (the pre-1.1 behaviour) and there is no client switching.
     */
    private static bool $live_country_switching = true;

    /**
     * Ship a minimal default layout for the switcher's row groups (e.g. postcode + city side by side). It has zero
     * specificity (`:where()`), so any theme rule wins; set false to style `.addressformat-field-group` entirely yourself.
     */
    private static bool $layout_css = true;

    /**
     * The country a new address starts on, so the form opens in the shop's own layout instead of an empty country:
     * `locale` (default) takes the region of the current locale (nl_NL → NL), or give an ISO code (`NL`); '' leaves the
     * country empty. Used only when that country is one the shop sells to and the address has no country yet.
     */
    private static string $default_country = 'locale';

    /**
     * How the client switcher finds a field's hint inside its holder. Silverstripe's own form templates render
     * `.description`; Bootstrap form templates (e.g. biffbangpow/silverstripe-bootstrap-5-forms) render
     * `.form-text-description`. Add your theme's hint class if it uses another one.
     */
    private static string $description_selector = '.description, .form-text-description';

    /**
     * Where per-country rules come from: `config` (the YAML `formats` only, default) or `addressing` (the global
     * libaddressinput dataset via commerceguys/addressing, with YAML `formats` layered on top as overrides).
     */
    private static string $rule_provider = 'config';

    public function formatFor(?string $country): AddressFormat
    {
        $formats = (array) static::config()->get('formats');
        $default = (array) ($formats['default'] ?? []);

        $code = strtoupper(trim((string) $country));
        $specific = ($code !== '' && isset($formats[$code])) ? (array) $formats[$code] : [];

        $base = [];
        if (static::config()->get('rule_provider') === 'addressing' && AddressingRuleProvider::available()) {
            $base = AddressingRuleProvider::singleton()->rulesFor($code) ?? [];
        }

        // Precedence: YAML `default` < libaddressinput < YAML per-country override.
        $merged = array_merge($default, $base, $specific);

        return new AddressFormat(
            $code,
            array_values((array) ($merged['required'] ?? [])),
            array_values((array) ($merged['hidden'] ?? [])),
            (array) ($merged['labels'] ?? []),
            (string) ($merged['postcode_regex'] ?? ''),
            array_values((array) ($merged['format'] ?? [])),
            (string) ($merged['postcode_transform'] ?? ''),
            (bool) ($merged['house_number'] ?? false),
            array_values((array) ($merged['field_groups'] ?? [])),
            array_values((array) ($merged['narrow_fields'] ?? [])),
            array_values((array) ($merged['field_order'] ?? [])),
            array_values((array) ($merged['hidden_descriptions'] ?? [])),
        );
    }

    /**
     * Per-country rules for the client switcher, keyed by uppercase ISO code plus `default`. Each entry is
     * `{labels, hidden, required, postcodePattern, order, groups, narrow, noDescription}` — everything the JS needs to
     * re-render the address form without a round-trip: relabel/hide/require fields, put them in the country's order,
     * and lay out the configured row groups (narrow members flagged). Field labels are the address fields the form manages (Address/AddressLine2/City/State/PostalCode).
     *
     * @return array<string, array<string, mixed>>
     */
    public function rulesForJs(): array
    {
        $fields = ['Address', 'HouseNumber', 'AddressLine2', 'City', 'State', 'PostalCode'];
        $codes = array_merge(['default'], $this->configuredCountries());

        $rules = [];
        foreach ($codes as $code) {
            $format = $this->formatFor($code === 'default' ? '' : $code);
            $labels = [];
            foreach ($fields as $field) {
                $label = $format->labelFor($field, '');
                if ($label !== '') {
                    $labels[$field] = $label;
                }
            }
            // HouseNumber is hidden unless the country uses it (inverse of the explicit `hidden` list).
            $hidden = array_values($format->getHidden());
            if (!$format->hasHouseNumber()) {
                $hidden[] = 'HouseNumber';
            }
            $rules[$code] = [
                'labels' => $labels,
                'hidden' => $hidden,
                'required' => array_values($format->getRequired()),
                'postcodePattern' => $format->htmlPostcodePattern(),
                // Field order for this country (the server renders the first country's order; this re-sorts on switch).
                'order' => array_values($format->fieldOrder()),
                // Row layout is applied client-side (the checkout component flattens server-built composites):
                // which managed fields pair onto one row, and which of them render narrow.
                'groups' => array_values($format->fieldGroups()),
                'narrow' => array_values($format->narrowFields()),
                // Fields whose hint is hidden for this country (the street hint where the house number is separate, and
                // any listed in `hidden_descriptions`).
                'noDescription' => array_values(array_filter($fields, [$format, 'hidesDescription'])),
            ];
        }

        return $rules;
    }

    /**
     * ISO codes with an explicit entry (excludes `default`).
     *
     * @return string[]
     */
    public function configuredCountries(): array
    {
        $formats = (array) static::config()->get('formats');
        unset($formats['default']);

        return array_keys($formats);
    }
}

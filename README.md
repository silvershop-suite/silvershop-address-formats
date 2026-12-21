# SilverShop Address Formats

Per-country address field rules for [SilverShop](https://github.com/silvershop/silvershop-core) — labels,
required/hidden fields, postcode patterns and a reusable address formatter — plus a fix for the hardcoded
**`State`-required checkout blocker**.

Out of the box silvershop's customer `Address` requires `State` for *every* country, so NL / BE / DE / GB
customers can't complete checkout. This module makes address rules **per-country and config-driven**, with a
safe `default` that keeps existing behaviour where no country rule applies.

## What it adds

- **`AddressFormatRegistry`** + **`AddressFormat`** — per-ISO-country rules merged over a `default` entry, so a
  country only declares what differs: field `labels` (Postcode / ZIP code / Eircode, State → Province / Prefecture,
  translated into the shop's language),
  `required`, `hidden` (e.g. no State for NL), `postcode_regex`, and a display `format`.
- **`CustomerAddressExtension`** on `SilverShop\Model\Address` — relabels/hides fields per country
  (`updateFormFields`) and sets the per-country required fields (`updateRequiredFields`), **fixing the
  State-required checkout blocker**. While a checkout form is being submitted, the required fields follow the
  country chosen on the form (single-page `…ShippingAddress_Country` / `…BillingAddress_Country`, stepped `Country`),
  not the one saved on the address, so switching country never requires a field that is hidden for the new one.
- **`AddressFormatter`** — renders address-like data to a one-line or multi-line address for a country. Reused
  by [store-profile](https://github.com/silvershop-suite/silvershop-store-profile), shipping labels and invoicing.
- **Addresses shown in the country's layout** — this module's `SilverShop/Model/Address.ss` replaces core's
  field-by-field address template, so the order confirmation page, order emails and account pages show e.g.
  "Teststraat 1" / "2611 AA Delft" for NL (with the house number) instead of street, city and postcode on separate
  lines. Template data: `$FormattedAddressLines` (one `$Line` per line). The module ranks itself above other modules
  (`_config/modules.yml`) so this template wins over core's; a project or theme can still override it.
- **Live country switching** (default on) — the front-end form re-labels, shows/hides and re-requires fields *as the
  customer changes Country*, with a no-JS baseline. Overridable template + JS (see below).
- **Field order per country** — e.g. NL starts with postcode + house number (which find the street and town with
  [address-lookup](https://github.com/silvershop-suite/silvershop-address-lookup)); every country puts the Country
  field after the address. See [Field order](#field-order).
- **The shop's own country first** — a new address starts on the country of the shop's locale (`nl_NL` → Nederland),
  so the form opens in that country's layout. See [Default country](#default-country).
- **Postcode validation + normalisation** — the per-country `postcode_regex` is enforced on the model *and* exposed as
  an HTML5 `pattern`, and postcodes are normalised on save (e.g. NL `1234ab` → `1234 AB`, GB/CA upper-cased).
- **House-number split** (opt-in per country, e.g. NL/DE) — a separate `HouseNumber` field on the customer address,
  composed back into the address string for display. Off by default; nullable column.
- **Global coverage (optional)** — install `commerceguys/addressing` and set `rule_provider: addressing` to source
  rules for *every* country from the Google **libaddressinput** dataset; your YAML entries still override it.
- Ships rules for **~23 countries** (NL, BE, DE, FR, GB, US, NZ, AU, AT, CH, CZ, DK, ES, FI, IE, IT, LU, NO, PL, PT,
  SE, CA, JP) + a `default`; add or override any country in YAML.

## Live country switching

With `live_country_switching` on (default), the address form keeps every field in the DOM and ships a small script
that adapts it client-side on Country change: it toggles a `addressformat-hidden` class on the holder, swaps labels,
updates `required`/`aria-required`, and sets the postcode `pattern`. It reads a per-country rules JSON and dispatches
an `addressformat:changed` event. Everything is overridable:

- Override the template `SilverShop/AddressFormats/Includes/AddressFormatScript.ss` in your theme/project.
- Fields are tagged `data-addressformat-field="Address|AddressLine2|City|State|PostalCode"` — style/script against that.
- **Row layout:** fields that share a row (e.g. NL street + house number, postcode + city) are wrapped in
  `.addressformat-field-group`, with `.addressformat-narrow` on the short ones. A minimal default layout (flex row,
  inputs filling their column) ships with zero specificity, so any theme rule wins. Turn it off with
  `layout_css: false` to style the rows entirely yourself.
- **Hints:** core's street hint ("street / thoroughfare number, name, and type or P.O. Box") is hidden for countries
  with a separate house-number field, and comes back when the customer picks a country without one. A country can hide
  more with `hidden_descriptions` (NL hides the City hint). The switcher finds a hint with `description_selector`
  (default `.description, .form-text-description`: Silverstripe's own form templates and Bootstrap form templates such
  as biffbangpow/silverstripe-bootstrap-5-forms); add your theme's hint class if it uses another one. A hint it has to
  bring back gets the same markup as the form's other hints.
- Labels are swapped without touching child elements (a theme's required marker inside the label stays), and a field
  gets its generic label back when the new country doesn't relabel it.
- Turn it off (revert to server-side field removal, no client switching):

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  live_country_switching: false
  # layout_css: false   # keep live switching but drop the default row layout
```

## Installation

```bash
composer require silvershop-suite/address-formats
```

Then run `dev/build`.

## Adding or overriding a country

Rules live under `AddressFormatRegistry.formats`, keyed by ISO-3166-1 alpha-2 code. Each entry is merged over
`default`, so you only set what changes:

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  formats:
    IE:
      required: ['Address', 'City']
      hidden: ['State']
      labels:
        PostalCode: 'Eircode'
      postcode_regex: ''
```

### Labels

A country chooses **which term** a field gets; the **shop's language** decides how it reads. So `labels` take a
label concept from `AddressLabels`, translated in en, nl, de, fr, it and es: an English shop shows "Street" /
"House no." / "Postcode" for a Dutch address, a Dutch shop shows "Straat" / "Huisnr." / "Postcode", and a German shop
"Straße" / "Hausnr." / "PLZ".

Concepts: `Street`, `HouseNumber`, `Postcode`, `PostalCode`, `ZipCode`, `Eircode`, `PinCode`, `City`, `TownCity`,
`PostTown`, `Suburb`, `SuburbTown`, `CityWard`, `Townland`, `VillageTownship`, `State`, `StateTerritory`, `Province`,
`Prefecture`, `County`, `Department`, `District`, `DoSi`, `Emirate`, `Island`, `Oblast`, `Parish`, `Area`. Translate
or reword one with the usual lang YAML (`SilverShop\AddressFormats\AddressLabels.Province: '…'`). Any other value is
shown exactly as written, for a project-specific label.

## Global coverage (libaddressinput)

The bundled YAML covers ~23 countries. For **every** country, install
[`commerceguys/addressing`](https://github.com/commerceguys/addressing) (the Google libaddressinput dataset) and
switch the provider:

```bash
composer require commerceguys/addressing
```

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  rule_provider: addressing
```

Required/hidden fields, field labels, postcode pattern and line order then come from the dataset for any country,
with your `formats` YAML layered on top as per-country overrides (so NL/DE keep their house-number split, custom
labels, etc.). Without the library, or with `rule_provider: config` (the default), only the bundled YAML is used.

## Field order

`field_order` lists the address form's fields in order. The `default` puts the Country after the address (name,
company, street, house number, address line 2, city, state, postcode, country, phone); NL starts with postcode and
house number, then street and town:

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  formats:
    NL:
      field_order: ['FirstName', 'Surname', 'Company', 'PostalCode', 'HouseNumber', 'Address', 'City', 'AddressLine2', 'State', 'Country', 'Phone']
      field_groups:                     # fields that share a row
        - ['PostalCode', 'HouseNumber']
        - ['Address', 'City']
```

Fields the list doesn't name (another module's) keep their place. The server renders the order, so it holds without
script; the switcher re-sorts the fields when the customer picks a country with another order. An empty list keeps
the form's own order. `Country` also stands for a single-country shop's read-only country.

## Default country

A new address starts on the shop's own country, so the form opens in that country's layout instead of an empty
Country field. `default_country: locale` (default) takes the region of the current locale (`nl_NL` → NL, `de_AT` →
AT); give an ISO code to choose one, or '' to start empty. It applies only when the shop sells to that country and
the address has no country yet; a saved address keeps its own.

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  default_country: 'BE'
```

## House-number split

Countries configured with `house_number: true` (ships for **NL** and **DE**) get a separate `HouseNumber` input
beside the street, and the number is composed back into the single-line address (via `updateToString`) so stored and
displayed addresses stay whole. It adds a nullable `HouseNumber` column to the customer `Address` — **run `dev/build`**
after enabling. Off for every other country; existing data is untouched (the street stays in `Address`). Enable it for
another country in YAML:

```yaml
SilverShop\AddressFormats\AddressFormatRegistry:
  formats:
    AT:
      house_number: true
      required: ['Address', 'HouseNumber', 'PostalCode', 'City']
      labels: {Address: 'Street', HouseNumber: 'HouseNumber'}
      format: ['{Address} {HouseNumber}', '{PostalCode} {City}', '{Country}']
```

Some browsers (Safari) don't know a separate house number and fill in the whole line there, "Dorpsstraat 12a". The form
then keeps "12a" and puts the street in its own field if that is still empty; without JavaScript this happens on save. It
only does so when it's certain where the street ends: "12 bis" and "t/o 12" stay as typed.

## Postcode rules

Each country may set a `postcode_regex` (enforced on the model + surfaced as an HTML5 `pattern`) and an optional
`postcode_transform` applied on save — `upper`, `nl` (`1234ab` → `1234 AB`) or `ca` (`m5h2n2` → `M5H 2N2`). An empty
regex skips validation; presence is governed by `required`.

## Status

v1.3 — per-country labels / required / hidden / formatter + the checkout blocker fix, live country switching,
postcode validation + normalisation (~23 bundled countries), opt-in house-number split (NL/DE), and an **optional
libaddressinput provider** for global coverage. **i18n:** the per-country field *labels* are
configuration data (not translatable); the only UI string is the postcode validation message, shipped in en + nl +
de + fr + es + it. Planned: `HouseNumber` split (NL/DE) and a pluggable libaddressinput provider for full global
coverage — see [`PLAN-address-formats-v1.1.md`](https://github.com/silvershop-suite/silvershop-store-profile) in the consuming
project for the roadmap.

## Licence

BSD-3-Clause.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.

<style>
.addressformat-hidden,
.field.addressformat-hidden { display: none !important; }
<% if $LayoutCss %>:where(.addressformat-field-group) { display: flex; flex-wrap: wrap; gap: 0 1em; align-items: flex-start; }
:where(.addressformat-field-group) > * { flex: 1 1 12em; min-width: 0; }
:where(.addressformat-field-group) > :where(.addressformat-narrow) { flex: 0 1 8em; }
:where(.addressformat-field-group) :where(input, select, textarea) { width: 100%; box-sizing: border-box; }
<% end_if %></style>
<script type="application/json" class="addressformat-rules" data-addressformat-country="$FixedCountry.ATT" data-addressformat-hint="$DescriptionSelector.ATT">$RulesJson.RAW</script>
<script>
// No backslashes in this script: the template engine removes them (a regular expression then says something else).
(function () {
    if (window.__addressFormatInit) { return; }
    window.__addressFormatInit = true;

    function holder(el) { return el.closest('.field') || el.parentElement; }

    // Add or remove one id in the input's aria-describedby (screen readers read the referenced hint with the field).
    function setDescribedBy(input, id, on) {
        var ids = (input.getAttribute('aria-describedby') || '').split(/[ ]+/).filter(function (t) { return t && t !== id; });
        if (on) { ids.push(id); }
        if (ids.length) { input.setAttribute('aria-describedby', ids.join(' ')); } else { input.removeAttribute('aria-describedby'); }
    }

    // Replace a label's text but keep its child elements (e.g. a theme's required "*" marker inside the label).
    function setLabelText(lbl, text) {
        for (var n = lbl.firstChild; n; n = n.nextSibling) {
            if (n.nodeType === 3 && n.nodeValue.trim() !== '') { n.nodeValue = text; return; }
        }
        lbl.insertBefore(document.createTextNode(text), lbl.firstChild);
    }

    // The country <select> within a scope. On the single-page checkout the address fields are
    // component-namespaced (e.g. "…ShippingAddress_Country"), so match a plain "Country" OR any
    // "<ns>_Country"; on the account address book the names are plain.
    function countryIn(scope) {
        return scope.querySelector('[name="Country"], [name$="_Country"]');
    }

    // The element whose direct children are the field holders (the responsive address grid on the checkout).
    function layoutContainer(scope) {
        if (scope.classList && scope.classList.contains('silvershop-address-fields')) { return scope; }
        return scope.querySelector('.silvershop-address-fields') || scope;
    }

    function fieldHolderIn(container, name) {
        var input = container.querySelector('[data-addressformat-field="' + name + '"]');
        if (!input) { return null; }
        var box = holder(input);
        return (box && box.parentNode === container) ? box : null;
    }

    // Sort the container's children that rankOf() ranks (>= 0) into rank order, in the places those children had:
    // anything unranked (another module's element, a script) stays exactly where it is.
    function sortInPlace(container, rankOf) {
        var items = [];
        Array.prototype.forEach.call(container.children, function (el) {
            var rank = rankOf(el);
            if (rank >= 0) { items.push({ el: el, rank: rank }); }
        });
        if (items.length < 2) { return; }
        var marks = items.map(function (item) {
            var mark = document.createComment('');
            container.insertBefore(mark, item.el);
            return mark;
        });
        items.slice().sort(function (a, b) { return a.rank - b.rank; }).forEach(function (item, i) {
            container.insertBefore(item.el, marks[i]);
        });
        marks.forEach(function (mark) { container.removeChild(mark); });
    }

    // The field name a holder goes by in the country's field order ('' when it has none).
    function orderKey(el) {
        var tagged = el.hasAttribute('data-addressformat-order') ? el : el.querySelector('[data-addressformat-order]');
        return tagged ? tagged.getAttribute('data-addressformat-order') : '';
    }

    // Put the fields in the country's order (e.g. NL: postcode + house number first, the country after the address),
    // then pair configured fields onto shared rows (e.g. NL: postcode + house number, street + city). The checkout
    // component flattens any server-built composites, so the rows are built here from the rules JSON, keyed on the
    // surviving data-addressformat-field attributes. Idempotent + reversible: the original order is snapshotted once
    // and restored before each (re)ordering, so switching country cleanly undoes the previous one.
    function applyLayout(container, order, groups, narrow) {
        if (!container) { return; }
        narrow = narrow || [];

        if (!container.__afOrder) {
            container.__afOrder = Array.prototype.slice.call(container.children);
        }

        // Unwrap any existing row groups in place (children back out where the row was, drop the wrapper).
        container.querySelectorAll('.addressformat-field-group').forEach(function (row) {
            while (row.firstChild) { row.parentNode.insertBefore(row.firstChild, row); }
            row.parentNode.removeChild(row);
        });
        // Restore the original order, then apply this country's order, then clear narrow flags.
        sortInPlace(container, function (el) { return container.__afOrder.indexOf(el); });
        if (order && order.length) {
            sortInPlace(container, function (el) { var key = orderKey(el); return key ? order.indexOf(key) : -1; });
        }
        container.querySelectorAll('.addressformat-narrow').forEach(function (el) {
            el.classList.remove('addressformat-narrow');
        });

        // Build each configured group (needs at least two present fields).
        (groups || []).forEach(function (group) {
            var members = [];
            (group || []).forEach(function (name) {
                var box = fieldHolderIn(container, name);
                if (box) { members.push({ name: name, el: box }); }
            });
            if (members.length < 2) { return; }

            var row = document.createElement('div');
            row.className = 'addressformat-field-group';
            container.insertBefore(row, members[0].el);
            members.forEach(function (item) {
                if (narrow.indexOf(item.name) !== -1) { item.el.classList.add('addressformat-narrow'); }
                row.appendChild(item.el);
            });
        });
    }

    function apply(scope, rules) {
        var countryField = countryIn(scope);
        // No Country input (a shop that sells to one country): use the country the server passed.
        var code = countryField ? String(countryField.value || '').toUpperCase() : (scope.__afCountry || '');
        var rule = rules[code] || rules['default'] || { hidden: [], required: [], labels: {}, postcodePattern: '', order: [], groups: [], narrow: [] };
        var hidden = rule.hidden || [];
        var required = rule.required || [];
        var labels = rule.labels || {};
        var noDescription = rule.noDescription || [];
        var hintSelector = scope.__afHint || '.description';

        scope.querySelectorAll('[data-addressformat-field]').forEach(function (input) {
            var name = input.getAttribute('data-addressformat-field');
            var box = holder(input);
            var isHidden = hidden.indexOf(name) !== -1;

            // SilverStripe renders the extra class on BOTH the input (which carries
            // data-addressformat-field) and its .field holder, and the CSS hides either — so toggle both.
            input.classList.toggle('addressformat-hidden', isHidden);
            if (box && box !== input) { box.classList.toggle('addressformat-hidden', isHidden); }

            // This country's label, or the generic one the server kept on the input.
            var label = labels[name] || input.getAttribute('data-addressformat-label');
            if (label && box) {
                var lbl = box.querySelector('label');
                if (lbl) { setLabelText(lbl, label); }
            }

            // The field's hint: hidden for this country (street hint where the house number is separate), else shown.
            // The server leaves it out when the first country hides it, so re-create it on demand, in the same markup
            // as the form's other hints (a Bootstrap form's div.form-text-description), else the framework's.
            var hint = input.getAttribute('data-addressformat-description');
            if (hint !== null && box) {
                var desc = hintSelector ? box.querySelector(hintSelector) : null;
                var showHint = noDescription.indexOf(name) === -1;
                if (showHint && !desc) {
                    var model = hintSelector ? scope.querySelector(hintSelector) : null;
                    desc = document.createElement(model ? model.tagName.toLowerCase() : 'span');
                    desc.className = model ? model.className.split(' ').filter(function (c) { return c !== 'addressformat-hidden'; }).join(' ') : 'description';
                    desc.textContent = hint;
                    box.appendChild(desc);
                }
                if (desc) {
                    if (!desc.id && input.id) { desc.id = input.id + '_description'; }
                    desc.classList.toggle('addressformat-hidden', !showHint);
                    // A hidden hint must not be read either (aria-describedby also reads display:none content).
                    if (desc.id) { setDescribedBy(input, desc.id, showHint); }
                }
            }

            // Net rule: a field is `required` iff it is actually visible. A field can be hidden two ways — this
            // country hides it (addressformat-hidden, set just above), or an outer layer collapsed its whole
            // block (the storefront "billing same as delivery" toggle sets display:none on .checkout-section--
            // billing). offsetParent is null whenever the field or any ancestor is display:none, so it catches
            // both. Never mark a hidden, un-focusable control `required`: the browser then refuses to submit the
            // form ("an invalid form control ... is not focusable"). On a VISIBLE required field we DO set native
            // HTML5 required — native constraint validation, aria-required for assistive tech, and the red
            // asterisk (Bug F, via the .required class). SilverStripe still enforces required server-side, so a
            // field hidden/cleared here can never let bad data through.
            var req = !isHidden && required.indexOf(name) !== -1;
            var visible = !!(box && box.offsetParent !== null);
            var effectiveReq = req && visible;
            input.required = effectiveReq;
            if (effectiveReq) { input.setAttribute('aria-required', 'true'); } else { input.removeAttribute('aria-required'); }
            if (box) { box.classList.toggle('required', effectiveReq); }

            if (name === 'PostalCode') {
                if (rule.postcodePattern) { input.setAttribute('pattern', rule.postcodePattern); }
                else { input.removeAttribute('pattern'); }
            }
        });

        applyLayout(layoutContainer(scope), rule.order, rule.groups, rule.narrow);

        scope.dispatchEvent(new CustomEvent('addressformat:changed', { detail: { country: code }, bubbles: true }));
    }

    // "Dorpsstraat 12a" as { street, number }, or null when it isn't certain: only right after the street already given,
    // or with no street yet, one word that starts with a digit after a street of at least four characters (so "t/o 12"
    // and "bij 12" stay). The same as StreetLine::split() in PHP.
    function splitStreetLine(line, street) {
        line = line.trim();
        street = street.trim();
        if (street && line.toLowerCase().indexOf(street.toLowerCase()) === 0) {
            var rest = /^[ ,]+([0-9].*)$/.exec(line.slice(street.length));
            if (rest) { return { street: street, number: rest[1] }; }
        }
        if (street && street !== line) { return null; }
        var parts = /^([^0-9 ][^ ]*(?: +[^0-9 ][^ ]*)*) +([0-9][^ ]*(?: +[^0-9 ][^ ]{0,4})?)$/.exec(line);
        var name = parts ? parts[1].replace(/,$/, '') : '';
        return name.length > 3 ? { street: name, number: parts[2] } : null;
    }

    // A browser that doesn't know a separate house number (Safari) fills in the whole first address line there: keep the
    // number, and put the street in its own field when that is still empty.
    function tidyHouseNumber(scope) {
        var number = scope.querySelector('[data-addressformat-field="HouseNumber"]');
        var street = scope.querySelector('[data-addressformat-field="Address"]');
        if (!number || !street || number.classList.contains('addressformat-hidden')) { return; }
        var parts = splitStreetLine(number.value, street.value);
        if (!parts) { return; }
        var fields = [[street, parts.street], [number, parts.number]].filter(function (pair) { return pair[0].value !== pair[1]; });
        fields.forEach(function (pair) { pair[0].value = pair[1]; });
        // Only "change": "input" would say the customer typed it, and an address lookup then no longer corrects it.
        fields.forEach(function (pair) { pair[0].dispatchEvent(new Event('change', { bubbles: true })); });
    }

    function wire() {
        document.querySelectorAll('script.addressformat-rules').forEach(function (s) {
            // Scope to the address block: the checkout wraps each address in .silvershop-address-fields
            // (shipping AND billing, each with its own namespaced Country), so wire per block; fall back
            // to the whole form for the account address book (a single, plain-named address).
            var scope = s.closest('.silvershop-address-fields') || s.closest('form');
            if (!scope || scope.__afWired) { return; }
            scope.__afWired = true;

            var rules;
            try { rules = JSON.parse(s.textContent); } catch (e) { return; }
            scope.__afCountry = String(s.getAttribute('data-addressformat-country') || '').toUpperCase();
            scope.__afHint = s.getAttribute('data-addressformat-hint') || '';

            var countryField = countryIn(scope);
            if (countryField) {
                countryField.addEventListener('change', function () { apply(scope, rules); });
            }
            // Also when the street comes in later (an address lookup): then it's certain where the street ends.
            ['HouseNumber', 'Address'].forEach(function (name) {
                var input = scope.querySelector('[data-addressformat-field="' + name + '"]');
                if (input) { input.addEventListener('change', function () { tidyHouseNumber(scope); }); }
            });
            // Re-apply when an outer layer changes this block's visibility (e.g. the storefront
            // "billing same as delivery" toggle collapses/expands .checkout-section--billing). The
            // switcher only re-runs on country change otherwise, so without this the asterisk +
            // native `required` would not follow the block being shown/hidden. Keeps the net rule
            // (required iff visible) true whichever module shows or hides the field.
            document.addEventListener('addressformat:refresh', function () { apply(scope, rules); });
            apply(scope, rules);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }
})();
</script>

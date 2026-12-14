<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Extension;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\ShippingMyParcel\Checkout\MyParcelDeliveryOptions;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\i18n\i18n;
use SilverStripe\View\Requirements;

/**
 * Injects the MyParcel delivery-options widget into the single-page and the stepped checkout, with no theme edits —
 * the same Requirements/`updateOrderForm` pattern silvershop-suite/conversion-tracking and the storefront use.
 *
 * Applied to {@link \SilverShop\Page\CheckoutPageController}. It loads the official `@myparcel/delivery-options` v6
 * widget (pinned CDN) and a small inline glue script that: builds the widget configuration from the order's shipping
 * address, (re)dispatches `myparcel_update_delivery_options` as the address fields change, and copies the
 * `myparcel_updated_delivery_options` payload into the hidden field the {@see MyParcelDeliveryOptions} checkout
 * component persists.
 *
 * - Single-page checkout: the component sits in core's one-page component config (see _config/shipping-myparcel.yml);
 *   this extension adds the assets + glue on the OrderForm's `updateOrderForm` hook.
 * - Stepped checkout: the options go on the step set in {@see $step}. On the delivery step of silvershop/shipping
 *   (`updateShippingMethodForm` / `onSetShippingMethod`) the delivery address is already known, so they are only
 *   offered for an NL/BE address and saved with the shipping method. On the delivery address step the component joins
 *   the step form's config, so core validates and saves it with the address (core 6.4+), as on one page.
 *
 * Everything is gated on the order's canOfferMyParcelDeliveryOptions() check ({@see MyParcelOrderExtension}) and
 * guarded so a failure never breaks checkout. With silvershop/shipping the options go with the parcel-service methods
 * only: the glue script shows them while such a method is chosen, and the server keeps them only for one.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class MyParcelCheckoutExtension extends Extension
{
    use Configurable;

    /**
     * Pinned CDN build of the widget (Vue bundled). v6.22.0, published 2025-11-11 — far older than two weeks.
     */
    private static string $widget_js_url =
        'https://cdn.jsdelivr.net/npm/@myparcel/delivery-options@6.22.0/dist/myparcel.js';

    private static string $widget_css_url =
        'https://cdn.jsdelivr.net/npm/@myparcel/delivery-options@6.22.0/dist/style.css';

    /**
     * Widget platform: "myparcel" (NL) or "sendmyparcel" (BE). v1 ships the NL platform + PostNL.
     */
    private static string $platform = 'myparcel';

    /**
     * Carrier key the widget's carrierSettings are configured under.
     */
    private static string $carrier = 'postnl';

    /**
     * Widget locale (BCP-47), used for its dates and opening hours. Empty = follow the site locale (en_US -> en-US),
     * so dates match the translated labels. Set e.g. 'nl-NL' to pin it.
     */
    private static string $locale = '';

    /**
     * Default pickup view: "map" or "list".
     */
    private static string $pickup_default_view = 'map';

    /**
     * The stepped-checkout step that shows the delivery options: 'auto' (the delivery step of silvershop/shipping when
     * the checkout has it, else the delivery address step), 'shippingmethod', 'shippingaddress', or '' for none. The
     * widget needs the delivery address, so no earlier step is offered. The single-page checkout ignores this.
     */
    private static string $step = 'auto';

    /**
     * Widget text overrides, merged over the translated defaults from {@see widgetStrings()} (key => text). The
     * widget shows its raw string key ("pickupTitle", "error3501") for any text it is not given, so every label and
     * every MyParcel error it can show has a translated default in lang/; only list keys here to change one.
     *
     * @var array<string, string>
     */
    private static array $widget_strings = [];

    /**
     * Widget string keys that get a translated default (the widget's own key => English fallback). The error keys
     * are the MyParcel API codes the widget turns into a message: 3212 missing parameter, 3224 invalid parameter,
     * 3501 address unknown (also shown for 3731, street cannot be split), 3505 invalid postcode, 3728 unsupported
     * carrier. Codes 3506 and 3516 are never shown by the widget.
     */
    private const WIDGET_STRINGS = [
        'deliveryTitle' => 'Delivery',
        'pickupTitle' => 'Pick up',
        'deliveryStandardTitle' => 'Standard',
        'deliveryMorningTitle' => 'Morning',
        'deliveryEveningTitle' => 'Evening',
        'signatureTitle' => 'Signature on receipt',
        'onlyRecipientTitle' => 'Deliver to the recipient only',
        'openingHours' => 'Opening hours',
        'error3212' => 'Please fill in the complete address.',
        'error3224' => 'The address could not be checked. Please check your postcode and house number.',
        'error3501' => 'We could not find this address. Please check your postcode and house number.',
        'error3505' => 'This postcode is not valid for the selected country.',
        'error3728' => 'Delivery options are not available for this address.',
    ];

    /**
     * Single-page checkout: the component is already in the form (core's one-page config), so only add the widget.
     */
    public function updateOrderForm(Form $form): void
    {
        try {
            $this->includeWidget($this->orderFrom($form));
        } catch (\Throwable $e) {
            // A checkout nicety must never fatal the order form.
        }
    }

    /**
     * Stepped checkout, delivery address step (the fallback when the checkout has no delivery step): the component
     * joins the step form's config, so core validates and saves it with the address. The address is entered in this
     * same form, so the widget follows its fields, as on the single-page checkout.
     */
    public function updateShippingAddressForm(Form $form): void
    {
        if ($this->deliveryOptionsStep() !== 'shippingaddress' || !$form instanceof CheckoutForm) {
            return;
        }

        try {
            $config = $form->getConfig();
            $order = $config->getOrder();
            if ($config->getComponentByType(MyParcelDeliveryOptions::class) !== null || !$this->canOffer($order)) {
                return;
            }

            $config->addComponent(MyParcelDeliveryOptions::create());
            // The component as the config holds it (namespaced proxy), so its fields post under the names it reads.
            $component = $config->getComponents()->last();
            foreach ($component->getFormFields($order) as $field) {
                $form->Fields()->push($field);
            }

            $this->includeWidget($order);
        } catch (\Throwable $e) {
            // A checkout nicety must never fatal the address step.
        }
    }

    /**
     * Stepped checkout, delivery step of silvershop/shipping (a plain form): add the widget mount + hidden field. The
     * delivery address is known by now, so nothing is shown for an address outside NL/BE, nor when none of the methods
     * on the step is a parcel service.
     *
     * Only appends fields: it does not replace the form's validator, so it composes with other modules on this form.
     */
    public function updateShippingMethodForm(Form $form): void
    {
        if ($this->deliveryOptionsStep() !== 'shippingmethod') {
            return;
        }

        try {
            $order = ShoppingCart::curr();
            if (!$order instanceof Order || !$this->canOffer($order) || !$order->shipsToMyParcelCountry()) {
                return;
            }
            if ($form->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME) !== null) {
                return;
            }
            if (!$this->offersParcelMethod($form)) {
                return;
            }

            foreach (MyParcelDeliveryOptions::create()->getFormFields($order) as $field) {
                $form->Fields()->push($field);
            }

            $this->includeWidget($order);
        } catch (\Throwable $e) {
            // A checkout nicety must never fatal the delivery step.
        }
    }

    /**
     * Save the choice with the shipping method, through the same component the single-page checkout saves it with.
     * A refused value stops the step: the form shows the error. Without a choice posted nothing changes.
     *
     * When the delivery address is outside NL/BE, or the chosen method is not a parcel service, the step keeps no
     * options, so a choice made before is cleared. The step writes the order after this hook.
     *
     * @param mixed $data form data (array)
     * @param mixed $form the submitting form
     */
    public function onSetShippingMethod(Order $order, $data = null, $form = null): void
    {
        if ($this->deliveryOptionsStep() !== 'shippingmethod' || !is_array($data) || !$this->canOffer($order)) {
            return;
        }

        // The step has set the chosen method on the order by now.
        if (!$order->shipsToMyParcelCountry() || !$order->myParcelOptionsAllowed()) {
            if ($order->hasMyParcelDeliveryOptions()) {
                $order->clearMyParcelDeliveryOptions();
            }
            return;
        }

        $component = MyParcelDeliveryOptions::create();
        $component->validateData($order, $data);
        $component->setData($order, $data);
    }

    /**
     * The stepped-checkout step that shows the delivery options ({@see $step}, with 'auto' resolved), or ''.
     */
    protected function deliveryOptionsStep(): string
    {
        $step = (string) self::config()->get('step');
        if ($step !== 'auto') {
            return $step;
        }
        $steps = array_keys((array) CheckoutPage::config()->get('steps'));

        return in_array('shippingmethod', $steps, true) ? 'shippingmethod' : 'shippingaddress';
    }

    /**
     * Whether a parcel-service method is among the shipping methods the form offers (its ShippingMethodID options).
     * Always true when the options don't depend on the method, or the form has no method choice.
     */
    protected function offersParcelMethod(Form $form): bool
    {
        if (!MyParcelOrderExtension::parcelMethodsApply()) {
            return true;
        }
        $field = $form->Fields()->dataFieldByName('ShippingMethodID');
        if (!$field instanceof OptionsetField) {
            return true;
        }
        $offered = array_map('intval', array_keys((array) $field->getSource()));

        return array_intersect($offered, MyParcelOrderExtension::parcelMethodIds()) !== [];
    }

    /**
     * Require the widget assets + the glue script for an order, when MyParcel can be offered for it.
     */
    protected function includeWidget(?Order $order): void
    {
        try {
            if (!$order || !$this->canOffer($order)) {
                return;
            }

            $cssUrl = (string) self::config()->get('widget_css_url');
            $jsUrl = (string) self::config()->get('widget_js_url');
            if ($cssUrl !== '') {
                Requirements::css($cssUrl);
            }
            if ($jsUrl !== '') {
                Requirements::javascript($jsUrl);
            }

            // The holder is hidden while the chosen method is not a parcel service, also when a theme styles `.field`.
            Requirements::customCSS(
                '.' . MyParcelDeliveryOptions::HOLDER_CLASS . '[hidden]{display:none !important}',
                'myparcel-delivery-options'
            );
            Requirements::customScript($this->glueScript($order), 'myparcel-delivery-options');
        } catch (\Throwable $e) {
            // A checkout nicety must never fatal the checkout form.
        }
    }

    protected function canOffer(Order $order): bool
    {
        return $order->hasMethod('canOfferMyParcelDeliveryOptions') && $order->canOfferMyParcelDeliveryOptions();
    }

    /**
     * Build the widget configuration object for an order (the `detail` of the myparcel_update_delivery_options event),
     * seeded from the order's shipping address. Separated out so it is directly unit-testable.
     *
     * @return array<string, mixed>
     */
    public function buildWidgetConfig(Order $order): array
    {
        $config = [
            'address' => $this->seedAddress($order),
            'config' => [
                'platform' => (string) self::config()->get('platform'),
                'locale' => $this->widgetLocale(),
                'carrierSettings' => [
                    (string) self::config()->get('carrier') => [
                        'allowDeliveryOptions' => true,
                        'allowStandardDelivery' => true,
                        'allowPickupLocations' => true,
                        'pickupLocationsDefaultView' => (string) self::config()->get('pickup_default_view'),
                    ],
                ],
            ],
        ];

        $config['strings'] = $this->widgetStrings();

        return $config;
    }

    /**
     * The widget's texts in the current site language: translated defaults for its labels and error messages,
     * with any `widget_strings` config entries on top. Always sent complete, because the widget replaces its whole
     * string table on every update.
     *
     * @return array<string, string>
     */
    public function widgetStrings(): array
    {
        $strings = [];
        foreach (self::WIDGET_STRINGS as $key => $default) {
            $strings[$key] = _t(self::class . '.Widget_' . $key, $default);
        }
        foreach ((array) self::config()->get('widget_strings') as $key => $text) {
            if (is_string($key) && is_string($text) && $text !== '') {
                $strings[$key] = $text;
            }
        }

        return $strings;
    }

    /**
     * The configured widget locale, or the site locale as BCP-47 when none is pinned.
     */
    protected function widgetLocale(): string
    {
        $locale = (string) self::config()->get('locale');

        return $locale !== '' ? $locale : str_replace('_', '-', i18n::get_locale());
    }

    /**
     * The shipping-destination countries the widget is allowed to activate for (mirrors the order extension's list so
     * the client-side gate matches the server-side one).
     *
     * @return array<int, string>
     */
    public function allowedCountries(Order $order): array
    {
        $countries = (array) $order->config()->get('allowed_countries');

        return array_values(array_map(static fn ($c): string => strtoupper((string) $c), $countries));
    }

    /**
     * @return array<string, string>
     */
    protected function seedAddress(Order $order): array
    {
        $address = $order->ShippingAddress();
        if (!$address || !$address->exists()) {
            return ['cc' => '', 'postalCode' => '', 'number' => '', 'street' => '', 'city' => ''];
        }

        $street = (string) $address->Address;
        $number = $address->hasField('HouseNumber') ? (string) $address->HouseNumber : '';
        if ($number === '') {
            $number = $this->parseHouseNumber($street);
        }

        return [
            'cc' => strtoupper((string) $address->Country),
            'postalCode' => (string) $address->PostalCode,
            'number' => $number,
            'street' => $this->fullStreet($street, $number),
            'city' => (string) $address->City,
        ];
    }

    /**
     * Re-join a split street-name + house-number into one "Street 49" string for the widget.
     *
     * The MyParcel delivery-options widget does NOT send the house number as a separate request param — it hands the
     * `street` value to MyParcel, which parses the number out of it. So when the address-formats module splits the NL
     * address into discrete `Address` (street name) + `HouseNumber` fields, a name-only street ("Dijksterweg") reaches
     * MyParcel with no number and the delivery_options call 422s with "Street cannot be parsed". Appending the number
     * restores the combined "Dijksterweg 49" form that parses cleanly. No-op when the street already contains a digit
     * (combined entry, so the number is in place) or when there is no number to append.
     */
    protected function fullStreet(string $street, string $number): string
    {
        $street = trim($street);
        if ($number !== '' && !preg_match('/\d/', $street)) {
            return trim($street . ' ' . $number);
        }

        return $street;
    }

    /**
     * Best-effort discrete house number from a combined street string (fallback when address-formats' HouseNumber is
     * absent). The widget's lookup needs a number; the glue also re-reads a discrete HouseNumber field when present.
     */
    protected function parseHouseNumber(string $street): string
    {
        if (preg_match('/(\d+)\s*[a-zA-Z]?\s*$/', trim($street), $m)) {
            return $m[1];
        }
        if (preg_match('/\b(\d+)\b/', $street, $m)) {
            return $m[1];
        }

        return '';
    }

    protected function orderFrom(Form $form): ?Order
    {
        $controller = $form->getController();
        if ($controller && $controller->hasMethod('Cart')) {
            $cart = $controller->Cart();
            if ($cart instanceof Order && $cart->exists()) {
                return $cart;
            }
        }

        return null;
    }

    /**
     * The inline glue: configures the widget from the live shipping-address fields (NL/BE + postcode + number only),
     * re-dispatches on change, and stores the chosen option into the component's hidden field.
     */
    protected function glueScript(Order $order): string
    {
        $config = json_encode($this->buildWidgetConfig($order), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $allowed = json_encode($this->allowedCountries($order));
        $inputClass = MyParcelDeliveryOptions::INPUT_CLASS;
        $mountId = MyParcelDeliveryOptions::MOUNT_ID;
        $holderClass = MyParcelDeliveryOptions::HOLDER_CLASS;

        return <<<JS
(function () {
    var BASE = {$config};
    var ALLOWED = {$allowed};
    var INPUT = '.{$inputClass}';
    var MOUNT = '{$mountId}';
    var HOLDER = '.{$holderClass}';

    function field(suffix) {
        var els = document.querySelectorAll('[name\$="_' + suffix + '"]');
        var chosen = null;
        for (var i = 0; i < els.length; i++) {
            if (els[i].name.indexOf('Shipping') !== -1) { chosen = els[i]; break; }
            if (!chosen) { chosen = els[i]; }
        }
        return chosen ? String(chosen.value || '').trim() : '';
    }

    function parseNumber(street) {
        var m = String(street || '').match(/(\\d+)\\s*[a-zA-Z]?\\s*\$/) || String(street || '').match(/\\b(\\d+)\\b/);
        return m ? m[1] : '';
    }

    function address() {
        var cc = (field('Country') || BASE.address.cc || '').toUpperCase();
        var street = field('Address') || BASE.address.street || '';
        var houseNo = field('HouseNumber') || BASE.address.number || '';
        var number = houseNo || parseNumber(street);
        // The widget passes `street` to MyParcel and lets it parse the house number out — it sends no
        // separate number param. When address-formats splits NL into Address + HouseNumber, `street` is
        // name-only ("Dijksterweg") and MyParcel 422s ("Street cannot be parsed"), so re-join them into
        // "Dijksterweg 49". No-op when the number is already in the street (combined entry) or absent.
        if (houseNo && !/\\d/.test(street)) {
            street = (street + ' ' + houseNo).replace(/\\s+/g, ' ').trim();
        }
        return {
            cc: cc,
            postalCode: field('PostalCode') || BASE.address.postalCode || '',
            number: number,
            street: street,
            city: field('City') || BASE.address.city || ''
        };
    }

    // --- Parcel-service methods only ----------------------------------------------------------------
    // The holder lists the shipping methods that are a parcel service (data-myparcel-methods). While the form's
    // chosen method is another one (store pickup, the shop's own delivery) the options are hidden; the server
    // keeps no choice for such a method either. A form without a method choice keeps what the server rendered.
    function holder() {
        var mount = document.getElementById(MOUNT);
        return mount ? mount.closest(HOLDER) : null;
    }

    function parcelMethodChosen(box) {
        var ids;
        try { ids = JSON.parse(box.getAttribute('data-myparcel-methods')); } catch (err) { return null; }
        if (!Array.isArray(ids)) { return null; }
        var form = box.closest('form') || document;
        var radios = form.querySelectorAll('input[type="radio"][name\$="ShippingMethodID"]');
        var select = form.querySelector('select[name\$="ShippingMethodID"]');
        if (!radios.length && !select) { return null; }
        var value = '';
        for (var i = 0; i < radios.length; i++) {
            if (radios[i].checked) { value = radios[i].value; }
        }
        if (select) { value = select.value; }
        return value !== '' && ids.indexOf(parseInt(value, 10)) !== -1;
    }

    function syncMethod() {
        var box = holder();
        if (!box || !box.hasAttribute('data-myparcel-methods')) { return; }
        var chosen = parcelMethodChosen(box);
        if (chosen === null) { return; }
        var wasHidden = box.hidden;
        box.hidden = !chosen;
        if (chosen && wasHidden) { configure(); }
    }

    function isShown() {
        var box = holder();
        return !box || !box.hidden;
    }

    function configure() {
        if (!isShown()) { return; }
        var addr = address();
        if (ALLOWED.indexOf(addr.cc) === -1 || !addr.postalCode || !addr.number) { return; }
        var detail = { address: addr, config: BASE.config };
        if (BASE.strings) { detail.strings = BASE.strings; }
        document.dispatchEvent(new CustomEvent('myparcel_update_delivery_options', { detail: detail }));
    }

    // --- Pickup-point city line (silvershop-suite enhancement) ---------------------------------------
    // The MyParcel widget's pickup detail card renders only the location name + "Street 42" — the city and
    // postcode are in the selected-pickup payload but never drawn. Surface "1234 AB City" under the street
    // via a data-attr + ::after (adds no child node, so the widget's own Vue DOM diffing is untouched),
    // re-applied on every widget re-render (selection change) through a MutationObserver.
    var lastPickup = null;

    function titleCase(s) {
        return String(s || '').toLowerCase().replace(/(^|[\\s'-])([a-z\\u00e0-\\u00ff])/g, function (m, pre, ch) {
            return pre + ch.toUpperCase();
        });
    }
    function fmtPostcode(pc) {
        var s = String(pc || '').toUpperCase().replace(/\\s+/g, '');
        var m = s.match(/^(\\d{4})([A-Z]{2})\$/);
        return m ? (m[1] + ' ' + m[2]) : s;
    }
    function pickupCityLine(p) {
        if (!p) { return ''; }
        var out = [];
        if (p.postalCode) { out.push(fmtPostcode(p.postalCode)); }
        if (p.city) { out.push(titleCase(p.city)); }
        return out.join(' ').trim();
    }
    function ensureCityCss() {
        if (document.getElementById('mp-city-css')) { return; }
        var st = document.createElement('style');
        st.id = 'mp-city-css';
        st.textContent = '#' + MOUNT + ' p[data-mp-city]::after{content:attr(data-mp-city);display:block;}';
        (document.head || document.documentElement).appendChild(st);
    }
    function annotatePickup() {
        if (!lastPickup || !lastPickup.locationName) { return; }
        var line = pickupCityLine(lastPickup);
        if (!line) { return; }
        var mount = document.getElementById(MOUNT);
        if (!mount) { return; }
        ensureCityCss();
        // The detail card is <div><p>{name}</p><p class="mp-opacity-60">{street} {nr}</p>…</div>; match the
        // name <p> (skip map-marker tooltips) and tag its sibling street line with the city.
        var ps = mount.querySelectorAll('p');
        for (var i = 0; i < ps.length; i++) {
            if (ps[i].closest('.leaflet-container')) { continue; }
            if (String(ps[i].textContent || '').trim() === lastPickup.locationName) {
                var street = ps[i].nextElementSibling;
                if (street && street.tagName === 'P' && street.getAttribute('data-mp-city') !== line) {
                    street.setAttribute('data-mp-city', line);
                }
                return;
            }
        }
    }

    var cityObserver = null;
    function startCityObserver() {
        if (cityObserver) { return; }
        var mount = document.getElementById(MOUNT);
        if (!mount) { return; }
        var t = null;
        // childList/subtree only (not attributes) so our own setAttribute can't re-trigger the observer.
        cityObserver = new MutationObserver(function () {
            if (t) { return; }
            t = setTimeout(function () { t = null; annotatePickup(); }, 60);
        });
        cityObserver.observe(mount, { childList: true, subtree: true });
    }

    document.addEventListener('myparcel_updated_delivery_options', function (e) {
        var input = document.querySelector(INPUT);
        if (input) {
            try { input.value = JSON.stringify(e.detail); } catch (err) { input.value = ''; }
        }
        lastPickup = (e.detail && e.detail.isPickup && e.detail.pickupLocation) ? e.detail.pickupLocation : null;
        annotatePickup();
    });

    ['Country', 'PostalCode', 'HouseNumber', 'Address', 'City'].forEach(function (suffix) {
        document.addEventListener('change', function (e) {
            var n = e.target && e.target.name;
            if (n && n.indexOf('_' + suffix) === n.length - suffix.length - 1) { configure(); }
        }, true);
    });

    document.addEventListener('change', function (e) {
        var n = (e.target && e.target.name) || '';
        if (n.slice(-16) === 'ShippingMethodID') { syncMethod(); }
    }, true);

    // A checkout that redraws its method choice (a live update of the one-page checkout) fires no change event.
    var methodObserver = null;
    function startMethodObserver() {
        var box = holder();
        var form = box && box.closest('form');
        if (methodObserver || !form || !box.hasAttribute('data-myparcel-methods')) { return; }
        var t = null;
        methodObserver = new MutationObserver(function () {
            if (t) { return; }
            t = setTimeout(function () { t = null; syncMethod(); }, 60);
        });
        methodObserver.observe(form, { childList: true, subtree: true });
    }

    function boot() {
        syncMethod();
        configure();
        setTimeout(configure, 800);
        startCityObserver();
        startMethodObserver();
    }
    if (document.readyState !== 'loading') { boot(); } else { document.addEventListener('DOMContentLoaded', boot); }
})();
JS;
    }
}

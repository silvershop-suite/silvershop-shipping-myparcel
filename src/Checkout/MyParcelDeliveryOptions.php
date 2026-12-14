<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Checkout;

use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Model\Order;
use SilverShop\ShippingMyParcel\Extension\MyParcelOrderExtension;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\LiteralField;

/**
 * Checkout component that carries the MyParcel delivery-options widget into the order form and persists the
 * customer's choice.
 *
 * It contributes two fields: a mount point (`<div id="myparcel-delivery-options">`) the JS widget renders into, and a
 * hidden input that the glue script fills with the raw `myparcel_updated_delivery_options` payload. On submit the
 * payload is parsed and stored on the order via {@see MyParcelOrderExtension::applyMyParcelDeliveryOptions()}.
 *
 * Because core's {@see \SilverShop\Checkout\SinglePageCheckoutComponentConfig} hard-codes its component list with no
 * add-component hook, this component is registered with an Injector `calls:` entry (addComponent) on that config in
 * {@see _config/shipping-myparcel.yml} — no core edit. A `calls:` entry composes (Injector merges service definitions),
 * so it coexists with another module's override of the same config (e.g. vat-compliance), unlike a `class:` swap.
 * (The recommended long-term fix is a small upstream `updateComponents` extend hook in the core config; a future PR.)
 *
 * The selection is always optional: when nothing is chosen, or the destination is not NL/BE, the order simply falls
 * back to plain home delivery.
 *
 * With silvershop/shipping the options go with the parcel-service methods only: the mount lists their IDs
 * (`data-myparcel-methods`) so the glue script shows it only while one of them is chosen, and a choice sent with
 * another method (store pickup, the shop's own delivery) is not stored. That check is on the server, so it holds
 * without script too.
 */
class MyParcelDeliveryOptions extends CheckoutComponent
{
    /**
     * The mount element id the widget renders into (matches the widget's default `#myparcel-delivery-options`).
     */
    public const MOUNT_ID = 'myparcel-delivery-options';

    /**
     * The (un-namespaced) hidden field + order column name holding the raw widget payload.
     */
    public const FIELD_NAME = 'MyParcelDeliveryOptions';

    /**
     * Stable class the glue JS targets to write the payload into the hidden input (survives checkout-component
     * field-name namespacing, which only rewrites the field `name`, not its CSS classes).
     */
    public const INPUT_CLASS = 'js-myparcel-delivery-options';

    /**
     * Class of the element around the mount; hidden while the chosen shipping method is not a parcel service.
     */
    public const HOLDER_CLASS = 'myparcel-delivery-options-field';

    public function getFormFields(Order $order): FieldList
    {
        $fields = FieldList::create();

        // Render nothing when MyParcel can't be offered — the order posts fine without this component's field.
        if (!$order->hasMethod('canOfferMyParcelDeliveryOptions') || !$order->canOfferMyParcelDeliveryOptions()) {
            return $fields;
        }

        $fields->push(
            LiteralField::create(
                'MyParcelDeliveryOptionsMount',
                '<div class="field ' . self::HOLDER_CLASS . '"' . $this->holderAttributes($order) . '>'
                . '<div id="' . self::MOUNT_ID . '" class="myparcel-delivery-options"></div>'
                . '</div>'
            )
        );
        $fields->push(
            HiddenField::create(self::FIELD_NAME)
                ->setValue((string) $order->MyParcelDeliveryOptions)
                ->addExtraClass(self::INPUT_CLASS)
        );

        return $fields;
    }

    public function validateData(Order $order, array $data): bool
    {
        // The selection is optional (graceful degrade to home delivery), so there is nothing to reject.
        return true;
    }

    public function getData(Order $order): array
    {
        return [
            self::FIELD_NAME => (string) $order->MyParcelDeliveryOptions,
        ];
    }

    public function setData(Order $order, array $data): Order
    {
        if (!$order->hasMethod('applyMyParcelDeliveryOptions')) {
            return $order;
        }

        // Only act when this component's field was part of the submission (it may be absent when the component
        // rendered nothing, e.g. provider unconfigured) — never wipe a stored choice on an unrelated save.
        if (!array_key_exists(self::FIELD_NAME, $data)) {
            return $order;
        }

        // The shipping method may be chosen on the same form (the one-page checkout): go by the one that was sent.
        // Not a parcel service: nothing is stored, and an earlier choice is dropped.
        $allowed = !$order->hasMethod('myParcelOptionsAllowed')
            || $order->myParcelOptionsAllowed($this->submittedMethodId($data));
        $order->applyMyParcelDeliveryOptions($allowed ? (string) $data[self::FIELD_NAME] : '');
        $order->write();

        return $order;
    }

    /**
     * The mount's attributes for the glue script: the parcel-service method IDs, and `hidden` while the order's
     * method is not one of them. Nothing when the options don't depend on the shipping method.
     */
    protected function holderAttributes(Order $order): string
    {
        if (!MyParcelOrderExtension::parcelMethodsApply()) {
            return '';
        }

        $attributes = ' data-myparcel-methods="'
            . Convert::raw2att((string) json_encode(MyParcelOrderExtension::parcelMethodIds())) . '"';
        if ($order->hasMethod('myParcelOptionsAllowed') && !$order->myParcelOptionsAllowed()) {
            $attributes .= ' hidden';
        }

        return $attributes;
    }

    /**
     * The shipping method sent with the choice: a field named "ShippingMethodID" (namespaced or not) in the data or in
     * the request, as silvershop/shipping and the one-page checkout send it. Null when none was sent.
     *
     * @param array<string, mixed> $data
     */
    protected function submittedMethodId(array $data): ?int
    {
        $controller = Controller::curr();
        $sent = $data + ($controller ? (array) $controller->getRequest()->postVars() : []);
        foreach ($sent as $name => $value) {
            $isMethod = is_string($name) && str_ends_with($name, 'ShippingMethodID');
            if ($isMethod && is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }
}

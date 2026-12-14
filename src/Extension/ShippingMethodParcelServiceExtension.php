<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;

/**
 * "This is a parcel service" on a shipping method (silvershop/shipping): the checkout offers the MyParcel delivery
 * options only with such a method ({@see MyParcelOrderExtension::$parcel_methods_only}).
 *
 * silvershop-suite/shippability has the same tick box (it also leaves parcel services out for products that can't go
 * by parcel). Both declare the same column, so either module can be installed or removed without losing the ticks;
 * with shippability its tick box stays and this module adds a line about the delivery options to it.
 *
 * @property bool $IsParcelService
 * @extends Extension<\SilverShop\Shipping\Model\ShippingMethod>
 */
class ShippingMethodParcelServiceExtension extends Extension
{
    private static array $db = [
        MyParcelOrderExtension::PARCEL_FLAG => 'Boolean',
    ];

    protected function updateFieldLabels(array &$labels): void
    {
        $labels[MyParcelOrderExtension::PARCEL_FLAG] = _t(self::class . '.IsParcelService', 'This is a parcel service');
    }

    protected function updateCMSFields(FieldList $fields): void
    {
        $name = MyParcelOrderExtension::PARCEL_FLAG;
        $field = $fields->dataFieldByName($name);
        if ($field === null) {
            // A method class that builds its own fields: add the tick box.
            $field = CheckboxField::create($name, $this->getOwner()->fieldLabel($name));
            $fields->addFieldToTab('Root.Main', $field);
        }

        $note = _t(
            self::class . '.DeliveryOptionsNote',
            'The checkout shows the MyParcel delivery options (day, time, pickup point) only with a parcel service.'
        );
        $description = trim((string) $field->getDescription());
        $field->setDescription($description === '' ? $note : $description . ' ' . $note);
    }
}

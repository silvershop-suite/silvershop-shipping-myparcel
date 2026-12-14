<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Tests;

use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Shipping\Model\ShippingMethod;
use SilverShop\Shipping\Model\TableShippingMethod;
use SilverShop\Shipping\Model\TableShippingRate;
use SilverShop\ShippingMyParcel\Checkout\MyParcelDeliveryOptions;
use SilverShop\ShippingMyParcel\Extension\MyParcelOrderExtension;
use SilverShop\ShippingMyParcel\Extension\ShippingMethodParcelServiceExtension;
use SilverShop\ShippingMyParcel\MyParcelProvider;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\CheckboxField;

/**
 * Without silvershop-suite/shippability the module marks parcel services itself, with the same tick box in the same
 * column ({@see ShippingMethodParcelServiceExtension}). shippability is taken off here as if it weren't installed.
 */
class MyParcelWithoutShippabilityTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $illegal_extensions = [
        ShippingMethod::class => ['SilverShop\\Shippability\\Extension\\ShippingMethodParcelExtension'],
        Order::class => ['SilverShop\\Shippability\\Extension\\OrderParcelExtension'],
    ];

    private string $envKey;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(Order::class, 'log_status', []);
        $this->envKey = (string) Config::inst()->get(MyParcelProvider::class, 'api_key_env');
        Environment::setEnv($this->envKey, 'test-key');
    }

    protected function tearDown(): void
    {
        Environment::setEnv($this->envKey, '');
        parent::tearDown();
    }

    public function testTheModuleHasItsOwnParcelServiceTickBox(): void
    {
        $shippability = 'SilverShop\\Shippability\\Extension\\ShippingMethodParcelExtension';
        $this->assertFalse(ShippingMethod::has_extension($shippability));
        $this->assertTrue(ShippingMethod::has_extension(ShippingMethodParcelServiceExtension::class));

        $field = TableShippingMethod::create()->getCMSFields()->dataFieldByName(MyParcelOrderExtension::PARCEL_FLAG);
        $this->assertInstanceOf(CheckboxField::class, $field);
        $this->assertSame('This is a parcel service', (string) $field->Title());
        $this->assertSame(
            'The checkout shows the MyParcel delivery options (day, time, pickup point) only with a parcel service.',
            (string) $field->getDescription()
        );
    }

    public function testTheOptionsGoWithTheTickedMethodsOnly(): void
    {
        $parcel = $this->tableMethod('PostNL', true);
        $ownDelivery = $this->tableMethod('Own delivery', false);
        $this->assertSame([$parcel->ID], MyParcelOrderExtension::parcelMethodIds());

        $order = $this->cart();
        $order->setShippingMethod($parcel);
        MyParcelDeliveryOptions::create()->setData($order, [MyParcelDeliveryOptions::FIELD_NAME => $this->payload()]);
        $this->assertSame('evening', (string) Order::get()->byID($order->ID)->DeliveryType);

        $order->setShippingMethod($ownDelivery);
        $reloaded = Order::get()->byID($order->ID);
        $this->assertFalse($reloaded->hasMyParcelDeliveryOptions());
        $this->assertStringContainsString(' hidden>', (string) MyParcelDeliveryOptions::create()
            ->getFormFields($reloaded)->fieldByName('MyParcelDeliveryOptionsMount')->getContent());

        $parcel->Enabled = false;
        $parcel->write();
        $this->assertFalse($reloaded->canOfferMyParcelDeliveryOptions(), 'no ticked method: no widget');
    }

    private function cart(): Order
    {
        $address = Address::create([
            'Address' => 'Damrak 1',
            'PostalCode' => '1012LG',
            'City' => 'Amsterdam',
            'State' => 'Noord-Holland',
            'Country' => 'NL',
        ]);
        $address->write();
        $order = Order::create(['Status' => 'Cart']);
        $order->ShippingAddressID = $address->ID;
        $order->write();

        return $order;
    }

    private function tableMethod(string $name, bool $isParcel): TableShippingMethod
    {
        $method = TableShippingMethod::create(['Name' => $name, 'Enabled' => true, 'IsParcelService' => $isParcel]);
        $method->write();
        $rate = TableShippingRate::create(['Country' => '*', 'Rate' => 5]);
        $rate->write();
        $method->Rates()->add($rate);

        return $method;
    }

    private function payload(): string
    {
        return (string) json_encode([
            'carrier' => 'postnl',
            'date' => '2026-12-16 00:00:00.000000',
            'deliveryType' => 'evening',
            'isPickup' => false,
            'packageType' => 'package',
            'shipmentOptions' => ['signature' => true, 'onlyRecipient' => false],
        ]);
    }
}

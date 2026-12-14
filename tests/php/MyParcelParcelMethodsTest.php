<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Tests;

use SilverShop\Cart\ShoppingCart;
use SilverShop\ClickAndCollect\Model\PickupShippingMethod;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\Page\Product;
use SilverShop\Shipping\Model\ShippingMethod;
use SilverShop\Shipping\Model\TableShippingMethod;
use SilverShop\Shipping\Model\TableShippingRate;
use SilverShop\ShippingMyParcel\Checkout\MyParcelDeliveryOptions;
use SilverShop\ShippingMyParcel\Extension\MyParcelOrderExtension;
use SilverShop\ShippingMyParcel\MyParcelProvider;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\View\Requirements;

/**
 * The delivery options go with the parcel-service shipping methods only ("This is a parcel service", here the tick box
 * of silvershop-suite/shippability): a parcel method keeps them, store pickup (silvershop-suite/click-and-collect) and
 * the shop's own delivery never get them, whichever way the method is chosen.
 */
class MyParcelParcelMethodsTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [ShippingMethod::class => [EveryMethodIsParcelExtension::class]];

    private string $envKey;

    private Order $order;

    private TableShippingMethod $parcel;

    private TableShippingMethod $ownDelivery;

    private PickupShippingMethod $pickup;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(Order::class, 'log_status', []);
        $this->envKey = (string) Config::inst()->get(MyParcelProvider::class, 'api_key_env');
        Environment::setEnv($this->envKey, 'test-key');
        Requirements::clear();

        $this->parcel = $this->tableMethod('PostNL', true);
        $this->ownDelivery = $this->tableMethod('Own delivery', false);
        $this->pickup = PickupShippingMethod::create(['Name' => 'Collect in store', 'Enabled' => true]);
        $this->pickup->write();

        $address = Address::create([
            'FirstName' => 'Test',
            'Surname' => 'Levering',
            'Address' => 'Damrak 1',
            'PostalCode' => '1012LG',
            'City' => 'Amsterdam',
            'State' => 'Noord-Holland',
            'Country' => 'NL',
        ]);
        $address->write();
        $this->order = Order::create(['Status' => 'Cart']);
        $this->order->ShippingAddressID = $address->ID;
        $this->order->write();
    }

    protected function tearDown(): void
    {
        Environment::setEnv($this->envKey, '');
        Requirements::clear();
        parent::tearDown();
    }

    public function testAParcelMethodKeepsTheOptions(): void
    {
        $this->assertTrue($this->order->setShippingMethod($this->parcel));

        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->order->write();

        $order = $this->reload();
        $this->assertTrue($order->IsMyParcelPickup());
        $this->assertSame('176688', (string) $order->PickupLocationCode);
        $this->assertSame('Primera Centrum', (string) $order->PickupLocation()->Company);
    }

    public function testStorePickupClearsTheOptions(): void
    {
        $this->order->setShippingMethod($this->parcel);
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->assertTrue($this->reload()->IsMyParcelPickup());

        // The customer switches to store pickup (the stepped checkout, the one-page form or its live update).
        $this->assertTrue($this->order->setShippingMethod($this->pickup));

        $this->assertNoOptions($this->reload());
    }

    public function testAChoiceSentWithStorePickupIsNotStored(): void
    {
        $this->order->setShippingMethod($this->parcel);
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);

        // One-page form: store pickup is chosen on the same form; the choice is saved before the method.
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()], $this->pickup);

        $this->assertNoOptions($this->reload());
    }

    public function testAChoiceSentWithAParcelMethodIsKeptWhenTheMethodFollows(): void
    {
        $this->order->setShippingMethod($this->pickup);

        // One-page form without a live update: the order still has store pickup, the form sends the parcel method.
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()], $this->parcel);
        $this->order->setShippingMethod($this->parcel);

        $this->assertTrue($this->reload()->IsMyParcelPickup());
    }

    public function testATableMethodWithoutTheParcelFlagShowsNoWidget(): void
    {
        $this->parcel->Enabled = false;
        $this->parcel->write();
        $this->order->setShippingMethod($this->ownDelivery);

        $this->assertFalse($this->order->canOfferMyParcelDeliveryOptions());
        $this->assertCount(0, MyParcelDeliveryOptions::create()->getFormFields($this->order));

        // A choice sent anyway is not stored.
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->assertNoOptions($this->reload());
    }

    public function testTheMountListsTheParcelMethodsAndHidesForAnother(): void
    {
        $this->order->setShippingMethod($this->ownDelivery);
        $html = $this->mountHtml();
        $this->assertStringContainsString('data-myparcel-methods="[' . $this->parcel->ID . ']"', $html);
        $this->assertStringContainsString(' hidden>', $html, 'hidden while the own delivery is chosen');

        $this->order->setShippingMethod($this->parcel);
        $this->assertStringNotContainsString(' hidden>', $this->mountHtml());
    }

    public function testTheSteppedDeliveryStepFollowsTheChosenMethod(): void
    {
        Config::modify()->set(CheckoutPage::class, 'steps', array_fill_keys(
            ['shippingaddress', 'shippingmethod', 'summary'],
            'unused'
        ));
        ShoppingCart::singleton()->setCurrent($this->order);
        $controller = CheckoutPageController::create();
        $request = new HTTPRequest('GET', '/checkout');
        $request->setSession(new Session([]));
        $controller->setRequest($request);

        // A step offering a parcel method shows the options.
        $form = $this->methodForm($controller, [$this->parcel, $this->ownDelivery, $this->pickup]);
        $this->assertNotNull($form->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME));

        // What CheckoutStepShippingMethod::setShippingMethod() does: set the method, the hook, then a write.
        $submit = function (ShippingMethod $method) use ($controller): void {
            $this->order->setShippingMethod($method);
            $data = ['ShippingMethodID' => $method->ID, MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()];
            $form = null;
            $controller->extend('onSetShippingMethod', $this->order, $data, $form);
            $this->order->write();
        };
        $submit($this->parcel);
        $this->assertTrue($this->reload()->IsMyParcelPickup());
        $submit($this->ownDelivery);
        $this->assertNoOptions($this->reload());

        // A step that offers no parcel method (they were left out for this cart) shows none.
        Requirements::clear();
        $form = $this->methodForm($controller, [$this->ownDelivery, $this->pickup]);
        $this->assertNull($form->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME));
        $this->assertSame([], Requirements::backend()->getCustomScripts());
    }

    public function testACartPlacedWithAnotherMethodKeepsNoOptions(): void
    {
        // A cart from before the options were tied to parcel services: store pickup with a PostNL choice.
        Config::modify()->set(Order::class, 'parcel_methods_only', false);
        $this->order->setShippingMethod($this->pickup);
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        Config::modify()->set(Order::class, 'parcel_methods_only', true);
        $this->order->write();
        $this->assertTrue($this->reload()->IsMyParcelPickup(), 'an unrelated save leaves it');

        $this->order->Status = 'Unpaid';
        $this->order->write();
        $this->assertNoOptions($this->reload());

        // A placed order is left as it is.
        $placed = $this->reload();
        $placed->applyMyParcelDeliveryOptions($this->pickupPayload());
        $placed->write();
        $placed->setShippingMethod($this->ownDelivery);
        $this->assertTrue($this->reload()->IsMyParcelPickup());
    }

    public function testSomethingThatCantGoByParcelHidesTheWidget(): void
    {
        $this->assertTrue($this->order->canOfferMyParcelDeliveryOptions());

        $meal = Product::create(['Title' => 'Lemon chicken', 'BasePrice' => 10, 'NoParcelService' => true]);
        $meal->write();
        $meal->publishSingle();
        OrderItem::create(['OrderID' => $this->order->ID, 'ProductID' => $meal->ID, 'Quantity' => 1])->write();

        $this->assertFalse($this->reload()->canOfferMyParcelDeliveryOptions());
    }

    public function testTheTieToParcelServicesCanBeSwitchedOff(): void
    {
        Config::modify()->set(Order::class, 'parcel_methods_only', false);
        $this->order->setShippingMethod($this->ownDelivery);

        $this->assertStringNotContainsString('data-myparcel-methods', $this->mountHtml());
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->assertTrue($this->reload()->IsMyParcelPickup());
    }

    public function testAnotherModuleCanDecideWhatIsAParcelMethod(): void
    {
        $this->assertFalse(MyParcelOrderExtension::isParcelMethod($this->ownDelivery));
        EveryMethodIsParcelExtension::$active = true;
        try {
            $this->assertTrue(MyParcelOrderExtension::isParcelMethod($this->ownDelivery));
            $this->assertSame(
                [$this->parcel->ID, $this->ownDelivery->ID, $this->pickup->ID],
                MyParcelOrderExtension::parcelMethodIds()
            );
        } finally {
            EveryMethodIsParcelExtension::$active = false;
        }
    }

    public function testTheParcelPointSummaryIsNotTheStoreSummary(): void
    {
        // click-and-collect's Order::PickupLocationSummary() is the shop's own store; this module's summary of the
        // carrier point has its own name (PHP method names ignore case, so the old pickupLocationSummary() was the same
        // method, and whichever extension came last answered for both).
        $this->assertTrue($this->order->hasExtension('SilverShop\\ClickAndCollect\\Extension\\OrderPickupExtension'));
        $this->assertFalse(method_exists(MyParcelOrderExtension::class, 'PickupLocationSummary'));

        $this->order->setShippingMethod($this->parcel);
        $this->save([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $order = $this->reload();

        $this->assertStringContainsString('Primera Centrum', $order->MyParcelPickupSummary());
        $this->assertStringNotContainsString('Primera Centrum', (string) $order->PickupLocationSummary());
    }

    public function testWithShippabilityItsTickBoxSaysWhatItDoesHere(): void
    {
        $field = TableShippingMethod::create()->getCMSFields()->dataFieldByName(MyParcelOrderExtension::PARCEL_FLAG);

        $this->assertNotNull($field);
        $description = (string) $field->getDescription();
        $this->assertStringContainsString('Not by parcel service', $description, "shippability's own line");
        $this->assertStringContainsString('MyParcel delivery options', $description);
    }

    /**
     * Save a choice through the component, as the checkout does. $sentMethod: the shipping method sent on the same
     * form (namespaced, as the one-page checkout sends it).
     *
     * @param array<string, mixed> $data
     */
    private function save(array $data, ?ShippingMethod $sentMethod = null): void
    {
        $controller = Controller::create();
        $post = $sentMethod ? ['SilverShop-Checkout-ShippingMethod_ShippingMethodID' => (string) $sentMethod->ID] : [];
        $request = new HTTPRequest('POST', '/checkout/OrderForm', [], $post);
        $request->setSession(new Session([]));
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            MyParcelDeliveryOptions::create()->setData($this->order, $data);
        } finally {
            $controller->popCurrent();
        }
    }

    private function mountHtml(): string
    {
        $fields = MyParcelDeliveryOptions::create()->getFormFields($this->order);
        $mount = $fields->fieldByName('MyParcelDeliveryOptionsMount');
        $this->assertInstanceOf(LiteralField::class, $mount);

        return (string) $mount->getContent();
    }

    /**
     * The form as silvershop/shipping's CheckoutStepShippingMethod::ShippingMethodForm() builds it.
     *
     * @param array<int, ShippingMethod> $methods
     */
    private function methodForm(CheckoutPageController $controller, array $methods): Form
    {
        $source = [];
        foreach ($methods as $method) {
            $source[$method->ID] = $method->Name;
        }
        $form = Form::create($controller, 'ShippingMethodForm', FieldList::create(
            OptionsetField::create('ShippingMethodID', 'Shipping Options', $source, array_key_first($source))
        ), FieldList::create());
        $controller->extend('updateShippingMethodForm', $form);

        return $form;
    }

    private function assertNoOptions(Order $order): void
    {
        $this->assertFalse($order->hasMyParcelDeliveryOptions(), 'no delivery options left on the order');
        $this->assertSame('', (string) $order->MyParcelDeliveryOptions);
        $this->assertSame('', (string) $order->DeliveryType);
        $this->assertSame('', (string) $order->DeliveryDate);
        $this->assertSame('', (string) $order->PickupLocationCode);
        $this->assertSame('', (string) $order->PickupNetworkId);
        $this->assertSame(0, (int) $order->PickupLocationID);
    }

    private function reload(): Order
    {
        $order = Order::get()->byID($this->order->ID);
        $this->assertInstanceOf(Order::class, $order);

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

    private function pickupPayload(): string
    {
        return (string) json_encode([
            'carrier' => 'postnl',
            'date' => '2026-12-16 00:00:00.000000',
            'deliveryType' => 'pickup',
            'isPickup' => true,
            'packageType' => 'package',
            'shipmentOptions' => ['signature' => false, 'onlyRecipient' => false],
            'pickupLocation' => [
                'cc' => 'NL',
                'city' => 'Amsterdam',
                'locationCode' => '176688',
                'locationName' => 'Primera Centrum',
                'number' => '12',
                'numberSuffix' => '',
                'postalCode' => '1012AB',
                'retailNetworkId' => 'PNPNL-01',
                'street' => 'Damrak',
                'type' => 'parcel_locker',
            ],
        ]);
    }
}

/**
 * A module that counts every shipping method as a parcel service (while switched on).
 *
 * @extends \SilverStripe\Core\Extension<ShippingMethod>
 */
class EveryMethodIsParcelExtension extends \SilverStripe\Core\Extension implements TestOnly
{
    public static bool $active = false;

    protected function updateIsMyParcelMethod(bool &$isParcelMethod): void
    {
        if (self::$active) {
            $isParcelMethod = true;
        }
    }
}

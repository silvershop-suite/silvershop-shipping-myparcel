<?php

declare(strict_types=1);

namespace SilverShop\ShippingMyParcel\Tests;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\ShippingAddress;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\ShippingMyParcel\Checkout\MyParcelDeliveryOptions;
use SilverShop\ShippingMyParcel\Extension\MyParcelCheckoutExtension;
use SilverShop\ShippingMyParcel\MyParcelProvider;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\View\Requirements;

/**
 * The delivery options in core's stepped checkout: on the delivery step of silvershop/shipping when the checkout has
 * one (the address is known by then, so the widget opens with it), else on the delivery address step.
 *
 * silvershop/shipping is not a dependency, so its step is followed as it runs: it builds a plain "ShippingMethodForm"
 * with a ShippingMethodID option set, lets extensions add fields (updateShippingMethodForm), and on submit sets the
 * method, calls onSetShippingMethod and then writes the order.
 */
class MyParcelSteppedCheckoutTest extends SapphireTest
{
    protected $usesDatabase = true;

    private string $envKey;

    private CheckoutPageController $controller;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(Order::class, 'log_status', []);
        $this->envKey = (string) Config::inst()->get(MyParcelProvider::class, 'api_key_env');
        Environment::setEnv($this->envKey, 'test-key');
        Requirements::clear();

        $this->order = Order::create(['Status' => 'Cart']);
        $this->order->ShippingAddressID = $this->address('NL')->ID;
        $this->order->write();
        ShoppingCart::singleton()->setCurrent($this->order);

        $request = new HTTPRequest('GET', '/checkout');
        $request->setSession(new Session([]));
        $this->controller = CheckoutPageController::create();
        $this->controller->setRequest($request);
    }

    protected function tearDown(): void
    {
        Environment::setEnv($this->envKey, '');
        Requirements::clear();
        parent::tearDown();
    }

    public function testTheDeliveryStepShowsTheWidgetForTheKnownAddress(): void
    {
        $this->steps(['contactdetails', 'shippingaddress', 'shippingmethod', 'summary']);

        $form = $this->shippingMethodForm();

        $hidden = $form->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME);
        $this->assertInstanceOf(HiddenField::class, $hidden);
        $this->assertNotNull($form->Fields()->fieldByName('MyParcelDeliveryOptionsMount'));
        $this->assertNotNull($form->Fields()->dataFieldByName('ShippingMethodID'), 'the step keeps its own field');

        // The widget and its glue are on the page, set up with the address from the earlier step.
        $jsUrl = (string) Config::inst()->get(MyParcelCheckoutExtension::class, 'widget_js_url');
        $this->assertArrayHasKey($jsUrl, Requirements::backend()->getJavascript());
        $glue = (string) (Requirements::backend()->getCustomScripts()['myparcel-delivery-options'] ?? '');
        $this->assertStringContainsString('"postalCode":"1011AB"', $glue);

        $this->assertNull(
            $this->addressForm()->Fields()->dataFieldByName($this->namespaced(MyParcelDeliveryOptions::FIELD_NAME)),
            'the address step stays as it is'
        );
    }

    public function testTheChoiceIsSavedWithTheShippingMethod(): void
    {
        $this->steps(['shippingaddress', 'shippingmethod', 'summary']);

        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);

        $order = Order::get()->byID($this->order->ID);
        $this->assertSame('pickup', (string) $order->DeliveryType);
        $this->assertSame('176688', (string) $order->PickupLocationCode);
        $this->assertTrue($order->IsMyParcelPickup());
        $this->assertSame('Primera Centrum', (string) $order->PickupLocation()->Company);

        // A submit without the field (no options on the form) leaves the choice alone.
        $this->submitShippingMethod([]);
        $this->assertTrue(Order::get()->byID($this->order->ID)->IsMyParcelPickup());
    }

    public function testARefusedChoiceFallsBackToHomeDelivery(): void
    {
        $this->steps(['shippingaddress', 'shippingmethod', 'summary']);
        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);

        // A pickup without a pickup point is not honoured.
        $crafted = json_encode(['deliveryType' => 'pickup', 'isPickup' => true]);
        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $crafted]);
        $order = Order::get()->byID($this->order->ID);
        $this->assertFalse($order->IsMyParcelPickup());
        $this->assertSame(0, (int) $order->PickupLocationID);

        // Nor is a payload that isn't the widget's.
        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => 'not-json {{{']);
        $order = Order::get()->byID($this->order->ID);
        $this->assertSame('', (string) $order->MyParcelDeliveryOptions);
        $this->assertSame('', (string) $order->DeliveryType);
    }

    public function testARefusingComponentStopsTheStep(): void
    {
        $this->steps(['shippingaddress', 'shippingmethod', 'summary']);
        Injector::inst()->load([MyParcelDeliveryOptions::class => ['class' => RefusingDeliveryOptions::class]]);

        try {
            $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
            $this->fail('a refused choice stops the step');
        } catch (ValidationException $exception) {
            $messages = $exception->getResult()->getMessages();
            $this->assertSame(RefusingDeliveryOptions::MESSAGE, $messages[0]['message'] ?? null);
        }

        $this->assertSame('', (string) Order::get()->byID($this->order->ID)->MyParcelDeliveryOptions);
    }

    public function testOutsideNlBeTheStepShowsNothingAndDropsAnEarlierChoice(): void
    {
        $this->steps(['shippingaddress', 'shippingmethod', 'summary']);
        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->assertTrue(Order::get()->byID($this->order->ID)->IsMyParcelPickup());

        // The customer goes back and enters an address in Germany.
        $this->order->ShippingAddressID = $this->address('DE')->ID;
        $this->order->write();
        Requirements::clear();

        $form = $this->shippingMethodForm();
        $this->assertNull($form->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME));
        $this->assertSame([], Requirements::backend()->getCustomScripts());

        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $order = Order::get()->byID($this->order->ID);
        $this->assertFalse($order->IsMyParcelPickup());
        $this->assertSame('', (string) $order->MyParcelDeliveryOptions);
    }

    public function testWithoutADeliveryStepTheAddressStepCarriesTheOptions(): void
    {
        $this->steps(['contactdetails', 'shippingaddress', 'summary']);

        $form = $this->addressForm();
        $field = $this->namespaced(MyParcelDeliveryOptions::FIELD_NAME);
        $this->assertInstanceOf(HiddenField::class, $form->Fields()->dataFieldByName($field));
        $this->assertArrayHasKey('myparcel-delivery-options', Requirements::backend()->getCustomScripts());

        $form->loadDataFrom([
            'SilverShop-Checkout-Component-ShippingAddress_Address' => 'Damrak 1',
            'SilverShop-Checkout-Component-ShippingAddress_City' => 'Amsterdam',
            'SilverShop-Checkout-Component-ShippingAddress_PostalCode' => '1012LG',
            'SilverShop-Checkout-Component-ShippingAddress_State' => 'Noord-Holland',
            'SilverShop-Checkout-Component-ShippingAddress_Country' => 'NL',
            $field => $this->pickupPayload(),
        ]);
        // As core's address step saves (6.4+): with the form's own config.
        $form->getConfig()->setData($form->getData());

        $order = Order::get()->byID($this->order->ID);
        $this->assertSame('Damrak 1', (string) $order->ShippingAddress()->Address);
        $this->assertTrue($order->IsMyParcelPickup());
    }

    public function testNoStepLeavesTheSteppedCheckoutAlone(): void
    {
        $this->steps(['shippingaddress', 'shippingmethod', 'summary']);
        Config::modify()->set(MyParcelCheckoutExtension::class, 'step', '');

        $this->assertNull($this->shippingMethodForm()->Fields()->dataFieldByName(MyParcelDeliveryOptions::FIELD_NAME));
        $this->assertNull(
            $this->addressForm()->Fields()->dataFieldByName($this->namespaced(MyParcelDeliveryOptions::FIELD_NAME))
        );
        $this->assertSame([], Requirements::backend()->getCustomScripts());

        $this->submitShippingMethod([MyParcelDeliveryOptions::FIELD_NAME => $this->pickupPayload()]);
        $this->assertSame('', (string) Order::get()->byID($this->order->ID)->MyParcelDeliveryOptions);
    }

    public function testTheOnePageCheckoutStillGetsTheWidget(): void
    {
        $controller = OnePageCartController::create();
        $controller->cart = $this->order;
        $controller->setRequest($this->controller->getRequest());
        $form = Form::create($controller, 'OrderForm', FieldList::create(), FieldList::create());

        (new MyParcelCheckoutExtension())->updateOrderForm($form);

        $this->assertArrayHasKey('myparcel-delivery-options', Requirements::backend()->getCustomScripts());
    }

    /**
     * @param array<int, string> $steps
     */
    private function steps(array $steps): void
    {
        Config::modify()->set(CheckoutPage::class, 'steps', array_fill_keys($steps, 'unused'));
    }

    /**
     * The form as silvershop/shipping's CheckoutStepShippingMethod::ShippingMethodForm() builds it.
     */
    private function shippingMethodForm(): Form
    {
        $form = Form::create($this->controller, 'ShippingMethodForm', FieldList::create(
            OptionsetField::create('ShippingMethodID', 'Shipping Options', [1 => 'Standard'], 1)
        ), FieldList::create());
        $this->controller->extend('updateShippingMethodForm', $form);

        return $form;
    }

    /**
     * What CheckoutStepShippingMethod::setShippingMethod() does after setting the method: the hook, then a write.
     *
     * @param array<string, mixed> $data
     */
    private function submitShippingMethod(array $data): void
    {
        $data += ['ShippingMethodID' => 1];
        $form = $this->shippingMethodForm();
        $this->controller->extend('onSetShippingMethod', $this->order, $data, $form);
        $this->order->write();
    }

    private function addressForm(): CheckoutForm
    {
        $config = CheckoutComponentConfig::create($this->order);
        $config->addComponent(ShippingAddress::create());
        $form = CheckoutForm::create($this->controller, 'ShippingAddressForm', $config);
        $this->controller->extend('updateShippingAddressForm', $form);

        return $form;
    }

    private function namespaced(string $field): string
    {
        return MyParcelDeliveryOptions::create()->name() . '_' . $field;
    }

    private function address(string $country): Address
    {
        $address = Address::create([
            'FirstName' => 'Jan',
            'Surname' => 'Jansen',
            'Address' => 'Teststraat 10',
            'PostalCode' => '1011AB',
            'City' => 'Amsterdam',
            'State' => 'Noord-Holland',
            'Country' => $country,
        ]);
        $address->write();

        return $address;
    }

    private function pickupPayload(): string
    {
        return (string) json_encode([
            'carrier' => 'postnl',
            'date' => '2026-10-20 00:00:00.000000',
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
 * A stricter delivery-options component a shop could put in through the Injector: it refuses every choice.
 */
class RefusingDeliveryOptions extends MyParcelDeliveryOptions implements TestOnly
{
    public const MESSAGE = 'Choose a pickup point.';

    public function validateData(Order $order, array $data): bool
    {
        throw ValidationException::create(ValidationResult::create()->addError(self::MESSAGE));
    }
}

/**
 * The single-page checkout's controller as far as the widget is concerned: it hands out the cart.
 */
class OnePageCartController extends Controller implements TestOnly
{
    public ?Order $cart = null;

    public function Cart(): ?Order
    {
        return $this->cart;
    }
}

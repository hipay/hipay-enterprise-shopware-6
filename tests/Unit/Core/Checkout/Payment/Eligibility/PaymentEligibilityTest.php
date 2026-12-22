<?php

namespace HiPay\Payment\Tests\Unit\Core\Checkout\Payment\Eligibility;

use HiPay\Payment\Core\Checkout\Payment\Eligibility\EligiblePaymentMethodRoute;
use HiPay\Payment\Core\Checkout\Payment\Eligibility\PaymentEligibilityChecker;
use HiPay\Payment\Core\Checkout\Payment\Eligibility\PaymentEligibilityValidator;
use HiPay\Payment\PaymentMethod\Paypal;
use HiPay\Payment\PaymentMethod\Twint;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\IdStruct;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Symfony\Component\HttpFoundation\Request;

class PaymentEligibilityTest extends TestCase
{
    public function testRouteHidesNonEligibleMethod()
    {
        $this->assertSame(['paypal', 'twint'], $this->loadMethodIds($this->getContext('CHF', 'CH')));
        $this->assertSame(['paypal'], $this->loadMethodIds($this->getContext('USD', 'CH')));
        $this->assertSame(['paypal'], $this->loadMethodIds($this->getContext('CHF', 'US')));
    }

    public function testValidatorBlocksSelectedNonEligibleMethod()
    {
        $validator = new PaymentEligibilityValidator($this->getChecker());

        $errors = new ErrorCollection();
        $validator->validate($this->getCart(), $errors, $this->getContext('CHF', 'CH'));
        $this->assertCount(0, $errors);

        $validator->validate($this->getCart(), $errors, $this->getContext('EUR', 'CH'));
        $this->assertCount(1, $errors);
        $this->assertTrue($errors->first()->blockOrder());
    }

    public function testValidatorIgnoresAnEmptyCart()
    {
        $validator = new PaymentEligibilityValidator($this->getChecker());
        $errors = new ErrorCollection();

        $validator->validate(new Cart('token'), $errors, $this->getContext('EUR', 'FR'));

        $this->assertCount(0, $errors);
    }

    public function testRouteDoesNotLoadTheCartWithoutCheckedMethod()
    {
        $context = $this->getContext('EUR', 'FR');
        $methods = new PaymentMethodCollection([$this->getPaymentMethod('paypal', Paypal::class)]);

        $decorated = $this->createMock(AbstractPaymentMethodRoute::class);
        $decorated->method('load')->willReturn(new PaymentMethodRouteResponse(
            new EntitySearchResult('payment_method', 1, $methods, null, new Criteria(), $context->getContext())
        ));

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('getCart');

        $route = new EligiblePaymentMethodRoute($decorated, $this->getChecker(), $cartService);

        $this->assertSame(
            ['paypal'],
            array_values($route->load(new Request(), $context, new Criteria())->getPaymentMethods()->getKeys())
        );
    }

    public function testExistingOrderUsesItsBillingAddress()
    {
        $country = new CountryEntity();
        $country->setIso('FR');
        $address = new OrderAddressEntity();
        $address->setCountry($country);
        $order = new OrderEntity();
        $order->setId('ORDER');
        $order->setBillingAddress($address);

        $context = $this->getContext('CHF', 'CH');

        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository->method('search')->willReturn(
            new EntitySearchResult('order', 1, new OrderCollection([$order]), null, new Criteria(), $context->getContext())
        );

        $cart = $this->getCart();
        $cart->addExtension(OrderConverter::ORIGINAL_ID, new IdStruct('ORDER'));

        $checker = new PaymentEligibilityChecker($orderRepository);

        $this->assertFalse($checker->isEligible(Twint::class, $context, $cart));
    }

    private function loadMethodIds(SalesChannelContext $context): array
    {
        $methods = new PaymentMethodCollection([
            $this->getPaymentMethod('paypal', Paypal::class),
            $this->getPaymentMethod('twint', Twint::class),
        ]);

        $decorated = $this->createMock(AbstractPaymentMethodRoute::class);
        $decorated->method('load')->willReturn(new PaymentMethodRouteResponse(
            new EntitySearchResult('payment_method', 2, $methods, null, new Criteria(), $context->getContext())
        ));

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($this->getCart());

        $route = new EligiblePaymentMethodRoute($decorated, $this->getChecker(), $cartService);

        return array_values($route->load(new Request(), $context, new Criteria())->getPaymentMethods()->getKeys());
    }

    private function getChecker(): PaymentEligibilityChecker
    {
        return new PaymentEligibilityChecker($this->createMock(EntityRepository::class));
    }

    private function getPaymentMethod(string $id, string $handler): PaymentMethodEntity
    {
        $method = new PaymentMethodEntity();
        $method->setId($id);
        $method->setHandlerIdentifier($handler);

        return $method;
    }

    private function getCart(): Cart
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('id', LineItem::PRODUCT_LINE_ITEM_TYPE));
        $cart->setPrice(new CartPrice(15, 15, 15, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
    }

    private function getContext(string $currencyIso, string $countryIso): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode($currencyIso);

        $country = new CountryEntity();
        $country->setIso($countryIso);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getShippingLocation')->willReturn(ShippingLocation::createFromCountry($country));
        $context->method('getPaymentMethod')->willReturn($this->getPaymentMethod('twint', Twint::class));

        return $context;
    }
}

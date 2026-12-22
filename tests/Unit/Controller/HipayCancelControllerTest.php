<?php

namespace HiPay\Payment\Tests\Unit\Controller;

use HiPay\Payment\Controller\HipayCancelController;
use HiPay\Payment\PaymentMethod\Paypal;
use HiPay\Payment\PaymentMethod\Twint;
use HiPay\Payment\Subscriber\HipayCancelRedirectSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Promotion\Cart\PromotionItemBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class HipayCancelControllerTest extends TestCase
{
    private const ORDER_ID = '01a25fd98eb97dae82989c75e1b6f78f';
    private const EDIT_URL = '/ch/account/order/edit/' . self::ORDER_ID . '?error-code=';

    public static function provideRedirect(): array
    {
        $cancelled = self::EDIT_URL . 'CHECKOUT__CUSTOMER_CANCELED_EXTERNAL_PAYMENT';
        $declined = self::EDIT_URL . 'HIPAY__PAYMENT_DECLINED';

        return [
            'cancel goes to the hipay route' => ['cancel', $cancelled, '/ch/hipay/cancel/' . self::ORDER_ID],
            'decline is untouched' => ['declined', $declined, $declined],
            'cancel of another gateway is untouched' => [null, $cancelled, $cancelled],
        ];
    }

    #[DataProvider('provideRedirect')]
    public function testRedirect(?string $return, string $url, string $expected)
    {
        $request = new Request($return ? ['return' => $return] : []);
        $request->attributes->set('_route', 'payment.finalize.transaction');
        $response = new RedirectResponse($url);

        (new HipayCancelRedirectSubscriber($this->createMock(LoggerInterface::class)))->onResponse(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        ));

        $this->assertSame($expected, $response->getTargetUrl());
    }

    public function testUnexpectedShopwareUrlIsLogged()
    {
        $url = '/account/order/edit/not-an-id?error-code=CHECKOUT__CUSTOMER_CANCELED_EXTERNAL_PAYMENT';

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $request = new Request(['return' => 'cancel']);
        $request->attributes->set('_route', 'payment.finalize.transaction');
        $response = new RedirectResponse($url);

        (new HipayCancelRedirectSubscriber($logger))->onResponse(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        ));

        $this->assertSame($url, $response->getTargetUrl());
    }

    public static function provideCartUntouched(): array
    {
        return [
            'transaction not cancelled' => [Twint::class, 'paid'],
            'other payment method' => [Paypal::class, 'cancelled'],
        ];
    }

    #[DataProvider('provideCartUntouched')]
    public function testCartIsNotRefilled(string $handler, string $state)
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setHandlerIdentifier($handler);
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('TRANSACTION');
        $transaction->setPaymentMethod($paymentMethod);
        $transaction->setStateMachineState($stateEntity);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        $context = $this->createMock(SalesChannelContext::class);
        $customer = new CustomerEntity();
        $customer->setId('CUSTOMER');
        $context->method('getCustomer')->willReturn($customer);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(
            new EntitySearchResult('order', 1, new OrderCollection([$order]), null, new Criteria(), $context->getContext())
        );

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('add');

        $controller = $this->getMockBuilder(HipayCancelController::class)
            ->setConstructorArgs([
                $repository,
                $cartService,
                $this->createMock(LineItemFactoryRegistry::class),
                $this->createMock(PromotionItemBuilder::class),
            ])
            ->onlyMethods(['redirectToRoute'])
            ->getMock();
        $controller->expects($this->once())
            ->method('redirectToRoute')
            ->with('frontend.account.edit-order.page')
            ->willReturn(new RedirectResponse('/edit'));

        $controller->cancel(self::ORDER_ID, $context);
    }

    public function testCartIsRefilledWithProductsAndPromotions()
    {
        $order = $this->getCancelledTwintOrder();
        $order->setLineItems(new OrderLineItemCollection([
            $this->getLineItem('1', LineItem::PRODUCT_LINE_ITEM_TYPE, 'PRODUCT', 3),
            $this->getLineItem('2', LineItem::PROMOTION_LINE_ITEM_TYPE, null, 1, ['code' => 'SAVE10']),
            $this->getLineItem('3', LineItem::CUSTOM_LINE_ITEM_TYPE, null, 1),
        ]));

        $product = new LineItem('PRODUCT', LineItem::PRODUCT_LINE_ITEM_TYPE, 'PRODUCT', 3);
        $promotion = new LineItem('PROMO', LineItem::PROMOTION_LINE_ITEM_TYPE, 'SAVE10');

        $factory = $this->createMock(LineItemFactoryRegistry::class);
        $factory->expects($this->once())->method('create')
            ->with($this->callback(fn(array $data) => $data['referencedId'] === 'PRODUCT' && $data['quantity'] === 3))
            ->willReturn($product);

        $promotionBuilder = $this->createMock(PromotionItemBuilder::class);
        $promotionBuilder->expects($this->once())->method('buildPlaceholderItem')->with('SAVE10')->willReturn($promotion);

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn(new Cart('token'));
        $cartService->expects($this->once())->method('add')
            ->with($this->isInstanceOf(Cart::class), [$product, $promotion]);

        $controller = $this->getController($order, $cartService, $factory, $promotionBuilder);
        $controller->expects($this->once())
            ->method('redirectToRoute')
            ->with('frontend.checkout.confirm.page')
            ->willReturn(new RedirectResponse('/checkout/confirm'));

        $controller->cancel(self::ORDER_ID, $this->getCustomerContext());
    }

    public function testCartIsNotTouchedWhenItAlreadyHasItems()
    {
        $order = $this->getCancelledTwintOrder();
        $order->setLineItems(new OrderLineItemCollection([
            $this->getLineItem('1', LineItem::PRODUCT_LINE_ITEM_TYPE, 'PRODUCT', 1),
        ]));

        $cart = new Cart('token');
        $cart->add(new LineItem('X', LineItem::PRODUCT_LINE_ITEM_TYPE));

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($cart);
        $cartService->expects($this->never())->method('add');

        $controller = $this->getController($order, $cartService);
        $controller->expects($this->once())
            ->method('redirectToRoute')
            ->with('frontend.checkout.confirm.page')
            ->willReturn(new RedirectResponse('/checkout/confirm'));

        $controller->cancel(self::ORDER_ID, $this->getCustomerContext());
    }

    private function getCancelledTwintOrder(): OrderEntity
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setHandlerIdentifier(Twint::class);
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName('cancelled');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('TRANSACTION');
        $transaction->setPaymentMethod($paymentMethod);
        $transaction->setStateMachineState($stateEntity);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        return $order;
    }

    private function getLineItem(string $id, string $type, ?string $referencedId, int $quantity, array $payload = []): OrderLineItemEntity
    {
        $item = new OrderLineItemEntity();
        $item->setId($id);
        $item->setType($type);
        $item->setReferencedId($referencedId);
        $item->setQuantity($quantity);
        $item->setPayload($payload);

        return $item;
    }

    private function getCustomerContext(): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $customer = new CustomerEntity();
        $customer->setId('CUSTOMER');
        $context->method('getCustomer')->willReturn($customer);

        return $context;
    }

    private function getController(
        OrderEntity $order,
        CartService $cartService,
        ?LineItemFactoryRegistry $factory = null,
        ?PromotionItemBuilder $promotionBuilder = null
    ): HipayCancelController&\PHPUnit\Framework\MockObject\MockObject {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(
            new EntitySearchResult('order', 1, new OrderCollection([$order]), null, new Criteria(), $this->createMock(SalesChannelContext::class)->getContext())
        );

        $controller = $this->getMockBuilder(HipayCancelController::class)
            ->setConstructorArgs([
                $repository,
                $cartService,
                $factory ?? $this->createMock(LineItemFactoryRegistry::class),
                $promotionBuilder ?? $this->createMock(PromotionItemBuilder::class),
            ])
            ->onlyMethods(['redirectToRoute', 'addFlash', 'trans'])
            ->getMock();
        $controller->method('trans')->willReturn('cancelled');

        return $controller;
    }
}

<?php

namespace HiPay\Payment\Controller;

use HiPay\Payment\PaymentMethod\PaymentMethodInterface;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\Cart\PromotionItemBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['storefront']])]
class HipayCancelController extends StorefrontController
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private EntityRepository $orderRepository,
        private CartService $cartService,
        private LineItemFactoryRegistry $lineItemFactory,
        private PromotionItemBuilder $promotionItemBuilder
    ) {}

    #[Route(
        path: '/hipay/cancel/{orderId}',
        name: 'frontend.hipay.cancel',
        requirements: ['orderId' => '[0-9a-f]{32}'],
        options: ['seo' => false],
        methods: ['GET'],
        defaults: ['_noStore' => true]
    )]
    public function cancel(string $orderId, SalesChannelContext $context): Response
    {
        $order = $this->loadCancelledOrder($orderId, $context);

        if ($order === null) {
            return $this->redirectToRoute('frontend.account.edit-order.page', ['orderId' => $orderId]);
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);

        if ($cart->getLineItems()->count() === 0 && $items = $this->buildLineItems($order, $context)) {
            $this->cartService->add($cart, $items, $context);
        }

        $this->addFlash(self::DANGER, $this->trans('hipay.payment.cancelled'));

        return $this->redirectToRoute('frontend.checkout.confirm.page');
    }

    private function loadCancelledOrder(string $orderId, SalesChannelContext $context): ?OrderEntity
    {
        $customer = $context->getCustomer();

        if ($customer === null) {
            return null;
        }

        $criteria = (new Criteria([$orderId]))
            ->addFilter(new EqualsFilter('orderCustomer.customerId', $customer->getId()))
            ->addAssociations(['lineItems', 'transactions.paymentMethod', 'transactions.stateMachineState']);
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));

        $order = $this->orderRepository->search($criteria, $context->getContext())->first();

        if (!$order instanceof OrderEntity) {
            return null;
        }

        $transaction = $order->getTransactions()?->last();
        $handler = (string) $transaction?->getPaymentMethod()?->getHandlerIdentifier();

        if (
            $transaction?->getStateMachineState()?->getTechnicalName() !== OrderTransactionStates::STATE_CANCELLED
            || !is_a($handler, PaymentMethodInterface::class, true)
            || !$handler::usesDistinctReturnStates()
        ) {
            return null;
        }

        return $order;
    }

    /**
     * @return list<LineItem>
     */
    private function buildLineItems(OrderEntity $order, SalesChannelContext $context): array
    {
        $items = [];

        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE && $lineItem->getReferencedId()) {
                $items[] = $this->lineItemFactory->create([
                    'id' => $lineItem->getReferencedId(),
                    'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                    'referencedId' => $lineItem->getReferencedId(),
                    'quantity' => $lineItem->getQuantity(),
                ], $context);
            } elseif ($lineItem->getType() === LineItem::PROMOTION_LINE_ITEM_TYPE && !empty($lineItem->getPayload()['code'])) {
                $items[] = $this->promotionItemBuilder->buildPlaceholderItem($lineItem->getPayload()['code']);
            }
        }

        return $items;
    }
}

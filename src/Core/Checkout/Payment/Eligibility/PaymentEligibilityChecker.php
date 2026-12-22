<?php

namespace HiPay\Payment\Core\Checkout\Payment\Eligibility;

use HiPay\Payment\PaymentMethod\PaymentMethodInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Order\IdStruct;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class PaymentEligibilityChecker
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(private EntityRepository $orderRepository) {}

    public function isCheckedInCode(string $handlerIdentifier): bool
    {
        return is_a($handlerIdentifier, PaymentMethodInterface::class, true)
            && !$handlerIdentifier::hasDefaultAvailabilityRule();
    }

    public function isEligible(string $handlerIdentifier, SalesChannelContext $context, Cart $cart): bool
    {
        if (!$this->isCheckedInCode($handlerIdentifier)) {
            return true;
        }

        // The amount of an empty cart is not meaningful yet
        $amount = $cart->getLineItems()->count() > 0 ? $cart->getPrice()->getTotalPrice() : null;

        return $handlerIdentifier::isEligible(
            $context->getCurrency()->getIsoCode(),
            $this->getBillingCountry($context, $cart),
            $amount
        );
    }

    private function getBillingCountry(SalesChannelContext $context, Cart $cart): ?string
    {
        $originalOrder = $cart->getExtensionOfType(OrderConverter::ORIGINAL_ID, IdStruct::class);
        if ($originalOrder !== null) {
            $criteria = (new Criteria([$originalOrder->getId()]))
                ->addAssociation('billingAddress.country');

            $order = $this->orderRepository->search($criteria, $context->getContext())->first();

            if ($order instanceof OrderEntity) {
                return $order->getBillingAddress()?->getCountry()?->getIso();
            }
        }

        $billingAddress = $context->getCustomer()?->getActiveBillingAddress();

        return $billingAddress
            ? $billingAddress->getCountry()?->getIso()
            : $context->getShippingLocation()->getCountry()->getIso();
    }
}

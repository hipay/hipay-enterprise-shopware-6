<?php

namespace HiPay\Payment\Core\Checkout\Payment\Eligibility;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartValidatorInterface;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Payment\Cart\Error\PaymentMethodBlockedError;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class PaymentEligibilityValidator implements CartValidatorInterface
{
    public function __construct(private PaymentEligibilityChecker $eligibilityChecker) {}

    public function validate(Cart $cart, ErrorCollection $errors, SalesChannelContext $context): void
    {
        $paymentMethod = $context->getPaymentMethod();

        if (
            $cart->getLineItems()->count() === 0
            || $this->eligibilityChecker->isEligible($paymentMethod->getHandlerIdentifier(), $context, $cart)
        ) {
            return;
        }

        $errors->add(
            new PaymentMethodBlockedError(
                id: $paymentMethod->getId(),
                name: (string) $paymentMethod->getTranslation('name'),
                reason: 'not allowed',
            )
        );
    }
}

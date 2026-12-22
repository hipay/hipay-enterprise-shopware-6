<?php

namespace HiPay\Payment\Core\Checkout\Payment\Eligibility;

use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

class EligiblePaymentMethodRoute extends AbstractPaymentMethodRoute
{
    public function __construct(
        private AbstractPaymentMethodRoute $decorated,
        private PaymentEligibilityChecker $eligibilityChecker,
        private CartService $cartService
    ) {}

    public function getDecorated(): AbstractPaymentMethodRoute
    {
        return $this->decorated;
    }

    public function load(Request $request, SalesChannelContext $context, Criteria $criteria): PaymentMethodRouteResponse
    {
        $response = $this->decorated->load($request, $context, $criteria);
        $paymentMethods = $response->getPaymentMethods();

        $toCheck = $paymentMethods->filter(
            fn(PaymentMethodEntity $method) => $this->eligibilityChecker->isCheckedInCode($method->getHandlerIdentifier())
        );

        if ($toCheck->count() === 0) {
            return $response;
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);

        foreach ($toCheck as $method) {
            if (!$this->eligibilityChecker->isEligible($method->getHandlerIdentifier(), $context, $cart)) {
                $paymentMethods->remove($method->getId());
            }
        }

        return $response;
    }
}

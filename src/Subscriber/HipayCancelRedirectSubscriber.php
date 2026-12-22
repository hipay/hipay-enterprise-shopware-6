<?php

namespace HiPay\Payment\Subscriber;

use HiPay\Payment\PaymentMethod\AbstractPaymentMethod;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Payment\PaymentException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class HipayCancelRedirectSubscriber implements EventSubscriberInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (
            $request->attributes->get('_route') !== 'payment.finalize.transaction'
            || $request->query->get('return') !== AbstractPaymentMethod::RETURN_CANCEL
            || !$response instanceof RedirectResponse
            || !str_contains($response->getTargetUrl(), 'error-code=' . PaymentException::PAYMENT_CUSTOMER_CANCELED_EXTERNAL)
        ) {
            return;
        }

        $targetUrl = preg_replace(
            '#/account/order/edit/([0-9a-f]{32})\?.*$#',
            '/hipay/cancel/$1',
            $response->getTargetUrl()
        );

        if ($targetUrl === null || $targetUrl === $response->getTargetUrl()) {
            $this->logger->warning('HiPay cancel redirect not applied, unexpected Shopware URL', [
                'url' => $response->getTargetUrl(),
            ]);

            return;
        }

        $response->setTargetUrl($targetUrl);
    }
}

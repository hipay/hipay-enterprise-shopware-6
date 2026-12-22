<?php

namespace HiPay\Payment\Subscriber;

use HiPay\Payment\HiPayPayments;
use HiPay\Payment\PaymentMethod\Alma3X;
use HiPay\Payment\PaymentMethod\Alma4X;
use HiPay\Payment\PaymentMethod\ApplePay;
use HiPay\Payment\PaymentMethod\BancomatPay;
use HiPay\Payment\PaymentMethod\Bancontact;
use HiPay\Payment\PaymentMethod\Bizum;
use HiPay\Payment\PaymentMethod\CreditCard;
use HiPay\Payment\PaymentMethod\Giropay;
use HiPay\Payment\PaymentMethod\GooglePay;
use HiPay\Payment\PaymentMethod\Ideal;
use HiPay\Payment\PaymentMethod\Klarna;
use HiPay\Payment\PaymentMethod\Mbway;
use HiPay\Payment\PaymentMethod\Multibanco;
use HiPay\Payment\PaymentMethod\Mybank;
use HiPay\Payment\PaymentMethod\Paypal;
use HiPay\Payment\PaymentMethod\Przelewy24;
use HiPay\Payment\PaymentMethod\SepaDirectDebit;
use HiPay\Payment\PaymentMethod\Sofort;
use HiPay\Payment\PaymentMethod\Twint;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntitySearchResultLoadedEvent;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

class HipayPaymentMethodsLoadedSubscriber implements EventSubscriberInterface
{

    private const HIPAY_TEST_ENVIRONMENT = "Stage";
    private const HIPAY_LIVE_ENVIRONMENT = "Production";
    private const HIPAY_PAYMENT_METHODS = [
        Alma3X::class,
        Alma4X::class,
        ApplePay::class,
        BancomatPay::class,
        Bancontact::class,
        Bizum::class,
        CreditCard::class,
        Giropay::class,
        GooglePay::class,
        Ideal::class,
        Klarna::class,
        Paypal::class,
        Mbway::class,
        Multibanco::class,
        Mybank::class,
        Przelewy24::class,
        SepaDirectDebit::class,
        Sofort::class,
        Twint::class,
    ];

    public function __construct(
        private KernelPluginLoader $kernelPluginLoader,
        private SystemConfigService $systemConfigService,
        private RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            "payment_method.search.result.loaded" => 'onHipayPaymentMethodsLoaded',
        ];
    }

    /**
     * @param EntitySearchResultLoadedEvent<PaymentMethodCollection> $event
     */
    public function onHipayPaymentMethodsLoaded(EntitySearchResultLoadedEvent $event): void
    {
        $pluginData = $this->kernelPluginLoader->getPluginInstance('HiPay\Payment\HiPayPayments');

        if($pluginData === null) {
            return;
        }

        if(!$pluginData->isActive()) {
            return;
        }

        $paymentMethods = $event->getResult()->getEntities();

        if($this->isAndroidDevice()) {
            foreach ($paymentMethods as $key => $paymentMethod) {
                if($paymentMethod->getHandlerIdentifier() === ApplePay::class) {
                    $paymentMethods->remove($key);
                }
            }
        }

        $env = $this->systemConfigService->get("HiPayPayments.config.environment");
        $removeHiPayPaymentMethods = $env === null;

        if($env === self::HIPAY_LIVE_ENVIRONMENT) {
            $privateLogin = $this->systemConfigService->get('HiPayPayments.config.privateLoginProduction');
            $privatePassword = $this->systemConfigService->get('HiPayPayments.config.privatePasswordProduction');
            $publicLogin = $this->systemConfigService->get('HiPayPayments.config.publicLoginProduction');
            $publicPassword = $this->systemConfigService->get('HiPayPayments.config.publicPasswordProduction');
            $passphrase = $this->systemConfigService->get('HiPayPayments.config.passphraseProduction');
            $hash = $this->systemConfigService->get('HiPayPayments.config.hashProduction');
        }

        if($env === self::HIPAY_TEST_ENVIRONMENT) {
            $privateLogin = $this->systemConfigService->get('HiPayPayments.config.privateLoginStage');
            $privatePassword = $this->systemConfigService->get('HiPayPayments.config.privatePasswordStage');
            $publicLogin = $this->systemConfigService->get('HiPayPayments.config.publicLoginStage');
            $publicPassword = $this->systemConfigService->get('HiPayPayments.config.publicPasswordStage');
            $passphrase = $this->systemConfigService->get('HiPayPayments.config.passphraseStage');
            $hash = $this->systemConfigService->get('HiPayPayments.config.hashStage');
        }

        $removeHiPayPaymentMethods = $removeHiPayPaymentMethods ||
            empty($privateLogin) ||
            empty($privatePassword) ||
            empty($publicLogin) ||
            empty($publicPassword) ||
            empty($passphrase) ||
            empty($hash);

        if(!$removeHiPayPaymentMethods) {
            return;
        }

        foreach ($paymentMethods as $key => $paymentMethod) {
            if(in_array($paymentMethod->getHandlerIdentifier(), self::HIPAY_PAYMENT_METHODS)) {
                $paymentMethods->remove($key);
            }
        }
    }

    private function isAndroidDevice(): bool
    {
        $userAgent = $this->requestStack->getCurrentRequest()?->headers->get('User-Agent');

        return $userAgent !== null && stripos($userAgent, 'Android') !== false;
    }
}
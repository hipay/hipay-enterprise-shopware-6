<?php

namespace HiPay\Payment\Tests\Unit\PaymentMethod;

use HiPay\Payment\Exception\PaymentDeclinedException;
use HiPay\Payment\PaymentMethod\Twint;
use HiPay\Payment\Tests\Tools\PaymentMethodMockTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\Request;

class TwintTest extends TestCase
{
    use PaymentMethodMockTrait;

    private const ELIGIBLE_ORDER = [
        'order' => [
            'amount_total' => 15.0,
            'currency' => ['iso_code' => 'CHF'],
            'billing' => ['country' => ['iso' => 'CH']],
        ],
    ];

    public function testhydrateFields()
    {
        $orderRequest = $this->getHostedFiledsOrderRequest(Twint::class, null, null, [], self::ELIGIBLE_ORDER);

        $this->assertStringEndsWith('&return=declined', $orderRequest->decline_url);
        $this->assertStringEndsWith('&return=cancel', $orderRequest->cancel_url);
        $this->assertStringEndsWith('&return=error', $orderRequest->exception_url);

        $this->assertSame(
            Twint::getProductCode(),
            $orderRequest->payment_product
        );
    }

    public function testhydratePage()
    {
        $hostedPaymentPageRequest = $this->getHostedPagePaymentRequest(Twint::class, null, self::ELIGIBLE_ORDER);

        $this->assertSame(
            Twint::getProductCode(),
            $hostedPaymentPageRequest->payment_product_list
        );
    }

    public function testCaptureIsForcedToAutomatic()
    {
        $orderRequest = $this->getHostedFiledsOrderRequest(
            Twint::class,
            null,
            null,
            [],
            self::ELIGIBLE_ORDER,
            ['captureMode' => 'manual']
        );

        $this->assertSame('Sale', $orderRequest->operation);
    }

    public static function provideEligibility(): array
    {
        return [
            'eligible' => ['CHF', 'CH', 15.00, true],
            'minimum amount' => ['CHF', 'CH', 0.01, true],
            'zero amount' => ['CHF', 'CH', 0.00, false],
            'wrong currency' => ['USD', 'CH', 25.00, false],
            'wrong country' => ['CHF', 'US', 10.00, false],
            'unknown country' => ['CHF', null, 10.00, false],
        ];
    }

    #[DataProvider('provideEligibility')]
    public function testEligibility(string $currency, ?string $country, float $amount, bool $expected)
    {
        $this->assertSame($expected, Twint::isEligible($currency, $country, $amount));
    }

    public function testEligibilityWithoutAmountAndRounding()
    {
        $this->assertTrue(Twint::isEligible('CHF', 'CH', null));
        $this->assertFalse(Twint::isEligible('CHF', 'CH', 0.004));
        $this->assertTrue(Twint::isEligible('CHF', 'CH', 0.005));
        $this->assertFalse(Twint::isEligible('chf', 'CH', 10.0));
        $this->assertFalse(Twint::isEligible('CHF', 'ch', 10.0));
    }

    public function testIneligibleOrderIsRefused()
    {
        $this->expectException(PaymentException::class);

        $this->getHostedFiledsOrderRequest(
            Twint::class,
            null,
            null,
            [],
            ['order' => ['amount_total' => 15.0, 'currency' => ['iso_code' => 'EUR'], 'billing' => ['country' => ['iso' => 'CH']]]]
        );
    }

    public static function provideFinalizeReturn(): array
    {
        return [
            ['cancel', PaymentException::PAYMENT_CUSTOMER_CANCELED_EXTERNAL],
            ['declined', PaymentDeclinedException::ERROR_CODE],
            ['error', PaymentException::PAYMENT_ASYNC_FINALIZE_INTERRUPTED],
        ];
    }

    #[DataProvider('provideFinalizeReturn')]
    public function testFinalizeReturn(string $return, string $errorCode)
    {
        $request = new Request(['return' => $return]);
        $paymentMethod = $this->getPaymentMethod(Twint::class, [], [], $request);

        try {
            $paymentMethod->finalize($request, new PaymentTransactionStruct('TRANSACTION', 'URL'), $this->createMock(Context::class));
            $this->fail('The return state must interrupt the payment');
        } catch (PaymentException $e) {
            $this->assertSame($errorCode, $e->getErrorCode());
        }
    }

    public function testStatic()
    {
        $this->assertEquals(
            [],
            Twint::addDefaultCustomFields()
        );

        $this->assertEquals(
            ['haveHostedFields' => false, 'allowPartialCapture' => false, 'allowPartialRefund' => true, 'forceHostedFields' => false],
            Twint::getConfig()
        );

        $this->assertEquals(
            130,
            Twint::getPosition()
        );

        $this->assertEquals(
            'hipay-twint',
            Twint::getTechnicalName()
        );

        $this->assertSame(
            [
                'en-GB' => 'Pay your order with Twint',
                'de-DE' => 'Bezahlen Sie Ihre Bestellung mit Twint',
                'fr-FR' => 'Payez votre commande avec Twint',
                'it-IT' => 'Paga il tuo ordine con Twint',
                'fo-FO' => null,
            ],
            [
                'en-GB' => Twint::getDescription('en-GB'),
                'de-DE' => Twint::getDescription('de-DE'),
                'fr-FR' => Twint::getDescription('fr-FR'),
                'it-IT' => Twint::getDescription('it-IT'),
                'fo-FO' => Twint::getDescription('fo-FO'),
            ]
        );

        $this->assertSame(
            [
                'en-GB' => 'Twint',
                'fo-FO' => null,
            ],
            [
                'en-GB' => Twint::getName('en-GB'),
                'fo-FO' => Twint::getName('fo-FO'),
            ]
        );

        $this->assertSame('twint.svg', Twint::getImage());
        $this->assertSame(['CH'], Twint::getCountries());
        $this->assertSame(['CHF'], Twint::getCurrencies());
        $this->assertSame(0.01, Twint::getMinAmount());
        $this->assertFalse(Twint::hasDefaultAvailabilityRule());
        $this->assertFalse(Twint::isActiveByDefault());
    }
}

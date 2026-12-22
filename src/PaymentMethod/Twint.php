<?php

namespace HiPay\Payment\PaymentMethod;

use HiPay\Fullservice\Data\PaymentProduct;

/**
 * Twint payment Methods.
 */
class Twint extends AbstractPaymentMethod
{
    /** {@inheritDoc} */
    protected const PAYMENT_CODE = 'twint';

    /** {@inheritDoc} */
    protected const PAYMENT_POSITION = 130;

    /** {@inheritDoc} */
    protected const PAYMENT_IMAGE = 'twint.svg';

    protected static PaymentProduct $paymentConfig;

    public static function getName(string $lang): ?string
    {
        $names = [
            'en-GB' => 'Twint',
            'de-DE' => 'Twint',
            'fr-FR' => 'Twint',
            'it-IT' => 'Twint',
        ];

        return $names[$lang] ?? null;
    }

    public static function getDescription(string $lang): ?string
    {
        $descriptions = [
            'en-GB' => 'Pay your order with Twint',
            'de-DE' => 'Bezahlen Sie Ihre Bestellung mit Twint',
            'fr-FR' => 'Payez votre commande avec Twint',
            'it-IT' => 'Paga il tuo ordine con Twint',
        ];

        return $descriptions[$lang] ?? null;
    }

    public static function getCurrencies(): ?array
    {
        return ['CHF'];
    }

    public static function getCountries(): ?array
    {
        return ['CH'];
    }

    public static function getMinAmount(): ?float
    {
        return 0.01;
    }

    public static function hasDefaultAvailabilityRule(): bool
    {
        return false;
    }

    public static function isActiveByDefault(): bool
    {
        return false;
    }

    public static function usesDistinctReturnStates(): bool
    {
        return true;
    }

    protected static function forceCaptureAuto(): bool
    {
        return true;
    }

    protected static function usesPendingPage(): bool
    {
        return true;
    }
}

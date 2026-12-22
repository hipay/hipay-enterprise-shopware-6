<?php

namespace HiPay\Payment\Exception;

use Shopware\Core\Checkout\Payment\PaymentException;
use Symfony\Component\HttpFoundation\Response;

class PaymentDeclinedException extends PaymentException
{
    public const ERROR_CODE = 'HIPAY__PAYMENT_DECLINED';

    public function __construct(string $orderTransactionId)
    {
        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            self::ERROR_CODE,
            'The payment of the transaction {{ orderTransactionId }} has been declined',
            ['orderTransactionId' => $orderTransactionId]
        );
    }
}

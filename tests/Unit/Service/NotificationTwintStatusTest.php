<?php

namespace HiPay\Payment\Tests\Unit\Service;

use HiPay\Fullservice\Enum\Transaction\TransactionStatus;
use HiPay\Payment\Service\NotificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

class NotificationTwintStatusTest extends TestCase
{
    public static function provideExpiredStatus(): array
    {
        return [
            'twint expiry cancels' => ['twint', NotificationService::CANCELLED],
            'other methods fail' => ['paypal', NotificationService::FAILED],
        ];
    }

    #[DataProvider('provideExpiredStatus')]
    public function testExpiredStatus(string $product, int $expected)
    {
        $service = (new \ReflectionClass(NotificationService::class))->newInstanceWithoutConstructor();
        $getStatus = new \ReflectionMethod(NotificationService::class, 'getStatus');

        $this->assertSame(
            $expected,
            $getStatus->invoke($service, TransactionStatus::EXPIRED, new InputBag(['payment_product' => $product]))
        );
    }
}

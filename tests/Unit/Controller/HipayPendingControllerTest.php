<?php

namespace HiPay\Payment\Tests\Unit\Controller;

use HiPay\Fullservice\Enum\Transaction\TransactionState;
use HiPay\Fullservice\Enum\Transaction\TransactionStatus;
use HiPay\Fullservice\Gateway\Client\GatewayClient;
use HiPay\Payment\PaymentMethod\Paypal;
use HiPay\Payment\PaymentMethod\Twint;
use HiPay\Payment\Service\HiPayHttpClientService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use HiPay\Fullservice\Gateway\Model\Transaction;
use HiPay\Payment\Controller\HipayPendingController;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HipayPendingControllerTest extends TestCase
{
    public function testResolveStatusWithoutTransaction()
    {
        $this->assertSame(HipayPendingController::STATUS_PENDING, HipayPendingController::resolveStatus(null));
    }

    /**
     * @dataProvider statesProvider
     */
    public function testResolveStatus(string $state, string $expected)
    {
        /** @var Transaction&MockObject */
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getState')->willReturn($state);
        $transaction->method('getStatus')->willReturn(0);

        $this->assertSame($expected, HipayPendingController::resolveStatus($transaction));
    }

    /**
     * @dataProvider orderingProvider
     */
    public function testResolveStatusFromTransactionsIgnoresOrdering(array $states, string $expected)
    {
        $transactions = array_map(function (string $state) {
            /** @var Transaction&MockObject */
            $transaction = $this->createMock(Transaction::class);
            $transaction->method('getState')->willReturn($state);
            $transaction->method('getStatus')->willReturn(0);

            return $transaction;
        }, $states);

        $this->assertSame($expected, HipayPendingController::resolveStatusFromTransactions($transactions));
        $this->assertSame($expected, HipayPendingController::resolveStatusFromTransactions(array_reverse($transactions)));
    }

    private function transaction(string $state, int $status): Transaction
    {
        /** @var Transaction&MockObject */
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getState')->willReturn($state);
        $transaction->method('getStatus')->willReturn($status);

        return $transaction;
    }

    public function testResolveReturnFromTransactions()
    {
        $declined = $this->transaction(TransactionState::DECLINED, TransactionStatus::REFUSED);

        $this->assertSame('cancel', HipayPendingController::resolveReturnFromTransactions([
            $declined,
            $this->transaction(TransactionState::DECLINED, TransactionStatus::CANCELLED),
        ]));
        $this->assertSame('cancel', HipayPendingController::resolveReturnFromTransactions([
            $this->transaction(TransactionState::DECLINED, TransactionStatus::EXPIRED),
        ]));
        $this->assertSame('declined', HipayPendingController::resolveReturnFromTransactions([$declined, new \stdClass()]));
        $this->assertSame('declined', HipayPendingController::resolveReturnFromTransactions([]));
    }

    public static function statusProvider(): array
    {
        return [
            'twint cancelled' => [Twint::class, TransactionStatus::CANCELLED, ['status' => 'failed', 'return' => 'cancel']],
            'twint refused' => [Twint::class, TransactionStatus::REFUSED, ['status' => 'failed', 'return' => 'declined']],
            'other method' => [Paypal::class, TransactionStatus::CANCELLED, ['status' => 'failed']],
            'twint not failed' => [Twint::class, 0, ['status' => 'pending']],
        ];
    }

    /**
     * @dataProvider statusProvider
     */
    public function testStatusAddsReturnForDistinctStates(string $handler, int $status, array $expected)
    {
        $state = $status === 0 ? TransactionState::PENDING : TransactionState::DECLINED;

        $client = $this->createMock(GatewayClient::class);
        $client->method('requestOrderTransactionInformation')->willReturn([$this->transaction($state, $status)]);
        $clientService = $this->createMock(HiPayHttpClientService::class);
        $clientService->method('getConfiguredClient')->willReturn($client);

        $order = new OrderEntity();
        $order->setOrderNumber('10001');
        $method = new PaymentMethodEntity();
        $method->setHandlerIdentifier($handler);
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('abc');
        $orderTransaction->setOrder($order);
        $orderTransaction->setPaymentMethod($method);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(
            new EntitySearchResult('order_transaction', 1, new OrderTransactionCollection([$orderTransaction]), null, new Criteria(), Context::createDefaultContext())
        );

        $controller = new HipayPendingController($clientService, $repository, $this->createMock(LoggerInterface::class));
        $response = $controller->status('abc', $this->createMock(SalesChannelContext::class));

        $this->assertSame($expected, json_decode($response->getContent(), true));
    }

    public static function orderingProvider(): array
    {
        return [
            'none' => [[], HipayPendingController::STATUS_PENDING],
            'pending then completed' => [[TransactionState::PENDING, TransactionState::COMPLETED], HipayPendingController::STATUS_SUCCESS],
            'only pending' => [[TransactionState::PENDING], HipayPendingController::STATUS_PENDING],
            'pending then declined' => [[TransactionState::PENDING, TransactionState::DECLINED], HipayPendingController::STATUS_FAILED],
        ];
    }

    public static function statesProvider(): array
    {
        return [
            [TransactionState::COMPLETED, HipayPendingController::STATUS_SUCCESS],
            [TransactionState::PENDING, HipayPendingController::STATUS_PENDING],
            [TransactionState::FORWARDING, HipayPendingController::STATUS_PENDING],
            [TransactionState::DECLINED, HipayPendingController::STATUS_FAILED],
            [TransactionState::ERROR, HipayPendingController::STATUS_FAILED],
        ];
    }
}

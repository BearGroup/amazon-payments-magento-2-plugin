<?php
/**
 * Copyright © Amazon.com, Inc. or its affiliates. All Rights Reserved.
 *
 * Licensed under the Apache License, Version 2.0 (the "License").
 * You may not use this file except in compliance with the License.
 * A copy of the License is located at
 *
 *  http://aws.amazon.com/apache2.0
 *
 * or in the "license" file accompanying this file. This file is distributed
 * on an "AS IS" BASIS, WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either
 * express or implied. See the License for the specific language governing
 * permissions and limitations under the License.
 */
namespace Amazon\Pay\Test\Unit\Cron;

use Amazon\Pay\Cron\CleanUpIncompleteSessions;
use Amazon\Pay\Helper\Transaction as TransactionHelper;
use Amazon\Pay\Logger\Logger;
use Amazon\Pay\Model\Adapter\AmazonPayAdapter;
use Amazon\Pay\Model\AsyncManagement\Charge as AsyncCharge;
use Amazon\Pay\Model\CheckoutSessionManagement;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Handling of the session states by the cleanup job
 */
class CleanUpIncompleteSessionsTest extends TestCase
{
    private const DAY = 86400;

    /** @var TransactionHelper|MockObject */
    private $transactionHelper;

    /** @var AmazonPayAdapter|MockObject */
    private $adapter;

    /** @var CheckoutSessionManagement|MockObject */
    private $management;

    /** @var CleanUpIncompleteSessions */
    private $job;

    protected function setUp(): void
    {
        $this->transactionHelper = $this->createMock(TransactionHelper::class);
        $this->adapter = $this->createMock(AmazonPayAdapter::class);
        $this->management = $this->createMock(CheckoutSessionManagement::class);
        $this->job = new CleanUpIncompleteSessions(
            $this->transactionHelper,
            $this->createMock(Logger::class),
            $this->adapter,
            $this->management,
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(AsyncCharge::class)
        );
    }

    /**
     * @dataProvider orderAgeProvider
     */
    #[DataProvider('orderAgeProvider')]
    public function testCompletedSessionIsRecoveredUpToTheAgeLimit($age, $calls)
    {
        $session = $this->session('Completed');
        $this->transactionHelper->method('getIncomplete')->willReturn([$this->row(1, $age)]);
        $this->adapter->method('getCheckoutSession')->willReturn($session);
        $this->management->expects($this->exactly($calls))->method('recoverCompletedSession')
            ->with($session, 'session-1', 1)->willReturn(true);
        $this->management->expects($this->never())->method('completeCheckoutSession');
        $this->management->expects($this->never())->method('cancelOrder');

        $this->job->execute();
    }

    public static function orderAgeProvider(): array
    {
        return [
            'recent' => [3600, 1],
            'just below the limit' => [7 * self::DAY - 3600, 1],
            'just above the limit' => [7 * self::DAY + 3600, 0],
        ];
    }

    public function testOpenSessionIsCompleted()
    {
        $this->transactionHelper->method('getIncomplete')->willReturn([$this->row(1, 30 * self::DAY)]);
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Open'));
        $this->management->expects($this->once())->method('completeCheckoutSession')->with('session-1', null, 1);
        $this->management->expects($this->never())->method('recoverCompletedSession');

        $this->job->execute();
    }

    public function testNextOrderIsProcessedAfterAnError()
    {
        $this->transactionHelper->method('getIncomplete')->willReturn([$this->row(1, 3600), $this->row(2, 3600)]);
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Completed'));
        $orders = [];
        $this->management->method('recoverCompletedSession')->willReturnCallback(
            function ($session, $sessionId, $orderId) use (&$orders) {
                $orders[] = $orderId;
                if ($orderId === 1) {
                    throw new \RuntimeException('failure');
                }
                return true;
            }
        );

        $this->job->execute();
        $this->assertSame([1, 2], $orders);
    }

    private function row($orderId, $age): array
    {
        return [
            'checkout_session_id' => 'session-' . $orderId,
            'order_id' => $orderId,
            'store_id' => 1,
            'increment_id' => '00000000' . $orderId,
            'transaction_id' => $orderId,
            'created_at' => gmdate('Y-m-d H:i:s', time() - $age),
        ];
    }

    private function session($state): array
    {
        return ['status' => 200, 'chargeId' => 'charge-1', 'statusDetails' => ['state' => $state]];
    }
}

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
namespace Amazon\Pay\Test\Unit\Model;

use Amazon\Pay\Logger\Logger;
use Amazon\Pay\Model\Adapter\AmazonPayAdapter;
use Amazon\Pay\Model\AmazonConfig;
use Amazon\Pay\Model\AsyncManagement;
use Amazon\Pay\Model\AsyncManagement\Charge as AsyncCharge;
use Amazon\Pay\Model\CheckoutSessionManagement;
use Amazon\Pay\Model\Subscription\SubscriptionManager;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\Renderer\Translate;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\SalesRule\Model\Coupon\UpdateCouponUsages;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Completion of an Amazon checkout session: one request at a time, and a repeated request keeps the order
 */
class CheckoutSessionManagementCompleteTest extends TestCase
{
    private const SESSION_ID = 'session-1';
    private const CHARGE_ID = 'S00-0000000-0000000-C000000';
    private const CHARGE_PERMISSION_ID = 'S00-0000000-0000000';
    private const ORDER_ID = 10;
    private const INCREMENT_ID = '000000010';
    private const PENDING_MESSAGE = 'Amazon Pay is still processing your payment. '
        . 'Please check your orders or contact us before you place the order again.';

    /** @var CheckoutSessionManagement */
    private $management;

    /** @var AmazonPayAdapter|MockObject */
    private $adapter;

    /** @var LockManagerInterface|MockObject */
    private $lockManager;

    /** @var AsyncManagement|MockObject */
    private $asyncManagement;

    /** @var CheckoutSession|MockObject */
    private $checkoutSession;

    /** @var Order|MockObject */
    private $order;

    /** @var Payment|MockObject */
    private $payment;

    /** @var Transaction|MockObject */
    private $transaction;

    /** @var OrderPaymentRepositoryInterface|MockObject */
    private $paymentRepository;

    /** @var string|null the ID the transaction is stored with */
    private $storedTxnId = self::SESSION_ID;

    /** @var string */
    private $orderState = Order::STATE_PAYMENT_REVIEW;

    /** @var string */
    private $orderStatus = Order::STATE_PAYMENT_REVIEW;

    /** @var string|null */
    private $filteredTxnId;

    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepository;

    /** @var CartManagementInterface|MockObject */
    private $cartManagement;

    /** @var AmazonConfig|MockObject */
    private $amazonConfig;

    protected function setUp(): void
    {
        $this->cartManagement = $this->createMock(CartManagementInterface::class);
        $this->amazonConfig = $this->createMock(AmazonConfig::class);
        $this->adapter = $this->createMock(AmazonPayAdapter::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->asyncManagement = $this->createMock(AsyncManagement::class);
        $this->paymentRepository = $this->createMock(OrderPaymentRepositoryInterface::class);
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getOrder')->willReturnCallback(function () {
            return $this->order;
        });

        $this->order = $this->createMock(Order::class);
        $this->order->method('getId')->willReturn(self::ORDER_ID);
        $this->order->method('getEntityId')->willReturn(self::ORDER_ID);
        $this->order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $this->order->method('getStoreId')->willReturn(1);
        $this->order->method('getPayment')->willReturn($this->payment);
        $this->order->method('getState')->willReturnCallback(function () {
            return $this->orderState;
        });
        $this->order->method('getAllItems')->willReturn([]);
        $this->order->method('getInvoiceCollection')->willReturnCallback(function () {
            $invoices = $this->createMock(\Magento\Sales\Model\ResourceModel\Order\Invoice\Collection::class);
            $invoices->method('getItems')->willReturn([]);
            $invoices->method('getIterator')->willReturn(new \ArrayIterator([]));
            return $invoices;
        });
        $this->order->method('getConfig')->willReturn($this->createMock(\Magento\Sales\Model\Order\Config::class));
        $this->order->method('setState')->willReturnCallback(function ($state) {
            $this->orderState = $state;
            return $this->order;
        });
        $this->order->method('setStatus')->willReturnCallback(function ($status) {
            $this->orderStatus = $status;
            return $this->order;
        });
        $this->order->method('getStatus')->willReturnCallback(function () {
            return $this->orderStatus;
        });
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderRepository->method('get')->with(self::ORDER_ID)->willReturn($this->order);

        $this->transaction = $this->createMock(Transaction::class);
        $this->transaction->method('getOrderId')->willReturn(self::ORDER_ID);
        $this->transaction->method('setTxnId')->willReturnCallback(function ($id) {
            $this->storedTxnId = $id;
            return $this->transaction;
        });
        $criteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $criteriaBuilder->method('addFilter')->willReturnCallback(function ($field, $value) use ($criteriaBuilder) {
            $this->filteredTxnId = $value;
            return $criteriaBuilder;
        });
        $criteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $transactionRepository = $this->createMock(TransactionRepositoryInterface::class);
        $transactionRepository->method('getList')->willReturnCallback(function () {
            $found = $this->storedTxnId !== null && $this->filteredTxnId === $this->storedTxnId;
            $list = $this->createMock(\Magento\Sales\Model\ResourceModel\Order\Payment\Transaction\Collection::class);
            $list->method('count')->willReturn($found ? 1 : 0);
            $list->method('getFirstItem')->willReturn($this->transaction);
            return $list;
        });

        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $cartRepository = $this->createMock(CartRepositoryInterface::class);
        $cartRepository->method('get')->willReturn($this->createMock(Quote::class));
        $translate = $this->createMock(Translate::class);
        $translate->method('render')->willReturnCallback(function ($source) {
            return end($source);
        });

        $this->management = $this->getMockBuilder(CheckoutSessionManagement::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->setProperties([
            'lockManager' => $this->lockManager,
            'amazonAdapter' => $this->adapter,
            'amazonConfig' => $this->amazonConfig,
            'asyncManagement' => $this->asyncManagement,
            'asyncCharge' => $this->createMock(AsyncCharge::class),
            'orderRepository' => $this->orderRepository,
            'cartManagement' => $this->cartManagement,
            'transactionRepository' => $transactionRepository,
            'searchCriteriaBuilder' => $criteriaBuilder,
            'paymentRepository' => $this->paymentRepository,
            'cartRepository' => $cartRepository,
            'magentoCheckoutSession' => $this->checkoutSession,
            'storeManager' => $storeManager,
            'subscriptionManager' => $this->createMock(SubscriptionManager::class),
            'updateCouponUsages' => $this->createMock(UpdateCouponUsages::class),
            'translationRenderer' => $translate,
            'logger' => $this->createMock(Logger::class),
        ]);
    }

    public function testRequestStopsWhileAnotherOneIsStillRunning()
    {
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->adapter->expects($this->never())->method($this->anything());
        $this->expectOrderIsKept();

        $this->assertPending($this->management->completeCheckoutSession(self::SESSION_ID));
    }

    public function testOrderOfTheSessionIsUsedWhenACartIsGiven()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete(422, 'Completed');
        $this->cartManagement->expects($this->never())->method('placeOrder');
        $this->asyncManagement->expects($this->once())->method('queuePendingAuthorization')->with(self::CHARGE_ID);

        $result = $this->management->completeCheckoutSession(self::SESSION_ID, '5');
        $this->assertTrue($result['success']);
        $this->assertSame(self::ORDER_ID, $result['order_id']);
    }

    public function testUnpaidOrderIsInPaymentReviewWhenTheChargeCannotBeQueued()
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete(422, 'Completed');
        $this->asyncManagement->method('queuePendingAuthorization')->willThrowException(new \RuntimeException('db'));

        $this->assertTrue($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
        $this->assertSame(Order::STATE_PAYMENT_REVIEW, $this->orderState);
    }

    public function testCustomStatusIsReplacedWhenTheResultIsNotKnown()
    {
        $this->orderStatus = 'custom_review';
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete(503, 'Open');

        $this->assertPending($this->management->completeCheckoutSession(self::SESSION_ID));
        $this->assertSame(Order::STATE_PAYMENT_REVIEW, $this->orderStatus);
    }

    public function testOrderIsNotCanceledWhenPaymentReviewCannotBeSaved()
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willReturn(['status' => 503]);
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Open'));
        $this->orderRepository->method('save')->willThrowException(new \RuntimeException('deadlock'));
        $this->order->expects($this->never())->method('save');
        $this->adapter->expects($this->never())->method('closeChargePermission');

        $this->assertPending($this->management->completeCheckoutSession(self::SESSION_ID));
    }

    public function testPaymentSettingsAreReadForTheStoreOfTheOrder()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willReturn($this->session('Completed'));
        $this->adapter->method('getCharge')->willReturn([
            'chargePermissionId' => self::CHARGE_PERMISSION_ID,
            'statusDetails' => ['state' => 'Authorized'],
        ]);
        $this->amazonConfig->expects($this->atLeastOnce())->method('getPaymentAction')->with('store', 1);
        $this->amazonConfig->expects($this->atLeastOnce())->method('getAuthorizationMode')->with('store', 1);
        $this->amazonConfig->expects($this->atLeastOnce())->method('isVaultEnabled')->with('store', 1);

        $result = $this->management->completeCheckoutSession(self::SESSION_ID, null, self::ORDER_ID);
        $this->assertTrue($result['success']);
    }

    /**
     * @dataProvider lockFailureProvider
     */
    #[DataProvider('lockFailureProvider')]
    public function testNothingIsChangedWhenTheLockFails($storedTxnId, $orderId, $message)
    {
        $this->storedTxnId = $storedTxnId;
        $this->lockManager->method('lock')->willThrowException(new \RuntimeException('lock storage'));
        $this->lockManager->expects($this->never())->method('unlock');
        $this->adapter->expects($this->never())->method($this->anything());
        $this->expectOrderIsKept();

        $result = $this->management->completeCheckoutSession(self::SESSION_ID, null, $orderId);
        $this->assertSame(['success' => false, 'message' => $message], $result);
    }

    public static function lockFailureProvider(): array
    {
        return [
            'placed order' => [self::SESSION_ID, null, self::PENDING_MESSAGE],
            'known order ID' => [null, self::ORDER_ID, self::PENDING_MESSAGE],
            'no order yet' => [null, null, 'Unable to complete Amazon Pay checkout.'],
        ];
    }

    public function testLockIsReleasedWhenTheCompletionThrows()
    {
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $this->order->method('getGrandTotal')->willThrowException(new \Error('failure'));

        $this->expectException(\Error::class);
        $this->management->completeCheckoutSession(self::SESSION_ID);
    }

    public function testCompletionRunsWhenTheLockIsNotAvailable()
    {
        $this->lockManager->method('lock')->willThrowException(new AlreadyExistsException(new Phrase('one lock only')));
        $this->lockManager->expects($this->never())->method('unlock');
        $this->answerComplete(422, 'Completed');
        $this->expectOrderIsKept();

        $this->assertTrue($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
    }

    /**
     * @dataProvider knownOrderProvider
     */
    #[DataProvider('knownOrderProvider')]
    public function testRepeatedRequestReturnsTheHandledOrder($cartId, $orderId)
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->storedTxnId = self::CHARGE_ID;
        $this->orderState = Order::STATE_PROCESSING;
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Completed'));
        $this->adapter->expects($this->never())->method('completeCheckoutSession');
        $this->adapter->expects($this->never())->method('captureCharge');
        $this->expectOrderIsKept();

        $this->assertSame(
            ['success' => true, 'order_id' => self::ORDER_ID, 'increment_id' => self::INCREMENT_ID],
            $this->management->completeCheckoutSession(self::SESSION_ID, $cartId, $orderId)
        );
    }

    public static function knownOrderProvider(): array
    {
        return ['browser' => [null, null], 'GraphQL' => ['5', null], 'cron' => [null, self::ORDER_ID]];
    }

    /**
     * @dataProvider errorStatusProvider
     */
    #[DataProvider('errorStatusProvider')]
    public function testChargeOfACompletedSessionIsQueued($status)
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete($status, 'Completed');
        $this->adapter->expects($this->never())->method('captureCharge');
        $this->asyncManagement->expects($this->once())->method('queuePendingAuthorization')->with(self::CHARGE_ID);
        $this->payment->expects($this->once())->method('setLastTransId')->with(self::CHARGE_ID);
        $this->payment->expects($this->once())->method('setAdditionalInformation')
            ->with('charge_permission_id', self::CHARGE_PERMISSION_ID);
        $this->expectOrderIsKept();

        $this->assertTrue($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
        $this->assertSame(self::CHARGE_ID, $this->storedTxnId);
    }

    public static function errorStatusProvider(): array
    {
        return [[409], [422], [500], [503]];
    }

    public function testChargeStaysQueuedWhenThePaymentCannotBeSaved()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->asyncManagement->expects($this->once())->method('queuePendingAuthorization')->with(self::CHARGE_ID);
        $this->answerComplete(422, 'Completed');
        $this->paymentRepository->method('save')->willThrowException(new \RuntimeException('deadlock'));
        $this->expectOrderIsKept();

        $this->assertTrue($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
        $this->assertSame(self::SESSION_ID, $this->storedTxnId);
    }

    /**
     * @dataProvider unavailableSessionProvider
     */
    #[DataProvider('unavailableSessionProvider')]
    public function testOrderIsInPaymentReviewWhenTheSessionStateIsNotAvailable($getSession)
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willReturn(['status' => 422, 'message' => 'error']);
        $this->adapter->method('getCheckoutSession')->willReturnCallback($getSession);
        $this->order->expects($this->never())->method('save');
        $this->adapter->expects($this->never())->method('closeChargePermission');

        $this->assertPending($this->management->completeCheckoutSession(self::SESSION_ID));
        $this->assertSame(Order::STATE_PAYMENT_REVIEW, $this->orderState);
    }

    /**
     * @dataProvider unknownResultProvider
     */
    #[DataProvider('unknownResultProvider')]
    public function testOrderIsInPaymentReviewWhenTheResultOfAnOpenSessionIsNotKnown($complete)
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willReturnCallback($complete);
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Open'));
        $this->order->expects($this->never())->method('save');
        $this->adapter->expects($this->never())->method('closeChargePermission');
        $this->checkoutSession->expects($this->never())->method('restoreQuote');

        $this->assertPending($this->management->completeCheckoutSession(self::SESSION_ID));
        $this->assertSame(Order::STATE_PAYMENT_REVIEW, $this->orderState);
    }

    public static function unknownResultProvider(): array
    {
        $cases = [
            'no response' => [function () {
                throw new \RuntimeException('timeout');
            }],
            'empty response' => [function () {
                return [];
            }],
        ];
        foreach ([0, 408, 425, 429, 500, 503, 504] as $status) {
            $cases['status ' . $status] = [function () use ($status) {
                return ['status' => $status];
            }];
        }
        return $cases;
    }

    public function testCanceledSessionIsFinalWithoutAResponse()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willThrowException(new \RuntimeException('timeout'));
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Canceled'));

        $this->assertFalse($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
        $this->assertSame(Order::STATE_CANCELED, $this->orderState);
    }

    /**
     * @dataProvider recoverLockProvider
     */
    #[DataProvider('recoverLockProvider')]
    public function testCompletedSessionIsRecovered($lock, $unlocks)
    {
        $this->lockManager->method('lock')->willReturnCallback($lock);
        $this->lockManager->expects($this->exactly($unlocks))->method('unlock');
        $this->asyncManagement->expects($this->once())->method('queuePendingAuthorization')->with(self::CHARGE_ID);
        $this->adapter->expects($this->never())->method('completeCheckoutSession');
        $this->expectOrderIsKept();

        $this->assertTrue($this->recover('Completed'));
        $this->assertSame(self::CHARGE_ID, $this->storedTxnId);
    }

    public static function recoverLockProvider(): array
    {
        return [
            'locked' => [function () {
                return true;
            }, 1],
            'one lock per connection' => [function () {
                throw new AlreadyExistsException(new Phrase('one lock only'));
            }, 0],
        ];
    }

    /**
     * @dataProvider notRecoveredProvider
     */
    #[DataProvider('notRecoveredProvider')]
    public function testSessionIsNotRecovered($sessionState, $isLocked, $orderState, $storedTxnId)
    {
        $this->lockManager->method('lock')->willReturn($isLocked);
        $this->orderState = $orderState;
        $this->storedTxnId = $storedTxnId;
        $this->asyncManagement->expects($this->never())->method('queuePendingAuthorization');
        $this->expectOrderIsKept();

        $this->assertFalse($this->recover($sessionState));
        $this->assertSame($storedTxnId, $this->storedTxnId);
    }

    public static function notRecoveredProvider(): array
    {
        $review = Order::STATE_PAYMENT_REVIEW;
        return [
            'session is open' => ['Open', true, $review, self::SESSION_ID],
            'another request is running' => ['Completed', false, $review, self::SESSION_ID],
            'order is canceled' => ['Completed', true, Order::STATE_CANCELED, self::SESSION_ID],
            'order is processing' => ['Completed', true, Order::STATE_PROCESSING, self::SESSION_ID],
            'payment is handled' => ['Completed', true, $review, self::CHARGE_ID],
        ];
    }

    public function testRecoveryCanBeRepeatedWhenTheChargeCannotBeQueued()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->exactly(2))->method('unlock');
        $attempts = 0;
        $this->asyncManagement->method('queuePendingAuthorization')->willReturnCallback(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('db');
            }
        });

        $this->assertFalse($this->recover('Completed'));
        $this->assertSame(self::SESSION_ID, $this->storedTxnId);
        $this->assertTrue($this->recover('Completed'));
        $this->assertSame(self::CHARGE_ID, $this->storedTxnId);
    }

    public static function unavailableSessionProvider(): array
    {
        return [
            'error response' => [function () {
                return ['status' => 503];
            }],
            'no response' => [function () {
                throw new \RuntimeException('timeout');
            }],
        ];
    }

    public function testChargeIsQueuedWhenTheCompletionHasNoResponse()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->adapter->method('completeCheckoutSession')->willThrowException(new \RuntimeException('timeout'));
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Completed'));
        $this->asyncManagement->expects($this->once())->method('queuePendingAuthorization')->with(self::CHARGE_ID);
        $this->expectOrderIsKept();

        $this->assertTrue($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
    }

    public function testTransactionIsNotRenamedWhenTheChargeCannotBeQueued()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete(422, 'Completed');
        $this->asyncManagement->method('queuePendingAuthorization')->willThrowException(new \RuntimeException('db'));
        $this->expectOrderIsKept();

        $this->management->completeCheckoutSession(self::SESSION_ID);
        $this->assertSame(self::SESSION_ID, $this->storedTxnId);
    }

    public function testCanceledOrderOfACompletedSessionIsNotASuccess()
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->storedTxnId = self::CHARGE_ID;
        $this->orderState = Order::STATE_CANCELED;
        $this->checkoutSession->method('getLastRealOrder')->willReturn(new DataObject());
        $this->adapter->method('getCheckoutSession')->willReturn($this->session('Completed'));

        $this->assertFalse($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
    }

    /**
     * @dataProvider unpaidStateProvider
     */
    #[DataProvider('unpaidStateProvider')]
    public function testOrderOfAnUnpaidSessionIsCanceled($state)
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->answerComplete(422, $state);
        $this->checkoutSession->expects($this->once())->method('restoreQuote');

        $this->assertFalse($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
        $this->assertSame(Order::STATE_CANCELED, $this->orderState);
    }

    public static function unpaidStateProvider(): array
    {
        return [['Open'], ['Canceled']];
    }

    /**
     * @dataProvider lastOrderProvider
     */
    #[DataProvider('lastOrderProvider')]
    public function testCanceledOrderIsNotCompleted($lastOrderId, $restores)
    {
        $this->lockManager->method('lock')->willReturn(true);
        $this->orderState = Order::STATE_CANCELED;
        $this->checkoutSession->method('getLastRealOrder')->willReturn(new DataObject(['id' => $lastOrderId]));
        $this->checkoutSession->expects($this->exactly($restores))->method('restoreQuote');
        $this->adapter->expects($this->never())->method('completeCheckoutSession');
        $this->order->expects($this->never())->method('save');

        $this->assertFalse($this->management->completeCheckoutSession(self::SESSION_ID)['success']);
    }

    public static function lastOrderProvider(): array
    {
        return ['same order' => [self::ORDER_ID, 1], 'newer order' => [11, 0], 'no order' => [null, 0]];
    }

    private function assertPending(array $result)
    {
        $this->assertSame(['success' => false, 'message' => self::PENDING_MESSAGE], $result);
    }

    private function recover($sessionState)
    {
        return $this->management->recoverCompletedSession(
            $this->session($sessionState),
            self::SESSION_ID,
            self::ORDER_ID
        );
    }

    private function answerComplete($status, $sessionState)
    {
        $this->adapter->method('completeCheckoutSession')->willReturn(['status' => $status, 'message' => 'error']);
        $this->adapter->method('getCheckoutSession')->willReturn($this->session($sessionState));
    }

    private function session($state)
    {
        $isCompleted = $state === 'Completed';
        return [
            'status' => 200,
            'checkoutSessionId' => self::SESSION_ID,
            'statusDetails' => ['state' => $state, 'reasonCode' => null, 'reasonDescription' => null],
            'chargeId' => $isCompleted ? self::CHARGE_ID : null,
            'chargePermissionId' => $isCompleted ? self::CHARGE_PERMISSION_ID : null,
        ];
    }

    private function expectOrderIsKept()
    {
        $this->order->expects($this->never())->method('setState');
        $this->order->expects($this->never())->method('save');
        $this->adapter->expects($this->never())->method('closeChargePermission');
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
    }

    private function setProperties(array $properties)
    {
        foreach ($properties as $name => $value) {
            $property = new \ReflectionProperty(CheckoutSessionManagement::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($this->management, $value);
        }
    }
}

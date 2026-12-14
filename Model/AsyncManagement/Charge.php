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

namespace Amazon\Pay\Model\AsyncManagement;

use Amazon\Pay\Model\CaptureAnswer;
use Amazon\Pay\Model\Config\Source\PaymentAction;
use Amazon\Pay\Model\Invoice\OpenInvoiceCanceller;
use Amazon\Pay\Plugin\SendEmail;
use Magento\Framework\App\ObjectManager;
use Magento\Sales\Api\Data\TransactionInterface as Transaction;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Framework\Event\ManagerInterface;
use Magento\Store\Model\ScopeInterface;

class Charge extends AbstractOperation
{
    /**
     * @var \Amazon\Pay\Model\Adapter\AmazonPayAdapter
     */
    private $amazonAdapter;

    /**
     * @var \Amazon\Pay\Logger\AsyncIpnLogger
     */
    private $asyncLogger;

    /**
     * @var \Magento\Sales\Api\InvoiceRepositoryInterface
     */
    private $invoiceRepository;

    /**
     * @var \Magento\Sales\Model\Service\InvoiceService
     */
    private $invoiceService;

    /**
     * @var \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface
     */
    private $transactionBuilder;

    /**
     * @var \Magento\Framework\Notification\NotifierInterface
     */
    private $notifier;

    /**
     * @var \Magento\Backend\Model\UrlInterface
     */
    private $urlBuilder;

    /**
     * @var \Amazon\Pay\Model\AmazonConfig
     */
    private $amazonConfig;

    /**
     * @var EventManagerInterface
     */
    private $eventManager;

    /**
     * @var OpenInvoiceCanceller
     */
    private $openInvoiceCanceller;

    /**
     * @var CaptureAnswer
     */
    private $captureAnswer;

    /**
     * Reason of the last capture that Amazon rejected, for the report on the order
     *
     * @var string
     */
    private $lastCaptureRejection = '';

    /**
     * Charge constructor.
     *
     * @param \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     * @param \Magento\Sales\Api\TransactionRepositoryInterface $transactionRepository
     * @param \Amazon\Pay\Model\Adapter\AmazonPayAdapter $amazonAdapter
     * @param \Amazon\Pay\Logger\AsyncIpnLogger $asyncLogger
     * @param \Magento\Sales\Api\InvoiceRepositoryInterface $invoiceRepository
     * @param \Magento\Sales\Model\Service\InvoiceService $invoiceService
     * @param \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder
     * @param \Magento\Framework\Notification\NotifierInterface $notifier
     * @param \Magento\Backend\Model\UrlInterface $urlBuilder
     * @param \Amazon\Pay\Model\AmazonConfig $amazonConfig
     * @param \Magento\Framework\Event\ManagerInterface $eventManager
     * @param OpenInvoiceCanceller|null $openInvoiceCanceller
     * @param CaptureAnswer|null $captureAnswer
     */
    public function __construct(
        \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \Magento\Sales\Api\TransactionRepositoryInterface $transactionRepository,
        \Amazon\Pay\Model\Adapter\AmazonPayAdapter $amazonAdapter,
        \Amazon\Pay\Logger\AsyncIpnLogger $asyncLogger,
        \Magento\Sales\Api\InvoiceRepositoryInterface $invoiceRepository,
        \Magento\Sales\Model\Service\InvoiceService $invoiceService,
        \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder,
        \Magento\Framework\Notification\NotifierInterface $notifier,
        \Magento\Backend\Model\UrlInterface $urlBuilder,
        \Amazon\Pay\Model\AmazonConfig $amazonConfig,
        \Magento\Framework\Event\ManagerInterface $eventManager,
        ?OpenInvoiceCanceller $openInvoiceCanceller = null,
        ?CaptureAnswer $captureAnswer = null
    ) {
        parent::__construct($orderRepository, $transactionRepository, $searchCriteriaBuilder);
        $this->amazonAdapter = $amazonAdapter;
        $this->asyncLogger = $asyncLogger;
        $this->invoiceRepository = $invoiceRepository;
        $this->invoiceService = $invoiceService;
        $this->transactionBuilder = $transactionBuilder;
        $this->notifier = $notifier;
        $this->urlBuilder = $urlBuilder;
        $this->amazonConfig = $amazonConfig;
        $this->eventManager = $eventManager;
        $this->openInvoiceCanceller = $openInvoiceCanceller
            ?: ObjectManager::getInstance()->get(OpenInvoiceCanceller::class);
        $this->captureAnswer = $captureAnswer ?: ObjectManager::getInstance()->get(CaptureAnswer::class);
    }

    /**
     * Get invoice from order and charge ID
     *
     * @param string $chargeId
     * @param OrderInterface $order
     * @return \Magento\Sales\Model\Order\Invoice|null
     */
    protected function loadInvoice($chargeId, OrderInterface $order)
    {
        // An invoice made at checkout keeps the ID of the checkout session until it is paid, when it gets the charge
        // ID. Such an invoice belongs to the charge of the checkout, which is the charge of the payment's last
        // transaction. The invoices are read from the order, so that they work on this order instance.
        $lastTransactionId = (string) $order->getPayment()->getLastTransId();
        $isCheckoutCharge = $chargeId && strpos($lastTransactionId, (string) $chargeId) === 0;
        $checkoutInvoice = null;
        foreach ($order->getInvoiceCollection() as $invoice) {
            $transactionId = (string) $invoice->getTransactionId();
            if ($chargeId && strpos($transactionId, (string) $chargeId) === 0) {
                return $invoice;
            }
            if ($isCheckoutCharge && !$this->isChargeId($transactionId)
                && (!$checkoutInvoice || $checkoutInvoice->getState() == Invoice::STATE_CANCELED)
            ) {
                // an invoice that is not canceled is the one to act on, when an earlier one was canceled
                $checkoutInvoice = $invoice;
            }
        }

        return $checkoutInvoice;
    }

    /**
     * Whether the value is an Amazon Pay charge ID, with or without a suffix such as -capture
     *
     * @param string $value
     * @return bool
     */
    private function isChargeId($value)
    {
        return (bool) preg_match('/^[A-Z]\d{2}-\d{7}-\d{7}-[A-Z]\d{6}/', (string) $value);
    }

    /**
     * Process charge state change
     *
     * @param mixed $chargeId
     * @return bool
     */
    public function processStateChange($chargeId)
    {
        /** @var \Magento\Sales\Model\Order $order */
        $order = $this->loadOrder($chargeId);

        if ($order) {
            $invoice = $this->loadInvoice($chargeId, $order);
            if ($invoice && $invoice->getState() == Invoice::STATE_PAID) {
                // Could happen with duplicate IPN messages, don't want to try to capture unless not invoiced
                $this->asyncLogger->info('Duplicate IPN received after capture for Order #' . $order->getIncrementId());
                return true;
            }

            $charge = $this->amazonAdapter->getCharge($order->getStoreId(), $chargeId);

            // The invoice of this charge is canceled in Magento. As before, nothing is captured, canceled or declined
            // for it again. A charge that Amazon captured anyway is reported: the money was taken, the invoice says it
            // was not, and retrying cannot pay a canceled invoice. The row is complete only once the charge has a final
            // state; while it is in progress, or its state could not be read, it stays pending and is checked again.
            if ($invoice && $invoice->getState() == Invoice::STATE_CANCELED) {
                $chargeState = $charge['statusDetails']['state'] ?? '';
                if ($chargeState == 'Captured') {
                    $this->asyncLogger->error(
                        'Charge ' . $chargeId . ' of Order #' . $order->getIncrementId()
                        . ' is captured at Amazon, but its invoice is canceled'
                    );
                    $this->reportCaptureNotRecorded(
                        $order,
                        $chargeId,
                        'Invoice canceled, but charge ' . $chargeId . ' was captured at Amazon',
                        false
                    );
                    return true;
                }
                if (in_array($chargeState, ['Canceled', 'Declined', 'Authorized'])) {
                    $this->asyncLogger->info(
                        'Invoice of charge ' . $chargeId . ' of Order #' . $order->getIncrementId()
                        . ' is already canceled, charge state: ' . $chargeState
                    );
                    return true;
                }
                $this->asyncLogger->info(
                    'Invoice of charge ' . $chargeId . ' of Order #' . $order->getIncrementId() . ' is canceled, '
                    . 'charge state: ' . ($chargeState ?: 'unknown') . ', checked again later'
                );
                return false;
            }

            // Compare Charge State with Order State
            if (isset($charge['statusDetails'])) {
                $state = $charge['statusDetails']['state'];
                $paymentAction = $this->amazonConfig->getPaymentAction(
                    ScopeInterface::SCOPE_STORE,
                    $order->getStoreId()
                );
                $captureRejected = false;
                if ($paymentAction == PaymentAction::AUTHORIZE_AND_CAPTURE && $state == 'Authorized') {
                    $captured = $this->captureAuthorizedCharge($order, $chargeId);
                    if ($captured === null) {
                        // not known whether the capture was made: the order stays in payment review, checked again
                        return false;
                    }
                    $charge = $captured;
                    $state = $charge['statusDetails']['state'] ?? '';
                    $captureRejected = $state == 'Authorized' && $this->lastCaptureRejection !== '';
                }

                $complete = false;

                switch ($state) {
                    case 'Declined':
                        $this->decline($order, $chargeId, $charge['statusDetails']);
                        $complete = true;
                        break;
                    case 'Canceled':
                        // the order leaves payment review only so that it can be canceled: no confirmation email.
                        // The flag is removed afterwards, because the same order instance can be used again in
                        // this process, for example for another charge of the order.
                        $order->setData(SendEmail::SKIP_CONFIRMATION_FLAG, true);
                        try {
                            $this->setProcessing($order);
                            $this->cancel($order, $charge['statusDetails'], $chargeId);
                        } finally {
                            $order->unsetData(SendEmail::SKIP_CONFIRMATION_FLAG);
                        }
                        $complete = true;
                        break;
                    case 'Authorized':
                        $this->authorize($order, $chargeId);
                        if ($captureRejected) {
                            $this->reportCaptureRejected($order, $chargeId);
                        }
                        $complete = true;
                        break;
                    case 'Captured':
                        $this->setProcessing($order);
                        // stays pending when the invoice could not be marked paid, so it is retried
                        $complete = $this->capture($order, $chargeId, $charge['captureAmount']['amount']);
                        break;
                    default:
                        break;
                }

                return $complete;
            }
        }

        return false;
    }

    /**
     * Decline charge
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @param string $detail
     * @return void
     */
    public function decline($order, $chargeId, $detail)
    {
        // canceling the invoice and the order passes through processing: no confirmation email. The flag is removed
        // afterwards, because the same order instance can be used again in this process.
        $order->setData(SendEmail::SKIP_CONFIRMATION_FLAG, true);
        try {
            $this->declineOrder($order, $chargeId);
        } finally {
            $order->unsetData(SendEmail::SKIP_CONFIRMATION_FLAG);
        }
    }

    /**
     * Cancel the invoice of a declined charge and the order, see decline()
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @return void
     */
    private function declineOrder($order, $chargeId)
    {
        $canCancelOrder = $order->canHold() || $order->isPaymentReview();
        $invoice = $this->loadInvoice($chargeId, $order);
        $otherInvoiceActive = $this->hasOtherActiveInvoice($order, $invoice);
        $invoiceCanceled = false;
        // only together with the order changes below, which save it: an invoice canceled otherwise would not be saved
        if ($canCancelOrder && $invoice && $invoice->canCancel()) {
            // takes the invoiced quantities and totals off the order, so that its items can be canceled below
            $this->openInvoiceCanceller->cancel($invoice);
            $order->addRelatedObject($invoice);
            $invoiceCanceled = true;
        }
        if ($canCancelOrder && $otherInvoiceActive) {
            $this->keepOrderOfDeclinedCharge($order, $chargeId, $invoiceCanceled);
            return;
        }
        if ($canCancelOrder) {
            $chargePermissionId = $order->getPayment()->getAdditionalInformation()['charge_permission_id'] ?? '';
            if (!empty($chargePermissionId)) {
                $this->amazonAdapter->closeChargePermission(
                    $order->getStoreId(),
                    $chargePermissionId,
                    'Canceled due to capture declined.',
                    true
                );
            } else {
                $this->asyncLogger->info('Unable to close charge permission for order #' . $order->getIncrementId()
                    . '; no charge permission ID associated with order');
            }

            // Canceling an item releases its stock at once, before the order is saved. One DB transaction keeps the
            // stock, the closed transaction and the order together: when a step fails, none of them is saved, and the
            // retry does not release the stock again. The async process runs in a DB transaction already, a
            // notification does not. The resource model runs the commit callbacks of the saves, as a save does.
            $resource = $order->getResource();
            $resource->beginTransaction();
            try {
                $this->cancelDeclinedOrder($order, $chargeId);
                $resource->commit();
            } catch (\Throwable $e) {
                $resource->rollBack();
                throw $e;
            }

            $this->notifier->addNotice(
                __('Charge declined'),
                __('Charge declined for Order #%1', $order->getIncrementId()),
                $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $order->getId()])
            );

            $this->asyncLogger->info('Charge declined for Order #' . $order->getIncrementId());
            $this->eventManager->dispatch('amazon_pay_async_payment_declined', ['order' => $order]);
        }
    }

    /**
     * Cancel the order of a declined charge, see declineOrder()
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @return void
     */
    private function cancelDeclinedOrder($order, $chargeId)
    {
        $this->closeLastTransaction($order);
        $this->setOrderState($order, 'canceled');
        // canceling the items releases their stock, as a failed checkout does. Order::cancel() is not used,
        // because it would close the charge permission at Amazon a second time; coupon usage, store credit and
        // reward points are not returned here, as before.
        foreach ($order->getAllItems() as $item) {
            $item->cancel();
        }
        $payment = $order->getPayment();
        $transaction = $this->transactionBuilder->setPayment($payment)
            ->setOrder($order)
            ->setTransactionId($chargeId)
            ->setFailSafe(true)
            ->build(Transaction::TYPE_AUTH);
        $payment->addTransactionCommentsToOrder($transaction, __('Capture declined') . '.');
        $order->save();
    }

    /**
     * Whether the order has a paid invoice, or an open invoice of another charge, besides the given one
     *
     * Such an order is not canceled when one charge is declined: the paid part must stay refundable with a credit
     * memo, and closing the charge permission would cancel the other pending charges.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param Invoice|null $invoice the invoice of the declined charge
     * @return bool
     */
    private function hasOtherActiveInvoice($order, $invoice)
    {
        foreach ($order->getInvoiceCollection() as $otherInvoice) {
            if ($invoice && $otherInvoice->getId() == $invoice->getId()) {
                continue;
            }
            if (in_array($otherInvoice->getState(), [Invoice::STATE_PAID, Invoice::STATE_OPEN])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep an order whose other charges are paid or pending when one charge is declined
     *
     * Only the invoice of the declined charge is canceled (see declineOrder()). The charge permission stays open.
     *
     * The buyer gets no "payment declined" email: it asks to place the order again, which is wrong for an order
     * that is kept and partly paid.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @param bool $invoiceCanceled whether the invoice of the declined charge was canceled
     * @return void
     */
    private function keepOrderOfDeclinedCharge($order, $chargeId, $invoiceCanceled)
    {
        if ($invoiceCanceled) {
            $comment = __(
                'Amazon declined the capture of charge %1. Its unpaid invoice is canceled; the order is kept because'
                . ' it has other paid or pending invoices.',
                $chargeId
            )->render();
        } else {
            $comment = __(
                'Amazon declined the capture of charge %1. No unpaid invoice of this charge was found; the order is'
                . ' kept because it has other paid or pending invoices.',
                $chargeId
            )->render();
        }
        // a repeated notification of the same charge is reported once
        if ($this->hasStatusHistoryComment($order, $comment)) {
            return;
        }
        if ($order->isPaymentReview()) {
            $this->setProcessing($order);
        }
        $order->addStatusHistoryComment($comment);
        $order->save();

        $this->notifier->addNotice(
            __('Charge declined'),
            __(
                'Amazon declined charge %1 of Order #%2. The order is kept because it has other paid or pending'
                . ' invoices; check the items of the declined charge.',
                $chargeId,
                $order->getIncrementId()
            ),
            $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $order->getId()])
        );
        $this->asyncLogger->info(
            'Charge ' . $chargeId . ' of Order #' . $order->getIncrementId() . ' declined, order kept: it has other'
            . ' paid or pending invoices'
        );
    }

    /**
     * Cancel charge
     *
     * @param \Magento\Sales\Model\Order $order
     * @param mixed $detail
     * @param string|null $chargeId
     * @return void
     */
    public function cancel($order, $detail, $chargeId = null)
    {
        if (!$order->isCanceled()) {
            // An order whose items are all invoiced cannot be canceled, and with "Charge on order" the invoice
            // exists from the moment the order is placed. Cancel the unpaid invoices first, except those that
            // belong to another charge: that charge may still be captured.
            $otherChargePending = false;
            foreach ($order->getInvoiceCollection() as $invoice) {
                if (!$invoice->canCancel()) {
                    continue;
                }
                if ($this->isInvoiceOfAnotherCharge($invoice, $chargeId)) {
                    $otherChargePending = true;
                    continue;
                }
                $this->openInvoiceCanceller->cancel($invoice);
                $order->addRelatedObject($invoice);
            }

            // Canceling the order closes the charge permission at Amazon, which cancels the other pending
            // charges as well. Keep the order while another charge is still pending.
            if (!$otherChargePending) {
                $order->cancel();
            }
            $order->addStatusHistoryComment($detail['reasonCode'] . ' - ' . $detail['reasonDescription']);

            $order->save();

            if ($order->isCanceled()) {
                $transaction = $this->getTransaction($order->getPayment()->getLastTransId());
                if ($transaction) {
                    $transaction->setIsClosed(true)->save();
                }
                $this->asyncLogger->info('Canceled Order #' . $order->getIncrementId());
            } elseif ($otherChargePending) {
                $this->asyncLogger->info(
                    'Canceled charge ' . $chargeId . ' of Order #' . $order->getIncrementId()
                    . ', order kept: another charge is still pending'
                );
            } else {
                $this->asyncLogger->error(
                    'Unable to cancel Order #' . $order->getIncrementId() . ', order state: ' . $order->getState()
                );
            }
        }
    }

    /**
     * Whether the invoice is tied to an Amazon charge other than the given one
     *
     * While the authorization is pending the invoice holds the checkout session ID instead of a charge ID; such
     * an invoice is not tied to any other charge.
     *
     * @param \Magento\Sales\Model\Order\Invoice $invoice
     * @param string|null $chargeId
     * @return bool
     */
    private function isInvoiceOfAnotherCharge($invoice, $chargeId)
    {
        $transactionId = (string) $invoice->getTransactionId();
        if (!$chargeId || !$this->isChargeId($transactionId)) {
            return false;
        }

        return strpos($transactionId, (string) $chargeId) !== 0;
    }

    /**
     * Capture an authorized charge and return the charge to act on
     *
     * The answer to the capture decides, as at checkout: a successful answer is the charge with its new state. After a
     * rejection the charge is read again, because an earlier attempt may have captured it. When the answer gives no
     * certainty, null is returned: a charge read now can still show the state from before the capture, so the charge
     * is checked again in a later run.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @return array|null
     */
    private function captureAuthorizedCharge($order, $chargeId)
    {
        $this->lastCaptureRejection = '';
        try {
            $answer = $this->amazonAdapter->captureCharge(
                $order->getStoreId(),
                $chargeId,
                $order->getGrandTotal(),
                $order->getOrderCurrencyCode()
            );
        } catch (\Exception $e) {
            $answer = null;
            $this->asyncLogger->error(
                'Capture of charge ' . $chargeId . ' of Order #' . $order->getIncrementId() . ' gave no answer: '
                . $e->getMessage()
            );
        }

        if ($this->captureAnswer->getState($answer) !== '') {
            return $answer;
        }

        if ($this->captureAnswer->isRejected($answer)) {
            $charge = $this->amazonAdapter->getCharge($order->getStoreId(), $chargeId);
            $chargeState = $charge['statusDetails']['state'] ?? '';
            // a charge read as authorized can show the state from before an earlier capture, see CaptureAnswer
            $staleRead = $chargeState == 'Authorized' && $this->captureAnswer->mayFollowEarlierCapture($answer);
            if ($chargeState !== '' && !$staleRead) {
                $this->lastCaptureRejection = $this->captureAnswer->describe($answer);
                return $charge;
            }
        }

        $comment = __(
            'The capture of charge %1 gave no clear answer (%2). The order stays in payment review and the charge'
            . ' is checked again.',
            $chargeId,
            $this->captureAnswer->describe($answer)
        );
        $this->asyncLogger->error($comment->render() . ' Order #' . $order->getIncrementId());
        if (!$this->hasStatusHistoryComment($order, $comment->render())) {
            $order->addStatusHistoryComment($comment->render());
            $order->save();
        }

        return null;
    }

    /**
     * Comment on the order and notify the admin that Amazon rejected the capture, so the payment is only authorized
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @return void
     */
    private function reportCaptureRejected($order, $chargeId)
    {
        $reason = $this->lastCaptureRejection;
        $comment = __(
            'Amazon rejected the capture of charge %1: %2. The payment is only authorized: capture it before'
            . ' you ship the order.',
            $chargeId,
            $reason
        )->render();
        // a repeated notification of the same charge is reported once
        if ($this->hasStatusHistoryComment($order, $comment)) {
            return;
        }
        $this->asyncLogger->error(
            'Amazon rejected the capture of charge ' . $chargeId . ' of Order #' . $order->getIncrementId() . ': '
            . $reason . '. The payment is only authorized'
        );
        $order->addStatusHistoryComment($comment);
        $order->save();
        $this->notifier->addNotice(
            __('Amazon Pay capture rejected'),
            __(
                'Amazon rejected the capture of charge %1 of Order #%2 (%3). The payment is only authorized: capture'
                . ' it before you ship the order.',
                $chargeId,
                $order->getIncrementId(),
                $reason
            ),
            $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $order->getId()])
        );
    }

    /**
     * Authorize pending charge (AuthorizationInitiated)
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @return void
     */
    public function authorize($order, $chargeId)
    {
        if ($order->isPaymentReview()) {
            $this->setProcessing($order);
            $payment = $order->getPayment();

            $transaction = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($chargeId)
                ->setFailSafe(true)
                ->build(Transaction::TYPE_AUTH);

            $formattedAmount = $order->getBaseCurrency()->formatTxt($payment->getBaseAmountAuthorized());
            if ($order->getBaseCurrencyCode() != $order->getOrderCurrencyCode()) {
                $formattedAmount = $formattedAmount .' ['. $order->formatPriceTxt($payment->getAmountOrdered()) .']';
            }
            $message = __('Authorized amount of %1.', $formattedAmount);
            $payment->addTransactionCommentsToOrder($transaction, $message);
            $payment->setIsTransactionClosed(false);
            $payment->setParentTransactionId($chargeId);

            $order->save();
            $this->asyncLogger->info('Set Processing for Order #' . $order->getIncrementId());
        }
    }

    /**
     * Capture charge
     *
     * Returns false when the invoice is still unpaid and cannot be marked paid, so that an async row stays pending and
     * is retried. An invoice that is already paid counts as done.
     *
     * @param \Magento\Sales\Model\Order|\Magento\Sales\Api\Data\OrderInterface $order
     * @param string $chargeId
     * @param float $chargeAmount
     * @return bool whether the invoice is paid
     */
    public function capture($order, $chargeId, $chargeAmount)
    {
        // Try to load invoice based on charge ID or from the order; a canceled invoice cannot be paid
        $invoice = $this->loadInvoice($chargeId, $order);
        if ($invoice && $invoice->getState() == Invoice::STATE_CANCELED) {
            $invoice = null;
        }

        // Create invoice if we didn't find one for the chargeId but can invoice
        if (!$invoice && $order->canInvoice()) {
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->register();
        }

        // Finally, load from the order if all else fails
        if (!$invoice) {
            foreach ($order->getInvoiceCollection() as $orderInvoice) {
                if ($orderInvoice->getState() != Invoice::STATE_CANCELED) {
                    $invoice = $orderInvoice;
                    break;
                }
            }
        }

        if ($invoice
            && (
                $invoice->canCapture()
                || $invoice->getOrder()->getStatus() == Order::STATE_PAYMENT_REVIEW
                || $invoice->getState() == Invoice::STATE_OPEN
            )) {
            $order = $invoice->getOrder();
            $this->setProcessing($order);
            $payment = $order->getPayment();
            $invoice->setTransactionId($chargeId);

            $invoice->pay();
            $order->addRelatedObject($invoice);

            $transaction = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($chargeId . '-capture')
                ->build(Transaction::TYPE_CAPTURE);

            $formattedAmount = $order->getBaseCurrency()->formatTxt($chargeAmount);
            if ($order->getBaseCurrencyCode() != $order->getOrderCurrencyCode()) {
                $formattedAmount = $formattedAmount .' ['. $order->formatPriceTxt($payment->getAmountOrdered()) .']';
            }
            $message = __('Captured amount of %1 online.', $formattedAmount);

            $payment->setDataUsingMethod('base_amount_paid_online', $chargeAmount);
            $payment->addTransactionCommentsToOrder($transaction, $message);
            $transaction->setIsClosed(true);
            $order->save();
            $this->asyncLogger->info('Captured Order #' . $order->getIncrementId());
            return true;
        }

        if ($invoice && $invoice->getState() == Invoice::STATE_PAID) {
            // nothing left to record, for example the invoice was marked paid by hand
            $this->asyncLogger->info(
                'Charge ' . $chargeId . ' of Order #' . $order->getIncrementId()
                . ' is captured, the invoice is already paid'
            );
            return true;
        }

        if (!$invoice) {
            $errorMessage = 'Cannot create invoice for Order #' . $order->getIncrementId();
        } else {
            $errorMessage = 'Invoice cannot be captured -'
                            . ' Order #' . $order->getIncrementId()
                            . ' Order Status: ' . $invoice->getOrder()->getStatus();
        }
        $this->asyncLogger->error($errorMessage . ', charge ' . $chargeId . ' stays pending and will be retried');

        // the row is retried until the invoice is paid
        $this->reportCaptureNotRecorded($order, $chargeId, $errorMessage, true);

        return false;
    }

    /**
     * Comment on the order and notify the admin that a captured charge is not recorded as paid, only once per order
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $chargeId
     * @param string $comment
     * @param bool $retried whether the async process keeps retrying the charge
     * @return void
     */
    private function reportCaptureNotRecorded($order, $chargeId, $comment, $retried)
    {
        if ($this->hasStatusHistoryComment($order, $comment)) {
            return;
        }

        $order->addStatusHistoryComment($comment);
        $order->save();
        if ($retried) {
            $description = __(
                'Order #%1 was captured at Amazon (charge %2), but its invoice could not be marked paid. '
                . 'Check the invoice; the charge is retried until the invoice is paid.',
                $order->getIncrementId(),
                $chargeId
            );
        } else {
            $description = __(
                'Order #%1 was captured at Amazon (charge %2), but its invoice is canceled in Magento. '
                . 'Check the order; this is not retried.',
                $order->getIncrementId(),
                $chargeId
            );
        }
        $this->notifier->addNotice(
            __('Amazon Pay capture not recorded'),
            $description,
            $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $order->getId()])
        );
    }

    /**
     * Whether the order already has the given status history comment
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $comment
     * @return bool
     */
    private function hasStatusHistoryComment($order, $comment)
    {
        foreach ($order->getStatusHistoryCollection() as $history) {
            if ($history->getComment() == $comment) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Closure;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Payment;
use stdClass;

final class OrderConfirmer
{
    private const DEFAULT_CREATED_STATUS = 'created';
    private const DEFAULT_PAID_STATUSES = 'confirmed,shipped';

    /**
     * @param Closure(int): (object|false|null) $loadOrder
     * @param Closure(int, ?string, stdClass, bool): mixed $modifyOrder
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly RecordedPayments $recordedPayments,
        private readonly Closure $loadOrder,
        private readonly Closure $modifyOrder
    ) {
    }

    public function confirm(object $order, CheckoutSession|Payment $payment): void
    {
        $orderId = (int) $order->order_id;
        $this->logger->debug(sprintf('Order %d, payment %s: %s', $orderId, $payment->id(), $payment->status()));

        if ($payment->isPending() || $this->recordedPayments->contains($orderId, RecordedPayments::markerFor($payment->id(), $payment->status()))) {
            return;
        }

        $note = $this->noteFor($payment);
        $status = (string) ($order->order_status ?? '');

        if ($payment->isPaid() || $payment->isOverpaid()) {
            $this->settle($order, $payment, $note);

            return;
        }

        if ($payment->isUnderpaid()) {
            $this->hold($orderId, $status, $note);

            return;
        }

        if ($payment->isExpired() || $payment->isCancelled()) {
            $this->addNote($orderId, $note, $status === $this->createdStatus() ? $this->settings->invalidStatus() : null);
        }
    }

    private function settle(object $order, CheckoutSession|Payment $payment, string $note): void
    {
        $orderId = (int) $order->order_id;

        if ($this->isPaid((string) ($order->order_status ?? ''))) {
            $this->addNote($orderId, $note . ' The order is already paid; refund this payment manually if needed.');

            return;
        }

        $currency = $this->currencyCodeOf($order);
        if (strcasecmp($payment->currency(), $currency) !== 0 || ! Amount::equals($payment->amount(), (string) ($order->order_full_price ?? '0'), $currency)) {
            $this->addNote($orderId, $note . ' The amount or currency does not match the order; not marked paid.');

            return;
        }

        $history = $this->historyOf('Transaction ID: ' . $payment->id() . '. ' . $note . ($payment->isOverpaid() ? ' More than the order total arrived.' : ''));
        $history->notified = 1;
        $history->amount = $payment->amount() . ' ' . $payment->currency();

        ($this->modifyOrder)($orderId, $this->settings->verifiedStatus(), $history, true);

        $current = ($this->loadOrder)($orderId);
        $currentStatus = is_object($current) ? (string) ($current->order_status ?? '') : '';
        if ($currentStatus === $this->settings->verifiedStatus()) {
            return;
        }

        $this->addNote($orderId, sprintf('NoCustPay payment %s could not be applied in status %s; review it.', $payment->id(), $currentStatus));
    }

    private function hold(int $orderId, string $status, string $note): void
    {
        if ($this->isPaid($status)) {
            $this->addNote($orderId, $note);

            return;
        }

        $this->addNote($orderId, $note . ' Less than the order total arrived; the order is on hold for review.', $this->settings->holdStatus());
    }

    private function addNote(int $orderId, string $note, ?string $status = null): void
    {
        ($this->modifyOrder)($orderId, $status, $this->historyOf($note), false);
    }

    private function isPaid(string $status): bool
    {
        return $status === $this->settings->verifiedStatus() || in_array($status, $this->paidStatuses(), true);
    }

    private function createdStatus(): string
    {
        return (string) hikashop_config()->get('order_created_status', self::DEFAULT_CREATED_STATUS);
    }

    /**
     * @return list<string>
     */
    private function paidStatuses(): array
    {
        $configured = (string) hikashop_config()->get('invoice_order_statuses', self::DEFAULT_PAID_STATUSES);

        return array_values(array_filter(array_map('trim', explode(',', $configured)), static fn (string $status): bool => $status !== ''));
    }

    private function currencyCodeOf(object $order): string
    {
        $info = $order->order_currency_info ?? null;
        if (is_string($info)) {
            $info = hikashop_unserialize($info);
        }

        return is_object($info) ? (string) ($info->currency_code ?? '') : '';
    }

    private function noteFor(CheckoutSession|Payment $payment): string
    {
        $note = RecordedPayments::markerFor($payment->id(), $payment->status());
        if (! $payment instanceof Payment) {
            return $note;
        }

        $received = trim($payment->receivedAmount() . ' ' . $payment->coin());
        if ($received !== '') {
            $note .= ' Received ' . $received . ($payment->network() !== null ? ' on ' . $payment->network() : '') . '.';
        }

        $transaction = trim($payment->txHash() . ' ' . $payment->explorerUrl());

        return $transaction !== '' ? $note . ' Tx ' . $transaction . '.' : $note;
    }

    private function historyOf(string $data): stdClass
    {
        $history = new stdClass();
        $history->notified = 0;
        $history->amount = '';
        $history->data = $data;

        return $history;
    }
}

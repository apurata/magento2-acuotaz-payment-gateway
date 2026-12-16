<?php

namespace Apurata\Financing\Helper;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;

/**
 * Per-order secret that proves a visitor reached the success URL through aCuotaz.
 *
 * It travels in url_redir_on_success, which Apurata also reuses as the order-detail link in its
 * emails, so it does not expire and is not single-use: the buyer may open it later from another
 * browser. It is kept in the payment's additional_information, which needs no schema change.
 */
class SuccessToken
{
    public const ADDITIONAL_INFORMATION_KEY = 'apurata_success_token';

    public function __construct(
        private OrderPaymentRepositoryInterface $paymentRepository
    ) {}

    /**
     * Returns the order's token, creating and saving it the first time. Reusing it matters:
     * Apurata keeps the success URL of the first intent, so a new token on a reload would
     * invalidate the link the buyer is sent back to.
     */
    public function getOrCreate(OrderInterface $order): string
    {
        $token = $this->getStored($order);
        if ($token !== null) {
            return $token;
        }
        $token = bin2hex(random_bytes(32));
        $payment = $order->getPayment();
        $payment->setAdditionalInformation(self::ADDITIONAL_INFORMATION_KEY, $token);
        $this->paymentRepository->save($payment);
        return $token;
    }

    /**
     * Constant-time check of a token from the request against the order's stored token.
     * Orders created before 0.4.9 have no stored token and never match.
     */
    public function matches(OrderInterface $order, $candidate): bool
    {
        $token = $this->getStored($order);
        if ($token === null || !is_string($candidate) || $candidate === '') {
            return false;
        }
        return hash_equals($token, $candidate);
    }

    private function getStored(OrderInterface $order): ?string
    {
        $payment = $order->getPayment();
        $token = $payment ? $payment->getAdditionalInformation(self::ADDITIONAL_INFORMATION_KEY) : null;
        return is_string($token) && $token !== '' ? $token : null;
    }
}

<?php

namespace Apurata\Financing\Test\Unit\Helper;

use Apurata\Financing\Helper\SuccessToken;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;

class SuccessTokenTest extends TestCase
{
    private array $additionalInformation;

    protected function setUp(): void
    {
        $this->additionalInformation = [];
    }

    public function testCreatesAndSavesARandomTokenOnce(): void
    {
        $paymentRepository = $this->createMock(OrderPaymentRepositoryInterface::class);
        $paymentRepository->expects($this->once())->method('save');
        $successToken = new SuccessToken($paymentRepository);
        $order = $this->makeOrder();

        $first = $successToken->getOrCreate($order);
        $second = $successToken->getOrCreate($order);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, $second, 'A reloaded intent must reuse the token Apurata already has');
    }

    public function testTokensDifferBetweenOrders(): void
    {
        $successToken = new SuccessToken($this->createMock(OrderPaymentRepositoryInterface::class));

        $first = $successToken->getOrCreate($this->makeOrder());
        $this->additionalInformation = [];
        $second = $successToken->getOrCreate($this->makeOrder());

        $this->assertNotSame($first, $second);
    }

    public function testMatchesOnlyTheStoredToken(): void
    {
        $successToken = new SuccessToken($this->createMock(OrderPaymentRepositoryInterface::class));
        $order = $this->makeOrder();
        $token = $successToken->getOrCreate($order);

        $this->assertTrue($successToken->matches($order, $token));
        $this->assertFalse($successToken->matches($order, strtoupper($token)));
        $this->assertFalse($successToken->matches($order, substr($token, 0, 63)));
        $this->assertFalse($successToken->matches($order, ''));
        $this->assertFalse($successToken->matches($order, null));
        $this->assertFalse($successToken->matches($order, [$token]));
    }

    public function testOrderWithoutTokenNeverMatches(): void
    {
        $successToken = new SuccessToken($this->createMock(OrderPaymentRepositoryInterface::class));

        $this->assertFalse($successToken->matches($this->makeOrder(), ''));
        $this->assertFalse($successToken->matches($this->makeOrder(), null));
    }

    private function makeOrder(): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn ($key = null) => $this->additionalInformation[$key] ?? null
        );
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value = null) use ($payment) {
                $this->additionalInformation[$key] = $value;
                return $payment;
            }
        );
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        return $order;
    }
}

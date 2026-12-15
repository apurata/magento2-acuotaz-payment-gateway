<?php

namespace Apurata\Financing\Test\Unit\Controller\Order;

use Apurata\Financing\Controller\Order\Success;
use Apurata\Financing\Helper\ConfigReader;
use Apurata\Financing\Helper\ErrorHandler;
use Apurata\Financing\Helper\SuccessToken;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Policy (DEV-1312): the success URL binds an order to the visitor's checkout session only when
 * the request carries that order's success token, or the visitor already owns the order
 * (same guest checkout session, or the logged-in customer). Every other request gets the same
 * redirect to the cart and leaves the session untouched, so order ids cannot be enumerated.
 */
class SuccessTest extends TestCase
{
    private const ORDER_ID = 6;
    private const OTHER_ORDER_ID = 7;
    private const MISSING_ORDER_ID = 999999;
    private const CUSTOMER_ID = 40;
    private const OTHER_CUSTOMER_ID = 41;
    private const ORDER_TOKEN = '5f2b8c0e9d4a1f7e3c6b2a9d8e7f1c4b5a6d3e2f1a0b9c8d7e6f5a4b3c2d1e0f';
    private const OTHER_ORDER_TOKEN = '0e1d2c3b4a5f6e7d8c9b0a1f2e3d4c5b6a7f8e9d0c1b2a3f4e5d6c7b8a9f0e1d';

    private const BOUND = 'checkout/onepage/success';
    private const REJECTED = 'checkout/cart';

    private array $sessionData;
    private ?string $redirectPath;

    protected function setUp(): void
    {
        $this->sessionData = [];
        $this->redirectPath = null;
    }

    public static function policyTable(): array
    {
        // [order_id param, token param, guest session last order id, logged-in customer id, expected path]
        return [
            'valid token, visitor is a stranger' =>
                [self::ORDER_ID, self::ORDER_TOKEN, null, null, self::BOUND],
            'valid token, different logged-in customer' =>
                [self::ORDER_ID, self::ORDER_TOKEN, null, self::OTHER_CUSTOMER_ID, self::BOUND],
            'no token (0.4.8 order), same guest checkout session' =>
                [self::ORDER_ID, null, self::ORDER_ID, null, self::BOUND],
            'no token (0.4.8 order), order belongs to the logged-in customer' =>
                [self::ORDER_ID, null, null, self::CUSTOMER_ID, self::BOUND],
            'no token, stranger' =>
                [self::ORDER_ID, null, null, null, self::REJECTED],
            'no token, session holds a different order' =>
                [self::ORDER_ID, null, self::OTHER_ORDER_ID, null, self::REJECTED],
            'no token, different logged-in customer' =>
                [self::ORDER_ID, null, null, self::OTHER_CUSTOMER_ID, self::REJECTED],
            'invalid token, stranger' =>
                [self::ORDER_ID, 'not-the-token', null, null, self::REJECTED],
            'empty token, stranger' =>
                [self::ORDER_ID, '', null, null, self::REJECTED],
            'token of another order, stranger' =>
                [self::ORDER_ID, self::OTHER_ORDER_TOKEN, null, null, self::REJECTED],
            'token as array, stranger' =>
                [self::ORDER_ID, [self::ORDER_TOKEN], null, null, self::REJECTED],
            'unknown order id, stranger' =>
                [self::MISSING_ORDER_ID, null, null, null, self::REJECTED],
            'unknown order id with a token' =>
                [self::MISSING_ORDER_ID, self::ORDER_TOKEN, null, null, self::REJECTED],
            'no order id' =>
                [null, null, null, null, self::REJECTED],
            'non-numeric order id' =>
                ['6 OR 1=1', null, null, null, self::REJECTED],
        ];
    }

    #[DataProvider('policyTable')]
    public function testSuccessBindsOnlyWithTokenOrOwnership(
        $orderIdParam,
        $tokenParam,
        ?int $sessionLastOrderId,
        ?int $loggedInCustomerId,
        string $expectedPath
    ): void {
        if ($sessionLastOrderId !== null) {
            $this->sessionData['last_order_id'] = (string) $sessionLastOrderId;
        }
        $sessionBefore = $this->sessionData;

        $this->runSuccess(
            // HTTP query params always arrive as strings.
            ['order_id' => is_int($orderIdParam) ? (string) $orderIdParam : $orderIdParam, 'token' => $tokenParam],
            $loggedInCustomerId,
            self::ORDER_TOKEN
        );

        $this->assertSame($expectedPath, $this->redirectPath);
        if ($expectedPath === self::BOUND) {
            $this->assertSame(self::ORDER_ID, (int) $this->sessionData['last_order_id']);
            $this->assertSame('000000006', $this->sessionData['last_real_order_id']);
            $this->assertSame(306, $this->sessionData['last_success_quote_id']);
            $this->assertSame(306, $this->sessionData['last_quote_id']);
        } else {
            $this->assertSame($sessionBefore, $this->sessionData, 'Rejected request must not touch the session');
        }
    }

    public function testOrderWithoutStoredTokenRejectsEmptyToken(): void
    {
        // A 0.4.8 order has no stored token: an empty token must not match the missing one.
        $this->runSuccess(['order_id' => (string) self::ORDER_ID, 'token' => ''], null, null);

        $this->assertSame(self::REJECTED, $this->redirectPath);
        $this->assertSame([], $this->sessionData);
    }

    public function testGuestOrderIsNotOwnedByEveryLoggedInVisitorWithoutCustomerId(): void
    {
        // Guest orders have no customer id; a session reporting no customer id must not own them.
        $this->runSuccess(['order_id' => (string) self::ORDER_ID], 0, self::ORDER_TOKEN, null);

        $this->assertSame(self::REJECTED, $this->redirectPath);
        $this->assertSame([], $this->sessionData);
    }

    public function testRepositoryErrorGivesTheSameRejection(): void
    {
        $this->runSuccess(['order_id' => (string) self::ORDER_ID], null, self::ORDER_TOKEN, self::CUSTOMER_ID, new \RuntimeException('db down'));

        $this->assertSame(self::REJECTED, $this->redirectPath);
        $this->assertSame([], $this->sessionData);
    }

    private function runSuccess(
        array $params,
        ?int $loggedInCustomerId,
        ?string $storedToken,
        ?int $orderCustomerId = self::CUSTOMER_ID,
        ?\Throwable $repositoryError = null
    ): void {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn ($key, $default = null) => $params[$key] ?? $default
        );

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function ($path) use ($redirect) {
            $this->redirectPath = $path;
            return $redirect;
        });
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);

        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->method('get')->willReturnCallback(
            function ($id) use ($storedToken, $orderCustomerId, $repositoryError) {
                if ($repositoryError) {
                    throw $repositoryError;
                }
                if ((string) $id !== (string) self::ORDER_ID) {
                    throw new NoSuchEntityException(__('The entity that was requested doesn\'t exist.'));
                }
                return $this->makeOrder($storedToken, $orderCustomerId);
            }
        );

        $customerSession = $this->createMock(CustomerSession::class);
        $customerSession->method('isLoggedIn')->willReturn($loggedInCustomerId !== null);
        $customerSession->method('getCustomerId')->willReturn($loggedInCustomerId);

        $configReader = $this->createMock(ConfigReader::class);
        $configReader->method('getSentryDsn')->willReturn(null);
        $errorHandler = new ErrorHandler(
            $configReader,
            $this->createMock(ProductMetadataInterface::class),
            $this->createMock(ModuleListInterface::class)
        );

        $controller = $this->instantiateByType(Success::class, [
            Context::class => $context,
            CheckoutSession::class => $this->makeCheckoutSession(),
            OrderRepository::class => $orderRepository,
            \Magento\Sales\Api\OrderRepositoryInterface::class => $orderRepository,
            RedirectFactory::class => $redirectFactory,
            CustomerSession::class => $customerSession,
            ErrorHandler::class => $errorHandler,
            SuccessToken::class => new SuccessToken($this->createMock(OrderPaymentRepositoryInterface::class)),
        ]);

        $controller->execute();
    }

    private function makeOrder(?string $storedToken, ?int $customerId): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn ($key = null) => $key === 'apurata_success_token' ? $storedToken : null
        );

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn((string) self::ORDER_ID);
        $order->method('getEntityId')->willReturn((string) self::ORDER_ID);
        $order->method('getIncrementId')->willReturn('000000006');
        $order->method('getQuoteId')->willReturn(306);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getPayment')->willReturn($payment);
        return $order;
    }

    /**
     * Checkout session state lives behind magic getters and setters, so a recording fake
     * is clearer than a mock: tests assert on the resulting data.
     */
    private function makeCheckoutSession(): CheckoutSession
    {
        $test = $this;
        return new class ($test) extends CheckoutSession {
            public function __construct(private SuccessTest $test)
            {
            }

            public function __call($method, $args)
            {
                return $this->test->sessionCall($method, $args, $this);
            }
        };
    }

    /** @internal Backing store for the checkout session fake. */
    public function sessionCall(string $method, array $args, CheckoutSession $session)
    {
        $key = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', substr($method, 3)));
        switch (substr($method, 0, 3)) {
            case 'get':
                return $this->sessionData[$key] ?? null;
            case 'set':
                $this->sessionData[$key] = $args[0] ?? null;
                return $session;
            case 'uns':
                unset($this->sessionData[$key]);
                return $session;
        }
        throw new \BadMethodCallException($method);
    }

    /**
     * Builds the controller from its constructor's parameter types, so the same tests run
     * against any constructor shape (including the vulnerable 0.4.8 one).
     */
    private function instantiateByType(string $class, array $dependencies): object
    {
        $args = [];
        foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            if (array_key_exists($type, $dependencies)) {
                $args[] = $dependencies[$type];
            } elseif (class_exists($type) && (new \ReflectionClass($type))->getConstructor() === null) {
                $args[] = new $type();
            } else {
                $this->fail("No test double for constructor parameter {$type} \${$parameter->getName()}");
            }
        }
        return new $class(...$args);
    }
}

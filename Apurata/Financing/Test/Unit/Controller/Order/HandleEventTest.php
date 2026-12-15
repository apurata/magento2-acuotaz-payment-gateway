<?php

namespace Apurata\Financing\Test\Unit\Controller\Order;

use Apurata\Financing\Controller\Order\HandleEvent;
use Apurata\Financing\Helper\ConfigReader;
use Apurata\Financing\Helper\ErrorHandler;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Policy (DEV-1312): the order status webhook is accepted only with the store's secret as a
 * bearer token, and every refusal is logged with its reason but never with the token itself.
 */
class HandleEventTest extends TestCase
{
    private const SECRET = 'f03f88aae53b4d7ba711c86cd74e4ed0';
    private const SENT_WRONG_TOKEN = 'wrong-token-that-must-not-be-logged';

    private ?int $httpCode;
    private ?array $body;
    private array $logged;

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createMock(ObjectManagerInterface::class));
    }

    protected function setUp(): void
    {
        $this->httpCode = null;
        $this->body = null;
        $this->logged = [];
    }

    public static function refusals(): array
    {
        // [store secret, Apurata-Auth header, expected message, expected log reason fragment]
        return [
            'no header' => [self::SECRET, '', 'Without Apurata header', 'missing Apurata-Auth'],
            'not a bearer' => [self::SECRET, 'Basic abc', 'Invalid authorization type', 'not Bearer'],
            'bearer without token' => [self::SECRET, 'Bearer', 'Invalid authorization token', 'does not match'],
            'bearer with empty token' => [self::SECRET, 'Bearer ', 'Invalid authorization token', 'does not match'],
            'wrong token' => [self::SECRET, 'Bearer ' . self::SENT_WRONG_TOKEN, 'Invalid authorization token', 'does not match'],
            'store without secret, empty token' => ['', 'Bearer', 'Invalid authorization token', 'no secret token configured'],
            'store without secret, empty token with space' => ['', 'Bearer ', 'Invalid authorization token', 'no secret token configured'],
            'store without secret, any token' => ['', 'Bearer ' . self::SENT_WRONG_TOKEN, 'Invalid authorization token', 'no secret token configured'],
        ];
    }

    #[DataProvider('refusals')]
    public function testRefusesAndLogsTheReasonWithoutTheToken(
        string $storeSecret,
        string $header,
        string $expectedMessage,
        string $expectedReason
    ): void {
        $this->runHandleEvent($storeSecret, $header, ['order_id' => '12', 'event' => 'funded']);

        $this->assertSame(400, $this->httpCode);
        $this->assertSame($expectedMessage, (string) $this->body['message']);
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString($expectedReason, $this->logged[0]['message']);
        $this->assertSame('12', $this->logged[0]['context']['order_id']);
        $this->assertSame('funded', $this->logged[0]['context']['event']);
        $everythingLogged = json_encode($this->logged);
        $this->assertStringNotContainsString(self::SENT_WRONG_TOKEN, $everythingLogged);
        $this->assertStringNotContainsString(self::SECRET, $everythingLogged);
    }

    public function testCorrectTokenPassesAuthorizationAndLogsNothing(): void
    {
        // An unknown event stops right after authorization, without touching the order.
        $this->runHandleEvent(self::SECRET, 'Bearer ' . self::SECRET, ['order_id' => '12', 'event' => 'bogus']);

        $this->assertSame('Event not found', (string) $this->body['message']);
        $this->assertSame([], $this->logged);
    }

    public function testCallerControlledValuesCannotForgeLogLines(): void
    {
        $this->runHandleEvent(self::SECRET, 'Bearer nope', [
            'order_id' => "12\nWARNING forged line",
            'event' => str_repeat('a', 500),
        ]);

        $context = $this->logged[0]['context'];
        $this->assertSame('12WARNINGforgedline', $context['order_id']);
        $this->assertLessThanOrEqual(45, strlen($context['event']));
    }

    private function runHandleEvent(string $storeSecret, string $authHeader, array $params): void
    {
        unset($_SERVER['HTTP_APURATA_AUTH']);
        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturnCallback(fn ($key, $default = null) => $params[$key] ?? $default);
        $request->method('getHeader')->willReturnCallback(
            fn ($name) => strtolower($name) === 'apurata-auth' && $authHeader !== '' ? $authHeader : false
        );
        $request->method('getClientIp')->willReturn('203.0.113.9');

        $json = $this->createMock(Json::class);
        $json->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($json) {
            $this->httpCode = $code;
            return $json;
        });
        $json->method('setData')->willReturnCallback(function ($data) use ($json) {
            $this->body = $data;
            return $json;
        });
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($json);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);

        $order = $this->createMock(Order::class);
        $order->method('load')->willReturnSelf();
        $order->method('getId')->willReturn('12');

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn($storeSecret);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message, array $context = []) {
            $this->logged[] = ['message' => (string) $message, 'context' => $context];
        });

        $configReader = $this->createMock(ConfigReader::class);
        $configReader->method('getSentryDsn')->willReturn(null);
        $errorHandler = new ErrorHandler(
            $configReader,
            $this->createMock(ProductMetadataInterface::class),
            $this->createMock(ModuleListInterface::class)
        );

        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            fn ($class) => $class === LoggerInterface::class ? $logger : $this->createMock($class)
        );
        ObjectManager::setInstance($objectManager);

        $dependencies = [
            Context::class => $context,
            ScopeConfigInterface::class => $scopeConfig,
            Order::class => $order,
            ErrorHandler::class => $errorHandler,
        ];
        $args = [];
        foreach ((new \ReflectionClass(HandleEvent::class))->getConstructor()->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            $args[] = $dependencies[$type] ?? $this->createMock($type);
        }
        (new HandleEvent(...$args))->execute();
    }
}

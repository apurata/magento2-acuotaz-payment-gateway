<?php

namespace Apurata\Financing\Controller\Order;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Sales\Model\Order;
use Magento\Framework\Webapi\Exception;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Checkout\Model\Cart;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Store\Model\ScopeInterface;
use Apurata\Financing\Helper\ConfigData;
use Apurata\Financing\Helper\ErrorHandler;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Framework\DB\Transaction;
use Magento\Framework\App\ObjectManager;
use Psr\Log\LoggerInterface;


class HandleEvent extends Action
{
    public function __construct(
        Context $context,
        private Cart $cart,
        private ScopeConfigInterface $scopeConfig,
        private Order $order,
        private OrderManagementInterface $orderManagement,
        private ErrorHandler $errorHandler,
        private InvoiceService $invoiceService,
        private InvoiceSender $invoiceSender,
        private Transaction $transaction
    ) {
        return parent::__construct($context);
    }

    public function execute()
    {
        return $this->errorHandler->neverRaise(function () {
            $response = $this->resultFactory->create(ResultFactory::TYPE_JSON);
            $event = $this->getRequest()->getParam('event');
            $orderId = $this->getRequest()->getParam('order_id');
            $order = $this->loadOrder($orderId, $response);
            if (!$order) {
                return $response;
            }
            $auth = $this->checkAuthorization($response);
            if (!$auth) {
                return $response;
            }
            $comment = $this->processEvent($order, $event, $response);
            if ($comment) {
                $this->addStatusHistoryComment($order, $comment);
            }
            return $response;
        }, 'HandleEvent');
    }

    private function loadOrder($orderId, $response)
    {
        $order = $this->order->load($orderId);
        if (!$order->getId()) {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Order does not exist')]);
            return null;
        }
        return $order;
    }

    private function checkAuthorization($response)
    {
        $auth = $this->getRequest()->getHeader('Apurata-Auth')
            ?: $this->getRequest()->getHeader('apurata-auth')
            ?: ($_SERVER['HTTP_APURATA_AUTH'] ?? '');
        if (!$auth) {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Without Apurata header')]);
            $this->logRejection('missing Apurata-Auth header');
            return false;
        }
        [$auth_type, $token] = array_pad(explode(' ', $auth, 2), 2, '');
        if (strtolower($auth_type) != 'bearer') {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Invalid authorization type')]);
            $this->logRejection('authorization type is not Bearer');
            return false;
        }
        $secret_token = (string) $this->scopeConfig->getValue(ConfigData::SECRET_TOKEN_CONFIG_PATH, ScopeInterface::SCOPE_STORE);
        // An unconfigured secret must not accept an empty token; hash_equals avoids timing leaks.
        if ($secret_token === '' || !hash_equals($secret_token, (string) $token)) {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Invalid authorization token')]);
            $this->logRejection($secret_token === '' ? 'no secret token configured in the store' : 'token does not match the store secret');
            return false;
        }
        return true;
    }

    /**
     * Records why a webhook was refused so a merchant can diagnose it from system.log.
     * Never writes the token or any header value: the secret must not reach the logs, and
     * order_id and event come from the caller, so they are reduced to a safe charset.
     */
    private function logRejection(string $reason): void
    {
        // Not a constructor argument on purpose: a merchant who updates and forgets setup:di:compile
        // keeps a compiled constructor with the old arguments, and a new one would stop every webhook.
        $logger = ObjectManager::getInstance()->get(LoggerInterface::class);
        $logger->warning('Apurata webhook rejected: ' . $reason, [
            'order_id' => $this->safeLogValue($this->getRequest()->getParam('order_id')),
            'event' => $this->safeLogValue($this->getRequest()->getParam('event')),
            'client_ip' => $this->safeLogValue($this->getRequest()->getClientIp()),
        ]);
    }

    private function safeLogValue($value): string
    {
        return is_scalar($value) ? substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $value), 0, 45) : '';
    }

    private function processEvent($order, $event, $response)
    {
        switch ($event) {
            case 'onhold':
            case 'created':
                error_log('Evento ignorado por Apurata:' . $event);
                break;
            case 'validated':
            case 'approved':
                $comment = ($event == 'approved') ? 'Orden Calificada (Todavia no entregar producto)' : 'aCuotaz validó identidad';
                break;
            case 'rejected':
            case 'canceled':
                $comment = $this->handleRejectOrCancelEvent($order, $event, $response);
                break;
            case 'funded':
                $comment = $this->handleFundedEvent($order, $event, $response);
                break;
            default:
                $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
                $response->setData(['message' => __('Event not found')]);
                return null;
        }
        return $comment ?? '';
    }

    private function handleRejectOrCancelEvent($order, $event, $response)
    {
        if ($order->getStatus() != 'pending') {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Status order not pending ')]);
            return null;
        }
        $response->setData(['message' => __('Order successfully canceled')]);
        $comment = ($event == 'rejected') ? 'aCuotaz no aprobó el financiamiento' : 'El financiamiento en aCuotaz fue anulado';
        $order->cancel();
        return $comment;
    }

    private function handleFundedEvent($order, $event, $response)
    {
        if ($order->getStatus() != 'pending') {
            $response->setHttpResponseCode(Exception::HTTP_BAD_REQUEST);
            $response->setData(['message' => __('Status order not pending')]);
            return null;
        }
        $response->setData(['message' => __('Order successfully funded')]);
        $order->setState('processing')->setStatus('processing');
        $generateInvoice = $this->scopeConfig->getValue(ConfigData::GENERATE_INVOICE_CONFIG_PATH, ScopeInterface::SCOPE_STORE);
        if ($generateInvoice == '1') {
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_OFFLINE);
            $invoice->register();
            $invoice->pay();
            $transactionSave = $this->transaction->addObject($invoice)->addObject($invoice->getOrder());
            $transactionSave->save();
            $this->invoiceSender->send($invoice);
            $comment = 'aCuotaz notifica que esta orden fue pagada, la factura se generó y ya se puede entregar';
        } else {
            $comment = 'aCuotaz notifica que esta orden fue pagada, y ya se puede entregar (generar la factura manualmente)';
        }
        return $comment;
    }

    private function addStatusHistoryComment($order, $comment)
    {
        $order->addStatusHistoryComment(__($comment));
        $order->save();
    }
}

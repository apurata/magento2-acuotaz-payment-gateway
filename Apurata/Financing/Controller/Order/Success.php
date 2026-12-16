<?php

namespace Apurata\Financing\Controller\Order;

use Apurata\Financing\Helper\ErrorHandler;
use Apurata\Financing\Helper\SuccessToken;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Return URL after aCuotaz approves a purchase (url_redir_on_success).
 *
 * The order is bound to the visitor's checkout session, which makes Magento show its data on the
 * success page, account creation and cart restore. So it is bound only when the request carries
 * the order's success token, or the visitor already owns the order: the same guest checkout
 * session (orders created before 0.4.9 have no token) or the logged-in customer.
 * Any other request, including unknown ids and errors, gets the same redirect to the cart, so the
 * response does not reveal which order ids exist.
 */
class Success extends Action
{
    public function __construct(
        Context $context,
        private CheckoutSession $checkoutSession,
        private CustomerSession $customerSession,
        private OrderRepositoryInterface $orderRepository,
        private SuccessToken $successToken,
        private ErrorHandler $errorHandler
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $rejected = $this->resultRedirectFactory->create()->setPath('checkout/cart');
        return $this->errorHandler->neverRaise(function () use ($rejected) {
            $order = $this->loadOrder($this->getRequest()->getParam('order_id'));
            if (!$order || !$this->canBind($order, $this->getRequest()->getParam('token'))) {
                return $rejected;
            }
            $this->checkoutSession->setLastOrderId($order->getEntityId());
            $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
            $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId());
            $this->checkoutSession->setLastQuoteId($order->getQuoteId());
            return $this->resultRedirectFactory->create()->setPath('checkout/onepage/success');
        }, 'Success', $rejected);
    }

    private function loadOrder($orderId): ?OrderInterface
    {
        if (!is_string($orderId) || !ctype_digit($orderId)) {
            return null;
        }
        try {
            return $this->orderRepository->get((int) $orderId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    private function canBind(OrderInterface $order, $token): bool
    {
        if ($this->successToken->matches($order, $token)) {
            return true;
        }
        $orderId = (int) $order->getEntityId();
        if ($orderId > 0 && (int) $this->checkoutSession->getLastOrderId() === $orderId) {
            return true;
        }
        $customerId = (int) $order->getCustomerId();
        return $customerId > 0
            && $this->customerSession->isLoggedIn()
            && (int) $this->customerSession->getCustomerId() === $customerId;
    }
}

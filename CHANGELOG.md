# Changelog

## 0.4.9

### Security

- The aCuotaz return URL now shows an order only to its buyer: the link Apurata sends back
  carries a per-order token, and requests without a valid token are accepted only from the
  browser session or customer account that placed the order. All other requests go to the cart.
- The order status notification from Apurata now compares its secret in constant time and
  rejects requests when no secret is configured.
- Removed a public debug endpoint.

### Upgrade notes

- Orders placed with 0.4.8 or earlier that are still in the aCuotaz process keep working when
  the buyer returns in the same browser.
- Run `bin/magento setup:di:compile` after updating if the store runs in production mode.

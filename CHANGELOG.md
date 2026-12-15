# Changelog

## 0.4.9

### Security

- The aCuotaz return URL now shows an order only to its buyer: the link Apurata sends back
  carries a per-order token, and requests without a valid token are accepted only from the
  browser session or customer account that placed the order. All other requests go to the cart.
- The order status notification from Apurata now compares its secret in constant time and
  rejects requests when no secret is configured.
- Removed a public debug endpoint. It returned the request headers, including the webhook secret.
- A refused order status notification from Apurata is now logged in `var/log/system.log` with the
  reason (no header, wrong type, wrong token, no secret configured), the order id, the event and
  the caller's IP. The token itself is never logged.

### Other

- The plugin version reported to Apurata now comes from Composer (the release tag) instead of
  `module.xml`, so it shows 0.4.9 and not 0.4.4. `module.xml` keeps `setup_version` 0.4.4 because
  raising it makes Magento ask every merchant to run `setup:upgrade` before the store loads.
  Installs copied into `app/code` keep reporting `setup_version`.

### Upgrade notes

- Orders placed with 0.4.8 or earlier that are still in the aCuotaz process keep working when
  the buyer returns in the same browser.
- Run `bin/magento setup:upgrade` and `bin/magento setup:di:compile` after updating if the store
  runs in production mode. In developer mode, delete `generated/code/Apurata` and flush the cache
  instead. Without it the return URL (`Success`) and the payment start (`Intent`) answer with an
  error 500; the Apurata order status notification keeps working.

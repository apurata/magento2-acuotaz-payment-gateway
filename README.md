# magento2 acuotaz payment gateway

Payment module for **aCuotaz** (Apurata BNPL) on Magento 2 / Adobe Commerce.

Install via Composer: `apurata/financing` (`composer require apurata/financing:"0.4.*"`).

## Local development

For Apurata developers working on the plugin. Merchants: skip to [Requirements](#requirements).

Stack: Magento Open Source 2.4.8, PHP 8.3 + Apache, MySQL 8, OpenSearch 2. The module is
bind-mounted at `app/code/Apurata`, so edits on the host apply without reinstalling.

| | |
|---|---|
| Shop | http://magento.localhost:8082 |
| Admin | http://magento.localhost:8082/admin (`admin` / `apurata123`) |
| PosClient (local Mongo) | `magento2_test`, token `f03f88aae53b4d7ba711c86cd74e4ed0` |

`*.localhost` resolves to 127.0.0.1 in browsers and curl. Inside the Apurata Docker network
`magento.localhost` is an alias of the Magento container, so the local webserver reaches the
same base URL the browser uses.

### How the plugin reaches Apurata locally

Server-side calls (landing config, add-on, info steps, order create) go to
`ConfigData::APURATA_DOMAIN` (`https://apurata.com`) unless the env var `APURATA_API_DOMAIN`
is set. `docker-compose.yml` sets it to the local webserver (`http://host.docker.internal:9000`).
Merchant servers do not set it, so they keep calling production.

### First-time setup

1. Start the Apurata backend from the monorepo root (`apurata/`). Magento joins its network
   (`apurata_default`):

   ```bash
   docker compose up -d tornado-server react-front dc-nginx dc-celery-tasks
   ```

2. Create the local PosClient (from `webserver/`), then add `funnel_variants`. The script
   leaves it out, and `/pos/order/create` returns 500 without it. Real merchants always have
   it (backoffice and self-registration set it). The script deletes and recreates the
   PosClient, so run both commands together:

   ```bash
   ./run_script_local.sh app/scripts/pos/onboarding/magento2_test.py
   docker exec apurata-dc-mongo-1 mongosh apurata --quiet --eval \
     'db.pos_client.updateOne({client_id: "magento2_test"}, {$set: {funnel_variants: {skip_id_validation: true}}})'
   ```

   `skip_id_validation` skips identity photos; it only applies to test merchants.

3. Start Magento and download it. Packages come from the public Mage-OS mirror, so no
   repo.magento.com keys are needed. The audit block is disabled only for this local copy:

   ```bash
   docker compose up -d --build
   docker exec mg-apurata-shop bash -c '
     export COMPOSER_ALLOW_SUPERUSER=1
     composer create-project --no-install --repository-url=https://mirror.mage-os.org/ \
       magento/project-community-edition:2.4.8 /tmp/mg
     cd /tmp/mg && composer config audit.block-insecure false && composer install
     shopt -s dotglob && cp -a /tmp/mg/* /var/www/html/ && rm -rf /tmp/mg
     cd /var/www/html && find . -path ./app/code/Apurata -prune -o -exec chown www-data:www-data {} +'
   ```

   Never `chown` `app/code/Apurata`: it is the host repo (bind mount).

4. Install Magento and configure the module:

   ```bash
   docker exec -u www-data mg-apurata-shop bash -c 'cd /var/www/html &&
     php bin/magento setup:install \
       --base-url=http://magento.localhost:8082/ \
       --db-host=mysql --db-name=magento --db-user=root --db-password=admin \
       --admin-firstname=Admin --admin-lastname=Apurata --admin-email=admin@apurata.local \
       --admin-user=admin --admin-password=apurata123 --backend-frontname=admin \
       --language=es_PE --currency=PEN --timezone=America/Lima --use-rewrites=1 \
       --search-engine=opensearch --opensearch-host=opensearch --opensearch-port=9200 \
       --disable-modules=Magento_TwoFactorAuth,Magento_AdminAdobeImsTwoFactorAuth &&
     php bin/magento deploy:mode:set developer &&
     php bin/magento config:set general/country/default PE &&
     php bin/magento config:set currency/options/base PEN &&
     php bin/magento config:set currency/options/default PEN &&
     php bin/magento config:set currency/options/allow PEN &&
     php bin/magento config:set payment/apurata_financing/active 1 &&
     php bin/magento config:set payment/apurata_financing/allow_http 1 &&
     php bin/magento config:set payment/apurata_financing/apurata_client_id magento2_test &&
     php bin/magento config:set payment/apurata_financing/secret_token f03f88aae53b4d7ba711c86cd74e4ed0 &&
     php bin/magento cache:flush'
   ```

5. Create a product priced between 100 and 2000 PEN (the financeable range) in Admin >
   Catalog > Products, or through the REST API.

### Simulating a purchase

1. Buy the product as a guest and choose **Cuotas sin tarjeta de crédito - aCuotaz**.
   Peruvian addresses need a region (e.g. Lima).
2. Magento creates the order as `pending` and redirects to the local aCuotaz simulator.
3. Move the lend forward with the local `/cheats/*` endpoints (see `apurata/e2e/helpers/cheats.py`).
   `give-me-the-money` refuses a DNI that already has a FUNDED lend in the local DB. DNIs in
   `TEST_DNIS` (e.g. `14159265`) skip that check.
4. The local webserver never sends webhooks (`webhook_service.py`, non-PROD only). Replay what
   `app/services/pos/magentoTwo.py` sends, from a container on the Apurata network:

   ```bash
   docker exec -i apurata-dc-celery-tasks-1 python - <<'EOF'
   import requests
   s = requests.Session()
   s.headers.update({'Apurata-Auth': 'Bearer f03f88aae53b4d7ba711c86cd74e4ed0',
                     'Content-type': 'application/json'})
   for ev in ['approved', 'validated', 'funded']:
       r = s.get(f'http://magento.localhost:8082/apuratafinancing/order/handleevent'
                 f'?order_id=<magento_entity_id>&event={ev}', data='{}', timeout=45)
       print(ev, r.status_code, r.text)
   EOF
   ```

   Expected: the order moves to `processing` with three aCuotaz comments in its history.

### Day to day

```bash
docker compose up -d                 # start
docker compose down                  # stop, keep data
docker compose down -v               # wipe volumes (full reinstall next time)
docker exec -u www-data mg-apurata-shop php /var/www/html/bin/magento cache:flush
```

After changing `etc/*.xml` or adding classes, run `bin/magento setup:upgrade` (developer mode
regenerates DI on demand).

### Unit tests

```bash
./run_tests.sh                       # whole suite
./run_tests.sh --filter SuccessTest  # one test class
```

Only Docker is needed and the store does not have to be running. The script installs PHPUnit and
the Magento packages the tests mock from the public Mage-OS mirror into `dev/tests/vendor` (about
30 s the first time, cached afterwards). Tests live in `Apurata/Financing/Test/Unit/`.

### Troubleshooting

| Symptom | Cause |
|---|---|
| aCuotaz missing at checkout | Cart outside 100–2000 PEN, currency not PEN, or the webserver at `:9000` is down |
| `/pos/order/create` returns 500 (`funnel_variants`) | PosClient has no `funnel_variants`; run the `mongosh` command from step 2 |
| Funded event never fires on the Apurata side | Celery cannot reach Mongo, often because local AWS credentials expired (`aws login`, then `webserver/sync_aws_login_credentials.sh`, restart `dc-celery-tasks`) |
| `network apurata_default not found` | The root Apurata stack is not running (step 1) |

## Requirements

- **Magento Open Source** or **Adobe Commerce** 2.4.x
- PHP version supported by your Magento release (2.4.8 requires PHP 8.2–8.4)
- Store currency **PEN**, checkout over **HTTPS**

Last validated on **Magento 2.4.8** (Adobe Commerce / Open Source). Older 2.4.x releases are supported; use the latest plugin version from Packagist.

## Installation

- Get the plugin

   Using composer, execute in Magento directory:

   ```
    composer require apurata/financing:"0.4.*"
   ```

- Upgrade and compile page, to add apurata plugin:

   ```
    magento setup:upgrade

    magento setup:di:compile
   ```

- Clean cache page:

   ```
    magento cache:clean
   ```

- If the page is in production mode, you must generate the static files again:

   ```
    bin/magento setup:static-content:deploy
   ```

- Check plugin status:

   ```
    magento module:status Apurata_Financing
   ```

- If the status is disable:

   ```
    magento module:enable Apurata_Financing --clear-static-content
   ```

## Update to the latest version

- Use composer:
```
composer update apurata/financing
```

## Configuration

1. On the Admin sidebar, click Stores > Settings > Configuration.
2. In the panel on the left, choose Sales > Payment Methods > Apurata Financing.
3. Enter Apurata client ID and Secret token.
4. Select the 'Generate invoice automatically' option if you want invoices to be generated automatically. This option is disabled by default.
5. Save configuration.

## aCuotaz order state

We just use three events to change the order status  in the ecommerce:

   - funded: Disbursement made. Change order status to "processing".
   - rejected: Credit assessment denied user. Change order status to "canceled".
   - canceled: Application canceled. Change order status to "canceled".

For the rest of the events we add notes in each order, in the "Comments history" section.

There is no Magento status literally named “Paid”; aCuotaz “pagada” ≈ **Processing** after `event=funded`.

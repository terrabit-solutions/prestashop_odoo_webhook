# Odoo Webhooks by Terrabit (PrestaShop module `tbodoowebhook`)

Sends new orders and order status changes from PrestaShop to Odoo as soon as they happen,
for the Odoo connector **`deltatech_marketplace_prestashop`** (Terrabit). PrestaShop has no
webhooks of its own; without this module Odoo only sees orders when its cron polls the
PrestaShop API, and misses the status changes of orders it already imported.

- PrestaShop **1.7.8, 8.x, 9.x** · PHP **7.1 – 8.4** · PHP `curl` extension
- Odoo side: `deltatech_marketplace_prestashop` **19.0.0.9.0** or later on Odoo 19, **20.0.0.9.0** or later on Odoo 20
- Licence: MIT

## How it works

1. A hook (new order, status change) writes one row in the table `ps_tbodoo_queue` and returns.
   It never calls Odoo, so a customer never waits on Odoo and an order never fails because of it.
   Several events of the same order not yet sent are folded into one row.
2. On PHP-FPM or LiteSpeed the rows are sent right after the page has left for the browser.
   Everything else, and every retry, is sent by the **cron URL**.
3. Each delivery is a small JSON body (order id, reference, status, shop), signed:

   ```
   POST /marketplace/sale_order/webhook
   API-Key: <security token of the Odoo backend>
   X-TB-Event: order.status_changed
   X-TB-Delivery: <event id, the same at every retry>
   X-TB-Timestamp: <unix time>
   X-TB-Signature: sha256=<base64 HMAC-SHA256(secret, timestamp + "." + body)>
   ```

   Odoo reads the order back from the PrestaShop API, so no personal data travels in the
   webhook and the order of deliveries does not matter. A new order is imported; for an
   order already in Odoo only its sale phase is updated.
4. 2xx = delivered. 408, 429, 5xx and network errors are retried after 1, 5, 15, 60 minutes,
   then every 6 hours, 10 attempts in all. Other 4xx (wrong token 401, bad signature 400)
   fail at once: fix the settings, then **Retry all failed**.

## Install

1. Build the zip (`tools/build.sh`) or take it from the CI artifacts.
2. PrestaShop back office → **Modules → Module Manager → Upload a module**.

## Configure

In Odoo, on the PrestaShop backend:

- copy the **Security Token**;
- click **Generate Webhook Secret** and copy the secret (shown once);
- under *Objects*, tick **Use Webhook** on the *Sale Order* item.

In PrestaShop, **Configure** on the module:

| Field | Value |
|---|---|
| Send to Odoo | Yes |
| Odoo URL | `https://erp.example.com` (the module adds `/marketplace/sale_order/webhook`) |
| Security token | the token from Odoo |
| Webhook secret | the secret from Odoo |
| New orders / Order status changes | Yes |
| Only these statuses | empty = all; Odoo filters new orders with its own *Import Orders With Status* |

![Module configuration: Odoo URL, security token and webhook secret](docs/screenshots/01_configuration.png)

Click **Send a test to Odoo**: a signed `ping` must come back accepted.

![The signed test accepted by Odoo](docs/screenshots/02_test_ping.png)

Then add the cron line shown on the page to the crontab of the server, for example:

```
*/2 * * * * curl -fsS "https://shop.example.com/module/tbodoowebhook/cron?token=..." >/dev/null
```

![The cron line to copy into the crontab of the server](docs/screenshots/04_cron.png)

The PrestaShop cron service was shut down in December 2025, so use the server crontab
(or the scheduler of the hosting panel). In maintenance mode, whitelist the IP of the
server running the cron.

**Multistore**: settings are saved for the shop selected in the shop context; each shop can
point to its own Odoo backend. The cron URL serves all shops.

## Delivery log

The configuration page ends with the log of deliveries: event, order, status, attempts, HTTP code
and the answer of Odoo. **Resend** sends one row again at once; **Retry all failed** puts every
failed row back in the queue, for example after fixing the token or the secret.

![Delivery log with a failed delivery: Retry all failed and Resend](docs/screenshots/03_delivery_log.png)

## Odoo version mismatch

Without a secret in Odoo, Odoo accepts the calls on the token alone. With a secret in Odoo
and none in the module, every delivery is refused with 400 — both sides must have the same
secret, or neither.

## Development

```
php tests/signature_test.php   # signature matches the Odoo check
tools/build.sh                 # dist/tbodoowebhook-<version>.zip
python3 tools/extract_strings.py ro   # translations/ro.php from tools/i18n/ro.json
python tools/readme_screenshots.py    # docs/screenshots/ from the Docker shop (PrestaShop 9.0)
```

### Local test shops (Docker)

`docker/docker-compose.yml` starts PrestaShop 8.2 (http://localhost:8082) and 9.0
(http://localhost:8090) with demo data and this module folder mounted; back office at
`/admin-dev`, test login in the compose file. Odoo on the host is `http://odoo.test:<port>`.

```
docker compose -f docker/docker-compose.yml up -d        # first start: ~5 min
docker compose -f docker/docker-compose.yml exec -u www-data ps8 php bin/console prestashop:module install tbodoowebhook
docker compose -f docker/docker-compose.yml cp docker/setup_shop.php ps8:/tmp/
docker compose -f docker/docker-compose.yml exec -u www-data ps8 php /tmp/setup_shop.php <odoo token> <odoo secret>
docker compose -f docker/docker-compose.yml cp docker/ps_actions.php ps8:/tmp/
docker compose -f docker/docker-compose.yml exec -u www-data ps8 php /tmp/ps_actions.php order   # or: state <id> <status>, queue
```

Run the scripts as `www-data`: as root they leave cache files the back office cannot write
(HTTP 500). `setup_shop.php` enables the webservice with a key for the Odoo backend
(`TBODOOTESTWSKEY…8` / `…9`, location `http://localhost:8082/api`). The Apache images run
mod_php, so deliveries go through the cron, not right after the response.

The signature vectors in `tests/signature_vectors.json` are computed with the algorithm of
`prestashop_check_web_hook_access` in `deltatech_marketplace_prestashop`.

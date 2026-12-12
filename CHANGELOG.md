# Changelog

## 1.0.0 (2026-12-12)

- New orders (`actionValidateOrder`, `actionValidateOrderAfter`) and order status changes
  (`actionOrderStatusPostUpdate`) are queued and sent to the Odoo route
  `/marketplace/sale_order/webhook` of `deltatech_marketplace_prestashop` (19.0.0.9.0 or later).
- Deliveries signed with HMAC-SHA256 (`X-TB-Signature`, `X-TB-Timestamp`); the security token
  goes in the `API-Key` header, never in the URL; https only.
- Outbox with retry (1, 5, 15, 60 minutes, then every 6 hours, 10 attempts), sending after the
  response on PHP-FPM / LiteSpeed and from a cron URL; delivery log with Resend.
- Settings per shop, status filter, test button, Romanian translation.

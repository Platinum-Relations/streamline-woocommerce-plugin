# Changelog

## 0.4.0

First public release.

- Sends each paid WooCommerce order to the store's Streamline POS registers as a paid
  pickup order. The website order number, every option the customer picked and the
  customer's note go with it.
- Puts a notice on the registers for each order. If an order cannot go in, the notice
  tells staff to ring it in by hand.
- Waits for the store to open for orders placed while it is closed for online orders.
  Retries network and server trouble, and never sends the same order twice.
- Maps website products and variations to the register's own items. **Check mapped
  items** compares Streamline's price with the website's.
- Names the payment after the gateway ("Website, Authorize.Net"). For Authorize.net it
  also records the card brand and last 4.
- Gets updates from GitHub releases, which can be installed automatically.
- Works with WooCommerce's order tables (HPOS).

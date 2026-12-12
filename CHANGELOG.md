# Changelog

## 0.4.2

- Every order is recorded in Streamline for exactly what the customer was charged. A
  register item priced before tax can round a cent differently when bought two or three
  at a time. When a mapped line doesn't price to the cent, that line goes in as its Website
  copy, whose price includes tax.
- **Check mapped items** also prices two of each, and says which items go in as their
  Website copy when bought in multiples.

## 0.4.1

- Web orders no longer put any notice on the registers, so a register is never interrupted
  mid-sale. Orders appear in the registers' Online Orders list. An order that cannot go in
  gets a note on the website order saying to ring it in.
- The key no longer needs **Send notices**.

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

# Streamline POS for WooCommerce

A WordPress plugin that sends each paid WooCommerce order to the store's Streamline POS
registers as a paid pickup order. Every option the customer picked goes with it, and the
order appears in the registers' **Online Orders** list.

**Download:** [streamline-woocommerce.zip](https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/latest/download/streamline-woocommerce.zip) (latest release)

## Install

1. In Streamline, open **Online Center** and turn **Online ordering** on.
2. Go to **Website & API → Server API**, click **Make a secret key**, tick **Read orders**,
   **Place orders** and **Record payments**, and copy the key. It is shown once.
3. In WordPress, go to **Plugins → Add New → Upload Plugin** and choose
   `streamline-woocommerce.zip`. Activate it. WooCommerce must be active.
4. Go to **WooCommerce → Streamline**, paste the key, and click **Save**.
5. Click **Price one product** to check the connection. Nothing is saved and nothing
   reaches the registers.

A host that keeps secrets in files can set them in `wp-config.php` instead. These win over
the settings screen:

```php
define( 'STREAMLINE_API_BASE', 'https://stlpos.com/api/commerce/v1' );
define( 'STREAMLINE_SECRET_KEY', 'sk_...' );
```

## What happens to an order

- When an order is paid (on approval, or when a held charge is released), the plugin asks
  Streamline for the price, then places the order with an external payment named after
  the gateway ("Website, Authorize.Net"). The website order number becomes the order's
  reference.
- The customer's choices and note go in the order's special instructions.
- The shopper's confirmation page never waits: the plugin sends the order after the page
  has been delivered.
- An order placed while the store is closed for online orders waits and goes in when it
  opens. It is retried every 30 minutes for up to 20 hours.
- Network trouble or a busy server is retried, with longer waits each time. The same
  order is never taken twice.
- An order that cannot go in gets a note on the website order saying to ring it in at the
  register. The plugin never puts a pop-up or alert on the registers.
- Staff can send any paid order by hand: **Order actions → Send to the Streamline register**.

## Matching website items to register items

On the settings screen, map a website product (or variation) to the register item it
should ring as. Put one per line, website id `=` Streamline item id:

```
1234 = 56789   # Dessert Bar -> To Go Dessert Bar
```

A mapped item arrives as the register's own item, so sales by item and category count
website and counter sales together. **Check mapped items** prices each one through
Streamline and compares it with the website price.

A website item that is not mapped arrives as its copy in the store's Website category in
Streamline. That copy's SKU is `WEB-<WooCommerce id>`.

## Updates

New versions appear on the **Plugins** screen like any other update. Click
**Enable auto-updates** next to the plugin to have WordPress install them on its own.
The plugin reads `update.json` from the latest GitHub release and installs only zips
published by this repository.

## Releasing

1. Change `Version:` in `streamline-woocommerce/streamline-woocommerce.php`.
2. Add a `## X.Y.Z` section at the top of `CHANGELOG.md`.
3. Commit, then tag and push: `git tag vX.Y.Z && git push origin vX.Y.Z`.

The release workflow runs the tests and checks that the tag matches the version. It then
publishes the zip, `update.json` and checksums.

## Development

```sh
php tests/run.php   # tests for request building, mapping and release manifests
bin/build           # builds dist/ the way a release does
```

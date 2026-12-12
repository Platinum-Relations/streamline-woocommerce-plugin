# Streamline POS for WooCommerce

Your website orders go straight into your Streamline POS registers: paid, itemised, and
with every choice the customer made. Staff don't retype anything.

<p align="center"><img src="docs/images/how-it-works.svg" alt="Customer orders on the website, this plugin sends the paid order to Streamline, Streamline records a paid pickup order, staff see it in Online Orders on the register" width="900"></p>

<p align="center"><a href="https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/latest/download/streamline-woocommerce.zip"><b>⬇ Download streamline-woocommerce.zip</b></a> &nbsp;·&nbsp; <a href="https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases">What's new</a></p>

**Contents**
[What you need](#what-you-need) ·
[Install](#install) ·
[What happens to an order](#what-happens-to-an-order) ·
[Matching items](#matching-website-items-to-register-items) ·
[Prices and tax](#prices-and-tax) ·
[Updates](#updates) ·
[Troubleshooting](#troubleshooting) ·
[What is sent](#what-is-sent-to-streamline) ·
[Security](#security) ·
[Other websites and systems](#other-websites-and-systems) ·
[FAQ](#faq) ·
[Development](#development)

---

## What you need

- A WordPress site with **WooCommerce** (WordPress 6.0 or later, PHP 7.4 or later) on **https**.
- Any WooCommerce payment gateway. Authorize.net, Stripe, Square and PayPal all work, because
  the plugin acts once WooCommerce marks the order paid.
- A Streamline store with **Online ordering** turned on.
- About five minutes.

## Install

### 1. Make a key in Streamline

In the Streamline back office, open **Online Center** and turn **Online ordering** on. Then
go to **Website & API → Server API**.

- If you see the **Streamline POS for WooCommerce** panel, click **Make a key for it**.
- Otherwise, click **Make a secret key** and tick **Read orders**, **Place orders** and
  **Record payments**.

Copy the key. **It is shown only once.** If you lose it, make a new one and revoke the old one.

### 2. Upload the plugin to WordPress

Download [`streamline-woocommerce.zip`](https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/latest/download/streamline-woocommerce.zip).
In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip, click
**Install Now**, then **Activate**. Don't unzip it first.

<img src="docs/images/upload.png" alt="WordPress Upload Plugin screen with Choose File and Install Now" width="640">

### 3. Paste the key

Go to **WooCommerce → Streamline**, paste the key into **Secret key**, and click **Save**.
Leave **API address** as it is unless your Streamline contact gives you a different one.

<img src="docs/images/settings.png" alt="The WooCommerce → Streamline settings screen: API address, Secret key, the item mapping box, and the check buttons" width="760">

### 4. Check it works

Click **Price one product**. The plugin asks Streamline to price one of your products the
way an order would be priced. Nothing is saved and nothing reaches the registers. You
should see:

<img src="docs/images/connected.png" alt="Connected. Regular Salad (WEB-1321): website $15.00, Streamline $15.00. They match." width="760">

### 5. Turn on automatic updates

On the **Plugins** screen, click **Enable auto-updates** next to Streamline POS for
WooCommerce. New versions then install on their own. See [Updates](#updates).

You're done. The next paid order goes to the registers.

## What happens to an order

1. **The customer pays** on your website.
2. **The plugin sends the order** to Streamline as soon as the customer's confirmation page
   has loaded, so the customer never waits on it.
3. **Streamline records a paid pickup order.** It uses your register items, prices and
   taxes, so the order is in your sales reports like any other.
4. **Staff see it in Online Orders** on the register, with the website order number, every
   choice the customer made and the customer's note.
5. **The website order gets a note** with the register ticket number:

<img src="docs/images/order-note.png" alt="Order note: Streamline: in the register as ticket ONORD-58188552 ($24.50)." width="400">

What it does for you:

- **No pop-ups.** The plugin never puts an alert on the registers, so a sale in progress is
  never interrupted.
- **Never twice.** Each website order is sent with its own key, so a retry can never make a
  second register order.
- **Closed is fine.** An order placed while the store isn't taking online orders waits and
  goes in when it opens. It is retried every 30 minutes for up to 20 hours.
- **Hiccups retry on their own.** Network trouble or a busy server is retried, with longer
  waits each time.
- **Send by hand.** To send an order yourself, open it and choose
  **Order actions → Send to the Streamline register**. If it is already in, the plugin says
  so and doesn't send it again.

## Matching website items to register items

Each website product can arrive at the register as **the register's own item**: the same
item staff ring at the counter. Sales by item and by category then count website and
counter sales together.

On **WooCommerce → Streamline**, list one match per line: the website product (or
variation) id, `=`, and the Streamline item id. Anything after `#` is a note for people.

```
1675 = 52470   # Dessert Bar -> To Go Dessert Bar
1433 = 50192   # Cheese Quesadilla -> Quesadilla
```

- **Website id:** in **Products**, hover over a product. Its id shows under the name.
- **Streamline item id:** your Streamline contact can send the list. A picker that shows
  your register items by name, so you never type a number, is coming in the next version.

Click **Check mapped items** to compare each one's Streamline price with the website price:

<img src="docs/images/check-mapped.png" alt="Check mapped items: each website item, its website price, the register item and its Streamline price, with Match" width="760">

A website item you haven't matched still goes in. It arrives as its copy in your store's
**Website** category in Streamline (SKU `WEB-<website id>`), so no order is ever refused
for a missing match.

## Prices and tax

Every order is recorded in Streamline for exactly what the customer was charged.

- Streamline prices each order with your register items and your taxes.
- A register item whose price has tax added on top can round a cent differently when
  bought two or three at a time ($7.01 for two $3.50 items). When a matched line doesn't
  price to the cent, that line goes in as its **Website copy** instead. Its price already
  includes tax, so it multiplies exactly.
- **Check mapped items** prices one and two of each item and tells you which items do
  this. To keep such an item on the register's own item at every quantity, price it in
  Streamline with tax included.
- Website coupons and fees aren't copied to Streamline. When the website's total differs
  for that reason, the register order's notes show both amounts.

## Updates

New versions show on the **Plugins** screen like any other plugin update.

<img src="docs/images/plugins-screen.png" alt="Plugins screen: Streamline POS for WooCommerce with Disable auto-updates, Automatic update scheduled, and There is a new version available" width="760">

- **Enable auto-updates** lets WordPress install each new version on its own, usually
  within a day of the release.
- **update now** installs it straight away. Your settings are kept.
- **View details** links to what changed. Every version is listed under
  [Releases](https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases).

The plugin checks this repository's latest release and installs only zips published here.

## Troubleshooting

Look at the website order's notes first. Every attempt writes a note that starts with
**Streamline:**.

| The note or check says | What it means | What to do |
|---|---|---|
| `the store is closed now; this order goes to the register when it opens` | The store isn't taking online orders right now. | Nothing. It goes in when the store opens. |
| `NOT sent … online_ordering_off` | Online ordering is off in Streamline. | Online Center → turn on **Online ordering**, then **Order actions → Send to the Streamline register**. |
| `NOT sent … item_not_found` or `sku_ambiguous` | Streamline has no item for that website product. | Match it to a register item, or ask your Streamline contact to add its Website copy. Then send it by hand. |
| `NOT sent … item_unavailable` | The item isn't set to sell online in Streamline. | Turn on **Sell online** for it in Streamline's Online Center. |
| `NOT sent … insufficient_stock` | Streamline counts that item's stock and has none. | Restock it, or allow online overselling for the store. |
| `401 invalid_key` | The key is wrong or was revoked. | Make a new key in Streamline and paste it again. |
| `403 permission_missing` | The key can't do one of the steps. | In Streamline, give the key **Read orders**, **Place orders** and **Record payments**. |
| `try N failed (…), trying again shortly` | A network or server hiccup. | Nothing. It retries on its own. |
| `not sent, no secret key is set` | The plugin has no key yet. | Paste one on **WooCommerce → Streamline**. |
| `not sent, the order is not paid` | You tried to send an unpaid order. | Only paid orders go to the register. |

An order that is **NOT sent** must be rung in at the register by hand. The plugin never
sends a register alert, so check the website's orders, or WooCommerce's own new-order
emails, if you are unsure.

## What is sent to Streamline

For each paid order, and nothing else:

- the website order number, the items and quantities, each item's chosen options, and the
  customer's note;
- the customer's name, email and phone, which go on the register order;
- the payment: amount, gateway name, authorization code and transaction id, and the card
  brand and last 4 digits when the gateway reports them.

**Never sent:** card numbers, security codes, passwords, or anything about customers who
haven't placed a paid order.

## Security

- **The key** is stored in your WordPress database, or in `wp-config.php` if you prefer
  (see below). The settings screen shows only its first and last characters, never the
  whole key.
- **Only https.** The plugin talks only to the API address on its settings screen, and
  that address must start with `https://`.
- **Narrow permissions.** The key can only price items, place orders, record their
  payments and read orders back by ticket number, for your store alone. It can't list your
  catalog, change prices, issue refunds or see other stores.
- **Revoke any time.** In Streamline, open **Website & API → Server API** and click
  **Revoke**. The website is refused from its next request.

To keep the key in a file instead of the database, add this to `wp-config.php`. These
values win over the settings screen:

```php
define( 'STREAMLINE_API_BASE', 'https://stlpos.com/api/commerce/v1' );
define( 'STREAMLINE_SECRET_KEY', 'sk_...' ); // your key
```

## Other websites and systems

Not on WooCommerce? Any website or system that can make an HTTPS request can do what this
plugin does, using the same key and three calls. Keep the key on your server, never in a
web page.

```sh
export STREAMLINE_SECRET_KEY=sk_...   # from Website & API → Server API
API=https://stlpos.com/api/commerce/v1

# 1. Price the items (nothing is saved)
curl $API/quote -H "Authorization: Bearer $STREAMLINE_SECRET_KEY" -H "Content-Type: application/json" \
  -d '{"order_type":"pickup","items":[{"variant_id":50192,"quantity":1}]}'

# 2. Place the order, paid with your own processor's authorization.
#    The Idempotency-Key makes a retry safe: the same key never makes a second order.
curl $API/orders -H "Authorization: Bearer $STREAMLINE_SECRET_KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: my-site-order-1001" \
  -d '{"items":[{"variant_id":50192,"quantity":1}],"order_type":"pickup",
       "customer_name":"Sam Smith","special_instructions":"No onions",
       "external_reference":"WEB-1001","expected_total_cents":500,
       "payments":[{"type":"external","amount_cents":500,"label":"Website",
                    "authorization":"A1B2C3","reference":"80012345"}]}'

# 3. Read it back by its ticket number
curl $API/orders/ONORD-12345678 -H "Authorization: Bearer $STREAMLINE_SECRET_KEY"
```

Items can be named by `variant_id`, `sku` or `upc`. Building your own cart and taking
payment on your own pages instead? Use Streamline Checkout: open **Website & API** in the
back office for the snippet.

## FAQ

**Does it change my checkout?** No. Customers pay exactly as they do now.

**Does it work with my payment gateway?** Yes. It acts when WooCommerce marks an order
paid, whatever the gateway. For Authorize.net it also records the card brand and last 4.

**Will the register beep or pop up?** No. Web orders appear in **Online Orders** and never
interrupt a sale.

**Pickup or delivery?** Orders arrive as pickup orders.

**One website, several stores?** One key belongs to one store. Each store needs its own
website or its own key.

**What if I uninstall it?** Orders stop going to Streamline. Nothing already in
Streamline changes. Revoke the key in Streamline as well.

**Is my key in this repository?** No. This repository holds no keys, passwords or store
data. Every key and id shown here is an example.

## Development

```sh
php tests/run.php   # tests for building requests, the item mapping and release manifests
bin/build           # builds dist/ exactly as a release does
```

### Releasing

1. Change `Version:` in `streamline-woocommerce/streamline-woocommerce.php`.
2. Add a `## X.Y.Z` section at the top of `CHANGELOG.md`.
3. Merge to `main`, then tag and push: `git tag vX.Y.Z && git push origin vX.Y.Z`.

The release workflow runs the tests and checks that the tag matches the version. It then
publishes `streamline-woocommerce.zip`, `update.json` and checksums. Installed sites see
the new version within hours.

# Streamline POS for WooCommerce

Your website orders go straight into your Streamline POS registers: paid, itemised, and
with the customer's note and choices. Staff don't retype anything.

<p align="center"><img src="docs/images/how-it-works.svg" alt="Customer orders on the website, this plugin sends the paid order to Streamline, Streamline records a paid pickup order, staff see it in Online Orders on the register" width="900"></p>

<p align="center"><a href="https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/latest/download/streamline-woocommerce.zip"><b>⬇ Download streamline-woocommerce.zip</b></a> &nbsp;·&nbsp; <a href="https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases">What's new</a></p>

**Contents**
[What you need](#what-you-need) ·
[Install](#install) ·
[What happens to an order](#what-happens-to-an-order) ·
[Matching items](#matching-website-items-to-register-items) ·
[Prices and tax](#prices-and-tax) ·
[Take cards through Streamline](#take-cards-through-streamline) ·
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
  **Record payments**. If your Streamline lists them, also tick **Read the catalog** (so the
  plugin can find your register items by name) and **Add option groups to items** (so it can
  set up add-ons for you, only when you click to).

Copy the key. **It is shown only once.** If you lose it, make a new one and revoke the old one.

### 2. Upload the plugin to WordPress

Download [`streamline-woocommerce.zip`](https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/latest/download/streamline-woocommerce.zip).
In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip, click
**Install Now**, then **Activate**. Don't unzip it first.

<img src="docs/images/upload.png" alt="WordPress Upload Plugin screen with Choose File and Install Now" width="640">

### 3. Paste the key

Go to **WooCommerce → Streamline** (or click **Open** under the plugin on the **Plugins**
screen). Until a key is added, the screen says so and points you to it: click **Add the
key**, paste it into **Secret key**, and click **Save the key**.

<img src="docs/images/connect.png" alt="The Streamline screen in WordPress before a key is added: Not connected yet, with Connect this website to Streamline and an Add the key link" width="760">

### 4. Check it works

The band at the top turns green and says **Sending orders to the registers**. **Overview**
shows who the key belongs to, how many website items are matched, and each recent paid
order with its register ticket:

<img src="docs/images/overview.png" alt="Overview: Connected to Streamline, 4 of 25 website items matched, version 0.5.0, and recent paid orders with their register ticket numbers" width="760">

### 5. Match your items (optional)

Open **Items** to match website products to the items staff ring at the counter. See
[Matching items](#matching-website-items-to-register-items). Anything you don't match still
goes in, as a Website item at the website's price.

You're done. The next paid order goes to the registers. New versions install on their own;
see [Updates](#updates).

## What happens to an order

1. **The customer pays** on your website.
2. **The plugin sends the order** to Streamline as soon as the customer's confirmation page
   has loaded, so the customer never waits on it.
3. **Streamline records a paid pickup order.** It uses your register items, prices and
   taxes, so the order is in your sales reports like any other.
4. **Staff see it in Online Orders** on the register, with the website order number, when
   the customer placed it, the customer's note, and each item with its choices.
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
- **Pause any time.** **Settings → Send paid orders to the registers** switches sending
  off and on. Orders paid while it is off stay on the website only.

<img src="docs/images/settings.png" alt="Settings: the connected store key, and how orders arrive: Send paid orders to the registers switched on, pickup, sent at opening when closed, no alerts on the register" width="760">

## Matching website items to register items

Each website product can arrive at the register as **the register's own item**: the same
item staff ring at the counter. Sales by item and by category then count website and
counter sales together.

**WooCommerce → Streamline → Items** lists your website menu: every product and variation,
with its price and the choices customers make. Next to each is the register item it goes
in as.

<img src="docs/images/items.png" alt="Items: website products with their prices and choice groups, each joined by an arc to its register item, with Ready or Not matched" width="760">

- **Ready**: matched, and Streamline prices it the same as the website.
- **Needs a look**: matched, but the price differs or the register item isn't sold online.
- **Not matched**: goes in as a Website item at the website's price.

Click a product to match it. Search your register items by name and pick the item and its
variant. (If your Streamline can't search yet, type the item number from the item's page
in Streamline and click **Find**.) The drawer prices it at one, two and three, the way an
order would be, and shows how it will look in Online Orders. Click **Save match**.

**Sell it as a Website item instead** removes a match.

A website item you haven't matched still goes in. It arrives as its copy in your store's
**Website** category in Streamline (SKU `WEB-<website id>`), so no order is ever refused
for a missing match.

### Choices become add-ons

The choices customers make on the website go onto the register line as add-ons, under the
item: dressings, toppings, sides, a typed note. The plugin reads them from **Advanced Product
Fields** for WooCommerce, and from the order line's details for other add-on plugins.

<img src="docs/images/match-choices.png" alt="The match drawer for Regular Salad: its choice groups (Dressing, Cheese, Salads, Cold meats, Beans, Veggies, Sprinkle add ons), each with its choices" width="760">

- Choices go by name, on every line, including an item that goes in as its Website copy.
  Where the register item has an add-on group with the same name, the choices land on the
  line. A choice it has no group for is kept on the line as a note in the customer's
  words. Keeping add-ons on website orders needs a Streamline update.
- If the register item is missing a group or a choice, the drawer shows which ones. Click
  **Add to** *item* and the plugin creates them in Streamline, named exactly as on the
  website. Nothing is created until you click, and prices are never changed.
- A choice the register doesn't have never stops an order.

### The order's notes

The register order's notes start with the website order number, when the customer placed
it (in the store's time) and the customer's own note, then list every item with its choices. Streamline keeps 1,000 characters of notes,
or 10,000 once it has the update that raises it (the plugin asks Streamline before each
order). One salad with every topping is longer than 1,000. When the choices don't all fit:

- every item is still listed, and items with only a few choices are shown in full;
- under an item whose choices don't all fit, a line says how many more there are
  (`+43 more choices`);
- the last line says how many in all, and which website order has them
  (`... 127 more choices on website order #2061`).

The customer's note always comes first, so a long order never pushes it out.

## Prices and tax

Every order is recorded in Streamline for exactly what the customer was charged.

- Streamline prices each order with your register items and your taxes.
- A register item whose price has tax added on top can round a cent differently when
  bought two or three at a time ($7.01 for two $3.50 items). When a matched line doesn't
  price to the cent, that line goes in as its **Website copy** instead. Its price already
  includes tax, so it multiplies exactly.
- The **Price check** in each item's drawer prices one, two and three and marks any
  quantity that differs. To keep such an item on the register's own item at every
  quantity, price it in Streamline with tax included.
- Website coupons and fees aren't copied to Streamline. When the website's total differs
  for that reason, the register order's notes show both amounts.

## Updates

New versions install on their own. On the Streamline screen, **Settings → Install updates
automatically** is on when you install the plugin; switch it off to install updates yourself. WordPress then
installs each new version within about 12 hours, and keeps your settings.

Some hosts (Hostinger, for example) manage plugin updates themselves and may hide
WordPress's own auto-update switch. The plugin's setting still asks WordPress for automatic
updates; the host has the last word.

New versions also show on the **Plugins** screen like any other plugin update:

<img src="docs/images/plugins-screen.png" alt="Plugins screen: Streamline POS for WooCommerce with Disable auto-updates, Automatic update scheduled, and There is a new version available" width="760">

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

## Take cards through Streamline

**Card (Streamline)** is a payment method of its own. The customer types their card into
Datacap's secure frame on your checkout page; your website only ever gets a one-time token
for it. Streamline charges that token through your store's own Datacap account while it
places the order, so the order reaches the registers already paid. Because card numbers
never touch your website, Streamline and Datacap carry the card-data side of PCI
compliance for these payments.

To offer it:

1. In Streamline, **Online Center → Payments**: turn on online card payment with Datacap.
2. In Streamline, **Online Center → Website & API → Server API**: tick **Charge cards** on
   this website's key.
3. In WordPress, **WooCommerce → Settings → Payments → Card (Streamline)**: switch it on.

The plugin asks Streamline whether your account can take cards online. Until it can,
Card (Streamline) still shows, on the plugin's Overview and on its settings screen, greyed
out with the reason: for example, that the account has no Datacap online credentials (Pay
API key and token key) yet, that online card payment is switched off, or that this
website's key may not charge cards. Its switch stays locked until then.

Your other payment methods stay as they are; the plugin never switches one off.

### Apple Pay

With Card (Streamline) on, the checkout can also open with an **Express checkout** Apple Pay
button, above the customer's details (Safari on iPhone, iPad and Mac). A customer who taps
it types nothing: the name, email, phone and address they share in the Apple Pay sheet fill
the checkout's fields (fields they already typed are kept). Apple Pay gives Datacap the same
kind of one-time token as the card frame, and Streamline charges it the same way; the order
and its note say it was paid by Apple Pay. It is offered on the checkout page, not on **Pay
for order**. Browsers that can't pay with Apple Pay see the checkout as before.

To offer it:

1. Datacap's **PSCS**, the store's e-commerce deployment: enter this website's domain (for
   example `www.example.com`) in **Apple Pay Partner Merchant Domain** and press
   **Continue** to verify it. Apple checks the domain by fetching Datacap's file from
   `https://<your domain>/.well-known/apple-developer-merchantid-domain-association`; this
   plugin answers that address with Datacap's file, so there is nothing to upload. If a
   caching plugin is on, purge its cache first.
2. Datacap gives the **Apple Pay merchant ID** once the domain is verified. In Streamline,
   **Online Center → Merchant accounts**: add it to the eCommerce account.
3. In WordPress, **WooCommerce → Settings → Payments → Card (Streamline)**: tick **Offer
   Apple Pay**. It is locked until Streamline has the merchant ID.

The button shows only in a browser that can pay with Apple Pay. Whether Apple accepted the
domain shows only when a customer taps it, so try it once from an iPhone after step 3. The
Apple Pay sheet stays open until the order is placed: it closes as paid only when it went
through, and otherwise with "Payment not complete" and the reason on the checkout page.

- **Declined:** the customer sees "Your card was declined" and can try another card, now
  or later from the order's **Pay for order** link. The register order waits, unpaid, and
  is paid by the next card. Streamline cancels one left unpaid as abandoned.
- **Store closed for online orders:** nothing is charged, and the customer sees when it
  opens.
- **Totals that differ:** Streamline charges its own total for the order, so a card is
  only taken when it matches the website's. With a coupon, fee or shipping on the order
  (which aren't sent to Streamline), the customer is asked to choose another method.
- **No clear answer from the card processor:** the same request is asked again before any
  other card, so nobody is charged twice.
- **Refunds:** at a register or in the Streamline back office. There is no Refund button in
  WooCommerce for these orders, and each order's notes say so.
- Works on the classic checkout (the `[woocommerce_checkout]` shortcode). The block
  checkout is next.

## Payment checks

The plugin's Overview has a **Payments & security** panel, and the same findings appear in
**Tools → Site Health** under "Payments (Streamline)". From what the plugin can see on your
website, it lists each payment method switched on and how it takes card details, and checks:

- **Card details typed on your own checkout page.** A method such as Authorize.Net's
  Accept.js shows its card fields on your website's page, which puts the website in PCI
  scope under SAQ A-EP. The finding says what that asks of you and recommends Card
  (Streamline), whose frame keeps card numbers off your website.
- **Payment debug logging in a live store.** A payment method writing a debug log while it
  takes real payments keeps payment requests and answers on your server. This one is
  critical: it also shows as a notice on WooCommerce screens, to people who manage the
  store, until it is fixed or dismissed. A dismissed notice comes back if another method
  turns its log on.
- **Updates waiting**, while card fields are on your page.

These checks report what the plugin can see. They are not a PCI compliance assessment, and
PCI compliance stays the merchant's responsibility.

The plugin also sends them to Streamline, which shows them with this website's key in
**Online Center → Website & API**: the payment methods and how each takes card details,
and each check, never a setting's value. They are sent once a day, a minute after a payment
method's settings change, and when the plugin's Overview is opened.

## What is sent to Streamline

For each paid order, and nothing else:

- the website order number and when it was placed, the items and quantities, each item's chosen options (as
  add-ons on the line, and listed in the notes, where any that don't fit are counted), and
  the customer's note;
- the customer's name, email and phone, which go on the register order;
- the payment: amount, gateway name, authorization code and transaction id, and the card
  brand and last 4 digits when the gateway reports them.

With Card (Streamline), the order also carries the one-time token from Datacap's frame and
the billing ZIP code, for the card issuer's address check.

Once a day, and when they change, the payment checks above: each payment method's name and
how it takes card details, the checks' findings, the WooCommerce and plugin versions, and the
website's address.

**Never sent:** card numbers, security codes, passwords, a payment method's settings, or
anything about customers who haven't placed a paid order.

## Security

- **The key** is stored in your WordPress database, or in `wp-config.php` if you prefer
  (see below). The settings screen shows only its first and last characters, never the
  whole key.
- **Only https.** The plugin talks only to the API address on its settings screen, and
  that address must start with `https://`.
- **Narrow permissions.** The key can only price items, place orders, record their
  payments and read orders back by ticket number, for your store alone. It can't change
  prices, issue refunds or see other stores. With **Read the catalog** it can also list the
  items your store sells online; with **Add option groups to items** it can add add-on
  groups and choices to an item, and nothing else.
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

**Do I have to match every product?** No. An unmatched product goes in as a Website item
at the website's price. Matching puts it on the register's own item, so item and category
sales count website and counter sales together.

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
php tests/run.php   # tests for building requests, matching, add-ons and release manifests
bin/build           # builds dist/ exactly as a release does
```

### Releasing

1. Change `Version:` in `streamline-woocommerce/streamline-woocommerce.php`.
2. Add a `## X.Y.Z` section at the top of `CHANGELOG.md`.
3. Merge to `main`, then tag and push: `git tag vX.Y.Z && git push origin vX.Y.Z`.

The release workflow runs the tests and checks that the tag matches the version. It then
publishes `streamline-woocommerce.zip`, `update.json` and checksums. Installed sites see
the new version within hours.

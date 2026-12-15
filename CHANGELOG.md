# Changelog

## 0.8.0

- **Express checkout with Apple Pay.** The Apple Pay button now sits at the top of the
  checkout, above the customer's details, instead of at the bottom with the card. A customer
  who pays with it types nothing: the name, email, phone and address they share in the Apple
  Pay sheet fill the checkout's fields. Fields they already typed are kept, and the address
  is taken whole, so the state WooCommerce pre-selects is replaced by the customer's own.
- The amount the Apple Pay sheet shows follows the order total as the checkout updates.
- Browsers that can't pay with Apple Pay see the checkout exactly as before.

## 0.7.0

- **Apple Pay with Card (Streamline).** In Safari on iPhone, iPad and Mac, the checkout
  can show the Apple Pay button above the card frame. Datacap's Apple Pay gives the same
  kind of one-time token, Streamline charges it the same way, and the payment is recorded
  as Apple Pay. Switch it on with **Offer Apple Pay** in Card (Streamline)'s settings; it
  is locked until the store's Streamline eCommerce account has its Apple Pay merchant ID.
  The Apple Pay sheet closes as paid only once the order went through.
- **Apple's domain check, answered by the plugin.** The website now serves Datacap's
  domain-verification file at `/.well-known/apple-developer-merchantid-domain-association`
  while it is connected to Streamline, so the domain can be verified in Datacap's PSCS
  without uploading anything. The file is fetched from Datacap and refreshed weekly; a file
  uploaded by hand is still served first.
- Card (Streamline)'s settings show where the file is served and whether Streamline has
  the Apple Pay merchant ID.

## 0.6.0

- **Card (Streamline), a new payment method.** Customers type their card into Datacap's
  secure frame on the checkout page, and Streamline charges it through the store's own
  Datacap account while it places the order at the registers. Card numbers never reach the
  website. Switch it on in WooCommerce → Settings → Payments next to any other method;
  nothing else is switched off. It is offered once the website's Streamline key may charge
  cards ("Charge cards") and the store takes cards online.
- **Whether the account can take cards, asked automatically.** The plugin asks Streamline
  whether the account has what online card payment needs. Until it does, Card
  (Streamline) still shows as the recommended method, greyed out with the reason (no
  Datacap online credentials yet, online card payment switched off, or a key that may not
  charge cards), and its switch stays locked.
- **Payments & security checks.** A new panel on the Overview, and in Site Health, lists
  each payment method and how it takes card details, and flags card fields typed on the
  website's own page (SAQ A-EP scope), payment debug logging left on in a live store
  (critical, also a dismissable notice on WooCommerce screens), and updates waiting while
  card fields are on the page. They report what the plugin can see, not a compliance
  verdict.
- **The checks are sent to Streamline**, which shows them with the website's key in Online
  Center → Website & API: once a day, a minute after a payment method's settings change,
  and when the Overview is opened. Only method names, how each takes card details, and the
  findings; never a setting's value. A Streamline without its update is asked again only
  when they change or a day later.
- A declined card keeps the register order open and unpaid. The customer can try another
  card at once, or later from the order's "Pay for order" link, and the same register
  order is paid. One left unpaid is cancelled by Streamline as abandoned.
- Nothing is charged when the store is closed for online orders (the customer sees when it
  opens), or when Streamline's total for the order is not the website's (coupons, fees and
  shipping are not sent to Streamline).
- A payment that gets no clear answer is asked again, unchanged, before any other card, so
  a customer is never charged twice.
- Refunds for these orders are done at a register or in the Streamline back office.
- Classic checkout. The block checkout comes next.

## 0.5.3

- **When the customer placed the order.** Each order now tells Streamline when the
  customer placed it on the website, and the notes start with it ("WEBSITE ORDER #1662 -
  placed Oct 19, 11:42 AM - paid online"). An order placed after hours waits for the
  store to open, so it can reach the registers hours after it was placed; the registers
  now show the website's time, not only the time it arrived. A Streamline without its
  update ignores the time and places the order as before.
- The notes give that time in the store's own time zone, as Streamline publishes it, so
  a WordPress left on UTC still reads "10:34 AM" for a morning order, not "5:34 PM".

## 0.5.2

- **The customer's note comes first.** The register order's notes now start with the
  website order number and the customer's own note, so a long order can't push it out.
  Before, it came last, and on a big order it was the first thing cut.
- **Room for every choice.** The plugin asks Streamline how long an order's notes may be
  and fills them: 10,000 characters once Streamline has its update, 1,000 before it.
- **Choices that don't fit in the notes are counted.** One salad with every topping is
  longer than 1,000 characters. Every item is still listed. Under an item whose choices
  don't all fit, a line says how many more there are, and the last line names the website
  order that has them all. Items with a few choices are shown in full first.
- **Website copies keep their add-ons.** An item that goes in as its Website copy (one
  with no match, or a matched item bought two or more at a time, to keep the price to the
  cent) now carries the customer's choices as add-ons too.
- Typed answers up to 1,000 characters and choice names up to 255 are sent whole, which
  is what Streamline keeps (they were cut at 200 and 100).
- Correction: the 0.5.0 notes below said every choice also travels in the order's notes.
  That was true only for orders whose notes fit in 1,000 characters.

## 0.5.1

- **Dashboard → Updates → Check again** finds a new release right away. Before, the
  plugin kept its last answer for up to six hours, so a release could take that long to
  show.

## 0.5.0

- **A new WooCommerce → Streamline screen.** Overview shows the connection, setup and each
  recent paid order with its register ticket. Items lists the website menu with photos,
  prices and choices, next to the register item each goes in as. Settings and Help sit
  beside them. The item mapping box is gone: matches made in it carry over.
- **Match by clicking.** Click a product, search your register items by name (or type an
  item number), pick the variant, check the price at one to three, see how it will look in
  Online Orders, and save.
- **Choices become add-ons.** Each line carries the customer's choices as add-on groups
  (from Advanced Product Fields, or the line's details for other add-on plugins), so they
  land under the item on the register. They still travel in the order's notes too, and an
  unknown choice never stops an order.
- **Add-on groups on request.** When a register item is missing a website group or
  choice, **Add to** *item* creates it in Streamline, named as on the website.
- **Updates install automatically**, on by default, with a switch in Settings.
- **Send paid orders to the registers** can be switched off to pause sending.
- Searching register items and creating add-on groups need a Streamline update and two
  optional key permissions, **Read the catalog** and **Add option groups to items**. Until
  then the screen matches by item number and orders go in exactly as before.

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

=== Heave Invoice Manager for Pennylane ===
Contributors: heave
Tags: woocommerce, pennylane, invoice, accounting, vat
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Links each WooCommerce order to its Pennylane invoice. Customers download it from “My account”, and you check drafts, missing invoices and VAT.

== Description ==

Many WooCommerce stores let [Pennylane](https://www.pennylane.com/) issue their invoices. Pennylane numbers them, adds the legal mentions and books them in your accounting. But the invoices then exist only in Pennylane: your customers can't find them, and you can't easily tell which orders have one.

This plugin links each WooCommerce order to its Pennylane invoice. Your customers download the invoice from their account, and you can see which orders have no invoice, which ones are still in draft and which ones have an anomaly.

We built it for our own store and use it every day.

= How it works =

1. Your invoices are created in Pennylane, usually by Pennylane's built-in WooCommerce connection, with the WooCommerce order number as external reference.
2. Every 20 minutes, the plugin fetches the new invoices and links each one to its order.
3. Your customers find their invoice in “My account”, and can also get it by email. You follow everything from **WooCommerce > Pennylane**.

= For your customers =

* A “Download my invoice” button in “My account” on every order that has an invoice.
* An optional WooCommerce email that sends the PDF as soon as the invoice is ready, guest orders included.

= For the store manager =

* New Pennylane invoices are linked to their order in the background.
* Each order has an invoice box with its Pennylane status and buttons to fetch, finalize, create or email the invoice.
* Drafts are finalized by hand, after a confirmation, or automatically once the order is paid. Pennylane numbers invoices in date order, so a draft dated before your last finalized invoice is moved to today's date.
* When an invoice is missing, you can create the draft in Pennylane from the order, or create the drafts of every paid order of a period in one batch, then review and finalize them.
* If you don't use Pennylane's WooCommerce connection, the plugin can create the draft itself when an order is paid, and finalize it right away if you want.
* The VAT checks flag domestic orders charged without VAT, lines without VAT, wrong rates, intra-EU exemptions without a VAT number, and differences between WooCommerce, Pennylane and what your payment gateway collected (Stripe fees included). You can filter the results and export them to CSV for your accountant.

You still record payments by hand in Pennylane.

= Monitoring and troubleshooting =

All of this is in **WooCommerce > Pennylane**.

* The Dashboard tab shows, for the period you pick, which orders are paid without an invoice, still in draft, waiting to be linked or already paid in Pennylane. Amounts that don't match are flagged, and you can link or finalize orders one by one or in batch.
* The VAT checks run on any period. An optional alert adds an order note and emails you as soon as a new order has a VAT anomaly.
* The sync status shows the last run, its result, the number of invoices linked, consecutive failures and the last error. After the number of failed runs you set, you get an alert email, then a daily reminder until the sync works again.
* The connection test checks your API token in one click.
* The date range catch-up fetches the Pennylane invoices issued between two dates and links them, for past orders or after an outage.
* The matching diagnostic shows an order's data so you can find the field that holds the number sent to Pennylane.
* The PDF storage check confirms that the cache folder holds only PDFs and its protection files.
* The recent API errors list gives the HTTP code, error type and remaining rate limit of the last Pennylane calls. Errors are also written to **WooCommerce > Status > Logs**.
* Every link, unlink, finalization and date change is written to the order notes, with the reason.

= Security =

* Customers get the PDF through the plugin, which checks that they own the order. The Pennylane link is never shown.
* An invoice is linked only if it carries the order's exact reference and is neither cancelled nor a credit note.
* Only shop managers can finalize or create invoices, and the buttons always ask for confirmation.

= Requirements =

* WooCommerce 8.0 or later (compatible with HPOS and the Cart & Checkout blocks).
* A Pennylane account and an API token.
* Pennylane invoices that carry the WooCommerce order number as external reference.

This plugin is developed by Heave. It is not affiliated with, nor endorsed by, Pennylane. “Pennylane” is a trademark of its respective owner and is used here only to describe compatibility.

== External services ==

This plugin connects to the **Pennylane API** (`https://app.pennylane.com/api/external/v2`), operated by Pennylane SAS, to read and manage the customer invoices of your Pennylane account. That is what the plugin is for. Nothing is sent until you enter an API token.

What is sent, and when:

* **Every 20 minutes (background sync), on the dashboard and on the order screen**: requests to list and read customer invoices, filtered by date or by order number (external reference). Only your API token and these filters are sent.
* **When you finalize a draft** (button, or the optional automatic finalization): the invoice ID, and when needed the new invoice date.
* **When you create a missing invoice** (button or dashboard batch, always confirmed), **or when an order is paid** if you chose to let the plugin create invoices: the order number, date and amounts, the order lines (product names, quantities, prices, VAT rates, shipping and fees), and the customer's name, company, email address and billing address, which are used to find or create the customer in Pennylane.
* **When an invoice PDF is needed** (customer download, invoice email): the PDF is downloaded from the secure link returned by the Pennylane API, then cached on your server.

* Pennylane terms of service: https://www.pennylane.com/fr/conditions-generales
* Pennylane privacy policy: https://www.pennylane.com/fr/legal/privacy

The plugin does not send any data to its author and does not track usage.

== Installation ==

1. Check the requirements: WooCommerce must be active, and your Pennylane invoices must carry the WooCommerce order number as external reference.
2. In **Plugins > Add New Plugin**, search for “Heave Invoice Manager for Pennylane”, then install and activate it.
3. Create a Pennylane API token in **Pennylane > Settings > Connectivity > Developers**. Read access to customer invoices and customers is enough to show invoices. Add write access to customer invoices to finalize or create invoices, and to customers to create a missing customer.
4. Paste the token in **WooCommerce > Pennylane > Settings**. For better security, you can define it in `wp-config.php` instead: `define( 'PENNYLANE_SYNC_API_TOKEN', 'your-token' );`
5. Test the connection in the **Sync & tools** tab.
6. Check which field holds the order number. By default the plugin reads `_order_number`. In **Sync & tools > Matching diagnostic**, enter an order ID: if the number sent to Pennylane is in another field, copy its key into **Settings > Order number meta key**.
7. Link your past invoices with **Sync & tools > Fetch invoices for a date range**. After that, new invoices are linked automatically every 20 minutes.
8. Choose your options in **Settings**: who creates the invoices (Pennylane's WooCommerce connection, or this plugin when an order is paid), automatic finalization of paid orders, PDF cache duration, alert email and failure threshold.
9. If you want to email the PDF to your customers, enable the “Pennylane invoice” email in **WooCommerce > Settings > Emails**.

Then open the **Dashboard** tab on a recent period to check that every paid order has its invoice.

== Frequently Asked Questions ==

= Does this plugin create my invoices? =

Not by default. Pennylane creates them, usually through its built-in WooCommerce connection, and this plugin links them to their orders. If an invoice is missing, you can create it as a draft from the order or the dashboard.

If you don't use Pennylane's WooCommerce connection, choose “This plugin creates a draft invoice when an order is paid” in **Settings > Invoice creation**. Each paid order then gets its draft automatically, finalized right away if automatic finalization is on. This only applies to orders created after you turn it on. Never use both at the same time, or every order will get two invoices.

= What happens when the automatic creation fails? =

A temporary error (network, rate limit, Pennylane unavailable) is retried after 10 minutes, then after 1 hour. A definitive one (unsupported VAT rate, incomplete address, a Pennylane customer with the same email but another name, missing API access) is not retried. The reason is written in the order notes, shown on the order and in the dashboard, and emailed to the alert address. Fix the cause, then create the invoice from the order.

= My invoices don't carry the order number. Can I still use it? =

No. The order number in the external reference is what links an invoice to its order. Without it, invoices stay unlinked and the dashboard shows “Reference not found”. Check that the tool creating your invoices (for example Pennylane's WooCommerce connection) puts the WooCommerce order number in the external reference.

= How long before a new invoice shows up? =

Up to 20 minutes after it is issued in Pennylane. To get it right away, click “Fetch the invoice” in the invoice box of the order.

= Invoices are no longer linked. What should I check? =

Open **WooCommerce > Pennylane > Sync & tools**:

* **Sync status** shows the last run, the last error and the number of consecutive failures.
* **Test the connection** checks that your API token is still valid.
* **Recent API errors** lists the last failed calls. HTTP 429 means the Pennylane rate limit was hit (25 requests per 5 seconds); the plugin retries on the next run.

The sync relies on WP-Cron, which only runs when your site gets visits. On a low-traffic site, or if `DISABLE_WP_CRON` is set, trigger `wp-cron.php` from a server cron job. Once the issue is fixed, use **Fetch invoices for a date range** to catch up.

= Can the plugin change my invoices in Pennylane without me knowing? =

No. It only does two things in Pennylane: finalize a draft, and create a missing invoice as a draft. Both ask for confirmation, except automatic finalization of paid orders, which is off by default. Every action is written in the order notes. With a read-only API token, the plugin never writes to Pennylane.

= Does the plugin record payments in Pennylane? =

No. You record payments (matching them with the bank) by hand in Pennylane.

= Why was my draft re-dated when finalized? =

Pennylane numbers invoices in date order and refuses to finalize an invoice dated before the last finalized one. So an older draft is moved to today's date when it is finalized, and the order note records the change.

= Can customers download invoices for guest orders? =

The download button requires an account. For guest orders, enable the “Pennylane invoice” email, which sends the PDF as an attachment.

= Where are the PDFs stored? =

In `wp-content/uploads/pennylane-invoices/`, under random file names, protected by an `.htaccess` file on Apache. On Nginx, add a rule that denies access to this folder, for example `location ^~ /wp-content/uploads/pennylane-invoices/ { deny all; }`. Cached PDFs are deleted after the number of days set in the settings and downloaded again when needed, since the original stays in Pennylane.

= Does the plugin send data to Heave? =

No. The plugin only talks to the Pennylane API, does not send any data to its author and does not track usage.

== Changelog ==

= 1.1.0 =
* New: optional automatic creation of the draft invoice when an order is paid, for stores that don't use Pennylane's WooCommerce connection (Settings > Invoice creation). Finalized right away when automatic finalization is on.
* New: temporary failures of the automatic creation are retried; definitive ones are shown on the order and in the dashboard, and emailed to the alert address.
* New: “Create drafts” button in the dashboard, to create in one batch the draft invoices of every paid order without invoice of a period.
* Security: a reference that is both an order's number and another order's configured meta value is ambiguous and links nothing, on every path (sync, refresh, finalization).
* Security: the automatic creation no longer reuses an existing Pennylane customer on the basis of the buyer-typed email and name alone; the customer must be bound to the WooCommerce account, which happens when the plugin creates it or when a manager creates the invoice from the order screen.
* Security: the settings (API token) are no longer autoloaded, no copy of the token is kept in the database when the wp-config constant is defined, and the API client never follows redirects.
* Fix: the invoice download returns 404 instead of a fatal error for a refund id; the download link is no longer shown to a logged-in visitor who is not the order's customer; the matching diagnostic masks the configured key when it looks sensitive.

= 1.0.1 =
* Security: an invoice is linked to an order only when it is finalized, not cancelled, not a credit note, and carries the order's exact reference. A reference shared by several orders links nothing.
* Security: a link is removed when the invoice is cancelled, deleted or moved to another order in Pennylane (checked on refresh, range runs, downloads and manual emails). The order note tells why.
* Security: the cached PDF is tied to its invoice, so a replaced invoice is never served or emailed again.
* Security: creating a draft no longer reuses a Pennylane customer found only by email: the name must match too.
* Security: the VAT CSV export neutralizes formulas anywhere in a text cell.
* Fix: deleting a refund no longer causes a fatal error.

= 1.0.0 =
* First public release.

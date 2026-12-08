=== eFakturaPRO for WooCommerce ===
Contributors: efakturapro
Tags: woocommerce, invoice, efaktura, peppol, slovakia
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.1.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically issue invoices and proformas from WooCommerce orders via eFakturaPRO with QR Pay by square, PDF, and Peppol readiness.

== Description ==

**eFakturaPRO for WooCommerce** connects your WooCommerce store to your [eFakturaPRO](https://efakturapro.sk/) account using the official integration API. Whenever an order is placed or updated, the plugin sends the structured order data to eFakturaPRO to issue a compliant invoice or proforma invoice.

### Key Features

* **Automatic Invoice & Proforma Creation:** Automatically create a final invoice or proforma/advance invoice right after checkout (supports Classic Checkout as well as WooCommerce Checkout Blocks / Store API).
* **Email Delivery:** Optionally send the issued PDF and public document link directly to the customer using your connected email in eFakturaPRO.
* **Custom Field & Billing Mapping:** Map Slovak/Czech company identifiers (IČO, DIČ, IČ DPH) and variable symbols from WooCommerce order metadata, with a built-in mapping preview tool.
* **VAT & Non-VAT Support:** Supports standard WooCommerce tax rates as well as non-VAT payers (`0 %` / `NP`).
* **Shipping & Order Items:** Maps line items, discounts, and non-zero shipping cleanly.
* **Duplicate Protection:** Deterministic idempotency keys and order metadata prevent duplicate invoices on retries.
* **Manual Order Actions:** Resend or manually trigger invoice creation from the WooCommerce order actions menu.

== External services ==

This plugin connects to the **eFakturaPRO** cloud invoicing API to create and optionally email invoices on your behalf. No data is transmitted until you enable the plugin and configure your API key and endpoint.

* **Service URL:** `https://api.efakturapro.sk/api/v1/integrations/invoices` (or your configured eFakturaPRO API endpoint)
* **When data is sent:** When a WooCommerce order is created/processed (if automatic synchronization is enabled) or when you manually trigger an invoice action on an order.
* **Data sent:** Store order identifier, order number, currency, line items (product names, quantities, prices, VAT rates), shipping amount, customer billing details (name, email, address, optional company ID / VAT ID), and selected document/email settings.
* **Service provider:** APP development s.r.o. ([efakturapro.sk](https://efakturapro.sk/))
* **Terms of Use:** [https://efakturapro.sk/vseobecne-obchodne-podmienky/](https://efakturapro.sk/vseobecne-obchodne-podmienky/)
* **Privacy Policy:** [https://efakturapro.sk/ochrana-osobnych-udajov/](https://efakturapro.sk/ochrana-osobnych-udajov/)

== Installation ==

1. Upload the `efakturapro-woocommerce` folder to `/wp-content/plugins/` or install the ZIP file directly via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress (requires WooCommerce to be active).
3. Go to **WooCommerce > eFakturaPRO**.
4. Enter your eFakturaPRO API endpoint and API key (available in your eFakturaPRO account settings).
5. Choose your document type (Invoice or Proforma), delivery mode, and optional IČO / DIČ / IČ DPH field mapping, then click **Save changes**.

== Frequently Asked Questions ==

= Do I need an eFakturaPRO account? =
Yes. This plugin acts as a lightweight connector to your eFakturaPRO account. You can create a free or paid account at [app.efakturapro.sk](https://app.efakturapro.sk/?action=register).

= Does it support WooCommerce Checkout Blocks? =
Yes. The plugin supports both the classic WooCommerce checkout and the modern WooCommerce Checkout Block / Store API.

= How does it prevent duplicate invoices? =
Every synchronization uses a deterministic idempotency key (`woocommerce-order-{siteId}-{orderId}-{documentType}-{deliveryMode}`) and stores the created `efakturapro_invoice_id` in the WooCommerce order metadata.

= Can I map custom checkout fields for IČO, DIČ, and IČ DPH? =
Yes. In **WooCommerce > eFakturaPRO**, you can map billing fields or custom order meta keys and test the mapping directly against an existing order using the built-in preview.

== Screenshots ==

1. WooCommerce > eFakturaPRO settings page with API, document type, email, and field mapping options.
2. Built-in order mapping preview for IČO, DIČ, IČ DPH, and customer details.

== Changelog ==

= 0.1.13 =
* Added `readme.txt` and WordPress.org plugin directory metadata, external services disclosure, and stricter webhook signature verification.
* Added support for template selection, email body placeholders, managed webhook sync, and order mapping preview.

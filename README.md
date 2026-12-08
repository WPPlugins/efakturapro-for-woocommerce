# eFakturaPRO for WooCommerce

MVP WooCommerce connector for eFakturaPRO.

The plugin is intentionally only an adapter:

```text
WooCommerce order
  -> canonical eFakturaPRO payload
  -> POST /api/v1/integrations/invoices
  -> existing eFakturaPRO invoice engine
```

It does not create invoices locally and it does not implement refunds, credit notes, invoice updates, or cancellation flows.

## MVP behavior

- Orders create the selected document automatically after checkout. The merchant chooses whether that document is a proforma/advance invoice or a final invoice; the merchant does not choose WooCommerce technical trigger statuses.
- Supported automatic triggers:
  - `checkout_order_processed` for order placed / checkout processed, recommended for proforma invoices; supports classic checkout, Checkout Block / Store API, legacy Blocks checkout, order-created/update-meta/thank-you events, and early order-status fallbacks
  - `new_order` for the WooCommerce new order event
  - `on-hold` for awaiting-payment orders
  - `payment_complete`
  - `processing`
  - `completed`
- Manual order action: `Send to eFakturaPRO`.
- Manual test action: `Force resend to eFakturaPRO (creates new invoice)`.
- Non-zero shipping is mapped as a separate invoice item.
- Existing `efakturapro_invoice_id` order meta blocks duplicate creation.
- WooCommerce product facts are sent as accounting/inventory hints only. eFakturaPRO remains responsible for categorization, canonical events, time accrual, and stock movements.
- Deterministic idempotency key:

```text
woocommerce-order-{siteId}-{orderId}-{documentType}-{deliveryMode}
```

Force resend appends `force-{counter}` to the idempotency key and intentionally creates another invoice. Use it only for internal/staging tests or when you deliberately need a new invoice from the same WooCommerce order.

## Settings

WooCommerce > eFakturaPRO:

- enabled / disabled
- API endpoint
- API key
- document type: final invoice or advance/proforma invoice
- document template:
  - use eFakturaPRO default
  - force a selected eFakturaPRO template for WooCommerce-created documents
- delivery mode:
  - create document only
  - create document and email it from eFakturaPRO connected email
- email message:
  - leave empty for the default accompanying text
  - override the accompanying text with placeholders `{document_label}`, `{order_number}`, `{source_site}`, and `{site_name}`
  - the public document link and `Doklad vystaveny pomocou efakturaPRO - www.efakturapro.sk` promo line are appended automatically
- automatic order-created synchronization
- variable symbol source:
  - WooCommerce order number
  - WooCommerce order ID
  - eFakturaPRO document number
  - custom order meta key
- VAT mode:
  - `Use WooCommerce order taxes`: uses the tax rate calculated on each WooCommerce order line
  - `Non-VAT / services outside VAT scope`: forces all items and shipping to 0%, category `NP`
- zero-tax category: `Auto` lets the eFakturaPRO national layer decide, or explicitly sends `Z` / `NP`
- due days
- shipping as separate item
- field mapping for client name/company/email/address/company registration number/tax ID/VAT ID

The normal production setup should not duplicate VAT rates in the plugin. Configure VAT in WooCommerce and keep `VAT mode` set to `Use WooCommerce order taxes`. For zero-tax lines, keep `Zero-tax category` on `Auto` unless WooCommerce cannot distinguish zero-rated goods from services outside VAT scope.

Field mapping works without existing orders by offering standard WooCommerce billing fields and manual custom meta key inputs. When an order exists, the settings page can also preview real order meta keys and values so merchants can map custom checkout fields safely.

The settings page also shows an address preview from the selected or latest order using the same mapper that sends invoices. This helps catch incomplete or oddly combined checkout address fields before sending a test invoice.

While testing automatic checkout sends, enable Diagnostics in the plugin settings. The plugin writes the last automatic event to order meta and writes visible order notes when diagnostics are enabled. WooCommerce logs are also written under `WooCommerce > Status > Logs` with source `efakturapro-woocommerce`.

The plugin creates and maintains its own WooCommerce `order.created` webhook that points back to the plugin's WordPress REST endpoint. Merchants should not configure WooCommerce webhooks manually. The plugin also listens to normal WooCommerce checkout hooks as fallback; duplicate protection prevents double invoice creation.

Email delivery requires a connected Gmail/Outlook account in eFakturaPRO and an integration API key with document email sending enabled. If eFakturaPRO creates the invoice but email sending fails, the plugin still stores the invoice ID/link in WooCommerce and marks the sync as `email_failed`. If email delivery cannot even start because the mailbox/scope/capability is missing, the plugin retries once in create-only mode so the customer document is still created and the email failure is visible in order meta/notes.

## Product and accounting hints

For each WooCommerce line item the plugin sends source facts such as product ID, variation ID, SKU, product type, virtual/downloadable flags, subscription hints, optional service period meta, and an inventory hint. These fields are not accounting decisions. They let eFakturaPRO decide whether the sale is goods, services, a subscription/period-based service, or a stock candidate.

Shipping is marked as `shipping_service` and never as an inventory item.

## Stored order meta

- `efakturapro_invoice_id`
- `efakturapro_invoice_number`
- `efakturapro_document_type`
- `efakturapro_public_url`
- `efakturapro_pdf_url`
- `efakturapro_sync_status`
- `efakturapro_last_error`
- `efakturapro_synced_at`
- `efakturapro_idempotency_key`
- `efakturapro_force_send_counter`
- `efakturapro_email_status`
- `efakturapro_email_provider`
- `efakturapro_email_sent_at`
- `efakturapro_email_error`
- `efakturapro_send_started_at`

## Out of scope for MVP

- invoice updates after order edits
- refunds
- credit notes
- cancellations/storno documents
- Shoptet addon flow
- direct database writes to eFakturaPRO

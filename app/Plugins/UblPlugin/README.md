# Peppol UBL Invoice Plugin

Adds [Peppol](https://peppol.eu/) BIS 3.0 e-invoice support to OSPOS. For each sale
invoice it generates a UBL 2.1 XML document that complies with the Peppol BIS
3.0.21 profile, which can be downloaded or emailed to the customer.

The plugin is fully self-contained: it adds no file to core, carries no
third-party dependency (the XML is built directly with `DOMDocument`), and all
of its settings live in the plugin config table, so it can be enabled or
disabled without touching anything else.

## What it adds

- A **Download UBL** button on the sale invoice view that returns the Peppol
  XML as `invoice-{number}.xml`.
- An **Email UBL** button that emails the XML to the customer on file.
- A plugin settings page with an **invoice format** option (`PDF only`,
  `UBL only`, `PDF and UBL`).

## Peppol compliance

The generated document uses:

| Field | Value |
| --- | --- |
| `CustomizationID` | `urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0` |
| `ProfileID` | `urn:fdc:peppol.eu:2017:poacc:billing:01:1.0` |
| `InvoiceTypeCode` | `380` (commercial invoice) |

`PrepaidAmount` is set to the amount already paid (`total - amount_due`) so the
document satisfies BR-CO-16 (`PayableAmount = TaxInclusiveAmount - PrepaidAmount`).

Line prices are emitted as the net price exclusive of VAT (BR-27): when the sale
is tax-inclusive the VAT is extracted from the cart price, and line discounts are
subtracted before the price is written.

## Installation

1. Copy the `UblPlugin` directory into `app/Plugins/`.
2. Enable the plugin in **Office → Plugins** (or via the plugin manager).
3. Open the plugin settings and choose the invoice format.

No core files are modified and no database migration is required; settings are
stored in `ospos_plugin_config`.

## Notes

- UBL applies to invoices and tax invoices only (the sale invoice view).
- The customer's country (from the company and customer records) is mapped to an
  ISO 3166-1 code for the `Country` element; the currency defaults to the country's
  currency (EUR for EU countries) unless a currency is otherwise configured.
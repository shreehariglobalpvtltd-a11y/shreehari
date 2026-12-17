# gst1 - GSTIN beside the CIN (17 Dec 2026)

No migration. One setting is filled after the deploy: `company_gstin` (Admin -> Company details), with an audit row.

- CIN and GSTIN stand together on: ticket page, WhatsApp/PNG ticket, PDF ticket (header), phone-made ticket picture and PDF,
  80 mm counter slip, shared ticket page, verify page, website footer.
- Invoice: the GSTIN prints only for bookings made from 15 Dec 2026 (start date on Form GST REG-06).
  It says "TAX INVOICE" only when tax was charged (`bookings.tax_amount` > 0). Nothing charges GST today.
- Admin -> Company details refuses a GSTIN that does not have the right form.
- A Nepal-company ticket never carries the Indian GSTIN.

[NEEDS CONFIRMATION] from the accountant: whether GST applies to these fares, the rate, the SAC code and invoice numbering.

ICICI: the bank's UAT merchant answers "Merchant is inactive" (P1006 / P1012) on 17 Dec 2026; the same
calls worked on 30 Nov. No code change. Our own gate against a pretend bank passes.

Rollback: blank `company_gstin`, or re-deploy release-20261217-p2e.

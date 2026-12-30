# zenX Melio Payouts v1.3.8

Pay **zenX Zen Books** vendor bills through the **Melio B2B Payouts API**.
Standalone encapsulated plugin; Zen Books shows a Melio tab/card when installed.

**Safety:** sandbox sending works with a sandbox key and never posts
Zen Books (simulated posting only). Production is hard-blocked until a
Melio **live** key (`melio_sk_live_...`) is saved, Environment =
Production, and **Allow live payments** is ticked. A sandbox key can
never send production. Vendor bank numbers are sent to Melio only and
never stored or logged here.

## Flow

1. Settings: paste API key + Entity ID, Enabled, Test connection.
2. Payments/Settings: **Sync Melio accounts** (masked list), pick the
   pay-from internal account and the Zen Books register account.
   The funding bank account must be added/verified in Melio first.
3. Bill Queue: pick rail — ACH, mailed check, or vendor chooses
   (Melio emails the vendor to pick ACH/check) — Save draft & pause.
4. Payments: **Approve**, open Set up & send, confirm pay-from account,
   deduction date, vendor email, and payee details (ACH routing/account,
   check mailing address, or reuse the saved Melio payee account), Send.
5. Refresh status / Cancel-void on sent payments. Signed webhooks fetch
   and apply current Melio status.
6. Production only: Zen Books payment + bill allocation + register
   withdrawal post on send; failure/cancel reverses them.

## Notes

- Fees: Melio charges per rail (e.g. standard ACH/check); the payment
  row records originator fees Melio returns.
- Webhook endpoint: `index.php?main_page=zenx_melio_webhook`
  (Standard Webhooks HMAC-SHA256; register it in Melio Developers >
  Webhooks and paste the signing secret in Settings).
- Apply for API access at https://melio.com/api/ — sandbox key first,
  production after Melio approval.


## Vendors tab (v1.2.0)

Zen Books vendors sync to Melio payees with name + email only (counterparty-choice); no vendor bank numbers are stored in Zen Cart. Melio emails the vendor to choose ACH or check and enter their own details. Vendor email/mailing address is edited in the Vendors tab and saved back to Zen Books, so Melio payments prefill. Sync without the create tick only matches payees already in Melio and emails nobody.

## Editable amount: partial / extra toward arrears (v1.2.2)
The Pay amount in the Bill Queue (and Change amount on a draft in Payments)
is editable. Less than the bill balance is a partial payment — the bill
stays open for the rest. More than the balance sends extra toward arrears:
at production posting the extra applies to the vendor's other open bills
oldest-due first, and anything left over is recorded in the payment memo
as vendor credit toward arrears. Example: Vision rent balance $650, type
700 to send $700 ($650 rent + $50 arrears). Changing the amount on an
approved draft returns it to draft so it is approved again before sending.

## Archive / reactivate vendors (v1.2.3)

Vendors tab: **Archive vendor** deactivates a Zen Books vendor (never deletes it). It is blocked while the vendor has open/partial bills or a live Melio draft/approved/sent payment. Archived vendors disappear from Melio sync, the Bill Queue and Zen Books pick lists; bills, payments, reports, 1099 totals and the Melio payee mapping are kept. They are hidden by default under **Archived vendors** — click **Show archived vendors** to list them with **Reactivate**. The same archive/reactivate is on the Zen Books Vendors tab (Remove/Removed vendors).

## v1.2.4 (2026-12-23)

Compatibility widened to Zen Cart 2.0.0-2.2.3 (PHP 8.0+). Installer already used direct DB writes / admin-page registration only. No settings or data changes; upgrade via Plugin Manager as usual and delete the old version folder afterwards.

## v1.2.5 (2026-12-23)

Archived vendors are hidden by default on the Vendors tab: only the count and a **Show archived vendors** button show until clicked; **Hide archived vendors** collapses the list again. Reactivate is inside the shown list. No settings or data changes.


## v1.3.2 (2026-12-24) — sandbox prefill legal-address fix

The fictional sandbox prefill now uses Melio's docs Create-an-entity
example: **350 5th Ave, New York, NY 10118** for both the physical and
legal address (legal fields filled explicitly), plus the docs example
phone, NAICS 424410, website and owner phone. The previous made-up
"123 Test Street" failed Melio address verification with HTTP 400
"Legal Address could not be verified". Sandbox only; still fictional
business/EIN/DOB — never enter real ones in sandbox.

## v1.3.1 (2026-12-24) — onboarding entity header fix

Business entity creation (POST /entities) is sent without the
`Melio-Entity-Id` header — Melio rejects it with HTTP 400
("a business can only add user entities; send a business without
Melio-Entity-Id"). Every other call keeps the header.

## v1.3.0 (2026-12-24) — Sonar, onboarding, fee/ETA, instant OFF, saved ACH

- **Sonar:** the SDK loads on onboarding/account/payment screens
  (sandbox host in sandbox, production host in production). Each
  entity/account/link/verify/payment write mints a fresh session in
  the same click and forwards it as `Melio-Sonar-Token`. No publishable
  key or no token = the write is blocked, never sent without Sonar.
- **Onboarding tab:** create the business entity through the app.
  The terms checkbox and Melio's disclosure (Terms of Service /
  Privacy Policy links, NMLS ID 2376858) sit next to the Create
  button; acceptance time is stamped at submit. Sandbox has a
  fictional-data prefill — never enter a real EIN/SSN/DOB in sandbox.
  Tax ID and DOB are sent to Melio only, never stored here.
  **Check limitations & entities** is read-only eligibility display.
- **Fee + ETA preview:** on each draft, Preview fee + ETA calls
  Melio's fee-calculator and delivery-eta tools and shows payment,
  fee, total, and estimated delivery date before you send. The
  payment disclosure sits next to the Send button. Card-funded
  payments ask for vendor MCC + address, and a goods-received
  checkbox over $3,000.
- **Instant delivery OFF by default** (Settings → Allow instant
  delivery): standard ACH, mailed check, and vendor-chooses at
  standard speed only. Fast preferences are not offered and are
  rejected server-side while OFF.
- **Saved vendor ACH:** when a vendor saves routing/account (typed
  here or chosen through Melio), Melio holds the numbers; we store
  only the Melio account reference + last4. It shows as saved …last4,
  becomes the default rail, and the next payment reuses it with no
  re-entering. Vendors tab: Update saved bank replaces it, Remove
  saved account forgets the reference.
- **Verified pay-from only:** unverified internal accounts are
  blocked from sending, with a hosted Verify link on Payments.
  Account sync follows Melio cursor pagination.
- **Webhooks are not auto-registered:** register the endpoint shown
  in Settings in Melio Developers → Webhooks and paste the secret.

## v1.3.7 (2026-12-24) — Sonar single-use tokens

- Melio Sonar tokens are **single-use**: one fresh session per Melio
  write. The browser mints them in the same click — Send mints 2
  (payee-account creation + payment creation), vendor sync-create
  mints up to 10 (one per payee) — and the server consumes them in
  order. Reusing one token across payee + payment failed with
  `SONAR_TOKEN_ALREADY_USED` (invite email sent, no payment created).

## v1.3.8 (2026-12-24) — Melio UI compliance fix-all

Word-for-word Melio disclosures with Melio Solutions Inc. linked to
https://melio.com/licenses/ on onboarding and payment submission;
compact one-screenshot onboarding (collapsed legal address/results,
sticky terms + CTA); Melio hosted account/verify pages framed inside
the Melio tab with open-in-new-tab fallback; Payment/Fee/Total on
three lines; goods-received checkbox only for card-funded payments
over $3,000.00. Admin security observer: 12+ character passwords with
no forced character classes, breached/common screening (HIBP
k-anonymity), rules shown, user-typed, no 90-day expiry; login
honeypot + timing + per-IP rate limit; authenticator-app MFA required
for every admin (email/exempt stripped, forced enrollment, challenge
every login) once MFA is switched on — installer never flips MFA, see
INSTRUCTIONS.md for the safe enrollment sequence.


## v1.3.9 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

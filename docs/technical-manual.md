# Technical manual: Khipu module for WHMCS

How the module plugs into WHMCS, what it calls on the Khipu API, what it stores, and how
to develop, test and package it. To install and operate it, see
[manual-comercio.md](manual-comercio.md) (Spanish, merchant-facing).

- **Module:** `khipu` (third-party gateway)
- **Version:** 3.1.0 (single source: `khipu/Version.php`)
- **Khipu API:** v3 (`https://payment-api.khipu.com/v3`), plus one v2 call kept for the upgrade window
- **Supported:** WHMCS 8.13 LTS (ionCube build for PHP 7.2, 8.1, 8.2) and 9.0 (PHP 8.2, 8.3). The library code is
  PHP 7.2+ compatible and tested on 7.2, 8.3 and 8.4.

---

## 1. Layout

```
khipu.php                       WHMCS module: MetaData, config, link, refund, account_balance
callback/khipu_redirect.php     Pay-button target: creates the Khipu payment, redirects the payer (or answers JSON to modal.js)
callback/khipu.php              Webhook: Khipu payment notification (public URL)

khipu/                          Library, no WHMCS dependencies (namespace KhipuWhmcs)
  autoload.php                  Explicit require list (no Composer at runtime)
  Version.php                   Plugin/API version, User-Agent
  Http.php                      cURL transport: timeouts, TLS verification, https only
  Client.php                    v3 endpoints; turns responses into ok/http/data/errors/outcome
  LegacyClient.php              v2 payment lookup by notification token (2.x payments only)
  PayLink.php                   HMAC of the pay form (invoice id + expiry)
  PayButton.php                 The pay forms' HTML, per payment mode and ticked payment method
  Methods.php                   Payment methods: settings fields, labels, URL keys, PEN amount rules
  MethodChoice.php              What khipu_redirect.php does with the `method` a pay form posts
  modal.js                      Payment mode "modal": opens Khipu over the invoice with kws.js (served to the browser)
  PaymentCustom.php             The payment's `custom` field: invoice amount and currency
  Notification.php              Webhook signature, payload shape, record/retry/reject decision
  ModalCancel.php               Whether a payment cancelled in the modal may be deleted at Khipu
  RefundRules.php               Refund amount mapping, Khipu error grammar, outcome rules
  RefundProcessor.php           The refund flow, answering in WHMCS's _refund shape
  Gateway.php                   Small helpers shared by the WHMCS entry points
  whmcs.json, logo.png          What Apps & Integrations shows: category, description, support links, logo

tests/                          PHPUnit 8.5 on the library (no WHMCS, no network)
tests-integration/              PHPUnit inside the dev WHMCS, against the Khipu demo account
dev/                            Local WHMCS 8.13 / 9.0 in Docker, integration-test.sh
package.sh                      Builds dist/whmcs-khipu.zip
```

On a WHMCS install everything lives under `modules/gateways/`: `khipu.php`, the `khipu/`
library directory, and the two callbacks in `modules/gateways/callback/`.

The split is deliberate. Everything that decides something (signatures, amounts, what a
Khipu response means) is in `khipu/` and unit tested with an injected HTTP transport. The
three WHMCS entry points only read WHMCS state, call the library, and write WHMCS state.

### WHMCS functions implemented

| Function | WHMCS calls it | What it does |
|---|---|---|
| `khipu_MetaData` | Module load | Display name, API version 1.1, no local card input |
| `khipu_config` | Gateway settings page | `api_key`, `receiver_id`, `secret`, `payment_mode` (2.x key names kept; `secret` is now a `password` field, and the plaintext value 2.x stored still reads back intact, verified on 9.0.9). On `admin/configgateways.php` only, a `UsageNotes` line with the refund wallet balance (§3.3) and one `method_<ID>` yesno per payment method (§2.5) |
| `khipu_link` | Every invoice view, order completion | Renders the signed pay form, or one per ticked payment method (`PayButton`), plus `modal.js` in modal mode. No network call |
| `khipu_refund` | Admin refund with *Refund through Gateway* | `RefundProcessor` |
| `khipu_account_balance` | Billing > Transactions List, *Gateway Balances* (WHMCS 8.2+) | Refund wallet balance, or nothing |

---

## 2. Payment flow

```
Invoice page              khipu_redirect.php                 Khipu                callback/khipu.php
     │ POST invoice_id,exp,sig │                                │                        │
     │────────────────────────►│ PayLink::decode                │                        │
     │                         │ GetInvoice: Unpaid, gateway=khipu                       │
     │                         │ getGatewayVariables(khipu, id) │                        │
     │                         │ POST /v3/payments ────────────►│                        │
     │◄──── 303 payment_url ───│◄───────── payment_url ─────────│                        │
     │ pays at the bank ───────────────────────────────────────►│                        │
     │                                                          │ POST signed JSON ─────►│
     │                                                          │◄── GET /v3/payments/{id}
     │                                                          │                        │ addInvoicePayment
     │◄──── return_url: viewinvoice.php?id=…&paymentsuccess=true ────────────────────────│
```

### 2.1 Pay button: `khipu_link()`

`PayButton::html()` renders a form posting `invoice_id`, `exp` and `sig` to
`callback/khipu_redirect.php`. In modal mode the same form carries `data-khipu-modal` and is
followed by `modules/gateways/khipu/modal.js?v=<version>` (§2.4).
`sig = HMAC-SHA256(invoice_id|exp)` with a key derived from the merchant secret
(`HMAC(secret, "whmcs-khipu-pay-link-v1")`), so it can never be mistaken for a Khipu
signature. The form is valid for `PayLink::TTL` (2 h); an expired but authentic one sends
the payer back to the invoice, which renders a fresh form.

Version 2.x posted amount, currency, `return_url` and `notify_url` as plain hidden fields
and created the payment with whatever arrived: anyone could create a Khipu payment for any
invoice with any amount or callback URL. The signed form closes that, and also stops
invoice-id enumeration from leaking invoice amounts through the Khipu payment page.

If any credential is missing, the button is replaced by a "not available" message.

With payment methods ticked (§2.5), `PayButton` renders one form per ticked method that
`Methods::acceptsAmount()` allows for the invoice's `amount` and `currency`, rounded with
`Client::formatAmount()` like the payment itself. Each form carries the same signed fields
plus `method`, and a `<button class="btn btn-primary">` with the method's label. With more
than one form it also sets `window.noAutoSubmit` (§2.4). When no ticked method fits the
amount, it renders "El pago con Khipu no está disponible para el monto de esta factura"
instead of a form. With nothing ticked it renders the single Khipu image button.

A 2.x form still open in a browser after the upgrade posts its old fields; its
`transaction_id` (the invoice id) sends the payer back to the invoice, which renders the
new form.

### 2.2 Payment creation: `callback/khipu_redirect.php`

1. POST only; `PayLink::decode()`.
2. `localAPI('GetInvoice')`: the invoice must exist, be `Unpaid` and still use `khipu`.
   Otherwise the payer goes back to the invoice.
3. `getGatewayVariables('khipu', $invoiceId)`: the same parameters WHMCS passes to
   `khipu_link()`, so the amount is the **current balance**, already converted when
   *Convert To For Processing* is set. Nothing sent to Khipu comes from the form.
4. `MethodChoice::resolve()` checks the posted `method`, which is not signed:

   | Posted `method` | Outcome |
   |---|---|
   | None, nothing ticked | The single button: a payment for any method, at `payment_url` |
   | None, methods ticked | Back to the invoice (a form rendered before the settings changed) |
   | Not a ticked method (unticked, unknown, malformed) | Back to the invoice |
   | Ticked, outside its PEN range | Error page (400) with `Methods::amountOutOfRangeMessage()` |
   | Ticked, payable | A payment of that method |

5. `POST /v3/payments`:

   | Field | Value |
   |---|---|
   | `subject` | WHMCS invoice description, truncated to 255 |
   | `currency` | `$params['currency']` (after conversion) |
   | `amount` | `$params['amount']` rounded with `Client::amountPrecision()`: 0 decimals for CLP, 2 otherwise |
   | `transaction_id` | Invoice id |
   | `custom` | `PaymentCustom::build()`: invoice id, the amount in the invoice's own currency (`basecurrencyamount` / `basecurrency` when converting), the amount and currency Khipu is asked to charge, and `sig`, an HMAC over all of them with a key derived from the merchant secret |
   | `return_url` | `viewinvoice.php?id=…&paymentsuccess=true` |
   | `cancel_url` | `viewinvoice.php?id=…&paymentfailed=true` |
   | `notify_url` | `{System URL}modules/gateways/callback/khipu.php` |
   | `notify_api_version` | `3.0` |
   | `payer_email` | Client email |
   | `mandatory_payment_method` | The posted method, except `REGULAR_TRANSFER` (`Methods::mandatoryPaymentMethod()`): with it, a Peru payment of 500 PEN or less has no methods left. Absent for the single button |

6. On success, a 303 to the method's own URL (`MethodChoice::urlKey()`: `payment_url` for the
   single button, see §2.5 for the others), only if it is `https://`. On failure, or if
   that key is missing, Khipu's reason goes to the gateway log (it is about the merchant's
   setup) and the payer sees a generic page with a link back to the invoice. A payment
   created without that key is deleted at Khipu first (`DELETE /v3/payments/{id}`, best
   effort; the outcome goes in the same log entry), so it cannot be paid later on top of
   the next one.

With `response=json` in the POST (sent by `modal.js`), every outcome is answered as JSON
instead, always with HTTP 200: proxies such as Cloudflare replace the body of error
statuses with their own page, so the outcome travels in the body. The plain form keeps the
real status codes:

| Outcome | HTTP | Body |
|---|---|---|
| Payment created, single button or a method that opens in Khipu Web | 200 | `{"payment_id", "payment_url", "return_url", "cancel_url"}`; `payment_url` holds the method's own URL. `modal.js` does not use `cancel_url` |
| Payment created, `REGULAR_TRANSFER` | 200 | `{"location": transfer_url}`: regular transfer is not available in Khipu Web |
| Any redirect above (expired form, invoice no longer payable, …) | 200 | `{"location": url}` |
| Any error page above | 200 | `{"error": message}`, the same text the page shows; `modal.js` reads `error` before any other key |

The same endpoint takes `action=cancel`, which deletes the payment at Khipu. `modal.js` sends
it only when the payer cancels inside the modal (§2.4).

Timeouts: 5 s connect, 15 s total (`Client::CHECKOUT_TIMEOUTS`).

### 2.3 Notification: `callback/khipu.php`

Khipu retries anything other than a 200 for up to two days, so status codes are chosen
on purpose: **200** done or nothing to do, **4xx** refused, **503** try again later.

API 3.0 (JSON body, `X-Khipu-Signature: t=<ms>,s=<base64>`):

1. Module inactive → 503 (a module switched off for a moment must not lose payments).
2. `Notification::verifySignature()`: `base64(HMAC-SHA256("<t>.<raw body>", secret))`
   compared with `hash_equals`. Missing, partial or junk headers and an empty secret all
   fail closed with 400, never with a PHP error. Logged, because a wrong *Llave secreta*
   fails every real notification here.
3. `Notification::parse()`: `payment_id`, `receiver_id`, `transaction_id` must be
   non-empty scalars. `receiver_id` must equal the configured one.
4. MySQL `GET_LOCK` on the payment id (10 s; 503 if busy). Two simultaneous
   notifications would otherwise both see the payment unrecorded and add it twice.
5. Already in `tblaccounts` (gateway `khipu`, same `transid`) → 200.
6. `GET /v3/payments/{payment_id}`. Transport error or 5xx → 503; 4xx → 400.
   **The amount recorded comes from this call, not from the notification**, so a
   replayed or forged notification can never record money Khipu did not receive.
7. `Notification::evaluate()`:

   | Payment as Khipu reports it | Action |
   |---|---|
   | Other `receiver_id`, or `payment_id`/`transaction_id` not matching the notification | 400 |
   | `status` not `done` | 503: the notification can beat the payment's own state change |
   | `status_detail` = `marked-paid-by-receiver` | 200, nothing recorded (no transfer happened) |
   | `status_detail` = `reversed`, `fully-refunded`, `partially-refunded`, or present and empty (also read as "has refunds") | Recorded, with an `ATENCIÓN` warning in the log: the payment was voided or refunded from the Khipu portal while its notification kept failing. Marked for refund is not paid out (an unfunded refund expires), and a 200 without recording would stop Khipu's retries for good; recorded, the merchant only adds the refund once it settles |
   | `transaction_id` not numeric; `custom` missing, not signed with the current secret, or for another invoice | 400 |
   | Charged amount or currency differs from the signed `custom` | 400 |
   | Otherwise | Record `custom.invoice_amount` on invoice `transaction_id` |

   Why `custom` is signed: anyone holding the API Key (another integration of the same
   Khipu account, or a leaked key) can create payments with any `custom` and our
   `notify_url`, and Khipu signs their notifications like any other. Without the secret
   they cannot produce a `custom` this module accepts, and a genuine one copied from a
   real payment only fits a payment that charges exactly the same. Rotating the secret
   invalidates the `custom` of payments still in flight: those are refused (400) and the
   log says to record them by hand. Refunds read `custom` without the signature
   (`PaymentCustom::read()`): the payment was verified when it was recorded, so a later
   rotation does not block them.

8. `checkCbInvoiceID()`, `checkCbTransID()`, then
   `addInvoicePayment($invoiceId, $paymentId, $invoiceAmount, 0, 'khipu')`.
   The WHMCS transaction id **is the Khipu `payment_id`**: refunds depend on it.
   The amount must be in the invoice currency: `addInvoicePayment()` does **not** convert
   back from the processing currency (verified on 9.0.9: passing 9500 for a 10 USD
   invoice paid it and credited the client 9490 USD).
9. `addInvoicePayment()` reports nothing, so the row is looked up again; missing → 503.

API 1.3 (form post with `api_version=1.3`, `notification_token`): sent by payments created
by version 2.x before the upgrade. `LegacyClient` looks the payment up with
`GET https://khipu.com/api/2.0/payments?notification_token=…`, signed as the v2 client
did (`Authorization: <receiver_id>:<HMAC-SHA256("GET&<url>&notification_token=<token>", secret)>`).
The rest is the same, except that there is no `custom`: the amount Khipu charged is
recorded as is (2.x behaviour), under the `payment_id` (2.x used the token), so these
payments become refundable. A token already recorded by 2.x answers 200.

Gateway log entries carry ids, amounts and state only. The payment also includes the
payer's name, RUT and bank account number; they are never logged (data minimisation,
Ley 21.719).

### 2.4 Modal mode: `khipu/modal.js`

The **Modo de pago** setting (`payment_mode`) is `redirect` or `modal`. Anything else,
including no value on installs upgraded from 3.0, renders the redirect form.

In modal mode, `modal.js` takes over the form's submit:

1. POSTs the form with `response=json` (§2.2) and, in parallel, loads
   `https://js.khipu.com/v1/kws.js`. Neither happens before the click, so invoice views
   that never pay make no request to Khipu.
2. Opens the payment with `new Khipu().startOperation(payment_id, callback, {modal: true})`,
   on top of the page (`z-index` 2147483000) and in Khipu's purple (`primaryColor`), with
   `autoHeight: true` only so the widget posts `RESIZE` messages (see the watchdog below;
   in modal mode `kws.js` ignores the heights).
3. Deletes the payment at Khipu (see below) only when the payer cancels it
   (`USER_CANCELED`), before the buttons work again, so a retry cannot leave two payable
   payments for the invoice. Before a result the widget's only close is its X, which asks
   first: «Abandonar pago» gives `USER_CANCELED` only when the cancel reached Khipu before
   the bank authorization started; once it has started, the widget reports `WARNING`
   instead. Any other close or failure leaves the payment as it is: by then the bank may
   already have authorized it. A payment left pending expires at Khipu, and if the invoice
   is paid twice the second payment still arrives by notification and WHMCS credits it to
   the client. A later `ERROR` never replaces an `OK`, `WARNING` or `CONTINUE` already
   received.

   Known limitation: an «Abandonar pago» whose cancel reaches Khipu just as the bank
   authorization starts can still delete the payment. The endpoint deletes only `pending`
   payments, so this is safe only if Khipu moves the payment off `pending` once the bank
   authorization starts, which is not confirmed.
4. Khipu's own result screens send the payer to the payment's `return_url` or
   `cancel_url`, as in the redirect flow: `modal.js` passes a `closeCallback`, so `kws.js`
   hands it that exit URL and `modal.js` follows it without deleting the payment (it only
   waits for a cancel already under way). Otherwise it goes by the result the callback got.

   | Result | Where the payer goes |
   |---|---|
   | `USER_CANCELED` | Stays on the invoice: once the payment is deleted the modal is removed and every Khipu button works again |
   | `CONTINUE` with an `https` `continueUrl` | `continueUrl`, where the payment goes on |
   | `OK`, `WARNING` or another `CONTINUE` | `return_url`, so the same payment is not paid twice |
   | Another `ERROR`, or none (the payer abandoned but the widget could not confirm the cancel reached Khipu, so it closes with no result), then the payer closes the modal | Stays on the invoice: the modal is removed and the buttons work again at once, and the payment is not deleted. The status text says "Si ya autorizaste el pago en tu banco, espera unos minutos antes de volver a intentarlo." |

   Either way the invoice is only paid by the notification (§2.3). When the page comes back
   from the back-forward cache (Back from Khipu's page), `modal.js` closes the widget and
   frees the button.

The delete is `action=cancel` on `callback/khipu_redirect.php`, with the same signed form
(an expired one too, up to 24 h past its `exp`: the modal may stay open past the TTL;
`ModalCancel::acceptsLink()`) and the `payment_id`. The id
comes from the browser, so the endpoint reads `GET /v3/payments/{id}` and sends
`DELETE /v3/payments/{id}` only if `ModalCancel::canDelete()` holds: same `receiver_id`,
`transaction_id` equal to the signed invoice id, `custom` verified with the current secret
and naming that invoice, and `status` `pending`. It answers 200 `{"deleted": bool}`
(`false` when any check fails or Khipu refuses), and 200 `{"error"}` for an invalid form or
`payment_id` or when the gateway is not configured (200 for the same reason as above). A lookup or DELETE
that fails at Khipu goes to the gateway log, except a lookup Khipu answers with a 4xx (an
id it does not know for this account, e.g. a made-up one; `ModalCancel::logsLookupFailure()`).
`Client::deletePayment()` counts any 2xx as deleted, whatever the body (Khipu answers
`200 {}`). `modal.js` shows "Cancelando el pago…" and waits for the answer
up to 20 s, then goes on anyway.

The form stays a working redirect form: wherever `modal.js` cannot post it, the form
redirects. Once `modal.js` has posted, the payment may exist at Khipu, so it never posts
the form again:

| Situation | What happens |
|---|---|
| No `fetch`/`Promise`/`URL` in the browser, or the page is not a secure context (https, or `localhost`) | The script does nothing; the form redirects |
| System URL on another origin than the page (`www.` vs bare domain, http vs https) | Same, checked before any request (`supported()`): a cross-origin POST would create the payment and only its answer would be blocked |
| `kws.js` does not load within 15 s | Goes to the `payment_url` already created, not a second payment. `kws.js` loads alongside the request; only an answer that opens the modal waits for it |
| The widget gives no result, never renders its first screen (no `RESIZE` from its iframe) and the payer never clicks into it for 30 s (it did not start: blocked frame, stalled request) | Closes it and goes to the same `payment_url`. A widget that rendered its first screen is never taken away, so a payer reading it keeps it. `kws.js` has a start-up watchdog of its own, and its heartbeat, only inside Khipu's native SDKs (`everBeat` still holds it there) |
| The answer is lost, cut or not JSON, takes over 45 s (above the 15 s create plus a 15 s delete behind it; a later answer is ignored), or the request fails (a network error before it left looks the same) | No automatic second POST: shows "No pudimos confirmar el inicio del pago. Revisa el estado de la factura antes de intentarlo de nuevo." and frees the buttons |
| The browser blocks third-party cookies (Safari, Firefox by default) | `kws.js` itself loads the payment in the whole tab from `js.khipu.com` |
| The payer's bank has no simplified transfer (single button or *Transferencia simplificada* button) | The widget may send the whole tab to Khipu's normal-transfer page. The merchant ticks *Transferencia normal* too, so these payers have a button of their own (§2.5) |
| The *Transferencia normal* button | `khipu_redirect.php` answers `{"location"}` and the payer goes to `transfer_url` right away, without waiting for `kws.js` |

`{"error"}` answers are shown and the buttons can be pressed again. `modal.js` puts its texts
(status and error) under the whole group of Khipu buttons, never between the method forms.
The status shows "Cancelando el pago…" during a cancel, or the wait-before-retrying notice
after a close with no cancel; whoever writes it last owns it, so a cancel answering late
never wipes a newer text. Both texts are cleared on the next click and on a back-forward
restore. After a cancel or an error, focus returns to the button the payer pressed.

After checkout, WHMCS's `forwardpage.tpl` submits the first form in `#frmPayment` after
5 s unless `noAutoSubmit` is set (`autoSubmitFormByContainer()` in the theme's
`whmcs.js`, the same in the six, twenty-one and nexus themes). On that page
`modal.js` sets `noAutoSubmit` and, when `#frmPayment` holds exactly one Khipu form, opens
the modal right away. With one form per method the payer picks; `PayButton` already set
`noAutoSubmit`, which also covers redirect mode. Only one payment is in progress at a time:
while one form is busy, every Khipu form is dimmed and its button disabled, until the
payment is released or the page comes back from the back-forward cache.

### 2.5 Payment methods

`Methods` maps each Khipu method that gets a button:

| Method id | Label (button and setting) | URL key in `POST /v3/payments`' answer | Modal mode | `mandatory_payment_method` |
|---|---|---|---|---|
| `SIMPLIFIED_TRANSFER` | Transferencia simplificada | `simplified_transfer_url` | Khipu Web | Sent |
| `LIGOPAY` | LigoPay (Peru) | `ligopay_url` | Khipu Web | Sent |
| `NAVE` | Pago por QR (Argentina) | `nave_url` | Khipu Web | Sent |
| `REGULAR_TRANSFER` | Transferencia normal | `transfer_url` | Always redirects | Not sent |

`ligopay_url` and `nave_url` are not in Khipu's public v3 OpenAPI. A response without the
key of the chosen method is treated as a failed payment creation, and that payment is
deleted (§2.2). `Client` requires only `payment_id` in the answer; `khipu_redirect.php`
checks the key it uses.

A payer whose bank has no simplified transfer may be sent from a *Transferencia
simplificada* payment to Khipu's normal-transfer page, in the same tab. Ticking
*Transferencia normal* too gives those payers a button of their own.

**Settings.** On `configgateways.php` only, `khipu_config()` asks
`GET /v3/merchants/{receiver_id}/paymentMethods` (`Client::getPaymentMethods()`,
`DISPLAY_TIMEOUTS`) and adds one yesno field `method_<ID>` per account method with a button
(`Methods::configFields()`). `DIRECT_DEBIT` and unknown methods get none. A method the
account gains later shows up unticked, so it is only offered once the merchant ticks it.
A ticked method keeps its field when it is not in the list: with the warning "Tu cuenta
Khipu ya no tiene este medio" if the account no longer has it (the invoice cannot ask
Khipu, so the merchant has to untick it; until then its button leads to Khipu's refusal
and the gateway log), and without it when Khipu did not answer, so a save then does not
drop it. In that case the page also shows a `UsageNotes` line saying the methods could
not be listed. No ticked method means the single button of earlier versions: there is
no settings migration.

**Amount rules in soles.** Only when the charge currency is `PEN`
(`Methods::acceptsAmount()`): `LIGOPAY` up to 500 inclusive (a fixed limit of Ligo's QR),
and `REGULAR_TRANSFER` only above 500 (at or under it Khipu does not offer regular transfer,
whether or not the account has LigoPay). The two constants sit together in `Methods`, and
`MethodsTest` requires them to cover every amount exactly once. The amount is the one sent
to Khipu: after *Convert To For Processing* and rounding. Other currencies have no rules.

---

## 3. Refunds (refund wallet, API v3)

WHMCS owns the refund UI and bookkeeping: the admin refunds a transaction from the
invoice, WHMCS calls `khipu_refund($params)` with `transid`, `amount` and `currency`, and
records the refund only if the module returns `status = success`. On anything else the
admin sees a generic failure and the module's `rawdata` goes to the gateway log, so every
`rawdata['resultado']` states whether money moved and whether retrying is safe.
**Refund requests are not idempotent: two requests are two refunds.**

Refunds of payments made with `LIGOPAY` or `NAVE` through the refund wallet have not been
verified.

### 3.1 Endpoints

| Endpoint | Use | Required fields in the 200 |
|---|---|---|
| `GET /v3/payments/{id}` | Before refunding (currency, `custom`, refund snapshot); after an unknown outcome | `payment_id`, `receiver_id`, `status`, `amount`, `currency` |
| `POST /v3/refunds` | `type: partial` with `amount` | `id`, `payment_id`, `refunded_amount`, `total_refunded`, `remaining` |
| `GET /v3/refund-wallet/balance` | `khipu_account_balance()`, `khipu_wallet_note()` | `balance`, `currency` |

A 200 without its required fields is not a success: a proxy or WAF answering
`200 {"message": …}` must not be recorded as a refund.

Timeouts: 10 s / 20 s for refunds and the webhook, 3 s / 6 s for the balance (it renders
inside Billing > Transactions List and the gateway settings page).

### 3.2 `RefundProcessor::refund()`

1. Empty `transid` → `declined`, nothing sent.
2. `GET /v3/payments/{transid}`. 401/403 → `declined`, the API Key is wrong. 404, or a
   400 saying the payment "no existe" (what the live API answers) → `declined`, Khipu
   does not know the payment (typically a 2.x transaction whose id is
   a notification token). Other 4xx → `declined` with Khipu's reason. Anything else →
   `error`, safe to retry: nothing was sent.
3. With *Convert To For Processing*, WHMCS converts the refund into the processing
   currency at **today's** rate before calling the module (verified on 9.0.9: a 5 USD
   refund arrived as `4750.00 CLP`). `khipu_refund()` undoes that with the same WHMCS
   rates (`RefundRules::unconvert()`, snapping to "everything left" within half a
   processing-currency cent), so the payment's own ratio applies below. If the rates
   cannot be read it returns `error` and sends nothing: today's-rate amount would not
   match what WHMCS records.
4. `RefundRules::toPaymentAmount()` maps the WHMCS amount onto the payment:
   - if `custom` says the invoice was in the requested currency, scale by
     `payment.amount / custom.invoice_amount` (covers conversion and CLP rounding).
     Rounding is cumulative: `khipu_refund()` sums the earlier refunds of the transaction
     (`tblaccounts.refundid`), and this refund is the rounded running total after it minus
     the rounded running total before it. Refunding the whole invoice, at once or in
     parts, always adds up to exactly what Khipu charged; rounding each part on its own
     can leave the last one above what Khipu has left;
   - else, if the requested currency is the payment's, send it as is;
   - else `declined`. Zero after rounding or more than the payment → `declined`.
5. `POST /v3/refunds` with **`type: partial` and an explicit amount**, always. `full`
   refunds whatever Khipu has left, which WHMCS cannot know if something was refunded
   outside it, and WHMCS would then record a different amount than the one returned.
6. Outcome (`RefundRules::classifyOutcome()`):

   | Outcome | When | Result |
   |---|---|---|
   | `ok` | 200 with all fields | `success`, `transid` = Khipu refund id. `resultado` says the request was received and is processed within 24 hours (`RefundProcessor::PENDING`). Khipu's `message` goes to `rawdata`: it means *queued*, which is the normal path (every refund waits for Khipu's daily batch, even with balance to spare), not a shortage |
   | `rejected` | 4xx | `declined`. `field = receiver_id` (or the wallet-disabled message) → wallet not enabled. "no es reembolsable" → first `GET /v3/refund-wallet/balance`, because an account without the wallet can get that same text and the balance endpoint tells them apart; otherwise explained from `status_detail` |
   | `unknown` | 5xx, transport error, unreadable 200 | Read the payment again and compare (below) |

7. Unknown outcome, `RefundRules::resolveUnknown()` on snapshots taken before and after:

   | Comparison | State | Result |
   |---|---|---|
   | Exactly one new refund in `refunds`, same amount | `confirmed` | `success` with that refund id |
   | New refunds with other amounts, or `status_detail` changed | `likely` | `error`: do not retry; check the Khipu portal, record manually if refunded |
   | Same refunds and state, with `refunds` present or `status_detail = normal` | `absent` | `error`: not visible yet. **Not** "safe to retry": a request that timed out may still commit on Khipu's side, so the admin is told to check the Khipu portal in a few minutes first |
   | Second lookup failed, or not decidable | `unknown` | `error`: do not retry; Khipu portal or soporte@khipu.com with the `payment_id` |

   `refunds` and `total_refunded` only appear on a payment once it has refunds, so their
   absence alone does not tell "none" from "API without the field". An empty
   `status_detail` is also read as "has refunds" (`reversed` means a *voided* payment,
   not a refunded one); a change from `normal` to `''` counts as `likely`.

### 3.3 Refund wallet

`khipu_account_balance()` returns a `BalanceCollection` with one `Balance` (WHMCS 8.2+
API), shown in Billing > Transactions List (*Gateway Balances*) to Full Administrators or
roles with the *View Gateway Balances* permission. When the wallet is disabled or Khipu does not answer in time it returns an
empty collection: that page must render regardless.

The gateway settings page shows the same balance on top, as a `UsageNotes` entry that
`khipu_config()` adds through `khipu_wallet_note()`. Unlike the Transactions List block,
it says why the balance is missing (`RefundRules::walletBalanceText()`: wallet disabled,
API Key rejected (any 401 or other 403: Khipu answers a missing or invalid key with 403), no answer). It asks Khipu only when `ADMINAREA` is defined and the
script is `configgateways.php`, so no other page that loads the configuration waits on
Khipu. It reads the API Key with `getGatewayVariables()` (the stored settings are
encrypted) behind a re-entrancy guard, in case that call loads the configuration again.
Anyone allowed to configure payment gateways sees it, not only roles with *View Gateway
Balances*. The same page also lists the account's payment methods (§2.5); when Khipu does
not answer that call, a second line joins the note after a `<br>`.

A disabled wallet is detected by `field === 'receiver_id'`; the text match
(`RefundRules::WALLET_DISABLED_NEEDLE`) is a fallback cut before the noun, so a change
of wording does not break it. The module's own texts say "reversa"; the merchant manual
tells merchants that Khipu's messages may say "devolución" for the same thing.

---

## 4. Stored data

The module has no tables of its own.

| Where | What |
|---|---|
| `tblpaymentgateways` (gateway `khipu`) | `api_key`, `receiver_id`, `secret`, plus WHMCS's own settings |
| `tblaccounts` | Payments: `transid` = Khipu `payment_id`. Refunds: `transid` = Khipu refund id, `refundid` = the payment row |
| `tblgatewaylog` | One entry per notification, payment-creation failure and refund attempt |
| Khipu payment `custom` | Invoice id, invoice amount and currency, charged amount and currency, HMAC signature |

---

## 5. Security notes

- The pay form is HMAC-signed and carries no amounts (§2.1); the redirect endpoint
  re-reads everything from WHMCS.
- The payment's `custom` is HMAC-signed and bound to the charged amount (§2.3), so an
  API Key alone cannot make the webhook credit an invoice.
- The webhook fails closed on signature, receiver and shape, and records only what
  `GET /v3/payments/{id}` confirms (§2.3). Concurrent notifications are serialised.
  The signature timestamp is not checked for freshness: Khipu retries for two days, and
  a replayed notification can only re-confirm a payment that is already recorded.
- Every outgoing call: TLS peer and host verification on, https only
  (`CURLPROTO_HTTPS`), connect and total timeouts.
- Only `https://` payment URLs are followed.
- The JSON answer for `modal.js` holds what the redirect's `Location` already gave away
  (the payment URL) and takes the same signed form.
- Everything rendered into HTML is escaped (`Gateway::html()`); Khipu's error texts never
  reach the payer.
- Logs exclude payer personal data (§2.3).
- Library files have no side effects; `khipu/index.php` stops directory listing.

---

## 6. Development

### Tests

```bash
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" composer:2 install
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" php:7.2-cli php vendor/bin/phpunit
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" php:8.3-cli php vendor/bin/phpunit
```

PHPUnit 8.5 on purpose: the last one that installs on PHP 7.2 and still runs on 8.x.
`composer.json` pins `config.platform.php` to 7.2.5. Composer is a development tool only:
the module ships no `vendor/`.

New logic should stay testable the same way: anything that needs the network takes an
injectable transport (`Client`, `LegacyClient`); anything that decides goes in a pure
class. Code inside the three WHMCS entry points cannot be tested without WHMCS.
`modal.js` has no unit tests (the repository has no JavaScript tooling): check it in a
browser on the dev WHMCS, with the setting on modal, from the invoice and from checkout,
with one and with several payment methods ticked. `node --check khipu/modal.js` catches
syntax errors.

### Integration tests

`tests-integration/` (PHPUnit, `phpunit.integration.xml`) runs inside the dev WHMCS
against the real Khipu API with a demo account: `dev/integration-test.sh <version>`. It
covers what unit tests cannot reach: the three WHMCS entry points, WHMCS's own API, MySQL
locks and Khipu's live answers. See [dev/README.md](../dev/README.md) for the one-time
seed (two payments paid by hand) that the refund-success tests need.

Syntax check on both ends of the supported range:

```bash
for v in 7.2 8.4; do
  docker run --rm -v "$PWD":/app -w /app php:$v-cli \
    sh -c 'for f in khipu.php callback/*.php khipu/*.php; do php -l "$f" >/dev/null || exit 1; done && echo ok'
done
```

### Local WHMCS

`dev/` runs WHMCS 8.13 and 9.0 in Docker, with the module mounted from the repository.
See [dev/README.md](../dev/README.md).

### Packaging

```bash
./package.sh     # dist/whmcs-khipu.zip
```

The zip mirrors the WHMCS tree (`modules/gateways/…`) and contains only runtime files.
Version 2.x shipped a Composer `vendor/` into the shared `modules/gateways/` directory,
where it could clash with other gateways; 3.x keeps everything in `modules/gateways/khipu/`.

### Release checklist

1. `khipu/Version.php` → `PLUGIN`, and the version in `README.md` and both manuals.
2. Tests green on PHP 7.2 and 8.3; lint on 7.2 and 8.4; integration suite green on the
   dev WHMCS 9.0 (and 8.13 when a license allows it).
3. Try the zip on WHMCS 8.13 and 9.0 (`dev/`), **over a 2.x install** too: the upgrade
   path is what breaks in production.
4. `./package.sh`, GitHub release with `dist/whmcs-khipu.zip` attached.

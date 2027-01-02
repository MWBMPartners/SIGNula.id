# Billing setup

For whoever runs the site. PayPal stays switched off until the steps in `_docs/AUTOMATIC_RENEWAL_PLAN.md` are
finished, and nothing here has been tried against PayPal or Stripe.

**Check the set-up at `/admin/payments/setup`** (global administrators; linked from Payments). It lists what must
be fixed and what only you can confirm. It cannot tell that mail arrives, that the wording is lawful, or that a
payment works: test those.

**Real payments are blocked until you allow them on that page** (`billing.test_mode_guard`, changed nowhere else).
The button appears once a way to pay is set to live and nothing the page can detect is left to fix; blocking again
is always possible. A Stripe live secret key counts as live whatever `payment.stripe.mode` says, and cryptocurrency
(no sandbox here) always does. Pressing the button also asks Stripe and PayPal about their webhooks. While blocked,
plans already sold still renew at the provider, and refunds cannot be sent from the site. Nothing is
re-checked afterwards: if you change keys or settings later, look at the page again.

## 1. Database
Run the migrations in order, up to `087_email_change_confirm.sql`, before the new code is used.

## 2. The billing job
It also finishes withdrawals and sends plan e-mails (section 7).
The setup page counts it as running after two runs, no more than 3 hours apart, in which every step worked.
The admin "process now" button does not count: it only does part of the job.

It first asks PayPal and Stripe what may have been missed (payments, cancellations, failed renewals,
unfinished sign-ups), then ends plans whose paid time is over, asks PayPal and Stripe again to stop anything they have not yet
confirmed, and stops the renewal of any account that is waiting to be deleted. **Without it, a failed
cancellation is never retried.** (An account the age rule is still holding for a parent's approval is not
waiting to be deleted in this sense.)

1. Set the setting `payment.cron.secret_token` (payment settings) to a long random value.
2. In the hosting control panel, add a cron job that runs at least once an hour:
   `curl -s -H "Authorization: Bearer <that value>" https://<your-account-site>/cron/billing`
3. The answer includes `dailyCheck`: `payments` is money found that no message had told us of (if it keeps
   happening, the webhooks are not arriving); `unread` is what could not be asked about. Plans and sign-ups are tried again in an hour (a plan stopped in the last day, on every run), card checkouts
   on every run for up to 30 days; a plan stopped over 30 days ago and still unreadable, once a day.
   It also includes `providerStops`. **Watch `waiting`**: the number of plans where a stop has failed and is
   not yet confirmed. Above 0 means a provider may still take money. (`stopped` and `failed` count only that run:
   a failed stop waits longer between tries, up to a day, so most runs show `failed: 0` while one is still waiting.)
4. Each such plan also gets a `critical` line, `subscription_stop_failed`, in the activity log, at most once a day.
   Check the subscription in the PayPal or Stripe dashboard and cancel it there.
5. A `critical` line `stripe_payment_without_period` means money was taken that no plan could be given for:
   check it and refund it if it is owed. `paypal_payment_without_renewal` is the same for PayPal: the money is
   recorded against the plan, but the plan could not renew. `subscription_renewing_after_stop` means a provider
   would still have charged a plan whose renewal is off here; it was asked to stop again. Check that it did.

**The first run acts on the past too.** It asks PayPal or Stripe to cancel every old cancelled or expired plan
that still has a provider subscription id. One the provider does not know (made in test mode, say) stays in
`waiting` and is asked about for ever; empty its `paymentProviderSubscriptionID`, or set `providerStoppedAt`,
once you have checked in the dashboard that nothing can be charged.

## 3. Provider messages
- Stripe: **create the webhook endpoint with API version `2025-02-24.acacia`** (the version chooser when the
  endpoint is added). The site sends that version with its own requests, but that does not change what Stripe
  sends to the webhook. A different version logs `stripe_webhook_api_version` and some messages may not be
  understood.
- Stripe events to send: `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
  `checkout.session.async_payment_failed`, `checkout.session.expired`, `payment_intent.succeeded`,
  `payment_intent.payment_failed`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated`,
  `customer.subscription.deleted`, `charge.refunded`, `charge.refund.updated`, `refund.updated`, `refund.failed`.
- Stripe: **switch Adaptive Pricing off** (Dashboard, Settings, Adaptive Pricing). The site asks for it to be off
  on every checkout; the setting is a second guard, so nobody is shown one currency and charged another.
- Card key permissions, if a restricted key is used: Checkout Sessions, Coupons, Subscriptions, Products and
  Prices (write), Refunds (write), Charges, Invoices, Payment Intents and Webhook Endpoints (read). Plan changes
  also need to write subscription schedules: **check in the sandbox** which permission in the dashboard covers
  that (not confirmed here).
- PayPal: subscribe to `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.REFUNDED`,
  `PAYMENT.SALE.COMPLETED`, `PAYMENT.SALE.REFUNDED`, `BILLING.SUBSCRIPTION.ACTIVATED`,
  `BILLING.SUBSCRIPTION.PAYMENT.FAILED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.CANCELLED` and
  `BILLING.SUBSCRIPTION.EXPIRED`.
- Then press "Ask Stripe and PayPal now" on `/admin/payments/setup`. It reads their webhook settings and changes
  nothing. A restricted Stripe key without read access to webhook endpoints cannot be asked.

## 4. VAT
VAT is **off** until switched on at `/admin/payments/vat` (global administrators only; the general settings page
refuses these keys). Ask an accountant first (#233). While it is off, nothing mentions VAT.

- The page needs a UK VAT number, the business name and address, a rate, plans priced in pounds and a tick that
  the business is registered.
- "Listed prices include VAT" keeps every price as it is. "Before VAT" adds it on top, and suits business buyers
  only: prices shown to consumers must include VAT.
- Existing subscribers keep the price they agreed; VAT is counted within it from then on.
- Our own invoice is the VAT document. **Turn off Stripe's own invoice and receipt e-mails** (Dashboard,
  Settings, Customer emails): they do not mention VAT.
- After deploying, run `SELECT COUNT(*) FROM tblInvoices WHERE taxAmount > 0`. Any found state VAT that may not
  have been due; look at them before going further.
- The page checks plan currencies only when VAT is switched on, so do not add a plan in another currency while
  VAT is on (#239). Do not switch on usage billing while VAT is on (#238).

## 5. Refunds
Global administrators refund from `/admin/payments` (Stripe and PayPal payments only; refund anything else where
it was paid). The money is sent back through the provider, and a credit note is made. "Not confirmed" means the
provider gave no clear answer: **do not refund it again**; the billing job finds out. A full refund of the current
period ends the plan and stops renewal, wherever it was made.

**Check once, after deploying.** The old Refund button only marked payments as refunded; **no money was sent**.
This lists them, so each person can be checked and, if owed, refunded at the provider:

    SELECT paymentID, userID, amount, refundAmount, refundedAt, refundReason FROM tblPayments p
     WHERE refundAmount IS NOT NULL
       AND COALESCE(refundReason, '') NOT IN ('Refund processed via Stripe webhook', 'Refunded via PayPal')
       AND NOT EXISTS (SELECT 1 FROM tblPaymentRefunds r WHERE r.paymentID = p.paymentID);

## 6. Customers
They manage renewal at `/settings/billing`. Turning it off or cancelling works even when a way of paying is
switched off; turning it back on does not. Within 14 days they can also withdraw (section 7).

## 7. Plan e-mails and withdrawal

**Run migration 084 before this code is used.** Then:

1. At `/admin/payments/vat`, set the business name and contact e-mail, and set
   `payment.invoice.company_address`. Until set, e-mails and the terms show "[... not yet set]". Do not publish
   like that.
2. The e-mails need **two** jobs: the billing job (section 2) queues them and
   `web/_scripts/process_email_queue.php` sends them. Queued is not delivered.
3. Reminder timing: `payment.reminder_days` (7) and `payment.reminder_days_yearly` (30). Neither can be
   switched off. Only plans PayPal or Stripe will charge again are reminded.
4. Watch `/admin/payments/withdrawals`. "By hand" means send the money back where it was paid (always so for
   cryptocurrency), then press "I have refunded it".
   A PayPal payment can arrive after the withdrawal: the job waits up to 14 days for it, then lists it. Record there any withdrawal sent by e-mail or post.
5. Confirmations and "plan ended" e-mails cover only plans from when migration 084 ran
   (`payment.notices_since`).

What the law requires (timing, wording, which buyers, which contracts start a new 14 days) is **to be
confirmed by a lawyer**. Not covered: partner-platform sales, Ko-fi, other languages.

## 8. Changing plan

Card plans that are paid up and renewing can be changed at `/settings/billing`: another plan, monthly or yearly,
or both, from the end of the time already paid for. Nothing is charged, refunded or prorated before then. PayPal,
crypto, one-off plans and free trials cannot be changed online. **Run migration 085 first.** The billing job
(section 2) is needed: it settles changes Stripe did not clearly answer, and looks once a day that booked ones
are still booked (`planChanges` in its answer).

A `critical` line `plan_change_wrong_payment` means Stripe took a price that did not match the change: check the
subscription in the Stripe dashboard and refund what is owed. The setup page counts these.

Do not cancel a subscription schedule by hand in the Stripe dashboard: that ends the subscription at once.
Release it instead.

**Check with a Stripe test clock before selling** (none of this has been tried against Stripe):
1. Do this first: a plan bought through the site's checkout can be given a schedule that keeps its current price
   (checkout makes the price inline, and Stripe may treat such a price as inactive).
2. Monthly to yearly, yearly to monthly, and same period: exactly one invoice on the date, for the full new
   price, nothing prorated. Its `billing_reason`, and that the site moves the plan.
3. A subscription that renews on the 31st.
4. A card that fails on the change date: the old plan ends after 7 days.
5. With a change booked: turn renewal off, cancel, undo. Each must work.
6. Cancel a subscription while a schedule is attached to it: cancelling must work even if releasing fails.
7. Release the schedule after the new phase has started: later invoices must stay at the new price.

## Plan limits

Migration 086 records the limits and starts **watching**: nothing is refused, and each time something would be,
the activity log gets an `entitlement_would_deny` line.

1. Check the numbers on `/admin/payments/tiers` ("Change the limits" on each plan).
2. Read the `entitlement_would_deny` lines for a while.
3. To enforce, change the setting `entitlements.log_only` to `false`. To go back, set it to `true`.

Real payments stay blocked by the setup check page until limits are enforced. API speed limits apply even
while watching. Above a limit, what already exists keeps working; only adding is refused.

A plan you make yourself and put on sale is held to the Free limits until you set its own. A plan marked
"Custom" is not listed on the price pages and cannot be bought at checkout.


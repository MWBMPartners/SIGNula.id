# Billing setup

For whoever runs the site. PayPal stays switched off until the steps in `_docs/AUTOMATIC_RENEWAL_PLAN.md` are
finished, and nothing here has been tried against PayPal or Stripe.

## 1. Database
Run the migrations in order, up to `079_stopping_renewal.sql`, before the new code is used.

## 2. The billing job
It ends plans whose paid time is over, and asks PayPal and Stripe again to stop anything they have not yet
confirmed. **Without it, a failed cancellation is never retried.**

1. Set the setting `payment.cron.secret_token` (payment settings) to a long random value.
2. In the hosting control panel, add a cron job that runs at least once an hour:
   `curl -s -H "Authorization: Bearer <that value>" https://<your-account-site>/cron/billing`
3. The answer includes `providerStops` (`stopped`, `failed`). A `failed` count that stays above 0, or a
   `subscription_stop_failed` line in the activity log, means a provider may still take money: check the
   subscription in the PayPal or Stripe dashboard and cancel it there.

## 3. Provider messages
- Stripe: send `customer.subscription.updated` and `customer.subscription.deleted` to the webhook, with the
  invoice and checkout events already used.
- PayPal: subscribe to the `BILLING.SUBSCRIPTION.*` and `PAYMENT.SALE.*` events.

## 4. Customers
They manage renewal at `/settings/billing`. Turning it off or cancelling works even when a way of paying is
switched off; turning it back on does not.

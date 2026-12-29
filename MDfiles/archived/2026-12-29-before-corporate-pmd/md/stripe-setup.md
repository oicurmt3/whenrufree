# Stripe Payments Setup - Step by Step

How to set up Stripe Payment Links and the payment webhook for When RU Free.
The website code is already written. Payments are on. Day-to-day prices, lengths, links and the on/off switch are in **Admin > Setup > Payments**.

Live now: migration 019 has run, Terms and Privacy are published, and payments are on. Plans is on the home header, above the create form, on the profile page, and on a Hub the organiser runs. Buying stays on `plans.html`. Nothing is offered in the Android app. The steps below are how the Stripe links and webhook were set up, and how to turn selling off or swap keys later.

Never paste a Stripe signing secret, API key or `config.php` value into chat, email, a screenshot or git.

WhenRUFree values are shown like this: **WhenRUFree:** `value`.

---

## What this sets up

- Extra calendar: **WhenRUFree:** `A$5` once, unless changed in Admin > Setup
- Monthly pass: **WhenRUFree:** `A$29` for 12 months, one-off, no auto-renewal, unless changed in Admin > Setup
- Tip: the buyer chooses the amount

The site sends the buyer to Stripe. After payment, Stripe tells the site, and the site adds the purchase to the signed-in account. Card details never reach this server.

While payments are off, nothing is for sale and no free limits apply. A paid notice is still saved if the webhook secret is set, so test buys work before launch.

---

## Before you start

- The site is live on HTTPS. **WhenRUFree:** `https://whenrufree.net`
- `migrations/019_paid_plans.sql` has been run in phpMyAdmin. It adds the pass, extra-calendar and `purchases` tables. Safe to re-run.
- You can edit `/home/perthrel/grape_private/config.php` in cPanel File Manager. That file is outside the website folder. Do not put it in git.
- You have a Stripe account for When RU Free. Use an account you will keep.
- Accountant advice is done before real money is taken.

---

## Step 1 - Turn on the sandbox

1. Sign in at <https://dashboard.stripe.com/>.
2. Open the account menu and switch to **Sandbox** (Stripe may also call this **Test mode**).
3. Check the banner says you are in a sandbox. Test links and the test webhook secret only work in the sandbox. Live links and the live secret are a separate set, made later.
4. Set the account currency to **AUD** if it is not already.

Do all of the steps below in the sandbox first.

---

## Step 2 - Make the three Payment Links

Open **Payment Links** (search the dashboard for "Payment links" if the menu has moved). Make three links. For each one, use a **one-off** price, not a subscription.

### Extra calendar

1. Click **+ New** (or **+** then **Payment link**).
2. Add a product named something like `Extra calendar`.
3. Price: `5.00` **AUD**, one-off.
4. Quantity: `1`. Turn **adjustable quantity** off.
5. After the payment: redirect to **WhenRUFree:** `https://whenrufree.net/plans.html?paid=extra`
6. Create the link.

### Monthly pass

1. New payment link.
2. Product named something like `Monthly pass`. If the product already exists under an older name, rename it in Stripe so checkout matches the site.
3. Price: `29.00` **AUD**, one-off. Do not choose a recurring / monthly price.
4. Quantity: `1`. Turn adjustable quantity off.
5. Redirect: **WhenRUFree:** `https://whenrufree.net/plans.html?paid=pass`
6. Create the link.

### Tip

1. New payment link.
2. Choose **Customers choose what to pay**.
3. Title: something like `Tip`. Currency **AUD**. Leave any minimum and maximum empty unless you want them.
4. Redirect: **WhenRUFree:** `https://whenrufree.net/plans.html?paid=tip`
5. Create the link.

### Copy the two values for each link

For each link you need:

- The buy address, which starts with `https://buy.stripe.com/`
- The Payment Link ID, which starts with `plink_`

The buy address is **not** the ID. Open the link in the dashboard. The `plink_...` ID is at the end of the browser address (`.../payment-links/plink_...`).

Copy the buy address with **no** `?` and nothing after it. The site adds the buyer's account number itself. A link saved with `?client_reference_id=` already on it will be refused.

Sandbox buy addresses contain `test_`. Live ones do not.

---

## Step 3 - Make the webhook

The webhook is how Stripe tells the site that someone paid.

1. Open **Workbench** > **Webhooks**, or search the dashboard for "Webhooks".
2. Click **Create an event destination** (or **Add endpoint**).
3. Events from: **Your account**.
4. Payload: **Snapshot**. Do **not** choose Thin. This site reads the full checkout object.
5. API version: leave the default.
6. Select exactly these two events:
   - `checkout.session.completed`
   - `checkout.session.async_payment_succeeded`
7. Continue, then choose **Webhook endpoint**.
8. Endpoint URL, exact:

   **WhenRUFree:** `https://whenrufree.net/api.php?action=stripe_webhook`

9. Name: something like `WhenRUFree payments`. Create it.
10. On the destination page, reveal the signing secret. It starts with `whsec_`. Copy it somewhere private, then hide it again.

A sandbox webhook and a live webhook each have their own secret, even if the URL is the same.

---

## Step 4 - Put the webhook secret in config.php

The webhook secret always stays in `config.php`. It is never shown in Admin.

1. In cPanel File Manager, open `/home/perthrel/grape_private/config.php`.
2. Find the `paid` block. If it is missing, add it before the final `];`.
3. Fill in at least the secret. Keep `'enabled' => false`. The links can go here for the first setup, or later in Admin.

```php
    // Paid plans. The webhook secret stays here. Leave enabled false until launch.
    'paid' => [
        'enabled' => false,
        'webhook_secret' => 'whsec_...',
        'extra' => ['link' => 'https://buy.stripe.com/test_...', 'link_id' => 'plink_...', 'price' => 'A$5'],
        'pass'  => ['link' => 'https://buy.stripe.com/test_...', 'link_id' => 'plink_...', 'price' => 'A$29'],
        'tip'   => ['link' => 'https://buy.stripe.com/test_...', 'link_id' => 'plink_...'],
    ],
```

4. Use straight quotes only. The last line of the `paid` block is `],` with **one** comma. The file must still end with `];`.
5. Save.
6. Check the site is still up: `https://whenrufree.net/api.php?action=get_site_config` must return JSON, not a blank error page. If it fails, the config file has a typing error. Fix it before doing anything else.
7. If you can, run `php -l` on a downloaded copy of `config.php`. Do not leave that copy in Downloads.

---

## Step 4b - Check the payment settings in Admin

1. Open `https://whenrufree.net/admin.html` and sign in.
2. Open **Setup Page**, then **Payments**.
3. Leave **Payments on** unticked until launch.
4. Check or fill in:
   - Free calendars running at once
   - Paid calendars: days ahead
   - Monthly pass length (months)
   - Days after a pass ends before normal clean-up
   - Days to use an extra calendar
   - Hubs without a pass
   - Hubs with a Monthly pass
   - Calendars running with a Monthly pass
   - Plan card bullet points: untick to hide one, or type new wording. Blank keeps the default shown in grey
   - Displayed prices, Stripe Payment Links and `plink_...` IDs for the extra calendar and the pass
   - The tip link and ID, or leave the tip link blank to hide tips
5. Save.

Until you save Payments in Admin, the links in `config.php` are used. After that save, Admin wins, including a blank tip link. The free-calendar count, paid days, pass months and grace days come from Admin (defaults 3, 360, 12 and 30). Free calendars still end within Max range. Extra calendars last 30 days, Hubs are limited to 1 without a pass, and a pass covers 10 Hubs and 50 running calendars unless changed. The paid days ahead apply only to calendars the buyer organises; calendars others add to those Hubs keep their own date limit. Pass calendars can end no later than the grace days after the pass ends. Bullet points can use placeholders such as `{free_calendars}`, `{paid_days}`, `{credit_days}` and `{pass_calendars}`; the full list is on that page. **Text after price** under Monthly pass changes or hides the wording beside that price and accepts the same placeholders.

The status line says whether the paid-plan tables are ready, whether the webhook secret is set, and whether selling is on.

The displayed price is only the wording on the site. Stripe charges the amount on the Payment Link, so change both together.

A product is ignored unless its link is a bare `https://` address and its link ID starts with `plink_`.

---

## Step 5 - Test a sandbox purchase

While payments are off, `plans.html` will not show buy buttons. Test with the Stripe links directly. Payments are currently on, so the Plans page shows the buy buttons.

1. Sign in on the site.
2. In **Admin > Accounts**, note the **ID** of the account you will buy with.
3. Open the extra-calendar buy link with that ID on the end:

   `https://buy.stripe.com/test_...?client_reference_id=ACCOUNT_ID`

   Example shape only: `...?client_reference_id=1`
4. Pay with Stripe's test card `ACCT-000015`, any future expiry date, and any 3-digit CVC.
5. Stripe should send you back to `plans.html?paid=extra`.
6. In **Admin > Accounts**, that account should now have one extra calendar.
7. Repeat for the pass link. The account should show a pass end date about the pass length ahead (12 months unless you changed it).
8. The tip link can be opened without an account ID.

If the payment works on Stripe but the account does not change:

- Check the webhook is Active and listening to the two events above.
- Check `webhook_secret` in `config.php` is the secret for **this** sandbox destination.
- Check the `plink_...` IDs in **Admin > Setup > Payments** match the links you paid with. If Payments has never been saved there, check the IDs in `config.php`.
- Look in `grape_private/logs/security_YYYY-MM.log` for `PLAN_PURCHASE`, `PLAN_PURCHASE_UNMATCHED` or `STRIPE_SIGNATURE_REFUSED`. The log never stores the secret.

A purchase with no matching account is logged as `PLAN_PURCHASE_UNMATCHED`. Find the checkout in Stripe, then set the pass or extra calendars by hand in **Admin > Accounts**.

---

## Step 6 - Switch to live Stripe details

Do this only after the sandbox tests work.

1. Leave the sandbox. In Stripe, switch to the live account.
2. Make the same three Payment Links again, with the same prices, quantity, redirects and one-off pass. Live buy addresses do not contain `test_`.
3. Make a live webhook with the same URL, the same two events, and **Snapshot** payload. Copy the live `whsec_...` secret.
4. Put the live webhook secret in `config.php`. Leave `'enabled' => false`.
5. Save, then check `get_site_config` still returns JSON.
6. Put the live buy links and live `plink_...` IDs in **Admin > Setup > Payments**, or in `config.php` if Payments has never been saved in Admin. Leave **Payments on** unticked.
7. Optional live check: buy one item with a real card, confirm it reaches the account, then refund it in Stripe and correct the account in **Admin > Accounts**.

---

## Step 7 - Switch payments on

Do not tick **Payments on** until all of these are done:

- Migration 019 has run
- Live extra-calendar and pass links and `plink_...` IDs are saved
- The live webhook secret is in `config.php`
- The approved Terms and Privacy wording is published
- The Android app shows no prices and no Plans links
- Founding clubs have their pass date set in **Admin > Accounts** on launch day, and Permanent is turned off for those calendars if that was the plan

Then tick **Payments on** in **Admin > Setup > Payments**, save, and check:

- `https://whenrufree.net/api.php?action=account_plan` no longer says `"enabled":false`
- `https://whenrufree.net/plans.html` shows the extra calendar and the pass
- A signed-in buy button opens Stripe

Admin refuses to turn payments on if the extra or pass links are missing, migration 019 has not run, or the webhook secret is missing.

To turn selling off again, untick **Payments on** and save. Limits and sale pages go away. Passes and extra calendars already bought are kept.

---

## Finding a purchase in Stripe

Buyers see a reference on each purchase under **Purchase history** on their profile page. Search Stripe for a `pi_` reference, or paste a `cs_` reference into Workbench > Inspector.

Purchases made before `pi_` references were saved show `cs_`. Within 15 days of the payment, open that `checkout.session.completed` event in Workbench > Webhooks > Event deliveries and click **Resend**. The site then saves the `pi_` reference without crediting the purchase again.

---

## Refunds

Refund in Stripe, then correct the account in **Admin > Accounts**. The site does not take the pass or extra calendar back by itself.

---

## Quick checklist

- [ ] Migration 019 run
- [ ] Sandbox on
- [ ] Extra calendar link: A$5 AUD, quantity 1, adjustable quantity off, redirect `?paid=extra`
- [ ] Monthly pass link: A$29 AUD, one-off, quantity 1, adjustable quantity off, redirect `?paid=pass`
- [ ] Tip link: customer chooses the amount, AUD, redirect `?paid=tip`
- [ ] Each Payment Link is the bare `https://buy.stripe.com/...` address
- [ ] Each link ID starts with `plink_`
- [ ] Webhook URL exact, two checkout events, Snapshot payload
- [ ] Signing secret in `config.php` only, then hidden on the Stripe page
- [ ] Payments checked in **Admin > Setup > Payments**, still off until launch
- [ ] Site still returns JSON after saving config
- [ ] Sandbox test buy reaches the account
- [ ] Live links and live webhook secret swapped in
- [ ] Terms, Privacy and Android app checked
- [ ] **Payments on** only at launch

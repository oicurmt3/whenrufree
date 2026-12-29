# Stripe Payments Setup

Self-serve Stripe checkout is no longer offered. WhenRUFree has Free limits and a contact-only Corporate plan. There is no buy button and no tip.

The click-by-click Stripe Payment Link and webhook steps from the earlier Extra calendar and Monthly pass sales are archived in `MDfiles/archived/2026-12-29-before-corporate-pmd/md/stripe-setup.md`.

## What is live now

- **Admin > Setup > Payments**: tick **Payments on** to apply Free and Corporate limits. Unticked, the app is fully free.
- Corporate is arranged by contacting the WhenRUFree admin. The admin sets that account's end date on the Accounts tab.
- `POST stripe_webhook` still checks the Stripe signature when `paid.webhook_secret` is set, then always answers `ignored`. Old notices no longer add a purchase.

Never paste a Stripe signing secret, API key or `config.php` value into chat, email, a screenshot or git.

If an old webhook is still configured in Stripe, you can leave it or turn it off. Either way the site grants nothing. Purchase history still shows earlier checkouts, with a Stripe reference the buyer can copy.

Limits, contact details, marketing wording and feature bullets: `deployment.md`, "Switching plan limits on".

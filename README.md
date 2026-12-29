# When RU Free?

Privacy-focused group availability scheduling. Free sign-in with Google, Facebook or a passkey; no email stored, no PINs, no tracking, no ads.

**Live:** [whenrufree.net](https://whenrufree.net) 

**Who is who:** an **organiser** creates and manages a calendar or Hub. The **WhenRUFree admin** is the site administrator (the panel at `admin.html`); it is not a calendar or Hub role.

## What It Does

An organiser signs in, creates a calendar with custom time slots, date ranges, and status options, and shares its link. Participants sign in, join with their profile name (or a name just for that calendar), and tap slots to mark availability. The app scores and ranks date+slot combinations so the group can find the best match.

## Key Features

- Sign in with Google (openid only), Facebook (user ID only) or a passkey (fingerprint, face or screen lock). Only a keyed hash of the provider's ID is stored - never an email, name or photo
- Private unique username; a profile name used on calendars by default, with a per-calendar override
- Profile page: edit your name, manage sign-in methods, see all your calendars and Hubs, sign out, delete your account; organisers can print a poster, copy or share the link, move a calendar to a Hub or delete it, delete a Hub they organise, and members can leave one (their name and choices are removed)
- No PINs: the unique link is the invite, and who you are comes from your account. Names and Hubs from before accounts can be claimed once with their old PIN
- Optional access emoji: the organiser picks 1 of 35 emoji for a calendar or Hub as an invite confirmation; each account picks it once (calendars in a Hub use the Hub's emoji unless they have their own)
- Anyone signed in with the link can open a calendar or Hub; they can join a calendar while it is still running. The link is the only access control, so share it only with people you trust
- Organisers can block anyone on a calendar; their access is paused and their answers are left out until unblocked
- Reporting: any member can report another member to the organiser (who sees who reported and decides silently, blocks, removes or escalates); a report about the organiser goes straight to the WhenRUFree admin, so it can never be dismissed by the person it is about
- Three privacy modes: Open (everyone sees all), Hidden (only organiser sees individual choices), Blind (nobody sees individual choices). Names are private on Blind, and on Hidden unless the organiser ticks "Show everyone who has joined (but not their choices)"
- Customisable time slots (6 by default), status options (1-5 with colours and weights), and date ranges (up to 360 days). The limits are set in Admin > Setup; options never go above 5 or dates above 360 days
- Tick an option as the default (every slot starts there), or leave all options unticked and pick one of five greys for slots nobody has answered
- Date filtering: organiser can show/hide specific dates for participants; hiding a date deletes everyone's answers for it after a confirmation
- Finished calendars: after the last date a calendar is view only until the organiser extends it. People who have not joined can still view it, but they cannot join or claim an old name
- Auto-ranked "Best Match" analysis with expandable rosters
- See anyone's calendar read only from the People list, following the same privacy rules as the Best Match names
- The organiser's answers show as a coloured slot edge on Open calendars; the organiser can turn it off in Calendar settings
- The home page can be browsed while signed out; tapping the form asks you to sign in
- Organiser can lock in a chosen date+slot to finalise the calendar
- Booking mode: limit each slot to 1-20 people (first come, first served) and optionally the bookings per person (per day or in total); taps toggle and save like a normal calendar, full slots are locked, and a Bookings card lists your own (Mine) or Free slots, or Booked / Free for the organiser
- Organiser message visible to all participants
- Auto-save with manual save fallback
- Template URLs for pre-configured calendars
- Google Calendar and ICS export from rank cards
- CSV export of results for one calendar, all calendars or a Hub (with limits on: Corporate plans)
- Mobile-responsive with 44x44px touch targets
- Automatic cleanup of inactive calendars, Hubs and accounts (configurable retention)
- Site owner backups: the cleanup job saves a copy of the database (and `config.php`) to a private server folder, and Admin has a **Back up now** button. Optional encrypted copies on Cloudflare R2, Google Drive and email
- Up to 17 category icons (Material Symbols Outlined)
- Calendar Hubs: one private link lists multiple calendars; calendars are added by the Hub organiser only unless the organiser turns on "Let other people add their own calendars"; managed by the account that created it
- WhenRUFree admin panel: opens with the admin password, or straight away for accounts listed in `config.php` `admin.account_ids`; manages calendars, Hubs, accounts, reports, permanent retention, site config, payment settings, plan card bullet points and price text, and backups, and can create test users to open in this browser (no separate sign-in)
- Plans: while **Payments on** is ticked, free use is a set number of calendars at once (3 unless Admin changes it), each ending within Max range, and one Hub. Corporate is arranged by contacting the WhenRUFree admin, who sets that account's end date. Corporate covers up to 50 calendars across 10 Hubs unless changed; calendars others add keep their own date limit; Corporate dates end no later than the grace days after the plan. Unticked, the app is fully free. Free and Corporate limits, contact details, marketing wording and feature bullets are in Admin > Setup > Payments. Earlier purchases, if any, still show in Purchase history with a Stripe reference. Terms and Privacy cover the plans. While limits are on, the home header shows Plans, or Corporate for a current Corporate account. A compact green Plans panel sits above the create form, and an X hides it. Plans is also on the profile page and on a Hub you organise. Links and help notes stay hidden while Payments is off, and nothing is offered in the Android app

## Tech Stack

- **Frontend:** Vanilla JS, custom CSS, semantic HTML5
- **Backend:** PHP 8.x (procedural), single api.php entry point with helpers in includes/
- **Database:** MariaDB via PDO
- **Hosting:** cPanel shared hosting
- **Icons:** Material Symbols Outlined (self-hosted woff2)
- **Frameworks:** None. No build step.

## File Structure

```
hub.html         - Hub landing / create page
hub.js           - Hub logic and save panel
hub.css          - Hub styles
go/index.html    - Go to calendar or Hub by code or URL
index.html       - Calendar creation page
index.js         - Creation page logic
save-kit.js      - Calendar link kit: copy, share, email, download, poster (create page and profile page)
poster.js        - Buttons inside the poster pop-up (Copy code, Copy link, Print)
index.css        - Creation page styles
calendar.html    - Calendar view/interaction page
calendar-*.js    - Calendar logic, 6 files loaded in order: core, users, grid, rank, booking, main
calendar.css     - Calendar styles
account.html     - Profile page: username, profile name, sign-in methods, calendars and Hubs, sign out, delete
account.js       - Profile page logic
account-core.js  - Sign-in panel, account badge and API error handling shared by every page (window.Account)
account.css      - Sign-in panel, badge and profile page styles
passkey.js       - Passkey browser helper (window.Passkey)
emoji.js         - Access emoji list, picker, gate popup and grant storage (window.AccessEmoji)
emoji.css        - Access emoji picker / gate styles
export.js        - Results spreadsheet download for the profile, calendar and Hub pages (window.ResultsExport)
includes/        - Server-only PHP helpers for api.php (http, data, security, sessions, hubs, accounts, oauth, webauthn, lockout, access, booking, members, reports, app_link, plans, export, db_backup); blocked by .htaccess
migrations/      - SQL migrations (blocked from the web)
tools/           - Owner-only backup helpers (backup-tool.php, copy-backups.ps1); kept in git, never uploaded
admin.html       - WhenRUFree admin panel
admin-*.js       - Admin panel logic, 5 files loaded in order: core, calendars, hubs, accounts, setup
admin.css        - Admin panel styles
api.php          - All backend endpoints (~3,100 lines); helpers live in includes/
cleanup.php      - Cron maintenance script
_htaccess        - Apache security rules
guide.html       - User help page
faq.html         - FAQ page
ideas.html       - Template gallery
ideas.js         - Template gallery buttons
page-ui.js       - FAQ toggles, Back links, live limits and Plans links on the help and legal pages
go/go.js         - Go page logic
app-link.html/js - Hands a browser sign-in to the Android app with a one-time code
terms.html       - Terms of service
privacy.html     - Privacy policy
plans.html/js/css - Free and Corporate cards; contact for Corporate; hidden while Payments is off
robots.txt       - Search engine directives
```

## Database Tables

- `accounts` - Private username, profile name, created / last seen (`created_by_admin` flags test users)
- `account_identities` - Google / Facebook logins as keyed hashes of the provider's user ID
- `account_passkeys` - Passkey public keys
- `account_sessions` - Hashed 30-day sign-in sessions
- `account_access` - Access emoji already picked by an account
- `account_hubs` - Hubs an account has opened (profile page list)
- `account_app_links` - Hashed one-time codes that hand a browser sign-in to the Android app
- `purchases` - Earlier Stripe checkouts, if any: session ID, account, product, amount and date
- `extra_credits` - Unused extra calendars from earlier sales; no longer granted
- `calendars` - Calendar configuration and metadata (`group_id` FK when in a Hub; `hide_names`, `show_organiser_marks`)
- `groups` - Hub metadata, organiser account (`organiser_account_id`), who may add calendars (`allow_member_calendars`) and, until claimed, the old organiser PIN hash
- `users` - Names per calendar (`account_id`, `name_custom`, role, `blocked`; old unclaimed names still have a PIN hash)
- `availability` - Status selections per user/date/slot
- `access_grants` - Hashed 30-day grants issued after the right access emoji is picked
- `access_attempts` - Wrong emoji picks per IP and calendar/Hub
- `reports` - Someone reported on a calendar: a snapshot of their name, the reason and details, the reporter's name, and the audience (`organiser` or `super`) that decides it
- `api_rate_limit` - Per-IP request throttling

The old `user_sessions`, `group_sessions`, `user_passkeys` and `group_passkeys` tables are no longer used. The draft migration that dropped them (008) was removed from the repo on 2026-12-05, so they stay until a new one is written.

## Security Model

- CSRF tokens on all POST requests
- Per-IP rate limiting (configurable, default 120/min), plus per-action limits on sign-in and account changes
- Account sessions: HttpOnly, Secure, SameSite=Lax cookie; 64-char hex, stored as SHA-256; 30 days, renewed on use
- Google / Facebook: signed state cookie, OIDC nonce and PKCE; provider IDs stored only as HMAC-SHA-256 with a server secret
- Passkeys: user verification required, origin + RP ID checked, single-use challenges, sign-counter replay detection
- Old PIN claims: password_verify; 5 wrong PINs lock for 5 min, then 15 min, 2 hours, 2 days
- Block: checked server-side after the emoji on every calendar request; a blocked person gets 403 `BLOCKED` and their answers are left out of views and Best Match
- Reports: routed server-side, never by the client. A report about another member goes to the calendar's organiser (`audience = 'organiser'`); a report about the organiser goes to the WhenRUFree admin (`audience = 'super'`), whose queue also keeps reports after the calendar is deleted. Organiser inboxes never see usernames; only the WhenRUFree admin panel does
- Access emoji: checked server-side before every calendar/Hub request; 3 wrong picks lock that IP for 5 min, then 15 min, 2 hours, 2 days; max 20 wrong picks and 30 unknown codes per IP per hour; grants stored as SHA-256 hashes; the emoji is never sent to visitors
- Calendar tokens: 8-char URL-safe (new) or 48-char (legacy)
- All dynamic HTML output escaped
- Security headers on every response from `.htaccess` (and again in `api.php`): Content-Security-Policy with `script-src 'self'` (no inline scripts), HSTS, `X-Frame-Options: DENY`, `nosniff`, `no-referrer` and Permissions-Policy; HTTP redirects to HTTPS; pages and API replies are `no-store`
- Prepared statements for all database queries
- Security event logging to private directory
- .htaccess blocks direct access to sensitive files

## Documentation

- [API Reference](MDfiles/API%20Reference.md) - Complete endpoint documentation
- [Deployment Guide](MDfiles/deployment.md) - Server setup and configuration
- [Google Sign-In Setup](MDfiles/google-oauth-setup.md) - Step-by-step Google Cloud console setup (reusable for other sites)
- [Stripe Payments Setup](MDfiles/stripe-setup.md) - Earlier Stripe checkout setup; self-serve sales are no longer offered
- [User Manual](MDfiles/user_manual.md) - End-user instructions
- [JS Functions Reference](MDfiles/js_functions.md) - Frontend function catalogue
- [Data Dictionary](MDfiles/dictionary.md) - Database schema reference
- [Changelog](MDfiles/changelog.md) - Version history
- [Handover Guide](MDfiles/handover.md) - Developer onboarding

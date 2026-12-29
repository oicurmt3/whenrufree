# api.md - Quick Reference

Concise endpoint list for `api.php?action=...&c=TOKEN`. Endpoints are in `api.php`; helpers are in `includes/*.php`.

## Request Format

- GET endpoints: query parameters
- POST endpoints: JSON body, requires `X-CSRF-Token` header
- Who you are: the HttpOnly `wruf_account` cookie (30 days, sent automatically). There are no PINs and no auth headers
- Everything except `csrf_token`, `diag`, `get_site_config`, `account_*`, `oauth_*` and `admin_*` needs a signed-in account with a username and profile name (401 `ACCOUNT_REQUIRED`, 403 `ACCOUNT_SETUP`)
- Calendars / Hubs with an access emoji: the organiser, people with a name on the calendar and accounts that picked it before pass; others add `X-Access-Grant` (grants from `access_check`, comma-separated, max 3) or get 403 `ACCESS_REQUIRED`
- Block: a person the organiser has blocked on a calendar is refused everywhere on it (403 `BLOCKED`); their answers are left out of views and Best Match
- Finished calendars (`end_date` before today in UTC-12): `save`, `reset_user`, `reset_all`, `choose_slot`, `set_bookings_closed`, `save_date_filter`, `save_rank_sort`, `save_organiser_message`, `set_organiser_marks`, `set_access_emoji`, `join_calendar` and `claim_name` answer 403 `CALENDAR_FINISHED`

## Endpoints

Role column: "joined" = the account has a name on the calendar; "organiser" = that name holds the database role `admin`; "Hub organiser" = `groups.organiser_account_id`; "WhenRUFree admin" = the site panel in `admin.html` (the `super` role in the table below), never a calendar or Hub organiser.

| Action | Method | Auth | Role | Description |
|--------|--------|------|------|-------------|
| `csrf_token` | GET | - | - | Get CSRF token |
| `get_site_config` | GET | - | - | Public site config and feature flags; Free and Corporate numbers, contact details and marketing wording, never Stripe links or the webhook secret |
| `account_me` | GET | - | - | Signed in?, username, profile name, which sign-in methods are on |
| `account_update` | POST | Account | - | Set username (`username`) and/or profile name (`display_name`) |
| `account_logout` | POST | CSRF | - | Sign out on this device |
| `account_methods` | GET | Account | - | List Google / Facebook / passkey methods |
| `account_remove_method` | POST | Account | - | Remove one method (`type`, `id`); never the last |
| `account_memberships` | GET | Account | - | Calendars and Hubs for the profile page; organiser rows add `created_at`, `booking`, `access_emoji`, `access_hub`, `can_export`; organised Hubs and the reply itself add `can_export` |
| `account_delete_preview` | GET | Account | - | What deleting the account would remove |
| `account_delete` | POST | Account | - | Delete account and everything it owns (`confirm` = username) |
| `account_leave_calendar` | POST | Account | joined | Remove your own name and choices from `c`; the calendar stays |
| `account_delete_calendar` | POST | Account | organiser | Delete `c` for everyone (organiser-audience reports go too; reports about you stay) |
| `account_delete_hub` | POST | Account | Hub organiser | Delete `g`; its calendars are detached |
| `export_results` | POST | Account | organiser | CSV of results (`scope` = `calendar` with `calendar`, `hub` with `hub`, or `all`); returns `filename`, `csv`, `calendars`, `skipped` |
| `account_plan` | GET | - | - | Free and Corporate limits, contact and marketing wording, card bullets and, when signed in, this account's Corporate end date, `pass_end`, running calendars (`running`, `organised`) and Hubs used; `{enabled: false}` while Payments is off |
| `account_purchases` | GET | Account | - | This account's own earlier purchases, newest first (up to 100): `product`, `amount_cents`, `currency`, `at`, `ref` (Stripe `pi_`, or `cs_` for older purchases) |
| `stripe_webhook` | POST | Stripe signature | - | Leftover Stripe notice; no sign-in or CSRF. Signature must match; every notice is `ignored` and grants nothing |
| `account_app_link_mint` | POST | Account | - | One-time code that hands this sign-in to the Android app (5 minutes) |
| `account_app_link_exchange` | POST | - | - | App trades `code` for a session token; no CSRF |
| `account_passkey_signup_begin` / `_finish` | POST | CSRF | - | Create an account with a passkey |
| `account_passkey_add_begin` / `_finish` | POST | Account | - | Add a passkey to the account |
| `account_passkey_login_begin` / `_finish` | POST | CSRF | - | Sign in with a passkey (usernameless) |
| `oauth_start` | GET | - | - | Browser redirect to Google / Facebook (`provider`, optional `mode=link`, `return`) |
| `oauth_google` / `oauth_facebook` | GET | - | - | Provider redirect back; signs in or links, then redirects with `?signin=` |
| `access_check` | POST | CSRF | - | Check a picked emoji (`emoji` 0-34) for `c` or `g`; remembers it for the account and returns a 30-day `access_grant` |
| `access_settings` | GET | Account | organiser / Hub organiser | Current emoji (`c` or `g`) |
| `set_access_emoji` | POST | Account | organiser | Set or remove the calendar's emoji (`emoji` 0-34 or null) |
| `set_group_access_emoji` | POST | Account | Hub organiser | Set or remove the Hub's emoji |
| `manage_calendar_user` | POST | Account | organiser | One person, one decision (`user_id`): `blocked` 1/0, `delete` 1, `report_reason` / `report_details`; applied report, then block, then delete. Always reports to the WhenRUFree admin |
| `report_user` | POST | Account | joined | Report someone (`user_id`, `reason`, optional `details`) to the organiser, or to the WhenRUFree admin when the report is about the organiser |
| `calendar_reports` | GET | Account | organiser | Open member reports for this calendar, with who reported |
| `decide_calendar_report` | POST | Account | organiser | `report_id` + `decision` dismiss / block / remove / escalate |
| `calendar_meta` | GET | Account | - | Calendar config + `account: {profile_name, me, claimable}`, `hide_names`, `names_private`, `null_color`, `default_status`, `organiser_marks`, `max_end_date`, `plan` (organiser, with `pass_end`), `finished`, `finished_before`, `can_export`, `reports_available`, `open_reports` |
| `group_meta` | GET | Account | - | Hub listing (`g` param, not `c`) with `organiser_name`, `is_organiser`, `claimable`, `allow_member_calendars`, `add_policy_available`, `plan_covered`, `plan_end`, `plan_full`, `can_export` |
| `create_group` | POST | Account | - | Create Hub (optional `organiser_name`, `access_emoji`, `allow_member_calendars`; adds stay organiser-only unless `allow_member_calendars` is sent); 403 `PLAN_HUBS` over the plan's Hub limit |
| `set_group_add_policy` | POST | Account | Hub organiser | Who may add calendars: `allow` 1 = anyone with the link, 0 (default) = organiser only |
| `set_group_title` | POST | Account | Hub organiser | Rename the Hub (`title`, 1-80 characters; whitespace collapsed, `<`/`>` stripped) |
| `claim_hub` | POST | Account | - | Claim an old Hub once with its organiser PIN (`g`, `pin`) |
| `add_calendar_to_group` | POST | Account | organiser | Attach calendar to Hub; 403 `HUB_ADDS_CLOSED` unless the Hub organiser or `allow_member_calendars` is on; 403 `PLAN_PASS_FULL` when the Hub's pass is full |
| `remove_calendar_from_group` | POST | Account | organiser or Hub organiser | Detach calendar from Hub |
| `users` | GET | Account | - | List names (`mine`, `claimable`, `blocked` for the organiser) + `total`, `names_hidden` |
| `availability` | GET | Account | - | Read availability (from/to params); blocked people left out |
| `create_calendar` | POST | Account | - | Create calendar; the account is organiser (optional `admin_name`, `group_token`, `hide_names`, `null_color`, `default_status`); with `group_token` the Hub add policy applies; 403 `PLAN_PASS_FULL` when the pass is full; 403 `PLAN_PASS_DATES` past the pass end plus grace days |
| `join_calendar` | POST | Account | - | Join with the profile name or a per-calendar `display_name`. Refused once the calendar has finished |
| `rename_user` | POST | Account | joined (self) / organiser | Rename (`display_name`, or `use_profile` for yourself) |
| `claim_name` | POST | Account | - | Claim an old name once with its PIN (`user_id`, `pin`). Refused once the calendar has finished |
| `save` | POST | Account | joined (self) / organiser | Save availability changes (days hidden by the date filter are ignored; booking calendars: capacity checks, returns `rejected`) |
| `reset_user` | POST | Account | joined (self) / organiser | Delete user's availability |
| `reset_all` | POST | Account | organiser | Delete ALL availability |
| `save_date_filter` | POST | Account | organiser | Update date filter selections; deletes answers on newly hidden days (`confirm_remove` 1 when others have joined). Returns `dates`, `removed_days` |
| `save_rank_sort` | POST | Account | organiser | Set score/date sort order |
| `save_organiser_message` | POST | Account | organiser | Update organiser note |
| `choose_slot` | POST | Account | organiser | Lock in date+slot (freeze); not on a hidden day |
| `unchoose_slot` | POST | Account | organiser | Reopen frozen calendar |
| `set_bookings_closed` | POST | Account | organiser | Close (`closed` 1) or reopen (0) bookings on a booking calendar |
| `update_calendar_details` | POST | Account | organiser | Change the title and/or move the last date later (`title`, `end_date`; up to `max_end_date`); a finished calendar can only be extended to `finished_before` or later; 403 `PLAN_PASS_DATES` past a pass's cover |
| `set_organiser_marks` | POST | Account | organiser | Show (`on` 1) or hide (0) your answers as a coloured slot edge on Open calendars (migration 010) |
| `admin_login` | POST | CSRF | - | WhenRUFree admin login |
| `admin_login_account` | POST | CSRF + account | - | WhenRUFree admin session for an account listed in `admin.account_ids` |
| `admin_get_config` | GET | WhenRUFree admin | super | Setup form, including Free and Corporate settings, contact and marketing wording, bullet points with defaults, `server_backup` and `backup_status`; never the webhook secret |
| `admin_save_config` | POST | WhenRUFree admin | super | Save Setup, including Payments, Free and Corporate settings, plan bullets and `server_backup` |
| `admin_backup_now` | POST | WhenRUFree admin | super | Make a fresh server backup without clean-up (12 an hour); returns `backup_status`; 409 while backups are off |
| `admin_calendars` | GET | WhenRUFree admin | super | List all calendars (includes optional Hub fields) |
| `admin_set_permanent` | POST | WhenRUFree admin | super | Toggle never_expires |
| `admin_delete_calendar` | POST | WhenRUFree admin | super | Delete calendar |
| `admin_groups` | GET | WhenRUFree admin | super | List all Hubs |
| `admin_group_calendars` | GET | WhenRUFree admin | super | List calendars in a Hub |
| `admin_set_group_permanent` | POST | WhenRUFree admin | super | Toggle Hub never_expires |
| `admin_delete_group` | POST | WhenRUFree admin | super | Delete Hub (detaches calendars) |
| `admin_list_users` | GET | WhenRUFree admin | super | List users for calendar (`has_account`, `locked_seconds`) |
| `admin_delete_user` | POST | WhenRUFree admin | super | Delete user from calendar |
| `admin_unlock_user` | POST | WhenRUFree admin | super | Clear a claim lockout on an old name |
| `admin_unlock_group` | POST | WhenRUFree admin | super | Clear a claim lockout on an old Hub |
| `admin_set_access_emoji` | POST | WhenRUFree admin | super | Remove a calendar's or Hub's emoji (`kind`, `id`) |
| `admin_accounts` | GET | WhenRUFree admin | super | Account totals and list (optional `q` username prefix) |
| `admin_delete_account` | POST | WhenRUFree admin | super | Delete an account (`account_id`) |
| `admin_set_plan` | POST | WhenRUFree admin | super | Set an account's Corporate end date (`account_id`, `pass_until`); blank removes Corporate |
| `admin_test_users` | GET | WhenRUFree admin | super | Test users created from the panel (migration 015) |
| `admin_create_test_user` | POST | WhenRUFree admin | super | Create test users (`username`, `display_name`, optional `count` 1-10) |
| `admin_delete_test_users` | POST | WhenRUFree admin | super | Delete every test user |
| `admin_impersonate` | POST | WhenRUFree admin | super | Open a test user in this browser (`account_id`) |
| `admin_impersonate_end` | POST | CSRF | - | Return to the WhenRUFree admin's account, or sign the test user out |
| `admin_reports` | GET | WhenRUFree admin | super | All reports (reporter, reason, details, calendar, audience); open first |
| `admin_report_decide` | POST | WhenRUFree admin | super | Close a report, or delete the reported account, with `report_id` and `decision` dismiss / delete |

"Account" in the Auth column also means CSRF on POSTs.

## Status Codes

| Code | Meaning |
|------|---------|
| 200 | Success |
| 400 | Validation error (`USERNAME_INVALID`, `USERNAME_RESERVED`, `NAME_INVALID`, `CONFIRM_MISMATCH`) |
| 401 | Not signed in (`ACCOUNT_REQUIRED`), wrong old PIN when claiming, or wrong access emoji (`ACCESS_WRONG`, with `attempts_left`) |
| 403 | Account setup unfinished (`ACCOUNT_SETUP`), not joined (`NOT_JOINED`), account admin sign-in off or not allowed (`ADMIN_ACCOUNT_OFF`, `NOT_ADMIN`), CSRF failure or insufficient role, calendar frozen, calendar finished (`CALENDAR_FINISHED`), plan limits (`PLAN_*`), export not on this plan (`EXPORT_PLAN`), bookings closed (`BOOKINGS_CLOSED`), access emoji needed (`ACCESS_REQUIRED`, `HUB_ACCESS_REQUIRED`), or blocked (`BLOCKED`) |
| 404 | Calendar/user/action not found, person not on this calendar, or passkey not linked to any account (`NO_PASSKEY`) |
| 409 | `ALREADY_JOINED`, `NAME_TAKEN`, `USERNAME_TAKEN`, `ALREADY_CLAIMED`, `LAST_METHOD`, `PASSKEY_EXISTS`, `PASSKEY_LIMIT`, `ALREADY_REPORTED`, `CALENDAR_DECIDED`, `FILTER_CONFIRM` |
| 410 | A report's person has already left the calendar (dismiss it instead of blocking or removing) |
| 429 | Rate limited, old name / Hub locked after wrong PINs (`ACCOUNT_LOCKED`), too many wrong emoji picks (`ACCESS_LOCKED`), or too many unknown codes |
| 500 | Server misconfiguration (e.g. missing `accounts.pepper`) |
| 503 | Rate limiter unavailable on a sensitive POST, accounts tables missing (migration 007 not run), reports tables or audience columns missing (migrations 011/016 not run), test users missing (migration 015 not run), `show_organiser_marks` missing (migration 010 not run), or the Hub add policy column missing (migration 017 not run) |

## Data Conventions

- Calendar token: `?c=TOKEN` on all calendar-scoped requests
- Hub token: `?g=TOKEN` on `group_meta`, `claim_hub`, `account_delete_hub`, Hub emoji calls, and Hub pages
- Dates: YYYY-MM-DD strings
- Availability status: integer (0=null/clear, 1..N=status option)
- Roles: "organiser" (the creator/manager; stored as the database role `admin`) or "member" (participant)
- Names: letters, numbers, spaces, `'` and `-`, up to 32 characters, unique per calendar; one name per account per calendar
- Usernames: 3-20 lowercase letters, numbers or `_`, unique, private
- Privacy: 0=open, 1=hidden, 2=blind; names are private on blind, and on hidden unless `hide_names` is 0 (default 1)
- Joining: anyone signed in with the link can join while the calendar is still running; the link is the only access control
- Reports: `audience` is `organiser` (member reporting a member) or `super` (anything involving the organiser); one open report per reporter and person, then a cooldown (default 30 days)
- Un-answered colour: `null_color` = one of five greys for slots nobody has answered (migration 012); availability calendars only
- Default option: `default_status` = 1..N option every slot starts on, or null for un-answered (migration 013); availability calendars only
- Organiser marks: `show_organiser_marks` 1 (default) or 0; the organiser can change it any time; only affects Open, non-booking calendars
- Frozen calendar: `chosen_date` + `chosen_slot` both non-null blocks `save` endpoint
- Booking calendar: `slot_capacity` 1-20 (people per slot), `max_per_user` 1-20 or null, `per_user_total` (limit per day or in total), `bookings_closed`; one status (1 = booked); no Blind privacy. Set only at creation (`create_calendar`)

# Changelog

All notable changes to When RU Free, in reverse chronological order.

---

## 2026-12-29 - Title icons stay together on mobile

- The privacy icon sits with the category icons in the calendar title. On a narrow screen they stay on one row if the title wraps

## 2026-12-29 - No joining a finished calendar

- Once a calendar has finished, people who have not joined can still view it, but they cannot join or claim an old name. Extending the end date opens joining again
- `join_calendar` and `claim_name` answer 403 `CALENDAR_FINISHED` on a finished calendar. The join banner and People **Join** link stay hidden

## 2026-12-29 - Free and Corporate

- Plans are Free limits plus a contact-only **Corporate** plan. Extra calendar and Monthly pass checkout are gone. Corporate is arranged by contacting the WhenRUFree admin, who sets that account's end date
- Unticking **Payments on** in Admin > Setup > Payments makes the app fully free
- Admin can edit Corporate contact email or page, card title, price line, button text, and Free and Corporate feature bullets
- `stripe_webhook` still checks the signature, then ignores every notice. Earlier purchases still show in Purchase history with a Stripe reference
- Public pages and Markdown from before this rewrite are archived in `MDfiles/archived/2026-12-29-before-corporate-pmd/`
- `.htaccess` blocks `MDfiles/` and `*.md` from the public site

## 2026-12-29 - Stripe references and pass date cap

- Each purchase in **Purchase history** shows a Stripe reference with a copy button: the `pi_` payment id (`purchases.payment_ref`, migration 021), or the `cs_` checkout id for older purchases. Resending an old webhook saves the `pi_` id
- Calendars covered by a Monthly pass can end no later than the pass end plus the grace days (`PLAN_PASS_DATES`). Existing calendars keep their dates

## 2026-12-29 - Purchase history and editable price text

- The Plans card on the profile page has a collapsible **Purchase history** listing each purchase with its date and amount (`account_purchases`)
- Admin > Setup Page > Payments can edit or hide the text after the Monthly pass price (`paid.pass_per`)

## 2026-12-29 - Back up now and Hub date limits

- **Back up now** in Admin > Setup Page > Backups saves a fresh server backup without running clean-up (`admin_backup_now`). `php cleanup.php --backup-only` does the same from the command line
- Calendars others add to a Monthly pass holder's Hub keep their creator's own date limit. They still take a place on that pass
- Plan cards no longer show the small notes under the price and bullets

## 2026-12-29 - Monthly pass

- The 360 Hub pass is renamed **Monthly pass** across the site, including the home page header, the Plans page, Admin and the help pages

## 2026-12-29 - Plan limits and calendar lifecycle

- Unused extra calendars expire 30 days after they are bought unless Admin changes it. Credits bought before this never expire
- With payments on, Free covers 1 Hub and a 360 Hub pass covers 10 Hubs and 50 calendars running at once. All three limits are in Admin > Setup
- Organisers can delete their own Hub from the profile page; its calendars stay
- Plan cards have new bullets for the limits and exports. Admin-edited bullets are kept
- A calendar becomes view only once its last date has passed. **Extend end date** opens it again, or **Make a new calendar like this** starts a fresh one
- Hiding a date with the date filter deletes everyone's answers for that day after a confirmation. Changes save straight away
- Organisers can export results as a CSV for one calendar, all their calendars or a Hub. With payments on this is for extra calendars and pass holders; Blind calendars export totals
- The cleanup job backs up the database and `config.php` to `/home/perthrel/whenrufree_backups`, with optional encrypted copies on Cloudflare R2, Google Drive, email and the owner's laptop. Admin > Setup > Backups controls it
- Fixed the unused-account step of `cleanup.php`. Terms, Privacy, Guide and FAQ are updated

---

## 2026-12-29 - Smaller home plan panel and editable bullets

- The home plan cards sit in a compact pale green **Plans** panel. Signed-out visitors can close it with the X
- Admin > Setup > Payments can edit or hide each plan card bullet. The default wording shows as placeholder text
- Fixed app messages say "1 calendar" when the free limit is 1

---

## 2026-12-29 - Full home plan grid

- The home page shows the same Free, Extra calendar and 360 Hub cards as the Plans page
- An X hides that grid; Upgrade in the header still opens Plans

---

## 2026-12-29 - Home plan cards and 360 Hub

- The home page shows a mini plan grid: Free, Extra calendar and 360 Hub
- The home header shows **Upgrade**, or **360 Hub** when that account has a current pass
- Club Hub pass is now called **360 Hub**

---

## 2026-12-29 - Free dates stay on Max range

- Ordinary calendars still end within **Max date range** in Admin > Setup > Dates, payments on or off. Live that is 90 days
- **Paid calendars: days ahead** stays the paid and pass limit

---

## 2026-12-29 - Plans on the home, profile and Hub pages

- While payments are on, Plans is on the home header, above the create form, on a Plans card at the top of the profile page, as a quiet link above Create, and under the title of a Hub the organiser runs. Buying stays on the Plans page
- Those links stay hidden while payments are off, and in the Android app
- Guide, FAQs and the user manual say where to find Plans

---

## 2026-12-29 - Payment settings in Admin

- **Admin > Setup > Payments** can turn payments on or off and change the free calendar count, paid days ahead, pass length, grace days, displayed prices, and Stripe Payment Links. The webhook secret stays in `config.php` and is never shown in Admin
- Until Payments is saved in Admin, the Stripe links and on/off flag still come from `config.php`. After that save, Admin wins
- Public pages show the current prices, pass length and grace days. Payments stay off

---

## 2026-12-29 - Terms, Privacy and help pages

- **Terms** now have a Paid extras section: free use within the Plans limits, extra calendars, the Club Hub pass, 14-day refunds for unused extras, tips, shutdown refunds, account deletion, and Australian Consumer Law. Free calendars may still be deleted at any time; extra-calendar and current-pass calendars are not, unless the Terms are broken
- **Privacy** now covers Stripe, the account number sent with a purchase, overseas handling, keeping an unlinked purchase record after account deletion, and the half-filled create form when someone opens Plans
- Guide and FAQ plan notes are in the pages and stay hidden while payments are off. The user manual has a Plans section that says the same, for when plans are on sale
- Payments stay off. Nothing is for sale yet

---

## 2026-12-29 - Stripe setup instructions

- Full Stripe Payment Link, webhook and `config.php` steps are in `stripe-setup.md`. Payments stay off until launch.

---

## 2026-12-28 - Paid plans, built but switched off

Nothing changes for anyone until `migrations/019_paid_plans.sql` has run and payments are switched on. Setup: `stripe-setup.md`.

### Added
- **Free limits:** 3 calendars running at once, each ending within Max range (90 days) from today. Existing calendars stay as they are
- **Extra calendar** (A$5 once) and **Club Hub pass** (A$29 for 12 months, no auto-renewal), plus a tip link, on the new `plans.html`. Payment is on Stripe's website through Payment Links; `stripe_webhook` adds the purchase to the account
- The create page explains a limit above the Create button and keeps the half-filled form while someone pays. The profile page shows free places, the pass and extra calendars. Calendar settings says when later dates use an extra calendar
- "Plans" links on the home page, Guide, FAQs and Hub page (organiser only). Nothing is offered in the Android app
- Admin > Accounts: set a pass end date and extra calendars by hand (`admin_set_plan`)

### Changed
- `cleanup.php` keeps every calendar and Hub covered by a pass until 30 days after it ends, and never deletes an account with a pass or an unused extra calendar
- `create_calendar` and `update_calendar_details` now save in one transaction

---

## 2026-12-28 - Copy a calendar, change its title, add dates

### Added
- **Copy a calendar:** a new button beside each calendar you organise on the profile page opens the create page with the same title, categories, slots, options, default option, weekend and date display settings, privacy and booking settings, in the same Hub when you may add to it. Dates start blank; people, answers, the message and the access emoji are not copied
- **Change title and last date:** Calendar settings now lets the organiser fix the title and move the last date later, up to the Max range setting. Answers are kept. A decided calendar must be reopened before dates are added (`update_calendar_details`; `calendar_meta` returns `max_end_date`)

### Changed
- The **Settings** (gear) button always shows for the organiser
- Profile page buttons wrap onto a second line on phones
- The Guide and FAQ say what can and can't be changed after creation

---

## 2026-12-28 - Calendars are kept until after their event

### Fixed
- **Clean-up:** `cleanup.php` went by the last save only, so a quiet calendar could be deleted before its event. A calendar now goes only when its last date and its last save are both older than the auto-delete setting. A Hub is kept while any calendar in it still has dates to come

### Changed
- The create page, Guide, FAQ, Terms, Privacy and Admin > Setup describe the new rule

---

## 2026-12-28 - Option limit, Choose on Blind calendars, help pages

### Fixed
- **Option limit:** Admin > Setup accepted more than 5 options per calendar, but calendars only work with 1-5, so one made with 6 showed Yes / Maybe / No instead. The limit is now capped at 5 in Setup, on the create page and on the server, and a higher saved setting is ignored. The date range setting is capped at 360 days, the most the server accepts
- **Choosing a final time on Blind calendars:** the organiser had no **View** button, so could not reach **Choose**. They now get View with the buttons and a privacy note; names stay hidden from everyone
- **Templates:** three templates loaded a slot name the create form refuses ("Setup (8am)", "11pm+", "7:30pm Session"), and Study Group Sessions loaded without a category
- "Appoinment" on the create page is now "Appointment"

### Changed
- **Help and legal pages match the app:** usernames are assigned, not chosen; the access emoji is remembered until it changes; people are removed from **Manage person**; the save-link panel comes before the calendar; Best Match needs two people; every way to add a calendar to a Hub; Hub auto-delete; what can still be changed after creation
- **Live limits:** the Guide, FAQ, Privacy and Terms pages show the current slot, option, day and auto-delete numbers from Admin > Setup
- **Terms** now cover Hubs, bookings, blocking and reports. **Privacy** now lists opened Hubs, Android app sign-in codes and the security log
- The server cron instructions moved out of the public Guide; they are in `deployment.md`

---

## 2026-12-28 - Poster, copy and share from the profile page

### Added
- **Poster, Copy link and Share on the profile page:** every calendar you organise now has the same three actions as the save panel shown when it was created, including the access emoji and the booking wording. The poster shows the date the calendar was really created

### Changed
- **Icon-only row buttons:** on the profile page the organiser's buttons (Poster, Copy, Share, Hub, Delete) are icons at every width, 44x44, with a tooltip and a screen-reader label. **Leave calendar** keeps its text
- **Hub toolbar:** the Copy link, Copy Hub code, Poster and Download buttons switch to icons at 800px instead of 640px
- The line above the calendars on a Hub page now reads "Manage your calendars on your account page."
- The calendar save kit moved from `index.js` to the new `save-kit.js`, shared by the create page and the profile page

### Fixed
- The calendar poster could say "Allow pop-ups to open poster" even though it had opened

### API
- `account_memberships` adds `created_at`, `booking`, `access_emoji` and `access_hub`, only on calendars the account organises. No migration needed

---

## 2026-12-27 - Security headers

### Security
- **Headers on every response:** `.htaccess` now sends a Content-Security-Policy (`script-src 'self'`), HSTS, `X-Frame-Options: DENY`, `X-Content-Type-Options`, `Referrer-Policy: no-referrer` and a Permissions-Policy on every page, and redirects HTTP to HTTPS. `api.php` sends the same policy with its replies
- **No inline scripts:** page code moved into `page-ui.js` (FAQ toggles, Back links, retention days), `ideas.js`, `go/go.js`, `app-link.js` and `poster.js` (the poster's Copy and Print buttons). `share.php` shows a plain link instead of a script redirect
- Pages and API replies are `no-store`, so shared computers do not keep calendar data

---

## 2026-12-05 - Old PIN migration withdrawn

### Removed
- The draft `migrations/008_drop_pins.sql` was deleted from the repo. Old PIN names and Hubs can still be claimed, and the unused session and passkey tables stay

---

## 2026-12-05 - Rename a Hub from its settings

### Added
- **Rename a Hub:** the Hub settings window now starts with a **Hub name** field. The Hub organiser can change it whenever they like; the new name shows immediately in the page heading, the browser tab and every share, email, poster and download the Hub offers. Names follow the same rules as everywhere else: one line, 80 characters at most, angle brackets stripped, and an empty name is refused

### Changed
- **Hub settings always open for the organiser:** the **Settings** button now appears even on a server where the optional emoji or add-policy settings have not been installed, because renaming does not depend on either

### API
- New `set_group_title` (Hub organiser) renames the Hub (`title` 1-80 characters), touches Hub activity and logs `HUB_RENAMED`; it joins the sensitive POST list, so it fails closed without the rate limiter. No migration needed

---

## 2026-11-24 - App sign-in hand-off

### Added
- **Sign in to the Android app from the browser:** Google does not allow its sign-in inside an app's web view, so the app opens `app-link.html` in a normal browser tab. Once signed in there, the page hands the app a one-time code that works once, for 5 minutes

### API
- New `account_app_link_mint` (signed-in account) and `account_app_link_exchange` (the app, signed out); new table `account_app_links` (`migrations/018_app_link.sql`, also created on first use)

---

## 2026-10-17 - Reports for everyone, test users, Hub add policy

### Added
- **Reporting for every member:** the People list now has a flag on each person you can see. A report about another member goes to that calendar's organiser, who sees who reported and can **Dismiss** (silent), **Block**, **Remove** or **Send to WhenRUFree admin**. A report about the organiser goes straight to the WhenRUFree admin, because an organiser cannot decide a complaint about themselves. Waiting reports show as a count on a new **Reports** button in the calendar toolbar
- **Profile page actions:** organisers get **Delete calendar** on each calendar they organise, and members get **Leave calendar**, which removes their name and every choice they made. Both confirm first; the calendar stays for everyone else when you leave
- **Test users in the admin panel:** the Accounts tab can create up to 10 test accounts at a time (no sign-in method of their own), open one in this browser with **Open as**, and return with **Return to my account**. The same marker shows a banner on every tab
- **Template examples from the Setup tab:** an **Example** button can be attached to each template card on `ideas.html`, with its own link, label, icon and access emoji, instead of editing the page by hand
- **Hubs are closed to strangers by default:** a new **Let other people add their own calendars** switch on the Hub create form and in **Hub settings** decides whether anyone with the Hub link may add their own calendar or create one inside the Hub. It starts off, so only the Hub organiser adds calendars. When it is off, other people see the Hub list without the add and create buttons, and the calendar page's Hub bar refuses the add with 403 `HUB_ADDS_CLOSED`
- **Add or move a calendar to a Hub from the profile page:** organisers get a **Hub** button on each calendar they organise, opening a **Move to a Hub** window. Every Hub is a row with an add icon (add or move there) or, on the Hub the calendar is already in, a red delete icon that takes it out. Hubs that only take calendars from their organiser are shown with a lock and are not selectable
- **Add one of your calendars from a Hub page:** a new **Add one of my calendars** button next to **Create new calendar in this Hub** lists the calendars you organise that are not in a Hub yet. The Hub organiser can also remove any calendar from the Hub page; anyone else sees **Remove** only on calendars they organise

### Changed
- **One word for one role:** calendar and Hub creators and managers are called **organiser** everywhere in the interface, the help pages and API messages; **WhenRUFree admin** now means only the site administrator (the admin panel). Buttons, tooltips and copy that said "admin" for an organiser were reworded, and the help pages say who is who
- **Reports survive the right things:** member-to-member reports are deleted with their calendar, but reports about an organiser are kept after the calendar is gone, so deleting a calendar can never erase a complaint about the person who deleted it
- The organiser's **Manage person** menu still reports to the WhenRUFree admin, as before; the WhenRUFree admin's Reports tab now shows the reporter's name, the calendar title snapshot and which reports were escalated
- Profile page copy: **Your default name on calendars**, "Only you can see it; it is never shown on calendars", and an **empty Hubs** line that links to creating one
- Templates page heading for the sports card is now **Weekday Sports Tryouts**
- **Delete calendar and Hub buttons collapse on mobile:** on the profile page both become icon-only (44x44 tap targets) below 600px, keeping their labels on wider screens
- **Hub picker wording and hints:** the window says "Pick the Hub this calendar should appear in (only one Hub allowed).", the calendar icon is shown before the calendar name, and Hub rows are spaced apart. The old **Remove from "Hub"** button is gone: each row's action icon does the work

### API
- New `report_user` (any joined member), `calendar_reports` and `decide_calendar_report` (organiser); `calendar_meta` adds `open_reports`
- New `account_leave_calendar` and `account_delete_calendar`; new `admin_test_users`, `admin_create_test_user`, `admin_delete_test_users`, `admin_impersonate` and `admin_impersonate_end`
- New `set_group_add_policy` (Hub organiser) toggles `allow_member_calendars`; `group_meta` adds `allow_member_calendars`, `add_policy_available` and per-calendar `can_remove`, and `account_memberships` adds `allow_member_calendars` per Hub; `create_group` and `create_calendar` (with `group_token`) follow the policy; `get_site_config` adds `features.hub_add_policy`; `set_group_add_policy` joins the sensitive POST list
- `migrations/015_admin_test_users.sql` adds `accounts.created_by_admin`; `migrations/016_report_audience.sql` adds `reports.audience`, `target_role`, `reporter_user_id`, `reporter_name`, `calendar_title` and `outcome`; `migrations/017_hub_add_policy.sql` adds `groups.allow_member_calendars` (default 0 = organiser only)

---

## 2026-10-12 - Option controls on the create page, Hidden names opt-out

### Changed
- **Default option and un-answered colour now sit in the options list:** every status option row ends in a checkbox. Tick one to make it the **default option**, so each person's slots start on it and no slot is ever un-answered; leave them all unticked and slots start in the **No option** colour. Ticking a box hides the **No option** row, because nothing is left un-answered. The old **Default option / No default option** switch, the standalone un-answered colour field and the "default option" hint line are gone
- **The "No option" row:** a static row at the bottom of the options list, laid out like an option row but with no move or delete. Its colour picker offers the same five greys (black to white) and paints the row's fixed "No option" label. Not offered on booking calendars - their slots are free until somebody books them
- **Hidden names are a positive opt-out:** on Hidden calendars names are private by default and the checkbox now reads **Show everyone who has joined (but not their choices)**. Switching back to Hidden re-ticks it to the private default. Template URLs accept `names=visible` as well as `names=hidden`
- **Removed the un-answered colour and default option from Calendar settings:** both are fixed at creation, so the modal no longer offers them and the `set_null_color` / `set_slot_default` endpoints (and their rate-limit entries) are deleted
- **Hint wording:** privacy hints, the date filter hint ("Show all dates in the range.") and the Hub access emoji off-state ("Optional emoji for Hub access")

### API
- `create_calendar` accepts `null_color` (`#rrggbb`, one of five greys) and `default_status` (1..N option), both for availability calendars only; `calendar_meta` returns `null_color`, `null_color_available`, `default_status` and `default_status_available`
- `hide_names` is now the Hidden default: the create page sends `hide_names: 1` unless the organiser ticks **Show everyone who has joined (but not their choices)**

---

## 2026-10-10 - Invite only removed

### Removed
- **Invite only is gone.** The link is the only access control again: anyone signed in with it can open and join a calendar or Hub. Nothing else changed about who can see what
  - Deleted endpoints: `request_access`, `cancel_access_request`, `access_requests` and `decide_access_request`. Deleted columns: `calendars.invite_only` and `groups.invite_only`. Deleted table: `access_requests`. Deleted error codes: 403 `INVITE_ONLY` and 403 `REQUEST_DECLINED`, plus the 10/hour `rqa` request rate limit. Deleted log events: `ACCESS_REQUESTED` and `ACCESS_REQUEST_DECIDED`
  - Deleted UI: the **Who can join** toggle on the calendar create page and the Hub create page, the **Request access** / **Waiting for approval** panels, the organiser request lists and count badges (People, Hub page, admin), and the admin "Invite only" badges
  - **Kept:** `calendars.hide_names` and `users.blocked`, which were never about invites. **Hide names too** and **Block** (with the blocked panel, the Manage person menu and the "Blocked" profile tag) work exactly as before. The Hub-wide block, which only existed for Invite only Hubs, is gone
  - `get_site_config` replaces `features.invite_only` with `features.hide_names`; `calendar_meta` drops `invite_only`, `invite_via_hub` and `pending_requests`; `group_meta` drops `invite_only` and `pending_requests`; `account_memberships` drops `pending_requests` and `requests`; `create_calendar` / `create_group` no longer accept `invite_only`
  - `migrations/014_drop_invite_only.sql` drops the `invite_only` columns and the `access_requests` table. cleanup.php no longer has a request-pruning step, so the reports step is now step 11
  - `includes/members.php` keeps only `membersGate()` (calendar block), `membersCalendarBlocked()` and `membersNamesHidden()`

---

## 2026-10-10

### Added
- **Manage person menu:** the People list's separate block and delete buttons are replaced by one `more_vert` control per person, which opens a **Manage person** window: a two-way **Block / Unblock** toggle that opens on the person's current status, a **Delete this person** checkbox, and a **Report** dropdown with optional details. **Confirm choices** opens a review step listing exactly what will happen, with **Back** to change it and **Apply** to go ahead. The Apply button turns red when a delete is included
- **Reporting to the WhenRUFree admin:** organisers can report a person (with a reason and up to 200 characters of detail) on its own or alongside a block or delete. Reports appear in the admin **Reports** tab (`admin_reports`, `admin_report_decide`), where the WhenRUFree admin dismisses a report or deletes the account. Needs `migrations/011_report_users.sql`; until it runs the Report dropdown is hidden
- **Private usernames:** accounts get a fixed, auto-assigned username (`user######`) at sign-up, visible only to the WhenRUFree admin (and organisers, for reporting). Usernames are no longer editable; the profile name is what appears on calendars

### Changed
- **API:** `set_user_blocked`, `report_user` and `delete_user` are replaced by one `manage_calendar_user` action, which applies the choices in a fixed order - the report first (while the name and account still exist), then the block, then the delete - so a report sent alongside a delete is never lost. Sensitive POST list now carries `manage_calendar_user` and `admin_report_decide`
- **Blocking is called blocking:** the profile tag, blocked panel and People list row now read "Blocked" instead of "Access paused", and the 403 body reads "The organiser has blocked you from this calendar" / "...from this Hub"
- **Reports tab wording:** the admin intro now says reports come from the Manage person menu, not from blocking alone

---

## 2026-10-09

### Added
- **See someone's calendar (read only):** in the **People** list, tap the eye button beside a name to show their answers in the grid; tap it again (`visibility_off`) to hide them. A bar above the calendar reads "Viewing NAME"; its close button or Escape also goes back to yours. Taps on slots only show a message, your own unsaved changes are kept, and the organiser's coloured edge still shows unless you are viewing the organiser. Follows the Best Match names rule: joined people on Open calendars, the organiser on Hidden calendars, nobody on Blind calendars. Not on booking calendars or for blocked people. No server change: the page only draws answers the server already sends
- **Organiser's coloured edge is optional:** on Open calendars the organiser can untick **Show my answers on everyone's calendar** in Calendar settings (gear) so people aren't steered towards their choices. On by default. API: new `set_organiser_marks`; `calendar_meta` adds `organiser_marks` and `organiser_marks_available`. New `migrations/010_organiser_marks.sql` adds `calendars.show_organiser_marks`; until it runs the edge always shows and the setting is hidden. The gear now shows for organisers of Open calendars even without the access emoji
- **Home page while signed out:** the create page is visible instead of hidden behind the sign-in panel. The header shows a **Sign in** button, and tapping anything in the form opens the sign-in panel, which can now be closed (X, Escape or tapping outside). Hub links (`?g=`) and unfinished account set-up still go straight to the sign-in panel. Creating still needs an account on the server

### Changed
- **Rename moved into People:** the separate **Your name** (`person_edit`) toolbar button is gone. Your own line in the People list (listed first) now has a `person_edit` button, the only way to open the rename window. Tapping your line shows your own Slots again. The People button's tooltip reads "People and your name" once you have joined
- **Calendar header:** removed the name label after the title (`#currentUserDisplay`), which repeated the account badge. When you organise the calendar, the account badge turns dark (like the organiser's avatar in People) with an `admin_panel_settings` icon; its label adds "organiser of this calendar"
- **Account badge on narrow screens:** beside the home page title, the **Sign in** / profile badge shrinks to just its icon instead of wrapping under the title, and returns to full size when there is room
- **Templates page:** cards can set **Privacy** and **Who can join**. Template links accept `privacy=open|hidden|blind` and `join=invite` (plus the existing `names=hidden`); booking templates fall back from Blind to Hidden. Showcase uses Hidden with Hide names too and Invite only; interview and parent-teacher bookings use Hidden with Hide names too; Yes/No Decision uses Blind; Babysitting Roster and Party RSVP use Invite only. New tips cover the organiser's coloured edge, Invite only Hubs and seeing one person's calendar. Demo links point to the emoji-guarded example calendar
- **Privacy page:** fixed a missing section wrapper that made the page too wide
- **Home page wording:** new intro ("...or create a bookings calendar... plan events and take bookings. Sign in with Google, Facebook or a passkey."). Sign-in panel: "You need a free account to open, join or create calendars and Hubs." Organiser name hint: "Leave blank to use your profile name. You manage the calendar from this account." Private names hint: "People only see their own name, organiser name (yours), and how many have joined."
- **Save-your-link warnings:** removed the home page "cannot be recovered if lost" warning. The Hub save panel and Hub text file now say the link is the invite and that the Hub is also listed on your profile page
- **Inactivity default is 40 days everywhere:** admin Setup and the `admin_save_config` fallback used 30 while `cleanup.php` used 40. Saved site settings are unchanged
- Organiser's coloured edge: documented as Open calendars only (on Hidden calendars members never receive the organiser's answers, so it only ever showed there for the organiser)

---

## 2026-10-08

### Added
- **Invite only:** a new **Who can join** setting on the create page and Hub create page: **Direct link** (default, as before) or **Invite only**. Set only when creating; it can't be changed later
  - People with the link see a **Request access** panel (after the access emoji, if there is one). The organiser approves or declines in the **People** list (count badge on the People button; **Approve all**; a collapsed Declined list) or, for Hubs, on the Hub page (Requests, Approved and Declined lists). Approved people then join with their own name as usual and skip the emoji
  - Invite only Hubs: one approval opens every calendar in the Hub, calendars created inside it are always Invite only (the create page shows a note instead of the toggle), and requests go to the Hub organiser
  - Declined people can't ask again, but can still be approved later. Pending requests expire after 30 days. No notifications: counts show on the People button, Hub page, profile page ("N requests waiting") and admin panel
  - Profile page: a **Waiting for approval** list of your own pending and declined requests
  - Link previews (`share.php`) are unchanged
- **Block:** organisers can pause anyone on a calendar from the People list (`block` icon; **undo** restores). They see "The organiser has paused your access"; their answers are left out of the calendar, Best Match and totals, but bookings still hold their places. Nothing is deleted. On Invite only Hubs the organiser can also block an approved person Hub-wide. Admin shows " - Blocked" on their name
- **Hide names too:** Hidden calendars can also keep names private (checkbox under Privacy Mode; template `names=hidden`). Blind calendars now always keep names private. Members then see only themselves, the organisers and "Names are private on this calendar. N people have joined." The organiser still sees everyone
- API: new `request_access`, `cancel_access_request`, `access_requests`, `decide_access_request`, `set_user_blocked`; 403 `INVITE_ONLY`, `BLOCKED`, `REQUEST_DECLINED`. `create_calendar` takes `invite_only` / `hide_names`, `create_group` takes `invite_only`; `calendar_meta` adds `invite_only`, `invite_via_hub`, `hide_names`, `names_private`, `pending_requests`; `group_meta` adds `invite_only`, `pending_requests`; `users` adds `blocked` (organiser), `total`, `names_hidden`; `account_memberships` adds `blocked`, `pending_requests` and `requests`; `get_site_config` adds `features.invite_only`. Security log: `ACCESS_REQUESTED`, `ACCESS_REQUEST_DECIDED`, `USER_BLOCKED`
- New files: `includes/members.php`, `migrations/009_invite_only.sql` (adds `calendars.invite_only`, `calendars.hide_names`, `groups.invite_only`, `users.blocked` and the `access_requests` table). cleanup.php step 11 deletes expired and orphaned requests
- FAQ, guide and privacy policy cover Invite only, blocking and private names
- **Admin sign-in with your account:** accounts listed in `config.php` `admin.account_ids` open the admin panel without the password. `admin.html` tries it silently on load (not again in a tab after **Logout**) and has a **Use my When RU Free account** button. The password login stays as a fallback. API: new `admin_login_account` (403 `ADMIN_ACCOUNT_OFF` / `NOT_ADMIN`, 401 `ACCOUNT_REQUIRED`); security log `ADMIN_ACCOUNT_DENIED`, and `ADMIN_LOGIN_SUCCESS` records `method`

### Changed
- **Reserved usernames** (`admin`, `whenrufree`, `wruf` and others) now get their own message, "That username is reserved" (400 `USERNAME_RESERVED`), instead of the general format error. Admin accounts may use them
- **Profile page:** **Add sign-in with Google / Facebook** is hidden once that provider is linked and comes back if it's removed. **Add a passkey on this device** always shows, since each device can have its own (the browser refuses a second one on the same device)
- **Deployment guide:** sample `admin` config uses `password` (as the code does, not `user` / `pass`) and documents `account_ids`; the Facebook steps now cover the Login settings, skipping Meta's JavaScript SDK quick-start, and the Basic settings Meta checks before going Live

---

## 2026-09-27

### Added
- **Accounts (no PINs):** everyone now signs in to open, join or create calendars and Hubs, with **Google** (scope `openid` only), **Facebook** (`public_profile`, only the user ID is read) or a **passkey** (fingerprint, face or screen lock, usernameless). No email, real name or photo is requested or stored; provider IDs are kept only as HMAC-SHA-256 hashes keyed by a server secret
  - Each account has a private unique **username** and a **profile name** used on calendars by default, with a per-calendar override (**Use my profile name** switches back). Changing the profile name updates every calendar that follows it
  - New **profile page** (`account.html`): edit your name and username, see all your calendars and Hubs, add or remove sign-in methods (never the last one), sign out, delete your account (type your username; removes the calendars and Hubs you organise, your names elsewhere and all sign-in data)
  - Sessions: HttpOnly `wruf_account` cookie, 30 days, renewed on use, stored as SHA-256. Google / Facebook round trips use a signed 10-minute `wruf_oauth` cookie with state, OIDC nonce and PKCE
  - The unique link is the invite; the access emoji is an invite confirmation asked once per account (remembered on all devices) and never for organisers or people who already joined
  - **Claiming:** names and Hubs from before accounts can be claimed once with their old PIN (People list > "Tap to claim it"; Hub > **Claim this Hub**). The PIN is then deleted. The escalating lockout now only guards claims
  - Admin: new **Accounts** tab (provider status, totals, unclaimed names and Hubs, username search, delete account); unclaimed names show dashed with "not claimed"
  - cleanup.php step 10: expired account sessions, abandoned passkey sign-ups, emoji picks for deleted calendars/Hubs, and accounts unused for `accounts.inactive_days` (default 730) with no calendars or Hubs
  - Privacy policy, terms, FAQ, guide and templates rewritten for accounts (Meta data-deletion instructions at `privacy.html#delete-account`)
  - API: new `account_me`, `account_update`, `account_logout`, `account_methods`, `account_remove_method`, `account_memberships`, `account_delete_preview`, `account_delete`, `account_passkey_signup|add|login_begin|finish`, `oauth_start`, `oauth_google`, `oauth_facebook`, `join_calendar`, `claim_name`, `claim_hub`, `admin_accounts`, `admin_delete_account`. `rename_user` takes `use_profile`; `create_calendar` / `create_group` names are optional; `calendar_meta` returns `account: {profile_name, me, claimable}`; `group_meta` returns `organiser_name`, `is_organiser`, `claimable`; `users` returns `mine` / `claimable`. Every calendar and Hub action needs a signed-in account (401 `ACCOUNT_REQUIRED`, 403 `ACCOUNT_SETUP`, 403 `NOT_JOINED`)
  - New files: `includes/accounts.php`, `includes/oauth.php`, `account.html`, `account.js`, `account-core.js`, `account.css`, `admin-accounts.js`, `migrations/007_accounts.sql`, `migrations/008_drop_pins.sql` (draft, run about 90 days later)
  - Config: new required `accounts` block in `config.php` (`pepper`, `base_url`, Google and Facebook keys, `inactive_days`); PHP needs the cURL extension
- **Hub Poster button:** a logged-in Hub organiser now gets a **Poster** button in the Hub link bar (same poster as the post-create save panel, including the access emoji). To make room, Share and Email are icon-only buttons (with tooltips and screen-reader labels)

### Removed
- **PINs and per-calendar logins:** `add_user`, `auth_user`, `auth_group` and the six `passkey_*` actions; the `X-Auth-Token` / `X-Group-Auth-Token` headers; organiser, participant and Hub PIN fields; the logout buttons, per-calendar passkey windows and cached logins in the browser. `passkey.js` keeps only what account sign-in needs. The old session and passkey tables are no longer used (migration 008 drops them)

### Changed
- **Google and Facebook buttons** now show the real brand logos (inline SVG, no external requests). The Google button is Google's official HTML button (`gsi-material-button` markup and CSS from the [Sign in with Google branding guidelines](https://developers.google.com/identity/branding-guidelines) configurator, which Google app verification requires), raised from 40px to 44px for touch. The Facebook and passkey buttons use the same size, shape, font and layout (icon 12px from the left, label centred), as Google asks for equal prominence. Buttons now use the page font instead of the browser default. The profile page buttons read **Add sign-in with Google / Facebook**, because Google's rules don't allow "Google" on its own as the action
- **Split the three largest files** so each part is easier to find, review and edit. Pure moves: no behaviour changes, no build step, no modules.
  - `api.php` keeps every endpoint (~2,200 lines, was ~3,000). Its helpers moved to `includes/http.php` (responses, request parsing, config, client IP, secure session, CSRF), `includes/data.php` (normalise / validate, `MESSAGE_MAX_LEN`, availability summary), `includes/security.php` (DB connection, security log, rate limiting, admin login lockout and `requireAdminSession()`, PIN hashing and lockout wrappers), `includes/sessions.php` (user and Hub sessions, passkey subject) and `includes/hubs.php` (Hub limits, lookup, activity, lockout wrappers)
  - `calendar.js` became six classic scripts sharing global scope, loaded in order by `calendar.html`: `calendar-core.js`, `calendar-users.js`, `calendar-grid.js`, `calendar-rank.js`, `calendar-booking.js`, `calendar-main.js`
  - `admin.js` lost its IIFE wrapper and became `admin-core.js`, `admin-calendars.js`, `admin-hubs.js`, `admin-setup.js`, loaded in order by `admin.html`. `checkExistingSession()` now runs on `DOMContentLoaded`, after all four have loaded
  - Deploying: upload the new files and delete `calendar.js` and `admin.js` from the server
  - `js_functions.md` now lists each calendar function as `file:line`

## 2026-09-26

### Added
- **Booking mode:** a calendar can limit how many people take each slot, first come, first served (like a booking form).
  - Create page, Slots section: **People per slot** - No limit (default, normal availability poll) / 1 / 2 / More (stepper 3-20). With a limit, **Bookings per person** appears below it - how many slots each person can book per day: No limit / 1 (default) / 2 / More
  - With a limit, the Options section is hidden and a **Booking label** (default "Booked") with a colour appears under Bookings per person. No weights or Score Method. Blind privacy is hidden (Open: everyone sees who booked; Hidden: only the organiser sees names)
  - Calendar page: tapping a cell toggles Booked / not booked and saves like a normal calendar (auto-save after 4.5 s, or Submit; unsaved taps are kept on the device). The Bookings card's Book / Cancel buttons save straight away. Cells show Free (white) / your booking (booking colour, check and the booking label) / partly booked by others (orange) / Full (red). Names are never shown in cells (no room); they are on the Bookings card rows when privacy allows. A full slot says "This slot is taken"; at the per-person limit: "You can book 1 slot per day - cancel it to pick another."
  - **Bookings** card replaces Best Match, with rows styled like Best Match cards (tap to View / Hide actions and names): "N of M booked", a Booked / Free toggle (organiser defaults to Booked, others to Free), date order, Cancel on your own bookings, Add to Google Calendar, Book on free slots, and a per-person Remove for the organiser. The 2 / 10 / All limit stays (default 2)
  - Organiser **Close bookings** (replaces Choose / Reopen): a "Bookings closed" banner with Reopen; participants can no longer book or cancel, the organiser can still remove bookings
  - The grid refreshes on tab focus and every 30 seconds. "Reset my availability" becomes "Cancel my bookings"
  - Server: each booking save locks the calendar row (`SELECT ... FOR UPDATE`), checks the day is in range and the slot exists, runs cancellations before bookings, enforces capacity and the per-person limit (organiser exempt from the per-person limit) and returns `rejected` slots ("Just taken by someone else")
  - "Book a slot" wording in the share text, email, poster and .txt file; "Booking" tag in the Hub list and admin panel
  - Template links: `cap=` (people per slot) and `per=` (bookings per person per day, 0 = no limit)
  - Templates page (`ideas.html`): new **Interview / Appointment Slots** and **Class / Workshop Sign-up** booking templates; **Gym / Facility Booking**, **Holiday House Bookings**, **Shared Car Booking** and **Meeting Room Booking** are now real booking forms (1 per slot, single "Booked" option). Cards with "People per slot" / "Bookings per person" rows get `cap` / `per` in their Use This Template link
  - New columns `calendars.slot_capacity`, `max_per_user`, `bookings_closed`. Migration: `migrations/004_booking.sql` (option hidden until it runs)
  - API: `slot_capacity` / `max_per_user` on `create_calendar`; booking fields on `calendar_meta`; `slot_capacity` on `group_meta` calendars and `admin_calendars`; `rejected` on `save`; new `set_bookings_closed`; `features.booking` on `get_site_config`. New file `includes/booking.php`
  - Security events: `BOOKINGS_CLOSED`, `BOOKINGS_REOPENED`
- **Booking colours and names:** under the Booking label, organisers can now pick the colour and rename **Partly booked** (default orange) and **Full** (default red), just like the Booked label and normal options (same label rules, no duplicates). Partly booked is hidden when People per slot is 1. Cell text switches between black and white for contrast. The Full name shows in the legend and on full cells (including one-person slots booked by someone else); Partly booked names the legend colour
  - New columns `calendars.partial_color`, `full_color`, `partial_label`, `full_label` (NULL = defaults). Migration: `migrations/006_booking_styles.sql` (settings hidden until it runs; existing calendars keep the defaults)
  - API: `partial_color` / `full_color` / `partial_label` / `full_label` on `create_calendar` and `calendar_meta`; `features.booking_styles` on `get_site_config`
- **Bookings card: Mine / Free.** Participants now toggle **Mine** (only their own bookings, with a count such as "Mine (2)" or "Mine (1 of 1)" for In total limits) and **Free**. The organiser keeps **Booked / Free**. The card always opens on Mine / Booked with the 2-row limit. The separate "You've booked N of M" line is replaced by the count on the Mine button
- **Templates page (`ideas.html`):** seven more booking examples, each showing a different setup - Parent-Teacher Interviews (1 in total over 2 evenings), Volunteer Shift Roster (3 per shift, 4 in total), Tennis Court Hire (1 per day), Open Day Tours (15 per tour, 1 in total), Hot Desk Booking (desks as slots, 1 per day), Pet or Plant Care Roster (No limit) and School Run Seats (3 seats, 2 per day). A new "Which limit?" tip explains when to use In total, Per day or No limit
- **Bookings card:** Share now only appears (with Add and Download) on your own bookings; other people's booked rows and Free rows no longer have it.
- **Booking count in cells:** when People per slot is 2 or more, every booking cell starts with an "N/M" count of people booked so far (e.g. "0/8 Free", "1/2 booked", "2/2 Full", tick + "1/2 Booked" for yours), in every privacy mode. Cells never show names. The legend's partly-taken colour now reads "Partly booked".
- **Bookings per person: Per day / In total.** With a per-person limit set, a new toggle under Bookings per person chooses whether it counts each day (default, e.g. court hire) or the whole calendar (e.g. one interview per candidate).
  - "In total" calendars show "Mine (N of M)" on the Bookings card toggle, and the limit toast says "in total"
  - Template links: `total=1`. The Interview and Workshop templates now use 1 in total; Gym stays 2 per day
  - New column `calendars.per_user_total`. Migration: `migrations/005_booking_total.sql` (toggle hidden until it runs; existing calendars stay per day)
  - API: `per_user_total` on `create_calendar` and `calendar_meta`; `features.booking_total` on `get_site_config`
- **Access emoji:** an optional second barrier on top of the secret link. The organiser picks 1 of 35 emoji (5 columns x 7 rows); anyone opening the calendar or Hub must pick the same emoji first.
  - Create page: **Access emoji** switch above Privacy Mode opens a fullscreen picker. Hub create form: the same switch below the PIN
  - A calendar in a Hub uses the Hub's emoji unless it has its own; a right pick on the Hub opens all its calendars
  - Organiser **Settings** (gear) window on the calendar and the Hub to turn the emoji on, change it or turn it off. Changing or removing it signs out every browser that had access
  - The emoji is included in the copied link text, share, email, poster and .txt file on both save panels and in the organiser Share / toolbar buttons
  - Throttling: 3 wrong picks lock that IP out of that calendar/Hub for 5 minutes, then 15 minutes, 2 hours, 2 days; max 20 wrong picks and 30 unknown calendar/Hub codes per IP per hour
  - The right pick gives the browser a 30-day grant (stored as a SHA-256 hash, sent in `X-Access-Grant`); the emoji itself never reaches visitors, and link previews for guarded calendars show no title
  - Admin panel shows an emoji badge and a **Remove emoji** button (key_off) for calendars and Hubs
  - New columns `calendars.access_emoji`, `groups.access_emoji`; new tables `access_grants`, `access_attempts`. Migration: `migrations/003_access_emoji.sql` (feature hidden until it runs)
  - API: `access_check`, `access_settings`, `set_access_emoji`, `set_group_access_emoji`, `admin_set_access_emoji`; `access_emoji` on `create_calendar` / `create_group`; `access` on `calendar_meta` / `group_meta`; `features.access_emoji` on `get_site_config`
  - New files: `includes/access.php`, `emoji.js`, `emoji.css`; optional config `access_emoji`; `cleanup.php` step 9
  - Security events: `ACCESS_FAILED`, `ACCESS_LOCKED`, `ACCESS_GRANTED`, `ACCESS_EMOJI_CHANGED`, `ADMIN_ACCESS_EMOJI_CLEARED`, `NOT_FOUND_THROTTLED`
- **Fingerprint / face unlock (passkeys):** Calendar users, calendar organisers and Hub organisers can unlock with their device's fingerprint, face or screen lock. The 4-digit PIN stays as the backup.
  - After a successful PIN login (or adding your name), the app offers "Turn on" once per device; "Not now" is remembered on that device
  - PIN modal shows a "Use Passkey" button (fingerprint / face / pattern icons, full description in `aria-label`) on enrolled devices; the device prompt opens only when that button is pressed (never automatically)
  - One **Passkeys** window (calendar: fingerprint icon next to your name; Hub: organiser **Passkey** button; also opens once after a PIN login). On a device without a passkey it shows "Set up a passkey?" (fingerprint / face / pattern icons, Touch ID / Face ID / Windows Hello / phone PIN or pattern, **Not now** / **Set up passkey**) plus any passkeys on other devices with **Remove**. Once this device has one it lists every device with its name and added / last used dates, each removable (e.g. a lost phone)
  - User-facing wording uses "Passkey" throughout (buttons, window titles, messages), with "fingerprint, face or screen lock" as the explanation
  - New tables: `user_passkeys`, `group_passkeys` (FK cascade, `device_label`). Migration: `migrations/001_passkeys.sql`
  - API: `passkey_register_begin`, `passkey_register_finish`, `passkey_login_begin`, `passkey_login_finish`, `passkey_list`, `passkey_remove`; `calendar_meta` and `group_meta` report `passkeys`
  - New files: `includes/webauthn.php` (dependency-free WebAuthn verifier, ES256 + RS256), `includes/.htaccess`, `passkey.js`
  - Optional config: `webauthn.rp_id`, `webauthn.origin`
  - Security events: `PASSKEY_ADDED`, `PASSKEY_LOGIN`, `PASSKEY_REMOVED`, `PASSKEY_COUNTER_REPLAY`
- **Escalating PIN lockout** (calendar users, organisers and Hub organisers): 5 wrong PINs in a row lock for 5 minutes, then 15 minutes, then 2 hours, then 2 days (repeats). Replaces the flat 15-minute lock.
  - The 5th wrong PIN now says straight away how long the lock lasts ("Too many wrong PINs. This name is locked for 15 minutes."); while locked: "Try again in 2 hours."
  - Escalation resets on a correct PIN, a passkey login, an Unlock by the WhenRUFree admin, or after 30 days without a lockout (`cleanup.php` step 8)
  - Admin panel: amber **Unlock** pill on locked users; lock_open button on locked Hubs. API: `admin_unlock_user`, `admin_unlock_group`; `admin_list_users` and `admin_groups` report `locked_seconds`
  - New columns `lockout_level`, `last_locked_at` on `users` and `groups`. Migration: `migrations/002_escalating_lockout.sql` (flat 15-minute lock until it runs)
  - New file `includes/lockout.php`; optional config `pin_lockout` (`max_attempts`, `schedule_minutes`, `reset_after_days`)
  - Security events: `GROUP_LOCKED`, `ADMIN_UNLOCK_USER`, `ADMIN_UNLOCK_GROUP`; `ACCOUNT_LOCKED` now includes `minutes`
  - WhenRUFree admin password login keeps its separate per-IP lockout

### Fixed
- Calendar grid lost its colours (and the Decided highlight) after unlocking with a PIN / passkey or switching name: the values were painted and then the grid was rebuilt with blank cells. `renderDateRangeSkeleton()` now repaints its own cells (`refreshCalendarValues()` + `applyFrozenState()`).
- Hub "add calendar" rate limits (5 per IP per Hub per hour, 15 per IP per hour) were never enforced: their keys (`hub_cal_{id}_{YYYYMMDDHH}`, 21+ chars) did not fit the `CHAR(16)` `api_rate_limit.minute_key` column, so MySQL either truncated them (the count query then never matched) or, in strict mode, rejected the insert. Keys are now `hg{YYYYMMDDHH}{id base 36}` / `hi{YYYYMMDDHH}`, and `enforceActionRateLimit()` hashes any key longer than 16 chars (`rateLimitKey()`).
- Organiser could not change a decided date without refreshing: the Decided banner's **Reopen** button was only evaluated at page load, so logging in as the organiser afterwards (PIN, fingerprint, or switching name) left it hidden. `updateUserUI()` now refreshes the banner, and Reopen requires an authenticated organiser session (`canReopenCalendar()`).

### Changed
- Hub organiser PIN, "Set up a passkey?" and Passkeys windows now use the same modal design as the calendar (indigo title, grey Cancel on the left, indigo confirm on the right, PIN show/hide eye, error hidden until needed)
- The separate "Set up a passkey?" and "Passkeys" popups are merged into one window with two states (calendar and Hub); the Hub uses the same wording as the calendar
- `.htaccess` now blocks direct access to `*.sql` files
- A successful passkey login clears PIN failed attempts / lockout
- `calendar.css`, `hub.css`, `passkey.js`, `calendar.js`, `hub.js` links carry `?v=20260926*` cache-busters; `admin.css` / `admin.js` now carry `?v=20260926a`

---

## 2026-06-27

### Added
- **Calendar Hubs:** One private link (`hub.html?g=TOKEN`) lists multiple calendars for participant entry.
  - New tables: `groups`, `group_sessions`; `calendars.group_id` FK
  - API: `create_group`, `group_meta`, `auth_group`, `add_calendar_to_group`, `remove_calendar_from_group`
  - Hub create flow with mandatory save panel: auto copy, auto `.txt` download, Share, Email, Poster, acknowledgement checkbox
  - Open Hub contribution: anyone with Hub link can create/attach calendars (Hub code in URL); rate limits on server
  - Hub page: public copy Hub code/link, Create new calendar in this Hub
  - Organiser PIN: remove calendars from Hub, Share/Email/Download, Logout on shared computers
  - Go page (`go/`): Calendar or Hub mode; accepts code or full URL
  - Migration: `migrations/add_groups.sql`

### Changed
- Hub create via `index.html?g=TOKEN` no longer requires Hub organiser PIN
- Hub link bar visible without organiser login; Share, Email, Download remain organiser-only
- Hub link toolbar: icon-only on small screens; `link_2` for link copy, `content_copy` for code copy
- Attach existing calendar: calendar organiser only, from calendar page Hub bar (not from Hub page)
- Save panel: Poster popup; plain-ASCII share/download text (`toPlainAscii`)

### Removed
- **Saved on this browser** (Go page Hub shortcuts in localStorage) - archived in `MDfiles/saved-hubs-browser-storage.md`
- **Add existing calendar** button on Hub page (use calendar page attach flow instead)

---

## 2026-04-04

### Added
- **Choose/Freeze feature:** Organiser can lock in a chosen date+slot from the rank card analysis panel. Freezes the calendar -- participants can still view but cannot change availability. Organiser sees a "Reopen" button to undo.
  - New API endpoints: `choose_slot`, `unchoose_slot`
  - Server-side enforcement: `save` endpoint returns 403 when calendar is frozen
  - New DB columns: `calendars.chosen_date`, `calendars.chosen_slot`
  - Green "Decided" banner with check icon at top of analysis section
  - Chosen slot highlighted with green outline in calendar grid
  - Non-chosen slots dimmed to 35% opacity with pointer events disabled
  - Chosen rank card pinned to top with green border treatment
  - "Choose" button appears in expanded rank card actions (organiser only, when not frozen)
  - Confirmation dialogs on both choose and reopen actions
  - Security events logged: `CHOOSE_SLOT`, `UNCHOOSE_SLOT`
- **Month abbreviations in date headers:** Calendar grid now shows "4 Apr", "15 Jul" etc. instead of just the day number. Three-letter month appended to `.date-num` element.

### Changed
- `formatDayHeader()` now returns `monthAbbr` alongside `dayNum` and `dayName`
- Submit button hidden when calendar is frozen
- `calendar_meta` response now includes `chosen_date` and `chosen_slot` fields

---

## 2026-04-03

### Added
- Multi-category support: calendars can have up to 3 category icons
- NY Team Availabilities demo calendar

---

## 2026-03-22

### Added
- Kings Park walking group calendar with Facebook integration in organiser message
- Date filter "only" mode with specific date selections

---

## 2026-03-08

### Added
- Organiser message feature: editable inline note visible to all participants
- Rank sort order toggle: "By Match" (score) vs "By Date" (chronological)
- Rank limit toggle: 2 / 10 / All cards shown
- Auto-save with configurable delay (4.5s default)
- Google Calendar and ICS export from rank cards
- Share button on rank cards with roster summary

### Changed
- Shorter 8-character calendar tokens for cleaner URLs
- Token validation widened to 8-64 chars for backward compatibility

---

## 2026-02-28

### Added
- Date filter system: organiser can show/hide specific dates for participants
- Date filter modes: "all", "only", "except"
- Date filter save status indicator (Unsaved/Saving/Saved)

---

## 2026-02-23

### Added
- Custom status options with configurable colours and weights (1-5 statuses)
- Strength palette system for auto-colouring
- WCAG contrast calculation for status text colours
- Privacy modes: Open, Hidden, Blind
- Organiser dots (left border indicators) showing organiser's choices
- Mood Tracker demo calendar

---

## 2026-02-22

### Added
- Sports Tryouts demo calendar with 4-status system
- Weekend exclusion option
- Template URL system for pre-configured calendars from Ideas page
- Scoring mode toggle: Rank vs Weights

---

## 2026-02-19

### Added
- Initial release
- Calendar creation with custom slots
- PIN-based authentication with lockout
- Availability grid with tap-to-cycle statuses
- Ranked "Best Match" analysis
- User management (add, rename, delete)
- CSRF protection
- Per-IP rate limiting
- Security event logging
- Automatic cleanup via cron
- WhenRUFree admin panel

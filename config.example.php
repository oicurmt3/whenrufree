<?php
/**
 * Dummy example of config.php. Safe to keep in git.
 *
 * Copy this file to /home/perthrel/grape_private/config.php, outside the website folder.
 * Then replace every dummy value. Never put the real config.php in git, chat, email or a screenshot.
 *
 * How to edit
 * - Change only the values. Keep every quote, comma, arrow and bracket.
 * - Use straight quotes, like 'this'. Curly quotes will break the site.
 * - After saving, open https://whenrufree.net/api.php?action=get_site_config
 *   It must show JSON. A blank page means a typing error. Fix the real config.php before doing anything else.
 *
 * What you usually change
 * - db: the MariaDB login from cPanel.
 * - admin.password: the Admin panel password.
 * - admin.account_ids: your account number from Admin > Accounts, so Admin can open without the password.
 * - accounts.google and accounts.facebook: sign-in keys. Leave a pair empty to hide that button.
 * - paid.webhook_secret: the Stripe signing secret. It is never shown in Admin.
 *
 * What you usually leave alone
 * - accounts.pepper: set once. Changing it breaks every Google and Facebook sign-in.
 * - Day-to-day limits, auto-delete days, prices, pass length and the payments on/off switch
 *   are in Admin > Setup. Those Admin settings win over the fallbacks in this file.
 */

return [
    // Database. Copy these from cPanel > MySQL Databases. charset should stay utf8mb4.
    'db' => [
        'host' => 'localhost',
        'name' => 'your_db_name',
        'user' => 'your_db_user',
        'pass' => 'your_db_password',
        'charset' => 'utf8mb4',
    ],

    // How many API requests one IP address may make. Raise per_minute only if real users are blocked.
    'rate_limit' => [
        'per_minute' => 120,
        'retention_minutes' => 60,
    ],

    // Admin panel. password can be plain text or a bcrypt hash.
    // account_ids are numbers from Admin > Accounts > ID. The password still works if this list is set.
    'admin' => [
        'password' => 'your_admin_password_or_bcrypt_hash',
        'max_attempts' => 5,
        'lockout_minutes' => 15,
        'account_ids' => [],
    ],

    // Fallback auto-delete days. Admin > Setup > Auto-delete wins once a value is saved there.
    // inactive_days is for calendars. hub_inactive_days is optional; if missing, Hubs use the calendar days.
    'retention' => [
        'inactive_days' => 40,
    ],

    // Sign-in accounts. Required.
    // pepper: 64 or more hex characters, generated once with:
    //   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    // Never change it after people have signed in with Google or Facebook.
    // base_url: the public site address, with https and no trailing slash.
    // Google needs client_id and client_secret. Facebook needs app_id and app_secret.
    // Leave a provider empty to hide its button. Passkeys need no keys.
    // inactive_days: cleanup deletes unused accounts with no calendars or Hubs after this many days.
    'accounts' => [
        'pepper' => 'paste_64_hex_characters_here',
        'base_url' => 'https://whenrufree.net',
        'google' => [
            'client_id' => '123456789012-abcdefghijklmnopqrstuvwxyz123456.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-exampleGoogleClientSecret',
        ],
        'facebook' => [
            'app_id' => '123456789012345',
            'app_secret' => 'exampleFacebookAppSecret0123456789ab',
            'graph_version' => 'v21.0',
        ],
        'inactive_days' => 730,
    ],

    // Payments.
    // webhook_secret always stays in this file. Copy it from the Stripe webhook page. It starts with whsec_.
    // Leave enabled false until launch. Prefer Admin > Setup > Payments for the on/off switch, prices and links.
    // Until Payments is saved in Admin, the links and enabled flag below are used.
    // After that Admin save, Admin wins for everything except webhook_secret.
    // Each link must be the bare https://buy.stripe.com/... address, with nothing after it.
    // Sandbox links contain test_. Live links do not. Replace these dummy links with the ones from Stripe.
    // Each link_id starts with plink_. price is only the wording on the site; Stripe charges the Payment Link amount.
    'paid' => [
        'enabled' => false,
        'webhook_secret' => 'whsec_exampleReplaceWithTheStripeSigningSecret',
        'extra' => [
            'link' => 'https://buy.stripe.com/test_a1B2c3D4e5F6g7H8i9J0kLm',
            'link_id' => 'plink_1ExampleExtraCalendarLink01',
            'price' => 'A$5',
        ],
        'pass' => [
            'link' => 'https://buy.stripe.com/test_n9M8l7K6j5I4h3G2f1E0dCb',
            'link_id' => 'plink_1ExampleClubHubPassLink0002',
            'price' => 'A$29',
        ],
        'tip' => [
            'link' => 'https://buy.stripe.com/test_Z9y8X7w6V5u4T3s2R1q0pOn',
            'link_id' => 'plink_1ExampleTipJarPaymentLink03',
        ],
    ],

    // Server backups made by cleanup.php before each clean-up.
    // The copy in /home/perthrel/whenrufree_backups needs no settings. Admin > Setup switches it
    // on or off and sets how many days to keep.
    // For copies elsewhere, run `php tools/backup-tool.php setup` on your computer and paste its
    // key and config values here. Leave any destination blank to skip it.
    // Only locked copies leave the server. Open them with `php tools/backup-tool.php open FILE`.
    'backup' => [
        'key' => 'paste_64_hex_characters_from_backup_tool',
        'config' => [
            'public_key' => 'paste_public_key_from_backup_tool',
            'locked_private_key' => 'paste_locked_private_key_from_backup_tool',
        ],
        // Cloudflare R2. Use an API token limited to this bucket. Add a lifecycle rule on the
        // db/ prefix that deletes objects after 14 days.
        'r2' => [
            'account_id' => '0123456789abcdef0123456789abcdef',
            'bucket' => 'whenrufree-backups',
            'access_key_id' => 'exampleR2AccessKeyId',
            'secret_access_key' => 'exampleR2SecretAccessKey',
        ],
        // Google Drive. Use a Desktop OAuth client in a project set to In production.
        // Get refresh_token with: php tools/backup-tool.php drive CLIENT_ID CLIENT_SECRET
        'google_drive' => [
            'client_id' => '123456789012-backupclient.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-exampleBackupClientSecret',
            'refresh_token' => '1//exampleRefreshToken',
        ],
        // Locked copies emailed to you. Leave to blank to turn this off.
        'email' => [
            'to' => 'you@example.com',
            'from' => 'backups@whenrufree.net',
            'every_days' => 7,
        ],
    ],

    // Optional sections. Leave them commented unless you need to change a default.
    // To turn one on, remove the // at the start of each of its lines.

    // Only set trusted_proxies when the site is behind a reverse proxy such as Cloudflare.
    // Empty means the site trusts the direct connection address only.
    // 'trusted_proxies' => [],

    // Hub limits. Defaults: 50 calendars in a Hub, 5 adds per IP per Hub per hour, 15 adds per IP per hour.
    // 'hub_limits' => [
    //     'max_calendars_per_hub' => 50,
    //     'per_ip_per_hub_per_hour' => 5,
    //     'per_ip_global_per_hour' => 15,
    // ],

    // Fallback Hub auto-delete days, used only when Admin > Setup has not saved a Hub value.
    // Add this key inside the retention block above if needed:
    // 'hub_inactive_days' => 40,

    // Old PIN claim lockout. Defaults: 5 wrong PINs, then waits of 5 min, 15 min, 2 hours, 2 days.
    // 'pin_lockout' => [
    //     'max_attempts' => 5,
    //     'schedule_minutes' => [5, 15, 120, 2880],
    //     'reset_after_days' => 30,
    // ],

    // Access emoji limits. Defaults: 3 wrong picks, 20 wrong picks per IP per hour,
    // 30 unknown codes per IP per hour, grants last 30 days.
    // 'access_emoji' => [
    //     'max_attempts' => 3,
    //     'schedule_minutes' => [5, 15, 120, 2880],
    //     'global_per_hour' => 20,
    //     'not_found_per_hour' => 30,
    //     'grant_days' => 30,
    //     'attempts_keep_days' => 30,
    // ],

    // Passkeys. Leave this out to use the domain the visitor opened.
    // Changing rp_id later stops existing passkeys from working on the old domain.
    // 'webauthn' => [
    //     'rp_id' => 'whenrufree.net',
    //     'origin' => 'https://whenrufree.net',
    // ],

    // Optional account clean-up extras. Defaults: reports kept 180 days, report cooldown 30 days.
    // Add these keys inside the accounts block above if you need different numbers:
    // 'reports_keep_days' => 180,
    // 'report_cooldown_days' => 30,

    // Optional security-log keeping. Default 12 months.
    // 'logs' => [
    //     'security_keep_months' => 12,
    // ],
];

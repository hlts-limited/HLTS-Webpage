<?php
/**
 * Copy this file to config/config.local.php and fill in real values.
 * config.local.php is ignored by git, so secrets never reach the repository.
 */

return [
    'debug' => false,

    // Generate with: php -r "echo bin2hex(random_bytes(32));"
    'app_key' => '',

    // One-time secret for creating the first admin at /admin/setup.php?token=...
    // Generate the same way as app_key. You can remove it after setup.
    'setup_token' => '',

    'notify_to' => 'CEO@hltsltd.com',

    // cPanel > MySQL Databases: create a database and user, then fill these in.
    'db' => [
        'driver' => 'mysql',
        'host' => 'localhost',
        'name' => '',
        'user' => '',
        'pass' => '',
    ],

    // cPanel > Email Accounts: create no-reply@hltsltd.com and use its login here.
    'mail' => [
        'driver' => 'smtp',
        'from' => 'no-reply@hltsltd.com',
        'smtp_host' => 'mail.hltsltd.com',
        'smtp_port' => 465,
        'smtp_secure' => 'ssl',
        'smtp_user' => 'no-reply@hltsltd.com',
        'smtp_pass' => '',
    ],

    // Shared secret for sending form submissions to the HLTS staff app. Generate it once with
    //   php -r "echo bin2hex(random_bytes(32));"
    // and put the same value in Vercel as WEBSITE_WEBHOOK_SECRET.
    'app_sync' => [
        'secret' => '',
    ],

    // Cloudflare dashboard > Turnstile > Add widget (domain hltsltd.com, mode "Managed").
    // Leave both empty to keep Turnstile off; the other spam checks still run.
    'turnstile' => [
        'site_key' => '',
        'secret_key' => '',
    ],

    // The new staff app (staff.hltsltd.com) uses its OWN database, not the website's.
    // hPanel > Databases > Management: create a new database and user (Hostinger adds your
    // account prefix to both names), give the user all privileges on it, then fill these in.
    // Check with https://staff.hltsltd.com/health.
    'staff' => [
        'db' => [
            'host' => 'localhost',
            'name' => '',
            'user' => '',
            'pass' => '',
        ],
        // Leave false until staff accounts are copied across; then true opens sign-in.
        'sign_in_open' => false,
        // Long random value, the same in the current app's settings. Used to move
        // signed-in staff across at the switch-over. Leave empty until then.
        'handoff_secret' => '',
    ],

    // Paystack dashboard > Settings > API Keys & Webhooks.
    // Set the webhook URL to https://hltsltd.com/paystack-webhook.php
    'paystack' => [
        'public_key' => '',
        'secret_key' => '',
    ],
];

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Initial Super Admin
    |--------------------------------------------------------------------------
    |
    | Read by SuperAdminSeeder to create the first Super Admin account. These
    | values come only from the environment; never commit real values. The
    | seeder refuses to run if any of them is missing.
    |
    */

    'super_admin' => [
        'name' => env('SUPER_ADMIN_NAME'),
        'username' => env('SUPER_ADMIN_USERNAME'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HSTS max-age (seconds)
    |--------------------------------------------------------------------------
    |
    | Sent as Strict-Transport-Security on HTTPS responses only. Starts at one
    | week so a mistake is cheap to recover from; raise it via HSTS_MAX_AGE
    | once HTTPS is confirmed stable (see docs/admin-auth.md).
    |
    */

    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 604800),

    /*
    |--------------------------------------------------------------------------
    | Login-noise retention (days)
    |--------------------------------------------------------------------------
    |
    | audit:prune-login-noise deletes login_failed and login_throttled audit
    | rows older than this. No other audit action is ever pruned.
    |
    */

    'audit_login_retention_days' => (int) env('AUDIT_LOGIN_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Media storage
    |--------------------------------------------------------------------------
    |
    | MEDIA_DISK picks where new uploads go: "public" (storage/app/public) or
    | "cloudinary". Each media row keeps its own disk, so switching never
    | breaks existing files. CLOUDINARY_URL (cloudinary://key:secret@cloud)
    | is a secret. MEDIA_CLOUDINARY_PDFS allows PDFs on Cloudinary; leave it
    | false until `php artisan media:cloudinary-probe` shows PDF delivery works.
    |
    */

    'media' => [
        'disk' => env('MEDIA_DISK', 'public'),
        'cloudinary' => [
            'url' => env('CLOUDINARY_URL'),
            'pdfs' => (bool) env('MEDIA_CLOUDINARY_PDFS', false),
        ],
    ],

];

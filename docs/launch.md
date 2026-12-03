# Launch

The last step before pointing a real domain at the site:

```bash
php artisan launch:check
```

It changes nothing. It exits non-zero and lists every problem while any of
these remain:

- `APP_ENV` is not `production`, `APP_DEBUG` is true, or `APP_NAME` is still `Laravel`
- `MAIL_MAILER` is `log`, `array` or `null` (nothing would be delivered), or
  `MAIL_FROM_ADDRESS` is empty or an example.com address
- `TRUSTED_PROXIES` is empty. If the app serves HTTPS itself with no proxy in
  front, run `php artisan launch:check --direct-tls` to say so
- the database cannot be reached or is not migrated, or the PHP PDO extension
  for the configured connection is not loaded
- the connection to a **remote** database could be unencrypted: PostgreSQL with
  `DB_SSLMODE` other than `require`, `verify-ca` or `verify-full` (`prefer`, the
  default, can fall back to plaintext), or MySQL without `MYSQL_ATTR_SSL_CA`.
  Local hosts (`127.0.0.1`, `::1`, `localhost`, a socket) are not checked
- any site setting still contains a placeholder or an example.com address, or
  "Send new enquiries to" is empty
- the Privacy Policy or Terms of Service page is not published
- an active service or core value, or a published page, still contains
  `[PLACEHOLDER]` text
- `failed_jobs` is not empty (contact-form emails may not have been sent)
- `MEDIA_DISK` is not `public` or `cloudinary`; or Cloudinary is in use (as
  `MEDIA_DISK`, or by existing media rows) and `CLOUDINARY_URL` is missing or
  not of the form `cloudinary://<key>:<secret>@<cloud>` (the value is never
  printed)

It only warns (exit code stays 0) about blank public contact details and
meta description, no active services, an unpublished Home page, and PDF
uploads being refused on Cloudinary (`MEDIA_CLOUDINARY_PDFS=false`).

`php artisan media:check` is the media counterpart: also read-only, it lists
media rows whose file is missing and stored files that no row uses.

Run it after the config is final and the content is in, not before: run
`php artisan config:cache` first, since it checks the values the app will use.

## What a production seed publishes

`php artisan db:seed --force` in production publishes **nothing** with
placeholder text:

- the 7 services and 6 core values are created **inactive**, with placeholder
  copy. Edit each in the admin, then tick Active.
- `contact.email`, `contact.phone`, `contact.address`,
  `seo.default_description` and `email.enquiry_recipient`
  are created **blank**. The public site leaves out blank fields (footer,
  contact page, structured data).
- Home, About, Privacy Policy and Terms of Service are empty drafts. About and
  the legal pages 404, and their links stay hidden, until published.

Fill in Admin > Settings (notably "Send new enquiries to"), then run the check.
Re-running the seed never overwrites values already entered in the admin.
Other environments (local, testing) still get the demo content.

## Related

- Proxies and HTTPS: `docs/admin-auth.md` "Trusted proxies"
- Queue worker, scheduler, failed jobs: `docs/admin-auth.md` sections 3

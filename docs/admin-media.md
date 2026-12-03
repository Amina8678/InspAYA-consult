# Media Library

## What it does (FR-ADM-09)

| Action | URL | Who (plan §6) |
|---|---|---|
| List, filter by type (images / PDFs), 24 per page | `GET /admin/media` | everyone with `media.view` (all four roles) |
| Upload | `POST /admin/media` | `media.upload` (all four roles) |
| Edit alt text and caption; replace the file | `GET /admin/media/{id}/edit`, `PUT /admin/media/{id}` | `media.manage` (Editor+), or `media.manage-own` for your own uploads (Authors) |
| Delete (with a usage check) | `GET /admin/media/{id}/delete`, `DELETE /admin/media/{id}` | same as edit |

Every upload, edit and delete is written to the audit log (FR-ADM-12).

## Upload rules (NFR-SEC-10)

| Type | Detected as | Stored extension | Max size |
|---|---|---|---|
| JPEG | `image/jpeg` | `.jpg` | 5 MB |
| PNG | `image/png` | `.png` | 5 MB |
| WebP | `image/webp` | `.webp` | 5 MB |
| GIF | `image/gif` | `.gif` | 5 MB |
| PDF | `application/pdf` | `.pdf` | 10 MB |

- **The type comes from the file's content**, not its name or the MIME type the
  browser sends. `finfo` (libmagic) reads the bytes. Images must also decode
  with `getimagesize()` as the same image type. PDFs must start with `%PDF-`.
  A `.jpg` containing text, PHP or HTML is rejected.
- **SVG is not allowed.** It can contain JavaScript. Neither are HTML, scripts,
  office documents or archives.
- **Images:** at most 10,000 px on either side and 40 megapixels in total, which
  protects against decompression bombs.
- **Alt text is required for images** (NFR-ACC-01), both on upload and when
  editing. It's optional for PDFs.
- **Stored names are random:** `media/YYYY/MM/<uuid>.<ext>`. The extension comes
  from the detected type, so nothing is ever stored as `.php`, `.phtml` or
  `.html`, whatever the upload was called. The original name is kept only as a
  label and is always escaped when shown.
- Width, height, size in bytes, MIME type and uploader are recorded.

## Deleting (plan §3.6)

The delete page lists every usage before anything happens:

- every real foreign key to `media.id`: blog post featured images, page sharing
  images, consultant photos, core value icons, testimonial photos and image
  settings (logo, footer images, default Open Graph image). The list is
  `MediaUsage::FOREIGN_KEYS`; `MediaUsageCoverageTest` reads the schema and
  fails if a new foreign key to media is not in it;
- **media IDs inside page sections** (`pages.structured_content`, any key ending
  in `_media_id`), which the database can't track;
- **pending revisions** that propose the file (a featured or sharing image, or
  a section image). The reference is taken out of the proposal and the review
  screen says which image was removed (see docs/content-approval.md).

The user has to tick a confirmation box. Then, in one transaction, every usage
is cleared, the row is deleted and the audit log `deleted` entry (file details
and the list of cleared usages) is written; only after that commits is the
file removed. If the audit entry cannot be written, nothing is deleted.
If the file cannot be removed (Cloudinary unreachable, say), the row stays
deleted, a warning is logged ("Media file left behind") and
`php artisan media:check` lists the file as an orphan.

## Storage drivers

`MediaLibrary` is the only writer; it stores files through a `MediaStorage`
driver (`app/Services/Media/Storage`):

| `MEDIA_DISK` | Where files go | Used for |
|---|---|---|
| `public` (default) | `storage/app/public`, served at `APP_URL/storage` | development, tests, a VPS, Render with its persistent disk |
| `cloudinary` | Cloudinary, through the official PHP SDK, credentials from `CLOUDINARY_URL` | hosting without a persistent disk |

`MEDIA_DISK` only picks where **new** uploads and replacements go. Each media
row records its own `disk` (plus `remote_id`, `remote_version` and
`resource_type` on Cloudinary), so switching never breaks existing files and
both kinds can appear on one page. `Media::url()` is the only way a URL is
built. Nothing moves existing files between drivers yet.

Order of operations, so a failure never leaves a row pointing at nothing:

- **Upload:** inspect, upload the file, then write the row and its audit entry
  in one transaction. If that transaction fails, the uploaded file is deleted
  again. A failed upload is shown as "The file could not be saved. Please try
  again." and reported to the log.
- **Replace:** upload the new file, update the row and audit it; only after the
  commit is the old file deleted (failure: logged, left for `media:check`).
- **Delete:** see above: row first, file after the commit.

### Cloudinary

- Images are uploaded as resource type `image`, with the logical path
  (`media/YYYY/MM/<uuid>`) as `public_id`; PDFs as `raw`, with the extension.
  Uploads never overwrite, and URLs are HTTPS and pinned to the version.
- **PDFs are refused** ("PDF uploads are not available with the current media
  storage...") unless `MEDIA_CLOUDINARY_PDFS=true`. New Cloudinary accounts
  block PDF delivery by default. To find out, run
  `php artisan media:cloudinary-probe` with the real `CLOUDINARY_URL`: it
  uploads a tiny PDF under `media-probe/`, fetches it, reports, and deletes it.
  If it is blocked, either keep PDFs off or allow "PDF and ZIP files delivery"
  in the Cloudinary console (Settings > Security) and probe again.
- The CSP `img-src` adds `https://res.cloudinary.com` when `MEDIA_DISK` is
  `cloudinary` or `CLOUDINARY_URL` is set (keep the URL set after switching
  back, so earlier Cloudinary rows still render).
- `launch:check` fails when Cloudinary is in use without a well-formed
  `CLOUDINARY_URL`.
- Use one Cloudinary account (or at least one cloud) per environment:
  `media:check` treats every asset under `media/` as belonging to this
  database.

### `php artisan media:check`

Read-only. Compares media rows with the files on the local disk and, when
Cloudinary is configured or used, every Cloudinary asset under `media/`
(Admin API, image and raw). Lists rows whose file is missing and files no row
uses, and exits 1 if there are any. Deleting orphans is left to a person: a
file uploaded seconds ago whose row is still being written also shows as an
orphan, so check its date first.

### Live Cloudinary tests

The suite never contacts Cloudinary (`TestCase` binds an in-memory client and
`phpunit.xml` forces `MEDIA_DISK=public`). The `cloudinary-live` group runs
the real SDK against a throwaway account and is excluded by default:

```bash
CLOUDINARY_URL_TESTING=cloudinary://key:secret@cloud PAO_DISABLE=1 vendor/bin/phpunit --group cloudinary-live
```

## Deployment requirements

| Setting | Why |
|---|---|
| `php.ini`: `upload_max_filesize = 12M`, `post_max_size = 14M` | PHP's defaults (2M / 8M, the current local values) would reject uploads well below the limits above, before Laravel sees them |
| `php artisan storage:link` | Serves `storage/app/public` at `/storage` so local media URLs work (also needed after a switch to Cloudinary while local rows remain) |
| `MEDIA_DISK`, `CLOUDINARY_URL`, `MEDIA_CLOUDINARY_PDFS` | See "Storage drivers" |
| **Web server must never execute scripts under `/storage`** (nginx: no `fastcgi_pass` for that location; Apache: `php_flag engine off` / `RemoveHandler .php` there) | Defence in depth. Stored extensions are already restricted, but the upload directory itself must not be executable (NFR-SEC-10) |
| `X-Content-Type-Options: nosniff` for `/storage` | Stops browsers guessing a different type from the file's content |

## Not done yet

- **Responsive image variants (`srcset`, NFR-PERF-02):** each upload is stored
  once at its original size (Cloudinary transformations are not used yet).
- **Moving existing files between drivers** (`media:migrate`).
- **Re-encoding images** to strip metadata such as EXIF/GPS: files are stored
  as uploaded. GD is available if the client wants it.
- **Virus scanning.**

# Changelog

## 1.0.1 — 2026-12-11

* Renamed the app to **TwinSweep** (app id `twinsweep`) before the first public release.
* Fixed NC 35 `CompositeExpression` return type in the file scanner.
* Tightened document matching: default distance 3, same document kind
  (text/sheet/slides) and comparable extracted text length; fixes false
  positives between different templates.
* Fixed PDF extraction deadlock on large documents by writing pdftotext output
  to a temp file; added 30 s timeouts for pdftotext/ffprobe.
* Fixed undefined `$extension` in DocumentHasher that silently produced no
  document hashes.
* Added `@NoCSRFRequired` to the page and preview routes (412 fix).
* Verified on Nextcloud 35.0.3 with ffmpeg 7.1.6 + poppler 25.03.0 on the web
  and cron containers.

## 1.0.0 — 2026-12-11

Initial release.

* Resumable background scanner for user homes, Group Folders and external storages.
* Exact SHA-256 detection.
* Perceptual dHash detection for images (EXIF orientation aware).
* SimHash detection for PDF, Office, OpenDocument, EPUB and text documents.
* CRC32 entry-signature detection for ZIP/TAR archives.
* ffprobe signature detection for audio/video.
* Group review UI with previews, keeper selection, bulk dry-run and cleanup.
* Share and tag/favourite transfer to the kept copy (same owner only).
* SHA-256 chained audit log.
* `occ twinsweep:{scan,status,groups,dedupe,cleanup}` commands.
* Settings UI and Nextcloud admin settings summary.

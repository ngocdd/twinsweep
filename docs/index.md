# Duplicate Finder Plus

Find and safely remove duplicate files, documents, images and media across every
account on your Nextcloud server.

[![Nextcloud](https://img.shields.io/badge/Nextcloud-31–35-blue)](https://nextcloud.com/)
[![License](https://img.shields.io/badge/license-AGPL--3.0--or--later-green)](LICENSE)

Duplicate Finder Plus is an admin-only Nextcloud app that indexes user homes,
Group Folders and (optionally) external storages, then groups byte-identical and
near-identical content so you can review and clean it safely.

## Screenshots

![Duplicate groups overview](assets/screenshots/01-duplicates.png)

![Similar images](assets/screenshots/02-similar-images.png)

![Preview cleanup](assets/screenshots/06-preview-cleanup.png)

![Scan history](assets/screenshots/03-scans.png)

![Tamper-evident audit trail](assets/screenshots/04-audit.png)

![Settings](assets/screenshots/05-settings.png)

## What it finds

| Detector | Method | Result |
| --- | --- | --- |
| **Exact** | SHA-256 over the real content stream | Byte-identical files regardless of name, path or owner |
| **Documents** | SimHash (64 bit) over extracted text | PDF, DOCX/XLSX/PPTX, ODT/ODS/ODP, EPUB, RTF, TXT, Markdown, HTML, JSON, XML, CSV |
| **Images** | dHash (64 bit, EXIF orientation aware) | Re-saved photos, bursts, near-identical images |
| **Archives** | Sorted CRC32 + uncompressed size of every entry | Re-zipped ZIP / TAR / TAR.GZ |
| **Audio / video** | ffprobe signature | Re-encoded or re-muxed media |

## Safety

- Files are **always moved to the Nextcloud trash**, never deleted permanently.
- Size and modification time are re-verified immediately before every deletion.
- Dry-run preview is available in the UI and from the command line.
- Every removal is written to a **tamper-evident SHA-256 hash chain**.
- Shares and tags are transferred to the kept copy when both files belong to the
  same user.
- No telemetry and no external network calls.

## Install

From the Nextcloud App Store, search for **Duplicate Finder Plus** (once
published), or install the release archive from the
[releases page](https://github.com/ngocdd/nextcloud-dupfinderplus/releases).

Manual installation:

```bash
git clone https://github.com/ngocdd/nextcloud-dupfinderplus.git /tmp/dupfinderplus
cp -r /tmp/dupfinderplus /var/www/nextcloud/custom_apps/dupfinderplus
chown -R www-data:www-data /var/www/nextcloud/custom_apps/dupfinderplus
sudo -u www-data php /var/www/nextcloud/occ app:enable dupfinderplus
```

Requirements: **Nextcloud 31–35** and **PHP 8.1+**. Make sure the Nextcloud cron
job is running; scans advance one bounded batch per cron invocation.

## Using the app

1. Open **Duplicate Finder Plus** from the Nextcloud navigation as an administrator.
2. Click **Scan now** and wait for the background scan to finish.
3. Filter by duplicate type and review each group with previews.
4. Click **Preview cleanup**, then confirm. Files go to the trash.
5. Inspect every removal in the **Audit trail** tab.

Command line:

```bash
occ dupfinderplus:scan --wait
occ dupfinderplus:status
occ dupfinderplus:groups --type=image
occ dupfinderplus:dedupe 42 --dry-run
occ dupfinderplus:dedupe --all --yes
occ dupfinderplus:cleanup --prune-missing
```

Optional helpers: `ffprobe` (ffmpeg) for audio/video, `pdftotext`
(poppler-utils) for better PDF text extraction, and PHP `gd` or `imagick` for
perceptual image hashing.

## Documentation

- [README](https://github.com/ngocdd/nextcloud-dupfinderplus#readme) — full
  feature, configuration and architecture reference
- [Changelog](https://github.com/ngocdd/nextcloud-dupfinderplus/blob/main/CHANGELOG.md)
- [Issues](https://github.com/ngocdd/nextcloud-dupfinderplus/issues)

## Support the project

[![Donate via PayPal](https://img.shields.io/badge/Donate-PayPal-00457C?logo=paypal)](https://www.paypal.com/paypalme/ngocdd)

## License

AGPL-3.0-or-later. See [LICENSE](https://github.com/ngocdd/nextcloud-dupfinderplus/blob/main/LICENSE).

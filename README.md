# Duplicate Finder Plus for Nextcloud

Find and safely remove duplicate files, documents, images and media across every
account on a Nextcloud server. Self-hosted, admin-only, with a resumable background
scanner, perceptual matching and a tamper-evident audit trail.

* Nextcloud 31 – 35, PHP 8.1+
* Admin-only app (`/apps/dupfinderplus`)
* Files are **always moved to the Nextcloud trash**, never deleted permanently
* Exact, near-duplicate and media matching
* SHA-256 chained audit log
* No external telemetry, no cloud calls
* Documentation: <https://ngocdd.github.io/nextcloud-dupfinderplus/>
* Issues: <https://github.com/ngocdd/nextcloud-dupfinderplus/issues>

---

## Feature overview

| Detector | Method | Finds |
| --- | --- | --- |
| **Exact** | SHA-256 over the real content stream | Byte-identical files, regardless of name, path or owner |
| **Documents** | SimHash (64 bit) over extracted text | PDF, DOCX/XLSX/PPTX, ODT/ODS/ODP, EPUB, RTF, TXT, Markdown, HTML, JSON, XML, CSV |
| **Images** | dHash (64 bit, 9×8 grayscale, EXIF orientation aware) | Re-saved photos, photo bursts, HEIC/AVIF when Imagick has the delegate |
| **Archives** | Sorted CRC32 + uncompressed size of every entry | Re-zipped ZIP / TAR / TAR.GZ with different compression |
| **Audio / video** | ffprobe: duration, container, codecs, resolution | Re-encoded or re-muxed media |

Additional behaviour:

* Scans user homes, Group Folders and (opt-in) external storages.
* Skips trash, versions, previews and app data.
* Deduplicates across users and retains the chosen copy.
* Transfers shares and tags/favourites to the kept copy when both files belong to
  the same user.
* Re-verifies size and modification time immediately before every deletion.
* Dry-run mode everywhere, both in the UI and on the command line.
* Ignore a group and keep it hidden across future scans.
* Automatic scan scheduler (daily / weekly) and a stop/cancel button.
* Activity is written to a SHA-256 hash chain; altering one entry breaks the chain.

---

## Install

From the Nextcloud App Store, search for **Duplicate Finder Plus** (once published)
or install the release archive from
<https://github.com/ngocdd/nextcloud-dupfinderplus/releases>.

Manual installation from this repository:

```bash
git clone https://github.com/ngocdd/nextcloud-dupfinderplus.git /tmp/dupfinderplus
cp -r /tmp/dupfinderplus /var/www/nextcloud/custom_apps/dupfinderplus
chown -R www-data:www-data /var/www/nextcloud/custom_apps/dupfinderplus
sudo -u www-data php /var/www/nextcloud/occ app:enable dupfinderplus
```

Then open **Apps → Duplicate Finder Plus** in the Nextcloud navigation as an
administrator. Make sure the Nextcloud cron job is running; scans advance one
batch per cron invocation:

```bash
sudo -u www-data php /var/www/nextcloud/cron.php
```

Optional helpers, detected automatically or configured in the app settings:

* `ffprobe` (from ffmpeg) for audio/video signatures
* `pdftotext` (from poppler-utils) for better PDF text extraction. Without it a
  built-in, best-effort PDF stream parser is used.
* PHP `imagick` **or** `gd` for perceptual image hashing
* PHP `zip` for Office document text and archive signatures

---

## Using the app

1. Open **Duplicate Finder Plus** from the app navigation (administrators only).
2. Click **Scan now**. The first scan builds an index; later scans only hash new
   or changed files unless **Rehash everything** is enabled.
3. Filter by duplicate type, review groups, and click a thumbnail to choose the
   copy to keep.
4. Click **Preview cleanup** to see exactly what will be moved to the trash, then
   confirm.
5. Use the **Audit trail** tab to inspect the removal history.

To scan every user from the command line (and follow progress):

```bash
occ dupfinderplus:scan --wait
occ dupfinderplus:scan --scope=user --user=alice --wait
occ dupfinderplus:status
occ dupfinderplus:groups --type=image
occ dupfinderplus:dedupe 42 --dry-run
occ dupfinderplus:dedupe --all --yes
occ dupfinderplus:cleanup --prune-missing
```

> `dupfinderplus:dedupe` refuses to delete anything without `--yes`. Files still
> go to the trash.

---

## Configuration

All settings are available in the app under **Settings** and are stored in
`oc_appconfig` under the `dupfinderplus` namespace.

| Setting | Default | Notes |
| --- | --- | --- |
| `scan_groupfolders` | on | Include storages backed by Group Folders |
| `scan_external` | off | Include SMB/S3/WebDAV and other external mounts |
| `scan_images` / `scan_documents` / `scan_archives` / `scan_media` | on | Toggle detectors |
| `min_size` | 1 byte | Ignore empty/very small files |
| `retention_days` | 0 | Only consider files older than N days |
| `keep_strategy` | `best_quality` | `newest`, `oldest`, `largest`, `shortest_path` |
| `image_distance` | 6 | 0–7 flipped bits out of 64 |
| `doc_distance` | 3 | 0–7 flipped bits out of 64 |
| `transfer_shares` / `transfer_tags` | on | Transfer shares and tags to the kept copy |
| `audit_enabled` | on | SHA-256 chained audit log |
| `auto_scan` | off | `daily` or `weekly` |
| `batch_seconds` / `batch_files` | 50 s / 400 | Work per cron run |
| `max_*_bytes` | see settings | Size caps for each detector |
| `ffprobe_path` / `pdftotext_path` | auto | Explicit binary paths |

Detector/storage toggles apply to files indexed by later scans. If you turn a
detector or storage off and want existing rows gone immediately, clear the index
first (`occ dupfinderplus:cleanup --all`) and scan again.

Because the distance threshold is capped at 7 and hashes are split into eight
8-bit bands, the banding candidate filter is mathematically complete for the
supported range: any pair within distance 7 shares at least one band.

---

## Architecture

```
appinfo/            routes, background job and occ command registration
lib/
  BackgroundJob/    ScanJob — advances scans and schedules automatic runs
  Command/          occ commands
  Controller/       admin UI, preview, JSON API
  Db/               entities + mappers (dupfinder_* tables)
  Migration/        schema
  Service/
    FileScanner     walks oc_filecache for home/groupfolder/external storages
    HashService     one read per file, dispatches to the best detector
    Hashing/        SHA-256, dHash, SimHash, CRC32 archive, ffprobe
    GroupingService banding + union-find grouping, keeper scoring
    DedupeService   trash, share/tag transfer, safety checks
    AuditService    SHA-256 hash chain
    ScanRunner      resumable collect → hash → group state machine
templates/ css/ js/ admin UI (no build step required)
```

Scan state machine: `queued → collecting → hashing → grouping → done`.
Each cron tick performs a bounded amount of work, so large libraries do not
block PHP workers. A scan can be cancelled at any time; hashes already collected
remain valid.

### Data model

* `dupfinder_files` — one row per file id with every hash and extracted metadata
* `dupfinder_groups` — one row per duplicate group with keeper and wasted bytes
* `dupfinder_members` — group membership, Hamming distance and keeper flag
* `dupfinder_scans` — resumable scan cursor and counters
* `dupfinder_audit` — append-only SHA-256 chain
* `dupfinder_dismissed` — signatures of ignored groups

Rows are pruned automatically when the underlying file disappears from
`oc_filecache`. The index never modifies `oc_filecache`.

---

## Safety and limitations

* **Trash first.** Deletions use the normal Nextcloud node API, so Trashbin /
  Group Folder trash handle recovery. The app never issues hard deletes.
* **Pre-delete verification.** A file is skipped if its size or mtime changed
  after hashing; run a new scan and review it again.
* **Wait for the scan to finish before cleaning.** The app still re-verifies
  every file before deleting, but group membership is built at the end of a scan
  and may be stale while a scan is running.
* **Cross-user cleanup.** Shares can only be transferred when duplicate and
  keeper belong to the same user; otherwise shares on the removed copy are not
  moved (Nextcloud does not allow re-parenting a share across owners). If a
  cross-owner copy is still shared, the app keeps it and reports it as skipped
  instead of silently losing the share.
* **Group Folders** are detected with both separate-storage and legacy root-jail
  layouts. ACL checks from the Group Folders app are not replicated; run the app
  as an administrator and review groups before cleaning.
* **External storages** are off by default because scanning them can be slow and
  may incur egress cost.
* **Media matching is approximate.** Video/audio groups are built from duration
  (0.1 s), container, codecs, resolution and audio layout. Always review media
  groups before cleaning; this is not a content fingerprint.
* **Perceptual image groups** additionally require a similar aspect ratio to
  avoid meaningless dHash collisions between unrelated images, but very
  low-detail images can still look alike. Review previews before cleaning.
* **Huge libraries** (millions of files) can make grouping memory-heavy. The
  banding filter caps pair comparisons at 3M per type per rebuild and logs a
  warning if the cap is hit.
* **Encrypted storages** are indexed with `unencrypted_size` when present and
  re-synchronised from the mounted node while hashing.
* `docx`-family text extraction is intentionally lightweight; complex layouts
  may yield less text, which reduces match quality but never causes deletion.

---

## Development

There is no bundler: the frontend is plain ES2019 JavaScript served from `js/`.
Lint PHP with `php -l` and the JavaScript with `node --check`.

Run the pure algorithm self-check (no Nextcloud needed):

```bash
php tests/algorithm-check.php
```

Build a release tarball:

```bash
cd dupfinderplus
tar --exclude='./tests' --exclude='./wiki' -czf ../dupfinderplus-1.0.0.tar.gz .
```

---

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).

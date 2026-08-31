# WP-CLI Orphaned Media

Safely find, quarantine and restore orphaned WordPress Media Library attachments and upload files from the command line.

Cleanup never permanently deletes upload files. Files are moved to a sibling `uploads-backup` directory while preserving their original `YYYY/MM` structure.

## Safety model

Filesystem analysis is intentionally limited to files directly inside the standard WordPress structure:

```text
wp-content/uploads/2026/08/file.pdf
```

Plugin-managed directories such as `uploads/cache`, `uploads/elementor` and `uploads/gravity_forms` are ignored.

Filesystem candidates must also be recognized by WordPress as an allowed upload MIME type. Images, PDFs, documents, archives, audio, video and MIME types registered by plugins can therefore be checked without scanning arbitrary files.

Attachments and filesystem files newer than 30 days are protected by default.

## Cleanup levels

### Low — default

Unused registered Media Library attachments and all files WordPress metadata associates with them.

### Medium

Low plus untracked WordPress-style generated derivatives that can be linked unambiguously to an existing attachment.

### High

Medium plus unregistered WordPress upload files found directly inside `uploads/YYYY/MM` directories.

## Scan

```bash
wp orphaned-media scan
```

`scan` always reports all three cleanup levels and never changes files or database records.

```text
Low
  Attachments  42
  Files        229
  Size         2.16 GB

Medium
  Attachments  42 (Low + 0)
  Files        260 (Low + 31)
  Size         2.58 GB (Low + 420 MB)

High
  Attachments  42 (Medium + 0)
  Files        283 (Medium + 23)
  Size         2.89 GB (Medium + 310 MB)
```

Change the grace period:

```bash
wp orphaned-media scan --older-than=90d
```

## Scan reports

Terminal output remains the default. Reports can also be exported as JSON, CSV or human-readable Markdown.

```bash
wp orphaned-media scan --format=json
wp orphaned-media scan --format=csv
wp orphaned-media scan --format=markdown
```

Write directly to a file:

```bash
wp orphaned-media scan --format=json --output=report.json
wp orphaned-media scan --format=csv --output=report.csv
wp orphaned-media scan --format=markdown --output=report.md
```

JSON and CSV output written to stdout does not include progress output, so it can be used by scripts and CI tools.

## Clean

Default safe cleanup:

```bash
wp orphaned-media clean
```

Other levels:

```bash
wp orphaned-media clean --level=medium
wp orphaned-media clean --level=high
```

`clean` performs a fresh scan and a second reference pass before making changes.

Files are moved from:

```text
wp-content/uploads/2024/08/brochure.pdf
```

into:

```text
wp-content/uploads-backup/2024/08/brochure.pdf
```

Registered orphan attachments are then removed from the Media Library. If WordPress cannot remove an attachment record, its moved files are rolled back.

Each cleanup prints a backup run ID and records the run in the manifest.

## Restore

Restore the latest cleanup run that still contains unrestored items:

```bash
wp orphaned-media restore
```

Restore a specific cleanup run:

```bash
wp orphaned-media restore --run=20260831-120000-abc123
```

Restore only items associated with one attachment:

```bash
wp orphaned-media restore --id=123
```

Restore one filesystem item:

```bash
wp orphaned-media restore --path=2024/08/brochure.pdf
```

Restore copies files back into `uploads/YYYY/MM` while keeping the backup copy. Existing destination files are accepted only when they are byte-identical; different content causes a safe collision failure.

For deleted Media Library attachments, the stored post/meta snapshot is recreated using the original attachment ID when that ID is still available.

## CDN / offload references

Reference matching is domain-independent. The scanner extracts the managed `YYYY/MM/...` tail from URLs, so references such as these protect the same local upload:

```text
https://example.com/wp-content/uploads/2024/08/file.pdf
https://cdn.example.com/assets/2024/08/file.pdf
https://bucket.s3.example.com/2024/08/file.pdf
```

Escaped JSON URLs, encoded filenames, query strings and `srcset`-style URLs are normalized before matching.

## Performance

Attachment inventory creation is batch-based rather than performing metadata queries attachment-by-attachment. Database text sources are scanned in chunks and references use prebuilt attachment/path indexes for constant-time lookups.

A second full reference pass is intentionally retained immediately before cleanup for safety.

## References

```bash
wp orphaned-media references 123
```

Shows why a registered attachment is considered used.

## Backup manifest

Cleanup writes:

```text
wp-content/uploads-backup/.orphaned-media-manifest.json
```

The manifest stores cleanup runs, moved paths, attachment IDs and attachment post/meta snapshots used by `restore`.

## Existing backup files

Cleanup is safe to rerun when `uploads-backup` already contains files from an earlier run.

- Identical source/backup files are recognized using size + SHA-256 and reported as `Already backed up`.
- Different content at the same backup path is treated as a collision and is never overwritten.

## Extension hooks

Protect additional attachments:

```php
add_filter( 'orphaned_media_protected_attachment_ids', function ( $ids ) {
	$ids[] = 123;
	return $ids;
} );
```

Protect additional files:

```php
add_filter( 'orphaned_media_protected_paths', function ( $paths ) {
	$paths[] = '2026/08/special-file.pdf';
	return $paths;
} );
```

Register additional used attachment IDs:

```php
add_filter( 'orphaned_media_used_attachment_ids', function ( $ids ) {
	$ids[] = 456;
	return $ids;
} );
```

## Other commands

```bash
wp orphaned-media status
wp orphaned-media version
```

## Installation

From GitHub:

```bash
wp package install https://github.com/mgenchev/wp-cli-orphaned-media.git
```

From a local checkout:

```bash
wp package install .
```

Update:

```bash
wp package update mgenchev/wp-cli-orphaned-media
```

Uninstall:

```bash
wp package uninstall mgenchev/wp-cli-orphaned-media
```

## Repository

GitHub: `https://github.com/mgenchev/wp-cli-orphaned-media`

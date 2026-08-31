# WP-CLI Orphaned Media

Safely find and quarantine orphaned WordPress Media Library attachments and upload files from the command line.

The package never permanently deletes upload files. Cleanup moves them to a sibling `uploads-backup` directory while preserving the original `YYYY/MM` structure.

## Safety model

Filesystem analysis is intentionally limited to files directly inside the standard WordPress year/month structure:

```text
wp-content/uploads/2026/08/file.pdf
```

Plugin-managed directories such as `uploads/cache`, `uploads/elementor`, `uploads/gravity_forms` and similar paths are ignored by the filesystem scanner.

Filesystem candidates must also be recognized by WordPress as an allowed upload MIME type. This allows the scanner to cover images, PDFs, documents, archives, audio, video and additional upload types registered by plugins without scanning arbitrary files.

Registered attachments are considered unused only when no known reference is found in WordPress content, metadata, options, taxonomy/user metadata, comments, core media fields, WooCommerce fields or supported ACF fields.

Attachments and filesystem files newer than 30 days are protected by default.

## Cleanup levels

### Low — default

Unused registered Media Library attachments and all files WordPress metadata associates with them.

### Medium

Low plus untracked WordPress-style generated derivatives that can be linked unambiguously to an existing attachment.

### High

Medium plus unregistered WordPress upload files found directly inside `uploads/YYYY/MM` directories.

## Commands

### Scan

```bash
wp orphaned-media scan
```

`scan` always reports all three cleanup levels. It never changes files or database records.

Example output:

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

### Clean

Default safe cleanup:

```bash
wp orphaned-media clean
```

Other levels:

```bash
wp orphaned-media clean --level=medium
wp orphaned-media clean --level=high
```

`clean` performs a fresh scan and a second reference pass before changing anything. Both attachment usage and direct filesystem path references are revalidated.

Files are moved from:

```text
wp-content/uploads/2024/08/brochure.pdf
```

to:

```text
wp-content/uploads-backup/2024/08/brochure.pdf
```

Registered orphan attachments are removed from the Media Library after their files have been safely moved. If WordPress cannot remove the attachment record, moved files are rolled back to their original location.

### References

```bash
wp orphaned-media references 123
```

Shows why an attachment is considered used.

### Status

```bash
wp orphaned-media status
```

### Version

```bash
wp orphaned-media version
```

## Backup manifest

Cleanup writes:

```text
wp-content/uploads-backup/.orphaned-media-manifest.json
```

The manifest records cleanup runs, moved paths, attachment IDs and a snapshot of attachment post/meta data for future recovery tooling.

## Existing backup files

Cleanup is safe to run again when `uploads-backup` already contains files from an earlier run.

- If the source and backup file have the same size and SHA-256 hash, the source is removed and reported as `Already backed up`.
- If the backup path exists with different content, cleanup reports a collision. Existing backup files are never overwritten.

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

## Installation

From GitHub:

```bash
wp package install https://github.com/mgenchev/wp-cli-orphaned-media.git
```

From a local checkout:

```bash
wp package install .
```

Update an existing installation:

```bash
wp package update mgenchev/wp-cli-orphaned-media
```

Uninstall:

```bash
wp package uninstall mgenchev/wp-cli-orphaned-media
```

## Repository

GitHub: `https://github.com/mgenchev/wp-cli-orphaned-media`

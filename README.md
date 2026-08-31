# WP-CLI Orphaned Images

Safely find and quarantine orphaned WordPress images from the command line.

The package never permanently deletes image files. Cleanup moves them to a sibling `uploads-backup` directory while preserving the original `YYYY/MM` structure.

## Safety model

Filesystem analysis is intentionally limited to files directly inside the standard WordPress year/month structure:

```text
wp-content/uploads/2026/08/photo.jpg
```

Plugin-managed directories such as `uploads/cache`, `uploads/elementor`, `uploads/gravity_forms` and similar paths are ignored by the filesystem scanner.

Registered attachments are considered unused only when no known reference is found in WordPress content, metadata, options, taxonomy/user metadata, comments, core image fields, WooCommerce image fields or supported ACF fields.

Attachments newer than 30 days are protected by default.

## Cleanup levels

### Low — default

Unused registered image attachments and all files WordPress metadata associates with them.

### Medium

Low plus untracked WordPress-style generated sizes such as `photo-300x200.jpg` when they can be linked unambiguously to an existing attachment.

### High

Medium plus unregistered image files found directly inside `uploads/YYYY/MM` directories.

## Commands

### Scan

```bash
wp orphaned-images scan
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
wp orphaned-images scan --older-than=90d
```

### Clean

Default safe cleanup:

```bash
wp orphaned-images clean
```

Other levels:

```bash
wp orphaned-images clean --level=medium
wp orphaned-images clean --level=high
```

`clean` performs a fresh scan and a second reference pass before changing anything.

Files are moved from:

```text
wp-content/uploads/2024/08/photo.jpg
```

to:

```text
wp-content/uploads-backup/2024/08/photo.jpg
```

Registered orphan attachments are removed from the Media Library after their files have been safely moved. If WordPress cannot remove the attachment record, moved files are rolled back to their original location.

### References

```bash
wp orphaned-images references 123
```

Shows why an attachment is considered used.

### Status

```bash
wp orphaned-images status
```

### Version

```bash
wp orphaned-images version
```

## Backup manifest

Cleanup writes:

```text
wp-content/uploads-backup/.orphaned-images-manifest.json
```

The manifest records cleanup runs, moved paths, attachment IDs and a snapshot of attachment post/meta data for future recovery tooling.

## Extension hooks

Protect additional attachments:

```php
add_filter( 'orphaned_images_protected_attachment_ids', function ( $ids ) {
	$ids[] = 123;
	return $ids;
} );
```

Protect additional files:

```php
add_filter( 'orphaned_images_protected_paths', function ( $paths ) {
	$paths[] = '2026/08/special-image.jpg';
	return $paths;
} );
```

Register additional used attachment IDs:

```php
add_filter( 'orphaned_images_used_attachment_ids', function ( $ids ) {
	$ids[] = 456;
	return $ids;
} );
```

## Installation

From a local checkout:

```bash
wp package install .
```

From GitHub after publishing the repository:

```bash
wp package install https://github.com/mgenchev/wp-cli-orphaned-images.git
```

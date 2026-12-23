<?php

namespace OrphanedMedia;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

class Orphaned_Media_Command {

	private const VERSION = '0.3.0';
	private const DEFAULT_OLDER_THAN = '30d';
	private const BACKUP_DIRNAME = 'uploads-backup';
	private const MANIFEST_FILENAME = '.orphaned-media-manifest.json';
	private const SCAN_BATCH_SIZE = 1000;

	private const LEVELS = [
		'low',
		'medium',
		'high',
	];

	private const EXPORT_FORMATS = [
		'table',
		'json',
		'csv',
		'markdown',
	];


	private $upload_dir;
	private $basedir;
	private $backup_dir;
	private $attachment_inventory = [];
	private $path_to_attachment = [];
	private $attachment_roots = [];
	private $shared_attachment_ids = [];
	private $references = [];
	private $referenced_path_keys = [];

	public function __invoke( $args, $assoc_args ) {
		$action = $args[0] ?? null;

		if ( 'version' === $action ) {
			$this->version();
			return;
		}

		$this->bootstrap_paths();

		if ( 'status' === $action ) {
			$this->status();
			return;
		}

		if ( 'scan' === $action ) {
			$this->scan( $assoc_args );
			return;
		}

		if ( 'clean' === $action ) {
			$this->clean( $assoc_args );
			return;
		}

		if ( 'restore' === $action ) {
			$this->restore( $assoc_args );
			return;
		}

		if ( 'references' === $action ) {
			$attachment_id = isset( $args[1] ) ? (int) $args[1] : 0;

			if ( ! $attachment_id ) {
				\WP_CLI::error( 'Please provide an attachment ID. Example: wp orphaned-media references 123' );
			}

			$this->show_references( $attachment_id );
			return;
		}

		\WP_CLI::error( 'Use scan, clean, restore, references, status or version.' );
	}

	private function version() {
		\WP_CLI::log( 'WP-CLI Orphaned Media ' . self::VERSION );
	}

	private function bootstrap_paths() {
		$this->upload_dir = wp_get_upload_dir();

		if ( ! empty( $this->upload_dir['error'] ) ) {
			\WP_CLI::error( 'Could not resolve the WordPress uploads directory: ' . $this->upload_dir['error'] );
		}

		$this->basedir = $this->normalize_absolute_path( $this->upload_dir['basedir'] );
		$this->backup_dir = $this->normalize_absolute_path(
			dirname( $this->basedir ) . DIRECTORY_SEPARATOR . self::BACKUP_DIRNAME
		);

		if ( ! is_dir( $this->basedir ) || ! is_readable( $this->basedir ) ) {
			\WP_CLI::error( 'The WordPress uploads directory is not readable: ' . $this->basedir );
		}
	}

	private function status() {
		\WP_CLI::log( 'WP-CLI Orphaned Media ' . self::VERSION );
		\WP_CLI::log( '' );

		$rows = [
			[ 'WordPress', get_bloginfo( 'version' ) ],
			[ 'Uploads', $this->basedir ],
			[ 'Backup', $this->backup_dir ],
			[ 'Filesystem scope', 'uploads/YYYY/MM only' ],
			[ 'Upload types', 'WordPress allowed MIME types' ],
			[ 'Default level', 'low' ],
			[ 'Default age', self::DEFAULT_OLDER_THAN ],
			[ 'Levels', 'low, medium, high' ],
			[ 'Scan exports', 'json, csv, markdown' ],
			[ 'Restore', 'backup manifest' ],
			[ 'ACF adapter', function_exists( 'acf_get_field' ) ? 'enabled' : 'not detected' ],
			[ 'WooCommerce adapter', class_exists( 'WooCommerce' ) ? 'enabled' : 'generic/core coverage' ],
		];

		foreach ( $rows as $row ) {
			\WP_CLI::log(
				sprintf(
					'  %-20s %s',
					$row[0],
					$row[1]
				)
			);
		}
	}

	private function scan( $assoc_args ) {
		if ( isset( $assoc_args['level'] ) ) {
			\WP_CLI::error( 'scan always reports all three cleanup levels. --level is only available for clean.' );
		}

		$format = $this->resolve_scan_format( $assoc_args );
		$output = isset( $assoc_args['output'] ) ? trim( (string) $assoc_args['output'] ) : '';

		if ( 'table' === $format && '' !== $output ) {
			\WP_CLI::error( '--output requires --format=json, --format=csv or --format=markdown.' );
		}

		$older_than = $this->resolve_older_than( $assoc_args );
		$show_progress = 'table' === $format || '' !== $output;
		$result = $this->run_scan( $older_than, $show_progress );

		if ( 'table' === $format ) {
			$this->render_scan_result( $result, $older_than );
			return;
		}

		$content = $this->render_scan_export( $result, $older_than, $format );

		if ( '' !== $output ) {
			$this->write_scan_export( $output, $content );
			\WP_CLI::success( 'Scan report written to ' . $output );
			return;
		}

		\WP_CLI::line( rtrim( $content ) );
	}

	private function clean( $assoc_args ) {
		$level = strtolower( (string) ( $assoc_args['level'] ?? 'low' ) );

		if ( ! in_array( $level, self::LEVELS, true ) ) {
			\WP_CLI::error( 'Invalid cleanup level. Use low, medium or high.' );
		}

		$older_than = $this->resolve_older_than( $assoc_args );

		\WP_CLI::log( 'Scanning before cleanup...' );
		$result = $this->run_scan( $older_than, false );

		// A second reference pass immediately before changes reduces the chance of
		// deleting an attachment that became referenced during a long scan.
		\WP_CLI::log( 'Revalidating references...' );
		$used = $this->build_reference_graph( false );
		$this->remove_newly_used_attachments( $result, $used );
		$this->remove_newly_referenced_filesystem_items( $result );
		$this->recalculate_levels( $result );

		$selected = $this->get_clean_candidates( $result, $level );

		if ( 0 === $selected['files'] ) {
			\WP_CLI::success( 'Nothing to clean.' );
			return;
		}

		$this->ensure_backup_directory();
		$manifest = $this->load_manifest();
		$run_index = $this->start_manifest_run( $manifest, $level, $older_than );
		$run_id = $manifest['runs'][ $run_index ]['id'];
		$this->save_manifest( $manifest );

		\WP_CLI::log( '' );

		$progress = \WP_CLI\Utils\make_progress_bar( 'Cleaning items', $selected['items_count'] );
		$moved_files = 0;
		$already_backed_up = 0;
		$moved_size = 0;
		$removed_attachments = 0;
		$failed = 0;
		$failures = [];

		foreach ( $result['low']['items'] as $item ) {
			$manifest_item_index = $this->append_pending_manifest_item(
				$manifest,
				$run_index,
				$this->build_attachment_manifest_item( $item )
			);
			$this->save_manifest( $manifest );

			$cleanup = $this->clean_attachment( $item );

			if ( $cleanup['success'] ) {
				$moved_files += $cleanup['files'];
				$already_backed_up += $cleanup['already_backed_up'];
				$moved_size += $cleanup['size'];
				$removed_attachments++;
				$this->complete_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup );
			} else {
				$failed++;
				$failures[] = [
					'item' => '#' . $item['id'] . ' ' . ( $item['relative_path'] ?? '' ),
					'error' => $cleanup['error'],
				];
				$this->fail_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup['error'] );
			}

			$this->save_manifest( $manifest );
			$progress->tick();
		}

		if ( in_array( $level, [ 'medium', 'high' ], true ) ) {
			foreach ( $result['medium']['added_items'] as $item ) {
				$manifest_item_index = $this->append_pending_manifest_item(
					$manifest,
					$run_index,
					$this->build_file_manifest_item( $item, 'medium' )
				);
				$this->save_manifest( $manifest );

				$cleanup = $this->clean_single_file( $item );

				if ( $cleanup['success'] ) {
					$moved_files += $cleanup['files'];
					$already_backed_up += $cleanup['already_backed_up'];
					$moved_size += $cleanup['size'];
					$this->complete_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup );
				} else {
					$failed++;
					$failures[] = [
						'item' => $item['relative_path'],
						'error' => $cleanup['error'],
					];
					$this->fail_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup['error'] );
				}

				$this->save_manifest( $manifest );
				$progress->tick();
			}
		}

		if ( 'high' === $level ) {
			foreach ( $result['high']['added_items'] as $item ) {
				$manifest_item_index = $this->append_pending_manifest_item(
					$manifest,
					$run_index,
					$this->build_file_manifest_item( $item, 'high' )
				);
				$this->save_manifest( $manifest );

				$cleanup = $this->clean_single_file( $item );

				if ( $cleanup['success'] ) {
					$moved_files += $cleanup['files'];
					$already_backed_up += $cleanup['already_backed_up'];
					$moved_size += $cleanup['size'];
					$this->complete_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup );
				} else {
					$failed++;
					$failures[] = [
						'item' => $item['relative_path'],
						'error' => $cleanup['error'],
					];
					$this->fail_manifest_item( $manifest, $run_index, $manifest_item_index, $cleanup['error'] );
				}

				$this->save_manifest( $manifest );
				$progress->tick();
			}
		}

		$progress->finish();
		$this->finish_manifest_run( $manifest, $run_index, $moved_files, $already_backed_up, $moved_size, $removed_attachments, $failed );
		$this->save_manifest( $manifest );

		if ( $failures ) {
			\WP_CLI::log( '' );
			\WP_CLI::log( 'Failures' );
			\WP_CLI\Utils\format_items( 'table', $failures, [ 'item', 'error' ] );
		}

		\WP_CLI::log( '' );
		\WP_CLI::log( 'Summary' );
		\WP_CLI::log( str_repeat( '─', 40 ) );
		\WP_CLI::log( '  Attachments removed  ' . $removed_attachments );
		\WP_CLI::log( '  Files moved          ' . $moved_files );
		\WP_CLI::log( '  Already backed up    ' . $already_backed_up );
		\WP_CLI::log( '  Space quarantined    ' . $this->format_bytes( $moved_size ) );
		\WP_CLI::log( '  Failed               ' . $failed );
		\WP_CLI::log( '  Backup               ' . $this->backup_dir );
		\WP_CLI::log( '  Run                  ' . $run_id );
		\WP_CLI::log( str_repeat( '─', 40 ) );

		if ( $failed > 0 ) {
			\WP_CLI::warning( 'Cleanup completed with failures. No failed item was intentionally overwritten.' );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( 'Cleanup completed.' );
	}

	private function restore( $assoc_args ) {
		if ( ! is_dir( $this->backup_dir ) ) {
			\WP_CLI::error( 'Backup directory does not exist: ' . $this->backup_dir );
		}

		$manifest = $this->load_manifest();
		$attachment_id = isset( $assoc_args['id'] ) ? (int) $assoc_args['id'] : 0;
		$path = isset( $assoc_args['path'] ) ? $this->normalize_relative_path( (string) $assoc_args['path'] ) : '';
		$run_index = $this->resolve_restore_run_index(
			$manifest,
			$assoc_args['run'] ?? '',
			$attachment_id,
			$path
		);
		$run_id = $manifest['runs'][ $run_index ]['id'];
		$item_indexes = [];

		foreach ( $manifest['runs'][ $run_index ]['items'] as $item_index => $item ) {
			if ( 'completed' !== ( $item['status'] ?? '' ) ) {
				continue;
			}

			if ( 'completed' === ( $item['restore_status'] ?? '' ) ) {
				continue;
			}

			if ( $attachment_id && (int) ( $item['attachment_id'] ?? 0 ) !== $attachment_id ) {
				continue;
			}

			if ( '' !== $path && $this->path_key( $item['path'] ?? '' ) !== $this->path_key( $path ) ) {
				continue;
			}

			$item_indexes[] = $item_index;
		}

		if ( empty( $item_indexes ) ) {
			\WP_CLI::success( 'Nothing to restore from the selected cleanup run.' );
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Restoring items', count( $item_indexes ) );
		$files_restored = 0;
		$already_present = 0;
		$attachments_restored = 0;
		$failed = 0;
		$failures = [];

		foreach ( $item_indexes as $item_index ) {
			$item = $manifest['runs'][ $run_index ]['items'][ $item_index ];
			$result = $this->restore_manifest_item( $item );

			if ( $result['success'] ) {
				$files_restored += $result['files'];
				$already_present += $result['already_present'];
				$attachments_restored += $result['attachments'];
				$manifest['runs'][ $run_index ]['items'][ $item_index ]['restore_status'] = 'completed';
				$manifest['runs'][ $run_index ]['items'][ $item_index ]['restored_at'] = current_time( 'c' );
				$manifest['runs'][ $run_index ]['items'][ $item_index ]['restore_files'] = $result['restored'];
			} else {
				$failed++;
				$manifest['runs'][ $run_index ]['items'][ $item_index ]['restore_status'] = 'failed';
				$manifest['runs'][ $run_index ]['items'][ $item_index ]['restore_error'] = $result['error'];
				$failures[] = [
					'item' => $item['path'] ?? '#' . ( $item['attachment_id'] ?? '?' ),
					'error' => $result['error'],
				];
			}

			$this->save_manifest( $manifest );
			$progress->tick();
		}

		$progress->finish();
		$manifest['runs'][ $run_index ]['restore_summary'] = [
			'restored_at' => current_time( 'c' ),
			'attachments_restored' => $attachments_restored,
			'files_restored' => $files_restored,
			'already_present' => $already_present,
			'failed' => $failed,
		];
		$this->save_manifest( $manifest );

		if ( $failures ) {
			\WP_CLI::log( '' );
			\WP_CLI::log( 'Failures' );
			\WP_CLI\Utils\format_items( 'table', $failures, [ 'item', 'error' ] );
		}

		\WP_CLI::log( '' );
		\WP_CLI::log( 'Summary' );
		\WP_CLI::log( str_repeat( '─', 40 ) );
		\WP_CLI::log( '  Attachments restored  ' . $attachments_restored );
		\WP_CLI::log( '  Files restored        ' . $files_restored );
		\WP_CLI::log( '  Already present       ' . $already_present );
		\WP_CLI::log( '  Failed                ' . $failed );
		\WP_CLI::log( '  Run                   ' . $run_id );
		\WP_CLI::log( str_repeat( '─', 40 ) );

		if ( $failed ) {
			\WP_CLI::warning( 'Restore completed with failures.' );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( 'Restore completed.' );
	}

	private function resolve_restore_run_index( $manifest, $requested_run, $attachment_id = 0, $path = '' ) {
		if ( ! empty( $requested_run ) ) {
			foreach ( $manifest['runs'] as $index => $run ) {
				if ( (string) ( $run['id'] ?? '' ) === (string) $requested_run ) {
					return $index;
				}
			}

			\WP_CLI::error( 'Cleanup run not found: ' . $requested_run );
		}

		for ( $index = count( $manifest['runs'] ) - 1; $index >= 0; $index-- ) {
			foreach ( $manifest['runs'][ $index ]['items'] ?? [] as $item ) {
				if ( 'completed' !== ( $item['status'] ?? '' ) || 'completed' === ( $item['restore_status'] ?? '' ) ) {
					continue;
				}

				if ( $attachment_id && (int) ( $item['attachment_id'] ?? 0 ) !== $attachment_id ) {
					continue;
				}

				if ( '' !== $path && $this->path_key( $item['path'] ?? '' ) !== $this->path_key( $path ) ) {
					continue;
				}

				return $index;
			}
		}

		\WP_CLI::error( 'No restorable cleanup run found in the backup manifest.' );
	}
	private function restore_manifest_item( $item ) {
		if ( 'attachment' === ( $item['type'] ?? '' ) ) {
			return $this->restore_attachment_manifest_item( $item );
		}

		return $this->restore_file_manifest_item( $item );
	}

	private function restore_attachment_manifest_item( $item ) {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );

		if ( ! $attachment_id || empty( $item['post'] ) || ! is_array( $item['post'] ) ) {
			return $this->restore_error( 'Attachment snapshot is incomplete.' );
		}

		if ( get_post( $attachment_id ) ) {
			return $this->restore_error( 'Attachment ID #' . $attachment_id . ' is already in use.' );
		}

		$files = $this->restore_item_files( $item );

		if ( ! $files['success'] ) {
			return $files;
		}

		$post = $item['post'];
		$postarr = [
			'import_id' => $attachment_id,
			'post_author' => (int) ( $post['post_author'] ?? 0 ),
			'post_date' => $post['post_date'] ?? '',
			'post_date_gmt' => $post['post_date_gmt'] ?? '',
			'post_content' => $post['post_content'] ?? '',
			'post_content_filtered' => $post['post_content_filtered'] ?? '',
			'post_title' => $post['post_title'] ?? '',
			'post_excerpt' => $post['post_excerpt'] ?? '',
			'post_status' => $post['post_status'] ?? 'inherit',
			'post_type' => 'attachment',
			'comment_status' => $post['comment_status'] ?? 'open',
			'ping_status' => $post['ping_status'] ?? 'closed',
			'post_password' => $post['post_password'] ?? '',
			'post_name' => $post['post_name'] ?? '',
			'to_ping' => $post['to_ping'] ?? '',
			'pinged' => $post['pinged'] ?? '',
			'post_parent' => (int) ( $post['post_parent'] ?? 0 ),
			'menu_order' => (int) ( $post['menu_order'] ?? 0 ),
			'post_mime_type' => $post['post_mime_type'] ?? '',
			'guid' => $post['guid'] ?? '',
		];
		$inserted_id = wp_insert_post( $postarr, true );

		if ( is_wp_error( $inserted_id ) || (int) $inserted_id !== $attachment_id ) {
			if ( ! is_wp_error( $inserted_id ) && $inserted_id ) {
				wp_delete_post( (int) $inserted_id, true );
			}

			$this->rollback_restored_files( $files['restored'] );
			$error = is_wp_error( $inserted_id ) ? $inserted_id->get_error_message() : 'WordPress did not restore the original attachment ID.';
			return $this->restore_error( $error );
		}

		foreach ( (array) ( $item['meta'] ?? [] ) as $meta_key => $values ) {
			foreach ( (array) $values as $value ) {
				add_post_meta( $attachment_id, $meta_key, $value );
			}
		}

		if ( ! get_post_meta( $attachment_id, '_wp_attached_file', true ) && ! empty( $item['path'] ) ) {
			update_post_meta( $attachment_id, '_wp_attached_file', $item['path'] );
		}

		clean_post_cache( $attachment_id );

		return [
			'success' => true,
			'files' => $files['files'],
			'already_present' => $files['already_present'],
			'attachments' => 1,
			'restored' => $files['restored'],
		];
	}

	private function restore_file_manifest_item( $item ) {
		$files = $this->restore_item_files( $item );

		if ( ! $files['success'] ) {
			return $files;
		}

		return [
			'success' => true,
			'files' => $files['files'],
			'already_present' => $files['already_present'],
			'attachments' => 0,
			'restored' => $files['restored'],
		];
	}

	private function restore_item_files( $item ) {
		$moved = $item['moved'] ?? [];

		if ( empty( $moved ) && ! empty( $item['path'] ) ) {
			$moved = [ [ 'path' => $item['path'] ] ];
		}

		$restored = [];
		$files = 0;
		$already_present = 0;

		foreach ( $moved as $move ) {
			$restore = $this->restore_backup_file( $move['path'] ?? '' );

			if ( ! $restore['success'] ) {
				$this->rollback_restored_files( $restored );
				return $this->restore_error( $restore['error'] );
			}

			$restored[] = $restore;
			$files += empty( $restore['already_present'] ) ? 1 : 0;
			$already_present += ! empty( $restore['already_present'] ) ? 1 : 0;
		}

		return [
			'success' => true,
			'files' => $files,
			'already_present' => $already_present,
			'attachments' => 0,
			'restored' => $restored,
		];
	}

	private function restore_backup_file( $relative_path ) {
		$relative_path = $this->normalize_relative_path( $relative_path );

		if ( ! $this->is_year_month_path( $relative_path ) ) {
			return $this->restore_error( 'Refusing to restore a file outside YYYY/MM: ' . $relative_path );
		}

		$backup = $this->absolute_backup_path( $relative_path );
		$target = $this->absolute_upload_path( $relative_path );

		if ( ! is_file( $backup ) ) {
			return $this->restore_error( 'Backup file is missing: ' . $relative_path );
		}

		if ( file_exists( $target ) ) {
			if ( ! is_file( $target ) || ! $this->files_are_identical( $backup, $target ) ) {
				return $this->restore_error( 'Restore collision contains different content: ' . $relative_path );
			}

			return [
				'success' => true,
				'relative_path' => $relative_path,
				'target' => $target,
				'already_present' => true,
			];
		}

		if ( ! is_dir( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
			return $this->restore_error( 'Could not create uploads directory: ' . dirname( $target ) );
		}

		if ( ! @copy( $backup, $target ) ) {
			$error = error_get_last();
			$message = 'Could not restore backup file: ' . $relative_path;

			if ( ! empty( $error['message'] ) ) {
				$message .= ' (' . $error['message'] . ')';
			}

			return $this->restore_error( $message );
		}

		$mtime = @filemtime( $backup );

		if ( false !== $mtime ) {
			@touch( $target, $mtime );
		}

		return [
			'success' => true,
			'relative_path' => $relative_path,
			'target' => $target,
			'already_present' => false,
		];
	}

	private function rollback_restored_files( $restored ) {
		foreach ( array_reverse( $restored ) as $restore ) {
			if ( empty( $restore['already_present'] ) && ! empty( $restore['target'] ) && is_file( $restore['target'] ) ) {
				@unlink( $restore['target'] );
			}
		}
	}

	private function restore_error( $message ) {
		return [
			'success' => false,
			'error' => $message,
			'files' => 0,
			'already_present' => 0,
			'attachments' => 0,
			'restored' => [],
		];
	}

	private function show_references( $attachment_id ) {
		$this->build_attachment_inventory();

		if ( ! isset( $this->attachment_inventory[ $attachment_id ] ) ) {
			\WP_CLI::error( 'Attachment not found or outside the managed YYYY/MM uploads scope.' );
		}

		$this->build_reference_graph( true );
		$item = $this->attachment_inventory[ $attachment_id ];
		$refs = $this->references[ $attachment_id ] ?? [];

		\WP_CLI::log( 'Attachment #' . $attachment_id );
		\WP_CLI::log( $item['main_relative'] );
		\WP_CLI::log( '' );

		if ( empty( $refs ) ) {
			\WP_CLI::log( 'No references found.' );
			return;
		}

		$rows = [];

		foreach ( $refs as $reference ) {
			$rows[] = [
				'Source' => $reference['source'],
				'Location' => $reference['location'],
			];
		}

		\WP_CLI\Utils\format_items( 'table', $rows, [ 'Source', 'Location' ] );
	}

	private function run_scan( $older_than, $show_progress ) {
		$this->build_attachment_inventory( $show_progress );
		$used = $this->build_reference_graph( $show_progress );
		$filesystem = $this->scan_filesystem( $older_than, $show_progress );

		$result = [
			'low' => [
				'items' => [],
				'attachments' => 0,
				'files' => 0,
				'size' => 0,
			],
			'medium' => [
				'added_items' => $filesystem['medium'],
				'attachments' => 0,
				'files' => 0,
				'size' => 0,
			],
			'high' => [
				'added_items' => $filesystem['high'],
				'attachments' => 0,
				'files' => 0,
				'size' => 0,
			],
			'stats' => [
				'total_attachments' => count( $this->attachment_inventory ),
				'used_attachments' => 0,
				'protected_by_age' => 0,
				'broken_attachments' => 0,
				'filesystem_files' => $filesystem['scanned'],
				'filesystem_protected_by_age' => $filesystem['protected_by_age'],
			],
		];

		$protected_ids = array_map(
			'intval',
			(array) apply_filters( 'orphaned_media_protected_attachment_ids', [] )
		);
		$protected_ids = array_fill_keys( $protected_ids, true );

		foreach ( $this->shared_attachment_ids as $attachment_id => $is_shared ) {
			if ( $is_shared ) {
				$protected_ids[ $attachment_id ] = true;
			}
		}

		foreach ( $this->attachment_inventory as $attachment_id => $item ) {
			if ( isset( $used[ $attachment_id ] ) || isset( $protected_ids[ $attachment_id ] ) ) {
				$result['stats']['used_attachments']++;
				continue;
			}

			if ( ! $item['main_exists'] ) {
				$result['stats']['broken_attachments']++;
				continue;
			}

			if ( $item['created_at'] > $older_than['cutoff'] ) {
				$result['stats']['protected_by_age']++;
				continue;
			}

			$result['low']['items'][] = $item;
		}

		$this->recalculate_levels( $result );

		return $result;
	}

	private function recalculate_levels( &$result ) {
		$low_files = 0;
		$low_size = 0;

		foreach ( $result['low']['items'] as $item ) {
			$low_files += $item['existing_files'];
			$low_size += $item['size'];
		}

		$medium_files = 0;
		$medium_size = 0;

		foreach ( $result['medium']['added_items'] as $item ) {
			$medium_files++;
			$medium_size += $item['size'];
		}

		$high_files = 0;
		$high_size = 0;

		foreach ( $result['high']['added_items'] as $item ) {
			$high_files++;
			$high_size += $item['size'];
		}

		$result['low']['attachments'] = count( $result['low']['items'] );
		$result['low']['files'] = $low_files;
		$result['low']['size'] = $low_size;

		$result['medium']['attachments'] = $result['low']['attachments'];
		$result['medium']['files'] = $low_files + $medium_files;
		$result['medium']['size'] = $low_size + $medium_size;
		$result['medium']['added_files'] = $medium_files;
		$result['medium']['added_size'] = $medium_size;

		$result['high']['attachments'] = $result['medium']['attachments'];
		$result['high']['files'] = $result['medium']['files'] + $high_files;
		$result['high']['size'] = $result['medium']['size'] + $high_size;
		$result['high']['added_files'] = $high_files;
		$result['high']['added_size'] = $high_size;
	}

	private function render_scan_result( $result, $older_than ) {
		\WP_CLI::log( '' );
		\WP_CLI::log( 'Scan complete' );
		\WP_CLI::log( str_repeat( '─', 40 ) );
		\WP_CLI::log( 'Scope: uploads/YYYY/MM' );
		\WP_CLI::log( 'Grace period: ' . $older_than['label'] );
		\WP_CLI::log( '' );

		$this->render_level( 'Low', $result['low'] );
		\WP_CLI::log( '' );
		$this->render_level( 'Medium', $result['medium'], 'Low' );
		\WP_CLI::log( '' );
		$this->render_level( 'High', $result['high'], 'Medium' );
		\WP_CLI::log( '' );
		\WP_CLI::log( 'Protected / informational' );
		\WP_CLI::log( '  Used attachments       ' . $result['stats']['used_attachments'] );
		\WP_CLI::log( '  Protected by age       ' . $result['stats']['protected_by_age'] );
		\WP_CLI::log( '  Broken attachments     ' . $result['stats']['broken_attachments'] );
		\WP_CLI::log( '  Filesystem files       ' . $result['stats']['filesystem_files'] );
		\WP_CLI::log( '  Files protected by age ' . $result['stats']['filesystem_protected_by_age'] );
		\WP_CLI::log( str_repeat( '─', 40 ) );
	}

	private function render_level( $label, $level, $previous_label = null ) {
		\WP_CLI::log( $label );

		if ( null === $previous_label ) {
			\WP_CLI::log( '  Attachments  ' . $level['attachments'] );
			\WP_CLI::log( '  Files        ' . $level['files'] );
			\WP_CLI::log( '  Size         ' . $this->format_bytes( $level['size'] ) );
			return;
		}

		$added_files = $level['added_files'] ?? 0;
		$added_size = $level['added_size'] ?? 0;

		\WP_CLI::log( '  Attachments  ' . $level['attachments'] . ' (' . $previous_label . ' + 0)' );
		\WP_CLI::log( '  Files        ' . $level['files'] . ' (' . $previous_label . ' + ' . $added_files . ')' );
		\WP_CLI::log(
			'  Size         ' . $this->format_bytes( $level['size'] ) .
			' (' . $previous_label . ' + ' . $this->format_bytes( $added_size ) . ')'
		);
	}

	private function build_attachment_inventory( $show_progress = false ) {
		global $wpdb;

		$this->attachment_inventory = [];
		$this->path_to_attachment = [];
		$this->attachment_roots = [];
		$this->shared_attachment_ids = [];
		$this->references = [];
		$this->referenced_path_keys = [];

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			FROM {$wpdb->posts}
			WHERE post_type = 'attachment'
				AND post_status <> 'trash'"
		);
		$progress = $show_progress
			? \WP_CLI\Utils\make_progress_bar( 'Indexing attachments', $total )
			: null;
		$last_id = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_parent, post_mime_type, post_date, post_date_gmt
					FROM {$wpdb->posts}
					WHERE post_type = 'attachment'
						AND post_status <> 'trash'
						AND ID > %d
					ORDER BY ID ASC
					LIMIT %d",
					$last_id,
					self::SCAN_BATCH_SIZE
				),
				ARRAY_A
			);

			if ( empty( $rows ) ) {
				break;
			}

			$attachment_ids = array_map( 'intval', array_column( $rows, 'ID' ) );
			$meta = $this->load_attachment_meta_batch( $attachment_ids );

			foreach ( $rows as $row ) {
				$attachment_id = (int) $row['ID'];
				$last_id = max( $last_id, $attachment_id );
				$attachment_meta = $meta[ $attachment_id ] ?? [];
				$main_relative = $this->normalize_relative_path(
					(string) ( $attachment_meta['_wp_attached_file'] ?? '' )
				);

				if ( ! $this->is_year_month_path( $main_relative ) ) {
					$this->tick_progress( $progress );
					continue;
				}

				$metadata = $attachment_meta['_wp_attachment_metadata'] ?? [];
				$metadata = is_array( $metadata ) ? $metadata : [];
				$backup_sizes = $attachment_meta['_wp_attachment_backup_sizes'] ?? [];
				$backup_sizes = is_array( $backup_sizes ) ? $backup_sizes : [];
				$family = $this->collect_attachment_family( $main_relative, $metadata, $backup_sizes );
				$size = 0;
				$existing_files = 0;

				foreach ( $family as $relative_path ) {
					$absolute_path = $this->absolute_upload_path( $relative_path );

					if ( is_file( $absolute_path ) ) {
						$existing_files++;
						$size += (int) filesize( $absolute_path );
					}

					$path_key = $this->path_key( $relative_path );

					if ( isset( $this->path_to_attachment[ $path_key ] ) && $this->path_to_attachment[ $path_key ] !== $attachment_id ) {
						$this->shared_attachment_ids[ $this->path_to_attachment[ $path_key ] ] = true;
						$this->shared_attachment_ids[ $attachment_id ] = true;
					} else {
						$this->path_to_attachment[ $path_key ] = $attachment_id;
					}

					$this->register_attachment_root( $attachment_id, $relative_path );
				}

				$created_at = strtotime( $row['post_date_gmt'] . ' UTC' );

				if ( ! $created_at ) {
					$created_at = strtotime( $row['post_date'] );
				}

				$this->attachment_inventory[ $attachment_id ] = [
					'id' => $attachment_id,
					'post_parent' => (int) $row['post_parent'],
					'mime_type' => (string) $row['post_mime_type'],
					'main_relative' => $main_relative,
					'family' => $family,
					'existing_files' => $existing_files,
					'size' => $size,
					'created_at' => (int) $created_at,
					'main_exists' => is_file( $this->absolute_upload_path( $main_relative ) ),
				];

				$this->tick_progress( $progress );
			}
		} while ( count( $rows ) === self::SCAN_BATCH_SIZE );

		if ( $progress ) {
			$progress->finish();
		}
	}

	private function collect_attachment_family( $main_relative, $metadata, $backup_sizes ) {
		$paths = [ $main_relative ];
		$directory = dirname( $main_relative );
		$directory = '.' === $directory ? '' : $directory;

		if ( ! empty( $metadata['file'] ) ) {
			$paths[] = $this->normalize_relative_path( $metadata['file'] );
		}

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $this->join_relative_path( $directory, $size['file'] );
				}
			}
		}

		foreach ( [ 'original_image', 'source_image', 'thumb' ] as $key ) {
			if ( ! empty( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) ) {
				$paths[] = $this->join_relative_path( $directory, $metadata[ $key ] );
			}
		}

		foreach ( $backup_sizes as $backup ) {
			if ( ! empty( $backup['file'] ) ) {
				$paths[] = $this->join_relative_path( $directory, $backup['file'] );
			}
		}

		$paths = array_values(
			array_unique(
				array_filter(
					array_map( [ $this, 'normalize_relative_path' ], $paths ),
					[ $this, 'is_year_month_path' ]
				)
			)
		);

		return $paths;
	}

	private function register_attachment_root( $attachment_id, $relative_path ) {
		$info = pathinfo( $relative_path );

		if ( empty( $info['filename'] ) || empty( $info['extension'] ) ) {
			return;
		}

		$root = preg_replace( '/-(?:\d+x\d+|scaled|rotated|e\d+)$/i', '', $info['filename'] );
		$key = strtolower(
			$this->normalize_relative_path( $info['dirname'] ) . '|' . $root . '|' . $info['extension']
		);

		if ( ! isset( $this->attachment_roots[ $key ] ) ) {
			$this->attachment_roots[ $key ] = [];
		}

		$this->attachment_roots[ $key ][ $attachment_id ] = true;
	}

	private function build_reference_graph( $show_progress = false ) {
		global $wpdb;

		$used = [];
		$this->references = [];
		$this->referenced_path_keys = [];

		if ( empty( $this->attachment_inventory ) ) {
			$this->build_attachment_inventory( $show_progress );
		}

		$steps = [
			'Core IDs',
			'Post content',
			'Post meta',
			'Options',
			'Term meta',
			'User meta',
			'Comments',
		];

		if ( function_exists( 'acf_get_field' ) ) {
			$steps[] = 'ACF';
		}

		$progress = $show_progress
			? \WP_CLI\Utils\make_progress_bar( 'Scanning references', count( $steps ) )
			: null;

		$this->scan_core_id_references( $used );
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->posts,
			'ID',
			[ 'post_content', 'post_excerpt' ],
			"post_type <> 'revision' AND post_status NOT IN ('trash', 'auto-draft')",
			'post',
			$used
		);
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->postmeta,
			'meta_id',
			[ 'meta_value' ],
			"meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')",
			'postmeta',
			$used,
			'meta_key'
		);
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->options,
			'option_id',
			[ 'option_value' ],
			"option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'",
			'option',
			$used,
			'option_name'
		);
		$this->scan_structured_options( $used );
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->termmeta,
			'meta_id',
			[ 'meta_value' ],
			'1=1',
			'termmeta',
			$used,
			'meta_key'
		);
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->usermeta,
			'umeta_id',
			[ 'meta_value' ],
			'1=1',
			'usermeta',
			$used,
			'meta_key'
		);
		$this->tick_progress( $progress );

		$this->scan_table_text_column(
			$wpdb->comments,
			'comment_ID',
			[ 'comment_content' ],
			"comment_approved <> 'trash'",
			'comment',
			$used
		);
		$this->tick_progress( $progress );

		if ( function_exists( 'acf_get_field' ) ) {
			$this->scan_acf_references( $used );
			$this->tick_progress( $progress );
		}

		$extra_ids = (array) apply_filters( 'orphaned_media_used_attachment_ids', array_keys( $used ) );

		foreach ( $extra_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;

			if ( isset( $this->attachment_inventory[ $attachment_id ] ) ) {
				$this->mark_used( $used, $attachment_id, 'custom', 'filter' );
			}
		}

		if ( $progress ) {
			$progress->finish();
		}

		return $used;
	}

	private function scan_core_id_references( &$used ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT post_id, meta_key, meta_value
			FROM {$wpdb->postmeta}
			WHERE meta_key IN ('_thumbnail_id', '_product_image_gallery')",
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$ids = $this->extract_ids_from_known_value( $row['meta_value'] );

			foreach ( $ids as $attachment_id ) {
				$this->mark_used(
					$used,
					$attachment_id,
					'postmeta:' . $row['meta_key'],
					'post #' . $row['post_id']
				);
			}
		}

		$rows = $wpdb->get_results(
			"SELECT term_id, meta_key, meta_value
			FROM {$wpdb->termmeta}
			WHERE meta_key IN ('thumbnail_id', 'image_id')",
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			foreach ( $this->extract_ids_from_known_value( $row['meta_value'] ) as $attachment_id ) {
				$this->mark_used(
					$used,
					$attachment_id,
					'termmeta:' . $row['meta_key'],
					'term #' . $row['term_id']
				);
			}
		}

		$rows = $wpdb->get_results(
			"SELECT option_name, option_value
			FROM {$wpdb->options}
			WHERE option_name IN ('site_icon', 'woocommerce_placeholder_image')",
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			foreach ( $this->extract_ids_from_known_value( $row['option_value'] ) as $attachment_id ) {
				$this->mark_used( $used, $attachment_id, 'option:' . $row['option_name'], 'wp_options' );
			}
		}
	}

	private function scan_structured_options( &$used ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT option_name, option_value
			FROM {$wpdb->options}
			WHERE option_name LIKE 'theme_mods_%'
				OR option_name LIKE 'widget_%'",
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row['option_value'] );
			$this->scan_structured_value_for_known_ids(
				$value,
				$used,
				'option:' . $row['option_name'],
				'wp_options'
			);
		}
	}

	private function scan_structured_value_for_known_ids( $value, &$used, $source, $location, $parent_key = '' ) {
		$known_keys = [
			'attachment_id',
			'image_id',
			'thumbnail_id',
			'custom_logo',
			'site_icon',
		];

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$key = strtolower( (string) $key );

				if ( in_array( $key, $known_keys, true ) && is_numeric( $child ) ) {
					$this->mark_used( $used, (int) $child, $source, $location . ':' . $key );
				}

				$this->scan_structured_value_for_known_ids( $child, $used, $source, $location, $key );
			}
			return;
		}

		if ( is_object( $value ) ) {
			$this->scan_structured_value_for_known_ids( (array) $value, $used, $source, $location, $parent_key );
		}
	}

	private function scan_table_text_column( $table, $id_column, $text_columns, $where, $source, &$used, $label_column = null ) {
		global $wpdb;

		$last_id = 0;
		$columns = array_merge( [ $id_column ], $text_columns );

		if ( $label_column ) {
			$columns[] = $label_column;
		}

		$columns_sql = implode( ', ', array_map( [ $this, 'quote_identifier' ], array_unique( $columns ) ) );
		$id_sql = $this->quote_identifier( $id_column );

		do {
			$sql = $wpdb->prepare(
				"SELECT {$columns_sql}
				FROM {$table}
				WHERE {$where}
					AND {$id_sql} > %d
				ORDER BY {$id_sql} ASC
				LIMIT %d",
				$last_id,
				self::SCAN_BATCH_SIZE
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			foreach ( $rows as $row ) {
				$last_id = max( $last_id, (int) $row[ $id_column ] );
				$location = $label_column && isset( $row[ $label_column ] )
					? $row[ $label_column ] . ' #' . $row[ $id_column ]
					: '#' . $row[ $id_column ];

				foreach ( $text_columns as $column ) {
					$this->scan_text_for_references(
						(string) $row[ $column ],
						$used,
						$source,
						$location
					);
				}
			}
		} while ( count( $rows ) === self::SCAN_BATCH_SIZE );
	}

	private function scan_text_for_references( $text, &$used, $source, $location ) {
		if ( '' === $text ) {
			return;
		}

		$text = str_replace( '\\/', '/', $text );
		$this->scan_core_block_references( $text, $used, $source, $location );

		$patterns = [
			'/\bwp-image-(\d+)\b/i',
			'/\battachment[_-](\d+)\b/i',
			'/data-attachment-id=["\'](\d+)["\']/i',
		];

		foreach ( $patterns as $pattern ) {
			if ( preg_match_all( $pattern, $text, $matches ) ) {
				foreach ( $matches[1] as $attachment_id ) {
					$this->mark_used( $used, (int) $attachment_id, $source, $location );
				}
			}
		}

		if ( false !== stripos( $text, '[gallery' ) && preg_match_all( '/' . get_shortcode_regex( [ 'gallery' ] ) . '/i', $text, $gallery_matches ) ) {
			foreach ( $gallery_matches[3] as $attributes ) {
				$atts = shortcode_parse_atts( $attributes );
				foreach ( [ 'ids', 'include' ] as $key ) {
					if ( ! isset( $atts[ $key ] ) ) {
						continue;
					}

					foreach ( wp_parse_id_list( $atts[ $key ] ) as $attachment_id ) {
						$this->mark_used( $used, $attachment_id, $source, $location );
					}
				}
			}
		}

		foreach ( $this->extract_managed_paths_from_text( $text ) as $relative_path ) {
			$key = $this->path_key( $relative_path );
			$this->referenced_path_keys[ $key ] = true;

			if ( isset( $this->path_to_attachment[ $key ] ) ) {
				$this->mark_used( $used, $this->path_to_attachment[ $key ], $source, $location );
			}
		}
	}

	private function scan_core_block_references( $text, &$used, $source, $location ) {
		if ( false === strpos( $text, '<!-- wp:' ) || ! function_exists( 'parse_blocks' ) ) {
			return;
		}

		$blocks = parse_blocks( $text );
		$this->walk_core_media_blocks( $blocks, $used, $source, $location );
	}

	private function walk_core_media_blocks( $blocks, &$used, $source, $location ) {
		$media_blocks = [
			'core/image' => [ 'id' ],
			'core/file' => [ 'id' ],
			'core/audio' => [ 'id' ],
			'core/video' => [ 'id' ],
			'core/cover' => [ 'id' ],
			'core/media-text' => [ 'mediaId' ],
			'core/playlist-track' => [ 'id' ],
		];

		foreach ( $blocks as $block ) {
			$block_name = $block['blockName'] ?? '';
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];

			if ( isset( $media_blocks[ $block_name ] ) ) {
				foreach ( $media_blocks[ $block_name ] as $attribute ) {
					if ( ! empty( $attrs[ $attribute ] ) && is_numeric( $attrs[ $attribute ] ) ) {
						$this->mark_used(
							$used,
							(int) $attrs[ $attribute ],
							'block:' . $block_name,
							$location
						);
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->walk_core_media_blocks( $block['innerBlocks'], $used, $source, $location );
			}
		}
	}

	private function scan_acf_references( &$used ) {
		global $wpdb;

		$field_type_cache = [];

		$this->scan_acf_meta_table(
			$wpdb->postmeta,
			'meta_id',
			'post_id',
			$field_type_cache,
			'post',
			$used
		);
		$this->scan_acf_meta_table(
			$wpdb->termmeta,
			'meta_id',
			'term_id',
			$field_type_cache,
			'term',
			$used
		);
		$this->scan_acf_meta_table(
			$wpdb->usermeta,
			'umeta_id',
			'user_id',
			$field_type_cache,
			'user',
			$used
		);
		$this->scan_acf_options( $field_type_cache, $used );
	}

	private function scan_acf_meta_table( $table, $meta_id_column, $object_id_column, &$field_type_cache, $source, &$used ) {
		global $wpdb;

		$last_id = 0;

		do {
			$sql = $wpdb->prepare(
				"SELECT refs.{$meta_id_column} AS ref_id,
					refs.{$object_id_column} AS object_id,
					refs.meta_key AS ref_key,
					refs.meta_value AS field_key,
					vals.meta_value AS field_value
				FROM {$table} refs
				INNER JOIN {$table} vals
					ON vals.{$object_id_column} = refs.{$object_id_column}
					AND refs.meta_key = CONCAT('_', vals.meta_key)
				WHERE refs.{$meta_id_column} > %d
					AND refs.meta_value LIKE 'field_%%'
				ORDER BY refs.{$meta_id_column} ASC
				LIMIT %d",
				$last_id,
				self::SCAN_BATCH_SIZE
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			foreach ( $rows as $row ) {
				$last_id = max( $last_id, (int) $row['ref_id'] );
				$field_type = $this->get_acf_field_type( $row['field_key'], $field_type_cache );

				if ( ! in_array( $field_type, [ 'image', 'gallery', 'file' ], true ) ) {
					continue;
				}

				foreach ( $this->extract_ids_from_known_value( $row['field_value'] ) as $attachment_id ) {
					$this->mark_used(
						$used,
						$attachment_id,
						'acf:' . $field_type,
						$source . ' #' . $row['object_id'] . ' / ' . ltrim( $row['ref_key'], '_' )
					);
				}
			}
		} while ( count( $rows ) === self::SCAN_BATCH_SIZE );
	}

	private function scan_acf_options( &$field_type_cache, &$used ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT refs.option_name AS ref_name,
				refs.option_value AS field_key,
				vals.option_value AS field_value
			FROM {$wpdb->options} refs
			INNER JOIN {$wpdb->options} vals
				ON refs.option_name = CONCAT('_', vals.option_name)
			WHERE refs.option_value LIKE 'field_%'",
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$field_type = $this->get_acf_field_type( $row['field_key'], $field_type_cache );

			if ( ! in_array( $field_type, [ 'image', 'gallery', 'file' ], true ) ) {
				continue;
			}

			foreach ( $this->extract_ids_from_known_value( $row['field_value'] ) as $attachment_id ) {
				$this->mark_used(
					$used,
					$attachment_id,
					'acf:' . $field_type,
					'option / ' . ltrim( $row['ref_name'], '_' )
				);
			}
		}
	}

	private function get_acf_field_type( $field_key, &$cache ) {
		if ( isset( $cache[ $field_key ] ) ) {
			return $cache[ $field_key ];
		}

		$field = acf_get_field( $field_key );
		$cache[ $field_key ] = is_array( $field ) && ! empty( $field['type'] )
			? $field['type']
			: '';

		return $cache[ $field_key ];
	}

	private function extract_ids_from_known_value( $value ) {
		$value = maybe_unserialize( $value );
		$ids = [];
		$this->collect_numeric_ids( $value, $ids );

		return array_values( array_unique( $ids ) );
	}

	private function collect_numeric_ids( $value, &$ids ) {
		if ( is_numeric( $value ) ) {
			$attachment_id = (int) $value;

			if ( isset( $this->attachment_inventory[ $attachment_id ] ) ) {
				$ids[] = $attachment_id;
			}
			return;
		}

		if ( is_string( $value ) && false !== strpos( $value, ',' ) ) {
			foreach ( explode( ',', $value ) as $part ) {
				if ( is_numeric( trim( $part ) ) ) {
					$attachment_id = (int) trim( $part );

					if ( isset( $this->attachment_inventory[ $attachment_id ] ) ) {
						$ids[] = $attachment_id;
					}
				}
			}
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				$this->collect_numeric_ids( $child, $ids );
			}
		}
	}

	private function mark_used( &$used, $attachment_id, $source, $location ) {
		$attachment_id = (int) $attachment_id;

		if ( ! isset( $this->attachment_inventory[ $attachment_id ] ) ) {
			return;
		}

		$used[ $attachment_id ] = true;

		if ( ! isset( $this->references[ $attachment_id ] ) ) {
			$this->references[ $attachment_id ] = [];
		}

		$key = $source . '|' . $location;
		$this->references[ $attachment_id ][ $key ] = [
			'source' => $source,
			'location' => $location,
		];

		if ( count( $this->references[ $attachment_id ] ) > 20 ) {
			$this->references[ $attachment_id ] = array_slice(
				$this->references[ $attachment_id ],
				0,
				20,
				true
			);
		}
	}

	private function load_attachment_meta_batch( $attachment_ids ) {
		global $wpdb;

		if ( empty( $attachment_ids ) ) {
			return [];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $attachment_ids ), '%d' ) );
		$sql = $wpdb->prepare(
			"SELECT post_id, meta_key, meta_value
			FROM {$wpdb->postmeta}
			WHERE post_id IN ({$placeholders})
				AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')",
			...$attachment_ids
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$meta = [];

		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$meta[ $post_id ][ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] );
		}

		return $meta;
	}

	private function extract_managed_paths_from_text( $text ) {
		$normalized_text = str_replace( '\\/', '/', (string) $text );
		$variants = [
			$normalized_text,
			html_entity_decode( $normalized_text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			rawurldecode( $normalized_text ),
		];
		$paths = [];
		$pattern = '~(?<!\d)(\d{4}/(?:0[1-9]|1[0-2])/[^\s"\'<>?#\)\]\},]+)~i';

		foreach ( array_unique( $variants ) as $variant ) {
			if ( ! preg_match_all( $pattern, $variant, $matches ) ) {
				continue;
			}

			foreach ( $matches[1] as $candidate ) {
				$candidate = rawurldecode( $candidate );
				$candidate = rtrim( $candidate, ".,;:!" );
				$relative_path = $this->normalize_relative_path( $candidate );

				if ( ! $this->is_year_month_path( $relative_path ) ) {
					continue;
				}

				$filetype = wp_check_filetype( wp_basename( $relative_path ) );

				if ( empty( $filetype['type'] ) ) {
					continue;
				}

				$paths[ $this->path_key( $relative_path ) ] = $relative_path;
			}
		}

		return array_values( $paths );
	}

	private function resolve_scan_format( $assoc_args ) {
		$format = strtolower( trim( (string) ( $assoc_args['format'] ?? 'table' ) ) );

		if ( ! in_array( $format, self::EXPORT_FORMATS, true ) ) {
			\WP_CLI::error( 'Invalid --format. Use table, json, csv or markdown.' );
		}

		return $format;
	}

	private function build_scan_report( $result, $older_than ) {
		$candidates = [];

		foreach ( $result['low']['items'] as $item ) {
			$candidates[] = [
				'level' => 'low',
				'attachment_id' => $item['id'],
				'path' => $item['main_relative'],
				'mime_type' => $item['mime_type'],
				'files' => $item['existing_files'],
				'size_bytes' => $item['size'],
				'size' => $this->format_bytes( $item['size'] ),
				'reason' => 'unused_attachment',
			];
		}

		foreach ( [ 'medium', 'high' ] as $level ) {
			foreach ( $result[ $level ]['added_items'] as $item ) {
				$filetype = wp_check_filetype( wp_basename( $item['relative_path'] ) );
				$candidates[] = [
					'level' => $level,
					'attachment_id' => $item['attachment_id'] ?: null,
					'path' => $item['relative_path'],
					'mime_type' => $filetype['type'] ?? '',
					'files' => 1,
					'size_bytes' => $item['size'],
					'size' => $this->format_bytes( $item['size'] ),
					'reason' => $item['reason'],
				];
			}
		}

		return [
			'generated_at' => current_time( 'c' ),
			'site_url' => home_url( '/' ),
			'scope' => 'uploads/YYYY/MM',
			'grace_period' => $older_than['label'],
			'summary' => [
				'low' => [
					'attachments' => $result['low']['attachments'],
					'files' => $result['low']['files'],
					'size_bytes' => $result['low']['size'],
					'size' => $this->format_bytes( $result['low']['size'] ),
				],
				'medium' => [
					'attachments' => $result['medium']['attachments'],
					'files' => $result['medium']['files'],
					'size_bytes' => $result['medium']['size'],
					'size' => $this->format_bytes( $result['medium']['size'] ),
					'added_files' => $result['medium']['added_files'],
					'added_size_bytes' => $result['medium']['added_size'],
					'added_size' => $this->format_bytes( $result['medium']['added_size'] ),
				],
				'high' => [
					'attachments' => $result['high']['attachments'],
					'files' => $result['high']['files'],
					'size_bytes' => $result['high']['size'],
					'size' => $this->format_bytes( $result['high']['size'] ),
					'added_files' => $result['high']['added_files'],
					'added_size_bytes' => $result['high']['added_size'],
					'added_size' => $this->format_bytes( $result['high']['added_size'] ),
				],
			],
			'stats' => $result['stats'],
			'candidates' => $candidates,
		];
	}

	private function render_scan_export( $result, $older_than, $format ) {
		$report = $this->build_scan_report( $result, $older_than );

		if ( 'json' === $format ) {
			$json = wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

			if ( false === $json ) {
				\WP_CLI::error( 'Could not encode scan report as JSON.' );
			}

			return $json . PHP_EOL;
		}

		if ( 'csv' === $format ) {
			return $this->render_scan_csv( $report );
		}

		return $this->render_scan_markdown( $report );
	}

	private function render_scan_csv( $report ) {
		$stream = fopen( 'php://temp', 'r+' );
		fputcsv( $stream, [ 'level', 'attachment_id', 'path', 'mime_type', 'files', 'size_bytes', 'size', 'reason' ], ',', '"', '\\' );

		foreach ( $report['candidates'] as $candidate ) {
			fputcsv(
				$stream,
				[
					$candidate['level'],
					$candidate['attachment_id'],
					$candidate['path'],
					$candidate['mime_type'],
					$candidate['files'],
					$candidate['size_bytes'],
					$candidate['size'],
					$candidate['reason'],
				],
				',',
				'"',
				'\\'
			);
		}

		rewind( $stream );
		$content = stream_get_contents( $stream );
		fclose( $stream );

		return $content;
	}

	private function render_scan_markdown( $report ) {
		$lines = [
			'# Orphaned Media Scan',
			'',
			'- Site: ' . $report['site_url'],
			'- Generated: ' . $report['generated_at'],
			'- Scope: `' . $report['scope'] . '`',
			'- Grace period: `' . $report['grace_period'] . '`',
			'',
			'## Summary',
			'',
			'| Level | Attachments | Files | Size | Difference |',
			'| --- | ---: | ---: | ---: | --- |',
			'| Low | ' . $report['summary']['low']['attachments'] . ' | ' . $report['summary']['low']['files'] . ' | ' . $report['summary']['low']['size'] . ' | — |',
			'| Medium | ' . $report['summary']['medium']['attachments'] . ' | ' . $report['summary']['medium']['files'] . ' | ' . $report['summary']['medium']['size'] . ' | Low + ' . $report['summary']['medium']['added_files'] . ' files / ' . $report['summary']['medium']['added_size'] . ' |',
			'| High | ' . $report['summary']['high']['attachments'] . ' | ' . $report['summary']['high']['files'] . ' | ' . $report['summary']['high']['size'] . ' | Medium + ' . $report['summary']['high']['added_files'] . ' files / ' . $report['summary']['high']['added_size'] . ' |',
			'',
			'## Informational',
			'',
			'- Used attachments: ' . $report['stats']['used_attachments'],
			'- Protected by age: ' . $report['stats']['protected_by_age'],
			'- Broken attachments: ' . $report['stats']['broken_attachments'],
			'- Filesystem files: ' . $report['stats']['filesystem_files'],
			'- Files protected by age: ' . $report['stats']['filesystem_protected_by_age'],
			'',
			'## Candidates',
			'',
			'| Level | Attachment | Path | MIME type | Files | Size | Reason |',
			'| --- | ---: | --- | --- | ---: | ---: | --- |',
		];

		if ( empty( $report['candidates'] ) ) {
			$lines[] = '| — | — | No cleanup candidates | — | 0 | 0 B | — |';
		} else {
			foreach ( $report['candidates'] as $candidate ) {
				$lines[] = '| ' . ucfirst( $candidate['level'] ) .
					' | ' . ( $candidate['attachment_id'] ?: '—' ) .
					' | `' . $this->escape_markdown_table( $candidate['path'] ) . '`' .
					' | ' . $this->escape_markdown_table( $candidate['mime_type'] ?: '—' ) .
					' | ' . $candidate['files'] .
					' | ' . $candidate['size'] .
					' | ' . $this->escape_markdown_table( $candidate['reason'] ) . ' |';
			}
		}

		return implode( PHP_EOL, $lines ) . PHP_EOL;
	}

	private function escape_markdown_table( $value ) {
		return str_replace( '|', '\\|', (string) $value );
	}

	private function write_scan_export( $output, $content ) {
		$output = wp_normalize_path( $output );
		$directory = dirname( $output );

		if ( '.' !== $directory && ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			\WP_CLI::error( 'Could not create report directory: ' . $directory );
		}

		if ( false === file_put_contents( $output, $content ) ) {
			\WP_CLI::error( 'Could not write scan report: ' . $output );
		}
	}

	private function scan_filesystem( $older_than, $show_progress = false ) {
		$files = $this->get_year_month_files();
		$medium = [];
		$high = [];
		$protected_paths = $this->get_protected_path_keys();
		$protected_by_age = 0;
		$progress = $show_progress
			? \WP_CLI\Utils\make_progress_bar( 'Scanning uploads', count( $files ) )
			: null;

		foreach ( $files as $relative_path ) {
			$key = $this->path_key( $relative_path );

			if ( isset( $this->path_to_attachment[ $key ] ) || isset( $protected_paths[ $key ] ) || isset( $this->referenced_path_keys[ $key ] ) ) {
				$this->tick_progress( $progress );
				continue;
			}

			$absolute_path = $this->absolute_upload_path( $relative_path );
			$mtime = is_file( $absolute_path ) ? (int) filemtime( $absolute_path ) : 0;

			if ( $mtime > $older_than['cutoff'] ) {
				$protected_by_age++;
				$this->tick_progress( $progress );
				continue;
			}

			$size = is_file( $absolute_path ) ? (int) filesize( $absolute_path ) : 0;
			$parent_attachment_id = $this->find_derivative_parent_attachment( $relative_path );
			$item = [
				'relative_path' => $relative_path,
				'size' => $size,
				'attachment_id' => $parent_attachment_id,
			];

			if ( $parent_attachment_id ) {
				$item['reason'] = 'untracked_generated_derivative';
				$medium[] = $item;
			} else {
				$item['reason'] = 'unregistered_filesystem_upload';
				$high[] = $item;
			}

			$this->tick_progress( $progress );
		}

		if ( $progress ) {
			$progress->finish();
		}

		return [
			'scanned' => count( $files ),
			'protected_by_age' => $protected_by_age,
			'medium' => $medium,
			'high' => $high,
		];
	}

	private function get_year_month_files() {
		$files = [];
		$year_entries = @scandir( $this->basedir );

		if ( ! is_array( $year_entries ) ) {
			return $files;
		}

		foreach ( $year_entries as $year ) {
			if ( ! preg_match( '/^\d{4}$/', $year ) ) {
				continue;
			}

			$year_path = $this->basedir . DIRECTORY_SEPARATOR . $year;

			if ( ! is_dir( $year_path ) ) {
				continue;
			}

			$month_entries = @scandir( $year_path );

			if ( ! is_array( $month_entries ) ) {
				continue;
			}

			foreach ( $month_entries as $month ) {
				if ( ! preg_match( '/^(?:0[1-9]|1[0-2])$/', $month ) ) {
					continue;
				}

				$month_path = $year_path . DIRECTORY_SEPARATOR . $month;

				if ( ! is_dir( $month_path ) ) {
					continue;
				}

				$month_files = @scandir( $month_path );

				if ( ! is_array( $month_files ) ) {
					continue;
				}

				foreach ( $month_files as $filename ) {
					$absolute_path = $month_path . DIRECTORY_SEPARATOR . $filename;

					if ( ! is_file( $absolute_path ) ) {
						continue;
					}

					$filetype = wp_check_filetype( $filename );

					if ( empty( $filetype['type'] ) ) {
						continue;
					}

					$files[] = $year . '/' . $month . '/' . $filename;
				}
			}
		}

		sort( $files, SORT_NATURAL | SORT_FLAG_CASE );

		return $files;
	}

	private function find_derivative_parent_attachment( $relative_path ) {
		$info = pathinfo( $relative_path );

		if ( empty( $info['filename'] ) || empty( $info['extension'] ) ) {
			return 0;
		}

		if ( ! preg_match( '/^(.+)-\d+x\d+$/', $info['filename'], $matches ) ) {
			return 0;
		}

		$key = strtolower(
			$this->normalize_relative_path( $info['dirname'] ) . '|' . $matches[1] . '|' . $info['extension']
		);

		if ( empty( $this->attachment_roots[ $key ] ) ) {
			return 0;
		}

		$attachment_ids = array_keys( $this->attachment_roots[ $key ] );

		return 1 === count( $attachment_ids ) ? (int) $attachment_ids[0] : 0;
	}

	private function get_protected_path_keys() {
		$paths = (array) apply_filters( 'orphaned_media_protected_paths', [] );
		$keys = [];

		foreach ( $paths as $path ) {
			$relative = $this->normalize_relative_path( (string) $path );

			if ( $this->is_year_month_path( $relative ) ) {
				$keys[ $this->path_key( $relative ) ] = true;
			}
		}

		return $keys;
	}

	private function remove_newly_referenced_filesystem_items( &$result ) {
		foreach ( [ 'medium', 'high' ] as $level ) {
			$result[ $level ]['added_items'] = array_values(
				array_filter(
					$result[ $level ]['added_items'],
					function ( $item ) {
						return ! isset( $this->referenced_path_keys[ $this->path_key( $item['relative_path'] ) ] );
					}
				)
			);
		}
	}

	private function remove_newly_used_attachments( &$result, $used ) {
		$result['low']['items'] = array_values(
			array_filter(
				$result['low']['items'],
				function ( $item ) use ( $used ) {
					return ! isset( $used[ $item['id'] ] );
				}
			)
		);
	}

	private function get_clean_candidates( $result, $level ) {
		$files = $result['low']['files'];
		$size = $result['low']['size'];
		$items_count = count( $result['low']['items'] );

		if ( in_array( $level, [ 'medium', 'high' ], true ) ) {
			$files += $result['medium']['added_files'];
			$size += $result['medium']['added_size'];
			$items_count += count( $result['medium']['added_items'] );
		}

		if ( 'high' === $level ) {
			$files += $result['high']['added_files'];
			$size += $result['high']['added_size'];
			$items_count += count( $result['high']['added_items'] );
		}

		return [
			'attachments' => $result['low']['attachments'],
			'files' => $files,
			'size' => $size,
			'items_count' => $items_count,
		];
	}

	private function clean_attachment( $item ) {
		$attachment_id = $item['id'];
		$post = get_post( $attachment_id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return $this->cleanup_error( 'Attachment no longer exists.' );
		}

		$moved = [];
		$moved_files = 0;
		$already_backed_up = 0;
		$moved_size = 0;

		foreach ( $item['family'] as $relative_path ) {
			$source = $this->absolute_upload_path( $relative_path );

			if ( ! is_file( $source ) ) {
				continue;
			}

			$move = $this->move_to_backup( $relative_path );

			if ( ! $move['success'] ) {
				$this->rollback_moved_files( $moved );
				return $this->cleanup_error( $move['error'] );
			}

			$moved[] = $move;
			$moved_files += empty( $move['already_backed_up'] ) ? 1 : 0;
			$already_backed_up += ! empty( $move['already_backed_up'] ) ? 1 : 0;
			$moved_size += $move['size'];
		}

		$deleted = wp_delete_attachment( $attachment_id, true );

		if ( ! $deleted || get_post( $attachment_id ) ) {
			$this->rollback_moved_files( $moved );
			return $this->cleanup_error( 'WordPress could not delete attachment #' . $attachment_id . '.' );
		}

		return [
			'success' => true,
			'files' => $moved_files,
			'already_backed_up' => $already_backed_up,
			'size' => $moved_size,
			'moved' => $moved,
		];
	}

	private function clean_single_file( $item ) {
		$move = $this->move_to_backup( $item['relative_path'] );

		if ( ! $move['success'] ) {
			return $this->cleanup_error( $move['error'] );
		}

		return [
			'success' => true,
			'files' => empty( $move['already_backed_up'] ) ? 1 : 0,
			'already_backed_up' => ! empty( $move['already_backed_up'] ) ? 1 : 0,
			'size' => $move['size'],
			'moved' => [ $move ],
		];
	}

	private function move_to_backup( $relative_path ) {
		$relative_path = $this->normalize_relative_path( $relative_path );

		if ( ! $this->is_year_month_path( $relative_path ) ) {
			return $this->cleanup_error( 'Refusing to move a file outside YYYY/MM: ' . $relative_path );
		}

		$source = $this->absolute_upload_path( $relative_path );
		$target = $this->absolute_backup_path( $relative_path );
		$target_dir = dirname( $target );

		if ( ! is_file( $source ) ) {
			return $this->cleanup_error( 'Source file no longer exists: ' . $relative_path );
		}

		if ( ! is_readable( $source ) ) {
			return $this->cleanup_error( 'Source file is not readable: ' . $relative_path );
		}

		if ( file_exists( $target ) ) {
			if ( ! is_file( $target ) ) {
				return $this->cleanup_error( 'Backup collision is not a file: ' . $relative_path );
			}

			if ( ! $this->files_are_identical( $source, $target ) ) {
				return $this->cleanup_error( 'Backup collision contains different content: ' . $relative_path );
			}

			$size = (int) filesize( $source );

			if ( ! @unlink( $source ) ) {
				$unlink_error = error_get_last();
				$error = 'File is already backed up, but source could not be removed: ' . $relative_path;

				if ( ! empty( $unlink_error['message'] ) ) {
					$error .= ' (' . $unlink_error['message'] . ')';
				}

				return $this->cleanup_error( $error );
			}

			return [
				'success' => true,
				'relative_path' => $relative_path,
				'source' => $source,
				'target' => $target,
				'size' => $size,
				'already_backed_up' => true,
			];
		}

		if ( ! is_dir( $target_dir ) && ! wp_mkdir_p( $target_dir ) ) {
			return $this->cleanup_error( 'Could not create backup directory: ' . $target_dir );
		}

		if ( ! is_writable( $target_dir ) ) {
			return $this->cleanup_error( 'Backup directory is not writable: ' . $target_dir );
		}

		$size = (int) filesize( $source );
		$mtime = @filemtime( $source );

		clearstatcache( true, $source );
		clearstatcache( true, $target );

		if ( @rename( $source, $target ) ) {
			return [
				'success' => true,
				'relative_path' => $relative_path,
				'source' => $source,
				'target' => $target,
				'size' => $size,
				'already_backed_up' => false,
			];
		}

		$rename_error = error_get_last();

		if ( ! @copy( $source, $target ) ) {
			$copy_error = error_get_last();
			$error = 'Could not move file to backup: ' . $relative_path;

			if ( ! empty( $copy_error['message'] ) ) {
				$error .= ' (' . $copy_error['message'] . ')';
			} elseif ( ! empty( $rename_error['message'] ) ) {
				$error .= ' (' . $rename_error['message'] . ')';
			}

			return $this->cleanup_error( $error );
		}

		if ( false !== $mtime ) {
			@touch( $target, $mtime );
		}

		if ( ! @unlink( $source ) ) {
			$unlink_error = error_get_last();
			@unlink( $target );

			$error = 'Copied file but could not remove source: ' . $relative_path;

			if ( ! empty( $unlink_error['message'] ) ) {
				$error .= ' (' . $unlink_error['message'] . ')';
			}

			return $this->cleanup_error( $error );
		}

		return [
			'success' => true,
			'relative_path' => $relative_path,
			'source' => $source,
			'target' => $target,
			'size' => $size,
			'already_backed_up' => false,
		];
	}

	private function files_are_identical( $source, $target ) {
		$source_size = @filesize( $source );
		$target_size = @filesize( $target );

		if ( false === $source_size || false === $target_size || $source_size !== $target_size ) {
			return false;
		}

		$source_hash = @hash_file( 'sha256', $source );
		$target_hash = @hash_file( 'sha256', $target );

		return false !== $source_hash && false !== $target_hash && hash_equals( $source_hash, $target_hash );
	}

	private function rollback_moved_files( $moves ) {
		foreach ( array_reverse( $moves ) as $move ) {
			if ( empty( $move['target'] ) || empty( $move['source'] ) || ! is_file( $move['target'] ) ) {
				continue;
			}

			wp_mkdir_p( dirname( $move['source'] ) );

			if ( ! empty( $move['already_backed_up'] ) ) {
				@copy( $move['target'], $move['source'] );
				continue;
			}

			@rename( $move['target'], $move['source'] );
		}
	}

	private function cleanup_error( $message ) {
		return [
			'success' => false,
			'error' => $message,
			'files' => 0,
			'already_backed_up' => 0,
			'size' => 0,
		];
	}

	private function ensure_backup_directory() {
		if ( is_dir( $this->backup_dir ) ) {
			if ( ! is_writable( $this->backup_dir ) ) {
				\WP_CLI::error( 'Backup directory is not writable: ' . $this->backup_dir );
			}
			return;
		}

		if ( ! wp_mkdir_p( $this->backup_dir ) ) {
			\WP_CLI::error( 'Could not create backup directory: ' . $this->backup_dir );
		}
	}

	private function load_manifest() {
		$file = $this->backup_dir . DIRECTORY_SEPARATOR . self::MANIFEST_FILENAME;

		if ( ! is_file( $file ) ) {
			return [
				'version' => 2,
				'runs' => [],
			];
		}

		$data = json_decode( (string) file_get_contents( $file ), true );

		if ( ! is_array( $data ) || ! isset( $data['runs'] ) || ! is_array( $data['runs'] ) ) {
			\WP_CLI::error( 'Backup manifest is invalid: ' . $file );
		}

		return $data;
	}

	private function start_manifest_run( &$manifest, $level, $older_than ) {
		$manifest['runs'][] = [
			'id' => gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ),
			'package_version' => self::VERSION,
			'started_at' => current_time( 'c' ),
			'completed_at' => null,
			'level' => $level,
			'older_than' => $older_than['label'],
			'site_url' => home_url( '/' ),
			'items' => [],
			'summary' => null,
		];

		return array_key_last( $manifest['runs'] );
	}

	private function append_pending_manifest_item( &$manifest, $run_index, $item ) {
		$item['status'] = 'pending';
		$item['processed_at'] = current_time( 'c' );
		$manifest['runs'][ $run_index ]['items'][] = $item;

		return array_key_last( $manifest['runs'][ $run_index ]['items'] );
	}

	private function complete_manifest_item( &$manifest, $run_index, $item_index, $cleanup ) {
		$manifest['runs'][ $run_index ]['items'][ $item_index ]['status'] = 'completed';
		$manifest['runs'][ $run_index ]['items'][ $item_index ]['moved'] = array_map(
			function ( $move ) {
				return [
					'path' => $move['relative_path'],
					'size' => $move['size'],
					'already_backed_up' => ! empty( $move['already_backed_up'] ),
				];
			},
			$cleanup['moved']
		);
	}

	private function fail_manifest_item( &$manifest, $run_index, $item_index, $error ) {
		$manifest['runs'][ $run_index ]['items'][ $item_index ]['status'] = 'failed';
		$manifest['runs'][ $run_index ]['items'][ $item_index ]['error'] = $error;
	}

	private function finish_manifest_run( &$manifest, $run_index, $files, $already_backed_up, $size, $attachments, $failed ) {
		$manifest['runs'][ $run_index ]['completed_at'] = current_time( 'c' );
		$manifest['runs'][ $run_index ]['summary'] = [
			'attachments_removed' => $attachments,
			'files_moved' => $files,
			'already_backed_up' => $already_backed_up,
			'size' => $size,
			'failed' => $failed,
		];
	}

	private function build_attachment_manifest_item( $item ) {
		$post = get_post( $item['id'] );

		return [
			'type' => 'attachment',
			'level' => 'low',
			'reason' => 'unused_attachment',
			'attachment_id' => $item['id'],
			'path' => $item['main_relative'],
			'post' => $post ? get_object_vars( $post ) : null,
			'meta' => get_post_meta( $item['id'] ),
		];
	}

	private function build_file_manifest_item( $item, $level ) {
		return [
			'type' => 'file',
			'level' => $level,
			'reason' => $item['reason'],
			'attachment_id' => $item['attachment_id'] ?: null,
			'path' => $item['relative_path'],
		];
	}

	private function save_manifest( $manifest ) {
		$file = $this->backup_dir . DIRECTORY_SEPARATOR . self::MANIFEST_FILENAME;
		$temp = $file . '.tmp-' . getmypid();
		$json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		if ( false === $json || false === file_put_contents( $temp, $json ) ) {
			@unlink( $temp );
			\WP_CLI::error( 'Could not write backup manifest.' );
		}

		if ( ! @rename( $temp, $file ) ) {
			if ( ! @copy( $temp, $file ) ) {
				@unlink( $temp );
				\WP_CLI::error( 'Could not replace backup manifest.' );
			}

			@unlink( $temp );
		}
	}

	private function resolve_older_than( $assoc_args ) {
		$value = strtolower( trim( (string) ( $assoc_args['older-than'] ?? self::DEFAULT_OLDER_THAN ) ) );

		if ( ! preg_match( '/^(\d+)(d|w|m|y)$/', $value, $matches ) ) {
			\WP_CLI::error( 'Invalid --older-than value. Examples: 30d, 8w, 6m, 1y.' );
		}

		$amount = (int) $matches[1];
		$unit = $matches[2];
		$seconds = [
			'd' => DAY_IN_SECONDS,
			'w' => WEEK_IN_SECONDS,
			'm' => 30 * DAY_IN_SECONDS,
			'y' => 365 * DAY_IN_SECONDS,
		][ $unit ];

		return [
			'label' => $value,
			'cutoff' => time() - ( $amount * $seconds ),
		];
	}

	private function is_year_month_path( $relative_path ) {
		return 1 === preg_match( '#^\d{4}/(?:0[1-9]|1[0-2])/.+#', (string) $relative_path );
	}

	private function normalize_relative_path( $path ) {
		$path = str_replace( '\\', '/', trim( (string) $path ) );
		$path = preg_replace( '#/+#', '/', $path );
		$path = ltrim( $path, '/' );

		if ( false !== strpos( $path, '../' ) || '..' === $path ) {
			return '';
		}

		return $path;
	}

	private function normalize_absolute_path( $path ) {
		$path = wp_normalize_path( (string) $path );

		return rtrim( $path, '/' );
	}

	private function join_relative_path( $directory, $filename ) {
		$directory = trim( $this->normalize_relative_path( $directory ), '/' );
		$filename = ltrim( $this->normalize_relative_path( $filename ), '/' );

		return $directory ? $directory . '/' . $filename : $filename;
	}

	private function absolute_upload_path( $relative_path ) {
		return $this->basedir . '/' . $this->normalize_relative_path( $relative_path );
	}

	private function absolute_backup_path( $relative_path ) {
		return $this->backup_dir . '/' . $this->normalize_relative_path( $relative_path );
	}

	private function path_key( $relative_path ) {
		$key = strtolower( $this->normalize_relative_path( rawurldecode( (string) $relative_path ) ) );

		return $key;
	}

	private function quote_identifier( $identifier ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $identifier ) ) {
			\WP_CLI::error( 'Invalid SQL identifier.' );
		}

		return '`' . $identifier . '`';
	}

	private function format_bytes( $bytes ) {
		$bytes = max( 0, (int) $bytes );

		if ( $bytes < 1024 ) {
			return $bytes . ' B';
		}

		$units = [ 'KB', 'MB', 'GB', 'TB' ];
		$value = $bytes;

		foreach ( $units as $unit ) {
			$value /= 1024;

			if ( $value < 1024 || 'TB' === $unit ) {
				$precision = $value >= 100 ? 0 : ( $value >= 10 ? 1 : 2 );
				$formatted = number_format( $value, $precision, '.', '' );

				if ( $precision > 0 ) {
					$formatted = rtrim( rtrim( $formatted, '0' ), '.' );
				}

				return $formatted . ' ' . $unit;
			}
		}

		return $bytes . ' B';
	}

	private function tick_progress( $progress ) {
		if ( $progress ) {
			$progress->tick();
		}
	}
}

\WP_CLI::add_command(
	'orphaned-media',
	__NAMESPACE__ . '\\Orphaned_Media_Command',
	[
		'shortdesc' => 'Find and quarantine orphaned WordPress media uploads.',
		'synopsis' => [
			[
				'type' => 'positional',
				'name' => 'action',
				'description' => 'scan, clean, restore, references, status or version.',
				'optional' => true,
			],
			[
				'type' => 'positional',
				'name' => 'attachment_id',
				'description' => 'Attachment ID for the references command.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'level',
				'description' => 'Cleanup level for clean: low, medium or high. Default: low.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'older-than',
				'description' => 'Protect newer attachments. Examples: 30d, 8w, 6m, 1y. Default: 30d.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'format',
				'description' => 'Scan output format: table, json, csv or markdown. Default: table.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'output',
				'description' => 'Write a json, csv or markdown scan report to a file.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'run',
				'description' => 'Cleanup run ID for restore. Defaults to the latest restorable run.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'id',
				'description' => 'Restore only items associated with an attachment ID.',
				'optional' => true,
			],
			[
				'type' => 'assoc',
				'name' => 'path',
				'description' => 'Restore only one YYYY/MM relative path.',
				'optional' => true,
			],
		],
		'longdesc' => <<<'EOT'
## LEVELS

Low
    Unused registered attachments and all files owned by their WordPress attachment metadata.

Medium
    Low + untracked WordPress-style generated media derivatives that can be linked to a known attachment.

High
    Medium + unregistered WordPress-upload file types found directly inside uploads/YYYY/MM directories.

## EXAMPLES

    wp orphaned-media scan

    wp orphaned-media scan --older-than=90d

    wp orphaned-media scan --format=markdown --output=orphaned-media-report.md

    wp orphaned-media clean

    wp orphaned-media clean --level=medium

    wp orphaned-media clean --level=high --older-than=1y

    wp orphaned-media restore

    wp orphaned-media restore --run=20260831-120000-abc123

    wp orphaned-media restore --id=123

    wp orphaned-media references 123

    wp orphaned-media status

    wp orphaned-media version
EOT,
	]
);

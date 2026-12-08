<?php
/** Background-only, disposable responsive feed thumbnails. Original media is untouched. */
declare( strict_types=1 );
namespace ShootCalInstagramFeed;
defined( 'ABSPATH' ) || exit;

class Image_Cache {
	public const HOOK = 'shootcal_instagram_feed_images';
	public const OPTION = 'shootcal_instagram_feed_images';
	/** Separate from manifests: an older image batch must never erase a newer disconnect. */
	public const PURGE_OPTION = 'shootcal_instagram_feed_image_purge';
	private const LOCK = 'shootcal_instagram_feed_images_lock';
	private const LIMIT = 8 * 1024 * 1024;
	// Still-only policy: one decoded frame, at most 40M source pixels. Four
	// items per cron tick retain at most 32 MiB of new derivatives; the single
	// streamed source temporary is always deleted before the next item.
	private const DECODED_PIXELS = 40000000;
	private const OUTPUT_LIMIT = 8 * 1024 * 1024;
	private const TICK_SECONDS = 20;
	private static ?array $manifest = null;

	public function register(): void {
		add_action( 'init', array( self::class, 'maybe_schedule' ) );
		add_action( 'update_option_' . CACHE_KEY, array( self::class, 'schedule' ) );
		add_action( 'delete_option_' . CACHE_KEY, array( self::class, 'schedule' ) );
		add_action( 'update_option_' . OPTION_KEY, array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	public static function maybe_schedule(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		self::schedule();
	}

	/** Scheduling is cheap; no visitor request downloads or resizes an image. */
	public static function schedule(): void {
		$options = Config::get();
		$cache = Feed_Store::cache_for_account( (string) ( $options['instagram_account_id'] ?? '' ) );
		$manifest = self::manifest();
		$pending = null !== self::purge_intent() || ! empty( $manifest['purge_pending'] );
		if ( ! $pending && empty( $cache['items'] ) && empty( $manifest['items'] ) && empty( $manifest['retired'] ) ) { return; }
		if ( ! $pending && ! empty( $cache['items'] ) && ( $manifest['checked_feed'] ?? null ) === self::feed_signature( $cache ) ) { return; }
		if ( ! wp_next_scheduled( self::HOOK ) ) { wp_schedule_single_event( time() + 30, self::HOOK ); }
	}

	private static function feed_signature( array $cache ): string {
		return hash( 'sha256', (string) ( $cache['account']['id'] ?? '' ) . ':' . (string) ( $cache['fetched_at'] ?? 0 ) );
	}

	private static function manifest(): array {
		if ( null === self::$manifest ) {
			$value = get_option( self::OPTION, array() );
			self::$manifest = is_array( $value ) ? $value : array();
		}
		return self::$manifest;
	}

	private static function key( string $account, array $item ): string {
		return hash( 'sha256', $account . ':' . (string) ( $item['id'] ?? '' ) );
	}

	/** Return completed owned variants only. Missing images wait for the background job. */
	public static function attributes( string $account, array $item, int $columns ): array {
		if ( null !== self::purge_intent() ) { return array(); }
		$key = self::key( $account, $item );
		$entry = self::manifest()['items'][ $key ] ?? array();
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || ! is_array( $entry ) || ! is_array( $entry['variants'] ?? null ) || ! $entry['variants'] ) { return array(); }
		$variants = array();
		foreach ( $entry['variants'] as $variant ) {
			$name = $variant['file'] ?? '';
			if ( ! is_string( $name ) || ! preg_match( '/^' . preg_quote( $key, '/' ) . '-(?:320|640|1280)\.(?:jpg|jpeg|webp|avif)$/D', $name )
				|| ! is_int( $variant['width'] ?? null ) || $variant['width'] <= 0
				|| ! is_int( $variant['height'] ?? null ) || $variant['height'] <= 0
				|| ! is_file( $uploads['basedir'] . '/shootcal-social-feed/' . $name ) ) { return array(); }
			$variant['url'] = $uploads['baseurl'] . '/shootcal-social-feed/' . $name;
			$variants[] = $variant;
		}
		if ( ! $variants ) { return array(); }
		$default = $variants[ min( 1, count( $variants ) - 1 ) ];
		$columns = max( 1, min( 6, $columns ) );
		return array(
			'src' => $default['url'], 'width' => $default['width'], 'height' => $default['height'],
			'srcset' => implode( ', ', array_map( static fn( array $v ): string => $v['url'] . ' ' . $v['width'] . 'w', $variants ) ),
			'sizes' => 'auto, (max-width: 640px) ' . ceil( 100 / min( 2, $columns ) ) . 'vw, (max-width: 1024px) ' . ceil( 100 / min( 3, $columns ) ) . 'vw, ' . ceil( 100 / $columns ) . 'vw',
		);
	}

	/** A bounded cron batch. Unavailable images retry on the next feed refresh. */
	public function run(): void {
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && time() - $lock < 5 * MINUTE_IN_SECONDS ) {
			// A disconnect during a batch still gets its sweep once that batch ends.
			if ( ( '' === (string) ( Config::get()['instagram_account_id'] ?? '' ) || null !== self::purge_intent( true ) ) && ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
			}
			return;
		}
		if ( $lock ) { self::evict_stale_lock( $lock ); }
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( null !== self::purge_intent( true ) ) { self::retry_purge( MINUTE_IN_SECONDS ); }
			return;
		}
		try {
			$options = Config::get();
			$account = (string) ( $options['instagram_account_id'] ?? '' );
			$intent = self::purge_intent( true );
			// Also admit the previous manifest-only marker after an interrupted plugin upgrade.
			if ( null === $intent && ( '' === $account || ! empty( self::manifest()['purge_pending'] ) ) ) { $intent = self::request_purge(); }
			if ( null !== $intent ) {
				if ( ! self::sweep( $intent ) ) { self::retry_purge( DAY_IN_SECONDS ); return; }
				if ( '' === $account ) { return; }
			}
			$cache = Feed_Store::cache_for_account( $account );
			if ( empty( $cache['items'] ) ) {
				// A connected but empty feed retires references without touching source
				// media. Finish the existing grace period even with no future refresh.
				$manifest = self::manifest();
				$manifest['items'] = array();
				unset( $manifest['checked_feed'] );
				if ( null !== self::purge_intent( true ) ) { self::retry_purge( MINUTE_IN_SECONDS ); return; }
				update_option( self::OPTION, $manifest, false ); self::$manifest = $manifest;
				if ( $this->prune( array() ) && ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_single_event( time() + DAY_IN_SECONDS, self::HOOK );
				}
				return;
			}
			$signature = self::feed_signature( $cache );
			$manifest = self::manifest();
			$manifest['items'] = is_array( $manifest['items'] ?? null ) ? $manifest['items'] : array();
			$remaining = false; $processed = 0; $active = array();
			$deadline = hrtime( true ) / 1e9 + self::TICK_SECONDS;
			foreach ( $cache['items'] as $item ) {
				if ( null !== self::purge_intent( true ) ) { self::retry_purge( MINUTE_IN_SECONDS ); return; }
				$key = self::key( $account, $item ); $active[ $key ] = true;
				$entry = $manifest['items'][ $key ] ?? array();
				if ( self::attributes( $account, $item, 1 ) || ( $entry['attempted_feed'] ?? '' ) === $signature ) { continue; }
				if ( $processed >= 4 || hrtime( true ) / 1e9 >= $deadline ) { $remaining = true; continue; }
				++$processed;
				$variants = $this->build( $key, (string) ( $item['image_url'] ?? '' ), $deadline );
				$manifest['items'][ $key ] = array( 'variants' => $variants, 'attempted_feed' => $signature );
			}
			// Keep only active account/media entries; source media and attachments are never changed.
			$manifest['items'] = array_intersect_key( $manifest['items'], $active );
			if ( ! $remaining ) { $manifest['checked_feed'] = $signature; }
			if ( null !== self::purge_intent( true ) ) { self::retry_purge( MINUTE_IN_SECONDS ); return; }
			update_option( self::OPTION, $manifest, false ); self::$manifest = $manifest;
			if ( $remaining && ! wp_next_scheduled( self::HOOK ) ) { wp_schedule_single_event( time() + 30, self::HOOK ); }
			$this->prune( $manifest['items'] );
		} finally { delete_option( self::LOCK ); }
	}

	/** Disconnect removes owned copies; an inaccessible directory stays pending for a later sweep. */
	public static function purge(): bool {
		$intent = self::request_purge();
		self::forget_manifest();
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && time() - $lock < 5 * MINUTE_IN_SECONDS ) { self::retry_purge( MINUTE_IN_SECONDS ); return false; }
		if ( $lock ) { self::evict_stale_lock( $lock ); }
		if ( ! add_option( self::LOCK, time(), '', false ) ) { self::retry_purge( MINUTE_IN_SECONDS ); return false; }
		try { return self::sweep( $intent ); }
		finally { delete_option( self::LOCK ); }
	}

	private static function evict_stale_lock( int $expected ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete prevents evicting a peer worker's fresh lock.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, (string) $expected ) );
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Fresh mutation reads bypass request/object-cache snapshots; rendering may use WordPress's ordinary option cache. */
	private static function purge_intent( bool $fresh = false ): ?string {
		if ( $fresh ) {
			global $wpdb;
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::PURGE_OPTION ) );
			if ( $wpdb->last_error ) { throw new \RuntimeException( 'Image cleanup state is unavailable.' ); }
		} else { $value = get_option( self::PURGE_OPTION, null ); }
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	private static function purge_cache_changed(): void {
		wp_cache_delete( self::PURGE_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/** Atomic upsert: a disconnect arriving just after an acknowledgment must not lose its new intent. */
	private static function request_purge(): string {
		global $wpdb;
		$intent = bin2hex( random_bytes( 16 ) );
		$saved = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'off') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'", self::PURGE_OPTION, $intent ) );
		if ( false === $saved ) { throw new \RuntimeException( 'Image cleanup could not be recorded.' ); }
		self::purge_cache_changed();
		return $intent;
	}

	private static function forget_manifest(): void {
		delete_option( self::OPTION );
		self::$manifest = array();
	}

	private static function retry_purge( int $after ): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) { wp_schedule_single_event( time() + $after, self::HOOK ); }
	}

	/** Caller owns the image lock. A running builder therefore cannot write late copies after this sweep acknowledges. */
	private static function sweep( string $intent ): bool {
		$uploads = wp_upload_dir( null, false );
		$complete = false;
		if ( empty( $uploads['error'] ) ) {
			$directory = $uploads['basedir'] . '/shootcal-social-feed';
			clearstatcache( true, $directory );
			if ( ! file_exists( $directory ) && ! is_link( $directory ) ) {
				// A failed stat also means an ancestor may be inaccessible. Confirm absence
				// by listing the uploads directory before forgetting durable cleanup work.
				try {
					$complete = true;
					foreach ( new \DirectoryIterator( $uploads['basedir'] ) as $entry ) {
						if ( 'shootcal-social-feed' === $entry->getFilename() ) { $complete = false; break; }
					}
				} catch ( \Throwable $error ) { $complete = false; }
			} elseif ( is_dir( $directory ) && ! is_link( $directory ) && is_readable( $directory ) ) {
				try {
					$complete = true;
					foreach ( new \DirectoryIterator( $directory ) as $entry ) {
						if ( ! preg_match( '/^[a-f0-9]{64}-(320|640|1280)\.(?:jpg|jpeg|webp|avif)$/D', $entry->getFilename() ) || 'file' !== $entry->getType() ) { continue; }
						$path = $entry->getPathname();
						wp_delete_file( $path );
						clearstatcache( true, $path );
						if ( is_file( $path ) ) { $complete = false; }
					}
				} catch ( \Throwable $error ) {
					$complete = false;
				}
			}
		}
		self::forget_manifest();
		if ( ! $complete ) { return false; }
		global $wpdb;
		// Only this exact generation is acknowledged. A newer disconnect remains pending and gets another sweep.
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s", self::PURGE_OPTION, $intent ) );
		if ( false === $removed ) { throw new \RuntimeException( 'Image cleanup could not be acknowledged.' ); }
		self::purge_cache_changed();
		return null === self::purge_intent( true );
	}

	/** Catches a batch that was still writing when the connection ended. */
	public static function schedule_sweep(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
	}

	/** Only public Instagram/Facebook image CDN hosts are fetched, never arbitrary URLs. */
	public static function allowed_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' )
			&& empty( $parts['user'] ) && empty( $parts['pass'] ) && empty( $parts['port'] )
			&& (bool) preg_match( '/(?:^|\.)(?:cdninstagram\.com|fbcdn\.net)$/iD', (string) ( $parts['host'] ?? '' ) );
	}

	/** Inspect bounded container headers only; never load an animation into an editor.
	 * GIF is unsupported. PNG/WebP must contain one still image with no animation
	 * controls, including misplaced controls or contradictory WebP feature flags.
	 */
	private static function still_container( string $path, string $mime ): bool {
		$length = filesize( $path );
		if ( ! $length || $length >= self::LIMIT ) { return false; }
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) { return false; }
		try {
			$header = fread( $handle, 12 );
			if ( ! is_string( $header ) || strlen( $header ) < 3 ) { return false; }
			if ( 'image/jpeg' === $mime ) { return str_starts_with( $header, "\xff\xd8\xff" ); }
			if ( strlen( $header ) < 12 ) { return false; }
			$png = 'image/png' === $mime && str_starts_with( $header, "\x89PNG\r\n\x1a\n" );
			$webp = 'image/webp' === $mime && 'RIFF' === substr( $header, 0, 4 ) && 'WEBP' === substr( $header, 8, 4 );
			if ( ! $png && ! $webp ) { return false; }
			if ( $webp && unpack( 'V', substr( $header, 4, 4 ) )[1] + 8 !== $length ) { return false; }
			$offset = $png ? 8 : 12; $images = 0;
			// Even a tiny-chunk container has bounded inspection work.
			for ( $chunks = 0; $chunks < 4096 && $offset + 8 <= $length; ++$chunks ) {
				if ( 0 !== fseek( $handle, $offset ) ) { return false; }
				$chunk = fread( $handle, 8 );
				if ( ! is_string( $chunk ) || 8 !== strlen( $chunk ) ) { return false; }
				$bytes = unpack( $png ? 'N' : 'V', substr( $chunk, $png ? 0 : 4, 4 ) )[1];
				$type = substr( $chunk, $png ? 4 : 0, 4 );
				$end = $offset + 8 + $bytes + ( $png ? 4 : $bytes % 2 );
				if ( $end > $length ) { return false; }
				if ( $png ) {
					if ( in_array( $type, array( 'acTL', 'fcTL', 'fdAT' ), true ) ) { return false; }
					if ( 8 === $offset && ( 'IHDR' !== $type || 13 !== $bytes ) ) { return false; }
					if ( 'IDAT' === $type ) { ++$images; }
					if ( 'IEND' === $type ) { return 0 === $bytes && $end === $length && $images > 0; }
				} else {
					if ( in_array( $type, array( 'ANIM', 'ANMF' ), true ) ) { return false; }
					if ( 'VP8X' === $type ) {
						if ( 12 !== $offset || 10 !== $bytes ) { return false; }
						$flags = fread( $handle, 1 );
						if ( ! is_string( $flags ) || 1 !== strlen( $flags ) || ( ord( $flags ) & 2 ) ) { return false; }
					}
					if ( in_array( $type, array( 'VP8 ', 'VP8L' ), true ) && ++$images > 1 ) { return false; }
				}
				$offset = $end;
			}
			return $webp && $offset === $length && 1 === $images;
		} finally { fclose( $handle ); }
	}

	private function build( string $key, string $url, float $deadline = INF ): array {
		if ( ! self::allowed_url( $url ) ) { return array(); }
		$uploads = wp_upload_dir();
		$directory = $uploads['basedir'] . '/shootcal-social-feed';
		if ( ! empty( $uploads['error'] ) || ! wp_mkdir_p( $directory ) ) { return array(); }
		$temp = wp_tempnam( 'shootcal-feed-image', $directory . '/' );
		if ( ! $temp ) { return array(); }
		$created = array();
		try {
			for ( $redirect = 0; $redirect < 4; ++$redirect ) {
				if ( ! self::allowed_url( $url ) || hrtime( true ) / 1e9 >= $deadline ) { return array(); }
				$response = wp_safe_remote_get( $url, array( 'timeout' => min( 5, max( 0.01, $deadline - hrtime( true ) / 1e9 ) ), 'redirection' => 0, 'stream' => true, 'filename' => $temp, 'limit_response_size' => self::LIMIT ) );
				if ( is_wp_error( $response ) ) { return array(); }
				$status = wp_remote_retrieve_response_code( $response );
				if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
					$location = wp_remote_retrieve_header( $response, 'location' );
					if ( ! is_string( $location ) || '' === $location ) { return array(); }
					$url = $location; continue;
				}
				if ( 200 !== $status || ! filesize( $temp ) || filesize( $temp ) >= self::LIMIT ) { return array(); }
				// Native header inspection only: wp_getimagesize can invoke an editor
				// for unsupported HEIC before our format/frame/pixel admission checks.
				$size = @getimagesize( $temp );
				if ( ! $size || $size[0] <= 0 || $size[1] <= 0 || $size[0] > intdiv( self::DECODED_PIXELS, $size[1] )
					|| ! self::still_container( $temp, (string) ( $size['mime'] ?? '' ) ) ) { return array(); }
				if ( hrtime( true ) / 1e9 >= $deadline ) { return array(); }
				$variants = array(); $widths = array(); $staged = array(); $output_bytes = 0;
				$editor = wp_get_image_editor( $temp );
				if ( is_wp_error( $editor ) ) { return array(); }
				$editor->set_quality( 82 );
				// Resize the same decoded still down through the ladder, never decode again.
				foreach ( array( 1280, 640, 320 ) as $edge ) {
					// WordPress editors run in-process; this is an admission deadline,
					// not a promise to interrupt an image extension mid-call.
					if ( hrtime( true ) / 1e9 >= $deadline ) { return array(); }
					$dimensions = $editor->get_size();
					if ( ( $dimensions['width'] > $edge || $dimensions['height'] > $edge ) && is_wp_error( $editor->resize( $edge, $edge, false ) ) ) { return array(); }
					$dimensions = $editor->get_size();
					if ( isset( $widths[ $dimensions['width'] ] ) ) { continue; }
					// Stage beside the bounded source temporary; failed builds never delete
					// a previously completed derivative or leave partial output behind.
					$stem = $temp . '-' . $edge;
					// Register every supported mapping before save: an editor may
					// write a remapped output and then return WP_Error or throw.
					// Include all core image extensions: output filters can select
					// PNG/GIF/etc. even though this feed accepts fewer final formats.
					foreach ( array( 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'bmp', 'tiff', 'tif', 'webp', 'avif', 'ico', 'heic', 'heif', 'heics', 'heifs' ) as $format ) { $created[] = $stem . '.' . $format; }
					$stage = $stem . '.jpg';
					$saved = $editor->save( $stage, 'image/jpeg' );
					if ( is_wp_error( $saved ) ) { return array(); }
					// Core output-format filters may change .jpg to .webp/.avif. Only
					// accept a returned file at this exact controlled temporary stem.
					$saved_path = $saved['path'] ?? '';
					if ( ! is_string( $saved_path ) || ! preg_match( '/^' . preg_quote( $temp . '-' . $edge, '/' ) . '\.([a-z0-9]+)$/D', $saved_path, $extension ) ) { return array(); }
					$created[] = $saved_path;
					if ( ! in_array( $extension[1], array( 'jpg', 'jpeg', 'webp', 'avif' ), true ) ) { return array(); }
					$name = $key . '-' . $edge . '.' . $extension[1];
					$staged[] = $saved_path;
					clearstatcache( true, $saved_path );
					$output_bytes += (int) filesize( $saved_path );
					if ( $output_bytes > self::OUTPUT_LIMIT ) { return array(); }
					$variants[] = array( 'file' => $name, 'width' => $saved['width'], 'height' => $saved['height'] );
					$widths[ $saved['width'] ] = true;
				}
				foreach ( $variants as $index => $variant ) {
					$target = $directory . '/' . $variant['file'];
					if ( ! @rename( $staged[ $index ], $target ) ) {
						if ( ! copy( $staged[ $index ], $target ) ) { return array(); }
						wp_delete_file( $staged[ $index ] );
					}
				}
				return array_reverse( $variants );
			}
			return array();
		} finally {
			wp_delete_file( $temp );
			foreach ( $created as $path ) { if ( is_file( $path ) ) { wp_delete_file( $path ); } }
		}
	}

	/** Retire only our unreferenced derivatives, 14 days after first observed retirement. */
	private function prune( array $items ): bool {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) { return false; }
		$manifest = self::manifest();
		$retired = is_array( $manifest['retired'] ?? null ) ? $manifest['retired'] : array();
		$pending = false; $keep = array(); $present = array(); $now = time();
		foreach ( $items as $entry ) { foreach ( $entry['variants'] ?? array() as $v ) { $keep[ $v['file'] ] = true; } }
		$directory = $uploads['basedir'] . '/shootcal-social-feed';
		if ( is_link( $directory ) ) { return false; }
		foreach ( glob( $directory . '/*' ) ?: array() as $path ) {
			$name = basename( $path );
			if ( is_link( $path ) || ! is_file( $path ) || ! preg_match( '/^[a-f0-9]{64}-(320|640|1280)\.(?:jpg|jpeg|webp|avif)$/D', $name ) ) { continue; }
			$present[ $name ] = true;
			if ( isset( $keep[ $name ] ) ) { unset( $retired[ $name ] ); continue; }
			// File age says nothing about when a cached page stopped referencing it.
			if ( ! is_int( $retired[ $name ] ?? null ) || $retired[ $name ] <= 0 || $retired[ $name ] > $now ) { $retired[ $name ] = $now; }
			if ( $retired[ $name ] <= $now - 14 * DAY_IN_SECONDS ) { wp_delete_file( $path ); }
			if ( is_file( $path ) ) { $pending = true; }
			else { unset( $retired[ $name ] ); }
		}
		// State is bounded by actual owned files, never arbitrary/stale option keys.
		$retired = array_intersect_key( $retired, $present );
		$next = $manifest;
		if ( $retired ) { $next['retired'] = $retired; }
		else { unset( $next['retired'] ); }
		if ( $next !== $manifest ) { update_option( self::OPTION, $next, false ); self::$manifest = $next; }
		return $pending;
	}
}

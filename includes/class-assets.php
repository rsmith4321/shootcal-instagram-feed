<?php
/**
 * Front-end stylesheet registration.
 *
 * @package ShootCalInstagramFeed
 */

declare( strict_types=1 );

namespace ShootCalInstagramFeed;

defined( 'ABSPATH' ) || exit;

class Assets {

	private const STYLE_HANDLE = 'shootcal-instagram-feed';
	private const SCRIPT_HANDLE = 'shootcal-instagram-feed';

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_style' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_for_current_post' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_style' ) );
	}

	public static function asset_path( string $relative ): string {
		if ( ! ( defined( 'SCRIPT_DEBUG' ) && \SCRIPT_DEBUG ) ) {
			$min = preg_replace( '/(?<!\.min)\.(css|js)$/', '.min.$1', $relative );
			if ( is_string( $min ) && $min !== $relative && is_file( PLUGIN_DIR . $min ) ) {
				return $min;
			}
		}
		return $relative;
	}

	public function register_style(): void {
		wp_register_style(
			self::STYLE_HANDLE,
			PLUGIN_URL . self::asset_path( 'assets/feed.css' ),
			array(),
			VERSION
		);
		wp_register_script(
			self::SCRIPT_HANDLE,
			PLUGIN_URL . self::asset_path( 'assets/feed.js' ),
			array(),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Load assets in the document head when the queried post contains the feed.
	 */
	public function enqueue_for_current_post(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$content = (string) $post->post_content;
		$present = has_shortcode( $content, Shortcode::TAG ) || has_block( 'shootcal/social-feed', $post );
		if ( ! $present && ! empty( Smash_Import::state()['enabled'] ) && ! Smash_Import::active_plugins() ) {
			$present = has_shortcode( $content, 'instagram-feed' )
				|| has_block( 'smashballoon/instagram-feed', $post )
				|| has_block( 'sbi/sbi-feed-block', $post );
		}
		if ( ! $present ) {
			return;
		}

		self::enqueue();
	}

	public static function enqueue(): void {
		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::STYLE_HANDLE, PLUGIN_URL . self::asset_path( 'assets/feed.css' ), array(), VERSION );
		}
		wp_enqueue_style( self::STYLE_HANDLE );
	}

	/**
	 * Return the versioned public stylesheet URL for post-load rendering.
	 */
	public static function stylesheet_url(): string {
		return (string) add_query_arg( 'ver', VERSION, PLUGIN_URL . self::asset_path( 'assets/feed.css' ) );
	}

	public static function enqueue_dynamic(): void {
		self::enqueue();
		if ( ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			wp_register_script(
				self::SCRIPT_HANDLE,
				PLUGIN_URL . self::asset_path( 'assets/feed.js' ),
				array(),
				VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}
}

<?php
/**
 * Embeddable race map: a bare page with only the live map, for an <iframe> on another website.
 *
 * @package Virtual_Balloon_Race
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves /balloon-race/embed/<race>/ (or ?lvbr_embed=<race> without pretty permalinks).
 */
class LVBR_Embed {

	const QUERY_VAR = 'lvbr_embed';

	const PATH = 'balloon-race/embed';

	/**
	 * Bumped when the rewrite rule changes, so it is flushed once on sites that already have the plugin.
	 */
	const RULES_VERSION = '1';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rule' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rules' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ), 0 );
	}

	/**
	 * Pretty URL for the embed page.
	 *
	 * @return void
	 */
	public static function add_rewrite_rule() {
		add_rewrite_rule( '^' . self::PATH . '/([^/]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Sites that had the plugin before the embed page existed need their rewrite rules rebuilt once.
	 *
	 * @return void
	 */
	public static function maybe_flush_rules() {
		if ( self::RULES_VERSION === get_option( 'lvbr_embed_rules' ) ) {
			return;
		}

		update_option( 'lvbr_embed_rules', self::RULES_VERSION );
		flush_rewrite_rules( false );
	}

	/**
	 * Public query var.
	 *
	 * @param string[] $vars Query vars.
	 * @return string[]
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Address of a race's embed page.
	 *
	 * @param object $race Race.
	 * @return string
	 */
	public static function url( $race ) {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( user_trailingslashit( self::PATH . '/' . rawurlencode( $race->slug ) ) );
		}

		return add_query_arg( self::QUERY_VAR, rawurlencode( $race->slug ), home_url( '/' ) );
	}

	/**
	 * Ready-to-paste <iframe> code for a race.
	 *
	 * @param object $race Race.
	 * @return string
	 */
	public static function iframe_code( $race ) {
		return sprintf(
			'<iframe src="%1$s" title="%2$s" width="100%%" height="600" style="border:0;max-width:100%%;" loading="lazy" allow="fullscreen"></iframe>',
			esc_url( self::url( $race ) ),
			esc_attr( $race->name )
		);
	}

	/**
	 * Whether a race may be shown in an embed (filter `lvbr_embed_enabled`, e.g. to switch embeds off).
	 *
	 * @param object $race Race.
	 * @return bool
	 */
	public static function enabled( $race ) {
		return (bool) apply_filters( 'lvbr_embed_enabled', true, $race );
	}

	/**
	 * Serve the embed page instead of the theme.
	 *
	 * @return void
	 */
	public function maybe_render() {
		$ref = get_query_var( self::QUERY_VAR );

		if ( '' === $ref || null === $ref ) {
			return;
		}

		$ref  = sanitize_title( (string) $ref );
		$race = '' !== $ref ? LVBR_Races::resolve( $ref ) : null;

		// The embed is the same for everyone (it may sit in a page cache), and logged-in cookies rarely reach an iframe on another site anyway.
		wp_set_current_user( 0 );

		if ( ! $race || ! self::enabled( $race ) ) {
			status_header( 404 );
			nocache_headers();
			$this->render_page( null );
			exit;
		}

		status_header( 200 );
		if ( ! headers_sent() ) {
			// Other sites may frame this page (filter `lvbr_embed_frame_ancestors` to limit which).
			header_remove( 'X-Frame-Options' );
			header( 'Content-Security-Policy: frame-ancestors ' . self::frame_ancestors( $race ) );
			// Balloons move through the REST API, so the page itself can be cached for a few minutes.
			header( 'Cache-Control: public, max-age=' . self::cache_seconds() );
		}

		$this->render_page( $race );
		exit;
	}

	/**
	 * Sites allowed to frame the embed: `*` (any) unless filtered to a list of origins.
	 *
	 * @param object $race Race.
	 * @return string
	 */
	private static function frame_ancestors( $race ) {
		$allowed = apply_filters( 'lvbr_embed_frame_ancestors', array( '*' ), $race );
		$clean   = array();

		foreach ( (array) $allowed as $origin ) {
			$origin = trim( (string) $origin );
			if ( '*' === $origin || "'self'" === $origin ) {
				$clean[] = $origin;
			} elseif ( preg_match( '#^https?://[a-z0-9.*-]+(:\d+)?$#i', $origin ) ) {
				$clean[] = strtolower( $origin );
			}
		}

		return $clean ? implode( ' ', array_unique( $clean ) ) : "'self'";
	}

	/**
	 * How long browsers and caches may keep the embed page (filter `lvbr_embed_cache_seconds`, default 300).
	 *
	 * @return int
	 */
	private static function cache_seconds() {
		return max( 0, (int) apply_filters( 'lvbr_embed_cache_seconds', 300 ) );
	}

	/**
	 * The bare page.
	 *
	 * @param object|null $race Race, or null for "not found".
	 * @return void
	 */
	private function render_page( $race ) {
		$map = '';

		if ( $race ) {
			// Only `list` is read from the address: the race comes from the path.
			$list = isset( $_GET['list'] ) && 'no' === sanitize_key( wp_unslash( $_GET['list'] ) ) ? 'no' : 'yes'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display option.
			LVBR_Map::register_assets();
			$map = do_shortcode(
				sprintf( '[lvbr_map race="%d" list="%s" height="100%%"]', (int) $race->id, $list )
			);
			wp_enqueue_style( 'lvbr-embed', LVBR_PLUGIN_URL . 'assets/css/embed.css', array( 'lvbr-frontend' ), LVBR_Balloons::asset_version( 'assets/css/embed.css' ) );
		}

		$full = $race ? LVBR_Pages::tracking_url( $race ) : '';
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex" />
<title><?php echo esc_html( $race ? $race->name : __( 'Race not found', 'lumaha-virtual-balloon-race' ) ); ?></title>
<base target="_blank" />
		<?php
		if ( $race ) {
			wp_print_styles( array( 'lvbr-leaflet', 'lvbr-frontend', 'lvbr-embed' ) );
		}
		?>
</head>
<body class="lvbr-embed">
		<?php if ( $race ) : ?>
			<?php echo $map; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the [lvbr_map] shortcode escapes its own output. ?>
			<p class="lvbr-embed__footer">
				<?php if ( $full ) : ?>
					<a href="<?php echo esc_url( $full ); ?>" rel="noopener"><?php esc_html_e( 'Full race, leaderboard and entries', 'lumaha-virtual-balloon-race' ); ?></a> &middot;
				<?php endif; ?>
				<a href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="noopener"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a>
			</p>
			<?php wp_print_scripts( array( 'lvbr-map' ) ); ?>
		<?php else : ?>
			<p class="lvbr-embed__missing"><?php esc_html_e( 'This balloon race map is not available.', 'lumaha-virtual-balloon-race' ); ?></p>
		<?php endif; ?>
</body>
</html>
		<?php
	}
}

<?php
/**
 * Land or sea at a position, from a grid bundled with the plugin (no outside service).
 *
 * @package Virtual_Balloon_Race
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads data/land-mask.dat: a 0.05° (about 5 km) land/sea grid made from Natural Earth's
 * public-domain coastlines by tools/build-land-mask.py in the plugin's repository.
 * Each latitude row lists the columns where it switches between sea and land, so a lookup
 * reads one short row. Lakes count as land, and coastal cells lean towards land.
 */
class LVBR_Land {

	const FILE  = 'data/land-mask.dat';
	const MAGIC = 'LVBRLND1';

	/**
	 * The file's bytes (false when it can't be read).
	 *
	 * @var string|false|null
	 */
	private static $data = null;

	/**
	 * Grid size.
	 *
	 * @var int
	 */
	private static $cols = 0;

	/**
	 * Grid size.
	 *
	 * @var int
	 */
	private static $rows = 0;

	/**
	 * Decoded rows: row number => switch columns.
	 *
	 * @var array<int, int[]>
	 */
	private static $memo = array();

	/**
	 * Load the grid once per request.
	 *
	 * @return bool Whether it is usable.
	 */
	private static function load() {
		if ( null === self::$data ) {
			$path       = LVBR_PLUGIN_DIR . self::FILE;
			$bytes      = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a data file inside the plugin.
			self::$data = false;

			if ( is_string( $bytes ) && strlen( $bytes ) > 12 && self::MAGIC === substr( $bytes, 0, 8 ) ) {
				$size = unpack( 'vcols/vrows', $bytes, 8 );
				if ( $size && $size['cols'] > 0 && $size['rows'] > 0 && strlen( $bytes ) >= 12 + 4 * ( $size['rows'] + 1 ) ) {
					self::$cols = (int) $size['cols'];
					self::$rows = (int) $size['rows'];
					self::$data = $bytes;
				}
			}
		}

		return false !== self::$data;
	}

	/**
	 * Whether the land grid is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return self::load();
	}

	/**
	 * Whether a position is over the sea (false when it is over land or the grid is missing).
	 *
	 * @param float|string $lat Latitude (database rows give strings).
	 * @param float|string $lng Longitude.
	 * @return bool
	 */
	public static function is_sea( $lat, $lng ) {
		if ( ! self::load() || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return false;
		}

		$row = (int) floor( ( 90 - (float) $lat ) / 180 * self::$rows );
		$row = max( 0, min( self::$rows - 1, $row ) );
		$col = (int) floor( ( fmod( (float) $lng + 540, 360 ) ) / 360 * self::$cols ) % self::$cols;

		$switches = self::row( $row );

		// Count the switches at or before this column: odd means land.
		$lo = 0;
		$hi = count( $switches );
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $switches[ $mid ] <= $col ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}

		return 0 === $lo % 2;
	}

	/**
	 * Whether a position is over land (false when the grid is missing).
	 *
	 * @param float|string $lat Latitude.
	 * @param float|string $lng Longitude.
	 * @return bool
	 */
	public static function is_land( $lat, $lng ) {
		return self::load() && ! self::is_sea( $lat, $lng );
	}

	/**
	 * Where a straight drift from one point to another first reaches the sea, or null if it stays over land.
	 *
	 * Checks about every 2 km along the way, so a long update stops near the coast rather than far out to sea.
	 *
	 * @param float $lat     Start latitude.
	 * @param float $lng     Start longitude.
	 * @param float $bearing Bearing (degrees).
	 * @param float $km      Distance.
	 * @return array{0: float, 1: float}|null [lat, lng]
	 */
	public static function first_sea( $lat, $lng, $bearing, $km ) {
		if ( ! self::load() || $km <= 0 ) {
			return null;
		}

		$steps = (int) min( 400, max( 1, ceil( $km / 2 ) ) );

		for ( $i = 1; $i <= $steps; $i++ ) {
			$point = LVBR_Geo::destination( $lat, $lng, $bearing, $km * $i / $steps );
			if ( self::is_sea( $point[0], $point[1] ) ) {
				return $point;
			}
		}

		return null;
	}

	/**
	 * One row's switch columns.
	 *
	 * @param int $row Row number.
	 * @return int[]
	 */
	private static function row( $row ) {
		if ( ! isset( self::$memo[ $row ] ) ) {
			$offsets = unpack( 'Vstart/Vend', (string) self::$data, 12 + 4 * $row );
			$length  = $offsets ? (int) $offsets['end'] - (int) $offsets['start'] : 0;

			self::$memo[ $row ] = $length > 0 ? array_values( (array) unpack( 'v*', substr( (string) self::$data, (int) $offsets['start'], $length ) ) ) : array();
		}

		return self::$memo[ $row ];
	}
}

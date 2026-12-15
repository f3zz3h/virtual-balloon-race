<?php
/**
 * Open-Meteo wind with a grid-cell transient cache.
 *
 * @package Virtual_Balloon_Race
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wind lookups. Positions are rounded to 0.1° cells (~11 km) so nearby
 * balloons share one cached value, and uncached cells are fetched in batches.
 */
class LVBR_Weather {

	const API         = 'https://api.open-meteo.com/v1/forecast';
	const CELL_DEG    = 0.1;
	const BATCH_SIZE  = 50;
	const MAX_BATCHES = 4;
	const MISS_TTL    = 2 * MINUTE_IN_SECONDS;

	/**
	 * Per-request memo of cell => wind|false.
	 *
	 * @var array<string, array{speed: float, dir: float}|false>
	 */
	private static $memo = array();

	/**
	 * Cell key for a position.
	 *
	 * @param float $lat Latitude.
	 * @param float $lng Longitude.
	 * @return string
	 */
	public static function cell_key( $lat, $lng ) {
		$step = self::CELL_DEG;

		return sprintf( '%.1f,%.1f', round( $lat / $step ) * $step, round( $lng / $step ) * $step );
	}

	/**
	 * How long a cell's wind is cached: half the update interval, 10–60 minutes.
	 *
	 * @return int
	 */
	private static function ttl() {
		$interval = LVBR_Cron::schedule_seconds();

		return (int) min( HOUR_IN_SECONDS, max( 10 * MINUTE_IN_SECONDS, $interval / 2 ) );
	}

	/**
	 * Transient name for a cell.
	 *
	 * @param string $cell Cell key.
	 * @return string
	 */
	private static function transient( $cell ) {
		return 'lvbr_wind_' . md5( $cell . '|' . self::height() );
	}

	/**
	 * Wind heights balloons can fly at: setting value => metres above ground.
	 *
	 * @return array<string, int>
	 */
	public static function heights() {
		return array(
			'10m'  => 10,
			'80m'  => 80,
			'120m' => 120,
			'180m' => 180,
		);
	}

	/**
	 * The wind height in use (Settings), in metres.
	 *
	 * @return int
	 */
	public static function height() {
		$heights = self::heights();
		$setting = (string) LVBR_Settings::get( 'wind_height' );

		return isset( $heights[ $setting ] ) ? $heights[ $setting ] : 10;
	}

	/**
	 * Fetch and cache wind for any of these cells not already cached.
	 *
	 * @param string[] $cells Cell keys.
	 * @return void
	 */
	public static function prefetch( array $cells ) {
		if ( ! LVBR_Services::allowed() ) {
			return; // Outside services are off: balloons use the default heading.
		}

		$missing = array();

		foreach ( array_unique( $cells ) as $cell ) {
			if ( array_key_exists( $cell, self::$memo ) ) {
				continue;
			}

			$cached = get_transient( self::transient( $cell ) );

			if ( false !== $cached ) {
				self::$memo[ $cell ] = is_array( $cached ) ? $cached : false;
				continue;
			}

			$missing[] = $cell;
		}

		$chunks = array_slice( array_chunk( $missing, self::BATCH_SIZE ), 0, self::MAX_BATCHES );

		foreach ( $chunks as $chunk ) {
			$results = self::fetch_batch( $chunk );

			foreach ( $chunk as $i => $cell ) {
				$wind = isset( $results[ $i ] ) ? $results[ $i ] : null;

				if ( $wind ) {
					set_transient( self::transient( $cell ), $wind, self::ttl() );
					self::$memo[ $cell ] = $wind;
				} else {
					// Remember the miss briefly so a slow API doesn't stall every tick.
					set_transient( self::transient( $cell ), 'miss', self::MISS_TTL );
					self::$memo[ $cell ] = false;
				}
			}
		}
	}

	/**
	 * Wind for a cell (after prefetch), or null.
	 *
	 * @param string $cell Cell key.
	 * @return array{speed: float, dir: float, gust?: float}|null
	 */
	public static function for_cell( $cell ) {
		if ( ! array_key_exists( $cell, self::$memo ) ) {
			self::prefetch( array( $cell ) );
		}

		return ! empty( self::$memo[ $cell ] ) ? self::$memo[ $cell ] : null;
	}

	/**
	 * Wind at a position.
	 *
	 * @param float $lat Latitude.
	 * @param float $lng Longitude.
	 * @return array{speed: float, dir: float, gust?: float}|null
	 */
	public static function at( $lat, $lng ) {
		return self::for_cell( self::cell_key( $lat, $lng ) );
	}

	/**
	 * Call Open-Meteo for several cells in one request.
	 *
	 * @param string[] $cells Cell keys.
	 * @return array<int, array{speed: float, dir: float}|null> Index => wind array|null, in the same order as $cells.
	 */
	private static function fetch_batch( array $cells ) {
		$lats = array();
		$lngs = array();

		foreach ( $cells as $cell ) {
			list( $lat, $lng ) = array_map( 'floatval', explode( ',', $cell ) );
			$lats[]            = $lat;
			$lngs[]            = $lng;
		}

		$height = self::height();
		$fields = array( 'wind_speed_10m', 'wind_direction_10m', 'wind_gusts_10m' );
		if ( 10 !== $height ) {
			$fields[] = 'wind_speed_' . $height . 'm';
			$fields[] = 'wind_direction_' . $height . 'm';
		}

		$endpoint = LVBR_Services::weather_endpoint();
		$url      = add_query_arg(
			array_merge(
				array(
					'latitude'        => implode( ',', $lats ),
					'longitude'       => implode( ',', $lngs ),
					'current'         => implode( ',', $fields ),
					'wind_speed_unit' => 'kmh',
				),
				$endpoint['args']
			),
			$endpoint['url']
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 8,
				'user-agent' => 'VirtualBalloonRace/' . LVBR_VERSION,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return array();
		}

		// One location returns an object; several return a list.
		if ( isset( $body['current'] ) ) {
			$body = array( $body );
		}

		$out = array();
		foreach ( $cells as $i => $cell ) {
			$current = isset( $body[ $i ]['current'] ) ? $body[ $i ]['current'] : null;

			if ( ! $current || ! isset( $current['wind_speed_10m'], $current['wind_direction_10m'] ) ) {
				$out[ $i ] = null;
				continue;
			}

			$speed = 'wind_speed_' . $height . 'm';
			$dir   = 'wind_direction_' . $height . 'm';

			// Higher winds aren't forecast everywhere: fall back to the 10 m wind.
			if ( ! isset( $current[ $speed ], $current[ $dir ] ) ) {
				$speed = 'wind_speed_10m';
				$dir   = 'wind_direction_10m';
			}

			$out[ $i ] = array(
				'speed' => (float) $current[ $speed ],
				'dir'   => (float) $current[ $dir ],
			);

			if ( isset( $current['wind_gusts_10m'] ) ) {
				$out[ $i ]['gust'] = (float) $current['wind_gusts_10m'];
			}
		}

		return $out;
	}
}

<?php
/**
 * Seasonal looks for the race map.
 *
 * @package Virtual_Balloon_Race
 */

defined( 'ABSPATH' ) || exit;

/**
 * A race can pick a theme for its map: winter, summer or Easter.
 *
 * A theme only restyles what the plugin already draws: the map tiles are tinted with CSS filters,
 * the launch flag, balloons and background change colour or shape, and a light decoration
 * (snow, sparkles, eggs) drifts over the map. No other tiles or services are loaded, and the
 * decoration is left out for visitors who ask for reduced motion. The real map stays readable.
 */
class LVBR_Map_Themes {

	const NONE = '';

	/**
	 * Themes a race can use, key => label.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'winter' => __( 'Winter: frosty map and falling snow', 'lumaha-virtual-balloon-race' ),
			'summer' => __( 'Magical summer: warm, bright map and sparkles', 'lumaha-virtual-balloon-race' ),
			'easter' => __( 'Easter: pastel map, egg balloons and drifting eggs', 'lumaha-virtual-balloon-race' ),
		);
	}

	/**
	 * A known theme key, or '' for the plain map.
	 *
	 * @param mixed $value Value to check.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';

		return isset( self::labels()[ $value ] ) ? $value : self::NONE;
	}

	/**
	 * A race's map theme ('' for the plain map).
	 *
	 * @param object|null $race Race.
	 * @return string
	 */
	public static function for_race( $race ) {
		$theme = $race && isset( $race->map_theme ) ? (string) $race->map_theme : self::NONE;

		/**
		 * Filters the map theme of a race: '', 'winter', 'summer' or 'easter'.
		 *
		 * @param string      $theme Theme key.
		 * @param object|null $race  Race.
		 */
		return self::clean( apply_filters( 'lvbr_map_theme', $theme, $race ) );
	}
}

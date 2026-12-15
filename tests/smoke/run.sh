#!/usr/bin/env bash
# Fresh-install smoke test.
#
# Needs a WordPress install at $WP_PATH (database configured, WP_DEBUG_LOG on) with
# WooCommerce and this plugin (as plugins/virtual-balloon-race) copied in but not active.
# Each scenario starts from an empty database. Used by .github/workflows/smoke_test.yml.
set -euo pipefail

WP_PATH="${WP_PATH:?Set WP_PATH to the WordPress install}"
WP_CLI="${WP_CLI:-wp}"
PLUGIN="virtual-balloon-race"
CHECKS="$(cd "$(dirname "$0")" && pwd)/checks.php"
LOG="$WP_PATH/wp-content/debug.log"

# `command` so this calls WP-CLI itself, not this function again.
wp() { command "$WP_CLI" --path="$WP_PATH" "$@"; }

# Empty the database from PHP (`wp db reset` needs the mysql command-line client).
fresh_site() {
	wp eval 'global $wpdb; foreach ( $wpdb->get_col( "SHOW TABLES" ) as $table ) { $wpdb->query( "DROP TABLE `$table`" ); }' --skip-plugins --skip-themes
	wp core install --url=http://localhost --title="Smoke test" --admin_user=admin --admin_password=smoke-test --admin_email=admin@example.com --skip-email --quiet
}

# A request that runs `init`, so setup tasks queued on activation get a chance to run.
next_request() { wp eval 'echo "";' > /dev/null; }

stage() { echo; echo "== $1"; }

# WooCommerce's first activation sets a one-off redirect to its setup wizard. WP-CLI 3 runs
# `wp plugin` commands in the admin context, so the next one follows that redirect and exits
# quietly without doing anything. Skip the wizard, as a store owner would.
activate_woocommerce() {
	wp plugin activate woocommerce
	wp transient delete _wc_activation_redirect
}

stage "Scenario A: plugin first, WooCommerce later"
fresh_site
wp plugin activate "$PLUGIN"
next_request
wp eval-file "$CHECKS" woo-inactive

stage "Scenario A: activate WooCommerce"
activate_woocommerce
next_request
wp eval-file "$CHECKS" fresh-product

stage "Scenario A: deactivate and reactivate the plugin"
wp plugin deactivate "$PLUGIN"
wp plugin activate "$PLUGIN"
next_request
wp eval-file "$CHECKS" one-product

stage "Scenario A: a race end to end"
wp eval-file "$CHECKS" race-flow

stage "Scenario A: refunds and cancellations"
wp eval-file "$CHECKS" refunds

stage "Scenario A: launch and results emails"
wp eval-file "$CHECKS" emails

stage "Scenario A: housekeeping"
wp eval-file "$CHECKS" housekeeping

stage "Scenario A: entry limits"
wp eval-file "$CHECKS" limits

stage "Scenario A: demo race"
wp eval-file "$CHECKS" demo
wp lvbr demo --balloons=5
wp lvbr demo --remove

stage "Scenario A: product editor tabs"
wp eval-file "$CHECKS" product-editor

stage "Scenario A: entry product listed only once a race is planned"
wp eval-file "$CHECKS" planned-visibility

stage "Scenario A: two races taking entries at once"
wp eval-file "$CHECKS" two-races

stage "Scenario A: balloon preview on the product page"
wp eval-file "$CHECKS" product-preview

stage "Scenario A: a logo lost by AJAX add to cart is reported"
wp eval-file "$CHECKS" logo-upload

stage "Scenario A: rude balloon names"
wp eval-file "$CHECKS" name-filter

stage "Scenario A: whose balloons are whose"
wp eval-file "$CHECKS" owners

stage "Scenario A: race prizes"
wp eval-file "$CHECKS" prizes

stage "Scenario A: race sponsors"
wp eval-file "$CHECKS" sponsors

stage "Scenario A: where sponsors appear"
wp eval-file "$CHECKS" sponsor-placements

stage "Scenario A: sponsor hot-air balloons"
wp eval-file "$CHECKS" hot-air

stage "Scenario A: sponsor views and clicks"
wp eval-file "$CHECKS" sponsor-stats

stage "Scenario A: maps, weather and place search settings"
wp eval-file "$CHECKS" services

stage "Scenario A: big races page the leaderboard on the server"
wp eval-file "$CHECKS" big-leaderboard

stage "Scenario A: big races send the map lighter data"
wp eval-file "$CHECKS" light-map

stage "Scenario A: the map embedded on another website"
wp eval-file "$CHECKS" embed

stage "Scenario A: each race's own movement settings"
wp eval-file "$CHECKS" race-movement

stage "Scenario A: land and sea"
wp eval-file "$CHECKS" land-sea

stage "Scenario A: updates from GitHub releases"
wp eval-file "$CHECKS" github-updates

stage "Scenario B: WooCommerce first, then the plugin"
fresh_site
activate_woocommerce
wp plugin activate "$PLUGIN"
next_request
wp eval-file "$CHECKS" fresh-product

# Deleting the plugin (needs the zip to reinstall it in between). Runs last: it removes the plugin.
if [ -n "${PLUGIN_ZIP:-}" ]; then
	stage "Deleting the plugin with \"Delete all race data\" off"
	wp plugin uninstall "$PLUGIN" --deactivate
	wp eval-file "$CHECKS" uninstalled-kept

	stage "Deleting the plugin with \"Delete all race data\" on"
	wp plugin install "$PLUGIN_ZIP" --activate
	next_request
	wp eval '$s = get_option( "lvbr_settings", array() ); $s["delete_data_on_uninstall"] = 1; update_option( "lvbr_settings", $s );'
	wp plugin uninstall "$PLUGIN" --deactivate
	wp eval-file "$CHECKS" uninstalled-removed
fi

stage "PHP errors from the plugin"
if [ -f "$LOG" ] && grep -E "PHP (Fatal error|Parse error|Warning|Notice|Deprecated).*plugins/$PLUGIN/" "$LOG"; then
	echo "FAIL the plugin logged PHP errors (above)"
	exit 1
fi
echo "ok   none logged"

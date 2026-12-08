<?php
/**
 * Kitgenix shared admin: loader.
 *
 * Source of truth: _kitgenix-shared/includes/kitgenix-hub.php. Every Kitgenix
 * plugin ships a copy made by _kitgenix-shared/sync.sh – edit the shared
 * copy, never a plugin's copy, then run the sync script.
 *
 * Every active Kitgenix plugin includes its own copy of this file. Each copy
 * only registers itself as a candidate; once all plugins have loaded, the
 * copy with the highest KITGENIX_HUB version loads kitgenix-hub-core.php.
 * That way the Kitgenix menu, hub page and shared admin UI always come from
 * the newest Kitgenix plugin on the site, whatever order WordPress loads them
 * in, and two different versions are never mixed on one screen.
 *
 * @package Kitgenix
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $GLOBALS['kitgenix_hub_candidates'] ) || ! is_array( $GLOBALS['kitgenix_hub_candidates'] ) ) {
	$GLOBALS['kitgenix_hub_candidates'] = [];
}

$GLOBALS['kitgenix_hub_candidates'][] = [
	'version' => '2.3.0',
	'core'    => __DIR__ . '/kitgenix-hub-core.php',
];

if ( ! function_exists( 'kitgenix_hub_boot' ) ) {
	/**
	 * Load the newest registered copy of the shared hub core.
	 */
	function kitgenix_hub_boot(): void {
		if ( function_exists( 'kitgenix_hub_render_page' ) ) {
			return;
		}

		$best = null;
		foreach ( (array) ( $GLOBALS['kitgenix_hub_candidates'] ?? [] ) as $candidate ) {
			if ( empty( $candidate['core'] ) || ! is_readable( $candidate['core'] ) ) {
				continue;
			}
			if ( null === $best || version_compare( (string) $candidate['version'], (string) $best['version'], '>' ) ) {
				$best = $candidate;
			}
		}

		if ( null !== $best ) {
			require_once $best['core'];
		}
	}

	if ( did_action( 'plugins_loaded' ) ) {
		kitgenix_hub_boot();
	} else {
		add_action( 'plugins_loaded', 'kitgenix_hub_boot', -1000 );
	}
}

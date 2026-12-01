<?php
/**
 * CB HTS JS 2026 — theme functions.
 *
 * Standalone theme, no parent theme. See style.css header for the
 * "BS-flavored naming, not Bootstrap" note and browser support baseline.
 *
 * @package cb-hts-js-2026
 */

defined( 'ABSPATH' ) || exit;

define( 'CB_HTS_JS_2026_DIR', get_template_directory() );

// Disable the Theme and Plugin file editors in wp-admin. Core omits both
// menu items (and blocks direct access to theme-editor.php/plugin-editor.php)
// when this is set; defining it here rather than wp-config.php keeps the
// hardening with the theme, and the guard respects a wp-config.php value.
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
	define( 'DISALLOW_FILE_EDIT', true );
}

require_once CB_HTS_JS_2026_DIR . '/inc/setup.php';
require_once CB_HTS_JS_2026_DIR . '/inc/enqueue.php';
require_once CB_HTS_JS_2026_DIR . '/inc/class-cb-hts-js-2026-nav-walker.php';
require_once CB_HTS_JS_2026_DIR . '/inc/blocks.php';
require_once CB_HTS_JS_2026_DIR . '/inc/patterns.php';
require_once CB_HTS_JS_2026_DIR . '/inc/editor.php';
require_once CB_HTS_JS_2026_DIR . '/inc/options.php';
require_once CB_HTS_JS_2026_DIR . '/inc/social-icons.php';
require_once CB_HTS_JS_2026_DIR . '/inc/head-tags.php';
require_once CB_HTS_JS_2026_DIR . '/inc/block-usage.php';
require_once CB_HTS_JS_2026_DIR . '/inc/utilities.php';
require_once CB_HTS_JS_2026_DIR . '/inc/media.php';
require_once CB_HTS_JS_2026_DIR . '/inc/media-convert.php';
require_once CB_HTS_JS_2026_DIR . '/inc/posttypes.php';
require_once CB_HTS_JS_2026_DIR . '/inc/product-meta.php';
require_once CB_HTS_JS_2026_DIR . '/inc/project-meta.php';
require_once CB_HTS_JS_2026_DIR . '/inc/blog.php';
require_once CB_HTS_JS_2026_DIR . '/inc/taxonomies.php';
require_once CB_HTS_JS_2026_DIR . '/inc/helpers.php';

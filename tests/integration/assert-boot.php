<?php
/**
 * Boot check for WordPress + Kirki 6.4.4 + this plugin.
 *
 * Run with: wp eval-file tests/integration/assert-boot.php --path=/path/to/wordpress
 *
 * @package KirkiMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run this file with wp eval-file inside a WordPress install.\n" );
	exit( 1 );
}

/**
 * Stop the boot check.
 *
 * @param string $message Failure.
 * @return void
 */
function kirki_mcp_boot_fail( $message ) {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

if ( ! defined( 'KIRKI_VERSION' ) ) {
	kirki_mcp_boot_fail( 'KIRKI_VERSION is not defined. Kirki did not load.' );
}
if ( ! defined( 'KIRKI_MCP_VERSION' ) ) {
	kirki_mcp_boot_fail( 'KIRKI_MCP_VERSION is not defined. Kirki MCP did not load.' );
}
if ( KIRKI_VERSION !== \KirkiMCP\Compatibility::TESTED_KIRKI ) {
	kirki_mcp_boot_fail( 'Expected Kirki ' . \KirkiMCP\Compatibility::TESTED_KIRKI . ', found ' . KIRKI_VERSION . '.' );
}

$kirki_mcp_reason = \KirkiMCP\Compatibility::unsupported_reason();
if ( '' !== $kirki_mcp_reason ) {
	kirki_mcp_boot_fail( $kirki_mcp_reason );
}
if ( ! \KirkiMCP\Compatibility::supported() ) {
	kirki_mcp_boot_fail( 'Compatibility::supported() is false.' );
}

$kirki_mcp_missing = \KirkiMCP\Compatibility::missing_classes();
if ( $kirki_mcp_missing ) {
	kirki_mcp_boot_fail( 'Missing Kirki classes: ' . implode( ', ', $kirki_mcp_missing ) );
}

if ( ! class_exists( '\Kirki\Field\TypographyParent' ) ) {
	kirki_mcp_boot_fail( 'Kirki 6.4.4 TypographyParent did not autoload.' );
}
$kirki_mcp_parent   = new ReflectionClass( '\Kirki\Field\TypographyParent' );
$kirki_mcp_defaults = $kirki_mcp_parent->getDefaultProperties();
if ( ! isset( $kirki_mcp_defaults['settings_class'] ) || '\Kirki\Field\Setting\Typography' !== $kirki_mcp_defaults['settings_class'] ) {
	kirki_mcp_boot_fail( 'Typography parent does not use the 6.4.4 font-weight setting class.' );
}
require_once ABSPATH . 'wp-includes/class-wp-customize-setting.php';
if ( ! class_exists( '\Kirki\Field\Setting\Typography' ) ) {
	kirki_mcp_boot_fail( 'Kirki 6.4.4 typography setting class did not load after WP_Customize_Setting.' );
}
if ( ! method_exists( '\Kirki\HelperFunctions', 'is_pro_user' ) ) {
	kirki_mcp_boot_fail( 'Kirki\\HelperFunctions::is_pro_user is missing.' );
}
if ( \KirkiMCP\Compatibility::is_pro_user() ) {
	kirki_mcp_boot_fail( 'A Pro license was reported on a site that should not have one.' );
}

if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_get_abilities' ) ) {
	kirki_mcp_boot_fail( 'The WordPress Abilities API is not available.' );
}
if ( ! did_action( 'wp_abilities_api_init' ) ) {
	do_action( 'wp_abilities_api_categories_init' );
	do_action( 'wp_abilities_api_init' );
}

$kirki_mcp_abilities = wp_get_abilities();
if ( ! is_array( $kirki_mcp_abilities ) ) {
	kirki_mcp_boot_fail( 'wp_get_abilities() did not return a list.' );
}
$kirki_mcp_names = array_keys( $kirki_mcp_abilities );
foreach ( array( 'kirki-mcp/get-site-context', 'kirki-mcp/get-element-schema', 'kirki-mcp/create-page', 'kirki-mcp/woo-get-status', 'kirki-mcp/ecommerce-status' ) as $kirki_mcp_ability ) {
	if ( ! in_array( $kirki_mcp_ability, $kirki_mcp_names, true ) ) {
		kirki_mcp_boot_fail( 'Ability ' . $kirki_mcp_ability . ' is not registered.' );
	}
}

if ( defined( 'KIRKI_ECOMMERCE_VERSION' ) && KIRKI_ECOMMERCE_VERSION !== \KirkiMCP\Compatibility::TESTED_ECOMMERCE ) {
	kirki_mcp_boot_fail( 'Expected Kirki eCommerce ' . \KirkiMCP\Compatibility::TESTED_ECOMMERCE . ', found ' . KIRKI_ECOMMERCE_VERSION . '.' );
}
if ( defined( 'KIRKI_ECOMMERCE_VERSION' ) ) {
	$kirki_mcp_routes = rest_get_server()->get_routes();
	if ( ! isset( $kirki_mcp_routes['/kirki/ecommerce/v1/coupons'] ) ) {
		kirki_mcp_boot_fail( 'Kirki eCommerce did not register /kirki/ecommerce/v1/coupons.' );
	}
}

if ( class_exists( '\KirkiWoo\Operations' ) ) {
	if ( defined( 'KIRKI_WOO_VERSION' ) && KIRKI_WOO_VERSION !== \KirkiMCP\Compatibility::TESTED_BRIDGE ) {
		kirki_mcp_boot_fail( 'Expected Kirki WooCommerce Bridge ' . \KirkiMCP\Compatibility::TESTED_BRIDGE . ', found ' . KIRKI_WOO_VERSION . '.' );
	}
	$kirki_mcp_live = array();
	foreach ( \KirkiWoo\Operations::all() as $kirki_mcp_op ) {
		$kirki_mcp_live[] = $kirki_mcp_op['ability'];
	}
	$kirki_mcp_ours = array();
	foreach ( \KirkiMCP\Woo_Bridge_Repository::operations() as $kirki_mcp_op ) {
		$kirki_mcp_ours[] = $kirki_mcp_op['ability'];
	}
	sort( $kirki_mcp_live );
	sort( $kirki_mcp_ours );
	if ( $kirki_mcp_live !== $kirki_mcp_ours ) {
		kirki_mcp_boot_fail( 'Bridge operations and the MCP woo catalog differ. Bridge API review is required.' );
	}
}

wp_set_current_user( 1 );
try {
	$kirki_mcp_page = \KirkiMCP\Page_Repository::create( 'Kirki MCP 6.4.4 boot', 'kirki-mcp-boot', 'draft' );
} catch ( \Throwable $kirki_mcp_error ) {
	kirki_mcp_boot_fail( 'Creating a Kirki draft failed: ' . $kirki_mcp_error->getMessage() );
}
if ( $kirki_mcp_page <= 0 || 'page' !== get_post_type( $kirki_mcp_page ) ) {
	kirki_mcp_boot_fail( 'Kirki did not create a page post.' );
}
wp_delete_post( $kirki_mcp_page, true );

$kirki_mcp_log = WP_CONTENT_DIR . '/debug.log';
if ( is_readable( $kirki_mcp_log ) ) {
	$kirki_mcp_log_text = file_get_contents( $kirki_mcp_log );
	if ( is_string( $kirki_mcp_log_text ) && preg_match( '/PHP Fatal|Uncaught |Cannot redeclare|Cannot declare class/i', $kirki_mcp_log_text ) ) {
		kirki_mcp_boot_fail( "debug.log contains a fatal or a class/function collision:\n" . $kirki_mcp_log_text );
	}
}

fwrite( STDOUT, 'Kirki ' . KIRKI_VERSION . ' and Kirki MCP ' . KIRKI_MCP_VERSION . ' booted. Abilities: ' . count( $kirki_mcp_names ) . "\n" );

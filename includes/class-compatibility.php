<?php
/**
 * Supported Kirki version range.
 *
 * The page, stage, and symbol code talks to Kirki 6.4 internals. A later 6.x
 * release can change them, so the default range is the tested 6.4 line.
 * kirki_mcp_supported_kirki_range can widen it for a site that has verified
 * a newer build.
 *
 * @package KirkiMCP
 */

namespace KirkiMCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Version gate.
 */
class Compatibility {

	/**
	 * Free Kirki release this plugin was checked against.
	 */
	const TESTED_KIRKI = '6.4.4';

	/**
	 * Kirki Pro release paired with that free build on kirki.com.
	 *
	 * The Pro package is commercial and is not in this repository, so the
	 * number is the public target, not a package this test suite executed.
	 */
	const TESTED_KIRKI_PRO = '6.4.4';

	/**
	 * WordPress release used for the boot check.
	 */
	const TESTED_WORDPRESS = '7.1.5';

	/**
	 * Kirki eCommerce release whose admin routes were diffed.
	 */
	const TESTED_ECOMMERCE = '1.0.3';

	/**
	 * Kirki WooCommerce Bridge release the woo-* catalog mirrors.
	 */
	const TESTED_BRIDGE = '1.0.0';

	/**
	 * Inclusive minimum and exclusive maximum.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function range() {
		$range = apply_filters( 'kirki_mcp_supported_kirki_range', array( '6.4.0', '6.5.0' ) );
		if ( ! is_array( $range ) || ! isset( $range[0], $range[1] ) ) {
			return array( '6.4.0', '6.5.0' );
		}
		return array( (string) $range[0], (string) $range[1] );
	}

	/**
	 * Human-readable reason this site cannot use the builder abilities.
	 *
	 * @return string Empty when the installed Kirki is supported.
	 */
	public static function unsupported_reason() {
		list( $min, $max ) = self::range();
		if ( ! defined( 'KIRKI_VERSION' ) ) {
			return 'The Kirki plugin is not active. Kirki MCP ' . KIRKI_MCP_VERSION . ' needs Kirki ' . $min . ' up to, but not including, ' . $max . '.';
		}
		if ( version_compare( KIRKI_VERSION, $min, '<' ) || version_compare( KIRKI_VERSION, $max, '>=' ) ) {
			return 'Kirki MCP ' . KIRKI_MCP_VERSION . ' supports Kirki ' . $min . ' up to, but not including, ' . $max . '. This site is running Kirki ' . KIRKI_VERSION . '.';
		}
		$missing = self::missing_classes();
		if ( $missing ) {
			return 'Kirki ' . KIRKI_VERSION . ' is missing ' . implode( ', ', $missing ) . '. Kirki MCP was tested against Kirki ' . self::TESTED_KIRKI . '.';
		}
		return '';
	}

	/**
	 * @return bool
	 */
	public static function supported() {
		return '' === self::unsupported_reason();
	}

	/**
	 * Kirki classes this plugin calls directly.
	 *
	 * @return string[] Missing class names.
	 */
	public static function missing_classes() {
		$required = array(
			'\Kirki\App\DTO\Page\PagePayloadDTO',
			'\Kirki\App\Services\PageService',
			'\Kirki\App\Supports\Facades\Page',
			'\Kirki\App\Supports\Facades\GlobalData',
			'\Kirki\App\Managers\SymbolManager',
			'\Kirki\App\DTO\Symbol\SymbolDTO',
			'\Kirki\App\Constants\PageMetaKeys',
		);
		$missing  = array();
		foreach ( $required as $class ) {
			if ( ! class_exists( $class ) ) {
				$missing[] = $class;
			}
		}
		return $missing;
	}

	/**
	 * Kirki Pro license state. Never returns the license key.
	 *
	 * @return bool
	 */
	public static function is_pro_user() {
		if ( class_exists( '\Kirki\HelperFunctions' ) && method_exists( '\Kirki\HelperFunctions', 'is_pro_user' ) ) {
			return (bool) \Kirki\HelperFunctions::is_pro_user();
		}
		return false;
	}

	/**
	 * Whether the Kirki Pro plugin (kirki-pro) is loaded. Does not imply a valid license.
	 *
	 * @return bool
	 */
	public static function pro_plugin_installed() {
		return defined( 'KIRKI_PRO_VERSION' )
			|| class_exists( '\KirkiProMain' )
			|| class_exists( 'KirkiProDependencyChecker' )
			|| class_exists( '\KirkiProDependencyChecker' );
	}

	/**
	 * @return string
	 */
	public static function pro_plugin_version() {
		return defined( 'KIRKI_PRO_VERSION' ) ? (string) KIRKI_PRO_VERSION : '';
	}

	/**
	 * Notice when an installed Pro add-on is outside the 6.4.x line.
	 *
	 * An empty string means Pro is absent or its version is inside 6.4.x.
	 * A missing version constant does not warn: older Pro builds only expose classes.
	 *
	 * @return string
	 */
	public static function pro_version_notice() {
		$version = self::pro_plugin_version();
		if ( '' === $version ) {
			return '';
		}
		if ( version_compare( $version, '6.4.0', '<' ) || version_compare( $version, '6.5.0', '>=' ) ) {
			return 'Kirki Pro ' . $version . ' is outside the 6.4.x line Kirki MCP ' . KIRKI_MCP_VERSION . ' was checked against (target ' . self::TESTED_KIRKI_PRO . ').';
		}
		return '';
	}

	/**
	 * Versions this release was checked against. Safe to return to agents.
	 *
	 * @return array<string,mixed>
	 */
	public static function report() {
		return array(
			'tested_kirki'               => self::TESTED_KIRKI,
			'tested_kirki_pro'           => self::TESTED_KIRKI_PRO,
			'kirki_pro_package_verified' => false,
			'tested_wordpress'           => self::TESTED_WORDPRESS,
			'tested_ecommerce'           => self::TESTED_ECOMMERCE,
			'tested_woocommerce_bridge'  => self::TESTED_BRIDGE,
			'pro_version_notice'         => self::pro_version_notice(),
		);
	}
}

<?php
/**
 * Global classes, colors, fonts, and viewports.
 *
 * Classes live in kirki_class_manager_style_blocks. Variables live in
 * kirki_user_saved_data.variableData, in the four groups Kirki already uses:
 * color, size, text-style, and font-family.
 *
 * @package KirkiMCP
 */

namespace KirkiMCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Global design tokens.
 */
class Global_Repository {

	/**
	 * Site context an agent should read before designing.
	 *
	 * @return array
	 */
	public static function context() {
		Page_Repository::assert_ready();
		$controller = array();
		if ( class_exists( '\Kirki\App\Supports\Facades\GlobalData' ) ) {
			$controller = \Kirki\App\Supports\Facades\GlobalData::get_global_ui_controller();
		}
		if ( ! is_array( $controller ) || empty( $controller ) ) {
			$controller = array(
				'viewport' => self::initial_viewports(),
			);
		}

		return array(
			'kirki_version'  => KIRKI_VERSION,
			'plugin_version' => KIRKI_MCP_VERSION,
			'viewports'      => isset( $controller['viewport'] ) ? $controller['viewport'] : $controller,
			'variables'      => self::list_variables(),
			'classes'        => self::list_classes(),
			'symbols'        => Symbol_Repository::summaries(),
			'guidance'       => array(
				'Desktop CSS is the md variant. Tablet is tablet. Phone is mobile. Hover is md_hover.',
				'Reference a color variable as var(--ID), using the id returned when it was created.',
				'New pages are WordPress drafts until publish-page. Content is written to Kirki post meta, or to the unpublished editor stage when one exists.',
				'remove-element and trash-page do nothing unless confirm is true.',
			),
		);
	}

	/**
	 * Global classes.
	 *
	 * @return array
	 */
	public static function list_classes() {
		$classes = array();
		foreach ( self::style_blocks() as $id => $style ) {
			if ( ! is_array( $style ) ) {
				continue;
			}
			$name      = isset( $style['name'] ) ? (string) $style['name'] : '';
			$classes[] = array(
				'id'        => (string) ( isset( $style['id'] ) ? $style['id'] : $id ),
				'name'      => $name,
				'css_class' => '.' . strtolower( str_replace( ' ', '-', $name ) ),
				'variant'   => isset( $style['variant'] ) && is_array( $style['variant'] ) ? $style['variant'] : array(),
			);
		}
		return $classes;
	}

	/**
	 * Map of lowercase class name to style-block id.
	 *
	 * @return array
	 */
	/**
	 * Ids of every global class.
	 *
	 * @return string[]
	 */
	public static function class_id_list() {
		$ids = array();
		foreach ( self::list_classes() as $class ) {
			if ( '' !== $class['id'] ) {
				$ids[] = $class['id'];
			}
		}
		return $ids;
	}

	/**
	 * Map of lowercase class name to style-block id.
	 *
	 * @return array
	 */
	public static function name_map() {
		$map = array();
		foreach ( self::list_classes() as $class ) {
			if ( '' === $class['name'] ) {
				continue;
			}
			$map[ strtolower( $class['name'] ) ] = $class['id'];
		}
		return $map;
	}

	/**
	 * Create or update a global class.
	 *
	 * @param string $name Class name.
	 * @param array  $styles Variant CSS. Replaces those keys.
	 * @return array The class record.
	 */
	public static function upsert_class( $name, array $styles ) {
		Page_Repository::assert_ready();
		$name = self::class_name( $name );
		if ( empty( $styles ) ) {
			throw new \InvalidArgumentException( 'A global class needs at least one CSS variant.' );
		}

		$blocks = self::style_blocks();
		$id     = null;
		foreach ( $blocks as $style_id => $style ) {
			if ( is_array( $style ) && isset( $style['name'] ) && strtolower( (string) $style['name'] ) === $name ) {
				$id = isset( $style['id'] ) ? (string) $style['id'] : (string) $style_id;
				break;
			}
		}
		if ( null === $id ) {
			$id            = Ids::make( $blocks );
			$blocks[ $id ] = array(
				'id'            => $id,
				'type'          => 'class',
				'name'          => $name,
				'isGlobalStyle' => true,
				'isDefault'     => false,
				'variant'       => array(),
			);
		}

		if ( ! isset( $blocks[ $id ]['variant'] ) || ! is_array( $blocks[ $id ]['variant'] ) ) {
			$blocks[ $id ]['variant'] = array();
		}
		foreach ( $styles as $key => $css ) {
			$blocks[ $id ]['variant'][ Css::variant_key( $key ) ] = Css::sanitize( $css );
		}
		$blocks[ $id ]['isGlobalStyle'] = true;
		$blocks[ $id ]['name']          = $name;

		\Kirki\App\Supports\Facades\GlobalData::update_style_blocks( $blocks );
		self::queue_symbol_refresh();

		return array(
			'id'        => $id,
			'name'      => $name,
			'css_class' => '.' . $name,
			'variant'   => $blocks[ $id ]['variant'],
		);
	}

	/**
	 * How many symbols one class update writes before yielding.
	 */
	const REFRESH_BATCH = 20;

	/**
	 * Header and footer symbols first, then the rest.
	 *
	 * @param array $symbols List of array{id:int,set_as:string}.
	 * @return int[]
	 */
	public static function refresh_order( array $symbols ) {
		$first = array();
		$rest  = array();
		foreach ( $symbols as $symbol ) {
			$id   = isset( $symbol['id'] ) ? (int) $symbol['id'] : 0;
			$role = isset( $symbol['set_as'] ) ? (string) $symbol['set_as'] : '';
			if ( $id <= 0 ) {
				continue;
			}
			if ( 'header' === $role || 'footer' === $role ) {
				$first[] = $id;
			} else {
				$rest[] = $id;
			}
		}
		return array_merge( $first, $rest );
	}

	/**
	 * One slice of a symbol refresh. A class update must not save every symbol in the request.
	 *
	 * @param int[] $ids Symbol ids in refresh order.
	 * @param int   $offset Start.
	 * @param int   $limit Batch size.
	 * @return array{ids:int[],next_offset:int,done:bool}
	 */
	public static function refresh_plan( array $ids, $offset, $limit = self::REFRESH_BATCH ) {
		$offset = max( 0, (int) $offset );
		$limit  = max( 1, (int) $limit );
		$slice  = array_slice( array_values( $ids ), $offset, $limit );
		$next   = $offset + count( $slice );
		return array(
			'ids'         => $slice,
			'next_offset' => $next,
			'done'        => $next >= count( $ids ),
		);
	}

	/**
	 * Queue a batched refresh. Kirki's own class screen does not call this.
	 *
	 * Kirki writes class blocks through its database layer and fires no action,
	 * so an edit made in the Kirki UI is not copied onto symbols until the next
	 * upsert-global-class or reapply-global-classes.
	 *
	 * @return void
	 */
	private static function queue_symbol_refresh() {
		if ( ! function_exists( 'get_posts' ) ) {
			return;
		}
		$posts = get_posts(
			array(
				'post_type'   => 'kirki_symbol',
				'post_status' => array( 'draft', 'publish', 'private' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $posts );
		}
		$rows = array();
		foreach ( $posts as $post_id ) {
			$data = get_post_meta( (int) $post_id, 'kirki', true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$rows[] = array(
				'id'     => (int) $post_id,
				'set_as' => isset( $data['setAs'] ) ? (string) $data['setAs'] : '',
			);
		}
		update_option( 'kirki_mcp_symbol_refresh_queue', self::refresh_order( $rows ), false );
		update_option( 'kirki_mcp_symbol_refresh_offset', 0, false );
		self::refresh_symbol_batch();
		$offset = (int) get_option( 'kirki_mcp_symbol_refresh_offset', 0 );
		$queue  = get_option( 'kirki_mcp_symbol_refresh_queue', array() );
		if ( is_array( $queue ) && $offset < count( $queue ) && function_exists( 'wp_schedule_single_event' ) && function_exists( 'wp_next_scheduled' ) ) {
			if ( ! wp_next_scheduled( 'kirki_mcp_refresh_symbol_classes' ) ) {
				wp_schedule_single_event( time() + 5, 'kirki_mcp_refresh_symbol_classes' );
			}
		}
	}

	/**
	 * Write the current global classes onto the next batch of symbols.
	 *
	 * @return void
	 */
	public static function refresh_symbol_batch() {
		if ( ! self::claim_refresh_lock() ) {
			return;
		}
		try {
			self::refresh_symbol_batch_locked();
		} finally {
			self::release_refresh_lock();
		}
	}

	/**
	 * Decide whether this request may take the refresh lock.
	 *
	 * @param bool $added add_option succeeded.
	 * @param int  $held_at Timestamp already stored, or 0.
	 * @param int  $now Current timestamp.
	 * @param int  $ttl Seconds before a crashed holder is replaced.
	 * @return string acquired, stolen, or busy.
	 */
	public static function refresh_lock_decision( $added, $held_at, $now, $ttl = 60 ) {
		if ( $added ) {
			return 'acquired';
		}
		$held_at = (int) $held_at;
		if ( $held_at > 0 && ( (int) $now - $held_at ) > (int) $ttl ) {
			return 'stolen';
		}
		return 'busy';
	}

	/**
	 * @return bool
	 */
	private static function claim_refresh_lock() {
		if ( ! function_exists( 'add_option' ) ) {
			return true;
		}
		$now   = time();
		$added = add_option( 'kirki_mcp_symbol_refresh_lock', (string) $now, '', false );
		$held  = (int) get_option( 'kirki_mcp_symbol_refresh_lock', 0 );
		$which = self::refresh_lock_decision( (bool) $added, $held, $now );
		if ( 'busy' === $which ) {
			return false;
		}
		if ( 'stolen' === $which ) {
			update_option( 'kirki_mcp_symbol_refresh_lock', (string) $now, false );
		}
		return true;
	}

	/**
	 * @return void
	 */
	private static function release_refresh_lock() {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( 'kirki_mcp_symbol_refresh_lock' );
		}
	}

	/**
	 * @return void
	 */
	private static function refresh_symbol_batch_locked() {
		$queue  = get_option( 'kirki_mcp_symbol_refresh_queue', array() );
		$offset = (int) get_option( 'kirki_mcp_symbol_refresh_offset', 0 );
		if ( ! is_array( $queue ) || ! $queue ) {
			return;
		}
		$plan   = self::refresh_plan( $queue, $offset, self::REFRESH_BATCH );
		$blocks = array();
		try {
			$blocks = self::style_blocks();
		} catch ( \Throwable $error ) {
			unset( $error );
			$blocks = array();
		}
		foreach ( $plan['ids'] as $post_id ) {
			$data = get_post_meta( (int) $post_id, 'kirki', true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$next = $data;
			foreach ( $blocks as $class_id => $block ) {
				if ( is_array( $block ) ) {
					$next = Symbol_Repository::refresh_class_copy( $next, (string) $class_id, $block );
				}
			}
			if ( $next !== $data ) {
				Json_Data::update_meta( $post_id, 'kirki', $next );
			}
		}
		if ( $plan['done'] ) {
			delete_option( 'kirki_mcp_symbol_refresh_queue' );
			delete_option( 'kirki_mcp_symbol_refresh_offset' );
			return;
		}
		update_option( 'kirki_mcp_symbol_refresh_offset', $plan['next_offset'], false );
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( 'kirki_mcp_refresh_symbol_classes' ) ) {
			wp_schedule_single_event( time() + 5, 'kirki_mcp_refresh_symbol_classes' );
		}
	}

	/**
	 * Variables grouped the way Kirki stores them.
	 *
	 * @return array
	 */
	public static function list_variables() {
		$data = self::variable_groups();
		$out  = array();
		foreach ( $data as $group ) {
			$key   = isset( $group['key'] ) ? $group['key'] : '';
			$items = array();
			if ( ! empty( $group['variables'] ) && is_array( $group['variables'] ) ) {
				foreach ( $group['variables'] as $variable ) {
					if ( ! is_array( $variable ) ) {
						continue;
					}
					$items[] = array(
						'id'      => isset( $variable['id'] ) ? $variable['id'] : '',
						'name'    => isset( $variable['title'] ) ? $variable['title'] : '',
						'type'    => isset( $variable['type'] ) ? $variable['type'] : $key,
						'value'   => isset( $variable['value'] ) ? $variable['value'] : array(),
						'css_var' => isset( $variable['id'] ) ? '--' . $variable['id'] : '',
					);
				}
			}
			$out[ $key ] = $items;
		}
		return $out;
	}

	/**
	 * Register a Google Fonts stylesheet so Kirki prints a link tag.
	 *
	 * @param string $family Family name.
	 * @param string $url https://fonts.googleapis.com stylesheet.
	 * @return array
	 */
	public static function register_font( $family, $url ) {
		Page_Repository::assert_ready();
		$safe   = Css::google_font_url( $family, $url );
		$family = trim( (string) $family );
		$fonts  = \Kirki\App\Supports\Facades\GlobalData::get_global_custom_fonts();
		if ( ! is_array( $fonts ) ) {
			$fonts = array();
		}
		$fonts[ $family ] = array(
			'family'  => $family,
			'fontUrl' => $safe,
		);
		\Kirki\App\Supports\Facades\GlobalData::update_global_custom_fonts( $fonts );
		return array(
			'family'   => $family,
			'font_url' => $safe,
		);
	}

	/**
	 * Upsert color, font-family, size, and text-style variables.
	 *
	 * @param array $colors Color specs.
	 * @param array $fonts Font specs.
	 * @param array $sizes Size specs.
	 * @param array $text_styles Text style specs.
	 * @return array Current variables.
	 */
	public static function set_variables( array $colors, array $fonts, array $sizes, array $text_styles = array() ) {
		Page_Repository::assert_ready();
		$saved = \Kirki\App\Supports\Facades\GlobalData::get_global_ui_saved_data();
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$groups = isset( $saved['variableData']['data'] ) && is_array( $saved['variableData']['data'] )
			? $saved['variableData']['data']
			: self::empty_groups();

		$index = array();
		foreach ( $groups as $i => $group ) {
			if ( isset( $group['key'] ) ) {
				$index[ $group['key'] ] = $i;
			}
		}
		foreach ( array( 'color', 'size', 'font-family', 'text-style' ) as $required ) {
			if ( ! isset( $index[ $required ] ) ) {
				$groups[]           = array(
					'title'     => $required,
					'key'       => $required,
					'modes'     => array(
						array(
							'title' => 'Default',
							'key'   => 'default',
						),
					),
					'variables' => array(),
				);
				$index[ $required ] = count( $groups ) - 1;
			}
		}

		foreach ( $colors as $color ) {
			self::upsert_variable( $groups[ $index['color'] ], 'color', $color, Css::color( isset( $color['value'] ) ? $color['value'] : '' ) );
		}
		$loaded_fonts = array();
		foreach ( $fonts as $font ) {
			$stack = Css::font_family( isset( $font['value'] ) ? $font['value'] : '' );
			self::upsert_variable( $groups[ $index['font-family'] ], 'font-family', $font, $stack );
			$loaded_fonts = array_merge( $loaded_fonts, self::load_stack( $stack, isset( $font['url'] ) ? (string) $font['url'] : '' ) );
		}
		foreach ( $text_styles as $style ) {
			if ( ! is_array( $style ) ) {
				throw new \InvalidArgumentException( 'Each text style must be an object.' );
			}
			$family  = isset( $style['font_family'] ) ? Css::font_stack( $style['font_family'] ) : '';
			$devices = array();
			$styles  = isset( $style['styles'] ) && is_array( $style['styles'] ) ? $style['styles'] : array();
			foreach ( $styles as $device => $props ) {
				$device = Css::variant_key( $device );
				if ( false !== strpos( $device, '_' ) ) {
					throw new \InvalidArgumentException( 'Text styles use viewport keys such as md, tablet, and mobile.' );
				}
				if ( ! is_array( $props ) ) {
					throw new \InvalidArgumentException( 'Each text-style viewport needs a map of CSS properties.' );
				}
				$clean = array();
				foreach ( $props as $prop => $prop_value ) {
					$prop = strtolower( (string) $prop );
					if ( ! in_array( $prop, array( 'font-size', 'line-height', 'letter-spacing', 'font-weight', 'font-style' ), true ) ) {
						throw new \InvalidArgumentException( 'Text styles accept font-size, line-height, letter-spacing, font-weight, and font-style.' );
					}
					$prop_value = trim( (string) $prop_value );
					if ( ! preg_match( '/^[A-Za-z0-9.% -]{1,20}$/', $prop_value ) ) {
						throw new \InvalidArgumentException( 'A text-style value is not a plain CSS value.' );
					}
					$clean[ $prop ] = $prop_value;
				}
				$devices[ $device ] = $clean;
			}
			self::upsert_variable(
				$groups[ $index['text-style'] ],
				'text-style',
				$style,
				array(
					'font-family' => $family,
					'styles'      => $devices,
				)
			);
		}

		foreach ( $sizes as $size ) {
			$value = isset( $size['value'] ) ? $size['value'] : null;
			$unit  = isset( $size['unit'] ) ? (string) $size['unit'] : 'px';
			if ( ! is_numeric( $value ) ) {
				throw new \InvalidArgumentException( 'A size variable needs a numeric value.' );
			}
			if ( ! in_array( $unit, array( 'px', 'rem', 'em', '%', 'vh', 'vw' ), true ) ) {
				throw new \InvalidArgumentException( 'Size units must be px, rem, em, %, vh, or vw.' );
			}
			self::upsert_variable(
				$groups[ $index['size'] ],
				'size',
				$size,
				array(
					'value' => (float) $value,
					'unit'  => $unit,
				)
			);
		}

		$saved['variableData'] = array( 'data' => array_values( $groups ) );
		\Kirki\App\Supports\Facades\GlobalData::update_global_ui_saved_data( $saved );
		return array(
			'variables'    => self::list_variables(),
			'fonts_loaded' => $loaded_fonts,
		);
	}

	/**
	 * Register every non-generic family in a stack with Kirki's custom fonts.
	 *
	 * @param string $stack Quoted CSS font stack.
	 * @param string $url Optional Google Fonts stylesheet for the whole stack.
	 * @return array
	 */
	private static function load_stack( $stack, $url ) {
		$loaded  = array();
		$generic = array( 'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace', 'emoji', 'math', 'fangsong' );
		$names   = array();
		foreach ( explode( ',', $stack ) as $part ) {
			$name = trim( $part, " \t\"'" );
			if ( '' === $name || in_array( strtolower( $name ), $generic, true ) ) {
				continue;
			}
			$names[] = $name;
		}
		if ( ! $names ) {
			return $loaded;
		}
		if ( '' !== $url ) {
			self::register_font( $names[0], $url );
			$loaded[] = array(
				'family'   => $names[0],
				'font_url' => $url,
			);
			return $loaded;
		}
		foreach ( $names as $name ) {
			$font_url = 'https://fonts.googleapis.com/css2?family=' . str_replace( ' ', '+', $name ) . '&display=swap';
			self::register_font( $name, $font_url );
			$loaded[] = array(
				'family'   => $name,
				'font_url' => $font_url,
			);
		}
		return $loaded;
	}

	/**
	 * Current style-block map.
	 *
	 * @return array
	 */
	private static function style_blocks() {
		Page_Repository::assert_ready();
		$blocks = \Kirki\App\Supports\Facades\GlobalData::get_style_blocks();
		return is_array( $blocks ) ? $blocks : array();
	}

	/**
	 * Variable groups from saved data.
	 *
	 * @return array
	 */
	private static function variable_groups() {
		Page_Repository::assert_ready();
		$saved = \Kirki\App\Supports\Facades\GlobalData::get_global_ui_saved_data();
		if ( is_array( $saved ) && ! empty( $saved['variableData']['data'] ) && is_array( $saved['variableData']['data'] ) ) {
			return $saved['variableData']['data'];
		}
		return self::empty_groups();
	}

	/**
	 * Insert or replace one variable inside a group.
	 *
	 * @param array  $group Group, by reference.
	 * @param string $type Variable type.
	 * @param array  $spec Spec with name.
	 * @param mixed  $value Stored default-mode value.
	 * @return void
	 */
	private static function upsert_variable( array &$group, $type, array $spec, $value ) {
		$name = isset( $spec['name'] ) ? sanitize_text_field( $spec['name'] ) : '';
		if ( '' === $name ) {
			throw new \InvalidArgumentException( 'Each variable needs a name.' );
		}
		if ( ! isset( $group['variables'] ) || ! is_array( $group['variables'] ) ) {
			$group['variables'] = array();
		}
		foreach ( $group['variables'] as $i => $variable ) {
			if ( is_array( $variable ) && isset( $variable['title'] ) && strtolower( (string) $variable['title'] ) === strtolower( $name ) ) {
				$group['variables'][ $i ]['value']['default'] = $value;
				$group['variables'][ $i ]['type']             = $type;
				return;
			}
		}
		$used = array();
		foreach ( $group['variables'] as $variable ) {
			if ( isset( $variable['id'] ) ) {
				$used[ $variable['id'] ] = true;
			}
		}
		$group['variables'][] = array(
			'id'    => Ids::make( $used ),
			'title' => $name,
			'type'  => $type,
			'value' => array(
				'default' => $value,
			),
		);
	}

	/**
	 * Empty variable groups in Kirki's order.
	 *
	 * @return array
	 */
	private static function empty_groups() {
		$groups = array();
		foreach ( array(
			'color'       => 'Colors',
			'size'        => 'Numbers',
			'text-style'  => 'Text Styles',
			'font-family' => 'Font Family',
		) as $key => $title ) {
			$groups[] = array(
				'title'     => $title,
				'key'       => $key,
				'modes'     => array(
					array(
						'title' => 'Default',
						'key'   => 'default',
					),
				),
				'variables' => array(),
			);
		}
		return $groups;
	}

	/**
	 * Validate a class name.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function class_name( $name ) {
		$name = strtolower( trim( (string) $name ) );
		$name = str_replace( ' ', '-', $name );
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,60}$/', $name ) ) {
			throw new \InvalidArgumentException( 'Class names must start with a letter and use only letters, numbers, hyphens, and underscores.' );
		}
		return $name;
	}

	/**
	 * Default viewport controller. Kirki <= 6.4.4 exposed
	 * HelperFunctions::get_initial_view_ports(); 6.4.5 moved it to
	 * GlobalDataManager::get_initial_viewports() behind the GlobalData facade.
	 *
	 * @return array
	 */
	public static function initial_viewports() {
		if ( method_exists( '\Kirki\HelperFunctions', 'get_initial_view_ports' ) ) {
			return \Kirki\HelperFunctions::get_initial_view_ports();
		}
		if ( class_exists( '\Kirki\App\Managers\GlobalDataManager' ) && method_exists( '\Kirki\App\Managers\GlobalDataManager', 'get_initial_viewports' ) ) {
			try {
				return \Kirki\App\Supports\Facades\GlobalData::get_initial_viewports();
			} catch ( \Throwable $e ) {
				return array();
			}
		}
		return array();
	}
}

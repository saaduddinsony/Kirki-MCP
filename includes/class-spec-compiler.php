<?php
/**
 * Turns a small layout spec into a Kirki element graph and style blocks.
 *
 * The saved shape matches elements the Kirki 6.4 editor inserts: visibility,
 * collapse, name, title, properties, styleIds, className, source, id, parentId,
 * and children plus template_mounted on containers. Style blocks use type
 * "class" and a variant map whose keys are viewport names (md, tablet, mobile).
 *
 * @package KirkiMCP
 */

namespace KirkiMCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Spec compiler.
 */
class Spec_Compiler {

	const MAX_ELEMENTS = 400;
	const MAX_SECTIONS = 40;

	/**
	 * Element types an agent may create.
	 *
	 * @return string[]
	 */
	public static function element_types() {
		return array( 'section', 'div', 'heading', 'paragraph', 'text', 'button', 'image', 'link-block', 'link-text', 'navigation', 'form', 'list', 'video', 'slider', 'tabs' );
	}

	/**
	 * Description returned by the get-element-schema ability.
	 *
	 * @return array
	 */
	public static function schema() {
		return array(
			'element_types'       => self::element_types(),
			'style_variants'      => Css::variant_vocabulary(),
			'style_variant_notes' => array(
				'md'        => 'Desktop. This is the default viewport.',
				'tablet'    => 'Tablet.',
				'mobile'    => 'Phone.',
				'md_hover'  => 'Desktop hover. tablet_hover and mobile_hover work the same way.',
				'md_active' => 'Desktop active.',
			),
			'notes'               => array(
				'styles are ordinary CSS declaration lists, such as "color:#fff;padding:24px;". On an element that also has classes, only these declarations are stored, and they override the class.',
				'A section key or anchor becomes the HTML id. link_key points a button or link at that section.',
				'classes is a list of global class names from upsert-global-class.',
				'navigation items are {text, href or link_key}. The menu stays visible at every width.',
				'form fields are {name, label, type, required, options}. Types: text, email, tel, url, textarea, select, checkbox, radio. success_message and error_message are shown after submit.',
				'video uses src (https URL). slider slides are {elements, styles, title}. tabs are {title, elements} and optional active (0-based index). These match the free Kirki 6.4.4 renderer.',
				'A list is a paragraph with isTextList and one item per line. Kirki 6.4.4 turns that into a ul or ol. It adds span wrappers only while splitting text for an animation, so items stay plain text here.',
				'SVG viewBox defaults and the Lottie auto-init lockdown live in the Kirki 6.4.4 editor and preview. This spec does not emit svg or lottie elements and does not turn Lottie expression evaluation back on.',
				'hide_on is md, tablet, or mobile. inline mixes strings and {text, href} links inside a paragraph.',
				'Do not send raw Kirki JSON. Use this spec.',
			),
			'section'             => array(
				'key'      => 'Optional stable name. Becomes the HTML id and a link_key target.',
				'anchor'   => 'HTML id. Overrides key. Repeated titles are allowed; explicit anchors must be unique.',
				'tag'      => 'section, div, main, header, footer, or aside. Default section.',
				'styles'   => 'Map of variant key to CSS declarations.',
				'classes'  => 'Global class names.',
				'elements' => 'Child elements, including navigation, form, list, and link-text.',
			),
			'element'             => array(
				'type'            => 'section, div, heading, paragraph, text, link-text, button, image, link-block, navigation, form, list, video, slider, or tabs.',
				'text'            => 'Plain text for heading, paragraph, text, and button.',
				'tag'             => 'Heading level or an allowed tag for the type.',
				'href'            => 'http(s) URL, mailto, tel, or site-relative path.',
				'link_key'        => 'Key of a section on this page.',
				'target'          => '_self or _blank.',
				'src'             => 'Image URL.',
				'alt'             => 'Image alt text.',
				'attachment_id'   => 'WordPress attachment id for an image.',
				'styles'          => 'Variant CSS map.',
				'classes'         => 'Global class names.',
				'elements'        => 'Children of div, section, link-block, and form.',
				'items'           => 'Navigation items or list items.',
				'inline'          => 'Mixed text and links for heading, paragraph, or text.',
				'fields'          => 'Form fields.',
				'success_message' => 'Text shown after a form submits.',
				'error_message'   => 'Text shown when a form submit fails.',
				'hide_on'         => 'Viewports to hide: md, tablet, mobile.',
				'anchor'          => 'Explicit HTML id.',
			),
		);
	}

	/**
	 * Compile top-level sections.
	 *
	 * @param array $sections Section specs.
	 * @return array{blocks:array,styles:array,body_children:array,keys:array}
	 */
	public static function compile_sections( array $sections ) {
		if ( count( $sections ) > self::MAX_SECTIONS ) {
			throw new \InvalidArgumentException( 'A page can contain at most ' . self::MAX_SECTIONS . ' sections per call.' );
		}

		$keys  = array();
		$count = 0;
		self::reset_section_fallbacks();
		self::reserve_keys( $sections, $keys, true );

		$blocks   = array();
		$styles   = array();
		$children = array();

		foreach ( $sections as $section ) {
			if ( ! is_array( $section ) ) {
				throw new \InvalidArgumentException( 'Each section must be an object.' );
			}
			$section['type'] = 'section';
			$children[]      = self::compile_element( $section, 'body', $blocks, $styles, $keys, $count );
		}

		return array(
			'blocks'        => $blocks,
			'styles'        => $styles,
			'body_children' => $children,
			'keys'          => $keys,
		);
	}

	/**
	 * Compile one element and its descendants.
	 *
	 * @param array  $spec Element spec.
	 * @param string $parent_id Parent element id.
	 * @return array{blocks:array,styles:array,root_id:string,keys:array}
	 */
	public static function compile_element_tree( array $spec, $parent_id ) {
		$keys  = array();
		$count = 0;
		self::reset_section_fallbacks();
		self::reserve_keys( array( $spec ), $keys, false );

		$blocks = array();
		$styles = array();
		$id     = self::compile_element( $spec, $parent_id, $blocks, $styles, $keys, $count );

		return array(
			'blocks'  => $blocks,
			'styles'  => $styles,
			'root_id' => $id,
			'keys'    => $keys,
		);
	}

	/**
	 * Plain text stored in properties.contents. Kirki escapes it at render time.
	 *
	 * @param mixed $text Raw text.
	 * @return string
	 */
	public static function plain_text( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $text ) ) );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text );
		if ( strlen( $text ) > 5000 ) {
			throw new \InvalidArgumentException( 'Text is longer than 5000 characters.' );
		}
		return $text;
	}

	/**
	 * A label Kirki may print unescaped as an HTML id.
	 *
	 * Section titles and symbol names become id="…" with no escaping.
	 * Only letters, numbers, spaces, dots, underscores, and hyphens are kept.
	 *
	 * @param mixed $text Raw label.
	 * @return string
	 */
	public static function safe_label( $text ) {
		$text = self::plain_text( $text );
		$text = self::transliterate( $text );
		$text = preg_replace( '/[^A-Za-z0-9 _.-]/', '', $text );
		return trim( preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * Fold Latin accents into ASCII. Other scripts are left for the caller to replace.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function transliterate( $text ) {
		$letters = array(
			'À' => 'A',
			'Á' => 'A',
			'Â' => 'A',
			'Ã' => 'A',
			'Ä' => 'A',
			'Å' => 'A',
			'Æ' => 'AE',
			'à' => 'a',
			'á' => 'a',
			'â' => 'a',
			'ã' => 'a',
			'ä' => 'a',
			'å' => 'a',
			'æ' => 'ae',
			'È' => 'E',
			'É' => 'E',
			'Ê' => 'E',
			'Ë' => 'E',
			'è' => 'e',
			'é' => 'e',
			'ê' => 'e',
			'ë' => 'e',
			'Ì' => 'I',
			'Í' => 'I',
			'Î' => 'I',
			'Ï' => 'I',
			'ì' => 'i',
			'í' => 'i',
			'î' => 'i',
			'ï' => 'i',
			'Ò' => 'O',
			'Ó' => 'O',
			'Ô' => 'O',
			'Õ' => 'O',
			'Ö' => 'O',
			'Ø' => 'O',
			'ò' => 'o',
			'ó' => 'o',
			'ô' => 'o',
			'õ' => 'o',
			'ö' => 'o',
			'ø' => 'o',
			'Ù' => 'U',
			'Ú' => 'U',
			'Û' => 'U',
			'Ü' => 'U',
			'ù' => 'u',
			'ú' => 'u',
			'û' => 'u',
			'ü' => 'u',
			'Ý' => 'Y',
			'ý' => 'y',
			'ÿ' => 'y',
			'Ñ' => 'N',
			'ñ' => 'n',
			'Ç' => 'C',
			'ç' => 'c',
			'ß' => 'ss',
			'Œ' => 'OE',
			'œ' => 'oe',
		);
		return strtr( $text, $letters );
	}

	/**
	 * Next fallback id when a section title has no Latin letters left.
	 *
	 * @return string
	 */
	public static function fallback_section_title() {
		++self::$section_fallbacks;
		return 'section-' . self::$section_fallbacks;
	}

	/**
	 * Start fallback numbering again for a new compile.
	 *
	 * @return void
	 */
	public static function reset_section_fallbacks() {
		self::$section_fallbacks = 0;
	}

	/**
	 * @var int
	 */
	private static $section_fallbacks = 0;

	/**
	 * The HTML id Kirki derives: lower case, spaces become hyphens.
	 *
	 * @param mixed $text Raw anchor or title.
	 * @return string
	 */
	public static function anchor_slug( $text ) {
		$text = strtolower( self::safe_label( $text ) );
		$text = preg_replace( '/\s+/', '-', $text );
		$text = preg_replace( '/-+/', '-', $text );
		return trim( $text, '-' );
	}

	/**
	 * Allowed tag for an element type.
	 *
	 * @param string $type Element name.
	 * @param string $tag Requested tag.
	 * @return string
	 */
	public static function tag_for( $type, $tag ) {
		$allowed = array(
			'section'    => array( 'section', 'div', 'main', 'header', 'footer', 'aside' ),
			'div'        => array( 'div', 'section', 'main', 'header', 'footer', 'aside' ),
			'heading'    => array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ),
			'paragraph'  => array( 'p', 'span' ),
			'text'       => array( 'span' ),
			'button'     => array( 'button', 'a' ),
			'link-block' => array( 'a' ),
			'image'      => array( 'img' ),
		);
		$tag     = strtolower( trim( (string) $tag ) );
		if ( ! isset( $allowed[ $type ] ) || ! in_array( $tag, $allowed[ $type ], true ) ) {
			throw new \InvalidArgumentException( 'Tag "' . $tag . '" is not allowed on a ' . $type . '.' );
		}
		return $tag;
	}

	/**
	 * Assign ids to keys before compiling, so link_key can point forward.
	 *
	 * @param array $elements Specs.
	 * @param array $keys Key map, by reference.
	 * @param bool  $force_section Whether the top level is sections.
	 * @return void
	 */
	private static function reserve_keys( array $elements, array &$keys, $force_section ) {
		unset( $force_section );
		$used = array();
		foreach ( $keys as $id ) {
			$used[ $id ] = true;
		}
		self::reserve_keys_into( $elements, $keys, $used );
	}

	/**
	 * @param array $elements Specs.
	 * @param array $keys Key map.
	 * @param array $used Ids already assigned.
	 * @return void
	 */
	private static function reserve_keys_into( array $elements, array &$keys, array &$used ) {
		foreach ( $elements as $spec ) {
			if ( ! is_array( $spec ) ) {
				continue;
			}
			if ( ! empty( $spec['key'] ) ) {
				$key = self::key_name( $spec['key'] );
				if ( isset( $keys[ $key ] ) ) {
					throw new \InvalidArgumentException( 'Duplicate key "' . $key . '".' );
				}
				$id           = Ids::make( $used );
				$keys[ $key ] = $id;
				$used[ $id ]  = true;
			}
			foreach ( array( 'elements', 'inline', 'items' ) as $child_key ) {
				if ( ! empty( $spec[ $child_key ] ) && is_array( $spec[ $child_key ] ) ) {
					self::reserve_keys_into( $spec[ $child_key ], $keys, $used );
				}
			}
		}
	}

	/**
	 * Compile one element into $blocks and $styles.
	 *
	 * @param array  $spec Spec.
	 * @param string $parent_id Parent id.
	 * @param array  $blocks Block map.
	 * @param array  $styles Style map.
	 * @param array  $keys Reserved keys.
	 * @param int    $count Element counter.
	 * @return string New element id.
	 */
	private static function compile_element( array $spec, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		++$count;
		if ( $count > self::MAX_ELEMENTS ) {
			throw new \InvalidArgumentException( 'A page can contain at most ' . self::MAX_ELEMENTS . ' elements per call.' );
		}

		$type = isset( $spec['type'] ) ? (string) $spec['type'] : '';
		if ( ! in_array( $type, self::element_types(), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported element type "' . $type . '".' );
		}

		if ( ! empty( $spec['key'] ) ) {
			$id = $keys[ self::key_name( $spec['key'] ) ];
		} else {
			$id = Ids::make( $blocks );
		}

		$has_classes = ( ! empty( $spec['classes'] ) && is_array( $spec['classes'] ) ) || ( ! empty( $spec['class_ids'] ) && is_array( $spec['class_ids'] ) );
		$style_id    = self::add_style(
			$styles,
			self::variants_for(
				$type,
				isset( $spec['styles'] ) ? $spec['styles'] : array(),
				$has_classes,
				isset( $spec['hide_on'] ) ? $spec['hide_on'] : array()
			)
		);

		$anchor = self::anchor_for( $spec );
		$block  = array(
			'visibility' => true,
			'collapse'   => false,
			'name'       => 'list' === $type ? 'paragraph' : $type,
			'title'      => self::title_for( $type, $spec ),
			'properties' => self::properties_for( $type, $spec, $keys ),
			'styleIds'   => array( $style_id ),
			'className'  => '',
			'source'     => 'kirki',
			'id'         => $id,
			'parentId'   => (string) $parent_id,
		);

		if ( ! empty( $spec['class_ids'] ) && is_array( $spec['class_ids'] ) ) {
			$class_ids = array();
			foreach ( $spec['class_ids'] as $class_id ) {
				$class_ids[] = self::class_id( $class_id );
			}
			$block['properties']['classesIds'] = $class_ids;
		}

		if ( '' !== $anchor ) {
			$block['properties']['explicitAnchor'] = $anchor;
			if ( 'section' !== $type ) {
				if ( ! isset( $block['properties']['customAttributes'] ) || ! is_array( $block['properties']['customAttributes'] ) ) {
					$block['properties']['customAttributes'] = array();
				}
				$block['properties']['customAttributes']['id'] = $anchor;
			}
		}

		if ( in_array( $type, array( 'section', 'div', 'link-block' ), true ) ) {
			$child_ids = array();
			$nested    = ( isset( $spec['elements'] ) && is_array( $spec['elements'] ) ) ? $spec['elements'] : array();
			foreach ( $nested as $child ) {
				if ( ! is_array( $child ) ) {
					throw new \InvalidArgumentException( 'Each child element must be an object.' );
				}
				$child_ids[] = self::compile_element( $child, $id, $blocks, $styles, $keys, $count );
			}
			$block['children']         = $child_ids;
			$block['template_mounted'] = true;
		}

		if ( in_array( $type, array( 'heading', 'paragraph', 'text' ), true ) && ! empty( $spec['inline'] ) && is_array( $spec['inline'] ) ) {
			$block['properties']['contents'] = self::inline_contents( $spec['inline'], $id, $blocks, $styles, $keys, $count );
		}

		if ( 'navigation' === $type ) {
			$block['children']         = array( self::navigation_items( isset( $spec['items'] ) ? $spec['items'] : array(), $id, $blocks, $styles, $keys, $count ) );
			$block['template_mounted'] = true;
		}

		if ( 'form' === $type ) {
			$child_ids                 = self::form_fields( isset( $spec['fields'] ) ? $spec['fields'] : array(), $id, $blocks, $styles, $keys, $count );
			$child_ids[]               = self::form_notice( $id, 'success-message', isset( $spec['success_message'] ) ? $spec['success_message'] : 'Thanks. We have the message and will write back.', $blocks, $styles );
			$child_ids[]               = self::form_notice( $id, 'error-message', isset( $spec['error_message'] ) ? $spec['error_message'] : 'Something went wrong. Please try again.', $blocks, $styles );
			$child_ids[]               = self::compile_element(
				array(
					'type'   => 'button',
					'text'   => isset( $spec['submit_label'] ) ? $spec['submit_label'] : 'Send',
					'submit' => true,
				),
				$id,
				$blocks,
				$styles,
				$keys,
				$count
			);
			$block['children']         = $child_ids;
			$block['template_mounted'] = true;
		}

		if ( 'slider' === $type ) {
			$block['children']         = self::slider_slides( isset( $spec['slides'] ) ? $spec['slides'] : array(), $id, $blocks, $styles, $keys, $count );
			$block['template_mounted'] = true;
		}

		if ( 'tabs' === $type ) {
			$block['children']         = self::tabs_children( isset( $spec['tabs'] ) ? $spec['tabs'] : array(), $id, $blocks, $styles, $keys, $count );
			$block['template_mounted'] = true;
		}

		if ( 'button' === $type ) {
			$label = self::plain_text( isset( $spec['text'] ) ? $spec['text'] : 'Button' );
			if ( '' === $label ) {
				$label = 'Button';
			}
			$block['properties']['contents'] = array( $label );
			$text_id                         = Ids::make( $blocks );
			$text_style                      = self::add_style(
				$styles,
				array(
					'md' => 'font-family:inherit;font-size:inherit;font-weight:inherit;line-height:inherit;color:inherit;margin:0;padding:0;',
				)
			);
			$blocks[ $text_id ]              = array(
				'visibility' => true,
				'collapse'   => false,
				'name'       => 'text',
				'title'      => 'Text',
				'properties' => array(
					'contents' => array( $label ),
					'tag'      => 'span',
				),
				'styleIds'   => array( $text_style ),
				'className'  => '',
				'source'     => 'kirki',
				'id'         => $text_id,
				'parentId'   => $id,
			);
			$block['children']               = array( $text_id );
			$block['template_mounted']       = true;
			++$count;
		}

		$blocks[ $id ] = $block;
		return $id;
	}

	/**
	 * Runtime properties for one element.
	 *
	 * @param string $type Element type.
	 * @param array  $spec Spec.
	 * @param array  $keys Reserved keys.
	 * @return array
	 */
	private static function properties_for( $type, array $spec, array $keys ) {
		switch ( $type ) {
			case 'section':
				return array(
					'tag' => self::tag_for( 'section', isset( $spec['tag'] ) ? $spec['tag'] : 'section' ),
				);
			case 'div':
				return array(
					'tag' => self::tag_for( 'div', isset( $spec['tag'] ) ? $spec['tag'] : 'div' ),
				);
			case 'heading':
				return array(
					'contents' => array( self::plain_text( isset( $spec['text'] ) ? $spec['text'] : 'Heading' ) ),
					'tag'      => self::tag_for( 'heading', isset( $spec['tag'] ) ? $spec['tag'] : 'h2' ),
				);
			case 'paragraph':
				return array(
					'contents' => array( self::plain_text( isset( $spec['text'] ) ? $spec['text'] : '' ) ),
					'tag'      => self::tag_for( 'paragraph', isset( $spec['tag'] ) ? $spec['tag'] : 'p' ),
				);
			case 'text':
				return array(
					'contents' => array( self::plain_text( isset( $spec['text'] ) ? $spec['text'] : '' ) ),
					'tag'      => 'span',
				);
			case 'list':
				// Kirki 6.4.4 still stores text lists as one paragraph (isTextList)
				// whose contents are split on newlines. The preview adds the ul/ol
				// and any animation spans. Do not store those spans.
				$items = isset( $spec['items'] ) && is_array( $spec['items'] ) ? $spec['items'] : array();
				$lines = array();
				foreach ( $items as $item ) {
					if ( ! is_string( $item ) && ! is_numeric( $item ) ) {
						throw new \InvalidArgumentException( 'List items must be text.' );
					}
					$line = self::plain_text( (string) $item );
					if ( '' !== $line ) {
						$lines[] = $line;
					}
				}
				if ( ! $lines ) {
					throw new \InvalidArgumentException( 'A list needs at least one item.' );
				}
				return array(
					'contents'      => array( implode( "\n", $lines ) ),
					'tag'           => 'p',
					'isTextList'    => true,
					'listStyleType' => ! empty( $spec['ordered'] ) ? 'decimal' : 'disc',
				);
			case 'link-text':
				$href = self::href_for( $spec, $keys );
				return array(
					'contents'   => array( self::plain_text( isset( $spec['text'] ) ? $spec['text'] : 'Link' ) ),
					'tag'        => 'a',
					'type'       => $href['type'],
					'attributes' => array(
						'href'   => $href['href'],
						'target' => self::target_for( $spec ),
					),
				);
			case 'navigation':
				return array(
					'tag'        => 'nav',
					'navigation' => array(
						'version'     => 'v2',
						'hamburger'   => false,
						'editorProps' => array(
							'activeNavigationItemId' => '',
							'showOverlay'            => false,
						),
					),
				);
			case 'form':
				$email = isset( $spec['email'] ) ? trim( (string) $spec['email'] ) : '';
				if ( ! preg_match( '/^[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}$/i', $email ) ) {
					throw new \InvalidArgumentException( 'A form needs an email address for delivery.' );
				}
				$subject = self::plain_text( isset( $spec['subject'] ) ? $spec['subject'] : 'New form submission' );
				return array(
					'tag'        => 'form',
					'form'       => array(
						'actions'       => array(
							array(
								'type'      => 'email',
								'title'     => 'Email',
								'emailList' => $email,
								'replyTo'   => '',
								'name'      => '',
								'subject'   => $subject,
								'body'      => '',
							),
						),
						'onSubmit'      => array(
							'type'  => 'show-notification',
							'value' => array(
								'state' => 'success',
							),
						),
						'maxEntry'      => array(
							'restricted' => false,
							'value'      => '',
						),
						'responseLimit' => array(
							'restricted' => false,
							'value'      => '',
						),
						'saveData'      => true,
					),
					'attributes' => array(
						'name' => self::form_name( isset( $spec['name'] ) ? $spec['name'] : 'Contact' ),
					),
				);
			case 'image':
				$attachment = isset( $spec['attachment_id'] ) ? (int) $spec['attachment_id'] : 0;
				return array(
					'tag'              => 'img',
					'noEndTag'         => true,
					'type'             => 'href',
					'load'             => 'lazy',
					'hiDPIStatus'      => false,
					'width'            => array(
						'value' => 'auto',
						'unit'  => '',
					),
					'height'           => array(
						'value' => 'auto',
						'unit'  => '',
					),
					'wp_attachment_id' => $attachment > 0 ? $attachment : 0,
					'attributes'       => array(
						'src'    => Css::url( isset( $spec['src'] ) ? $spec['src'] : '' ),
						'alt'    => self::plain_text( isset( $spec['alt'] ) ? $spec['alt'] : '' ),
						'href'   => '',
						'target' => '',
					),
				);
			case 'button':
				if ( ! empty( $spec['submit'] ) ) {
					return array(
						'tag'        => 'button',
						'attributes' => array(
							'type'   => 'submit',
							'href'   => '',
							'target' => '',
						),
					);
				}
				// Fall through to the link button.
			case 'link-block':
				$href = self::href_for( $spec, $keys );
				$link = array(
					'tag'        => 'button' === $type ? 'button' : 'a',
					'type'       => $href['type'],
					'attributes' => array(
						'href'   => $href['href'],
						'target' => self::target_for( $spec ),
					),
				);
				if ( 'link-block' === $type ) {
					$link['isActive'] = false;
					$link['preload']  = 'default';
				}
				if ( '_blank' === $link['attributes']['target'] ) {
					$link['attributes']['rel'] = 'noopener noreferrer';
				}
				return $link;
			case 'video':
				$src = Css::url( isset( $spec['src'] ) ? $spec['src'] : ( isset( $spec['href'] ) ? $spec['href'] : '' ) );
				if ( '' === $src ) {
					throw new \InvalidArgumentException( 'A video needs an https src URL.' );
				}
				return array(
					'tag'        => 'div',
					'attributes' => array(
						'src' => $src,
					),
				);
			case 'slider':
				return array(
					'tag' => 'div',
				);
			case 'tabs':
				$active = isset( $spec['active'] ) ? (int) $spec['active'] : 0;
				if ( $active < 0 ) {
					$active = 0;
				}
				return array(
					'tag'        => 'div',
					'active_tab' => $active,
				);
		}

		throw new \InvalidArgumentException( 'Unsupported element type.' );
	}

	/**
	 * Resolve a button or link href.
	 *
	 * @param array $spec Spec.
	 * @param array $keys Key map.
	 * @return array{type:string,href:string}
	 */
	private static function href_for( array $spec, array $keys ) {
		if ( ! empty( $spec['link_key'] ) ) {
			$key = self::key_name( $spec['link_key'] );
			if ( ! isset( $keys[ $key ] ) ) {
				throw new \InvalidArgumentException( 'Unknown link_key "' . $key . '".' );
			}
			return array(
				'type' => 'section',
				'href' => $keys[ $key ],
			);
		}

		if ( ! empty( $spec['href'] ) ) {
			return array(
				'type' => 'href',
				'href' => Css::url( $spec['href'] ),
			);
		}

		return array(
			'type' => 'href',
			'href' => '',
		);
	}

	/**
	 * Link target.
	 *
	 * @param array $spec Spec.
	 * @return string
	 */
	private static function target_for( array $spec ) {
		$target = isset( $spec['target'] ) ? (string) $spec['target'] : '';
		if ( '' === $target || '_self' === $target ) {
			return '';
		}
		if ( '_blank' === $target ) {
			return '_blank';
		}
		throw new \InvalidArgumentException( 'target must be _self or _blank.' );
	}

	/**
	 * Build the variant map for a new element.
	 *
	 * @param string $type Element type.
	 * @param mixed  $styles Agent styles.
	 * @param bool   $has_classes Element uses a global class.
	 * @param mixed  $hide_on Viewports to hide.
	 * @return array
	 */
	private static function variants_for( $type, $styles, $has_classes = false, $hide_on = array() ) {
		$defaults = self::default_variants();
		// Kirki prints a global class and the element's own rule at the same
		// specificity. The local rule is what was covering the class, so a
		// classed element starts from an empty rule and only keeps the styles
		// the agent set on that element.
		$variants = $has_classes ? array() : ( isset( $defaults[ $type ] ) ? $defaults[ $type ] : array( 'md' => '' ) );

		if ( is_array( $styles ) ) {
			foreach ( $styles as $key => $css ) {
				$key = Css::variant_key( $key );
				$css = Css::sanitize( $css );
				if ( '' === $css ) {
					continue;
				}
				if ( $has_classes ) {
					$css = self::mark_important( $css );
				}
				if ( isset( $variants[ $key ] ) && '' !== $variants[ $key ] ) {
					$variants[ $key ] = rtrim( $variants[ $key ], ';' ) . ';' . $css;
				} else {
					$variants[ $key ] = $css;
				}
			}
		}

		if ( is_array( $hide_on ) ) {
			foreach ( $hide_on as $viewport ) {
				$viewport = Css::variant_key( $viewport );
				if ( false !== strpos( $viewport, '_' ) ) {
					throw new \InvalidArgumentException( 'hide_on accepts viewport names such as md, tablet, and mobile.' );
				}
				$hidden = $has_classes ? 'display:none !important;' : 'display:none;';
				if ( isset( $variants[ $viewport ] ) && '' !== $variants[ $viewport ] ) {
					$variants[ $viewport ] = rtrim( $variants[ $viewport ], ';' ) . ';' . $hidden;
				} else {
					$variants[ $viewport ] = $hidden;
				}
			}
		}

		if ( ! $variants ) {
			$variants['md'] = '';
		}

		return $variants;
	}

	/**
	 * Make declarations win over a global class no matter which rule Kirki prints last.
	 *
	 * @param string $css Sanitized declarations.
	 * @return string
	 */
	private static function mark_important( $css ) {
		$parts = explode( ';', $css );
		$out   = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( false === stripos( $part, '!important' ) ) {
				$part .= ' !important';
			}
			$out[] = $part;
		}
		return implode( ';', $out ) . ';';
	}

	/**
	 * Drop Kirki's default declarations for one element type and variant.
	 *
	 * @param string $type Element name.
	 * @param string $variant Variant key.
	 * @param string $css Stored declarations.
	 * @return string
	 */
	public static function without_defaults( $type, $variant, $css ) {
		$defaults = self::default_variants();
		$drop     = array();
		if ( isset( $defaults[ $type ][ $variant ] ) ) {
			foreach ( self::declaration_list( $defaults[ $type ][ $variant ] ) as $declaration ) {
				$drop[ self::normalize_declaration( $declaration ) ] = true;
			}
		}
		$kept = array();
		foreach ( self::declaration_list( $css ) as $declaration ) {
			if ( isset( $drop[ self::normalize_declaration( $declaration ) ] ) ) {
				continue;
			}
			$kept[] = $declaration;
		}
		return $kept ? implode( ';', $kept ) . ';' : '';
	}

	/**
	 * Split a declaration list.
	 *
	 * @param string $css CSS.
	 * @return string[]
	 */
	private static function declaration_list( $css ) {
		$parts = explode( ';', (string) $css );
		$out   = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' !== $part ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * Compare declarations without insignificant whitespace.
	 *
	 * @param string $declaration One declaration.
	 * @return string
	 */
	private static function normalize_declaration( $declaration ) {
		$declaration = strtolower( preg_replace( '/\s+/', '', (string) $declaration ) );
		return str_replace( '!important', '', $declaration );
	}

	/**
	 * Default CSS copied from the Kirki 6.4.2 element definitions.
	 *
	 * @return array
	 */
	private static function default_variants() {
		return array(
			'section'    => array(
				'md' => 'display:flex;width:stretch;height:max-content;',
			),
			'div'        => array(
				'md' => 'display:flex;width:stretch;height:max-content;',
			),
			'heading'    => array(
				'md' => 'font-family:Inter,system-ui,sans-serif;font-size:16px;line-height:130%;width:stretch;height:max-content;font-weight:500;margin:0;padding:0;',
			),
			'paragraph'  => array(
				'md' => 'font-family:Inter,system-ui,sans-serif;font-size:16px;font-weight:400;line-height:150%;width:stretch;height:max-content;margin:0;padding:0;',
			),
			'text'       => array(
				'md' => 'font-family:Inter,system-ui,sans-serif;font-size:16px;font-weight:400;line-height:150%;margin:0;padding:0;',
			),
			'button'     => array(
				'md'        => 'cursor:pointer;display:flex;justify-content:center;align-items:center;gap:10px;width:max-content;height:40px;background-color:rgba(0, 0, 0, 0.8);color:#ffffff;font-size:16px;font-family:Inter,system-ui,sans-serif;padding-left:20px;padding-right:20px;border-radius:8px;outline:none;border:none;text-decoration:none;margin:0;',
				'md_hover'  => 'background-color:rgba(0, 0, 0, 1);',
				'md_active' => 'background-color:rgba(0, 0, 0, 0.6);',
			),
			'image'      => array(
				'md' => 'object-fit:cover;width:stretch;height:max-content;display:block;margin:0;padding:0;',
			),
			'link-block' => array(
				'md' => 'margin:0;padding:0;text-decoration:none;display:flex;width:stretch;height:max-content;',
			),
		);
	}

	/**
	 * Insert a style block and return its id.
	 *
	 * @param array $styles Style map.
	 * @param array $variants Variant map.
	 * @return string
	 */
	private static function add_style( array &$styles, array $variants ) {
		$id            = Ids::make( $styles );
		$styles[ $id ] = array(
			'id'        => $id,
			'type'      => 'class',
			'name'      => $id,
			'isDefault' => false,
			'variant'   => $variants,
		);
		return $id;
	}

	/**
	 * Human title stored on the element.
	 *
	 * @param string $type Element type.
	 * @param array  $spec Spec.
	 * @return string
	 */
	private static function title_for( $type, array $spec ) {
		$anchor = self::anchor_for( $spec );
		if ( '' !== $anchor ) {
			return $anchor;
		}
		if ( ! empty( $spec['title'] ) ) {
			$title = ( 'section' === $type ) ? self::safe_label( $spec['title'] ) : self::plain_text( $spec['title'] );
			if ( '' !== $title ) {
				return $title;
			}
		}
		if ( 'section' === $type && ! empty( $spec['title'] ) ) {
			return self::fallback_section_title();
		}
		$names = array(
			'section'    => 'Section',
			'div'        => 'Frame',
			'heading'    => 'Heading',
			'paragraph'  => 'Paragraph',
			'text'       => 'Text',
			'button'     => 'Button',
			'image'      => 'Image',
			'link-block' => 'Link',
			'link-text'  => 'Link',
			'navigation' => 'Navigation',
			'form'       => 'Form',
			'list'       => 'List',
			'video'      => 'Video',
			'slider'     => 'Slider',
			'tabs'       => 'Tabs',
		);
		return isset( $names[ $type ] ) ? $names[ $type ] : 'Element';
	}

	/**
	 * Anchor slug. Kirki turns a section title into the HTML id.
	 *
	 * @param array $spec Spec.
	 * @return string
	 */
	private static function anchor_for( array $spec ) {
		if ( ! empty( $spec['anchor'] ) ) {
			$slug = self::anchor_slug( $spec['anchor'] );
		} elseif ( ! empty( $spec['key'] ) ) {
			$slug = self::key_name( $spec['key'] );
		} else {
			return '';
		}
		if ( '' === $slug ) {
			throw new \InvalidArgumentException( 'The anchor is empty after removing characters that cannot be used in an HTML id.' );
		}
		return $slug;
	}

	/**
	 * Mixed text and inline links. Links are elements, referenced from contents.
	 *
	 * @param array  $parts Inline parts.
	 * @param string $parent_id Parent element id.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @param array  $keys Keys.
	 * @param int    $count Counter.
	 * @return array
	 */
	private static function inline_contents( array $parts, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		$contents = array();
		foreach ( $parts as $part ) {
			if ( is_string( $part ) ) {
				$contents[] = self::plain_text( $part );
				continue;
			}
			if ( ! is_array( $part ) ) {
				throw new \InvalidArgumentException( 'Each inline part must be text or a link.' );
			}
			$part['type'] = 'link-text';
			$id           = self::compile_element( $part, $parent_id, $blocks, $styles, $keys, $count );
			$contents[]   = array( 'id' => $id );
		}
		return $contents;
	}

	/**
	 * Navigation items wrapper.
	 *
	 * @param array  $items Items.
	 * @param string $parent_id Navigation id.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @param array  $keys Keys.
	 * @param int    $count Counter.
	 * @return string
	 */
	private static function navigation_items( $items, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		if ( ! is_array( $items ) || ! $items ) {
			throw new \InvalidArgumentException( 'A navigation needs at least one item.' );
		}
		$list_id   = Ids::make( $blocks );
		$child_ids = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				throw new \InvalidArgumentException( 'Each navigation item must be an object.' );
			}
			++$count;
			$item_id            = Ids::make( $blocks );
			$link               = $item;
			$link['type']       = 'link-text';
			$link_id            = self::compile_element( $link, $item_id, $blocks, $styles, $keys, $count );
			$blocks[ $item_id ] = self::shell(
				'navigation-item',
				self::plain_text( isset( $item['text'] ) ? $item['text'] : 'Item' ),
				$list_id,
				$item_id,
				array( $link_id ),
				array(
					'tag'            => 'div',
					'navigationItem' => array( 'showNavigationChildrenOn' => 'click' ),
				),
				$styles,
				'display:flex;align-items:center;'
			);
			$child_ids[]        = $item_id;
		}
		$blocks[ $list_id ] = self::shell(
			'navigation-items',
			'Menu',
			$parent_id,
			$list_id,
			$child_ids,
			array(
				'tag'        => 'div',
				'attributes' => array( 'kirki-menu-wrapper' => 'true' ),
			),
			$styles,
			'display:flex;column-gap:20px;row-gap:12px;flex-wrap:wrap;align-items:center;margin:0;padding:0;'
		);
		return $list_id;
	}

	/**
	 * Label and field pairs inside a form.
	 *
	 * @param array  $fields Fields.
	 * @param string $parent_id Form id.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @param array  $keys Keys.
	 * @param int    $count Counter.
	 * @return string[]
	 */
	private static function form_fields( $fields, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		if ( ! is_array( $fields ) || ! $fields ) {
			throw new \InvalidArgumentException( 'A form needs at least one field.' );
		}
		$ids = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				throw new \InvalidArgumentException( 'Each form field must be an object.' );
			}
			$name = isset( $field['name'] ) ? strtolower( (string) $field['name'] ) : '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,40}$/', $name ) ) {
				throw new \InvalidArgumentException( 'Form field names must start with a letter and use only letters, numbers, and underscores.' );
			}
			$label = self::plain_text( isset( $field['label'] ) ? $field['label'] : $name );
			$type  = isset( $field['type'] ) ? (string) $field['type'] : 'text';
			if ( ! in_array( $type, array( 'text', 'email', 'tel', 'url', 'textarea', 'select', 'checkbox', 'radio' ), true ) ) {
				throw new \InvalidArgumentException( 'Form fields must be text, email, tel, url, textarea, select, checkbox, or radio.' );
			}
			++$count;
			$wrap_id             = Ids::make( $blocks );
			$label_id            = Ids::make( $blocks );
			$field_id            = Ids::make( $blocks );
			$input_id            = 'field-' . $parent_id . '-' . $name;
			$label_props         = array(
				'contents'   => array( $label ),
				'tag'        => 'label',
				'attributes' => array( 'for' => $input_id ),
			);
			$blocks[ $label_id ] = self::shell( 'label', $label, $wrap_id, $label_id, array(), $label_props, $styles, 'font-size:14px;font-weight:600;' );
			unset( $blocks[ $label_id ]['children'] );
			$attributes   = array(
				'name'     => $name,
				'id'       => $input_id,
				'required' => ! empty( $field['required'] ),
			);
			$element_name = 'input';
			if ( 'textarea' === $type ) {
				$field_props  = array(
					'tag'        => 'textarea',
					'attributes' => $attributes,
				);
				$element_name = 'textarea';
			} elseif ( 'select' === $type ) {
				$field_props  = array(
					'tag'        => 'select',
					'attributes' => $attributes,
					'options'    => array(
						'list'           => self::choice_list( isset( $field['options'] ) ? $field['options'] : array(), 'contents' ),
						'selectedOption' => '',
					),
				);
				$element_name = 'select';
			} elseif ( 'radio' === $type ) {
				$field_props  = array(
					'tag'        => 'div',
					'attributes' => array(
						'name'     => $name,
						'id'       => $input_id,
						'required' => ! empty( $field['required'] ),
					),
					'data'       => array(
						'child' => self::choice_list( isset( $field['options'] ) ? $field['options'] : array(), 'content', true ),
					),
				);
				$element_name = 'radio-group';
			} elseif ( 'checkbox' === $type ) {
				$attributes['type']  = 'checkbox';
				$attributes['value'] = '1';
				$field_props         = array(
					'tag'        => 'input',
					'attributes' => $attributes,
				);
				$element_name        = 'checkbox-element';
			} else {
				$attributes['type'] = $type;
				$field_props        = array(
					'tag'        => 'input',
					'noEndTag'   => true,
					'attributes' => $attributes,
				);
			}
			$blocks[ $field_id ] = self::shell( $element_name, $label, $wrap_id, $field_id, array(), $field_props, $styles, 'width:100%;' );
			unset( $blocks[ $field_id ]['children'] );
			self::apply_field_classes( $field, $blocks[ $field_id ], $styles );
			$blocks[ $wrap_id ] = self::shell( 'div', $label, $parent_id, $wrap_id, array( $label_id, $field_id ), array( 'tag' => 'div' ), $styles, 'display:flex;flex-direction:column;gap:8px;width:100%;' );
			$ids[]              = $wrap_id;
		}
		return $ids;
	}

	/**
	 * Put resolved global classes on the field control.
	 *
	 * Class names that were never resolved are an error, not a silent skip.
	 *
	 * @param array $field Field spec.
	 * @param array $block Field element, by reference.
	 * @param array $styles Style blocks, by reference.
	 * @return void
	 */
	private static function apply_field_classes( array $field, array &$block, array &$styles ) {
		if ( ! empty( $field['class_ids'] ) && is_array( $field['class_ids'] ) ) {
			$ids = array();
			foreach ( $field['class_ids'] as $class_id ) {
				$ids[] = self::class_id( $class_id );
			}
			$block['properties']['classesIds'] = $ids;
			$style_ids                         = isset( $block['styleIds'] ) && is_array( $block['styleIds'] ) ? $block['styleIds'] : array();
			foreach ( $style_ids as $style_id ) {
				if ( empty( $styles[ $style_id ]['variant'] ) || ! is_array( $styles[ $style_id ]['variant'] ) ) {
					continue;
				}
				foreach ( array_keys( $styles[ $style_id ]['variant'] ) as $variant ) {
					$styles[ $style_id ]['variant'][ $variant ] = '';
				}
			}
			return;
		}
		if ( ! empty( $field['classes'] ) ) {
			throw new \InvalidArgumentException( 'A form field class was not applied. Create the global class first, then pass it by name.' );
		}
	}

	/**
	 * A hidden form message Kirki shows after submit.
	 *
	 * @param string $parent_id Form id.
	 * @param string $role success-message or error-message.
	 * @param string $text Message.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @return string
	 */
	private static function form_notice( $parent_id, $role, $text, array &$blocks, array &$styles ) {
		$text               = self::plain_text( $text );
		$notice_id          = Ids::make( $blocks );
		$copy_id            = Ids::make( $blocks );
		$blocks[ $copy_id ] = self::shell(
			'paragraph',
			'Message',
			$notice_id,
			$copy_id,
			array(),
			array(
				'contents' => array( $text ),
				'tag'      => 'p',
			),
			$styles,
			'margin:0;'
		);
		unset( $blocks[ $copy_id ]['children'] );
		$blocks[ $notice_id ] = self::shell(
			'div',
			'success-message' === $role ? 'Success message' : 'Error message',
			$parent_id,
			$notice_id,
			array( $copy_id ),
			array(
				'tag'        => 'div',
				'attributes' => array( 'kirki-form' => $role ),
			),
			$styles,
			'display:none;'
		);
		return $notice_id;
	}

	/**
	 * Options for a select or radio field.
	 *
	 * @param mixed  $options Spec options.
	 * @param string $text_key contents or content.
	 * @param bool   $checked Include a checked flag.
	 * @return array
	 */
	private static function choice_list( $options, $text_key, $checked = false ) {
		if ( ! is_array( $options ) || ! $options ) {
			throw new \InvalidArgumentException( 'Select and radio fields need an options list.' );
		}
		$list = array();
		foreach ( $options as $option ) {
			if ( is_string( $option ) ) {
				$value = self::option_value( $option );
				$label = self::option_label( $option );
			} elseif ( is_array( $option ) ) {
				$value = self::option_value( isset( $option['value'] ) ? $option['value'] : '' );
				$label = self::option_label( isset( $option['label'] ) ? $option['label'] : $value );
			} else {
				throw new \InvalidArgumentException( 'Each option must be text or an object with value and label.' );
			}
			$item = array(
				'value'   => $value,
				$text_key => $label,
			);
			if ( $checked ) {
				$item['checked'] = false;
			}
			$list[] = $item;
		}
		return $list;
	}

	/**
	 * Option values are printed inside single-quoted attributes with no escaping.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function option_value( $value ) {
		if ( is_array( $value ) || is_object( $value ) || null === $value || is_bool( $value ) ) {
			throw new \InvalidArgumentException( 'An option value must be text. Arrays and other non-text values are not accepted.' );
		}
		$value = self::plain_text( $value );
		if ( false !== strpos( $value, "'" ) ) {
			throw new \InvalidArgumentException( 'An option value cannot contain an apostrophe. Kirki prints the value inside single quotes with no escaping.' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9 _.,:@+\/-]{1,100}$/', $value ) ) {
			throw new \InvalidArgumentException( 'An option value may only contain letters, numbers, spaces, and . , : @ + / -. Quotes and markup are not allowed.' );
		}
		return $value;
	}

	/**
	 * A global class id supplied directly, rather than resolved from a name.
	 *
	 * @param mixed $value Raw id.
	 * @return string
	 */
	public static function class_id( $value ) {
		if ( is_array( $value ) || is_object( $value ) || null === $value || is_bool( $value ) ) {
			throw new \InvalidArgumentException( 'A global class id must be text.' );
		}
		$value = (string) $value;
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) {
			throw new \InvalidArgumentException( 'A global class id is not valid.' );
		}
		return $value;
	}

	/**
	 * Form names are printed through wp_json_encode into HTML, which does not escape quotes.
	 *
	 * @param mixed $name Raw name.
	 * @return string
	 */
	private static function form_name( $name ) {
		$safe = self::safe_label( $name );
		return '' === $safe ? 'Contact' : $safe;
	}

	/**
	 * Option labels are printed raw, so quotes and markup are stored as entities.
	 *
	 * @param mixed $label Raw label.
	 * @return string
	 */
	private static function option_label( $label ) {
		$label = self::plain_text( $label );
		return str_replace(
			array( '&', '<', '>', '"', "'", '`' ),
			array( '&amp;', '&lt;', '&gt;', '&quot;', '&#039;', '&#96;' ),
			$label
		);
	}

	/**
	 * One stored element plus its local style.
	 *
	 * @param string $name Element name.
	 * @param string $title Title.
	 * @param string $parent_id Parent.
	 * @param string $id Id.
	 * @param array  $children Children.
	 * @param array  $properties Properties.
	 * @param array  $styles Styles.
	 * @param string $css Desktop CSS.
	 * @return array
	 */
	private static function shell( $name, $title, $parent_id, $id, array $children, array $properties, array &$styles, $css ) {
		$style_id = self::add_style( $styles, array( 'md' => $css ) );
		$element  = array(
			'visibility'       => true,
			'collapse'         => false,
			'name'             => $name,
			'title'            => $title,
			'properties'       => $properties,
			'styleIds'         => array( $style_id ),
			'className'        => '',
			'source'           => 'kirki',
			'id'               => $id,
			'parentId'         => $parent_id,
			'template_mounted' => true,
		);
		if ( $children ) {
			$element['children'] = $children;
		}
		return $element;
	}

	/**
	 * Validate a spec key.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	private static function key_name( $key ) {
		$key = strtolower( trim( (string) $key ) );
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,40}$/', $key ) ) {
			throw new \InvalidArgumentException( 'Keys must start with a letter and contain only letters, numbers, hyphens, and underscores.' );
		}
		return $key;
	}

	/**
	 * Manual slider slides. Each slide is a div compiled from elements.
	 *
	 * @param array  $slides Slide specs.
	 * @param string $parent_id Parent id.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @param array  $keys Keys.
	 * @param int    $count Counter.
	 * @return string[] Child ids.
	 */
	private static function slider_slides( $slides, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		if ( ! is_array( $slides ) || ! $slides ) {
			throw new \InvalidArgumentException( 'A slider needs at least one slide.' );
		}
		$ids = array();
		foreach ( $slides as $slide ) {
			if ( ! is_array( $slide ) ) {
				throw new \InvalidArgumentException( 'Each slide must be an object.' );
			}
			$child = array(
				'type'     => 'div',
				'title'    => isset( $slide['title'] ) ? $slide['title'] : 'Slide',
				'styles'   => isset( $slide['styles'] ) ? $slide['styles'] : array(),
				'elements' => isset( $slide['elements'] ) && is_array( $slide['elements'] ) ? $slide['elements'] : array(),
			);
			$ids[] = self::compile_element( $child, $parent_id, $blocks, $styles, $keys, $count );
		}
		return $ids;
	}

	/**
	 * Tab menu and tab panes, matching Kirki 6.4.2 exceptional element names.
	 *
	 * @param array  $tabs Tab specs.
	 * @param string $parent_id Parent id.
	 * @param array  $blocks Blocks.
	 * @param array  $styles Styles.
	 * @param array  $keys Keys.
	 * @param int    $count Counter.
	 * @return string[] Child ids (tab_menu, tab_content).
	 */
	private static function tabs_children( $tabs, $parent_id, array &$blocks, array &$styles, array &$keys, &$count ) {
		if ( ! is_array( $tabs ) || count( $tabs ) < 2 ) {
			throw new \InvalidArgumentException( 'Tabs need at least two tabs, each with a title.' );
		}
		$menu_id    = Ids::make( $blocks );
		$content_id = Ids::make( $blocks );
		$tab_ids    = array();
		$pane_ids   = array();
		foreach ( $tabs as $index => $tab ) {
			if ( ! is_array( $tab ) ) {
				throw new \InvalidArgumentException( 'Each tab must be an object.' );
			}
			$title = self::plain_text( isset( $tab['title'] ) ? $tab['title'] : '' );
			if ( '' === $title ) {
				throw new \InvalidArgumentException( 'Each tab needs a title.' );
			}
			$tab_id            = Ids::make( $blocks );
			$pane_id           = Ids::make( $blocks );
			$blocks[ $tab_id ] = array(
				'visibility' => true,
				'collapse'   => false,
				'name'       => 'tab',
				'title'      => $title,
				'properties' => array(
					'tag'      => 'div',
					'contents' => array( $title ),
				),
				'styleIds'   => array(),
				'className'  => '',
				'source'     => 'kirki',
				'id'         => $tab_id,
				'parentId'   => $menu_id,
				'children'   => array(),
			);
			$child_ids         = array();
			$elements          = isset( $tab['elements'] ) && is_array( $tab['elements'] ) ? $tab['elements'] : array();
			foreach ( $elements as $child ) {
				if ( ! is_array( $child ) ) {
					throw new \InvalidArgumentException( 'Each tab element must be an object.' );
				}
				$child_ids[] = self::compile_element( $child, $pane_id, $blocks, $styles, $keys, $count );
			}
			$blocks[ $pane_id ] = array(
				'visibility' => true,
				'collapse'   => false,
				'name'       => 'tab_pane',
				'title'      => $title,
				'properties' => array(
					'tag' => 'div',
				),
				'styleIds'   => array(),
				'className'  => '',
				'source'     => 'kirki',
				'id'         => $pane_id,
				'parentId'   => $content_id,
				'children'   => $child_ids,
			);
			$tab_ids[]          = $tab_id;
			$pane_ids[]         = $pane_id;
			++$count;
		}
		$blocks[ $menu_id ]    = array(
			'visibility'       => true,
			'collapse'         => false,
			'name'             => 'tab_menu',
			'title'            => 'Tab menu',
			'properties'       => array( 'tag' => 'div' ),
			'styleIds'         => array(),
			'className'        => '',
			'source'           => 'kirki',
			'id'               => $menu_id,
			'parentId'         => $parent_id,
			'children'         => $tab_ids,
			'template_mounted' => true,
		);
		$blocks[ $content_id ] = array(
			'visibility'       => true,
			'collapse'         => false,
			'name'             => 'tab_content',
			'title'            => 'Tab content',
			'properties'       => array( 'tag' => 'div' ),
			'styleIds'         => array(),
			'className'        => '',
			'source'           => 'kirki',
			'id'               => $content_id,
			'parentId'         => $parent_id,
			'children'         => $pane_ids,
			'template_mounted' => true,
		);
		return array( $menu_id, $content_id );
	}
}

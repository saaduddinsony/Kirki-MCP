<?php
/**
 * Kirki 6.4.4 and Kirki eCommerce 1.0.3 compatibility guards.
 *
 * @package KirkiMCP
 */

use KirkiMCP\Compatibility;
use KirkiMCP\Document;
use KirkiMCP\Ecommerce_Repository;
use KirkiMCP\Spec_Compiler;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the 6.4.4 / 1.0.3 adjustments.
 */
class Compatibility644Test extends TestCase {

	/**
	 * The public report names the releases this plugin was checked against.
	 */
	public function test_report_names_the_tested_releases() {
		$report = Compatibility::report();
		$this->assertSame( '6.4.4', $report['tested_kirki'] );
		$this->assertSame( '6.4.4', $report['tested_kirki_pro'] );
		$this->assertFalse( $report['kirki_pro_package_verified'] );
		$this->assertSame( '7.1.5', $report['tested_wordpress'] );
		$this->assertSame( '1.0.3', $report['tested_ecommerce'] );
		$this->assertSame( '1.0.0', $report['tested_woocommerce_bridge'] );
		$this->assertSame( '', $report['pro_version_notice'] );
		$this->assertSame( '', Compatibility::pro_version_notice() );
	}

	/**
	 * The builder gate still covers the whole 6.4 line, including 6.4.4.
	 */
	public function test_default_range_includes_644_and_stops_before_65() {
		list( $min, $max ) = Compatibility::range();
		$this->assertSame( '6.4.0', $min );
		$this->assertSame( '6.5.0', $max );
		$this->assertTrue( version_compare( '6.4.4', $min, '>=' ) );
		$this->assertTrue( version_compare( '6.4.4', $max, '<' ) );
	}

	/**
	 * Kirki eCommerce 1.0.3 requires is_combinable. Omitted values stack, as in 1.0.2.
	 */
	public function test_coupon_write_defaults_is_combinable_to_true() {
		$created = Ecommerce_Repository::request(
			'POST',
			'/coupons',
			array( 'title' => 'Spring' ),
			array( 'dry_run' => true )
		);
		$this->assertTrue( $created['body']['is_combinable'] );

		$updated = Ecommerce_Repository::request(
			'PUT',
			'/coupons/4',
			array(
				'title'         => 'Spring',
				'is_combinable' => false,
			),
			array( 'dry_run' => true )
		);
		$this->assertFalse( $updated['body']['is_combinable'] );

		$bulk = Ecommerce_Repository::request(
			'POST',
			'/coupons/bulk',
			array( 'ids' => array( 1 ) ),
			array( 'dry_run' => true )
		);
		$this->assertArrayNotHasKey( 'is_combinable', $bulk['body'] );

		$product = Ecommerce_Repository::request(
			'POST',
			'/products',
			array( 'title' => 'Mug' ),
			array( 'dry_run' => true )
		);
		$this->assertArrayNotHasKey( 'is_combinable', $product['body'] );
	}

	/**
	 * A text list stays one paragraph with newline contents, which 6.4.4 renders as a list.
	 */
	public function test_list_stays_plain_text_for_kirki_644() {
		$document = Document::from_sections(
			array(
				array(
					'key'      => 'features',
					'elements' => array(
						array(
							'type'  => 'list',
							'items' => array( 'One', 'Two' ),
						),
					),
				),
			)
		);
		$section  = $document->blocks[ $document->keys['features'] ];
		$list     = $document->blocks[ $section['children'][0] ];
		$this->assertSame( 'paragraph', $list['name'] );
		$this->assertTrue( $list['properties']['isTextList'] );
		$this->assertSame( 'disc', $list['properties']['listStyleType'] );
		$this->assertSame( "One\nTwo", $list['properties']['contents'][0] );
		$this->assertStringNotContainsString( '<span', $list['properties']['contents'][0] );
		$notes = implode( ' ', Spec_Compiler::schema()['notes'] );
		$this->assertStringContainsString( '6.4.4', $notes );
	}
}

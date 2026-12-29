<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Settings;

use MHMRentiva\Admin\Vehicle\Settings\CustomFieldKeys;
use MHMRentiva\Admin\Vehicle\Settings\VehicleSettings;
use WP_Ajax_UnitTestCase;

/**
 * The lasting key by which a theme finds a custom vehicle field.
 */
final class CustomFieldKeysTest extends WP_Ajax_UnitTestCase {

	private const LENGTH = 'custom_1700000000_1111';
	private const HEIGHT = 'custom_1700000000_2222';
	private const TENT   = 'custom_1700000000_3333';

	public function setUp(): void {
		parent::setUp();
		if ( ! has_action( 'wp_ajax_mhmrentiva_add_custom_field' ) ) {
			VehicleSettings::register();
		}
		update_option( 'mhmrentiva_custom_details', array( self::LENGTH => 'Uzunluk', self::HEIGHT => 'Yükseklik' ) );
		update_option( 'mhmrentiva_custom_equipment', array( self::TENT => 'Roof tent' ) );
		update_option( 'mhmrentiva_custom_features', array() );
		update_option( 'mhmrentiva_custom_field_meta', array( self::LENGTH => array( 'type' => 'number', 'options' => '' ) ) );
		update_option( 'mhmrentiva_selected_details', array( self::LENGTH, self::HEIGHT ) );
		update_option( 'mhmrentiva_selected_equipment', array( self::TENT ) );
		delete_option( CustomFieldKeys::OPTION );
	}

	public function tearDown(): void {
		$_POST = array();
		unset( $_REQUEST['nonce'] );
		wp_set_current_user( 0 );
		// The map of fields is kept for the request: do not leave this test's selection in it.
		$cache = new \ReflectionProperty( \MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper::class, 'fields_map_cache' );
		$cache->setValue( null, null );
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private function ajax( string $action, array $params ): array {
		if ( 0 === get_current_user_id() ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		}
		$this->_last_response = '';
		$_POST                = $params + array( 'nonce' => wp_create_nonce( 'vehicle_settings_nonce' ) );
		$_REQUEST['nonce']    = $_POST['nonce'];
		try {
			$this->_handleAjax( $action );
		} catch ( \WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		return (array) json_decode( $this->_last_response, true );
	}

	/** @return array<string, array{string, string}> */
	public static function typed(): array {
		return array(
			'plain'         => array( 'length', 'length' ),
			'turkish'       => array( 'İç Yükseklik (m)', 'ic_yukseklik_m' ),
			'dotless i'     => array( 'Ağırlık', 'agirlik' ),
			'hyphen kept'   => array( 'max-height', 'max-height' ),
			'markup'        => array( '"><b>', 'b' ),
			'nothing latin' => array( '長さ', '' ),
			'cut'           => array( str_repeat( 'a', 60 ), str_repeat( 'a', 40 ) ),
		);
	}

	/** @dataProvider typed */
	public function test_a_key_is_plain_latin( string $typed, string $key ): void {
		$this->assertSame( $key, CustomFieldKeys::normalize( $typed ) );
	}

	public function test_a_name_gives_a_key_nobody_has(): void {
		$this->assertSame( 'uzunluk', CustomFieldKeys::suggest( 'Uzunluk' ) );
		CustomFieldKeys::assign( array( self::LENGTH => 'uzunluk' ) );
		$this->assertSame( 'uzunluk_2', CustomFieldKeys::suggest( 'Uzunluk' ) );
		$this->assertSame( 'seats_2', CustomFieldKeys::suggest( 'Seats' ), 'a built-in field keeps its name to itself' );
	}

	public function test_the_theme_reads_the_value_by_key_after_a_rename(): void {
		$vehicle = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ) );
		update_post_meta( $vehicle, '_mhmrentiva_' . self::LENGTH, '5.99' );
		update_post_meta( $vehicle, '_mhmrentiva_equipment', array( self::TENT ) );
		$this->assertSame( '', CustomFieldKeys::assign( array( self::LENGTH => 'length', self::TENT => 'roof_tent' ) ) );
		VehicleSettings::apply_label_updates( 'details', array( self::LENGTH => 'Araç boyu' ) );

		$this->assertSame(
			array( 'label' => 'Araç boyu', 'group' => 'details', 'type' => 'number', 'value' => '5.99' ),
			mhmrentiva_get_custom_field( $vehicle, 'length' )
		);
		$this->assertSame(
			array( 'label' => 'Roof tent', 'group' => 'equipment', 'type' => 'flag', 'value' => true ),
			mhmrentiva_get_custom_field( $vehicle, 'roof_tent' )
		);

		update_post_meta( $vehicle, '_mhmrentiva_equipment', array() );
		$this->assertFalse( mhmrentiva_get_custom_field( $vehicle, 'roof_tent' )['value'] );
	}

	public function test_what_the_theme_may_not_read_is_empty(): void {
		$vehicle = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ) );
		CustomFieldKeys::assign( array( self::LENGTH => 'length' ) );

		$this->assertSame( '', mhmrentiva_get_custom_field( $vehicle, 'length' )['value'] );
		$this->assertSame( array(), mhmrentiva_get_custom_field( $vehicle, 'width' ) );
		$this->assertSame( array(), mhmrentiva_get_custom_field( $vehicle, self::LENGTH ) );
		$this->assertSame( array(), mhmrentiva_get_custom_field( self::factory()->post->create(), 'length' ) );

		wp_update_post( array( 'ID' => $vehicle, 'post_status' => 'draft' ) );
		$this->assertSame( array(), mhmrentiva_get_custom_field( $vehicle, 'length' ) );

		wp_update_post( array( 'ID' => $vehicle, 'post_status' => 'publish', 'post_password' => 'secret' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), mhmrentiva_get_custom_field( $vehicle, 'length' ), 'a password keeps the fields closed too' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotSame( array(), mhmrentiva_get_custom_field( $vehicle, 'length' ), 'who edits the vehicle reads it' );
		wp_set_current_user( 0 );

		wp_update_post( array( 'ID' => $vehicle, 'post_password' => '' ) );
		update_option( 'mhmrentiva_selected_details', array() );
		$this->assertSame( array(), mhmrentiva_get_custom_field( $vehicle, 'length' ), 'a passive field is not shown' );
	}

	public function test_a_key_belongs_to_one_field(): void {
		CustomFieldKeys::assign( array( self::LENGTH => 'length', self::HEIGHT => 'height' ) );

		$this->assertSame( 'length', CustomFieldKeys::assign( array( self::HEIGHT => 'Length' ) ) );
		$this->assertSame( 'seats', CustomFieldKeys::assign( array( self::HEIGHT => 'seats' ) ) );
		$this->assertSame( '???', CustomFieldKeys::assign( array( self::HEIGHT => '???' ) ) );
		$this->assertSame( array( self::LENGTH => 'length', self::HEIGHT => 'height' ), CustomFieldKeys::all() );

		$this->assertSame( '', CustomFieldKeys::assign( array( self::LENGTH => 'height', self::HEIGHT => 'length' ) ), 'two fields may swap' );
		$this->assertSame( '', CustomFieldKeys::assign( array( self::LENGTH => '' ) ) );
		$this->assertSame( array( self::HEIGHT => 'length' ), CustomFieldKeys::all() );
	}

	public function test_a_new_field_gets_the_typed_key_or_one_from_its_name(): void {
		$typed = $this->ajax( 'mhmrentiva_add_custom_field', array( 'field_label' => 'Genişlik', 'field_type' => 'details', 'type' => 'number', 'theme_key' => 'Width' ) );
		$this->assertSame( 'width', $typed['data']['themeKey'] );
		$this->assertSame( 'width', CustomFieldKeys::all()[ $typed['data']['key'] ] );

		$named = $this->ajax( 'mhmrentiva_add_custom_field', array( 'field_label' => 'Güneş paneli', 'field_type' => 'features' ) );
		$this->assertSame( 'gunes_paneli', $named['data']['themeKey'] );

		$before = get_option( 'mhmrentiva_custom_equipment' );
		$taken  = $this->ajax( 'mhmrentiva_add_custom_field', array( 'field_label' => 'Another', 'field_type' => 'equipment', 'theme_key' => 'width' ) );
		$this->assertFalse( $taken['success'] );
		$this->assertStringContainsString( 'width', $taken['data'] );
		$this->assertSame( $before, get_option( 'mhmrentiva_custom_equipment' ), 'a refused key adds no field' );
	}

	public function test_the_dialog_saves_keys_and_a_refused_key_changes_nothing(): void {
		$saved = $this->ajax( 'mhmrentiva_update_field_labels', array( 'type' => 'details', 'labels' => array( self::LENGTH => 'Boy' ), 'theme_keys' => array( self::LENGTH => 'Length' ) ) );
		$this->assertSame( 'length', $saved['data']['themeKeys'][ self::LENGTH ] );
		$this->assertSame( 'Boy', get_option( 'mhmrentiva_custom_details' )[ self::LENGTH ] );

		$refused = $this->ajax( 'mhmrentiva_update_field_labels', array( 'type' => 'details', 'labels' => array( self::HEIGHT => 'En' ), 'theme_keys' => array( self::HEIGHT => 'length' ) ) );
		$this->assertFalse( $refused['success'] );
		$this->assertSame( 'Yükseklik', get_option( 'mhmrentiva_custom_details' )[ self::HEIGHT ] );
	}

	public function test_a_deleted_field_frees_its_key(): void {
		CustomFieldKeys::assign( array( self::LENGTH => 'length', self::TENT => 'roof_tent' ) );

		$this->ajax( 'mhmrentiva_remove_custom_field', array( 'field_key' => self::LENGTH, 'field_type' => 'details' ) );
		$this->ajax( 'mhmrentiva_remove_custom_field', array( 'field_key' => self::TENT, 'field_type' => 'equipment' ) );

		$this->assertSame( array(), get_option( CustomFieldKeys::OPTION ) );
		$this->assertTrue( CustomFieldKeys::is_free( 'length' ) );
	}

	public function test_the_screen_shows_the_key_of_an_old_field_as_empty(): void {
		CustomFieldKeys::assign( array( self::LENGTH => 'length' ) );
		$keys = array_column( VehicleSettings::build_settings_state()['fields'], 'themeKey', 'key' );

		$this->assertSame( 'length', $keys[ self::LENGTH ] );
		$this->assertSame( '', $keys[ self::HEIGHT ] );
	}
}

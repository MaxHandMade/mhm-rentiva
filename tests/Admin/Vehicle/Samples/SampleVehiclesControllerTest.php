<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Samples;

use MHMRentiva\Admin\Vehicle\Samples\REST\SampleVehiclesController;
use MHMRentiva\Admin\Vehicle\Samples\SampleVehicles;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * The "Delete the sample vehicles" screen over REST: the list it draws and the
 * delete it repeats. Answers go through real JSON, as the screen reads them.
 *
 * @covers \MHMRentiva\Admin\Vehicle\Samples\REST\SampleVehiclesController
 */
final class SampleVehiclesControllerTest extends WP_UnitTestCase
{
	private WP_REST_Server $server;

	public function setUp(): void
	{
		parent::setUp();
		add_action('rest_api_init', array( SampleVehiclesController::class, 'register_routes' ));
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action('rest_api_init', $this->server);
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		global $wp_rest_server, $wp_rest_auth_cookie;
		$wp_rest_server      = null;
		$wp_rest_auth_cookie = null;
		remove_action('rest_api_init', array( SampleVehiclesController::class, 'register_routes' ));
		wp_set_current_user(0);
		parent::tearDown();
	}

	// ---- Helpers --------------------------------------------------------

	/**
	 * @param array<string, mixed>|null $body
	 * @return array{status: int, json: string, data: mixed}
	 */
	private function send(string $method, ?array $body = null): array
	{
		$request = new WP_REST_Request($method, '/mhm-rentiva/v1/sample-vehicles');
		if (null !== $body) {
			$request->set_header('Content-Type', 'application/json');
			$request->set_body((string) wp_json_encode($body));
		}
		$response = $this->server->dispatch($request);
		$json     = (string) wp_json_encode($this->server->response_to_data($response, false));
		return array(
			'status' => $response->get_status(),
			'json'   => $json,
			'data'   => json_decode($json, true),
		);
	}

	private function sample(string $key): int
	{
		$id = SampleVehicles::create(
			array(
				'token' => 'r4nd0mrun',
				'key'   => $key,
				'title' => 'Sample ' . $key,
				'price' => 1500,
			),
			array()
		);
		$this->assertIsInt($id);
		return (int) $id;
	}

	private function own_vehicle(string $status = 'publish'): int
	{
		return (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => $status,
			)
		);
	}

	// ---- Who may call ---------------------------------------------------

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_callers(): array
	{
		return array(
			'visitor lists'    => array( '', 'GET' ),
			'visitor deletes'  => array( '', 'DELETE' ),
			'customer lists'   => array( 'subscriber', 'GET' ),
			'customer deletes' => array( 'subscriber', 'DELETE' ),
			'editor lists'     => array( 'editor', 'GET' ),
			'editor deletes'   => array( 'editor', 'DELETE' ),
		);
	}

	/**
	 * @dataProvider refused_callers
	 */
	public function test_rest_requires_manage_options(string $role, string $method): void
	{
		$id = $this->sample('a');
		wp_set_current_user('' === $role ? 0 : (int) self::factory()->user->create(array( 'role' => $role )));

		$answer = $this->send($method);

		$this->assertSame('' === $role ? 401 : 403, $answer['status'], $answer['json']);
		$this->assertStringNotContainsString('Sample a', $answer['json']);
		$this->assertNotNull(get_post($id), 'a refused call deleted a vehicle');
	}

	// ---- The list -------------------------------------------------------

	public function test_list_carries_groups_count_and_own_vehicles(): void
	{
		$plain   = $this->sample('a');
		$changed = $this->sample('b');
		update_post_meta($changed, '_mhmrentiva_price_per_day', 999);
		$this->own_vehicle();
		$this->own_vehicle('draft');
		wp_trash_post($this->own_vehicle());

		$answer = $this->send('GET');

		$this->assertSame(200, $answer['status'], $answer['json']);
		$data = $answer['data'];
		$this->assertSame(2, $data['count']);
		$this->assertSame(2, $data['own'], 'the owner\'s vehicles: published and draft, not the trashed one, not the samples');
		$this->assertSame(array( $plain ), array_column($data['groups']['deletable'], 'id'));
		$this->assertSame(array( $changed ), array_column($data['groups']['changed'], 'id'));
		$this->assertSame(array( 'price' ), $data['groups']['changed'][0]['what']);
		$this->assertSame(array(), $data['groups']['booked']);
		$this->assertSame('Sample a', $data['groups']['deletable'][0]['title']);
	}

	public function test_list_deletes_nothing(): void
	{
		$id = $this->sample('a');

		$this->send('GET');

		$this->assertSame('publish', get_post_status($id));
	}

	// ---- The delete -----------------------------------------------------

	public function test_delete_removes_untouched_samples_and_answers_with_the_new_list(): void
	{
		$plain   = $this->sample('a');
		$changed = $this->sample('b');
		update_post_meta($changed, '_mhmrentiva_price_per_day', 999);
		$own = $this->own_vehicle();

		$answer = $this->send('DELETE');

		$this->assertSame(200, $answer['status'], $answer['json']);
		$data = $answer['data'];
		$this->assertSame(1, $data['deleted']);
		$this->assertSame(0, $data['remaining']);
		$this->assertSame(array(), $data['failed']);
		$this->assertSame(1, $data['count'], 'the changed sample stays');
		$this->assertSame(array(), $data['groups']['deletable']);
		$this->assertSame(array( $changed ), array_column($data['groups']['changed'], 'id'));
		$this->assertNull(get_post($plain));
		$this->assertNotNull(get_post($changed));
		$this->assertNotNull(get_post($own));
	}

	public function test_delete_takes_a_changed_sample_only_when_its_id_is_sent(): void
	{
		$changed = $this->sample('b');
		$other   = $this->sample('c');
		update_post_meta($changed, '_mhmrentiva_price_per_day', 999);
		update_post_meta($other, '_mhmrentiva_price_per_day', 998);

		$answer = $this->send('DELETE', array( 'also' => array( $changed ) ));

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame(1, $answer['data']['deleted']);
		$this->assertNull(get_post($changed));
		$this->assertNotNull(get_post($other));
	}

	public function test_delete_never_reaches_a_vehicle_the_owner_added(): void
	{
		$this->sample('a');
		$own = $this->own_vehicle();

		$answer = $this->send('DELETE', array( 'also' => array( $own ) ));

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame(1, $answer['data']['deleted']);
		$this->assertSame('publish', get_post_status($own));
		$this->assertSame(1, $answer['data']['own']);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformed_also(): array
	{
		return array(
			'a word'          => array( 'all' ),
			'words in a list' => array( array( 'all', 'x' ) ),
			'a nested list'   => array( array( array( 1 ) ) ),
		);
	}

	/**
	 * @dataProvider malformed_also
	 * @param mixed $also
	 */
	public function test_delete_refuses_a_malformed_list_and_deletes_nothing($also): void
	{
		$plain = $this->sample('a');

		$answer = $this->send('DELETE', array( 'also' => $also ));

		$this->assertSame(400, $answer['status'], $answer['json']);
		$this->assertNotNull(get_post($plain));
	}

	public function test_delete_says_how_many_are_left_after_five(): void
	{
		foreach (range(1, 7) as $n) {
			$this->sample('k' . $n);
		}

		$first  = $this->send('DELETE');
		$second = $this->send('DELETE');

		$this->assertSame(5, $first['data']['deleted']);
		$this->assertSame(2, $first['data']['remaining']);
		$this->assertSame(2, $second['data']['deleted']);
		$this->assertSame(0, $second['data']['remaining']);
		$this->assertSame(0, $second['data']['count']);
	}
}

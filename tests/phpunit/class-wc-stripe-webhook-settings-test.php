<?php

/**
 * @package WooCommerce/Stripe/Tests
 */
class WC_Stripe_Webhook_Settings_Test extends WP_UnitTestCase {
	private $webhook_settings;
	private $endpoint;
	private $requests;
	private $http_filter;
	private $lookup_error;
	private $creation_error;
	private $listed_endpoints;
	private $list_response;
	private $update_error;
	private $pages;

	public function set_up() {
		parent::set_up();
		$this->webhook_settings = new WC_Stripe_Webhook_Settings( WC_Stripe_API::class );
		$this->requests         = [];
		$this->lookup_error     = null;
		$this->creation_error   = null;
		$this->list_response    = null;
		$this->update_error     = null;
		$this->pages            = [];
		$this->endpoint         = [
			'id'             => 'we_old',
			'url'            => WC_Stripe_Helper::get_webhook_url(),
			'enabled_events' => WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS,
			'api_version'    => WC_Stripe_API::STRIPE_API_VERSION,
			'status'         => 'enabled',
		];
		$this->listed_endpoints = [ $this->endpoint ];
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'            => 'yes',
				'secret_key'          => 'sk_live_current',
				'test_secret_key'     => 'sk_test_current',
				'webhook_data'        => [
					'id'             => 'we_old',
					'url'            => $this->endpoint['url'],
					'signing_secret' => 'whsec_old',
				],
				'test_webhook_data'   => [
					'id'             => 'we_old',
					'url'            => $this->endpoint['url'],
					'signing_secret' => 'whsec_old',
				],
				'webhook_secret'      => 'whsec_old',
				'test_webhook_secret' => 'whsec_old',
			]
		);
		WC_Stripe_API::set_secret_key( 'sk_caller' );
		$this->http_filter = function ( $preempt, $args, $url ) {
			if ( false === strpos( $url, 'https://api.stripe.com/v1/webhook_endpoints' ) ) {
				return $preempt;
			}
			$this->requests[] = [
				'method'   => $args['method'],
				'id'       => basename( $url ),
				'key'      => WC_Stripe_API::get_secret_key(),
				'body'     => $args['body'] ?? [],
				'settings' => WC_Stripe_Helper::get_stripe_settings(),
			];
			if ( 'DELETE' === $args['method'] ) {
				$body = [ 'deleted' => true ];
			} elseif ( 'POST' === $args['method'] && 'webhook_endpoints' !== basename( $url ) ) {
				if ( $this->update_error ) {
					return $this->update_error;
				}
				foreach ( $this->listed_endpoints as $endpoint ) {
					if ( basename( $url ) === $endpoint['id'] ) {
						$this->endpoint = array_merge( $endpoint, $args['body'] );
						break;
					}
				}
				$body = $this->endpoint;
			} elseif ( 'POST' === $args['method'] ) {
				if ( $this->creation_error ) {
					return $this->creation_error;
				}
				$this->endpoint = array_merge(
					$args['body'],
					[
						'id'     => 'we_new',
						'status' => 'enabled',
					]
				);
				$body           = array_merge( $this->endpoint, [ 'secret' => 'whsec_new' ] );
			} elseif ( 'webhook_endpoints' === basename( $url ) ) {
				if ( ! empty( $args['body']['limit'] ) && null !== $this->list_response ) {
					return $this->list_response;
				}
				$body = $this->pages[ $args['body']['starting_after'] ?? '' ] ?? [
					'data'     => $this->listed_endpoints,
					'has_more' => false,
				];
			} elseif ( $this->lookup_error ) {
				return $this->lookup_error;
			} else {
				$body = $this->endpoint;
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( $body ),
			];
		};
		add_filter( 'pre_http_request', $this->http_filter, 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', $this->http_filter );
		WC_Stripe_API::set_secret_key( '' );
		foreach ( [ 'live', 'test' ] as $mode ) {
			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode );
			delete_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $mode ) );
			delete_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $mode ) );
		}
		parent::tear_down();
	}

	/** @dataProvider provide_reconciliation_cases */
	public function test_reconciliation( $mode, $change, $replace ) {
		$prefix       = 'test' === $mode ? 'test_' : '';
		$other_prefix = 'test' === $mode ? '' : 'test_';
		$settings     = WC_Stripe_Helper::get_stripe_settings();
		$force        = 'force' === $change;
		switch ( $change ) {
			case 'url':
				$this->endpoint['url'] = preg_replace( '/^https?/', 'https' === wp_parse_url( $this->endpoint['url'], PHP_URL_SCHEME ) ? 'http' : 'https', $this->endpoint['url'] );
				break;
			case 'query':
				$this->endpoint['url'] = strtok( $this->endpoint['url'], '?' );
				break;
			case 'events':
				$this->endpoint['enabled_events'] = [ 'charge.succeeded' ];
				break;
			case 'legacy':
				unset( $settings[ $prefix . 'webhook_data' ]['signing_secret'] );
				$this->endpoint['enabled_events'] = [ 'charge.succeeded' ];
				break;
			case 'event order':
				$this->endpoint['enabled_events'] = array_reverse( $this->endpoint['enabled_events'] );
				break;
			case 'version':
				$this->endpoint['api_version'] = '2019-12-03';
				break;
			case 'default version':
				$this->endpoint['api_version'] = null;
				break;
			case 'disabled':
				$this->endpoint['status'] = 'disabled';
				break;
			case 'unconfigured':
				$this->listed_endpoints                 = [];
				$settings[ $prefix . 'webhook_data' ]   = [];
				$settings[ $prefix . 'webhook_secret' ] = '';
				break;
			case 'deleted':
				$this->listed_endpoints = [];
				$this->lookup_error     = [
					'response' => [ 'code' => 404 ],
					'body'     => wp_json_encode( [ 'error' => [ 'code' => 'resource_missing' ] ] ),
				];
				break;
		}
		if ( ! in_array( $change, [ 'unconfigured', 'deleted' ], true ) ) {
			$this->listed_endpoints = [ $this->endpoint ];
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		WC_Stripe_API::set_secret_key( 'sk_caller' );
		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, 'disabled', HOUR_IN_SECONDS, $mode );
		$result = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode, $force );
		$this->assertSame( 'sk_caller', WC_Stripe_API::get_secret_key() );
		$stored = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( $settings[ $other_prefix . 'webhook_data' ], $stored[ $other_prefix . 'webhook_data' ] );
		$this->assertSame( $settings[ $other_prefix . 'webhook_secret' ], $stored[ $other_prefix . 'webhook_secret' ] );
		if ( $replace ) {
			$this->assertSame( 'we_new', $result->id );
			$this->assertSame( 'whsec_new', $result->secret );
			$this->assertSame(
				[
					'id'             => 'we_new',
					'url'            => WC_Stripe_Helper::get_webhook_url(),
					'signing_secret' => 'whsec_new',
				],
				$stored[ $prefix . 'webhook_data' ]
			);
			$this->assertSame( 'whsec_new', $stored[ $prefix . 'webhook_secret' ] );
			$this->assertSame( [ 'created_by' => 'woocommerce_gateway_stripe' ], $this->endpoint['metadata'] );
			$this->assertNull( WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode ) );
		} elseif ( ! in_array( $change, [ 'healthy', 'event order' ], true ) ) {
			$this->assertSame( 'we_old', $result->id );
			$this->assertSame( 'whsec_old', $result->secret );
			$this->assertSame( $settings, $stored );
			$this->assertSame( in_array( $change, [ 'events', 'legacy' ], true ) ? [ 'GET', 'GET', 'POST' ] : ( $force ? [ 'GET' ] : [ 'GET', 'GET' ] ), array_column( $this->requests, 'method' ) );
			$this->assertNull( WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode ) );
			$this->assertSame( 'disabled' !== $change, $this->webhook_settings->is_webhook_enabled( $mode ) );
		} else {
			$this->assertNull( $result );
			$this->assertSame( $settings, $stored );
			$this->assertTrue( $this->webhook_settings->is_webhook_enabled( $mode ) );
			$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
		}
		foreach ( $this->requests as $request ) {
			$this->assertSame( 'sk_' . $mode . '_current', $request['key'] );
			if ( 'DELETE' === $request['method'] ) {
				$this->assertSame( 'whsec_new', $request['settings'][ $prefix . 'webhook_secret' ] );
				$this->assertSame( 'we_new', $request['settings'][ $prefix . 'webhook_data' ]['id'] );
			}
		}
		if ( $replace && ! in_array( $change, [ 'unconfigured', 'deleted' ], true ) ) {
			$this->assertContains( 'DELETE', array_column( $this->requests, 'method' ) );
		} else {
			$this->assertNotContains( 'DELETE', array_column( $this->requests, 'method' ) );
		}
		$this->requests     = [];
		$this->lookup_error = null;
		$result             = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode );
		if ( in_array( $change, [ 'version', 'default version', 'disabled' ], true ) ) {
			$this->assertSame( 'we_old', $result->id );
			$this->assertSame( [ 'GET', 'GET' ], array_column( $this->requests, 'method' ) );
		} else {
			$this->assertNull( $result );
			$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
		}
	}

	public function provide_reconciliation_cases() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ 'healthy', 'event order', 'url', 'query', 'events', 'legacy', 'version', 'default version', 'disabled', 'unconfigured', 'deleted', 'force' ] as $change ) {
				$cases[ $mode . ' ' . $change ] = [ $mode, $change, in_array( $change, [ 'url', 'query', 'unconfigured', 'deleted' ], true ) ];
			}
		}
		return $cases;
	}

	/**
	 * Another healthy endpoint at the same URL cannot validate the saved signing secret
	 * when its own endpoint is missing. Only a manually edited secret prevents repair.
	 *
	 * @dataProvider provide_missing_stored_endpoint_cases
	 */
	public function test_missing_stored_endpoint_with_another_healthy_endpoint( $mode, $manual_secret ) {
		$prefix       = 'test' === $mode ? 'test_' : '';
		$other_prefix = 'test' === $mode ? '' : 'test_';
		$settings     = WC_Stripe_Helper::get_stripe_settings();

		$settings[ $prefix . 'webhook_data' ]['id'] = 'we_ghost';
		if ( $manual_secret ) {
			$settings[ $prefix . 'webhook_secret' ] = 'whsec_manual';
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$this->listed_endpoints[0]['id'] = 'we_other';
		$this->lookup_error              = [
			'response' => [ 'code' => 404 ],
			'body'     => wp_json_encode( [ 'error' => [ 'code' => 'resource_missing' ] ] ),
		];

		if ( ! $manual_secret ) {
			$this->expectExceptionMessage( 'Save the signing secret for the matching webhook endpoint' );
		}
		try {
			$result = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode );
		} finally {
			$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
			$this->assertSame( $manual_secret ? [ 'GET' ] : [ 'GET', 'GET' ], array_column( $this->requests, 'method' ) );
		}
		$stored = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'we_ghost', $this->requests[0]['id'] );
		foreach ( $this->requests as $request ) {
			$this->assertSame( 'sk_' . $mode . '_current', $request['key'] );
		}
		$this->assertSame( $settings[ $other_prefix . 'webhook_data' ], $stored[ $other_prefix . 'webhook_data' ] );
		$this->assertSame( $settings[ $other_prefix . 'webhook_secret' ], $stored[ $other_prefix . 'webhook_secret' ] );

		if ( $manual_secret ) {
			$this->assertNull( $result );
			$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
			$this->assertSame( $settings, $stored );
			$this->assertSame( 'yes', get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $mode ) ) );
		}
	}

	public function provide_missing_stored_endpoint_cases() {
		return [
			'live automatic secret' => [ 'live', false ],
			'test automatic secret' => [ 'test', false ],
			'live manual secret'    => [ 'live', true ],
			'test manual secret'    => [ 'test', true ],
		];
	}

	/**
	 * Automatic setup must preserve manual secrets; explicit setup reuses them when the URL matches.
	 *
	 * @dataProvider provide_manual_configurations
	 */
	public function test_manual_configuration_is_preserved( $mode, $configuration, $force ) {
		$prefix                                 = 'test' === $mode ? 'test_' : '';
		$settings                               = WC_Stripe_Helper::get_stripe_settings();
		$settings[ $prefix . 'webhook_secret' ] = 'whsec_manual';
		$this->endpoint['enabled_events']       = [ 'charge.succeeded' ];
		if ( 'unrecorded' === $configuration ) {
			$settings[ $prefix . 'webhook_data' ] = [];
		} elseif ( 'missing' === $configuration ) {
			$this->lookup_error     = [
				'response' => [ 'code' => 404 ],
				'body'     => wp_json_encode( [ 'error' => [ 'code' => 'resource_missing' ] ] ),
			];
			$this->listed_endpoints = [];
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$result = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode, $force );
		if ( $force ) {
			$expected_secret = 'missing' === $configuration ? 'whsec_new' : 'whsec_manual';
			$this->assertSame( $expected_secret, $result->secret );
			$this->assertSame( $expected_secret, WC_Stripe_Helper::get_stripe_settings()[ $prefix . 'webhook_secret' ] );
			$this->assertFalse( get_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $mode ) ) );
		} else {
			$this->assertNull( $result );
			$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
			$this->assertSame( 'unrecorded' === $configuration ? [] : [ 'GET' ], array_column( $this->requests, 'method' ) );
			$this->assertSame( 'unrecorded' === $configuration ? false : 'yes', get_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $mode ) ) );
			$this->assertSame( 'missing' === $configuration ? 'yes' : false, get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $mode ) ) );
		}
	}

	public function provide_manual_configurations() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ 'unrecorded', 'edited', 'missing' ] as $configuration ) {
				foreach ( [ false, true ] as $force ) {
					$cases[ "$mode $configuration force " . (int) $force ] = [ $mode, $configuration, $force ];
				}
			}
		}
		return $cases;
	}

	/**
	 * Copied endpoint IDs must not delete production webhooks, even if a clone rewrote the stored URL.
	 *
	 * @dataProvider provide_foreign_endpoints
	 */
	public function test_foreign_endpoint_is_preserved( $mode, $force, $rewritten_url ) {
		$prefix                 = 'test' === $mode ? 'test_' : '';
		$settings               = WC_Stripe_Helper::get_stripe_settings();
		$this->endpoint['url']  = 'https://production.example.com/?wc-api=wc_stripe';
		$this->listed_endpoints = [ $this->endpoint ];
		if ( ! $rewritten_url ) {
			$settings[ $prefix . 'webhook_data' ]['url'] = $this->endpoint['url'];
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$result = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode, $force );
		$this->assertNotContains( 'DELETE', array_column( $this->requests, 'method' ) );
		if ( $force ) {
			$this->assertSame( 'we_new', $result->id );
		} else {
			$this->assertNull( $result );
			$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
			$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
		}
	}

	public function provide_foreign_endpoints() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ false, true ] as $force ) {
				foreach ( [ false, true ] as $rewritten_url ) {
					$cases[ "$mode force " . (int) $force . ' rewritten URL ' . (int) $rewritten_url ] = [ $mode, $force, $rewritten_url ];
				}
			}
		}
		return $cases;
	}

	/**
	 * Failed recreation must retain its warning; success must only clear notices for that mode.
	 *
	 * @dataProvider provide_recreation_results
	 */
	public function test_recreation_notices_are_scoped_to_the_mode( $mode, $failure ) {
		foreach ( [ 'live', 'test' ] as $notice_mode ) {
			update_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $notice_mode ), 'yes' );
			update_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $notice_mode ), 'yes' );
		}
		$this->lookup_error     = [
			'response' => [ 'code' => 404 ],
			'body'     => wp_json_encode( [ 'error' => [ 'code' => 'resource_missing' ] ] ),
		];
		$this->listed_endpoints = [];
		if ( $failure ) {
			$this->creation_error = new WP_Error( 'http_request_failed', 'Network error' );
			$this->expectException( Exception::class );
		}
		try {
			$this->webhook_settings->maybe_autoconfigure_webhooks( $mode );
		} finally {
			$other_mode = 'live' === $mode ? 'test' : 'live';
			foreach ( [ 'get_webhook_missing_notice_option', 'get_webhook_manual_secret_notice_option' ] as $getter ) {
				$this->assertSame( $failure ? 'yes' : false, get_option( WC_Stripe_Webhook_Settings::$getter( $mode ) ) );
				$this->assertSame( 'yes', get_option( WC_Stripe_Webhook_Settings::$getter( $other_mode ) ) );
			}
		}
	}

	public function provide_recreation_results() {
		return [
			'live success' => [ 'live', false ],
			'test success' => [ 'test', false ],
			'live failure' => [ 'live', true ],
			'test failure' => [ 'test', true ],
		];
	}

	/** @dataProvider provide_api_failures */
	public function test_api_failure_preserves_configuration( $failure, $during_creation ) {
		$settings = WC_Stripe_Helper::get_stripe_settings();
		if ( $during_creation ) {
			$this->listed_endpoints = [];
			$this->creation_error   = $failure;
		} else {
			$this->lookup_error = $failure;
		}
		$this->expectException( Exception::class );
		try {
			$this->webhook_settings->maybe_autoconfigure_webhooks( 'test', $during_creation );
		} finally {
			$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
			$this->assertSame( $during_creation ? [ 'GET', 'POST' ] : [ 'GET' ], array_column( $this->requests, 'method' ) );
			$this->assertSame( 'sk_caller', WC_Stripe_API::get_secret_key() );
			$this->assertFalse( get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( 'test' ) ) );
		}
	}

	public function provide_api_failures() {
		$cases = [];
		foreach ( [ false, true ] as $during_creation ) {
			foreach ( [ 'authentication_error', 'rate_limit' ] as $error ) {
				$cases[ $error . ( $during_creation ? ' creation' : ' lookup' ) ] = [
					[
						'response' => [ 'code' => 401 ],
						'body'     => wp_json_encode(
							[
								'error' => [
									'code'    => $error,
									'message' => 'API error',
								],
							]
						),
					],
					$during_creation,
				];
			}
			$cases[ 'network ' . (int) $during_creation ]          = [ new WP_Error( 'http_request_failed', 'Network error' ), $during_creation ];
			$cases[ 'invalid response ' . (int) $during_creation ] = [
				[
					'response' => [ 'code' => 200 ],
					'body'     => '{}',
				],
				$during_creation,
			];
		}
		return $cases;
	}


	/** @dataProvider provide_exact_reuse_cases */
	public function test_exact_url_reuse( $mode, $events, $recorded ) {
		$prefix                                 = 'test' === $mode ? 'test_' : '';
		$settings                               = WC_Stripe_Helper::get_stripe_settings();
		$settings[ $prefix . 'webhook_secret' ] = 'whsec_manual';
		$settings[ $prefix . 'webhook_data' ]   = $recorded ? [
			'id'             => 'we_old',
			'url'            => $this->endpoint['url'],
			'secret'         => 'sk_stale',
			'signing_secret' => 'whsec_old',
		] : [];
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$this->listed_endpoints[0]['enabled_events'] = $events;
		$this->endpoint['enabled_events']            = $events;
		$history_key                                 = 'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_LAST_SUCCESS_AT : WC_Stripe_Webhook_State::OPTION_LIVE_LAST_SUCCESS_AT;
		update_option( $history_key, 12345 );
		foreach ( [ 'live', 'test' ] as $notice_mode ) {
			update_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $notice_mode ), 'yes' );
			update_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $notice_mode ), 'yes' );
		}
		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, 'disabled', HOUR_IN_SECONDS, $mode );
		$result = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode, true );
		$this->assertSame( 'we_old', $result->id );
		$this->assertSame( 'whsec_manual', $result->secret );
		$changed = count( $events ) !== count( WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS );
		$this->assertSame( $changed ? [ 'GET', 'POST' ] : [ 'GET' ], array_column( $this->requests, 'method' ) );
		$this->assertSame( [ 'limit' => 100 ], $this->requests[0]['body'] );
		if ( $changed ) {
			$this->assertSame( 'we_old', $this->requests[1]['id'] );
			$this->assertSame( [ 'enabled_events' => WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS ], $this->requests[1]['body'] );
		}
		$expected                                    = $settings;
		$expected[ $prefix . 'webhook_data' ]['id']  = 'we_old';
		$expected[ $prefix . 'webhook_data' ]['url'] = $this->endpoint['url'];
		unset( $expected[ $prefix . 'webhook_data' ]['secret'] );
		$this->assertSame( $expected, WC_Stripe_Helper::get_stripe_settings() );
		$this->assertSame( '12345', (string) get_option( $history_key ) );
		$this->assertNull( WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode ) );
		$this->assertFalse( get_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $mode ) ) );
		$this->assertFalse( get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $mode ) ) );
		$other_mode = 'live' === $mode ? 'test' : 'live';
		$this->assertSame( 'yes', get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $other_mode ) ) );
		$this->assertSame( 'yes', get_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $other_mode ) ) );
		$this->assertTrue( $this->webhook_settings->is_webhook_enabled( $mode ) );
		foreach ( $this->requests as $request ) {
			$this->assertSame( 'sk_' . $mode . '_current', $request['key'] );
		}
		delete_option( $history_key );
	}

	public function provide_exact_reuse_cases() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ false, true ] as $recorded ) {
				foreach ( [
					'unchanged' => WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS,
					'reordered' => array_reverse( WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS ),
					'changed'   => [ 'charge.succeeded' ],
				] as $name => $events ) {
					$cases[ "$mode $name recorded " . (int) $recorded ] = [ $mode, $events, $recorded ];
				}
			}
		}
		return $cases;
	}

	/** @dataProvider provide_matching_endpoint_pages */
	public function test_reuse_searches_later_pages_and_prefers_recorded_id( $mode, $recorded ) {
		$prefix                                     = 'test' === $mode ? 'test_' : '';
		$settings                                   = WC_Stripe_Helper::get_stripe_settings();
		$settings[ $prefix . 'webhook_secret' ]     = 'whsec_manual';
		$settings[ $prefix . 'webhook_data' ]['id'] = $recorded ? 'we_old' : 'we_missing';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$other       = array_merge( $this->endpoint, [ 'id' => 'we_other' ] );
		$nonmatch    = array_merge(
			$this->endpoint,
			[
				'id'  => 'we_nonmatch',
				'url' => $this->endpoint['url'] . '&extra=1',
			]
		);
		$this->pages = [
			''            => [
				'data'     => [ $nonmatch ],
				'has_more' => true,
			],
			'we_nonmatch' => [
				'data'     => [ $other ],
				'has_more' => true,
			],
			'we_other'    => [
				'data'     => [ $this->endpoint ],
				'has_more' => false,
			],
		];
		$result      = $this->webhook_settings->maybe_autoconfigure_webhooks( $mode, true );
		$this->assertSame( $recorded ? 'we_old' : 'we_other', $result->id );
		$this->assertSame( [ 'GET', 'GET', 'GET' ], array_column( $this->requests, 'method' ) );
		$this->assertSame(
			[
				'limit'          => 100,
				'starting_after' => 'we_nonmatch',
			],
			$this->requests[1]['body']
		);
		$this->assertSame(
			[
				'limit'          => 100,
				'starting_after' => 'we_other',
			],
			$this->requests[2]['body']
		);
	}

	public function provide_matching_endpoint_pages() {
		return [ [ 'live', false ], [ 'live', true ], [ 'test', false ], [ 'test', true ] ];
	}

	/** @dataProvider provide_reuse_failures */
	public function test_reuse_failure_never_creates_or_deletes( $mode, $failure ) {
		$prefix     = 'test' === $mode ? 'test_' : '';
		$settings   = WC_Stripe_Helper::get_stripe_settings();
		$http_error = [
			'response' => [ 'code' => 401 ],
			'body'     => wp_json_encode( [ 'error' => [ 'message' => 'API error' ] ] ),
		];
		$invalid    = [
			'response' => [ 'code' => 200 ],
			'body'     => '{}',
		];
		if ( 'missing secret' === $failure ) {
			$settings[ $prefix . 'webhook_secret' ] = '';
		} elseif ( 'wrong secret' === $failure ) {
			$this->listed_endpoints[0]['id'] = 'we_other';
		} elseif ( 'list error' === $failure ) {
			$this->list_response = $http_error;
		} elseif ( 'list network' === $failure ) {
			$this->list_response = new WP_Error( 'http_request_failed', 'Network error' );
		} elseif ( 'list malformed' === $failure ) {
			$this->list_response = $invalid;
		} elseif ( 'list entry malformed' === $failure ) {
			$this->listed_endpoints = [ [ 'id' => 'we_other' ] ];
		} elseif ( 'empty page with more' === $failure ) {
			$this->pages = [
				'' => [
					'data'     => [],
					'has_more' => true,
				],
			];
		} elseif ( 'repeated cursor' === $failure ) {
			$nonmatch    = [
				'id'  => 'we_other',
				'url' => 'https://other.example.com',
			];
			$this->pages = [
				''         => [
					'data'     => [ $nonmatch ],
					'has_more' => true,
				],
				'we_other' => [
					'data'     => [ $nonmatch ],
					'has_more' => true,
				],
			];
		} else {
			$this->listed_endpoints[0]['enabled_events'] = [];
			$this->update_error                          = 'update malformed' === $failure ? $invalid : ( 'update network' === $failure ? new WP_Error( 'http_request_failed', 'Network error' ) : $http_error );
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		WC_Stripe_API::set_secret_key( 'sk_caller' );
		$this->expectException( Exception::class );
		if ( in_array( $failure, [ 'missing secret', 'wrong secret' ], true ) ) {
			$this->expectExceptionMessage( 'Save the signing secret for the matching webhook endpoint' );
		}
		try {
			$this->webhook_settings->maybe_autoconfigure_webhooks( $mode, true );
		} finally {
			$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
			$this->assertSame( 'sk_caller', WC_Stripe_API::get_secret_key() );
			foreach ( $this->requests as $request ) {
				$this->assertNotSame( 'DELETE', $request['method'] );
				$this->assertFalse( 'POST' === $request['method'] && 'webhook_endpoints' === $request['id'] );
			}
		}
	}

	public function provide_reuse_failures() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ 'missing secret', 'wrong secret', 'list error', 'list network', 'list malformed', 'list entry malformed', 'empty page with more', 'repeated cursor', 'update error', 'update network', 'update malformed' ] as $failure ) {
				$cases[ "$mode $failure" ] = [ $mode, $failure ];
			}
		}
		return $cases;
	}

	/** @dataProvider provide_matching_endpoint_pages */
	public function test_key_change_preserves_explicit_manual_secret( $mode, $disconnect ) {
		$prefix                                  = 'test' === $mode ? 'test_' : '';
		$previous                                = WC_Stripe_Helper::get_stripe_settings();
		$candidate                               = $previous;
		$candidate[ $prefix . 'secret_key' ]     = $disconnect ? '' : 'sk_new';
		$candidate[ $prefix . 'webhook_secret' ] = 'whsec_manual';
		$result                                  = $this->webhook_settings->decommission_for_key_change( $previous, $candidate, [ $mode ] );
		$this->assertSame( [], $result[ $prefix . 'webhook_data' ] );
		$this->assertSame( $disconnect ? '' : 'whsec_manual', $result[ $prefix . 'webhook_secret' ] );
	}


	/** @dataProvider provide_decommission_responses */
	public function test_decommission_retains_credentials_only_on_failure( $response, $cleared ) {
		$previous                     = WC_Stripe_Helper::get_stripe_settings();
		$candidate                    = $previous;
		$candidate['test_secret_key'] = 'sk_test_new';
		$filter                       = static function ( $preempt, $args ) use ( $response ) {
			if ( 'DELETE' !== $args['method'] ) {
				return $preempt;
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( $response ),
			];
		};
		add_filter( 'pre_http_request', $filter, 20, 2 );
		$result = $this->webhook_settings->decommission_for_key_change( $previous, $candidate, [ 'test' ] );
		remove_filter( 'pre_http_request', $filter, 20 );
		$expected_data           = $previous['test_webhook_data'];
		$expected_data['secret'] = 'sk_test_current';
		$this->assertSame( $cleared ? [] : $expected_data, $result['test_webhook_data'] );
		$this->assertSame( $cleared ? '' : 'whsec_old', $result['test_webhook_secret'] );
		$this->assertSame( $previous, WC_Stripe_Helper::get_stripe_settings() );
		$this->assertSame( [ 'GET', 'DELETE' ], array_column( $this->requests, 'method' ) );
		$this->assertSame( [ 'sk_test_current', 'sk_test_current' ], array_column( $this->requests, 'key' ) );
		$this->assertSame( 'sk_test_current', WC_Stripe_API::get_secret_key() );
	}

	public function provide_decommission_responses() {
		return [
			'deleted'                => [ [ 'deleted' => true ], true ],
			'already missing'        => [ [ 'error' => [ 'code' => 'resource_missing' ] ], true ],
			'rate limited'           => [ [ 'error' => [ 'code' => 'rate_limit' ] ], false ],
			'authentication failure' => [ [ 'error' => [ 'code' => 'authentication_error' ] ], false ],
		];
	}

	/** @dataProvider provide_decommission_lookups */
	public function test_decommission_checks_endpoint_ownership( $mode, $change, $response, $cleared ) {
		$prefix                              = 'test' === $mode ? 'test_' : '';
		$other_prefix                        = 'test' === $mode ? '' : 'test_';
		$previous                            = WC_Stripe_Helper::get_stripe_settings();
		$candidate                           = $previous;
		$candidate[ $prefix . 'secret_key' ] = 'disconnect' === $change ? '' : 'sk_' . $mode . '_new';
		$this->lookup_error                  = is_wp_error( $response ) ? $response : [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode( $response ),
		];

		$result                  = $this->webhook_settings->decommission_for_key_change( $previous, $candidate, [ $mode ] );
		$expected_data           = $previous[ $prefix . 'webhook_data' ];
		$expected_data['secret'] = $previous[ $prefix . 'secret_key' ];
		$this->assertSame( $cleared ? [] : $expected_data, $result[ $prefix . 'webhook_data' ] );
		$this->assertSame( $cleared ? '' : 'whsec_old', $result[ $prefix . 'webhook_secret' ] );
		$this->assertSame( $candidate[ $prefix . 'secret_key' ], $result[ $prefix . 'secret_key' ] );
		$this->assertSame( $previous[ $other_prefix . 'webhook_data' ], $result[ $other_prefix . 'webhook_data' ] );
		$this->assertSame( $previous[ $other_prefix . 'webhook_secret' ], $result[ $other_prefix . 'webhook_secret' ] );
		$this->assertSame( $previous, WC_Stripe_Helper::get_stripe_settings() );
		$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
		$this->assertSame( 'we_old', $this->requests[0]['id'] );
		$this->assertSame( $previous[ $prefix . 'secret_key' ], $this->requests[0]['key'] );
		$this->assertSame( 'sk_test_current', WC_Stripe_API::get_secret_key() );
	}

	public function provide_decommission_lookups() {
		$cases     = [];
		$responses = [
			'foreign endpoint'       => [ [ 'url' => 'https://production.example.test/?wc-api=wc_stripe' ], true ],
			'missing endpoint'       => [ [ 'error' => [ 'code' => 'resource_missing' ] ], true ],
			'invalid response'       => [ [], false ],
			'missing URL'            => [ [ 'id' => 'we_old' ], false ],
			'authentication failure' => [ [ 'error' => [ 'code' => 'api_key_expired' ] ], false ],
			'rate limited'           => [ [ 'error' => [ 'code' => 'rate_limit' ] ], false ],
			'network failure'        => [ new WP_Error( 'http_request_failed', 'Network error' ), false ],
		];
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [ 'reconnect', 'disconnect' ] as $change ) {
				foreach ( $responses as $name => [ $response, $cleared ] ) {
					$cases[ "$mode $change $name" ] = [ $mode, $change, $response, $cleared ];
				}
			}
		}
		return $cases;
	}

	public function test_missing_credentials_skip_without_using_the_other_mode() {
		$settings                    = WC_Stripe_Helper::get_stripe_settings();
		$settings['test_secret_key'] = '';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$this->assertNull( $this->webhook_settings->maybe_autoconfigure_webhooks( 'test' ) );
		$this->assertSame( [], $this->requests );
		$this->expectException( Exception::class );
		$this->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
	}

	public function test_configuration_redacts_signing_secret_in_api_logs() {
		$this->listed_endpoints = [];
		$settings               = WC_Stripe_Helper::get_stripe_settings();
		$settings['logging']    = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$logged_responses = [];
		$logger           = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_responses ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} Stripe API response: POST webhook_endpoints\z/', $message ) ) {
					$logged_responses[] = $context['response'];
				}
			}
		);
		$previous_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $logger;
		try {
			$response = $this->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
		} finally {
			WC_Stripe_Logger::$logger = $previous_logger;
		}

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'whsec_new', $response->secret );
		$this->assertSame( 'whsec_new', $settings['test_webhook_secret'] );
		$this->assertSame( 'whsec_new', $settings['test_webhook_data']['signing_secret'] );
		$this->assertCount( 1, $logged_responses );
		$this->assertSame( '[REDACTED]', $logged_responses[0]['secret'] );
	}

	public function test_agentic_api_version() {
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_true' );
		$result = $this->webhook_settings->maybe_autoconfigure_webhooks( 'test' );
		$this->assertSame( WC_Stripe_API::STRIPE_API_VERSION, $result->api_version );
		$this->assertSame( 'we_old', $result->id );
		$this->assertSame( [ 'GET', 'GET' ], array_column( $this->requests, 'method' ) );
		$this->listed_endpoints = [];
		$result                 = $this->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
		$this->assertSame( WC_Stripe_API::AGENTIC_COMMERCE_API_VERSION, $result->api_version );
		$this->requests = [];
		$this->assertNull( $this->webhook_settings->maybe_autoconfigure_webhooks( 'test' ) );
		$this->assertSame( [ 'GET' ], array_column( $this->requests, 'method' ) );
	}


	/** @dataProvider provide_cleanup_failures */
	public function test_cleanup_failure_does_not_fail_saved_configuration( $failure ) {
		$this->listed_endpoints[0]['url'] .= '&old=1';
		$filter                            = static function ( $preempt, $args ) use ( $failure ) {
			if ( 'DELETE' === $args['method'] ) {
				if ( 'exception' === $failure ) {
					throw new Exception( 'Network error' );
				}
				return [
					'response' => [ 'code' => 400 ],
					'body'     => wp_json_encode( [ 'error' => [ 'code' => $failure ] ] ),
				];
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 20, 2 );
		try {
			$result = $this->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}
		$this->assertSame( 'whsec_new', $result->secret );
		$this->assertSame( 'we_new', WC_Stripe_Helper::get_stripe_settings()['test_webhook_data']['id'] );
		$this->assertSame( 'whsec_new', WC_Stripe_Helper::get_stripe_settings()['test_webhook_secret'] );
		$this->assertSame( 'sk_caller', WC_Stripe_API::get_secret_key() );
	}

	public function provide_cleanup_failures() {
		return [ [ 'exception' ], [ 'rate_limit' ], [ 'resource_missing' ] ];
	}

	public function test_cleanup_preserves_new_and_unrelated_endpoints() {
		// A different live-mode ID makes cleanup rely on the previous test-mode ID.
		$settings                       = WC_Stripe_Helper::get_stripe_settings();
		$settings['webhook_data']['id'] = 'we_live';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$url                    = WC_Stripe_Helper::get_webhook_url();
		$this->listed_endpoints = [
			[
				'id'  => 'we_old',
				'url' => $url,
			],
			[
				'id'  => 'we_new',
				'url' => $url,
			],
			[
				'id'       => 'we_duplicate',
				'url'      => $url . '&foo=bar',
				'metadata' => [ 'created_by' => 'woocommerce_gateway_stripe' ],
			],
			[
				'id'  => 'we_manual',
				'url' => $url,
			],
			[
				'id'  => 'we_other',
				'url' => 'https://other.example.com',
			],
			[ 'url' => $url ],
		];
		$this->list_response    = [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode(
				[
					'data'     => [],
					'has_more' => false,
				]
			),
		];
		$this->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
		$deletions = array_filter(
			$this->requests,
			static function ( $request ) {
				return 'DELETE' === $request['method'];
			}
		);
		$this->assertSame( [ 'we_old', 'we_duplicate' ], array_values( array_column( $deletions, 'id' ) ) );
	}

	/**
	 * Status checks use the matching account key, including legacy webhook credentials.
	 *
	 * @dataProvider provide_webhook_status_credentials
	 */
	public function test_webhook_status_authentication( $mode, $legacy_secret, $account_secret, $expected_secret ) {
		$prefix                               = 'test' === $mode ? 'test_' : '';
		$settings                             = WC_Stripe_Helper::get_stripe_settings();
		$settings['testmode']                 = 'test' === $mode ? 'yes' : 'no';
		$settings[ $prefix . 'secret_key' ]   = $account_secret;
		$settings[ $prefix . 'webhook_data' ] = [ 'id' => 'we_status' ];
		if ( null !== $legacy_secret ) {
			$settings[ $prefix . 'webhook_data' ]['secret'] = $legacy_secret;
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode );
		WC_Stripe_API::set_secret_key( '' );
		$headers = [];
		$filter  = function ( $preempt, $args, $url ) use ( &$headers ) {
			$headers[] = $args['headers']['Authorization'];
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [ 'status' => 'enabled' ] ),
			];
		};
		add_filter( 'pre_http_request', $filter, 20, 3 );
		try {
			$account = new WC_Stripe_Webhook_Settings( WC_Stripe_API::class );
			$this->assertSame( '' !== $expected_secret, $account->is_webhook_enabled() );
			$this->assertSame( '' !== $expected_secret, $account->is_webhook_enabled() );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}
		$this->assertSame( '' === $expected_secret ? [] : [ 'Basic ' . base64_encode( $expected_secret . ':' ) ], $headers );
		$this->assertSame( $account_secret, WC_Stripe_API::get_secret_key() );
		WC_Stripe_API::set_secret_key( '' );
	}

	public function provide_webhook_status_credentials() {
		return [
			'live account key' => [ 'live', null, 'sk_live_current', 'sk_live_current' ],
			'test account key' => [ 'test', null, 'sk_test_current', 'sk_test_current' ],
			'empty live copy'  => [ 'live', '', 'sk_live_current', 'sk_live_current' ],
			'empty test copy'  => [ 'test', '', 'sk_test_current', 'sk_test_current' ],
			'legacy live key'  => [ 'live', 'sk_live_old', 'sk_live_current', 'sk_live_old' ],
			'legacy test key'  => [ 'test', 'sk_test_old', 'sk_test_current', 'sk_test_old' ],
			'missing live key' => [ 'live', null, '', '' ],
			'missing test key' => [ 'test', null, '', '' ],
			'empty live keys'  => [ 'live', '', '', '' ],
			'empty test keys'  => [ 'test', '', '', '' ],
		];
	}
}

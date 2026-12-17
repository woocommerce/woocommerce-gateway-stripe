<?php
/**
 * Helper for tests that need to create Option Lock rows.
 *
 * This helper should ONLY be used for unit tests.
 */

class WC_Stripe_Option_Lock_Test_Helper {

	/**
	 * Insert a new Option Lock row.
	 *
	 * @param string      $lock_name       The name of the lock.
	 * @param string|int  $lock_timestamp  The timestamp of the lock.
	 * @param string|null $lock_owner      The owner of the lock. If null, a random UUID will be generated.
	 * @param string      $lock_format     The format of the lock.
	 * @return string The value of the lock.
	 */
	public static function insert_lock( string $lock_name, $lock_timestamp, ?string $lock_owner = null, string $lock_format = 'v2' ): string {
		global $wpdb;

		$value = (string) $lock_timestamp;
		if ( null === $lock_owner ) {
			$lock_owner = wp_generate_uuid4();
		}

		if ( '' !== $lock_owner ) {
			$value .= ':' . $lock_owner;

			if ( '' !== $lock_format ) {
				$value .= ':' . $lock_format;
			}
		}

		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => $lock_name,
				'option_value' => $value,
				'autoload'     => 'off',
			]
		);

		return $value;
	}
}

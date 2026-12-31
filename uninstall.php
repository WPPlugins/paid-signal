<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
// Deleting the plugin disconnects, which also ends the subscription at the end of its month.
$paidsignal_c = get_option( 'paidsignal_connection' );
if ( is_array( $paidsignal_c ) && ! empty( $paidsignal_c['store_id'] ) && ! empty( $paidsignal_c['secret'] ) ) {
	$paidsignal_ts = (string) time();
	wp_remote_post(
		( defined( 'PAIDSIGNAL_API' ) ? PAIDSIGNAL_API : 'https://app.paidsignal.app/woocommerce' ) . '/disconnect',
		array(
			'timeout' => 10,
			'headers' => array(
				'Content-Type'   => 'application/json',
				'X-PS-Store'     => $paidsignal_c['store_id'],
				'X-PS-Timestamp' => $paidsignal_ts,
				'X-PS-Signature' => hash_hmac( 'sha256', $paidsignal_ts . '.{}', $paidsignal_c['secret'] ),
			),
			'body'    => '{}',
		)
	);
}
delete_option( 'paidsignal_connection' );
delete_option( 'paidsignal_unpaid' );
delete_transient( 'paidsignal_challenge' );

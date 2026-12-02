<?php

declare(strict_types=1);

use SooCool\WooCommerce\Checkout\DeliveryCheckoutRequest;
use SooCool\WooCommerce\Checkout\DeliveryOptionsRenderer;
use SooCool\WooCommerce\Checkout\DeliverySchedule;
use SooCool\WooCommerce\Infrastructure\OptionRepository;

defined( 'ABSPATH' ) || exit;

function soocool_available_dates_expect( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Available dates regression: ' . $label );
	}
	echo 'PASS available dates: ' . $label . PHP_EOL;
}

function soocool_available_dates_render( array $settings, DeliverySchedule $schedule, array $options, string $selected = '', array $slot = array( 'time_from' => '', 'time_to' => '' ) ): DOMXPath {
	ob_start();
	( new DeliveryOptionsRenderer( $schedule ) )->render( $settings, $options, $selected, $slot );
	$html = (string) ob_get_clean();
	$doc = new DOMDocument();
	$prior = libxml_use_internal_errors( true );
	try {
		$doc->loadHTML( '<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>' );
	} finally {
		libxml_clear_errors();
		libxml_use_internal_errors( $prior );
	}
	return new DOMXPath( $doc );
}

function soocool_available_dates_values( DOMXPath $xpath, string $query, string $attribute ): array {
	$values = array();
	foreach ( $xpath->query( $query ) as $node ) {
		$values[] = $node->getAttribute( $attribute );
	}
	return $values;
}

// Real schedule, settings normalizer and renderer inside the existing disposable
// WordPress + WooCommerce CI matrix. Read-only overrides; do not persist settings.
function soocool_date_visibility_setting_runtime(): void {
	$key = 'checkout_delivery_hide_unavailable_dates';
	$stored = get_option( OptionRepository::OPTION_NAME );
	$old_user = get_current_user_id();
	$admin_ids = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	soocool_available_dates_expect( count( $admin_ids ) === 1, 'disposable settings administrator exists' );
	$send = static function ( string $method, array $payload = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/soocool/v1/settings' );
		if ( 'POST' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $payload ) );
		}
		return rest_do_request( $request );
	};
	try {
		$legacy = is_array( $stored ) ? $stored : array();
		unset( $legacy[ $key ] );
		update_option( OptionRepository::OPTION_NAME, $legacy );
		$repo = new OptionRepository();
		soocool_available_dates_expect( true === $repo->all()[ $key ], 'older configuration defaults to hide unavailable dates' );
		wp_set_current_user( 0 );
		$denied = $send( 'POST', array( $key => false ) );
		soocool_available_dates_expect( in_array( $denied->get_status(), array( 401, 403 ), true ), 'anonymous settings write denied' );
		wp_set_current_user( (int) $admin_ids[0] );
		$before = $repo->all();
		foreach ( array( false, true, false ) as $value ) {
			$response = $send( 'POST', array( $key => $value ) );
			$data = $response->get_data();
			soocool_available_dates_expect( 200 === $response->get_status() && isset( $data[ $key ] ) && $data[ $key ] === $value, 'REST saves boolean ' . ( $value ? 'true' : 'false' ) );
			$fresh = ( new OptionRepository() )->all();
			soocool_available_dates_expect( $fresh[ $key ] === $value && ( get_option( OptionRepository::OPTION_NAME )[ $key ] ?? null ) === $value, 'database readback and fresh repository agree' );
			$read = $send( 'GET' );
			soocool_available_dates_expect( 200 === $read->get_status() && $read->get_data()[ $key ] === $value, 'REST readback agrees' );
			unset( $fresh[ $key ] );
			$other = $before;
			unset( $other[ $key ] );
			soocool_available_dates_expect( $fresh === $other, 'all other normalized settings preserved' );
		}
		$bad = $send( 'POST', array( $key => 'not-a-boolean' ) );
		soocool_available_dates_expect( 400 === $bad->get_status() && false === ( new OptionRepository() )->all()[ $key ], 'invalid boolean rejected without changing saved state' );
		$unrelated = $send( 'POST', array( 'checkout_delivery_hide_unavailable_slots' => $before['checkout_delivery_hide_unavailable_slots'] ) );
		soocool_available_dates_expect( 200 === $unrelated->get_status() && false === ( new OptionRepository() )->all()[ $key ], 'partial unrelated save preserves disabled toggle' );
	} finally {
		wp_set_current_user( $old_user );
		update_option( OptionRepository::OPTION_NAME, $stored );
	}
	soocool_available_dates_expect( get_option( OptionRepository::OPTION_NAME ) === $stored, 'disposable settings restored' );
}

function soocool_available_dates_runtime(): void {
	$repo = new OptionRepository();
	$fixture = $repo->defaults();
	$fixture['checkout_delivery_enabled'] = true;
	$fixture['checkout_delivery_days_ahead'] = 92;
	$holiday_dates = array( '2026-12-24', '2026-12-26' );
	for ( $day = 1; $day <= 31; $day++ ) {
		$holiday_dates[] = sprintf( '2027-01-%02d', $day );
	}
	$fixture['checkout_delivery_holidays'] = implode( ',', $holiday_dates );
	$fixture['checkout_delivery_hide_unavailable_slots'] = false;
	$clock = '2026-12-02 12:00:00';
	$stored_before = get_option( OptionRepository::OPTION_NAME );
	$override = static function () use ( &$fixture ): array { return $fixture; };
	$now = static function () use ( &$clock ): string { return $clock; };
	$previous_post = $_POST;
	add_filter( 'pre_option_' . OptionRepository::OPTION_NAME, $override );
	add_filter( 'soocool_delivery_schedule_now', $now );
	try {
		$repo = new OptionRepository();
		$settings = $repo->all();
		$schedule = new DeliverySchedule( $repo );
		$options = $schedule->available_options();
		$dates = array_column( $options, 'date' );
		soocool_available_dates_expect( count( $dates ) > 5 && '2026-12-03' === $dates[0], 'known first available delivery after Wednesday morning cutoff fixture' );
		soocool_available_dates_expect( ! array_intersect( $dates, $holiday_dates ) && ! in_array( '2026-12-04', $dates, true ), 'holiday and excluded weekday rules retained' );
		$xpath = soocool_available_dates_render( $settings, $schedule, $options );
		$input = '//input[@name="' . DeliveryCheckoutRequest::FIELD_DATE . '"]';
		$day = '//label[@data-soocool-delivery-month]';
		soocool_available_dates_expect( soocool_available_dates_values( $xpath, $input, 'value' ) === $dates, 'exact date-radio list equals real schedule, chronologically ordered' );
		soocool_available_dates_expect( $xpath->query( $input . '[@disabled or @aria-disabled="true"]' )->length === 0, 'no disabled date radios in HTML' );
		soocool_available_dates_expect( $xpath->query( $day )->length === count( $dates ) && $xpath->query( $day . '[contains(@class,"is-disabled")]' )->length === 0, 'no disabled cards or empty grid placeholders' );
		$months = array_values( array_unique( array_map( static fn ( string $d ): string => substr( $d, 0, 7 ), $dates ) ) );
		soocool_available_dates_expect( array_values( array_unique( soocool_available_dates_values( $xpath, $day, 'data-soocool-delivery-month' ) ) ) === $months && ! in_array( '2027-01', $months, true ), 'empty January omitted from month navigation data' );
		$visible = $day . '[not(@hidden)]/input';
		soocool_available_dates_expect( soocool_available_dates_values( $xpath, $visible, 'value' ) === array_values( array_filter( $dates, static fn ( string $d ): bool => str_starts_with( $d, '2026-12' ) ) ), 'initial month shows only available December dates' );
		soocool_available_dates_expect( $xpath->query( '//button[@data-soocool-month-prev and @disabled]' )->length === 1 && $xpath->query( '//button[@data-soocool-month-next and not(@disabled)]' )->length === 1, 'first month navigation boundaries' );
		soocool_available_dates_expect( soocool_available_dates_values( $xpath, '//*[@data-soocool-time-date]', 'data-soocool-time-date' ) === $dates, 'time groups still match every available date' );
		$last = end( $dates );
		$slot = $schedule->available_time_slots_for_date( $last )[0];
		$chosen = soocool_available_dates_render( $settings, $schedule, $options, $last, $slot );
		soocool_available_dates_expect( soocool_available_dates_values( $chosen, $input . '[@checked]', 'value' ) === array( $last ), 'saved available date remains selected' );
		soocool_available_dates_expect( $chosen->query( '//button[@data-soocool-month-next and @disabled]' )->length === 1 && $chosen->query( '//button[@data-soocool-month-prev and not(@disabled)]' )->length === 1, 'selected last month navigation boundaries' );
		soocool_available_dates_expect( $chosen->query( '//input[@name="' . DeliveryCheckoutRequest::FIELD_TIME_SLOT . '" and @checked]' )->length === 1, 'valid saved daypart remains selected' );
		// Turning the display switch off restores the original gray date cards,
		// including a fully excluded month, without enabling their selection.
		$fixture['checkout_delivery_hide_unavailable_dates'] = false;
		$off_repo = new OptionRepository();
		$off_schedule = new DeliverySchedule( $off_repo );
		$off_options = $off_schedule->available_options();
		$off = soocool_available_dates_render( $off_repo->all(), $off_schedule, $off_options );
		$full = $off_schedule->calendar_dates();
		soocool_available_dates_expect( count( $full ) === 93 && soocool_available_dates_values( $off, $input, 'value' ) === $full, 'switch off restores full bounded calendar' );
		soocool_available_dates_expect( soocool_available_dates_values( $off, $input . '[not(@disabled)]', 'value' ) === $dates, 'switch off preserves exactly the same selectable dates' );
		soocool_available_dates_expect( soocool_available_dates_values( $off, $input . '[@disabled and @aria-disabled="true"]', 'value' ) === array_values( array_diff( $full, $dates ) ), 'excluded dates remain disabled and inaccessible to submission' );
		soocool_available_dates_expect( $off->query( $day . '[contains(@class,"is-disabled")]' )->length === count( $full ) - count( $dates ), 'gray styling restored only for excluded dates' );
		soocool_available_dates_expect( in_array( '2027-01', soocool_available_dates_values( $off, $day, 'data-soocool-delivery-month' ), true ), 'switch off restores disabled-only month' );
		soocool_available_dates_expect( array_column( $off_options, 'date' ) === $dates && ! $off_schedule->is_valid_date( '2026-12-24' ), 'display switch does not affect schedule validation' );
		$invalid = soocool_available_dates_render( $off_repo->all(), $off_schedule, $off_options, '2026-12-24' );
		soocool_available_dates_expect( $invalid->query( $input . '[@checked]' )->length === 0, 'excluded date is never checked' );
		$fixture['checkout_delivery_hide_unavailable_dates'] = true;
		$_POST = array( DeliveryCheckoutRequest::FIELD_DATE => '2026-12-24' );
		$request = new DeliveryCheckoutRequest();
		soocool_available_dates_expect( '' === $request->selected_delivery_date( $options ) && ! $schedule->is_valid_date( '2026-12-24' ), 'stale excluded selection rejected' );
		$fixture['checkout_delivery_days_ahead'] = 7;
		$clock = '2026-12-02 13:00:00';
		$repo = new OptionRepository();
		$schedule = new DeliverySchedule( $repo );
		$options = $schedule->available_options();
		$xpath = soocool_available_dates_render( $repo->all(), $schedule, $options );
		soocool_available_dates_expect( count( $options ) > 0 && ! $schedule->is_valid_date( '2026-12-03' ) && soocool_available_dates_values( $xpath, $input, 'value' ) === array_column( $options, 'date' ), 'cutoff-expired date disappears from fresh render' );
		soocool_available_dates_expect( $xpath->query( '//*[@data-soocool-month-nav]' )->length === 0, 'no month navigation when only one available month' );
		$all = array();
		$start = new DateTimeImmutable( '2026-12-02' );
		for ( $offset = 0; $offset <= 7; $offset++ ) {
			$all[] = $start->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
		}
		$fixture['checkout_delivery_holidays'] = implode( ',', $all );
		$repo = new OptionRepository();
		$schedule = new DeliverySchedule( $repo );
		$options = $schedule->available_options();
		$xpath = soocool_available_dates_render( $repo->all(), $schedule, $options );
		soocool_available_dates_expect( array() === $options && $xpath->query( $input )->length === 0 && $xpath->query( '//*[@data-soocool-month-nav]' )->length === 0, 'all dates unavailable: no empty calendar or navigation' );
		soocool_available_dates_expect( $xpath->query( '//*[@role="status" and contains(@class,"soocool-delivery-options__notice")]' )->length === 1, 'existing no-delivery message retained' );
	} finally {
		remove_filter( 'soocool_delivery_schedule_now', $now );
		remove_filter( 'pre_option_' . OptionRepository::OPTION_NAME, $override );
		$_POST = $previous_post;
	}
	soocool_available_dates_expect( get_option( OptionRepository::OPTION_NAME ) === $stored_before, 'stored configuration unchanged' );
}

function soocool_recurring_holidays_runtime(): void {
	$key = 'checkout_delivery_recurring_holidays';
	$stored = get_option( OptionRepository::OPTION_NAME );
	$old_user = get_current_user_id();
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$send = static function ( array $payload ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/soocool/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $payload ) );
		return rest_do_request( $request );
	};
	try {
		$legacy = is_array( $stored ) ? $stored : array();
		unset( $legacy[ $key ] );
		update_option( OptionRepository::OPTION_NAME, $legacy );
		$before = ( new OptionRepository() )->all();
		soocool_available_dates_expect( '' === $before[ $key ], 'annual exclusions empty by default on upgrade' );
		wp_set_current_user( 0 );
		soocool_available_dates_expect( in_array( $send( array( $key => '12-25' ) )->get_status(), array( 401, 403 ), true ), 'anonymous annual exclusions save denied' );
		wp_set_current_user( (int) $admins[0] );
		$result = $send( array( $key => '12-25, 02-29, 01-01, 12-25' ) );
		$canonical = '01-01, 02-29, 12-25';
		soocool_available_dates_expect( 200 === $result->get_status() && $result->get_data()[ $key ] === $canonical, 'annual dates sorted and deduplicated; leap day accepted' );
		$fresh = ( new OptionRepository() )->all();
		soocool_available_dates_expect( $fresh[ $key ] === $canonical && get_option( OptionRepository::OPTION_NAME )[ $key ] === $canonical, 'annual settings persisted in database' );
		unset( $fresh[ $key ], $before[ $key ] );
		soocool_available_dates_expect( $fresh === $before, 'all prior settings preserved by annual-date save' );
		foreach ( array( '02-30', '04-31', '13-01', '00-10', '12-00', '2-09', '2026-12-25', '<b>12-25</b>', array( '12-25' ), 1225, str_repeat( '12-25,', 367 ), str_repeat( ' ', 5001 ) ) as $bad ) {
			$result = $send( array( $key => $bad ) );
			soocool_available_dates_expect( 400 === $result->get_status() && ( new OptionRepository() )->all()[ $key ] === $canonical, 'invalid annual input rejected without mutation' );
		}
		soocool_available_dates_expect( ! ( new OptionRepository() )->update( array( $key => '02-30' ) ) && ( new OptionRepository() )->all()[ $key ] === $canonical, 'direct invalid repository update rejected' );
		$result = $send( array( 'checkout_delivery_hide_unavailable_dates' => $before['checkout_delivery_hide_unavailable_dates'] ) );
		soocool_available_dates_expect( 200 === $result->get_status() && ( new OptionRepository() )->all()[ $key ] === $canonical, 'partial existing setting save retains recurring dates' );
		$result = $send( array( $key => '' ) );
		soocool_available_dates_expect( 200 === $result->get_status() && '' === ( new OptionRepository() )->all()[ $key ], 'clearing annual dates disables only this rule' );
	} finally {
		wp_set_current_user( $old_user );
		update_option( OptionRepository::OPTION_NAME, $stored );
	}
	$fixture = ( new OptionRepository() )->defaults();
	$fixture['checkout_delivery_enabled'] = true;
	$fixture['checkout_delivery_days_ahead'] = 92;
	$fixture['checkout_delivery_holidays'] = '2026-12-24';
	$clock = '2026-12-02 12:00:00';
	$override = static function () use ( &$fixture ): array { return $fixture; };
	$now = static function () use ( &$clock ): string { return $clock; };
	$old_post = $_POST;
	add_filter( 'pre_option_' . OptionRepository::OPTION_NAME, $override );
	add_filter( 'soocool_delivery_schedule_now', $now );
	try {
		foreach ( array( '2026-12-02 12:00:00' => '2026-12-03', '2029-11-30 12:00:00' => '2029-12-03' ) as $time => $target ) {
			$clock = $time;
			$fixture[ $key ] = '';
			$fixture['checkout_delivery_hide_unavailable_dates'] = true;
			$baseline = array_column( ( new DeliverySchedule( new OptionRepository() ) )->available_options(), 'date' );
			soocool_available_dates_expect( in_array( $target, $baseline, true ), 'annual fixture has a selectable date in each tested year' );
			$fixture[ $key ] = '12-03, 01-02, 02-29, 12-24';
			$repo = new OptionRepository();
			$schedule = new DeliverySchedule( $repo );
			$options = $schedule->available_options();
			$expected = array_values( array_filter( $baseline, static fn ( string $date ): bool => ! in_array( substr( $date, 5 ), array( '12-03', '01-02', '02-29', '12-24' ), true ) ) );
			soocool_available_dates_expect( array_column( $options, 'date' ) === $expected && count( $expected ) < count( $baseline ), 'annual dates excluded exactly without changing any other available day' );
			soocool_available_dates_expect( ! $schedule->is_valid_date( $target ) && array() === $schedule->available_time_slots_for_date( $target ), 'blocked annual date and dayparts rejected server-side' );
			$_POST = array( DeliveryCheckoutRequest::FIELD_DATE => $target );
			soocool_available_dates_expect( '' === ( new DeliveryCheckoutRequest() )->selected_delivery_date( $options ), 'stale annual selection rejected' );
			$input = '//input[@name="' . DeliveryCheckoutRequest::FIELD_DATE . '"]';
			$xpath = soocool_available_dates_render( $repo->all(), $schedule, $options );
			soocool_available_dates_expect( soocool_available_dates_values( $xpath, $input, 'value' ) === $expected, 'hidden mode omits annual blocked cards' );
			$fixture['checkout_delivery_hide_unavailable_dates'] = false;
			$repo = new OptionRepository();
			$schedule = new DeliverySchedule( $repo );
			$xpath = soocool_available_dates_render( $repo->all(), $schedule, $schedule->available_options(), $target );
			soocool_available_dates_expect( $xpath->query( $input . '[@value="' . $target . '" and @disabled and not(@checked)]' )->length === 1, 'gray mode shows annual blocked date disabled' );
			soocool_available_dates_expect( soocool_available_dates_values( $xpath, $input . '[not(@disabled)]', 'value' ) === $expected, 'annual dates compose with existing visibility switch' );
			$fixture[ $key ] = '';
			soocool_available_dates_expect( array_column( ( new DeliverySchedule( new OptionRepository() ) )->available_options(), 'date' ) === $baseline, 'cleared annual rule restores original schedule' );
		}
	} finally {
		remove_filter( 'pre_option_' . OptionRepository::OPTION_NAME, $override );
		remove_filter( 'soocool_delivery_schedule_now', $now );
		$_POST = $old_post;
	}
	soocool_available_dates_expect( get_option( OptionRepository::OPTION_NAME ) === $stored, 'annual-date test restores fixture settings' );
}

soocool_date_visibility_setting_runtime();
soocool_available_dates_runtime();
soocool_recurring_holidays_runtime();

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

soocool_available_dates_runtime();

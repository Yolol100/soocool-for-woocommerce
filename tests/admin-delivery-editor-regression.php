<?php
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['soocool_editor_clock'] = '2026-12-26 10:00:00';
	$GLOBALS['soocool_editor_allowed'] = true;
	$GLOBALS['soocool_editor_nonce'] = true;

	function __( string $text, string $domain = '' ): string { return $text; }
	function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Europe/Amsterdam' ); }
	function apply_filters( string $hook, mixed $value ): mixed {
		return 'soocool_delivery_schedule_now' === $hook ? $GLOBALS['soocool_editor_clock'] : $value;
	}
	function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( string $value ): string { return esc_attr( $value ); }
	function esc_html__( string $value, string $domain ): string { return esc_html( $value ); }
	function esc_url( string $value ): string { return esc_attr( $value ); }
	function selected( mixed $value, mixed $expected, bool $echo = true ): string {
		$result = (string) $value === (string) $expected ? ' selected="selected"' : '';
		if ( $echo ) { echo $result; }
		return $result;
	}
	function wp_nonce_field( string $action, string $name, bool $referer ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="fixture" />';
	}
	function check_admin_referer( string $action, string $name ): void {
		if ( ! $GLOBALS['soocool_editor_nonce'] || 'soocool_update_delivery_date_42' !== $action || '_soocool_delivery_nonce' !== $name ) {
			throw new RuntimeException( 'nonce_denied' );
		}
	}
	function current_user_can( string $capability ): bool { return 'manage_woocommerce' === $capability && $GLOBALS['soocool_editor_allowed']; }
	function wp_die( string $message, string $title = '', array $args = array() ): never { throw new RuntimeException( 'denied_' . (string) ( $args['response'] ?? 0 ) ); }
	function admin_url( string $path ): string { return 'https://example.invalid/wp-admin/' . $path; }
	function wp_get_referer(): string { return admin_url( 'post.php' ); }
	function wp_unslash( string $value ): string { return stripslashes( $value ); }
	function add_query_arg( string $key, string $value, string $url ): string { return $url . '?' . $key . '=' . $value; }
	function wp_safe_redirect( string $url ): never { throw new RuntimeException( 'redirect:' . $url ); }
	function wc_get_order( int $order_id ): ?WC_Order { return 42 === $order_id ? $GLOBALS['soocool_editor_order'] : null; }

	class WC_Order {
		public array $meta = array();
		public array $notes = array();
		public int $saves = 0;
		public function get_id(): int { return 42; }
		public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
		public function save(): int { ++$this->saves; return $this->get_id(); }
		public function add_order_note( string $message ): void { $this->notes[] = $message; }
	}
}

namespace SooCool\WooCommerce\Infrastructure {
	// Only the persistence boundary is replaced: the production date, slot and holiday checks run unchanged.
	final class OptionRepository {
		public function __construct( private readonly array $settings = array() ) {}
		public function all(): array { return $this->settings; }
		public function default_delivery_rules(): array { return ( new OptionDefaults() )->delivery_rules(); }
		public function default_delivery_time_slots(): array { return ( new OptionDefaults() )->delivery_time_slots(); }
		public function default_delivery_schedule(): array { return ( new OptionDefaults() )->delivery_schedule(); }
	}
}

namespace {
	use SooCool\WooCommerce\Admin\OrderMetaBox;
	use SooCool\WooCommerce\Admin\OrderStatusPresenter;
	use SooCool\WooCommerce\Checkout\DeliverySchedule;
	use SooCool\WooCommerce\Domain\OrderSyncCoordinator;
	use SooCool\WooCommerce\Infrastructure\OptionDefaults;
	use SooCool\WooCommerce\Infrastructure\OptionRepository;
	use SooCool\WooCommerce\WooCommerce\OrderMeta;

	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'SooCool\\WooCommerce\\';
			if ( str_starts_with( $class, $prefix ) ) {
				$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) { require $file; }
			}
		}
	);

	function soocool_editor_expect( bool $condition, string $message ): void {
		if ( ! $condition ) { throw new RuntimeException( $message ); }
		echo 'PASS: ' . $message . PHP_EOL;
	}

	function soocool_editor_box( DeliverySchedule $schedule ): OrderMetaBox {
		// An unlinked order cannot reach the remote coordinator; an accidental call fails.
		$coordinator = ( new ReflectionClass( OrderSyncCoordinator::class ) )->newInstanceWithoutConstructor();
		return new OrderMetaBox( new OrderMeta(), new OrderStatusPresenter(), $schedule, $coordinator );
	}

	function soocool_editor_render( OrderMetaBox $box, WC_Order $order, string $date, string $from, string $to ): array {
		$method = new ReflectionMethod( $box, 'render_delivery_date_editor' );
		ob_start();
		$method->invoke( $box, $order, $date, $date, $from, $to );
		$html = (string) ob_get_clean();
		$options = array();
		preg_match_all( '/<option value="([^"]*)"([^>]*)>(.*?)<\/option>/s', $html, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$options[] = array(
				'value' => html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ),
				'selected' => str_contains( $match[2], 'selected' ),
				'disabled' => str_contains( $match[2], 'disabled' ),
				'label' => html_entity_decode( $match[3], ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $options;
	}

	function soocool_editor_post( OrderMetaBox $box, string $value ): string {
		$_POST = array( 'order_id' => '42', 'soocool_requested_delivery_moment' => $value );
		try {
			$box->handle_update_delivery_date();
		} catch ( RuntimeException $error ) {
			return $error->getMessage();
		} finally {
			$_POST = array();
		}
		throw new RuntimeException( 'Expected redirect or authorization rejection' );
	}

	$defaults = new OptionDefaults();
	$settings = array(
		'checkout_delivery_enabled' => true,
		'checkout_delivery_days_ahead' => 92,
		'checkout_delivery_holidays' => '2026-12-31',
		'checkout_delivery_recurring_holidays' => '01-02',
		'checkout_delivery_schedule' => $defaults->delivery_schedule(),
	);
	$schedule = new DeliverySchedule( new OptionRepository( $settings ) );
	$box = soocool_editor_box( $schedule );
	$order = new WC_Order();
	$order->meta = array(
		OrderMeta::REQUESTED_DELIVERY_DATE => '2026-12-24',
		OrderMeta::REQUESTED_DELIVERY_LABEL => 'donderdag 24 december',
		OrderMeta::REQUESTED_DELIVERY_TIME_FROM => '08:00',
		OrderMeta::REQUESTED_DELIVERY_TIME_TO => '18:00',
		OrderMeta::REQUESTED_DELIVERY_TIME_LABEL => 'Ochtend - Middag (08:00 - 18:00)',
	);
	$GLOBALS['soocool_editor_order'] = $order;
	$expected = array();
	foreach ( $schedule->available_options() as $date ) {
		foreach ( $schedule->available_time_slots_for_date( $date['date'] ) as $slot ) {
			$expected[] = $date['date'] . '|' . $slot['time_from'] . '|' . $slot['time_to'];
		}
	}
	$earliest = $expected[0];
	$farthest = $expected[ count( $expected ) - 1 ];
	soocool_editor_expect( str_starts_with( $earliest, '2026-12-28|' ) && str_starts_with( $farthest, '2027-03-' ), 'fixture includes December earliest and March latest' );

	$options = soocool_editor_render( $box, $order, '2026-12-24', '08:00', '18:00' );
	$enabled = array_values( array_filter( $options, static fn ( array $option ): bool => ! $option['disabled'] ) );
	soocool_editor_expect( array_column( $enabled, 'value' ) === $expected, 'all selectable delivery moments exactly equal the production schedule' );
	$selected = array_values( array_filter( $options, static fn ( array $option ): bool => $option['selected'] ) );
	soocool_editor_expect( 1 === count( $selected ) && $selected[0]['disabled'] && '' === $selected[0]['value'], 'historical saved moment remains a single disabled selection' );
	echo 'Observed selected index: ' . array_search( $selected[0], $options, true ) . '; first selectable: ' . $earliest . '; farthest: ' . $farthest . PHP_EOL;
	soocool_editor_expect( $options[0] === $selected[0] && $options[1]['value'] === $earliest && end( $options )['value'] === $farthest, 'stale selection is first so dropdown opens alongside nearest valid delivery dates, not March' );

	[ $date, $from, $to ] = explode( '|', $earliest );
	$valid = soocool_editor_render( $box, $order, $date, $from, $to );
	$selected = array_values( array_filter( $valid, static fn ( array $option ): bool => $option['selected'] ) );
	soocool_editor_expect( array_column( $valid, 'value' ) === $expected && 1 === count( $selected ) && $earliest === $selected[0]['value'] && ! $selected[0]['disabled'], 'valid current selection and chronological choices are preserved' );
	$empty = soocool_editor_render( $box, $order, '', '', '' );
	soocool_editor_expect( array_column( $empty, 'value' ) === $expected && ! array_filter( $empty, static fn ( array $option ): bool => $option['disabled'] || $option['selected'] ), 'order without saved date has no fabricated historical option' );
	$stale_slot = soocool_editor_render( $box, $order, $date, '01:00', '02:00' );
	soocool_editor_expect( $stale_slot[0]['disabled'] && $stale_slot[0]['selected'] && $stale_slot[1]['value'] === $earliest, 'unavailable saved time slot also keeps nearest choices visible' );

	$before = $order->meta;
	foreach ( array( '', '2026-12-24|08:00|18:00', '2026-12-29|08:00|18:00', '2026-12-31|08:00|18:00', '2027-01-02|08:00|18:00', $date . '|01:00|02:00' ) as $bad ) {
		soocool_editor_expect( str_ends_with( soocool_editor_post( $box, $bad ), 'soocool_notice=invalid_delivery_date' ) && $order->meta === $before && 0 === $order->saves, 'invalid selection rejected without saving: ' . ( '' === $bad ? 'placeholder' : $bad ) );
	}
	$GLOBALS['soocool_editor_allowed'] = false;
	soocool_editor_expect( 'denied_403' === soocool_editor_post( $box, $earliest ) && 0 === $order->saves, 'administrator capability remains mandatory' );
	$GLOBALS['soocool_editor_allowed'] = true;
	$GLOBALS['soocool_editor_nonce'] = false;
	soocool_editor_expect( 'nonce_denied' === soocool_editor_post( $box, $earliest ) && 0 === $order->saves, 'nonce validation remains mandatory' );
	$GLOBALS['soocool_editor_nonce'] = true;
	soocool_editor_expect( str_ends_with( soocool_editor_post( $box, $earliest ), 'soocool_notice=delivery_date_updated' ) && 1 === $order->saves && $date === $order->meta[ OrderMeta::REQUESTED_DELIVERY_DATE ] && $from === $order->meta[ OrderMeta::REQUESTED_DELIVERY_TIME_FROM ] && $to === $order->meta[ OrderMeta::REQUESTED_DELIVERY_TIME_TO ] && 1 === count( $order->notes ), 'nearest available replacement saves exact order date/time and note' );

	foreach ( array( '2026-12-26 13:00:00', '2026-12-26 17:00:00' ) as $clock ) {
		$GLOBALS['soocool_editor_clock'] = $clock;
		$fresh = new DeliverySchedule( new OptionRepository( $settings ) );
		soocool_editor_expect( ! $fresh->is_valid_time_slot( '2026-12-28', '08:00', '18:00' ), 'existing cutoff/pickup restriction remains at ' . $clock );
	}
	$settings['checkout_delivery_enabled'] = false;
	$disabled = new DeliverySchedule( new OptionRepository( $settings ) );
	soocool_editor_expect( array() === soocool_editor_render( soocool_editor_box( $disabled ), $order, $date, $from, $to ), 'no fake choices when schedule is disabled' );
	echo 'Admin delivery selector regression passed.' . PHP_EOL;
}


<?php

declare(strict_types=1);

namespace SooCool\WooCommerce\Admin;

use SooCool\WooCommerce\Infrastructure\NumericIdentifier;
use SooCool\WooCommerce\Infrastructure\OptionDefaults;
use SooCool\WooCommerce\Infrastructure\ProviderContext;
use SooCool\WooCommerce\Checkout\DeliverySchedule;
use SooCool\WooCommerce\Domain\OrderSyncCoordinator;
use SooCool\WooCommerce\WooCommerce\OrderActions;
use SooCool\WooCommerce\WooCommerce\OrderMeta;
use WC_Order;

defined( 'ABSPATH' ) || exit;

final class OrderMetaBox {

	private readonly ProviderContext $provider_context;

	public function __construct(
		private readonly OrderMeta $meta,
		private readonly OrderStatusPresenter $presenter,
		private readonly DeliverySchedule $schedule,
		private readonly OrderSyncCoordinator $coordinator,
		?ProviderContext $provider_context = null
	) {
		$this->provider_context = $provider_context ?? new ProviderContext();
	}

	public function register(): void {
		add_meta_box(
			'soocool-order-status',
			__( 'SooCool', 'soocool-for-woocommerce' ),
			array( $this, 'render' ),
			wc_get_page_screen_id( 'shop-order' ),
			'side',
			'default'
		);
	}

	public function render( object $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$soocool_order_id      = $this->meta->get_soocool_order_id( $order );
		$current_provider_link = $this->is_synced_in_current_provider( $order );
		$status                = $this->meta->get_sync_status( $order );
		$display_status        = $this->presenter->display_status( $status, $current_provider_link );
		$error                 = $this->presenter->display_error( $this->meta->get_last_error( $order ) );
		$tracking_code         = $current_provider_link ? $this->meta->get_tracking_code( $order ) : '';
		$good_ids              = $current_provider_link ? $this->meta->get_good_ids( $order ) : array();
		$delivery_label  = $this->meta->get_requested_delivery_label( $order );
		$delivery_date   = $this->meta->get_requested_delivery_date( $order );
		$time_label      = $this->meta->get_requested_delivery_time_label( $order );

		echo '<div class="soocool-order-card">';
		echo '<div class="soocool-order-card__header"><span class="soocool-order-card__kicker">' . esc_html__( 'SooCool-status', 'soocool-for-woocommerce' ) . '</span><span class="' . esc_attr( $this->presenter->badge_class( $display_status ) ) . '">' . esc_html( $this->presenter->label( $display_status ) ) . '</span></div>';
		echo '<div class="soocool-order-section-title">' . esc_html__( 'Status & koppeling', 'soocool-for-woocommerce' ) . '</div>';
		echo '<dl class="soocool-order-meta-list">';
		$this->render_meta_row( __( 'SooCool order-ID', 'soocool-for-woocommerce' ), '' !== $soocool_order_id ? $soocool_order_id : __( 'Nog niet gekoppeld', 'soocool-for-woocommerce' ) );
		if ( '' !== $delivery_label || '' !== $delivery_date ) {
			$delivery_moment = '' !== $delivery_label ? $delivery_label : $delivery_date;
			if ( '' !== $time_label ) {
				$delivery_moment .= ', ' . $time_label;
			}
			$this->render_meta_row( __( 'Gekozen bezorgmoment', 'soocool-for-woocommerce' ), $delivery_moment );
		}
		$pickup_moment = $this->pickup_moment_label( $delivery_date );
		if ( '' !== $pickup_moment ) {
			$this->render_meta_row( __( 'Gewenste ophaaltijdsvenster', 'soocool-for-woocommerce' ), $pickup_moment );
		}
		if ( '' !== $tracking_code ) {
			$this->render_meta_row( __( 'Track & trace-code', 'soocool-for-woocommerce' ), $tracking_code );
		}
		if ( array() !== $good_ids ) {
			$this->render_meta_row( __( 'SooCool-goederen-ID’s', 'soocool-for-woocommerce' ), implode( ', ', $good_ids ) );
		}
		echo '</dl>';
		if ( '' !== $soocool_order_id && ! $current_provider_link ) {
			echo '<div class="soocool-order-alert is-warning"><strong>' . esc_html__( 'API-context gewijzigd', 'soocool-for-woocommerce' ) . '</strong><br />' . esc_html__( 'Deze opgeslagen SooCool-koppeling hoort niet aantoonbaar bij de actieve API-context. Synchroniseer de order opnieuw voordat je update-, annuleer- of labelacties uitvoert.', 'soocool-for-woocommerce' ) . '</div>';
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			$this->render_sync_action( $order, $status );
			$this->render_label_actions( $order, $good_ids );
			$this->render_delivery_date_editor(
				$order,
				$delivery_date,
				$delivery_label,
				$this->meta->get_requested_delivery_time_from( $order ),
				$this->meta->get_requested_delivery_time_to( $order )
			);
		}

		if ( '' !== $error ) {
			echo '<div class="soocool-order-alert is-error"><strong>' . esc_html__( 'Laatste fout', 'soocool-for-woocommerce' ) . '</strong><br />' . esc_html( $error ) . '</div>';
		}
		echo '</div>';
	}

	private function is_synced_in_current_provider( WC_Order $order ): bool {
		if ( ! $this->meta->is_synced( $order ) ) {
			return false;
		}

		$provider_context = $this->meta->get_provider_context( $order );
		return '' !== $provider_context && $this->provider_context->matches_provider( $provider_context );
	}

	private function render_sync_action( WC_Order $order, string $status ): void {
		if ( $this->is_synced_in_current_provider( $order ) ) {
			return;
		}

		$order_id = absint( $order->get_id() );
		if ( 0 >= $order_id ) {
			return;
		}

		$status       = sanitize_key( $status );
		$is_failed   = in_array( $status, $this->presenter->failed_statuses(), true );
		$is_pending  = in_array( $status, $this->presenter->pending_statuses(), true );
		$button_label = $is_failed
			? __( 'Opnieuw synchroniseren met SooCool', 'soocool-for-woocommerce' )
			: __( 'Synchroniseer nu met SooCool', 'soocool-for-woocommerce' );
		$help = $is_pending
			? __( 'Er staat mogelijk al een achtergrondsynchronisatie open. Gebruik deze knop wanneer de automatische taak niet wordt uitgevoerd.', 'soocool-for-woocommerce' )
			: __( 'Verstuurt deze order direct en veilig naar SooCool. Een bestaande SooCool-order met dezelfde orderreferentie wordt gekoppeld in plaats van dubbel aangemaakt.', 'soocool-for-woocommerce' );

		echo '<div class="soocool-order-action-group soocool-order-sync-action">';
		echo '<div class="soocool-order-action-group__title">' . esc_html__( 'Synchronisatie', 'soocool-for-woocommerce' ) . '</div>';
		echo '<button type="button" class="button button-primary soocool-order-button" data-soocool-manual-sync="1" data-action="' . esc_attr( OrderActions::MANUAL_SYNC_AJAX_ACTION ) . '" data-order-id="' . esc_attr( (string) $order_id ) . '" data-nonce="' . esc_attr( wp_create_nonce( OrderActions::MANUAL_SYNC_NONCE_ACTION . $order_id ) ) . '" data-soocool-confirm="' . esc_attr__( 'Deze order nu naar SooCool synchroniseren?', 'soocool-for-woocommerce' ) . '"' . ( $this->meta->is_synced( $order ) ? ' data-soocool-auto-reconcile="1" data-soocool-reconcile-action="' . esc_attr( OrderActions::RECONCILE_AJAX_ACTION ) . '"' : '' ) . '>' . esc_html( $button_label ) . '</button>';
		echo '<p class="description soocool-order-action-help">' . esc_html( $help ) . '</p>';
		echo '<div class="soocool-order-alert soocool-manual-sync-feedback" hidden aria-live="polite"></div>';
		echo '</div>';
	}

	/** @param array<int, int> $good_ids */
	private function render_label_actions( WC_Order $order, array $good_ids ): void {
		if ( ! $this->is_synced_in_current_provider( $order ) ) {
			return;
		}

		$order_id = absint( $order->get_id() );
		if ( 0 >= $order_id ) {
			return;
		}

		$order_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=soocool_download_label&order_id=' . $order_id ),
			'soocool_download_label_' . $order_id
		);

		echo '<div class="soocool-order-action-group">';
		echo '<div class="soocool-order-button-stack">';
		echo '<a class="button button-secondary soocool-order-button" href="' . esc_url( $order_url ) . '">' . esc_html__( 'Download orderlabel', 'soocool-for-woocommerce' ) . '</a>';

		if ( array() !== $good_ids ) {
			$good_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=soocool_download_label&order_id=' . $order_id . '&good_ids=' . rawurlencode( implode( ',', $good_ids ) ) ),
				'soocool_download_good_labels_' . $order_id
			);
			echo '<a class="button button-secondary soocool-order-button" href="' . esc_url( $good_url ) . '">' . esc_html__( 'Download goederenlabel', 'soocool-for-woocommerce' ) . '</a>';
		}

		echo '</div>';
		echo '</div>';
	}

	public function render_delivery_date_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This read-only notice flag is set after a nonce-checked admin redirect and does not mutate data; value is sanitized immediately on this line.
		$notice = isset( $_GET['soocool_notice'] ) && is_scalar( $_GET['soocool_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['soocool_notice'] ) ) : '';
		if ( 'delivery_date_updated' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'SooCool bezorgmoment bijgewerkt.', 'soocool-for-woocommerce' ) . '</p></div>';
		} elseif ( 'delivery_date_updated_remote_failed' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'SooCool bezorgmoment bijgewerkt.', 'soocool-for-woocommerce' ) . ' ' . esc_html__( 'SooCool-update na wijziging van het bezorgmoment is mislukt.', 'soocool-for-woocommerce' ) . '</p></div>';
		} elseif ( 'invalid_delivery_date' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Kies een geldig beschikbaar SooCool bezorgmoment.', 'soocool-for-woocommerce' ) . '</p></div>';
		} elseif ( 'sync_success' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Order succesvol met SooCool gesynchroniseerd.', 'soocool-for-woocommerce' ) . '</p></div>';
		} elseif ( 'sync_existing' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Bestaande SooCool-order gevonden en aan deze WooCommerce-order gekoppeld.', 'soocool-for-woocommerce' ) . '</p></div>';
		}
	}

	public function handle_update_delivery_date(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Order ID is needed to build the nonce action and is sanitized before use; nonce is checked immediately below.
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? ( NumericIdentifier::positive( wp_unslash( (string) $_POST['order_id'] ) ) ?? 0 ) : 0;
		if ( 0 >= $order_id ) {
			wp_die( esc_html__( 'Ongeldige order.', 'soocool-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( 'soocool_update_delivery_date_' . $order_id, '_soocool_delivery_nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Je mag deze order niet bijwerken.', 'soocool-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Ongeldige order.', 'soocool-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is checked above; value is sanitized immediately on this line.
		$moment = isset( $_POST['soocool_requested_delivery_moment'] ) && is_scalar( $_POST['soocool_requested_delivery_moment'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['soocool_requested_delivery_moment'] ) ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}\|([01]\d|2[0-3]):[0-5]\d\|([01]\d|2[0-3]):[0-5]\d$/', $moment ) ) {
			$this->redirect_with_notice( $order, 'invalid_delivery_date' );
		}

		$parts     = explode( '|', $moment, 3 );
		$date      = (string) ( $parts[0] ?? '' );
		$time_from = (string) ( $parts[1] ?? '' );
		$time_to   = (string) ( $parts[2] ?? '' );

		$new_time = $this->schedule->available_time_slot_label( $date, $time_from, $time_to );
		if ( '' === $new_time ) {
			$this->redirect_with_notice( $order, 'invalid_delivery_date' );
		}

		$current_date  = $this->meta->get_requested_delivery_date( $order );
		$current_label = $this->meta->get_requested_delivery_label( $order );
		$current_from  = $this->meta->get_requested_delivery_time_from( $order );
		$current_to    = $this->meta->get_requested_delivery_time_to( $order );
		$current_time  = $this->meta->get_requested_delivery_time_label( $order );
		$new_label     = $this->schedule->format_label( $date );

		$moment_changed = $date !== $current_date || $time_from !== $current_from || $time_to !== $current_to;
		$labels_changed = $new_label !== $current_label || $new_time !== $current_time;
		$changed        = $moment_changed || $labels_changed;
		if ( $changed ) {
			$order->update_meta_data( OrderMeta::REQUESTED_DELIVERY_DATE, $date );
			$order->update_meta_data( OrderMeta::REQUESTED_DELIVERY_LABEL, $new_label );
			$order->update_meta_data( OrderMeta::REQUESTED_DELIVERY_TIME_FROM, $time_from );
			$order->update_meta_data( OrderMeta::REQUESTED_DELIVERY_TIME_TO, $time_to );
			$order->update_meta_data( OrderMeta::REQUESTED_DELIVERY_TIME_LABEL, $new_time );
			$order->save();

			$old_value = '' !== $current_label ? $current_label : ( '' !== $current_date ? $current_date : __( 'geen', 'soocool-for-woocommerce' ) );
			if ( '' !== $current_time ) {
				$old_value .= ', ' . $current_time;
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: old delivery moment label, 2: new delivery moment label. */
					__( 'SooCool bezorgmoment gewijzigd van %1$s naar %2$s.', 'soocool-for-woocommerce' ),
					$old_value,
					$new_label . ', ' . $new_time
				)
			);
		}

		$remote_updated = $this->sync_delivery_moment_to_soocool( $order );
		$this->redirect_with_notice( $order, $remote_updated ? 'delivery_date_updated' : 'delivery_date_updated_remote_failed' );
	}

	private function sync_delivery_moment_to_soocool( WC_Order $order ): bool {
		if ( '' === $this->meta->get_soocool_order_id( $order ) ) {
			return true;
		}

		$result = $this->coordinator->update_order( $order );
		if ( (bool) ( $result['success'] ?? false ) ) {
			$order->add_order_note( __( 'SooCool-order bijgewerkt met het gekozen bezorgmoment.', 'soocool-for-woocommerce' ) );
			return true;
		}

		$order->add_order_note( sanitize_text_field( (string) ( $result['message'] ?? __( 'SooCool-update na wijziging van het bezorgmoment is mislukt.', 'soocool-for-woocommerce' ) ) ) );
		return false;
	}

	private function render_delivery_date_editor( WC_Order $order, string $current_date, string $current_label, string $current_time_from, string $current_time_to ): void {
		$options = $this->schedule->available_options();
		if ( array() === $options ) {
			echo '<div class="soocool-order-action-group soocool-order-delivery-editor">';
			echo '<div class="soocool-order-action-group__title">' . esc_html__( 'Bezorgmoment', 'soocool-for-woocommerce' ) . '</div>';
			echo '<p class="description">' . esc_html__( 'Er zijn momenteel geen geldige bezorgmomenten beschikbaar in het checkoutschema.', 'soocool-for-woocommerce' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<div class="soocool-order-action-group soocool-order-delivery-editor">';
		echo '<div class="soocool-order-action-group__title">' . esc_html__( 'Bezorgmoment', 'soocool-for-woocommerce' ) . '</div>';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" />';
		wp_nonce_field( 'soocool_update_delivery_date_' . (int) $order->get_id(), '_soocool_delivery_nonce', false );
		echo '<label class="screen-reader-text" for="soocool-requested-delivery-moment">' . esc_html__( 'Kies bezorgmoment', 'soocool-for-woocommerce' ) . '</label>';
		echo '<select id="soocool-requested-delivery-moment" class="soocool-order-delivery-editor__select" name="soocool_requested_delivery_moment">';

		$has_current = false;
		$moments     = array();
		foreach ( $options as $option ) {
			$date  = (string) ( $option['date'] ?? '' );
			$label = (string) ( $option['label'] ?? '' );
			if ( '' === $date || '' === $label ) {
				continue;
			}

			foreach ( $this->schedule->available_time_slots_for_date( $date ) as $slot ) {
				$time_from  = (string) $slot['time_from'];
				$time_to    = (string) $slot['time_to'];
				$time_label = (string) $slot['display_label'];
				$value      = $date . '|' . $time_from . '|' . $time_to;
				$selected   = $date === $current_date && $time_from === $current_time_from && $time_to === $current_time_to;
				if ( $selected ) {
					$has_current = true;
				}

				$moments[] = array(
					'value'    => $value,
					'label'    => $label . ', ' . $time_label,
					'selected' => $selected,
				);
			}
		}

		// Keep the unavailable saved moment first, so the native select opens
		// beside the earliest available replacements instead of the last dates.
		if ( '' !== $current_date && ! $has_current ) {
			$label = '' !== $current_label ? $current_label : $current_date;
			$current_time_label = $this->meta->get_requested_delivery_time_label( $order );
			if ( '' !== $current_time_label ) {
				$label .= ', ' . $current_time_label;
			}
			echo '<option value="" selected disabled>' . esc_html( $label . ' (' . __( 'niet meer beschikbaar', 'soocool-for-woocommerce' ) . ')' ) . '</option>';
		}

		foreach ( $moments as $moment ) {
			echo '<option value="' . esc_attr( $moment['value'] ) . '"' . selected( $moment['selected'], true, false ) . '>' . esc_html( $moment['label'] ) . '</option>';
		}

		echo '</select>';
		echo '<button type="submit" class="button button-secondary soocool-order-button" name="action" value="soocool_update_delivery_date" formaction="' . esc_url( admin_url( 'admin-post.php' ) ) . '" formmethod="post" formnovalidate>' . esc_html__( 'Bezorgmoment bijwerken', 'soocool-for-woocommerce' ) . '</button>';
		echo '<p class="description soocool-order-action-help">' . esc_html__( 'Alleen geldige bezorgmomenten met een actief dagdeel kunnen worden opgeslagen. Opnieuw verzonden WooCommerce e-mails gebruiken het bijgewerkte moment.', 'soocool-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	private function redirect_with_notice( WC_Order $order, string $notice ): void {
		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = $order->get_edit_order_url();
		}

		wp_safe_redirect( add_query_arg( 'soocool_notice', sanitize_key( $notice ), $redirect ) );
		exit;
	}

	private function pickup_moment_label( string $delivery_date ): string {
		$pickup_date = $this->schedule->pickup_date_for_delivery( $delivery_date );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $pickup_date, $matches ) ) {
			return '';
		}

		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];
		if ( ! checkdate( $month, $day, $year ) ) {
			return '';
		}

		return sprintf(
			'%02d-%02d-%04d, %s - %su',
			$day,
			$month,
			$year,
			OptionDefaults::PICKUP_TIME_FROM,
			OptionDefaults::PICKUP_TIME_TO
		);
	}

	private function render_meta_row( string $label, string $value ): void {
		echo '<div class="soocool-order-meta-row"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
	}
}

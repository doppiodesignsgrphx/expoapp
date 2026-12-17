<?php
/**
 * OEMS Expo: point of sale and ticket transfers for the Expo app.
 *
 * Adds a small set of routes under /wp-json/oems-expo/v1 that the event plugin's
 * own API does not have:
 *
 *   POST /pos/orders             Staff create a ticket order at the desk.
 *   POST /pos/orders/{id}/paid   Staff record cash or a check as received.
 *   POST /pos/orders/{id}/text   Staff text the customer their link again.
 *   GET  /register/{id}?key=     The customer's phone reads what their order needs.
 *   POST /register/{id}?key=     The customer sends the attendee details.
 *   GET  /transfers/fields       The form fields a transfer asks the new holder for.
 *   POST /transfers              Staff move a ticket to another person, and email both people and the admins.
 *   GET  /orders?event_id=       Staff list an event's ticket orders.
 *   GET  /orders/{id}            Staff read one order: tickets, attendees, notes.
 *   POST /orders/{id}/note       Staff add a note to an order.
 *   POST /orders/{id}/cancel     Staff cancel an order that has not been paid.
 *
 * Nothing here handles card numbers. A card is always paid on WooCommerce's own
 * payment page for the order.
 *
 * Staff routes need the same sign-in token the app already uses. The customer
 * routes need the order's own key, which only the person holding the link has.
 *
 * Transfer emails use the same look as the registration confirmation: the OEMS
 * logo, a centered heading, a details table and the navy Questions box. The logo
 * path changes with the oems_expo_email_logo filter.
 *
 * Needs: WooCommerce, WP Event Manager, the Registrations and Sell Tickets
 * add-ons, and the REST API add-on. Texts use the SMS Notifications add-on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OEMS_POS_NAMESPACE', 'oems-expo/v1' );

/**
 * Where the app lives. Links texted to customers point here.
 * Change with the oems_expo_app_url filter when the app moves to its final address.
 */
function oems_pos_app_url() {
	return untrailingslashit( apply_filters( 'oems_expo_app_url', 'https://savvy-coral-mongoose-81.hostingersite.com' ) );
}

add_action( 'rest_api_init', 'oems_pos_register_routes' );

function oems_pos_register_routes() {
	$id = '(?P<id>\d+)';

	register_rest_route( OEMS_POS_NAMESPACE, '/pos/orders', array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_create_order',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/pos/orders/$id/paid", array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_mark_paid',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/pos/orders/$id/text", array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_text_again',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/register/$id", array(
		array(
			'methods'             => 'GET',
			'callback'            => 'oems_pos_register_read',
			'permission_callback' => 'oems_pos_holds_order_key',
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'oems_pos_register_save',
			'permission_callback' => 'oems_pos_holds_order_key',
		),
	) );
	register_rest_route( OEMS_POS_NAMESPACE, '/orders', array(
		'methods'             => 'GET',
		'callback'            => 'oems_pos_orders_list',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/orders/$id", array(
		'methods'             => 'GET',
		'callback'            => 'oems_pos_orders_read',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/orders/$id/note", array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_orders_note',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, "/orders/$id/cancel", array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_orders_cancel',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, '/transfers/fields', array(
		'methods'             => 'GET',
		'callback'            => 'oems_pos_transfer_fields',
		'permission_callback' => 'oems_pos_staff_only',
	) );
	register_rest_route( OEMS_POS_NAMESPACE, '/transfers', array(
		'methods'             => 'POST',
		'callback'            => 'oems_pos_transfer',
		'permission_callback' => 'oems_pos_staff_only',
	) );
}

/* ---------------------------------------------------------------------------
 * Who may call what
 * ------------------------------------------------------------------------- */

/**
 * Staff routes: the request must carry the app's sign-in token, and the account
 * behind it must be able to edit posts. Attendee accounts cannot.
 * Change the required ability with the oems_expo_pos_capability filter.
 */
function oems_pos_staff_only( WP_REST_Request $request ) {
	if ( ! class_exists( 'WPEM_REST_CRUD_Controller' ) ) {
		return new WP_Error( 'oems_pos_missing_api', 'The event API add-on is not active.', array( 'status' => 503 ) );
	}

	$header = $request->get_header( 'authorization' );
	$token  = trim( preg_replace( '/^Bearer\s+/i', '', (string) $header ) );
	$claims = $token ? WPEM_REST_CRUD_Controller::wpem_validate_jwt_token( $token ) : false;
	if ( ! is_array( $claims ) ) {
		return new WP_Error( 'oems_pos_signin', 'Sign in again.', array( 'status' => 401 ) );
	}

	$user = false;
	foreach ( array( 'id', 'user_id' ) as $key ) {
		if ( ! $user && ! empty( $claims[ $key ] ) ) {
			$user = get_user_by( 'id', (int) $claims[ $key ] );
		}
	}
	foreach ( array( 'username', 'user_login', 'login' ) as $key ) {
		if ( ! $user && ! empty( $claims[ $key ] ) ) {
			$user = get_user_by( 'login', (string) $claims[ $key ] );
		}
	}
	if ( ! $user && ! empty( $claims['email'] ) ) {
		$user = get_user_by( 'email', (string) $claims['email'] );
	}
	if ( ! $user ) {
		return new WP_Error( 'oems_pos_signin', 'Sign in again.', array( 'status' => 401 ) );
	}

	if ( ! user_can( $user, apply_filters( 'oems_expo_pos_capability', 'edit_posts' ) ) ) {
		return new WP_Error( 'oems_pos_forbidden', 'This account cannot sell or transfer tickets.', array( 'status' => 403 ) );
	}

	wp_set_current_user( $user->ID );
	return true;
}

/**
 * Customer routes: the link must carry the order's own key.
 */
function oems_pos_holds_order_key( WP_REST_Request $request ) {
	$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $request['id'] ) : false;
	$key   = (string) $request->get_param( 'key' );
	if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
		return new WP_Error( 'oems_pos_link', 'This link is not valid.', array( 'status' => 403 ) );
	}
	return true;
}

/* ---------------------------------------------------------------------------
 * Small helpers
 * ------------------------------------------------------------------------- */

function oems_pos_text( $value ) {
	return sanitize_text_field( wp_unslash( (string) $value ) );
}

/** A phone number as digits with a leading plus. US numbers typed without a country code get +1. */
function oems_pos_phone( $value ) {
	$digits = preg_replace( '/\D+/', '', (string) $value );
	if ( '' === $digits ) {
		return '';
	}
	if ( 10 === strlen( $digits ) ) {
		$digits = '1' . $digits;
	}
	return '+' . $digits;
}

/** One person's details, cleaned. */
function oems_pos_person( $raw ) {
	$raw = is_array( $raw ) ? $raw : array();
	return array(
		'first_name' => oems_pos_text( $raw['first_name'] ?? '' ),
		'last_name'  => oems_pos_text( $raw['last_name'] ?? '' ),
		'email'      => sanitize_email( (string) ( $raw['email'] ?? '' ) ),
		'phone'      => oems_pos_phone( $raw['phone'] ?? '' ),
	);
}

/** The ticket lines on an order, one entry per single ticket. */
function oems_pos_ticket_units( WC_Order $order ) {
	$units = array();
	foreach ( $order->get_items() as $item ) {
		$ticket_id = (int) $item->get_product_id();
		$event_id  = (int) get_post_meta( $ticket_id, '_event_id', true );
		if ( ! $event_id ) {
			continue;
		}
		$each = $item->get_quantity() ? (float) $item->get_total() / $item->get_quantity() : 0;
		for ( $i = 0; $i < $item->get_quantity(); $i++ ) {
			$units[] = array(
				'ticket_id'   => $ticket_id,
				'ticket_name' => $item->get_name(),
				'ticket_type' => (string) get_post_meta( $ticket_id, '_ticket_type', true ),
				'event_id'    => $event_id,
				'price'       => wc_format_decimal( $each, 2 ),
			);
		}
	}
	return $units;
}

/** Registrations already made for an order. */
function oems_pos_order_registrations( $order_id ) {
	return get_posts( array(
		'post_type'        => 'event_registration',
		'post_status'      => 'any',
		'posts_per_page'   => -1,
		'fields'           => 'ids',
		'orderby'          => 'ID',
		'order'            => 'ASC',
		'meta_key'         => '_order_id',
		'meta_value'       => (string) $order_id,
		'suppress_filters' => true,
	) );
}

/**
 * Create the registrations for an order, one per ticket, in the order given.
 * Stops at the number of tickets that still have no registration.
 * Returns the new registration IDs, or a WP_Error.
 */
function oems_pos_create_registrations( WC_Order $order, array $attendees ) {
	if ( ! function_exists( 'create_event_registration' ) ) {
		return new WP_Error( 'oems_pos_missing_registrations', 'The Registrations add-on is not active.', array( 'status' => 503 ) );
	}

	$units = oems_pos_ticket_units( $order );
	$done  = count( oems_pos_order_registrations( $order->get_id() ) );
	$open  = array_slice( $units, $done );
	if ( count( $attendees ) > count( $open ) ) {
		return new WP_Error( 'oems_pos_too_many', 'There are more attendees than tickets left on this order.', array( 'status' => 400 ) );
	}

	$made = array();
	foreach ( array_values( $attendees ) as $i => $raw ) {
		$who = oems_pos_person( $raw );
		if ( '' === $who['first_name'] || '' === $who['last_name'] || ! is_email( $who['email'] ) ) {
			return new WP_Error( 'oems_pos_attendee', sprintf( 'Attendee %d needs a first name, a last name and a valid email.', $i + 1 ), array( 'status' => 400 ) );
		}
		$unit = $open[ $i ];

		$fields = array(
			'attendee_name'      => $who['first_name'],
			'attendee_last_name' => $who['last_name'],
			'attendee_email'     => $who['email'],
			'attendee_phone'     => $who['phone'],
		);
		$meta = array(
			'_ticket_type'        => array( $unit['ticket_type'] ),
			'_ticket_id'          => array( $unit['ticket_id'] ),
			'_order_id'           => $order->get_id(),
			'_total_ticket_price' => $unit['price'],
			'_total_ticket'       => 1,
			'_registration_type'  => 0,
		);

		try {
			$registration_id = create_event_registration( $unit['event_id'], $fields, $meta, true, 'oems-expo-app' );
		} catch ( Exception $e ) {
			return new WP_Error( 'oems_pos_registration', $e->getMessage(), array( 'status' => 400 ) );
		}
		if ( ! $registration_id ) {
			return new WP_Error( 'oems_pos_registration', 'The registration could not be created.', array( 'status' => 500 ) );
		}
		$made[] = (int) $registration_id;
	}
	return $made;
}

/** The link a customer opens on their phone to enter attendee details. */
function oems_pos_form_url( WC_Order $order ) {
	return oems_pos_app_url() . '/#/register/' . $order->get_id() . '/' . rawurlencode( $order->get_order_key() );
}

/** Send one text. Returns true when the SMS add-on accepted it. */
function oems_pos_send_text( $to, $message ) {
	if ( '' === $to || ! function_exists( 'wpem_sms_notifications_send_sms' ) ) {
		return false;
	}
	return (bool) wpem_sms_notifications_send_sms( get_current_user_id(), $to, $message, array( 'type' => 'oems_expo_pos' ) );
}

/** What is still unpaid and what the customer should be sent. */
function oems_pos_customer_text( WC_Order $order, $needs_details, $needs_payment ) {
	if ( $needs_details ) {
		return sprintf( 'NC EMS Expo: finish your registration here. %s', oems_pos_form_url( $order ) );
	}
	if ( $needs_payment ) {
		return sprintf( 'NC EMS Expo: pay for your order here. %s', $order->get_checkout_payment_url() );
	}
	return '';
}

/**
 * Whether the money for an order has been received.
 * WooCommerce stamps a paid date on any order that reaches Processing, which
 * includes pay at registration and check orders that still owe. So those two
 * count as paid only once the order is Completed.
 */
function oems_pos_is_paid( WC_Order $order ) {
	$status = $order->get_status();
	if ( 'completed' === $status ) {
		return true;
	}
	if ( 'processing' === $status ) {
		return ! in_array( $order->get_payment_method(), array( 'cod', 'cheque' ), true );
	}
	return false;
}

/** The order as the app needs to see it. */
function oems_pos_order_summary( WC_Order $order ) {
	$units = oems_pos_ticket_units( $order );
	$made  = oems_pos_order_registrations( $order->get_id() );
	return array(
		'order_id'          => $order->get_id(),
		'status'            => $order->get_status(),
		'total'             => wc_format_decimal( $order->get_total(), 2 ),
		'paid'              => oems_pos_is_paid( $order ),
		'payment_method'    => $order->get_payment_method(),
		'tickets'           => count( $units ),
		'registration_ids'  => array_map( 'intval', $made ),
		'details_missing'   => max( 0, count( $units ) - count( $made ) ),
		'pay_url'           => $order->needs_payment() ? $order->get_checkout_payment_url() : '',
		'form_url'          => oems_pos_form_url( $order ),
	);
}

/* ---------------------------------------------------------------------------
 * Staff: create an order
 * ------------------------------------------------------------------------- */

/**
 * Body:
 *   event_id   the event the tickets belong to
 *   items      [ { ticket_id, quantity } ]
 *   buyer      { first_name, last_name, phone, email }
 *   attendees  [ { first_name, last_name, email, phone } ]  one per ticket, or empty
 *              when the customer will fill them in on their phone
 *   payment    card | pay_later | cash | check
 *   send_text  true to text the customer their link
 */
function oems_pos_create_order( WP_REST_Request $request ) {
	if ( ! function_exists( 'wc_create_order' ) ) {
		return new WP_Error( 'oems_pos_missing_woo', 'WooCommerce is not active.', array( 'status' => 503 ) );
	}

	$body     = (array) $request->get_json_params();
	$event_id = (int) ( $body['event_id'] ?? 0 );
	$items    = is_array( $body['items'] ?? null ) ? $body['items'] : array();
	$buyer    = oems_pos_person( $body['buyer'] ?? array() );
	$people   = is_array( $body['attendees'] ?? null ) ? $body['attendees'] : array();
	$payment  = (string) ( $body['payment'] ?? 'card' );
	$text     = ! empty( $body['send_text'] );

	if ( ! in_array( $payment, array( 'card', 'pay_later', 'cash', 'check' ), true ) ) {
		return new WP_Error( 'oems_pos_payment', 'Choose how this order will be paid.', array( 'status' => 400 ) );
	}
	if ( 'event_listing' !== get_post_type( $event_id ) ) {
		return new WP_Error( 'oems_pos_event', 'That event was not found.', array( 'status' => 400 ) );
	}
	if ( '' === $buyer['first_name'] || '' === $buyer['last_name'] || '' === $buyer['phone'] ) {
		return new WP_Error( 'oems_pos_buyer', 'The buyer needs a first name, a last name and a phone number.', array( 'status' => 400 ) );
	}

	// Check every line before anything is created.
	$lines = array();
	$count = 0;
	foreach ( $items as $item ) {
		$ticket_id = (int) ( $item['ticket_id'] ?? 0 );
		$quantity  = (int) ( $item['quantity'] ?? 0 );
		if ( $quantity < 1 ) {
			continue;
		}
		$product = wc_get_product( $ticket_id );
		if ( ! $product || (int) get_post_meta( $ticket_id, '_event_id', true ) !== $event_id ) {
			return new WP_Error( 'oems_pos_ticket', 'One of the tickets does not belong to this event.', array( 'status' => 400 ) );
		}
		if ( ! $product->has_enough_stock( $quantity ) ) {
			return new WP_Error( 'oems_pos_stock', sprintf( 'Not enough "%s" tickets are left.', $product->get_name() ), array( 'status' => 409 ) );
		}
		$lines[] = array( $product, $quantity );
		$count  += $quantity;
	}
	if ( 0 === $count ) {
		return new WP_Error( 'oems_pos_empty', 'Add at least one ticket.', array( 'status' => 400 ) );
	}
	if ( $people && count( $people ) !== $count ) {
		return new WP_Error( 'oems_pos_people', 'Enter details for every ticket, or send the form to the customer instead.', array( 'status' => 400 ) );
	}

	$order = wc_create_order( array( 'status' => 'pending', 'created_via' => 'oems-expo-app' ) );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	foreach ( $lines as $line ) {
		$order->add_product( $line[0], $line[1] );
	}
	$order->set_billing_first_name( $buyer['first_name'] );
	$order->set_billing_last_name( $buyer['last_name'] );
	$order->set_billing_phone( $buyer['phone'] );
	if ( is_email( $buyer['email'] ) ) {
		$order->set_billing_email( $buyer['email'] );
	}
	$order->update_meta_data( '_event_id', serialize( array( $event_id ) ) );
	$order->update_meta_data( '_oems_pos_staff', get_current_user_id() );
	$order->calculate_totals();
	$order->save();
	$order->add_order_note( 'Created at the registration desk in the Expo app.' );

	// Attendee details given at the desk become registrations now.
	if ( $people ) {
		$made = oems_pos_create_registrations( $order, $people );
		if ( is_wp_error( $made ) ) {
			$order->update_status( 'cancelled', 'Cancelled: the attendee details could not be saved.' );
			return $made;
		}
	}

	// Payment. Changing the order status is what tells the event plugin to update the registrations.
	if ( 'pay_later' === $payment ) {
		$order->set_payment_method( 'cod' );
		$order->set_payment_method_title( 'Pay at registration' );
		$order->save();
		$order->update_status( 'processing', 'Outstanding balance: to be paid at registration.' );
	} elseif ( 'cash' === $payment || 'check' === $payment ) {
		oems_pos_record_payment( $order, $payment );
	}
	// A card order stays pending until the customer pays on the payment page.

	$order   = wc_get_order( $order->get_id() );
	$summary = oems_pos_order_summary( $order );

	$summary['text_sent'] = false;
	if ( $text ) {
		$message = oems_pos_customer_text( $order, $summary['details_missing'] > 0, 'card' === $payment );
		if ( '' !== $message ) {
			$summary['text_sent'] = oems_pos_send_text( $buyer['phone'], $message );
		}
	}

	return rest_ensure_response( $summary );
}

/** Record cash or a check as received, which completes the order. */
function oems_pos_record_payment( WC_Order $order, $method ) {
	$order->set_payment_method( 'check' === $method ? 'cheque' : 'cod' );
	$order->set_payment_method_title( 'check' === $method ? 'Check at registration' : 'Cash at registration' );
	$order->save();
	$order->payment_complete();
	$order->update_status( 'completed', sprintf( '%s received at the registration desk.', 'check' === $method ? 'Check' : 'Cash' ) );
}

/* ---------------------------------------------------------------------------
 * Staff: mark paid, text again
 * ------------------------------------------------------------------------- */

function oems_pos_mark_paid( WP_REST_Request $request ) {
	$order  = wc_get_order( (int) $request['id'] );
	$body   = (array) $request->get_json_params();
	$method = (string) ( $body['method'] ?? 'cash' );
	if ( ! $order ) {
		return new WP_Error( 'oems_pos_order', 'That order was not found.', array( 'status' => 404 ) );
	}
	if ( ! in_array( $method, array( 'cash', 'check' ), true ) ) {
		return new WP_Error( 'oems_pos_payment', 'Choose cash or check.', array( 'status' => 400 ) );
	}
	if ( oems_pos_is_paid( $order ) || in_array( $order->get_status(), array( 'refunded', 'cancelled' ), true ) ) {
		return new WP_Error( 'oems_pos_settled', 'This order is already settled.', array( 'status' => 409 ) );
	}
	oems_pos_record_payment( $order, $method );
	return rest_ensure_response( oems_pos_order_summary( wc_get_order( $order->get_id() ) ) );
}

function oems_pos_text_again( WP_REST_Request $request ) {
	$order = wc_get_order( (int) $request['id'] );
	if ( ! $order ) {
		return new WP_Error( 'oems_pos_order', 'That order was not found.', array( 'status' => 404 ) );
	}
	$summary = oems_pos_order_summary( $order );
	$message = oems_pos_customer_text( $order, $summary['details_missing'] > 0, $order->needs_payment() );
	if ( '' === $message ) {
		return new WP_Error( 'oems_pos_nothing', 'This order has nothing left for the customer to do.', array( 'status' => 409 ) );
	}
	$summary['text_sent'] = oems_pos_send_text( $order->get_billing_phone(), $message );
	return rest_ensure_response( $summary );
}

/* ---------------------------------------------------------------------------
 * Customer: fill in attendee details from the texted link
 * ------------------------------------------------------------------------- */

function oems_pos_register_read( WP_REST_Request $request ) {
	$order   = wc_get_order( (int) $request['id'] );
	$summary = oems_pos_order_summary( $order );
	$units   = oems_pos_ticket_units( $order );
	$open    = array_slice( $units, count( $summary['registration_ids'] ) );

	$event_id = $units ? $units[0]['event_id'] : 0;
	return rest_ensure_response( array(
		'event_name'      => $event_id ? get_the_title( $event_id ) : '',
		'buyer'           => array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'phone'      => $order->get_billing_phone(),
			'email'      => $order->get_billing_email(),
		),
		'tickets'         => array_map( function ( $unit ) {
			return array( 'ticket_name' => $unit['ticket_name'] );
		}, $open ),
		'details_missing' => $summary['details_missing'],
		'total'           => $summary['total'],
		'paid'            => $summary['paid'],
		'status'          => $summary['status'],
		'pay_url'         => $summary['pay_url'],
	) );
}

function oems_pos_register_save( WP_REST_Request $request ) {
	$order = wc_get_order( (int) $request['id'] );
	if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
		return new WP_Error( 'oems_pos_closed', 'This order is closed. Ask the registration desk for help.', array( 'status' => 409 ) );
	}

	$body   = (array) $request->get_json_params();
	$people = is_array( $body['attendees'] ?? null ) ? $body['attendees'] : array();
	if ( ! $people ) {
		return new WP_Error( 'oems_pos_people', 'Enter the attendee details.', array( 'status' => 400 ) );
	}

	$made = oems_pos_create_registrations( $order, $people );
	if ( is_wp_error( $made ) ) {
		return $made;
	}
	$order->add_order_note( sprintf( '%d attendee(s) entered from the texted link.', count( $made ) ) );

	// Registrations made after the order was paid or set aside need the matching status.
	// Saving the same order status again does not fire the event plugin's update, so set it here.
	$status_for = array( 'completed' => 'confirmed', 'processing' => 'new', 'on-hold' => 'waiting', 'pending' => 'waiting' );
	$status     = $status_for[ $order->get_status() ] ?? '';
	if ( '' !== $status ) {
		foreach ( $made as $registration_id ) {
			wp_update_post( array( 'ID' => $registration_id, 'post_status' => $status ) );
		}
	}

	return oems_pos_register_read( $request );
}

/* ---------------------------------------------------------------------------
 * Staff: transfer a ticket to another person
 * ------------------------------------------------------------------------- */

/**
 * Body:
 *   registration_id  the registration (ticket) to move
 *   to               { first_name, last_name, email, phone, fields }  the new holder.
 *                    fields is { key: value } for the other registration form
 *                    fields (agency, mailing address and so on), as listed by
 *                    GET /transfers/fields.
 *   send_text        true to text the new holder
 *
 * The registration keeps its ticket and its order. The person on it changes,
 * any check-in is cleared, and the badge code is replaced so the old badge
 * stops working. Every other form field is replaced with the new holder's
 * answer, or cleared when none was given, so none of the previous holder's
 * details stay on the registration.
 */

/** The registration form fields a transfer collects, beyond name, email and phone. */
function oems_pos_extra_fields() {
	if ( ! function_exists( 'wpem_get_registration_form_fields' ) ) {
		return array();
	}
	$skip = array( 'attendee_name', 'attendee_last_name', 'attendee_email', 'attendee_phone', 'create_matchmaking' );
	$out  = array();
	foreach ( (array) wpem_get_registration_form_fields() as $key => $field ) {
		$key   = (string) $key;
		$type  = (string) ( $field['type'] ?? 'text' );
		$rules = (array) ( $field['rules'] ?? array() );
		if ( in_array( $key, $skip, true ) || 'file' === $type || in_array( 'from_name', $rules, true ) || in_array( 'from_email', $rules, true ) ) {
			continue;
		}
		if ( isset( $field['add_to_form'] ) && ! $field['add_to_form'] ) {
			continue;
		}
		$options = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $value => $label ) {
			if ( is_scalar( $label ) ) {
				$options[] = array( 'value' => (string) $value, 'label' => (string) $label );
			}
		}
		$out[ $key ] = array(
			'key'      => $key,
			'label'    => wp_strip_all_tags( (string) ( $field['label'] ?? $key ) ),
			'type'     => $type,
			'required' => ! empty( $field['required'] ),
			'options'  => $options,
		);
	}
	return $out;
}

/** GET /transfers/fields  What the app should ask the new holder for. */
function oems_pos_transfer_fields() {
	return rest_ensure_response( array( 'fields' => array_values( oems_pos_extra_fields() ) ) );
}

/** One submitted field value, cleaned for its type. */
function oems_pos_field_value( $value, $type ) {
	if ( is_array( $value ) ) {
		return array_values( array_filter( array_map( 'oems_pos_text', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
	}
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	if ( 'checkbox' === $type ) {
		return in_array( $value, array( true, 1, '1', 'yes', 'Yes' ), true ) ? '1' : '';
	}
	if ( 'textarea' === $type ) {
		return sanitize_textarea_field( wp_unslash( (string) $value ) );
	}
	return oems_pos_text( $value );
}
function oems_pos_transfer( WP_REST_Request $request ) {
	$body = (array) $request->get_json_params();
	$id   = (int) ( $body['registration_id'] ?? 0 );
	$to   = oems_pos_person( $body['to'] ?? array() );

	if ( 'event_registration' !== get_post_type( $id ) ) {
		return new WP_Error( 'oems_pos_registration', 'That registration was not found.', array( 'status' => 404 ) );
	}
	if ( '' === $to['first_name'] || '' === $to['last_name'] || ! is_email( $to['email'] ) ) {
		return new WP_Error( 'oems_pos_attendee', 'The new ticket holder needs a first name, a last name and a valid email.', array( 'status' => 400 ) );
	}

	$from = trim( get_post_meta( $id, '_attendee_name', true ) . ' ' . get_post_meta( $id, '_attendee_last_name', true ) );
	$from_email = (string) get_post_meta( $id, '_attendee_email', true );
	$from_meta  = oems_pos_registration_email_meta( $id ); // The previous holder's details, before they are replaced.

	update_post_meta( $id, '_attendee_name', $to['first_name'] );
	update_post_meta( $id, '_attendee_last_name', $to['last_name'] );
	update_post_meta( $id, '_attendee_email', $to['email'] );
	update_post_meta( $id, '_attendee_phone', $to['phone'] );

	// The other form fields: the new holder's answer, or nothing. Never the previous holder's.
	$given = is_array( $body['to']['fields'] ?? null ) ? $body['to']['fields'] : array();
	foreach ( oems_pos_extra_fields() as $key => $field ) {
		$value = oems_pos_field_value( $given[ $key ] ?? '', $field['type'] );
		if ( '' === $value || array() === $value ) {
			delete_post_meta( $id, '_' . $key );
		} else {
			update_post_meta( $id, '_' . $key, $value );
		}
	}
	wp_update_post( array( 'ID' => $id, 'post_title' => trim( $to['first_name'] . ' ' . $to['last_name'] ) ) );

	// The new holder has not checked in.
	delete_post_meta( $id, '_check_in' );
	delete_post_meta( $id, '_checkin_time' );

	// Replace the badge code, when the badge code snippet is installed.
	$code = '';
	if ( function_exists( 'oems_badge_code_assign' ) && defined( 'OEMS_BADGE_PRIVATE_KEY' ) ) {
		delete_post_meta( $id, OEMS_BADGE_PRIVATE_KEY );
		$code = oems_badge_code_assign( $id );
	}

	// Keep a record on the registration itself, in the event plugin's own notes.
	$staff = wp_get_current_user();
	wp_insert_comment( array(
		'comment_post_ID'  => $id,
		'comment_author'   => $staff->display_name,
		'comment_content'  => sprintf( 'Ticket transferred from %s (%s) to %s %s (%s) in the Expo app.', $from, $from_email, $to['first_name'], $to['last_name'], $to['email'] ),
		'comment_type'     => 'event_registration',
		'comment_approved' => 1,
		'user_id'          => $staff->ID,
	) );

	// Emails: previous holder, new holder, admin. Only ever sent from here.
	$emails = oems_pos_transfer_emails( $id, $from, $from_email, $from_meta, $to, $staff );

	$texted = false;
	if ( ! empty( $body['send_text'] ) && '' !== $to['phone'] ) {
		$event  = get_the_title( wp_get_post_parent_id( $id ) );
		$texted = oems_pos_send_text( $to['phone'], sprintf( 'NC EMS Expo: a ticket for %s has been transferred to you. Bring a photo ID to registration to pick up your badge.', $event ) );
	}

	return rest_ensure_response( array(
		'registration_id' => $id,
		'event_id'        => (int) wp_get_post_parent_id( $id ),
		'from'            => $from,
		'to'              => trim( $to['first_name'] . ' ' . $to['last_name'] ),
		'badge_code'      => $code,
		'text_sent'       => $texted,
		'emails'          => $emails,
	) );
}

/* ---------------------------------------------------------------------------
 * Transfer emails
 *
 * Sent only by oems_pos_transfer() above, so nothing else on the site can
 * trigger them. Three emails per transfer:
 *   1. Previous holder: WP Event Manager's cancelled-registration email.
 *   2. New holder: WP Event Manager's registration email.
 *   3. Admin: confirmation of who moved the ticket, from whom, to whom.
 * 1 and 2 go through WP Event Manager's own email handler, with the subject
 * and content set in its settings (or on the event, when the event has custom
 * content switched on), and its shortcodes such as [from_name].
 * The registration's status is never changed to send them.
 * If the Registrations add-on's email functions are missing (add-on off, or
 * renamed in an update), 1 and 2 fall back to a plain branded email so the
 * transfer still notifies both people.
 * Admin recipients: change with the oems_expo_transfer_admin_emails filter.
 * The badge code is never put in an email.
 * ------------------------------------------------------------------------- */

function oems_pos_transfer_admin_emails() {
	return (array) apply_filters( 'oems_expo_transfer_admin_emails', array( 'ncexpo@dhhs.nc.gov', 'janee.johnson@dhhs.nc.gov' ) );
}

/**
 * The logo at the top of the branded emails. Email programs need a full address,
 * so a path from the media library is turned into one.
 * Change with the oems_expo_email_logo filter.
 */
function oems_pos_email_logo() {
	$logo = (string) apply_filters( 'oems_expo_email_logo', '/wp-content/uploads/2026/05/FC-OEMS-logo.png' );
	return preg_match( '#^https?://#i', $logo ) ? $logo : home_url( $logo );
}

/**
 * One branded HTML email, in the same look as the registration confirmation.
 * $rows is label => value; empty values are left out. $section titles the rows.
 * Returns true when WordPress accepted it.
 */
function oems_pos_mail( $to, $subject, $heading, $intro, array $rows, $outro = '', $section = 'Details' ) {
	$navy  = '#1c4177';
	$h2    = 'margin:0 0 14px;padding-bottom:8px;border-bottom:2px solid ' . $navy . ';font-size:14px;font-weight:bold;letter-spacing:.06em;text-transform:uppercase;color:' . $navy . ';';
	$table = '';
	$first = true;
	foreach ( $rows as $label => $value ) {
		if ( '' === (string) $value ) {
			continue;
		}
		$line   = $first ? '' : 'border-top:1px solid #e6eaf0;';
		$first  = false;
		$table .= '<tr><td width="38%" valign="top" style="padding:7px 12px 7px 0;color:#6b7686;' . $line . '">' . esc_html( $label ) . '</td>'
			. '<td valign="top" style="padding:7px 0;font-weight:600;' . $line . '">' . esc_html( $value ) . '</td></tr>';
	}

	$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f5f8;margin:0;padding:0;"><tr><td align="center" style="padding:24px 12px;">'
		. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-collapse:collapse;font-family:Inter,Arial,Helvetica,sans-serif;color:#1f2933;">'

		// Logo
		. '<tr><td align="center" style="padding:28px 32px 20px;">'
		. '<img src="' . esc_url( oems_pos_email_logo() ) . '" alt="NC Office of Emergency Medical Services" width="240" style="display:block;width:240px;max-width:100%;height:auto;border:0;" />'
		. '</td></tr>'

		// Heading and intro
		. '<tr><td style="padding:32px 32px 28px;">'
		. '<p style="margin:0 0 8px;text-align:center;color:' . $navy . ';font-weight:600;">2027 NC EMS Expo</p>'
		. '<h1 style="margin:0 0 12px;text-align:center;font-size:26px;line-height:1.25;font-weight:bold;color:' . $navy . ';">' . esc_html( $heading ) . '</h1>'
		. '<p style="margin:0;text-align:center;font-size:15px;line-height:1.6;color:' . $navy . ';">' . esc_html( $intro ) . '</p>'
		. '</td></tr>'

		// Details
		. ( '' !== $table
			? '<tr><td style="padding:28px 32px 8px;"><h2 style="' . $h2 . '">' . esc_html( $section ) . '</h2>'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:15px;line-height:1.5;">' . $table . '</table></td></tr>'
			: '' )

		// Closing line
		. ( '' !== $outro
			? '<tr><td style="padding:20px 32px 0;font-size:15px;line-height:1.6;">' . esc_html( $outro ) . '</td></tr>'
			: '' )

		// Questions box and footer
		. '<tr><td style="padding:28px 32px;">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $navy . ';"><tr>'
		. '<td style="padding:18px 20px;font-size:14px;line-height:1.6;color:#ffffff;"><strong style="color:#ffffff;">Questions?</strong> Contact our EXPO team at '
		. '<a href="mailto:ncexpo@dhhs.nc.gov" style="color:#ffffff;font-weight:600;text-decoration:underline;">ncexpo@dhhs.nc.gov</a>.</td>'
		. '</tr></table>'
		. '<p style="margin:16px 0 0;font-size:12px;line-height:1.6;color:#8a94a3;text-align:center;">NC Department of Health and Human Services, Office of Emergency Medical Services<br />2707 Mail Service Center, Raleigh, NC 27699</p>'
		. '</td></tr>'

		. '</table></td></tr></table>';

	return (bool) wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/** A registration's form field values, keyed the way the plugin's email shortcodes expect. */
function oems_pos_registration_email_meta( $id ) {
	if ( ! function_exists( 'wpem_get_registration_form_fields' ) ) {
		return array();
	}
	$meta = array();
	foreach ( array_keys( (array) wpem_get_registration_form_fields() ) as $key ) {
		$value = get_post_meta( $id, '_' . ltrim( $key, '_' ), true );
		if ( '' !== $value && array() !== $value ) {
			$meta[ $key ] = $value;
		}
	}
	return $meta;
}

/**
 * Send one of WP Event Manager's attendee emails for a registration.
 * $kind is 'cancelled' or 'registered'.
 * Returns true or false for sent or not, or null when the plugin's email
 * functions are not available and the caller should fall back.
 */
function oems_pos_wpem_mail( $kind, $id, $event_id, $email, $name, array $meta ) {
	$cancelled = 'cancelled' === $kind;
	$subject   = $cancelled ? 'wpem_get_attendee_registration_cancelled_email_subject' : 'wpem_get_attendee_registration_email_subject';
	$content   = $cancelled ? 'wpem_get_attendee_registration_cancelled_email_content' : 'wpem_get_attendee_registration_email_content';

	if ( ! function_exists( 'wpem_email' ) || ! function_exists( 'wpem_registration_email_add_shortcodes' )
		|| ! function_exists( $subject ) || ! function_exists( $content ) ) {
		return null;
	}

	$data = array(
		'registration_id' => $id,
		'event_id'        => $event_id,
		'user_id'         => get_current_user_id(),
		'attendee_name'   => $name,
		'attendee_email'  => $email,
		'meta'            => $meta,
	);

	$saved = $GLOBALS['shortcode_tags'];
	try {
		remove_all_shortcodes();
		wpem_registration_email_add_shortcodes( $data );

		// Same choice the plugin makes: the event's own content when it is switched on, else the site default.
		$flag   = $cancelled ? 'enable_custom_registration_cancelled_notification' : 'enable_custom_registration_notification';
		$key    = $cancelled ? 'registration_cancelled_email_content' : 'registration_signup_email_content';
		$custom = get_post_meta( $event_id, $flag, true ) ? (string) get_post_meta( $event_id, $key, true ) : '';
		$body   = do_shortcode( '' !== trim( $custom ) ? $custom : $content() );
		$title  = do_shortcode( $subject() );

		$options = array();
		if ( function_exists( 'wpem_get_organizer_registration_email_notification' ) ) {
			$organizer = (array) wpem_get_organizer_registration_email_notification( $event_id, get_post( $event_id ) );
			if ( ! empty( $organizer['organizer_email'] ) && is_email( $organizer['organizer_email'] ) ) {
				$options['reply_to'] = $organizer['organizer_email'];
			}
		}

		$sent = (bool) wpem_email()->send_registration_email( $email, $title, $body, $data, $options );
	} catch ( Throwable $e ) {
		$sent = null;
	} finally {
		$GLOBALS['shortcode_tags'] = $saved;
	}
	return $sent;
}

/** Send the three transfer emails. Returns which ones were accepted for sending. */
function oems_pos_transfer_emails( $id, $from, $from_email, array $from_meta, array $to, $staff ) {
	$event_id = (int) wp_get_post_parent_id( $id );
	$event     = wp_strip_all_tags( get_the_title( wp_get_post_parent_id( $id ) ) );
	$ticket_id = get_post_meta( $id, '_ticket_id', true );
	$ticket_id = is_array( $ticket_id ) ? (int) reset( $ticket_id ) : (int) $ticket_id;
	$ticket    = $ticket_id ? wp_strip_all_tags( get_the_title( $ticket_id ) ) : '';
	$order_id  = (string) get_post_meta( $id, '_order_id', true );
	$to_name   = trim( $to['first_name'] . ' ' . $to['last_name'] );
	$sent      = array( 'previous_holder' => false, 'new_holder' => false, 'admin' => false );

	// 1. Previous holder. Skipped when there is no address, or it is the same person.
	if ( is_email( $from_email ) && strtolower( $from_email ) !== strtolower( $to['email'] ) ) {
		$via = oems_pos_wpem_mail( 'cancelled', $id, $event_id, $from_email, $from, $from_meta );
		$sent['previous_holder'] = null !== $via ? $via : oems_pos_mail(
			$from_email,
			sprintf( 'Your registration for %s has been cancelled', $event ),
			'Your registration has been cancelled',
			sprintf( 'Hello %s, your ticket for %s has been transferred to another attendee, so your registration is cancelled. Your previous badge and ticket no longer work.', $from, $event ),
			array( 'Event' => $event, 'Ticket' => $ticket ),
			'If you did not expect this, contact the registration team.',
			'Cancelled Registration'
		);
	}

	// 2. New holder.
	$via = oems_pos_wpem_mail( 'registered', $id, $event_id, $to['email'], $to_name, oems_pos_registration_email_meta( $id ) );
	if ( $via ) {
		update_post_meta( $id, '_registration_email_sent', 1 );
	}
	$sent['new_holder'] = null !== $via ? $via : oems_pos_mail(
		$to['email'],
		sprintf( 'You are registered for %s', $event ),
		'You are registered',
		sprintf( 'Hello %s, a ticket for %s has been transferred to you and your registration is confirmed.', $to['first_name'], $event ),
		array( 'Name' => $to_name, 'Event' => $event, 'Ticket' => $ticket ),
		'Bring a photo ID to registration to pick up your badge.',
		'Attendee & Ticket Summary'
	);

	// 3. Admin confirmation.
	$admins = array_filter( oems_pos_transfer_admin_emails(), 'is_email' );
	if ( $admins ) {
		$sent['admin'] = oems_pos_mail(
			$admins,
			sprintf( 'Ticket transfer: %s to %s', $from, $to_name ),
			'Ticket transfer confirmation',
			'A ticket was transferred in the Expo app.',
			array(
				'From'         => trim( $from . ' (' . $from_email . ')' ),
				'To'           => $to_name . ' (' . $to['email'] . ')',
				'Event'        => $event,
				'Ticket'       => $ticket,
				'Order'        => $order_id ? '#' . $order_id : '',
				'Registration' => '#' . $id,
				'Staff member' => $staff->display_name . ' (' . $staff->user_login . ')',
				'When'         => wp_date( 'M j, Y g:i a' ),
			),
			'',
			'Transfer Details'
		);
	}

	return $sent;
}

/* ---------------------------------------------------------------------------
 * Staff: manage orders
 * ------------------------------------------------------------------------- */

/** The IDs of every order holding a ticket for an event, newest first. */
function oems_pos_event_order_ids( $event_id ) {
	global $wpdb;

	$tickets = get_posts( array(
		'post_type'        => 'product',
		'post_status'      => 'any',
		'posts_per_page'   => -1,
		'fields'           => 'ids',
		'meta_key'         => '_event_id',
		'meta_value'       => (string) $event_id,
		'suppress_filters' => true,
	) );
	if ( ! $tickets ) {
		return array();
	}

	// Order lines live in the same two tables whichever way WooCommerce stores orders.
	$in  = implode( ',', array_map( 'intval', $tickets ) );
	$ids = $wpdb->get_col(
		"SELECT DISTINCT i.order_id
		 FROM {$wpdb->prefix}woocommerce_order_items i
		 JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
		 WHERE i.order_item_type = 'line_item' AND m.meta_key = '_product_id' AND m.meta_value IN ($in)
		 ORDER BY i.order_id DESC"
	);
	return array_map( 'intval', $ids );
}

/** How many registrations each of these orders has. */
function oems_pos_registration_counts( array $order_ids ) {
	global $wpdb;
	if ( ! $order_ids ) {
		return array();
	}
	$in   = "'" . implode( "','", array_map( 'intval', $order_ids ) ) . "'";
	$rows = $wpdb->get_results(
		"SELECT m.meta_value AS order_id, COUNT(*) AS made
		 FROM {$wpdb->postmeta} m
		 JOIN {$wpdb->posts} p ON p.ID = m.post_id
		 WHERE m.meta_key = '_order_id' AND m.meta_value IN ($in)
		   AND p.post_type = 'event_registration' AND p.post_status NOT IN ( 'trash', 'auto-draft' )
		 GROUP BY m.meta_value"
	);
	$counts = array();
	foreach ( $rows as $row ) {
		$counts[ (int) $row->order_id ] = (int) $row->made;
	}
	return $counts;
}

/** One order as a row in the app's list. */
function oems_pos_order_row( WC_Order $order, $registrations ) {
	$tickets = 0;
	foreach ( $order->get_items() as $item ) {
		$tickets += (int) $item->get_quantity();
	}
	$created = $order->get_date_created();
	return array(
		'order_id'             => $order->get_id(),
		'number'               => $order->get_order_number(),
		'status'               => $order->get_status(),
		'total'                => wc_format_decimal( $order->get_total(), 2 ),
		'paid'                 => oems_pos_is_paid( $order ),
		'payment_method'       => $order->get_payment_method(),
		'payment_method_title' => $order->get_payment_method_title(),
		'created'              => $created ? $created->date( 'c' ) : '',
		'at_desk'              => 'oems-expo-app' === $order->get_created_via(),
		'tickets'              => $tickets,
		'registrations'        => (int) $registrations,
		'buyer'                => array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
		),
	);
}

/** GET /orders?event_id=&page=&per_page=  The app reads every page once and searches on its own side. */
function oems_pos_orders_list( WP_REST_Request $request ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return new WP_Error( 'oems_pos_missing_woo', 'WooCommerce is not active.', array( 'status' => 503 ) );
	}
	$event_id = (int) $request->get_param( 'event_id' );
	if ( 'event_listing' !== get_post_type( $event_id ) ) {
		return new WP_Error( 'oems_pos_event', 'That event was not found.', array( 'status' => 400 ) );
	}
	$per_page = min( 200, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 100 ) ) );
	$page     = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );

	$all    = oems_pos_event_order_ids( $event_id );
	$slice  = array_slice( $all, ( $page - 1 ) * $per_page, $per_page );
	$counts = oems_pos_registration_counts( $slice );

	$rows = array();
	foreach ( $slice as $order_id ) {
		$order = wc_get_order( $order_id );
		// Refunds are stored as their own records; only real orders are listed.
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
			$rows[] = oems_pos_order_row( $order, $counts[ $order_id ] ?? 0 );
		}
	}

	return rest_ensure_response( array(
		'orders'      => $rows,
		'total'       => count( $all ),
		'total_pages' => (int) ceil( count( $all ) / $per_page ),
	) );
}

/** The order with everything the order page shows. */
function oems_pos_order_detail( WC_Order $order ) {
	$made = oems_pos_order_registrations( $order->get_id() );
	$out  = oems_pos_order_row( $order, count( $made ) );

	$out['items'] = array();
	foreach ( $order->get_items() as $item ) {
		$out['items'][] = array(
			'name'     => $item->get_name(),
			'quantity' => (int) $item->get_quantity(),
			'total'    => wc_format_decimal( $item->get_total(), 2 ),
		);
	}

	$out['attendees'] = array();
	foreach ( $made as $registration_id ) {
		$out['attendees'][] = array(
			'id'         => (int) $registration_id,
			'event_id'   => (int) wp_get_post_parent_id( $registration_id ),
			'name'       => trim( get_post_meta( $registration_id, '_attendee_name', true ) . ' ' . get_post_meta( $registration_id, '_attendee_last_name', true ) ),
			'email'      => (string) get_post_meta( $registration_id, '_attendee_email', true ),
			'status'     => (string) get_post_status( $registration_id ),
			'checked_in' => (bool) (int) get_post_meta( $registration_id, '_check_in', true ),
		);
	}

	$out['notes'] = array();
	foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'orderby' => 'date_created', 'order' => 'DESC' ) ) as $note ) {
		$out['notes'][] = array(
			'content' => wp_strip_all_tags( $note->content ),
			'by'      => (string) $note->added_by,
			'date'    => $note->date_created ? $note->date_created->date( 'c' ) : '',
		);
	}

	$out['details_missing'] = max( 0, $out['tickets'] - count( $made ) );
	$out['pay_url']         = $order->needs_payment() ? $order->get_checkout_payment_url() : '';
	$out['form_url']        = oems_pos_form_url( $order );
	return $out;
}

/** Find a real order by the ID in the route, or return a WP_Error. */
function oems_pos_find_order( WP_REST_Request $request ) {
	$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $request['id'] ) : false;
	if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
		return new WP_Error( 'oems_pos_order', 'That order was not found.', array( 'status' => 404 ) );
	}
	return $order;
}

function oems_pos_orders_read( WP_REST_Request $request ) {
	$order = oems_pos_find_order( $request );
	return is_wp_error( $order ) ? $order : rest_ensure_response( oems_pos_order_detail( $order ) );
}

/** Body: { note }  Saved as a private staff note on the order, under the signed-in staff member's name. */
function oems_pos_orders_note( WP_REST_Request $request ) {
	$order = oems_pos_find_order( $request );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	$body = (array) $request->get_json_params();
	$note = sanitize_textarea_field( wp_unslash( (string) ( $body['note'] ?? '' ) ) );
	if ( '' === $note ) {
		return new WP_Error( 'oems_pos_note', 'Write the note first.', array( 'status' => 400 ) );
	}
	$order->add_order_note( $note, 0, true );
	return rest_ensure_response( oems_pos_order_detail( wc_get_order( $order->get_id() ) ) );
}

/**
 * Body: { reason }
 * Only an order that has not been paid can be cancelled here. A paid order needs
 * a refund, which this does not do. Cancelling the order is what tells the event
 * plugin to cancel its registrations.
 */
function oems_pos_orders_cancel( WP_REST_Request $request ) {
	$order = oems_pos_find_order( $request );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	if ( in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true ) ) {
		return new WP_Error( 'oems_pos_settled', 'This order is already closed.', array( 'status' => 409 ) );
	}
	if ( oems_pos_is_paid( $order ) ) {
		return new WP_Error( 'oems_pos_paid', 'This order has been paid. It needs a refund, which cannot be done here.', array( 'status' => 409 ) );
	}
	$body   = (array) $request->get_json_params();
	$reason = sanitize_textarea_field( wp_unslash( (string) ( $body['reason'] ?? '' ) ) );
	$order->update_status( 'cancelled', trim( 'Cancelled at the registration desk in the Expo app. ' . $reason ) );
	return rest_ensure_response( oems_pos_order_detail( wc_get_order( $order->get_id() ) ) );
}

/* ---------------------------------------------------------------------------
 * Registration emails: fill custom field shortcodes the plugin leaves empty
 *
 * The Registrations add-on looks up each form field for its emails by the
 * plain key (attendee_agency), but saves the value with a leading underscore
 * (_attendee_agency). So shortcodes such as [attendee_agency] print nothing.
 * This runs right after the add-on sets up its email shortcodes and, for any
 * field it left empty, registers the shortcode again with the saved value.
 * [meta_data] is rebuilt to include those values too.
 * Applies to every registration email the add-on sends, not only transfers.
 * Fields the add-on already filled are left alone.
 * ------------------------------------------------------------------------- */

add_action( 'wpem_registration_email_add_shortcodes', 'oems_pos_fill_email_shortcodes', 20 );

function oems_pos_fill_email_shortcodes( $data ) {
	$id = (int) ( $data['registration_id'] ?? 0 );
	if ( ! $id || 'event_registration' !== get_post_type( $id ) || ! function_exists( 'wpem_get_registration_form_fields' ) ) {
		return;
	}

	$given  = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
	$lines  = array();
	$filled = false;

	foreach ( (array) wpem_get_registration_form_fields() as $key => $field ) {
		$rules = (array) ( $field['rules'] ?? array() );
		if ( in_array( 'from_name', $rules, true ) || in_array( 'from_email', $rules, true ) ) {
			continue;
		}
		$label = (string) ( $field['label'] ?? $key );
		$value = $given[ $key ] ?? '';
		$mine  = false;

		if ( '' === $value || array() === $value || null === $value ) {
			$value = get_post_meta( $id, '_' . ltrim( (string) $key, '_' ), true );
			$mine  = true;
		}

		// Show option labels, not stored keys, and Yes/No for checkboxes.
		$options = (array) ( $field['options'] ?? array() );
		$values  = array();
		foreach ( (array) $value as $one ) {
			if ( is_scalar( $one ) && '' !== (string) $one ) {
				$one      = (string) $one;
				$values[] = isset( $options[ $one ] ) && is_scalar( $options[ $one ] ) ? (string) $options[ $one ] : $one;
			}
		}
		$text = implode( ', ', $values );
		if ( in_array( $field['type'] ?? '', array( 'checkbox', 'radio' ), true ) ) {
			$text = '1' === $text ? 'Yes' : ( '0' === $text ? 'No' : $text );
		}
		if ( '' === $text ) {
			continue;
		}
		$text    = wp_strip_all_tags( $text );
		$lines[] = wp_strip_all_tags( $label ) . ': ' . $text;

		if ( $mine ) {
			$filled = true;
			add_shortcode( (string) $key, function ( $atts ) use ( $text ) {
				$atts = shortcode_atts( array( 'prefix' => '', 'suffix' => '' ), $atts );
				return wp_kses_post( $atts['prefix'] ) . esc_html( $text ) . wp_kses_post( $atts['suffix'] );
			} );
		}
	}

	if ( $filled ) {
		$all = implode( "\n", $lines );
		add_shortcode( 'meta_data', function ( $atts ) use ( $all ) {
			$atts = shortcode_atts( array( 'prefix' => '', 'suffix' => '' ), $atts );
			return wp_kses_post( $atts['prefix'] ) . esc_html( $all ) . wp_kses_post( $atts['suffix'] );
		} );
	}
}

/* ---------------------------------------------------------------------------
 * Registrations in wp-admin: Resend confirmation
 *
 * Adds a "Resend confirmation" button to each registration's edit screen and
 * the same link under each row of the Registrations list.
 * It sends WP Event Manager's registration email again, through the add-on's
 * own email handler and template, so the ticket is attached the same way as
 * on the original. It goes to the attendee's email on the registration only,
 * never the buyer.
 * Staff who can edit the registration can use it. The link is nonce-checked.
 * Cancelled and archived registrations cannot be resent.
 * Each resend is noted on the registration with who sent it and when.
 * ------------------------------------------------------------------------- */

function oems_pos_resend_url( $id ) {
	return wp_nonce_url(
		add_query_arg( array( 'action' => 'oems_pos_resend', 'post' => (int) $id ), admin_url( 'admin-post.php' ) ),
		'oems_pos_resend_' . (int) $id
	);
}

function oems_pos_can_resend( $id ) {
	return 'event_registration' === get_post_type( $id )
		&& ! in_array( get_post_status( $id ), array( 'cancelled', 'archived', 'trash' ), true )
		&& current_user_can( 'edit_post', $id );
}

add_action( 'add_meta_boxes_event_registration', function () {
	add_meta_box( 'oems-pos-resend', 'Registration Email', 'oems_pos_resend_box', 'event_registration', 'side', 'default' );
} );

function oems_pos_resend_box( $post ) {
	$email = (string) get_post_meta( $post->ID, '_attendee_email', true );
	if ( ! oems_pos_can_resend( $post->ID ) ) {
		echo '<p style="margin:0;color:#646970;">This registration cannot be sent a confirmation.</p>';
		return;
	}
	if ( ! is_email( $email ) ) {
		echo '<p style="margin:0;color:#646970;">Add an attendee email to send the confirmation.</p>';
		return;
	}
	echo '<p style="margin:0 0 10px;">Sends the confirmation and ticket to <strong>' . esc_html( $email ) . '</strong>.</p>';
	echo '<a class="button" href="' . esc_url( oems_pos_resend_url( $post->ID ) ) . '">Resend confirmation</a>';
}

add_filter( 'post_row_actions', function ( $actions, $post ) {
	if ( 'event_registration' === $post->post_type && oems_pos_can_resend( $post->ID ) ) {
		$actions['oems_pos_resend'] = '<a href="' . esc_url( oems_pos_resend_url( $post->ID ) ) . '">Resend confirmation</a>';
	}
	return $actions;
}, 10, 2 );

add_action( 'admin_post_oems_pos_resend', function () {
	$id = absint( filter_input( INPUT_GET, 'post' ) );
	if ( ! $id ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'oems_pos_resend_' . $id );
	if ( ! oems_pos_can_resend( $id ) ) {
		wp_die( 'Not allowed.' );
	}

	$email  = (string) get_post_meta( $id, '_attendee_email', true );
	$result = 'failed';
	if ( is_email( $email ) ) {
		$sent = oems_pos_wpem_mail( 'registered', $id, (int) wp_get_post_parent_id( $id ), $email, get_the_title( $id ), oems_pos_registration_email_meta( $id ) );
		if ( $sent ) {
			$result = 'sent';
			update_post_meta( $id, '_registration_email_sent', 1 );
			$staff = wp_get_current_user();
			wp_insert_comment( array(
				'comment_post_ID'  => $id,
				'comment_author'   => $staff->display_name,
				'comment_content'  => sprintf( 'Confirmation email resent to %s.', $email ),
				'comment_type'     => 'event_registration',
				'comment_approved' => 1,
				'user_id'          => $staff->ID,
			) );
		}
	}

	$back = wp_get_referer();
	if ( ! $back ) {
		$back = admin_url( 'edit.php?post_type=event_registration' );
	}
	wp_safe_redirect( add_query_arg( 'oems_resend', $result, remove_query_arg( 'oems_resend', $back ) ) );
	exit;
} );

add_action( 'admin_notices', function () {
	$result = filter_input( INPUT_GET, 'oems_resend' );
	if ( 'sent' === $result ) {
		echo '<div class="notice notice-success is-dismissible"><p>Confirmation email sent to the attendee.</p></div>';
	} elseif ( 'failed' === $result ) {
		echo '<div class="notice notice-error is-dismissible"><p>The confirmation email was not sent. Check the attendee email and that the Registrations add-on is active.</p></div>';
	}
} );

<?php
/**
 * The functions other plugins call. Wrap every call in function_exists( 'dos_lead' ).
 *
 * @package DOS_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue a lead for the intake.
 *
 * @param string $type One of DOS_Leads\Envelope::TYPES.
 * @param array  $data event_id (optional), person, consent, intent, context.
 * @return string|WP_Error The event ID once queued.
 */
function dos_lead( $type, array $data = array() ) {
	$lead = \DOS_Leads\Envelope::build( $type, $data );
	if ( is_wp_error( $lead ) ) {
		return $lead;
	}
	if ( ! \DOS_Leads\Outbox::add( $lead['event_id'], $type, $lead['body'] ) ) {
		return new WP_Error( 'dos_leads_db', __( 'The lead could not be queued.', 'dos-leads' ) );
	}
	\DOS_Leads\Sender::later( $lead['event_id'] );
	return $lead['event_id'];
}

/** Whether queued leads will be sent: all three constants set and well-formed. */
function dos_leads_ready() {
	return \DOS_Leads\Config::ready();
}

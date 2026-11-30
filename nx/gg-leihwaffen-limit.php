/* Leihwaffen pro Standort begrenzen (30.11.2026, Tom: Phil hat in Stuttgart nur 4 Leihwaffen).
 * Grenze pro Amelia-Standort in gg_lw_limits(). Gezählt werden Personen in Buchungen (approved/pending) mit „Ich benötige eine Leihwaffe = Ja“ (Feld 2).
 * Im Buchungsfenster wird „Ja“ gesperrt, wenn nicht mehr genug frei sind. Stündliche Prüfung: Mail an reload@, falls ein Kurs trotzdem darüber liegt. */
function gg_lw_limits() { return array( 8 => 4 ); } // Standort-ID => Anzahl Leihwaffen (8 = Stuttgart)

function gg_lw_used( $eid ) {
	global $wpdb; $p = $wpdb->prefix . 'amelia_';
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT b.persons, b.customFields FROM {$p}customer_bookings b
		   JOIN {$p}customer_bookings_to_events_periods bp ON bp.customerBookingId = b.id
		   JOIN {$p}events_periods ep ON ep.id = bp.eventPeriodId
		  WHERE ep.eventId = %d AND b.status IN ('approved','pending')
		  GROUP BY b.id", $eid ) );
	$n = 0;
	foreach ( (array) $rows as $r ) {
		$cf = json_decode( (string) $r->customFields, true );
		$v  = isset( $cf[2]['value'] ) ? $cf[2]['value'] : '';
		if ( is_array( $v ) ) { $v = implode( ',', $v ); }
		if ( false !== stripos( (string) $v, 'ja' ) ) { $n += max( 1, (int) $r->persons ); }
	}
	return $n;
}

function gg_lw_events() {
	global $wpdb; $p = $wpdb->prefix . 'amelia_';
	$lim = gg_lw_limits();
	if ( ! $lim ) { return array(); }
	$ids = implode( ',', array_map( 'intval', array_keys( $lim ) ) );
	$rows = $wpdb->get_results( "SELECT e.id, e.name, e.locationId, MIN(pp.periodStart) AS s FROM {$p}events e JOIN {$p}events_periods pp ON pp.eventId = e.id
		WHERE e.locationId IN ($ids) AND e.status = 'approved' GROUP BY e.id HAVING s > NOW() ORDER BY s" );
	$out = array();
	foreach ( (array) $rows as $r ) {
		$used  = gg_lw_used( (int) $r->id );
		$limit = (int) $lim[ (int) $r->locationId ];
		$out[] = array( 'id' => (int) $r->id, 'name' => $r->name, 'd' => (int) substr( $r->s, 8, 2 ), 'm' => (int) substr( $r->s, 5, 2 ), 'y' => substr( $r->s, 0, 4 ), 'limit' => $limit, 'used' => $used, 'free' => max( 0, $limit - $used ) );
	}
	return $out;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'gg/v1', '/leihwaffe', array(
		'methods' => 'GET', 'permission_callback' => '__return_true',
		'callback' => function () {
			$r = new WP_REST_Response( array_map( function ( $e ) { unset( $e['used'] ); return $e; }, gg_lw_events() ) );
			$r->header( 'Cache-Control', 'no-store' );
			return $r;
		},
	) );
} );

/* Stündliche Prüfung (am Tick der Trainerlisten): Mail an reload@, wenn ein Kurs über der Grenze liegt (einmal pro Kurs und Stand). */
add_action( 'gg_tl_cron', function () {
	$sent = get_option( 'gg_lw_alert', array() ); $sent = is_array( $sent ) ? $sent : array();
	foreach ( gg_lw_events() as $e ) {
		if ( $e['used'] <= $e['limit'] ) { continue; }
		$k = $e['id'] . '-' . $e['used'];
		if ( isset( $sent[ $k ] ) ) { continue; }
		wp_mail( 'reload@greyground.de', 'Leihwaffen überbucht: ' . $e['name'] . ' ' . sprintf( '%02d.%02d.', $e['d'], $e['m'] ),
			'Für diesen Kurs sind ' . $e['used'] . ' Leihwaffen gebucht, vorhanden sind ' . $e['limit'] . '. Bitte Teilnehmer ansprechen oder Waffen organisieren.' );
		$sent[ $k ] = time();
	}
	update_option( 'gg_lw_alert', $sent, false );
}, 30 );

add_action( 'wp_footer', function () {
	if ( is_admin() ) { return; }
	?>
<script>
(function () {
	if ( ! document.querySelector( '#amelia-container, .am-eli' ) ) { return; }
	var data = null, cur = null, persons = 1;
	var mon = { jan: 1, feb: 2, 'mär': 3, mar: 3, apr: 4, mai: 5, jun: 6, jul: 7, aug: 8, sep: 9, okt: 10, nov: 11, dez: 12 };
	fetch( '/wp-json/gg/v1/leihwaffe', { credentials: 'omit', cache: 'no-store' } ).then( function ( r ) { return r.json(); } ).then( function ( j ) { data = Array.isArray( j ) ? j : []; } ).catch( function () { data = []; } );
	function norm( s ) { return String( s || '' ).replace( /&amp;/g, '&' ).replace( /\s+/g, ' ' ).trim(); }
	function find( card ) {
		if ( ! data || ! card ) { return null; }
		var n = card.querySelector( '.am-ec__info-name' ), d = card.querySelector( '.am-ec__period-date__day' ),
			m = card.querySelector( '.am-ec__period-date__month' ), y = card.querySelector( '.am-ec__period-date__year' );
		if ( ! n || ! d || ! m || ! y ) { return null; }
		var mm = mon[ m.textContent.replace( /[^a-zäöü]/gi, '' ).toLowerCase().slice( 0, 3 ) ];
		for ( var i = 0; i < data.length; i++ ) {
			var e = data[ i ];
			if ( norm( e.name ) === norm( n.textContent ) && e.d === +d.textContent.trim() && e.m === mm && String( e.y ) === y.textContent.trim() ) { return e; }
		}
		return null;
	}
	document.addEventListener( 'click', function ( ev ) {
		var c = ev.target.closest && ev.target.closest( '.am-ec' );
		if ( c ) { cur = find( c ) || ( data ? false : cur ); persons = 1; }
	}, true );
	document.addEventListener( 'input', function ( ev ) {
		if ( ev.target && ev.target.name === 'event-bringing-anyone' ) { persons = Math.max( 1, parseInt( ev.target.value, 10 ) || 1 ); }
	}, true );
	function radios() {
		var r = Array.prototype.slice.call( document.querySelectorAll( '.el-dialog input[type=radio]' ) );
		var ja = null, nein = null;
		r.forEach( function ( i ) {
			var box = i.closest( '.el-form-item' ) || i.closest( '.am-ff__item' ) || i.parentNode.parentNode.parentNode;
			if ( ! box || ! /Leihwaffe/.test( box.textContent ) ) { return; }
			if ( i.value === 'Ja' ) { ja = i; } else if ( i.value === 'Nein' ) { nein = i; }
		} );
		return { ja: ja, nein: nein };
	}
	function blocked() { return cur && cur.free < persons; }
	function note( ja ) {
		var box = ja.closest( '.el-form-item' ) || ja.closest( '.el-radio-group' ).parentNode;
		var el = box.querySelector( '.gg-lw-note' );
		if ( ! blocked() ) { if ( el ) { el.remove(); } return; }
		if ( ! el ) { el = document.createElement( 'div' ); el.className = 'gg-lw-note'; box.appendChild( el ); }
		el.textContent = cur.free <= 0
			? 'Für diesen Termin sind alle Leihwaffen vergeben. Bitte bring deine eigene Waffe mit.'
			: 'Für diesen Termin ist nur noch ' + cur.free + ( cur.free === 1 ? ' Leihwaffe' : ' Leihwaffen' ) + ' frei. Für ' + persons + ' Personen reicht das nicht. Bitte bringt eigene Waffen mit oder schreibt uns an reload@greyground.de.';
	}
	function apply() {
		var r = radios(); if ( ! r.ja ) { return; }
		var lab = r.ja.closest( '.el-radio' );
		var b = blocked();
		if ( lab ) { lab.classList.toggle( 'gg-lw-off', !! b ); }
		r.ja.disabled = !! b;
		if ( b && r.ja.checked && r.nein ) { ( r.nein.closest( '.el-radio' ) || r.nein ).click(); }
		note( r.ja );
	}
	document.addEventListener( 'click', function ( ev ) {
		var lab = ev.target.closest && ev.target.closest( '.el-radio.gg-lw-off' );
		if ( lab ) { ev.preventDefault(); ev.stopPropagation(); }
	}, true );
	var t; new MutationObserver( function () { clearTimeout( t ); t = setTimeout( apply, 80 ); } ).observe( document.body, { childList: true, subtree: true } );
})();
</script>
<style>.el-radio.gg-lw-off{opacity:.4;cursor:not-allowed}.gg-lw-note{margin-top:6px;padding:8px 10px;background:#F1EFEA;border-left:3px solid #F2C230;font-size:13px;line-height:1.45;color:#121314}</style>
	<?php
}, 99 );

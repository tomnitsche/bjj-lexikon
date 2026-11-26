/**
 * Greyground: „Dein nächster Schritt“ in der Zertifikatsmail  (Präfix gg_nx_*)
 * Stand 25.11.2026, Entwurf – vor dem Einbau an Snippet 15/24 anpassen (Filtersignatur prüfen).
 *
 * Idee (Tom, 25.11.2026): Keine dritte Mail nach dem Kurs. Die Zertifikatsmail bekommt
 * unter dem Zertifikat einen Block mit dem passenden Folgekurs und den nächsten Terminen.
 *
 *   Pistole 1 & 2      -> Dryfire + Pistole 1&2 nochmal (Termine); Pistole 3 / Skills and Drills nur als Ausblick
 *                         („wenn die Basics sicher sitzen“), ohne Termine
 *   Pistole 3          -> Skills and Drills + Pistole 3 nochmal (gleiche Stufe) + Dryfire
 *   Skills and Drills  -> Skills and Drills nochmal + Pistole 3 (gleiche Stufe) + Dryfire
 *   alles andere       -> nur Dryfire
 * Termine: live aus Amelia, nur Status approved, mit Schlagwort, in der Zukunft, mit freien Plätzen.
 * Zuerst derselbe Ort wie der besuchte Kurs, dann die nächsten Termine an anderen Orten. Max. 3 je Kurs.
 * Wer den Folgekurs schon gebucht hat (künftiger Termin, Buchung approved/pending), bekommt ihn nicht angezeigt.
 *
 * Schalter (Option gg_nx_mode): off | test | live.  test = Block nur in Mails an reload@.
 */


/** Kurstyp aus dem Amelia-Eventnamen */
function gg_nx_type( $name ) {
	$n = mb_strtolower( (string) $name );
	if ( strpos( $n, 'skills and drills' ) !== false ) { return 'sd'; }
	if ( preg_match( '/pistole\s*3/u', $n ) )          { return 'p3'; }
	if ( preg_match( '/pistole\s*1\s*(&amp;|&|und)?\s*(pistole\s*)?2\b/u', $n ) ) { return 'p12'; }
	return '';
}

function gg_nx_next_types( $type ) {
	// Tom, 25.11.2026: Pistole 1&2 ist das Fundament und wird in der Regel mehrfach besucht,
	// mit Dryfire-Training dazwischen. Pistole 3 und Skills and Drills sind dieselbe Stufe
	// (Basics in der fortgeschrittenen Anwendung) und kommen erst, wenn die Basics sitzen.
	switch ( $type ) {
		case 'p12': return array( 'p12' );        // wiederholen; P3/S&D nur als Ausblick ohne Termine
		case 'p3':  return array( 'sd', 'p3' );
		case 'sd':  return array( 'sd', 'p3' );
	}
	return array();
}

function gg_nx_label( $from, $t ) {
	if ( $t === $from ) { return array( 'p12' => 'Pistole 1&2 nochmal', 'p3' => 'Pistole 3 nochmal', 'sd' => 'Skills and Drills nochmal' )[ $t ]; }
	return array( 'p12' => 'Pistole 1&2', 'p3' => 'Pistole 3', 'sd' => 'Skills and Drills' )[ $t ] ?? '';
}

function gg_nx_pitch( $from, $t ) {
	if ( $t === 'p12' ) {
		return 'Mit Training dazwischen nimmst du beim zweiten Mal mehr mit, weil du dich auf die Details konzentrieren kannst statt auf die Abläufe.';
	}
	if ( $t === 'p3' && $from === 'p3' ) {
		return 'Holster, Schussfolgen und größere Entfernungen unter Anleitung vertiefen.';
	}
	if ( $t === 'p3' ) {
		return 'Die Basics in der fortgeschrittenen Anwendung: Ziehen aus dem Holster, Schussfolgen, größere Entfernungen.';
	}
	if ( $t === 'sd' && $from === 'sd' ) {
		return 'Gleiche Drills, neuer Vergleich: Du siehst, was sich seit dem letzten Mal getan hat.';
	}
	return 'Standardisierte Drills mit Zeit und Treffern. Du bekommst deine persönliche Benchmark und einen Plan, mit dem du gezielt weitertrainierst.';
}

/** Ort-Kurzname wie auf der Website (Dresden statt „Dresden (Radebeul)“ in der Zeile, Radebeul in Klammern bleibt) */
function gg_nx_city_from_name( $name ) {
	if ( preg_match( '/\sin\s(.+)$/u', $name, $m ) ) { return trim( $m[1] ); }
	return '';
}

/** Künftige, buchbare Termine eines Kurstyps */
function gg_nx_events( $type ) {
	global $wpdb;
	$p   = $wpdb->prefix . 'amelia_';
	$now = current_time( 'mysql' );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT e.id, e.name, e.locationId, e.maxCapacity, MIN(p.periodStart) AS start
		   FROM {$p}events e
		   JOIN {$p}events_periods p ON p.eventId = e.id
		  WHERE e.status = 'approved'
		    AND EXISTS (SELECT 1 FROM {$p}events_tags t WHERE t.eventId = e.id)
		  GROUP BY e.id
		 HAVING start > %s
		  ORDER BY start ASC", $now ) );
	$out = array();
	foreach ( (array) $rows as $r ) {
		if ( gg_nx_type( $r->name ) !== $type ) { continue; }
		$booked = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(b.persons),0)
			   FROM {$p}customer_bookings b
			   JOIN {$p}customer_bookings_to_events_periods bp ON bp.customerBookingId = b.id
			   JOIN {$p}events_periods ep ON ep.id = bp.eventPeriodId
			  WHERE ep.eventId = %d AND b.status IN ('approved','pending')", $r->id ) );
		if ( $booked >= (int) $r->maxCapacity ) { continue; }
		$r->free = (int) $r->maxCapacity - $booked;
		$r->city = gg_nx_city_from_name( $r->name );
		$out[] = $r;
	}
	return $out;
}

/** Hat der Kunde einen künftigen Kurs dieses Typs schon gebucht? */
function gg_nx_has_future( $customer_id, $type ) {
	global $wpdb;
	$p   = $wpdb->prefix . 'amelia_';
	$now = current_time( 'mysql' );
	$names = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT e.name
		   FROM {$p}customer_bookings b
		   JOIN {$p}customer_bookings_to_events_periods bp ON bp.customerBookingId = b.id
		   JOIN {$p}events_periods ep ON ep.id = bp.eventPeriodId
		   JOIN {$p}events e ON e.id = ep.eventId
		  WHERE b.customerId = %d AND b.status IN ('approved','pending') AND ep.periodStart > %s",
		$customer_id, $now ) );
	foreach ( (array) $names as $n ) { if ( gg_nx_type( $n ) === $type ) { return true; } }
	return false;
}

/** Max. 3 Termine: erst gleicher Ort, dann die nächsten anderswo */
function gg_nx_pick( $events, $location_id ) {
	$same  = array_values( array_filter( $events, fn( $e ) => (int) $e->locationId === (int) $location_id ) );
	$other = array_values( array_filter( $events, fn( $e ) => (int) $e->locationId !== (int) $location_id ) );
	$pick  = array_slice( $same, 0, 3 );
	if ( count( $pick ) < 2 ) { $pick = array_merge( $pick, array_slice( $other, 0, 3 - count( $pick ) ) ); }
	usort( $pick, fn( $a, $b ) => strcmp( $a->start, $b->start ) );
	return $pick;
}

/**
 * Baut den HTML-Block.
 * @param int $event_id     besuchter Kurs (Amelia-Event)
 * @param int $customer_id  Amelia-Kunde
 */
function gg_nx_block( $event_id, $customer_id, $code = '' ) {
	global $wpdb;
	$p  = $wpdb->prefix . 'amelia_';
	$ev = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, locationId FROM {$p}events WHERE id = %d", $event_id ) );
	if ( ! $ev ) { return ''; }
	$from = gg_nx_type( $ev->name );

	$F  = "font-family:Arial,Helvetica,sans-serif;";
	$M  = "font-family:'IBM Plex Mono','Courier New',monospace;";
	$SQ = '<span style="color:#E9C04B;">&#9632;</span>';
	$A  = 'style="color:#121314;text-decoration:underline;font-weight:700;"';
	$book = 'https://greyground.de/greygroundveranstaltungen/?utm_source=zertifikat&utm_medium=email&utm_campaign=naechster-schritt';
	$df   = 'https://greyground.de/dryfire/?utm_source=zertifikat&utm_medium=email&utm_campaign=naechster-schritt';

	$parts = '';
	foreach ( gg_nx_next_types( $from ) as $t ) {
		if ( $t !== $from && gg_nx_has_future( $customer_id, $t ) ) { continue; }
		if ( $t === $from && gg_nx_has_future( $customer_id, $t ) ) { continue; }
		$evs = gg_nx_pick( gg_nx_events( $t ), $ev->locationId );
		if ( ! $evs ) { continue; }
		$lines = '';
		foreach ( $evs as $e ) {
			$d = date_i18n( 'd.m.', strtotime( $e->start ) );
			$lines .= '<tr><td style="padding:6px 14px 6px 0;' . $F . 'font-size:17px;font-weight:800;color:#121314;white-space:nowrap;">' . esc_html( $d ) . '</td>'
				. '<td style="padding:6px 0;' . $M . 'font-size:11px;letter-spacing:1px;text-transform:uppercase;color:#5E6165;">' . esc_html( $e->city )
				. ( $e->free <= 3 ? ' &middot; noch ' . (int) $e->free . ' ' . ( $e->free === 1 ? 'Platz' : 'Plätze' ) : '' ) . '</td></tr>';
		}
		$parts .= '<p style="margin:22px 0 0 0;' . $F . 'font-size:18px;line-height:1.2;font-weight:800;color:#121314;">' . esc_html( gg_nx_label( $from, $t ) ) . '</p>'
			. '<p style="margin:8px 0 6px 0;' . $F . 'font-size:15px;line-height:23px;color:#3A3C3F;">' . esc_html( gg_nx_pitch( $from, $t ) ) . '</p>'
			. '<table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $lines . '</table>';
	}

	$codeTxt = '';
	if ( $code ) {
		$codeTxt = ( 'p12' === $from )
			? ' Starte mit dem Grundlagen-Plan. Wenn die sitzen, schaltest du mit dem Code <strong style="color:#121314;letter-spacing:.06em;">' . esc_html( $code ) . '</strong> Stufe 2 frei (Rotpunkt, einhändig, 3&amp;2, FAST).'
			: ' Mit dem Code <strong style="color:#121314;letter-spacing:.06em;">' . esc_html( $code ) . '</strong> startest du direkt mit Stufe 2 (Rotpunkt, einhändig, 3&amp;2, FAST).';
	}
	$dfp = '<p style="margin:0;' . $F . 'font-size:18px;line-height:1.2;font-weight:800;color:#121314;">Dryfire-Trainer</p>'
		. '<p style="margin:6px 0 0 0;' . $F . 'font-size:15px;line-height:23px;color:#3A3C3F;">10 Minuten am Tag zu Hause, ohne Munition, kostenlos im Browser.' . $codeTxt . ' '
		. '<a href="' . esc_url( $df ) . '" ' . $A . '>Trainer öffnen &rarr;</a></p>';

	if ( $from === 'p12' ) {
		$intro = 'Die Basics aus Pistole 1&amp;2 sitzen nicht nach einem Tag. So festigst du sie:';
		$body  = '<div style="margin-top:18px;">' . $dfp . '</div>' . $parts
			. '<p style="margin:22px 0 0 0;padding-top:16px;border-top:1px solid #D9D6CF;' . $F . 'font-size:15px;line-height:23px;color:#3A3C3F;">'
			. '<strong style="color:#121314;">Wenn die Basics sicher sitzen,</strong> geht es mit Pistole 3 oder Skills and Drills weiter. Beide setzen die Basics auf fortgeschrittenem Niveau ein. Wenn du unsicher bist, ob du so weit bist, frag einfach deinen Trainer oder schreib uns.</p>'
			. '<p style="margin:14px 0 0 0;' . $F . 'font-size:15px;line-height:23px;"><a href="' . esc_url( $book ) . '" ' . $A . '>Alle Termine &rarr;</a></p>';
	} elseif ( $parts ) {
		$intro = 'Wenn du dranbleiben willst, passen diese Kurse zu deinem Stand:';
		$body  = $parts
			. '<p style="margin:18px 0 0 0;' . $F . 'font-size:15px;line-height:23px;"><a href="' . esc_url( $book ) . '" ' . $A . '>Alle Termine und buchen &rarr;</a></p>'
			. '<div style="margin-top:20px;padding-top:16px;border-top:1px solid #D9D6CF;">' . $dfp . '</div>';
	} else {
		$intro = 'Damit die Inhalte aus dem Kurs sitzen bleiben:';
		$body  = '<div style="margin-top:18px;">' . $dfp . '</div>';
	}

	$html  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0 0 0;background:#f4f2ee;border-left:3px solid #E9C04B;">'
		. '<tr><td style="padding:24px 26px;">'
		. '<p style="margin:0 0 10px 0;' . $M . 'font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#121314;">' . $SQ . '&nbsp; Dein nächster Schritt</p>'
		. '<p style="margin:0;' . $F . 'font-size:15px;line-height:23px;color:#3A3C3F;">' . $intro . '</p>'
		. $body
		. '</td></tr></table>';
	return $html;
}

/* Einbau (26.11.2026, nach Toms Rückmeldung neu geordnet): Filter gg_fb_mail_html, ganz zum Schluss (Priorität 999).
 * Aufbau der Mail nach dem Kurs:
 *   1. Begrüßung + Dank   2. Kurszertifikat im Anhang   3. Bewertung (Hauptaktion) + Google
 *   4. Kasten „Dein nächster Schritt“ (Folgekurse + Dryfire mit Code, ersetzt den Dryfire-Kasten aus Snippet 53)
 *   5. Fragen/Antwort, Signatur   6. Fußzeile mit Abmelden (immer zuletzt)
 * Schalter Option gg_nx_mode: off | test (nur Mails an reload@) | live. Bei off/test bleibt die Kundenmail unverändert. */
add_filter( 'gg_fb_mail_html', function ( $html, $ev = null, $p = null, $to = null ) {
	$mode = get_option( 'gg_nx_mode', 'test' );
	if ( 'off' === $mode || ! is_array( $ev ) || empty( $ev['eventId'] ) ) { return $html; }
	if ( 'test' === $mode && strtolower( (string) $to ) !== 'reload@greyground.de' ) { return $html; }
	if ( false !== strpos( $html, 'gg-nx-block' ) ) { return $html; }

	// Dryfire-Kasten aus Snippet 53 herausnehmen, Code merken
	$code = '';
	if ( preg_match( '#<div class="gg-df-code".*?</div>#s', $html, $m ) ) {
		if ( preg_match( '#<strong[^>]*>([A-Z0-9]{4,})</strong>#', $m[0], $c ) ) { $code = $c[1]; }
		$html = str_replace( $m[0], '', $html );
	}
	// Füllsatz vor der Bewertung streichen (die Frage selbst bleibt)
	$html = preg_replace( '#<p[^>]*>Wir wollen jeden Kurs ein Stück besser machen\.[^<]*</p>#u', '', $html );

	global $wpdb;
	$cid = 0;
	if ( is_array( $p ) && ! empty( $p['bid'] ) ) {
		$cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT customerId FROM {$wpdb->prefix}amelia_customer_bookings WHERE id = %d", (int) $p['bid'] ) );
	} elseif ( is_array( $p ) && ! empty( $p['email'] ) ) {
		$cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}amelia_users WHERE email = %s AND type = 'customer' LIMIT 1", $p['email'] ) );
	}
	$block = gg_nx_block( (int) $ev['eventId'], $cid, $code );
	if ( '' === $block ) { return $html; }
	$block = '<div class="gg-nx-block">' . $block . '</div>';

	// Kasten nach der Bewertung (vor „Bei Problemen oder Fragen“) einsetzen
	if ( preg_match( '#<p[^>]*>Bei Problemen oder Fragen#u', $html, $q, PREG_OFFSET_CAPTURE ) ) {
		$at = $q[0][1];
		return substr( $html, 0, $at ) . $block . substr( $html, $at );
	}
	// Ersatz: vor die Signatur bzw. ans Ende
	$at = strpos( $html, 'Bis bald am Stand' );
	if ( false !== $at ) { $at = strrpos( substr( $html, 0, $at ), '<p' ); return substr( $html, 0, $at ) . $block . substr( $html, $at ); }
	return $html . $block;
}, 999, 4 );

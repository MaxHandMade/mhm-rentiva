/**
 * MHM Rentiva - which calendar days a customer may pick (6.6.2).
 *
 * One rule for every customer date pair that knows a vehicle: the booking
 * form (booking-form.js) and the vehicle page's booking card (rvs-vehicle.js).
 * Pure: no DOM, no jQuery. The caller passes the day states of REST
 * vehicles/{id}/blocked-dates -- the map the vehicle page's calendar paints
 * (BookingConflicts::calendar_day_states()) -- and the days closed by hand.
 *
 * A day is out when it is closed by hand or another booking holds it. A day a
 * booking STARTS on (partial with `until`) cannot be a pickup -- a rental of at
 * least one day would run into it -- but can be the return. A day with one short
 * hold inside it (booked + free_until / free_from) takes a pickup after the hold
 * and a return before it. Once a pickup is chosen, the return stops at the first
 * held day after it: past a booking the rental would cross it. The server's
 * conflict check stays the last word; this only keeps the customer from
 * picking what it would refuse.
 */
( function () {
	'use strict';

	// Marked taken: red, struck through (rv-blocked-date).
	const OUT = [ false, 'rv-blocked-date', '' ];
	// Free, but only reachable across a held day: plain disabled, not marked
	// taken -- the customer can still rent it with another pickup.
	const BEYOND = [ false, '', '' ];
	const OPEN = [ true, '', '' ];

	// Calendar arithmetic in UTC, as booking-form.js's addDays: a local Date
	// skips a day a time zone left out (Codex, 6.6.2 delta 2).
	function addDays( iso, n ) {
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( String( iso ) );
		if ( ! m ) {
			return '';
		}
		return new Date( Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ] + n ) ).toISOString().slice( 0, 10 );
	}

	/**
	 * @param {Object}   args
	 * @param {string}   args.key        The day drawn, Y-m-d.
	 * @param {boolean}  args.isReturn   Drawing the return field (else the pickup).
	 * @param {Object}   args.states     Day states by Y-m-d ({} when unknown).
	 * @param {string[]} args.blocked    Days closed by hand, Y-m-d.
	 * @param {string}   args.returnTime The return time H:i ('' not chosen yet).
	 * @param {string}   args.pickupKey  The chosen pickup, Y-m-d ('' none).
	 * @return {Array} jQuery UI's [selectable, className, tooltip].
	 */
	function dayRule( args ) {
		const states = args.states && typeof args.states === 'object' ? args.states : {};
		const blocked = Array.isArray( args.blocked ) ? args.blocked : [];
		const key = String( args.key || '' );

		const held = ( day ) => {
			if ( blocked.indexOf( day ) !== -1 ) {
				return 'closed';
			}
			const st = states[ day ];
			if ( ! st ) {
				return '';
			}
			if ( 'partial' === st.state ) {
				return st.until ? 'starts' : 'ends';
			}
			// One short hold inside the day: free before free_until and
			// after free_from (BookingConflicts::paint_hold, 6.6.2).
			if ( 'booked' === st.state && ( st.free_until || st.free_from ) ) {
				return 'midday';
			}
			return 'booked' === st.state || 'closed' === st.state ? st.state : '';
		};

		if ( ! args.isReturn ) {
			const own = held( key );
			if ( 'midday' === own ) {
				// A pickup after the hold: the server checks the time.
				return states[ key ].free_from ? OPEN : OUT;
			}
			return ( 'closed' === own || 'booked' === own || 'starts' === own ) ? OUT : OPEN;
		}

		// Empty: no time chosen yet, the server decides.
		const returnTime = String( args.returnTime || '' ).slice( 0, 5 );

		// For a return, a day a booking begins on can be the last day -- if the
		// return is not later than that start. A day a booking starts on at
		// `until` takes a return up to `until`. A booked day whose hold begins
		// at its very start (the day before is free, or a hold ended on it)
		// takes only a 00:00 return, which ends where the hold begins (the
		// server's overlap check is half-open; Codex, PR 325). 'late': the day
		// is not taken, but not at this return time.
		const forReturn = ( day ) => {
			const h = held( day );
			if ( 'midday' === h ) {
				// Like a day a booking starts on, up to the hold's free_until.
				const freeUntil = String( states[ day ].free_until || '' );
				if ( ! freeUntil ) {
					return 'booked';
				}
				return ( returnTime && returnTime > freeUntil ) ? 'late' : 'starts';
			}
			if ( 'starts' === h ) {
				const until = String( ( states[ day ] || {} ).until || '' );
				return ( returnTime && until && returnTime > until ) ? 'late' : 'starts';
			}
			if ( 'booked' !== h ) {
				return h;
			}
			const before = held( addDays( day, -1 ) );
			if ( '' !== before && 'ends' !== before ) {
				return 'booked';
			}
			return ( '' === returnTime || '00:00' === returnTime ) ? 'starts' : 'booked';
		};
		const own = forReturn( key );
		if ( 'closed' === own || 'booked' === own ) {
			return OUT;
		}
		if ( 'late' === own ) {
			return BEYOND;
		}

		const pickupKey = String( args.pickupKey || '' );
		if ( ! pickupKey || key <= pickupKey ) {
			return OPEN;
		}
		// Walk the held days between pickup and this day.
		const days = Object.keys( states ).concat( blocked )
			.filter( ( day ) => day > pickupKey && day <= key )
			.sort();
		for ( const day of days ) {
			const h = forReturn( day );
			if ( 'starts' === h ) {
				// The return may be that very day, not after it.
				if ( day < key ) {
					return BEYOND;
				}
			} else if ( h ) {
				return BEYOND;
			}
		}
		return OPEN;
	}

	/**
	 * The day states of a blocked-dates answer: PHP encodes an empty map as
	 * [] and a filled one as an object; anything else is "unknown" ({}).
	 */
	function statesOf( response ) {
		const st = response && response.success ? response.states : null;
		return ( st && typeof st === 'object' && ! Array.isArray( st ) ) ? st : {};
	}

	function blockedOf( response ) {
		return response && response.success && Array.isArray( response.data ) ? response.data : [];
	}

	window.mhmRentivaDayRule = { dayRule, statesOf, blockedOf };
}() );

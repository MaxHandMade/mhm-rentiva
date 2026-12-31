/**
 * Search results (front-end standard).
 *
 * One instance per [data-rvs-results] root: filters, chips, sort, the grid/list
 * switch and the page buttons reload the results over AJAX, keeping the search
 * window and every filter; the header, chips, notice and empty states come back
 * as server-rendered HTML (the page's own partials). Where the filters do not fit
 * beside the results they open as a modal drawer. The comparison band follows the
 * `mhm-rentiva:compare-changed` event vehicle-interactions.js fires.
 */
( function ( $ ) {
	'use strict';

	// Up to this screen width the filters are always a drawer; above it they are
	// one where the results' column is too narrow for both (rvs-results.css).
	const TABLET = 1024;
	const SIDE_BY_SIDE = 850;

	function config() {
		return window.mhmRentivaSearchResults || {};
	}

	function t( key, fallback ) {
		const i18n = config().i18n || {};
		return i18n[ key ] || fallback;
	}

	function flag( value ) {
		const v = String( value === undefined || value === null ? '1' : value );
		return v === '1' || v === 'true' ? '1' : '0';
	}

	function stateOf( $root ) {
		let state = $root.data( 'rvsState' );
		if ( ! state ) {
			state = { loading: false, queued: null, timer: null, page: 1, asked: false };
			$root.data( 'rvsState', state );
		}
		return state;
	}

	function currentView( $root ) {
		const pressed = $root.find( '[data-rvs-view][aria-pressed="true"]' ).data( 'rvsView' );
		if ( pressed === 'grid' || pressed === 'list' ) {
			return pressed;
		}
		return $root.data( 'defaultView' ) === 'list' ? 'list' : 'grid';
	}

	/**
	 * The filter form as the AJAX handler reads it: list fields as arrays.
	 */
	function formFields( $root ) {
		const out = {};
		// The search (window, keyword) first, then the filters.
		$root.find( '[data-rvs-window], [data-rvs-filters]' ).serializeArray().forEach( function ( item ) {
			if ( item.name.slice( -2 ) === '[]' ) {
				const key = item.name.slice( 0, -2 );
				( out[ key ] = out[ key ] || [] ).push( item.value );
			} else {
				out[ item.name ] = item.value;
			}
		} );
		return out;
	}

	function payload( $root, page ) {
		const sort = $root.find( '[data-rvs-sort]' );
		return Object.assign(
			{
				action: 'mhmrentiva_filter_results',
				nonce: config().nonce,
				layout: currentView( $root ),
				per_page: parseInt( $root.data( 'resultsPerPage' ), 10 ) || 12,
				page: page,
				base_url: window.location.href,
				// The page's id prefix: the sections' heading ids are built on it.
				instance: String( $root.data( 'rvInstance' ) || '' ),
				show_favorite_button: flag( $root.data( 'showFavoriteButton' ) ),
				show_compare_button: flag( $root.data( 'showCompareButton' ) ),
				// The key the AJAX handler reads (it never read show_booking_btn).
				show_booking_button: flag( $root.data( 'showBookingBtn' ) ),
				show_price: flag( $root.data( 'showPrice' ) ),
				show_title: flag( $root.data( 'showTitle' ) ),
				show_features: flag( $root.data( 'showFeatures' ) ),
				show_rating: flag( $root.data( 'showRating' ) ),
				show_badges: flag( $root.data( 'showBadges' ) ),
			},
			// Without the sort control the page's default sort still applies.
			sort.length ? { [ sort.attr( 'name' ) ]: sort.val() } : { mhmrentiva_sort: String( $root.data( 'defaultSort' ) || '' ) },
			formFields( $root )
		);
	}

	function render( $root, data ) {
		const meta = data.meta || {};
		$root.find( '[data-rvs-grid]' ).html( data.html || '' );
		$root.find( '[data-rvs-pagination]' ).html( data.pagination || '' );
		$root.find( '[data-rvs-summary]' ).html( data.summary_html || '' );
		// The phone's summary card follows the same results (and the same
		// no-"0" rule) as the drawer button beside it.
		if ( typeof data.summary_card_html === 'string' ) {
			$root.find( '[data-rvs-summary-card]' ).html( data.summary_card_html );
		}
		$root.find( '[data-rvs-chips]' ).html( data.chips_html || '' );
		// Page 1 sections; an empty string (later pages, nothing to show) clears them.
		$root.find( '[data-rvs-nearby]' ).html( data.nearby_html || '' );
		$root.find( '[data-rvs-booked]' ).html( data.booked_html || '' );
		announce( $root, data.notice_html || '', meta.announce || '' );
		if ( meta.active_filters !== undefined ) {
			$root.find( '[data-rvs-filter-count]' ).text( meta.active_filters );
		}
		// The apply label comes whole from the server: its plural follows the
		// count, and it carries no count when only the sections list cars.
		if ( typeof data.apply_html === 'string' ) {
			$root.find( '[data-rvs-apply-label]' ).html( data.apply_html );
		} else if ( meta.total !== undefined ) {
			$root.find( '[data-rvs-apply-count]' ).text( meta.total );
		}
		applyView( $root, currentView( $root ) );

		// Without `inert` the background was hidden control by control: controls
		// that just arrived (new cards) need the same treatment.
		if ( drawerOpen( $root ) ) {
			dialog().refresh();
		}
	}

	/**
	 * The status region stays the node the page rendered (a live region added
	 * later is not reliably read); only its content changes: the notice, then
	 * one short sentence naming the results and the sections with their counts.
	 */
	function announce( $root, noticeHtml, sentence ) {
		const $region = $root.find( '[data-rvs-notice]' );
		$region.html( noticeHtml );
		if ( sentence ) {
			$region.append( $( '<p class="rvs-sr-only" data-rvs-announce></p>' ).text( sentence ) );
		}
	}

	function showError( $root, message ) {
		announce( $root, '', '' );
		const $box = $( '<div class="rvs-empty rvs-state rvs-state--alert" role="alert"></div>' );
		$box.append( $( '<h3></h3>' ).text( t( 'error', 'Error' ) ) );
		$box.append( $( '<p></p>' ).text( message ) );
		$box.append( $( '<button type="button" class="rvs-btn rvs-btn--primary"></button>' ).text( t( 'try_again', 'Try Again' ) ).on( 'click', function () {
			reload( $root, stateOf( $root ).page );
		} ) );
		$root.find( '[data-rvs-grid]' ).empty().append( $box );
	}

	/**
	 * Skeleton cards hold the grid's place while a reload is
	 * in flight; the grid is `aria-busy` through the root, and the page's
	 * pre-rendered status region names what is loading.
	 */
	function showSkeleton( $root ) {
		const $grid = $root.find( '[data-rvs-grid]' );
		if ( ! $grid.length ) {
			return;
		}
		// The page's own status region speaks; a live region added now would
		// not be read reliably.
		$root.find( '[data-rvs-notice]' ).text( t( 'loading', 'Loading...' ) );
		$grid.empty();
		for ( let i = 0; i < 3; i++ ) {
			const $card = $( '<div class="rvs-skel-card" aria-hidden="true"></div>' );
			$card.append( '<span class="rvs-skel rvs-skel--media"></span>' );
			$card.append(
				$( '<div class="rvs-skel-card__body"></div>' )
					.append( '<span class="rvs-skel rvs-skel--title"></span>' )
					.append( '<span class="rvs-skel rvs-skel--line"></span>' )
					.append( '<span class="rvs-skel rvs-skel--price"></span>' )
			);
			$grid.append( $card );
		}
	}

	/**
	 * Reload page `page` with the current filters. A request while one is in
	 * flight is queued (the last one wins), so no change is lost.
	 */
	function reload( $root, page ) {
		const state = stateOf( $root );
		state.page = page || 1;
		if ( state.loading ) {
			state.queued = state.page;
			return;
		}
		state.loading = true;
		state.asked = true;
		$root.attr( 'aria-busy', 'true' );
		showSkeleton( $root );

		$.ajax( {
			url: config().ajax_url,
			type: 'POST',
			data: payload( $root, state.page ),
			success: function ( response ) {
				if ( response && response.success && response.data ) {
					render( $root, response.data );
				} else {
					showError( $root, ( response && response.data && response.data.message ) || t( 'error', 'Error' ) );
				}
			},
			error: function () {
				showError( $root, t( 'network_error', 'Network error. Please try again.' ) );
			},
			complete: function () {
				state.loading = false;
				$root.removeAttr( 'aria-busy' );
				if ( state.queued !== null ) {
					const next = state.queued;
					state.queued = null;
					reload( $root, next );
				}
			},
		} );
	}

	function applyView( $root, view ) {
		// The main grid and the sections' grids switch together.
		const $grid = $root.find( '[data-rvs-grid], [data-rvs-section-grid]' );
		$grid.toggleClass( 'rvs-card-grid', view === 'grid' ).toggleClass( 'rvs-card-list', view === 'list' );
		$grid.find( '[data-rvs-card]' ).removeClass( 'rvs-card--grid rvs-card--list' ).addClass( 'rvs-card--' + view );
		$root.find( '[data-rvs-view]' ).each( function () {
			$( this ).attr( 'aria-pressed', $( this ).data( 'rvsView' ) === view ? 'true' : 'false' );
		} );
	}

	function clearFilters( $root ) {
		const $form = $root.find( '[data-rvs-filters]' );
		// The pickup point is where the visitor is, not a filter: it stays.
		$form.find( 'input[type="checkbox"]' ).not( '[name="mhmrentiva_pickup_location[]"]' ).prop( 'checked', false );
		$form.find( 'input[type="number"]' ).val( '' );
		// The keyword rides with the window but is a filter: it clears too.
		$root.find( '[data-rvs-window] input[name="mhmrentiva_keyword"]' ).val( '' );
		// So do the URL filters no field of the column holds.
		$root.find( '[data-rvs-window] [data-rvs-filter]' ).remove();
		reload( $root, 1 );
	}

	function clearChip( $root, name, value ) {
		$root.find( '[data-rvs-filters] [name], [data-rvs-window] [name]' ).filter( function () {
			return this.name === name;
		} ).each( function () {
			if ( this.type === 'checkbox' ) {
				if ( this.value === value ) {
					this.checked = false;
				}
			} else if ( $( this ).closest( '[data-rvs-window]' ).length ) {
				// A carried filter value (the keyword, or a URL filter without the
				// filter column): drop that one value, not every value of the field.
				if ( this.value === value ) {
					$( this ).remove();
				}
			} else if ( this.type !== 'hidden' ) {
				this.value = '';
			}
		} );
		reload( $root, 1 );
	}

	/**
	 * Does the filter column (or the sort) hold something the page was not
	 * rendered with? Asked once, before the visitor touched anything: then it
	 * is the browser, which on the back button puts the old ticks and figures
	 * back into a page whose list is the unfiltered one.
	 */
	function filledByBrowser( $root ) {
		let filled = false;
		$root.find( '[data-rvs-filters] input, [data-rvs-sort]' ).each( function () {
			if ( this.tagName === 'SELECT' ) {
				const rendered = Array.prototype.filter.call( this.options, function ( option ) {
					return option.defaultSelected;
				} )[ 0 ] || this.options[ 0 ];
				filled = filled || ( !! rendered && rendered.value !== this.value );
			} else if ( this.type === 'checkbox' ) {
				filled = filled || this.checked !== this.defaultChecked;
			} else if ( this.type === 'number' ) {
				filled = filled || this.value !== this.defaultValue;
			}
		} );
		return filled;
	}

	/* Drawer --------------------------------------------------------------- */

	// The modal behaviour (inert background, focus trap, Escape, focus back to
	// the opener) lives in the shared rvs-dialog module.
	function dialog() {
		return window.mhmRentivaRvsDialog;
	}

	function drawerOpen( $root ) {
		const drawer = $root.find( '[data-rvs-drawer]' ).get( 0 );
		return !! drawer && !! dialog() && dialog().current() === drawer;
	}

	function openDrawer( $root, opener ) {
		const drawer = $root.find( '[data-rvs-drawer]' ).get( 0 );
		if ( ! drawer || ! dialog() || dialog().current() ) {
			return;
		}
		const $drawer = $( drawer );
		$drawer.addClass( 'is-open' );
		$( opener ).attr( 'aria-expanded', 'true' );
		dialog().open( drawer, {
			opener: opener,
			initialFocus: drawer.querySelector( '.rvs-results__filters-title' ) || undefined,
			bodyClass: 'rvs-drawer-open',
			onClose: function () {
				$drawer.removeClass( 'is-open' );
				$( opener ).attr( 'aria-expanded', 'false' );
			},
		} );
	}

	function closeDrawer( $root ) {
		if ( drawerOpen( $root ) ) {
			dialog().close( $root.find( '[data-rvs-drawer]' ).get( 0 ) );
		}
	}

	/**
	 * Whether the filters stand beside the results or close into the drawer.
	 * Always measured without the class: a column sized by its content is then
	 * judged by the same width each time, and cannot flip back and forth.
	 */
	function fitFilters( $root ) {
		$root.removeClass( 'is-narrow' );
		const width = $root.width();
		// 0: the results sit in a hidden tab; nothing to measure yet.
		const narrow = width > 0 && width < SIDE_BY_SIDE;
		$root.toggleClass( 'is-narrow', narrow );
		if ( ! narrow && window.innerWidth > TABLET ) {
			closeDrawer( $root );
		}
	}

	/* Comparison band ------------------------------------------------------- */

	function renderBand( band, items, max ) {
		const count = items.length;
		const format = count === 1 ? t( 'band_one', '%1$s vehicle selected · up to %2$s' ) : t( 'band_many', '%1$s vehicles selected · up to %2$s' );
		const limit = max || parseInt( band.getAttribute( 'data-max' ), 10 ) || 3;
		band.setAttribute( 'data-count', String( count ) );
		band.setAttribute( 'data-max', String( limit ) );
		$( band ).find( '[data-rvs-band-count]' ).text( format.replace( '%1$s', count ).replace( '%2$s', limit ) );
		$( band ).find( '[data-rvs-band-names]' ).text( items.map( function ( item ) {
			return item.title;
		} ).join( ', ' ) );
	}

	/* Wiring ---------------------------------------------------------------- */

	function init( $root ) {
		if ( $root.data( 'rvsReady' ) ) {
			return;
		}
		$root.data( 'rvsReady', true );
		const state = stateOf( $root );

		$root.on( 'change', '[data-rvs-filters] input[type="checkbox"]', function () {
			reload( $root, 1 );
		} );
		$root.on( 'input', '[data-rvs-filters] input[type="number"]', function () {
			clearTimeout( state.timer );
			state.timer = setTimeout( function () {
				reload( $root, 1 );
			}, 500 );
		} );
		$root.on( 'submit', '[data-rvs-filters]', function ( e ) {
			e.preventDefault();
			reload( $root, 1 );
		} );
		$root.on( 'change', '[data-rvs-sort]', function () {
			reload( $root, 1 );
		} );
		$root.on( 'click', '[data-rvs-clear]', function ( e ) {
			e.preventDefault();
			clearFilters( $root );
		} );
		$root.on( 'click', '[data-rvs-chip]', function ( e ) {
			e.preventDefault();
			clearChip( $root, String( $( this ).data( 'name' ) ), String( $( this ).data( 'value' ) ) );
		} );
		$root.on( 'click', '[data-rvs-view]', function () {
			const view = $( this ).data( 'rvsView' );
			if ( view === 'grid' || view === 'list' ) {
				applyView( $root, view );
			}
		} );
		$root.on( 'click', '[data-rvs-page]', function ( e ) {
			e.preventDefault();
			reload( $root, parseInt( $( this ).data( 'rvsPage' ), 10 ) || 1 );
			const top = $root.find( '.rvs-results__main' ).get( 0 );
			if ( top && top.scrollIntoView ) {
				top.scrollIntoView( { block: 'start' } );
			}
		} );
		// "Change" scrolls to a search strip on the same page instead of leaving.
		$root.on( 'click', '[data-rvs-change]', function ( e ) {
			const strip = document.querySelector( '[data-rvs-search]' );
			if ( ! strip ) {
				return;
			}
			e.preventDefault();
			closeDrawer( $root );
			if ( strip.scrollIntoView ) {
				strip.scrollIntoView( { block: 'start' } );
			}
			const field = strip.querySelector( 'select, input:not([type="hidden"])' );
			if ( field ) {
				field.focus();
			}
		} );

		$root.on( 'click', '[data-rvs-drawer-open]', function () {
			openDrawer( $root, this );
		} );
		$root.on( 'click', '[data-rvs-drawer-close], [data-rvs-drawer-apply]', function () {
			closeDrawer( $root );
		} );
		fitFilters( $root );
		$( window ).on( 'resize', function () {
			fitFilters( $root );
		} );
		// A tab that opens, or a sidebar that folds away, changes the column
		// without a window resize.
		if ( window.ResizeObserver ) {
			new window.ResizeObserver( function () {
				fitFilters( $root );
			} ).observe( $root.get( 0 ) );
		}
	}

	$( function () {
		$( '[data-rvs-results]' ).each( function () {
			init( $( this ) );
		} );
	} );

	// `pageshow` comes after the browser has restored the form fields. A page it
	// kept whole (persisted) still has its filtered list; a change already
	// being answered needs no second request.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			return;
		}
		$( '[data-rvs-results]' ).each( function () {
			const $root = $( this );
			const state = stateOf( $root );
			if ( ! state.loading && ! state.asked && filledByBrowser( $root ) ) {
				reload( $root, 1 );
			}
		} );
	} );

	$( document ).on( 'mhm-rentiva:compare-changed', function ( event, data ) {
		if ( ! data || ! Array.isArray( data.items ) ) {
			return;
		}
		document.querySelectorAll( '[data-rvs-compare-band]' ).forEach( function ( band ) {
			renderBand( band, data.items, data.max );
		} );
	} );
}( jQuery ) );

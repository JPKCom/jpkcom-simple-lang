/**
 * Translation links meta box.
 *
 * Plain browser JavaScript, no dependencies. Does three things the server cannot:
 * remembers which links were deselected (the block editor keeps the same form
 * across several saves), searches posts by title on sites with many posts, and
 * shows the stored links again after the block editor has saved.
 *
 * @package JPKCom_Simple_Lang
 * @since   1.4.0
 */

( function () {
	'use strict';

	var box = document.getElementById( 'jpkcom-simplelang-translation-box' );

	if ( ! box || ! window.ajaxurl ) {
		return;
	}

	var selected = selectedValues();
	var changes  = 0;
	var searches = 0;
	var initial  = null;
	var timer;

	function getSelect() {
		return document.getElementById( 'jpkcom_simplelang_translations' );
	}

	function getField( name ) {
		return box.querySelector( '[name="jpkcom_simplelang_translations_' + name + '"]' );
	}

	function selectedValues() {
		var select = document.getElementById( 'jpkcom_simplelang_translations' );

		return select ? Array.from( select.selectedOptions, function ( option ) {
			return option.value;
		} ) : [];
	}

	/**
	 * Ask the server for options (with a search term) or the whole box (without).
	 *
	 * @param {string} search Search term or ''.
	 * @return {Promise<string>} HTML.
	 */
	function request( search ) {
		var body = new FormData();

		body.append( 'action', 'jpkcom_simplelang_translation_box' );
		body.append( 'nonce', getField( 'nonce' ).value );
		body.append( 'post_id', box.getAttribute( 'data-post' ) );
		body.append( 'search', search );

		return window.fetch( window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success ) {
					throw new Error( 'refused' );
				}

				return answer.data.html;
			} );
	}

	/**
	 * Replace the options without losing the current selection.
	 *
	 * @param {string} html Option groups.
	 * @return {void}
	 */
	function setOptions( html ) {
		var select = getSelect();
		var kept   = Array.from( select.selectedOptions );

		select.innerHTML = html;

		// The markup carries the selection of the moment it was rendered.
		Array.from( select.options ).forEach( function ( option ) {
			option.selected = false;
		} );

		kept.reverse().forEach( function ( option ) {
			var existing = Array.from( select.options ).find( function ( candidate ) {
				return candidate.value === option.value;
			} );

			if ( existing ) {
				existing.selected = true;
				existing.disabled = option.disabled;
			} else {
				select.prepend( option );
				option.selected = true;
			}
		} );
	}

	function setStatus( key ) {
		var status = box.querySelector( '[role="status"]' );

		if ( status ) {
			status.textContent = key ? status.getAttribute( 'data-' + key ) : '';
		}
	}

	function search( term ) {
		var current = ++searches;

		if ( null === initial ) {
			initial = getSelect().innerHTML;
		}

		if ( '' === term ) {
			setOptions( initial );
			setStatus( 'initial' );
			return;
		}

		request( term ).then( function ( html ) {
			if ( current !== searches ) {
				return;
			}

			setOptions( html );
			setStatus( '' === html ? 'empty' : '' );
		} ).catch( function () {
			if ( current === searches ) {
				setStatus( 'failed' );
			}
		} );
	}

	box.addEventListener( 'change', function ( event ) {
		if ( event.target !== getSelect() ) {
			return;
		}

		var now     = selectedValues();
		var field   = getField( 'removed' );
		var removed = field.value ? field.value.split( ',' ) : [];

		selected.forEach( function ( value ) {
			if ( ! now.includes( value ) && ! removed.includes( value ) ) {
				removed.push( value );
			}
		} );

		field.value = removed.filter( function ( value ) {
			return ! now.includes( value );
		} ).join( ',' );

		selected = now;
		changes++;
	} );

	box.addEventListener( 'input', function ( event ) {
		if ( 'jpkcom_simplelang_translations_search' !== event.target.id ) {
			return;
		}

		window.clearTimeout( timer );
		timer = window.setTimeout( search, 300, event.target.value.trim() );
	} );

	// Enter in the search field would submit the classic editor's form.
	box.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key && 'jpkcom_simplelang_translations_search' === event.target.id ) {
			event.preventDefault();
		}
	} );

	var editor = window.wp && window.wp.data && window.wp.data.select( 'core/edit-post' );

	if ( ! editor || ! editor.isSavingMetaBoxes ) {
		return;
	}

	var wasSaving     = false;
	var changesAtSave = 0;

	window.wp.data.subscribe( function () {
		var isSaving = editor.isSavingMetaBoxes();

		if ( isSaving === wasSaving ) {
			return;
		}

		wasSaving = isSaving;

		if ( isSaving ) {
			changesAtSave = changes;
			return;
		}

		request( '' ).then( function ( html ) {
			// Changed again in the meantime: the next save brings it up to date.
			if ( changes !== changesAtSave || editor.isSavingMetaBoxes() ) {
				return;
			}

			window.clearTimeout( timer );
			searches++;
			initial       = null;
			box.innerHTML = html;
			selected      = selectedValues();
		} ).catch( function () {} );
	} );
} )();

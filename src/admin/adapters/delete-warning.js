/* global URL */

/**
 * Warn before permanently deleting media that is in use.
 *
 * Runs a usage check in front of each core "Delete permanently" path, then
 * hands back to core, which still shows its own confirmation. Nothing in
 * core's delete logic is replaced. If the usage lookup fails, the delete
 * carries on as normal rather than being blocked.
 */

import { fetchAttachmentUsage } from '../api';
import { formatUsageWarning } from '../utils/usageWarning';

const WRAPPED = Symbol( 'mediaManagerUsageWarning' );
const BYPASS_ATTR = 'data-media-manager-usage-checked';

/**
 * Ask the user to confirm when any of the attachments are in use.
 *
 * @param {number[]} ids Attachment IDs about to be deleted.
 * @return {Promise<boolean>} Whether to go ahead (true when not in use).
 */
export async function confirmDeleteIfInUse( ids ) {
	const list = ( ids || [] ).map( Number ).filter( ( id ) => id > 0 );
	if ( ! list.length ) {
		return true;
	}

	let usage;
	try {
		usage = await fetchAttachmentUsage( list );
	} catch ( _error ) {
		return true;
	}

	const message = formatUsageWarning( usage, list );
	return message ? window.confirm( message ) : true;
}

/**
 * Attachment details (media modal and grid): "Delete permanently" link.
 *
 * @param {Object} media wp.media.
 * @return {void}
 */
function wrapDetailsDelete( media ) {
	const proto = media?.view?.Attachment?.Details?.prototype;
	if ( ! proto?.deleteAttachment || proto.deleteAttachment[ WRAPPED ] ) {
		return;
	}

	const original = proto.deleteAttachment;
	const wrapped = function ( event, ...rest ) {
		event?.preventDefault?.();
		const id = Number( this.model?.get?.( 'id' ) );
		confirmDeleteIfInUse( [ id ] ).then( ( ok ) => {
			if ( ok ) {
				original.call( this, event, ...rest );
			}
		} );
	};
	wrapped[ WRAPPED ] = true;
	proto.deleteAttachment = wrapped;
}

/**
 * Media grid bulk select: "Delete permanently" buttons.
 *
 * DeleteSelectedPermanentlyButton extends DeleteSelectedButton, so one wrap covers both.
 *
 * @param {Object} media wp.media.
 * @return {void}
 */
function wrapBulkDelete( media ) {
	const Button = media?.view?.DeleteSelectedButton;
	const proto = Button?.prototype;
	if ( ! proto?.click || proto.click[ WRAPPED ] ) {
		return;
	}

	const original = proto.click;
	const wrapped = function ( event, ...rest ) {
		const Permanent = media.view.DeleteSelectedPermanentlyButton;
		const isPermanent =
			( Permanent && this instanceof Permanent ) ||
			! media.view.settings?.mediaTrash;

		if ( ! isPermanent || this.model?.get?.( 'disabled' ) ) {
			return original.call( this, event, ...rest );
		}

		event?.preventDefault?.();
		const selection = this.controller?.state?.()?.get?.( 'selection' );
		const ids = selection
			? selection.map( ( model ) => Number( model.get( 'id' ) ) )
			: [];

		confirmDeleteIfInUse( ids ).then( ( ok ) => {
			if ( ok ) {
				original.call( this, event, ...rest );
			}
		} );
	};
	wrapped[ WRAPPED ] = true;
	proto.click = wrapped;
}

/**
 * Attachment ID from a list-table / edit-screen "Delete permanently" link.
 *
 * @param {HTMLAnchorElement} link Link.
 * @return {number} Attachment ID, or 0 when not a permanent delete link.
 */
export function deleteLinkAttachmentId( link ) {
	try {
		const url = new URL( link.href, window.location.href );
		if ( url.searchParams.get( 'action' ) !== 'delete' ) {
			return 0;
		}
		return Number( url.searchParams.get( 'post' ) ) || 0;
	} catch ( _error ) {
		return 0;
	}
}

/**
 * IDs to check for a click, or null when the click isn't a permanent media delete.
 *
 * @param {Element} target Clicked element (link or bulk action button).
 * @return {number[]|null} Attachment IDs.
 */
function idsForClick( target ) {
	if ( target.matches( 'a.submitdelete' ) ) {
		const id = deleteLinkAttachmentId( target );
		return id ? [ id ] : null;
	}

	// List-mode bulk actions: core's #doaction handler reads both selects.
	const selects = [
		...document.querySelectorAll(
			'select[name="action"], select[name="action2"]'
		),
	];
	if ( ! selects.some( ( select ) => select.value === 'delete' ) ) {
		return null;
	}

	const ids = [
		...document.querySelectorAll( 'input[name="media[]"]:checked' ),
	].map( ( input ) => Number( input.value ) );
	return ids.length ? ids : null;
}

/**
 * List table and attachment edit screen: links and bulk "Delete permanently".
 *
 * A capture listener checks usage first, then replays the click so core's
 * own handlers (showNotice.warn) and the navigation/submit run unchanged.
 *
 * @return {void}
 */
function bindScreenDeletes() {
	const body = document.body;
	if (
		! body ||
		! (
			body.classList.contains( 'upload-php' ) ||
			body.classList.contains( 'post-type-attachment' )
		)
	) {
		return;
	}

	document.addEventListener(
		'click',
		( event ) => {
			const target = event.target?.closest?.(
				'a.submitdelete, #doaction, #doaction2'
			);
			if ( ! target ) {
				return;
			}
			if ( target.hasAttribute( BYPASS_ATTR ) ) {
				target.removeAttribute( BYPASS_ATTR );
				return;
			}

			const ids = idsForClick( target );
			if ( ! ids ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			confirmDeleteIfInUse( ids ).then( ( ok ) => {
				if ( ok ) {
					target.setAttribute( BYPASS_ATTR, '1' );
					target.click();
				}
			} );
		},
		true
	);
}

/**
 * Install the in-use warnings once.
 *
 * @return {void}
 */
export function installDeleteWarnings() {
	if ( installDeleteWarnings.done ) {
		return;
	}
	installDeleteWarnings.done = true;

	wrapDetailsDelete( window.wp?.media );
	wrapBulkDelete( window.wp?.media );
	bindScreenDeletes();
}

/**
 * Build the "this file is in use" text shown before a permanent delete.
 */

import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';

const MAX_LINES = 5;

/**
 * Describe one use, e.g. 'Featured image of “Home” (Page)'.
 *
 * @param {Object} use Use from the usage endpoint.
 * @return {string} Line text.
 */
export function describeUse( use ) {
	if ( use.type === 'setting' || ! use.post_id ) {
		return decodeEntities( use.label || use.title || '' );
	}

	const title =
		decodeEntities( use.title || '' ) || __( '(no title)', 'media-manager' );
	const postType = decodeEntities( use.post_type || '' );
	const type = use.trashed
		? /* translators: %s: post type, e.g. Page. */
		  sprintf( __( '%s, in the Trash', 'media-manager' ), postType )
		: postType;

	switch ( use.type ) {
		case 'featured':
			/* translators: 1: post title, 2: post type, e.g. Page. */
			return sprintf( __( 'Featured image of “%1$s” (%2$s)', 'media-manager' ), title, type );
		case 'gallery':
			/* translators: 1: product title, 2: post type, e.g. Product. */
			return sprintf( __( 'Product gallery of “%1$s” (%2$s)', 'media-manager' ), title, type );
		case 'content':
			/* translators: 1: post title, 2: post type, e.g. Page. */
			return sprintf( __( 'Content of “%1$s” (%2$s)', 'media-manager' ), title, type );
		case 'field':
			/* translators: 1: post title, 2: post type, e.g. Page. */
			return sprintf( __( 'Custom field of “%1$s” (%2$s)', 'media-manager' ), title, type );
		default:
			return type ? `${ title } (${ type })` : title;
	}
}

/**
 * Bullet lines for one attachment's uses, capped, with hidden uses counted.
 *
 * @param {Array} uses Uses.
 * @return {string[]} Lines.
 */
function useLines( uses ) {
	const visible = uses.filter( ( use ) => ! use.hidden );
	const hidden = uses.length - visible.length;
	const lines = visible.slice( 0, MAX_LINES ).map( describeUse );

	if ( visible.length > MAX_LINES ) {
		lines.push(
			sprintf(
				/* translators: %d: number of further places. */
				_n( 'and %d more place', 'and %d more places', visible.length - MAX_LINES, 'media-manager' ),
				visible.length - MAX_LINES
			)
		);
	}
	if ( hidden > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of items the user can't view. */
				_n( '%d item you can’t view', '%d items you can’t view', hidden, 'media-manager' ),
				hidden
			)
		);
	}

	return lines.map( ( line ) => `• ${ line }` );
}

/**
 * Warning text for a delete, or null when none of the files are in use.
 *
 * @param {Object<string, { title: string, uses: Array }>} usage Usage keyed by attachment ID.
 * @param {number[]}                                        ids   Attachment IDs being deleted.
 * @return {string|null} Message for window.confirm().
 */
export function formatUsageWarning( usage, ids ) {
	const inUse = ( ids || [] )
		.map( ( id ) => ( { id, item: usage?.[ String( id ) ] } ) )
		.filter( ( { item } ) => item?.uses?.length );

	if ( ! inUse.length ) {
		return null;
	}

	const footer = __(
		'Deleting it permanently will leave a missing image or file in those places. Delete anyway?',
		'media-manager'
	);

	if ( ( ids || [] ).length === 1 ) {
		const { id, item } = inUse[ 0 ];
		const name =
			decodeEntities( item.title || '' ) ||
			/* translators: %d: attachment ID. */
			sprintf( __( 'File #%d', 'media-manager' ), id );

		return [
			/* translators: %s: file title. */
			sprintf( __( '“%s” is used in:', 'media-manager' ), name ),
			...useLines( item.uses ),
			'',
			footer,
		].join( '\n' );
	}

	const fileLines = inUse.slice( 0, MAX_LINES ).map( ( { id, item } ) => {
		const name =
			decodeEntities( item.title || '' ) ||
			/* translators: %d: attachment ID. */
			sprintf( __( 'File #%d', 'media-manager' ), id );
		return `• ${ sprintf(
			/* translators: 1: file title, 2: number of places. */
			_n( '“%1$s” (used in %2$d place)', '“%1$s” (used in %2$d places)', item.uses.length, 'media-manager' ),
			name,
			item.uses.length
		) }`;
	} );
	if ( inUse.length > MAX_LINES ) {
		fileLines.push(
			`• ${ sprintf(
				/* translators: %d: number of further files. */
				_n( 'and %d more file', 'and %d more files', inUse.length - MAX_LINES, 'media-manager' ),
				inUse.length - MAX_LINES
			) }`
		);
	}

	return [
		sprintf(
			/* translators: %d: number of selected files that are in use. */
			_n(
				'%d of the selected files is in use:',
				'%d of the selected files are in use:',
				inUse.length,
				'media-manager'
			),
			inUse.length
		),
		...fileLines,
		'',
		__(
			'Deleting them permanently will leave missing images or files in those places. Delete anyway?',
			'media-manager'
		),
	].join( '\n' );
}

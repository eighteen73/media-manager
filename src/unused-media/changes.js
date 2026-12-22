/**
 * What can be done to files: the request, how to undo it, and what to say afterwards.
 */

import { __, _n, sprintf } from '@wordpress/i18n';

import { binFiles, deleteFiles, keepFiles, restoreFiles } from './api';
import { describeRefused } from './describeRefused';

export const CHANGES = {
	bin: { request: binFiles, undo: 'restore' },
	restore: { request: restoreFiles },
	delete: { request: deleteFiles },
	keep: { request: ( ids ) => keepFiles( ids, true ), undo: 'stop-keeping' },
	'stop-keeping': { request: ( ids ) => keepFiles( ids, false ) },
};

/**
 * What was done, in words.
 *
 * @param {string} action Key of CHANGES.
 * @param {number} count  Number of files.
 * @return {string} Text.
 */
function describeDone( action, count ) {
	const text = {
		/* translators: %s: number of files. */
		bin: _n(
			'%s file moved to the bin.',
			'%s files moved to the bin.',
			count,
			'media-manager'
		),
		/* translators: %s: number of files. */
		restore: _n(
			'%s file restored.',
			'%s files restored.',
			count,
			'media-manager'
		),
		/* translators: %s: number of files. */
		delete: _n(
			'%s file permanently deleted.',
			'%s files permanently deleted.',
			count,
			'media-manager'
		),
		/* translators: %s: number of files. */
		keep: _n(
			'%s file kept. It won’t be listed as unused again.',
			'%s files kept. They won’t be listed as unused again.',
			count,
			'media-manager'
		),
		/* translators: %s: number of files. */
		'stop-keeping': _n(
			'%s file is no longer kept.',
			'%s files are no longer kept.',
			count,
			'media-manager'
		),
	}[ action ];

	return sprintf( text, count.toLocaleString() );
}

/**
 * Message to show after a change.
 *
 * @param {string} action Key of CHANGES.
 * @param {Object} result Result from runChange().
 * @return {?Object} Message, with the action and IDs that undo it. Null if there's nothing to say.
 */
export function messageAfter( action, { done, refused, error } ) {
	const lines = [
		done.length > 0 && describeDone( action, done.length ),
		refused.length > 0 && describeRefused( refused ),
		error?.message,
	].filter( Boolean );
	if ( ! lines.length ) {
		return null;
	}

	const { undo } = CHANGES[ action ];
	return {
		content: lines.join( ' ' ),
		isError: refused.length > 0 || !! error,
		undo: undo && done.length ? { action: undo, ids: done } : null,
	};
}

/**
 * A dialog lists refused files itself, so the message after it only says what was done.
 *
 * @param {Object} result Result from runChange().
 * @return {Object} Result.
 */
export const withoutProblems = ( result ) => ( {
	...result,
	refused: [],
	error: null,
} );

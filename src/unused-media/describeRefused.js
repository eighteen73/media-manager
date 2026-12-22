import { __, sprintf } from '@wordpress/i18n';

const MAX = 3;

/**
 * Why some files weren't changed, short enough for a message.
 *
 * @param {Object[]} refused Files with a title and reason.
 * @return {string} Text.
 */
export function describeRefused( refused ) {
	const lines = refused
		.slice( 0, MAX )
		.map( ( { title, reason } ) => `${ title }: ${ reason }` );
	if ( refused.length > MAX ) {
		lines.push(
			sprintf(
				/* translators: %d: number of files. */
				__( 'And %d more.', 'media-manager' ),
				refused.length - MAX
			)
		);
	}

	return lines.join( ' ' );
}

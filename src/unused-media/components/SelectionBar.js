import { speak } from '@wordpress/a11y';
import { Button } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Offers to select every matching file, once the whole page is selected.
 *
 * @param {Object}  props           Props.
 * @param {Object}  props.selected  From useSelection().
 * @param {?number} props.total     Files that would be selected, if known.
 * @return {JSX.Element} Bar.
 */
export default function SelectionBar( { selected, total } ) {
	const { selection, isAll, extend, clear } = selected;
	let text = sprintf(
		/* translators: %s: number of files. */
		__( 'All %s files on this page are selected.', 'media-manager' ),
		selection.length.toLocaleString()
	);
	if ( isAll ) {
		text = total
			? sprintf(
					/* translators: %s: number of files. */
					__( 'All %s matching files are selected.', 'media-manager' ),
					total.toLocaleString()
			  )
			: __( 'All matching files are selected.', 'media-manager' );
	}

	useEffect( () => speak( text ), [ text ] );

	return (
		<div className="media-manager-unused__summary media-manager-unused__selection">
			<span>{ text }</span>
			{ /* One button, so keyboard focus stays on it when it changes. */ }
			<Button variant="link" onClick={ isAll ? clear : extend }>
				{ isAll && __( 'Clear selection', 'media-manager' ) }
				{ ! isAll &&
					( total
						? sprintf(
								/* translators: %s: number of files. */
								__(
									'Select all %s matching files',
									'media-manager'
								),
								total.toLocaleString()
						  )
						: __( 'Select all matching files', 'media-manager' ) ) }
			</Button>
		</div>
	);
}

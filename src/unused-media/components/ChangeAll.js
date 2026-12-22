import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import ConfirmChange from './ConfirmChange';

/**
 * Changes every file matching the filters, not just those on the page.
 *
 * The files are looked up once, when this opens, so it only changes what it counted.
 *
 * @param {Object}      props          Props.
 * @param {string}      props.title    Title.
 * @param {Function}    [props.load]   Looks up the files. Returns ids, entries and size.
 * @param {number[]}    [props.ids]    Attachment IDs, instead of looking them up.
 * @param {string}      [props.scope]  The filters, in words.
 * @param {Function}    props.onClose  Close it.
 * @param {JSX.Element} props.children What will happen.
 * @return {JSX.Element} Modal.
 */
export default function ChangeAll( {
	title,
	load,
	ids,
	scope,
	onClose,
	children,
	...change
} ) {
	const [ matching, setMatching ] = useState( ids ? { ids } : null );
	const [ error, setError ] = useState( '' );
	const [ isBusy, setIsBusy ] = useState( false );

	useEffect( () => {
		let isCurrent = true;
		if ( load ) {
			load().then(
				( response ) => isCurrent && setMatching( response ),
				( reason ) => isCurrent && setError( reason.message )
			);
		}
		return () => {
			isCurrent = false;
		};
		// Only when it opens: the files mustn't change after they've been counted.
	}, [] );

	const count = matching?.ids.length ?? 0;

	return (
		<Modal
			title={ title }
			size="medium"
			onRequestClose={ onClose }
			isDismissible={ ! isBusy }
			shouldCloseOnEsc={ ! isBusy }
			shouldCloseOnClickOutside={ ! isBusy }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! matching && ! error && (
				<p role="status">
					<Spinner />
					{ __( 'Counting files…', 'media-manager' ) }
				</p>
			) }
			{ matching && ! count && (
				<p>{ __( 'There’s nothing to change.', 'media-manager' ) }</p>
			) }
			{ count > 0 && (
				<ConfirmChange
					{ ...change }
					ids={ matching.ids }
					closeModal={ onClose }
					onBusy={ setIsBusy }
				>
					<p>
						<strong>
							{ sprintf(
								/* translators: %s: number of files. */
								_n(
									'%s file',
									'%s files',
									count,
									'media-manager'
								),
								count.toLocaleString()
							) }
							{ matching.size &&
								sprintf(
									/* translators: %s: size, e.g. 1.2 GB. Follows "12 files". */
									__( ', about %s', 'media-manager' ),
									matching.size
								) }
						</strong>
						{ scope && (
							<>
								<br />
								{ scope }
							</>
						) }
					</p>
					{ matching.entries > count && (
						<p>
							{ sprintf(
								/* translators: %s: number of library entries. */
								__(
									'Some are in the library more than once, for example once per language, so this covers %s entries.',
									'media-manager'
								),
								matching.entries.toLocaleString()
							) }
						</p>
					) }
					{ children }
				</ConfirmChange>
			) }
			{ ( error || ( matching && ! count ) ) && (
				<div className="media-manager-unused__buttons">
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ onClose }
					>
						{ __( 'Close', 'media-manager' ) }
					</Button>
				</div>
			) }
		</Modal>
	);
}

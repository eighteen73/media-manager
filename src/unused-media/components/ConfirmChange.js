import { Button, Notice } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { runChange } from '../runChange';

/**
 * More files than this can take a while, so show progress and a way to stop.
 */
const MANY = 100;

/**
 * Most refused files listed.
 */
const MAX_REFUSED = 100;

/**
 * Asks before changing files, shows progress, then lists any that were left alone and why.
 *
 * @param {Object}      props               Props.
 * @param {Object[]}    [props.items]       Files, as DataViews passes them.
 * @param {number[]}    [props.ids]         Attachment IDs, instead of items.
 * @param {Function}    props.closeModal    Close the modal.
 * @param {Function}    props.change        Makes the change, given attachment IDs.
 * @param {string}      props.confirmLabel  Button label.
 * @param {boolean}     props.isDestructive Whether it can't be undone.
 * @param {boolean}     props.autoStart     Start without asking, e.g. to undo something.
 * @param {Function}    props.onBusy        Called with whether it's working.
 * @param {Function}    props.onDone        Called with the result once the modal has closed.
 * @param {JSX.Element} props.children      What will happen.
 * @return {JSX.Element} Modal content.
 */
export default function ConfirmChange( {
	items,
	ids,
	closeModal,
	change,
	confirmLabel,
	isDestructive = false,
	autoStart = false,
	onBusy,
	onDone,
	children,
} ) {
	const [ result, setResult ] = useState( () => ( {
		done: [],
		refused: [],
		left: ids ?? items.map( ( { id } ) => id ),
		error: null,
	} ) );
	const [ total ] = useState( result.left.length );
	const [ isBusy, setIsBusy ] = useState( false );
	const [ isStopping, setIsStopping ] = useState( false );
	const [ isFinished, setIsFinished ] = useState( false );
	const isOpen = useRef( true );
	const isStopped = useRef( false );
	const latest = useRef( {} );
	latest.current = { result, isBusy, onDone };

	const changed = total - result.left.length;

	// Reloading the list removes the rows, and this modal with them, so wait until it closes.
	useEffect( () => {
		isOpen.current = true;
		return () => {
			isOpen.current = false;
			const { result: last, isBusy: isWorking } = latest.current;
			if ( ! isWorking && last.done.length + last.refused.length ) {
				latest.current.onDone( last );
			}
		};
	}, [] );

	useEffect( () => {
		onBusy?.( isBusy );
		if ( ! isBusy ) {
			return undefined;
		}
		const warn = ( event ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ isBusy, onBusy ] );

	const start = useCallback( async () => {
		const before = latest.current.result;
		const add = ( { done, refused, ...rest } ) => ( {
			...before,
			...rest,
			done: [ ...before.done, ...done ],
			refused: [ ...before.refused, ...refused ],
		} );

		isStopped.current = false;
		setIsBusy( true );
		setResult( { ...before, error: null } );
		const outcome = add(
			await runChange( before.left, change, {
				// Closing it stops it too.
				shouldStop: () => isStopped.current || ! isOpen.current,
				onProgress: ( progress ) =>
					isOpen.current && setResult( add( progress ) ),
			} )
		);

		if ( ! isOpen.current ) {
			latest.current.onDone( outcome );
			return;
		}

		latest.current = { ...latest.current, result: outcome, isBusy: false };
		setResult( outcome );
		setIsBusy( false );
		setIsStopping( false );
		if ( outcome.error ) {
			return;
		}
		if ( outcome.refused.length || outcome.left.length ) {
			setIsFinished( true );
		} else {
			closeModal();
		}
	}, [ change, closeModal ] );

	const hasStarted = useRef( false );
	useEffect( () => {
		if ( autoStart && ! hasStarted.current ) {
			hasStarted.current = true;
			start();
		}
	}, [ autoStart, start ] );

	if ( isFinished ) {
		return (
			<Outcome result={ result } closeModal={ closeModal } />
		);
	}

	const hasProgress = total > MANY && ( isBusy || changed > 0 );

	return (
		<>
			{ result.error && (
				<Notice status="error" isDismissible={ false }>
					{ result.error.message }
				</Notice>
			) }
			{ items && (
				<p>
					{ items.length === 1
						? items[ 0 ].title || items[ 0 ].filename
						: sprintf(
								/* translators: %d: number of files. */
								_n(
									'%d file selected.',
									'%d files selected.',
									items.length,
									'media-manager'
								),
								items.length
						  ) }
				</p>
			) }
			{ ! hasProgress && children }
			{ hasProgress && (
				<div className="media-manager-unused__progress">
					<label htmlFor="media-manager-change-progress">
						{ sprintf(
							/* translators: 1: number of files dealt with, 2: total number of files. */
							__( '%1$s of %2$s files', 'media-manager' ),
							changed.toLocaleString(),
							total.toLocaleString()
						) }
					</label>
					<progress
						id="media-manager-change-progress"
						max={ total }
						// Moves by itself until the first step is finished.
						value={ changed || undefined }
					/>
					{ isBusy && (
						<p role="status">
							{ isStopping
								? __(
										'Stopping once this step is finished.',
										'media-manager'
								  )
								: __(
										'Keep this page open until it finishes. If you stop, the rest stay as they are.',
										'media-manager'
								  ) }
						</p>
					) }
				</div>
			) }
			{ isBusy && ! hasProgress && (
				<p role="status">
					{ __(
						'Working… This can take a few seconds.',
						'media-manager'
					) }
				</p>
			) }
			<div className="media-manager-unused__buttons">
				{ isBusy && hasProgress ? (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ isStopping }
						accessibleWhenDisabled
						onClick={ () => {
							isStopped.current = true;
							setIsStopping( true );
						} }
					>
						{ __( 'Stop', 'media-manager' ) }
					</Button>
				) : (
					<>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ closeModal }
						>
							{ changed
								? __( 'Close', 'media-manager' )
								: __( 'Cancel', 'media-manager' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isDestructive={ isDestructive }
							isBusy={ isBusy }
							disabled={ isBusy }
							accessibleWhenDisabled
							onClick={ start }
						>
							{ changed
								? __( 'Carry on', 'media-manager' )
								: confirmLabel }
						</Button>
					</>
				) }
			</div>
		</>
	);
}

/**
 * What happened, when it wasn't simply everything.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.result     Result from runChange().
 * @param {Function} props.closeModal Close the modal.
 * @return {JSX.Element} Modal content.
 */
function Outcome( { result: { done, refused, left }, closeModal } ) {
	const summary = [
		sprintf(
			/* translators: 1: number of files changed, 2: number of files that weren't. */
			__( 'Done: %1$s. Left alone: %2$s.', 'media-manager' ),
			done.length.toLocaleString(),
			refused.length.toLocaleString()
		),
	];
	if ( left.length ) {
		summary.push(
			sprintf(
				/* translators: %s: number of files. */
				__( 'Not reached before you stopped: %s.', 'media-manager' ),
				left.length.toLocaleString()
			)
		);
	}

	return (
		<>
			<Notice status="warning" isDismissible={ false }>
				{ summary.join( ' ' ) }
			</Notice>
			{ refused.length > 0 && (
				<ul className="media-manager-unused__refused">
					{ refused
						.slice( 0, MAX_REFUSED )
						.map( ( { id, title, reason } ) => (
							<li key={ id }>
								<strong>{ title }</strong> { reason }
							</li>
						) ) }
					{ refused.length > MAX_REFUSED && (
						<li>
							{ sprintf(
								/* translators: %s: number of files. */
								__( 'And %s more.', 'media-manager' ),
								(
									refused.length - MAX_REFUSED
								).toLocaleString()
							) }
						</li>
					) }
				</ul>
			) }
			<div className="media-manager-unused__buttons">
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ closeModal }
				>
					{ __( 'Close', 'media-manager' ) }
				</Button>
			</div>
		</>
	);
}

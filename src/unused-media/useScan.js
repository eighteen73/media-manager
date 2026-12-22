/**
 * Runs a scan from the browser, a few seconds per request.
 */

import { speak } from '@wordpress/a11y';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { continueScan, startScan } from './api';

/**
 * Follow and control the scan.
 *
 * A running scan carries on for as long as the page is open, including one that
 * was started earlier or by someone else. The server lets one request work on it
 * at a time.
 *
 * @param {Object} initial Scan state when the page loaded.
 * @return {{ scan: Object, error: ?Object, isStarting: boolean, start: Function, resume: Function }} Scan and controls.
 */
export default function useScan( initial ) {
	const [ scan, setScan ] = useState( initial );
	const [ error, setError ] = useState( null );
	const [ isStarting, setIsStarting ] = useState( false );

	useEffect( () => {
		if ( scan.status !== 'running' || error ) {
			return undefined;
		}

		let isCurrent = true;
		continueScan().then(
			( next ) => {
				if ( ! isCurrent ) {
					return;
				}
				if ( next.status === 'complete' ) {
					speak( __( 'Scan finished.', 'media-manager' ) );
				}
				// Sets off the next step while it's still running.
				setScan( next );
			},
			( reason ) => {
				if ( isCurrent ) {
					setError( reason );
				}
			}
		);

		return () => {
			isCurrent = false;
		};
	}, [ scan, error ] );

	const start = useCallback( async ( restart = false ) => {
		setIsStarting( true );
		try {
			setScan( await startScan( restart ) );
			setError( null );
		} catch ( reason ) {
			if ( reason?.code === 'media_manager_scan_running' ) {
				// Someone else started one: follow it instead.
				setScan( ( current ) => ( { ...current, status: 'running' } ) );
				setError( null );
			} else {
				setError( reason );
			}
		} finally {
			setIsStarting( false );
		}
	}, [] );

	const resume = useCallback( () => setError( null ), [] );

	return { scan, error, isStarting, start, resume };
}

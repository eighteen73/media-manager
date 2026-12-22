import { Button, Notice } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Scan button, progress and errors.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.scan       Scan state.
 * @param {?Object}  props.error      Why the scan stopped.
 * @param {boolean}  props.isStarting Whether a scan is being started.
 * @param {Function} props.start      Start a scan.
 * @param {Function} props.resume     Carry on after an error.
 * @return {JSX.Element} Panel.
 */
export default function ScanPanel( {
	scan,
	error,
	isStarting,
	start,
	resume,
} ) {
	const isRunning = scan.status === 'running' && ! error;
	const hasFailed = !! error || scan.status === 'failed';
	// A lost connection or a busy server leaves the scan where it was.
	const canResume =
		scan.status === 'running' &&
		!! error &&
		error.code !== 'media_manager_scan_failed';
	const { formats } = getSettings();

	return (
		<div className="media-manager-unused__scan">
			{ hasFailed && (
				<Notice
					status="error"
					isDismissible={ false }
					actions={
						canResume
							? [
									{
										label: __( 'Continue', 'media-manager' ),
										onClick: resume,
									},
							  ]
							: []
					}
				>
					{ error?.message ||
						sprintf(
							/* translators: %s: technical reason. */
							__(
								'The last scan stopped before it finished. Reason: %s',
								'media-manager'
							),
							scan.error
						) }
				</Notice>
			) }
			<div className="media-manager-unused__scan-row">
				<div className="media-manager-unused__scan-text">
					{ isRunning && (
						<>
							<label htmlFor="media-manager-scan-progress">
								{ scan.step }…
							</label>
							<progress
								id="media-manager-scan-progress"
								max={ scan.total }
								value={ scan.done }
							/>
							<p className="description">
								{ __(
									'If you leave this page, the scan pauses and carries on when you come back.',
									'media-manager'
								) }
							</p>
						</>
					) }
					{ ! isRunning && scan.finished && (
						<>
							<p>
								{ sprintf(
									/* translators: %s: date and time. */
									__( 'Last scanned: %s.', 'media-manager' ),
									dateI18n( formats.datetime, scan.finished )
								) }
							</p>
							<p className="description">
								{ __(
									'Use this list as a guide. A scan can’t see files linked from emails, search engines or other websites.',
									'media-manager'
								) }
							</p>
						</>
					) }
					{ ! isRunning && ! scan.finished && (
						<p>
							{ __(
								'A scan checks your content, custom fields, settings and theme for every file in the Media Library, then lists the files it can’t find in use. It doesn’t change or delete anything.',
								'media-manager'
							) }
						</p>
					) }
				</div>
				<Button
					variant={ scan.finished ? 'secondary' : 'primary' }
					isBusy={ isRunning || isStarting }
					disabled={ isRunning || isStarting }
					accessibleWhenDisabled
					onClick={ () => start( hasFailed ) }
				>
					{ scan.finished || hasFailed
						? __( 'Scan again', 'media-manager' )
						: __( 'Scan media', 'media-manager' ) }
				</Button>
			</div>
		</div>
	);
}

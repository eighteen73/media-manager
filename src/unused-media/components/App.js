import { TabPanel } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import useScan from '../useScan';
import FileList from './FileList';
import ScanPanel from './ScanPanel';

const KINDS = [
	{ name: 'image', label: __( 'Images', 'media-manager' ) },
	{ name: 'document', label: __( 'Documents', 'media-manager' ) },
	{ name: 'media', label: __( 'Audio and video', 'media-manager' ) },
];

/**
 * Unused Media screen.
 *
 * @param {Object} props           Props.
 * @param {Object} props.scan      Scan state when the page loaded.
 * @param {string} props.exportUrl CSV export URL, without filters.
 * @return {JSX.Element} Screen.
 */
export default function App( { scan: initialScan, exportUrl } ) {
	const scanner = useScan( initialScan );
	const [ counts, setCounts ] = useState( null );
	const { finished } = scanner.scan;

	const tabs = KINDS.map( ( { name, label } ) => ( {
		name,
		title: counts
			? sprintf(
					/* translators: 1: kind of file, e.g. Images, 2: number of unused files. */
					__( '%1$s (%2$s)', 'media-manager' ),
					label,
					( counts[ name ]?.unused?.files ?? 0 ).toLocaleString()
			  )
			: label,
	} ) );

	return (
		<>
			<ScanPanel { ...scanner } />
			{ finished && (
				<TabPanel className="media-manager-unused__tabs" tabs={ tabs }>
					{ ( { name } ) => (
						<FileList
							key={ name }
							kind={ name }
							scanned={ finished }
							counts={ counts?.[ name ] }
							onCounts={ setCounts }
							exportUrl={ exportUrl }
						/>
					) }
				</TabPanel>
			) }
		</>
	);
}

import { TabPanel } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import useScan from '../useScan';
import BinList from './BinList';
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
 * @param {number} props.binned    Number of files in the bin when the page loaded.
 * @param {string} props.exportUrl CSV export URL, without filters.
 * @return {JSX.Element} Screen.
 */
export default function App( {
	scan: initialScan,
	binned: initialBinned = 0,
	exportUrl,
} ) {
	const scanner = useScan( initialScan );
	const [ counts, setCounts ] = useState( null );
	const [ binned, setBinned ] = useState( initialBinned );
	const { finished } = scanner.scan;

	const tabs = ( finished ? KINDS : [] ).map( ( { name, label } ) => ( {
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
	if ( finished || binned ) {
		tabs.push( {
			name: 'bin',
			title: sprintf(
				/* translators: %s: number of files. */
				__( 'Bin (%s)', 'media-manager' ),
				binned.toLocaleString()
			),
		} );
	}

	return (
		<>
			<ScanPanel { ...scanner } />
			{ tabs.length > 0 && (
				<TabPanel className="media-manager-unused__tabs" tabs={ tabs }>
					{ ( { name } ) =>
						name === 'bin' ? (
							<BinList onCount={ setBinned } />
						) : (
							<FileList
								key={ name }
								kind={ name }
								scanned={ finished }
								counts={ counts?.[ name ] }
								onCounts={ setCounts }
								onBinned={ setBinned }
								exportUrl={ exportUrl }
							/>
						)
					}
				</TabPanel>
			) }
		</>
	);
}

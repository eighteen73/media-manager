import { Button, Notice, SnackbarList } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { pin, search } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

import { fetchFolders } from '../../admin/api';
import { flattenFolderOptions } from '../../admin/utils/flattenFolderOptions';
import { fetchFiles, filtersFromView, keepFiles } from '../api';
import Mentions from './Mentions';

const NO_FOLDER = -1;

const STATUSES = [
	{ value: 'unused', label: __( 'Unused', 'media-manager' ) },
	{ value: 'possible', label: __( 'Possibly used', 'media-manager' ) },
	{ value: 'protected', label: __( 'Protected', 'media-manager' ) },
	{ value: 'used', label: __( 'In use', 'media-manager' ) },
	{ value: 'unchecked', label: __( 'Not checked yet', 'media-manager' ) },
];

const PROTECTED_BY = {
	keep: __( 'Kept', 'media-manager' ),
	folder: __( 'In a protected folder', 'media-manager' ),
	private: __( 'Private', 'media-manager' ),
};

const DEFAULT_LAYOUTS = {
	table: {},
	grid: { layout: { badgeFields: [ 'status' ], previewSize: 180 } },
};

const DEFAULT_VIEW = {
	type: 'table',
	page: 1,
	perPage: 20,
	search: '',
	filters: [ { field: 'status', operator: 'is', value: 'unused' } ],
	sort: { field: 'size', direction: 'desc' },
	titleField: 'title',
	mediaField: 'thumbnail',
	descriptionField: 'filename',
	fields: [ 'status', 'size', 'uploaded', 'uploaded_to', 'folder', 'notes' ],
	layout: {},
};

/**
 * Why a file has its status, for people who can't see how it was worked out.
 *
 * @param {Object} item File.
 * @return {string} Status label.
 */
function statusLabel( item ) {
	return (
		( item.status === 'protected' && PROTECTED_BY[ item.protected_by ] ) ||
		STATUSES.find( ( { value } ) => value === item.status )?.label
	);
}

/**
 * Columns and filters.
 *
 * @param {Object[]} folders Folder filter options.
 * @return {Object[]} DataViews fields.
 */
function getFields( folders ) {
	const plain = { enableSorting: false, filterBy: false };

	return [
		{
			id: 'thumbnail',
			label: __( 'Preview', 'media-manager' ),
			...plain,
			render: ( { item } ) => (
				<img
					src={ item.thumbnail }
					alt=""
					loading="lazy"
					className={ item.is_image ? undefined : 'is-icon' }
				/>
			),
		},
		{
			id: 'title',
			label: __( 'Name', 'media-manager' ),
			enableHiding: false,
			filterBy: false,
			getValue: ( { item } ) =>
				item.title || __( '(no title)', 'media-manager' ),
		},
		{ id: 'filename', label: __( 'File', 'media-manager' ), ...plain },
		{
			id: 'status',
			label: __( 'Status', 'media-manager' ),
			elements: STATUSES,
			enableSorting: false,
			filterBy: { operators: [ 'is' ], isPrimary: true },
			render: ( { item } ) => statusLabel( item ),
		},
		{
			id: 'size',
			label: __( 'Size', 'media-manager' ),
			type: 'integer',
			filterBy: false,
			render: ( { item } ) =>
				item.size_label || __( 'Unknown', 'media-manager' ),
		},
		{
			id: 'uploaded',
			label: __( 'Uploaded', 'media-manager' ),
			filterBy: false,
			render: ( { item } ) =>
				dateI18n( getSettings().formats.date, item.uploaded ),
		},
		{
			id: 'uploaded_to',
			label: __( 'Uploaded to', 'media-manager' ),
			...plain,
			render: ( { item } ) =>
				item.parent_link ? (
					<a href={ item.parent_link }>
						{ item.uploaded_to ||
							__( '(no title)', 'media-manager' ) }
					</a>
				) : (
					item.uploaded_to
				),
		},
		{
			id: 'folder',
			label: __( 'Folder', 'media-manager' ),
			elements: folders,
			enableSorting: false,
			filterBy: folders.length
				? { operators: [ 'is' ], isPrimary: true }
				: false,
			render: ( { item } ) => item.folders.join( ', ' ),
		},
		{
			id: 'notes',
			label: __( 'Notes', 'media-manager' ),
			...plain,
			render: ( { item } ) => item.notes.join( '. ' ),
		},
	];
}

/**
 * Totals for the kind of file being shown.
 *
 * @param {Object} props        Props.
 * @param {Object} props.counts Files and size for each status.
 * @return {JSX.Element} Text.
 */
function Summary( { counts } ) {
	const unused = counts?.unused;
	const unchecked = counts?.unchecked?.files ?? 0;
	const files = unused?.files ?? 0;

	const lines = [
		sprintf(
			/* translators: %s: number of files. */
			_n(
				'%s unused file',
				'%s unused files',
				files,
				'media-manager'
			),
			files.toLocaleString()
		) +
			( unused?.size
				? sprintf(
						/* translators: %s: size, e.g. 1.2 GB. Follows "12 unused files". */
						__( ', about %s', 'media-manager' ),
						unused.size
				  )
				: '' ) +
			'.',
	];
	if ( unchecked ) {
		lines.push(
			sprintf(
				/* translators: %s: number of files. */
				_n(
					'%s file was uploaded since the last scan. Scan again to check it.',
					'%s files were uploaded since the last scan. Scan again to check them.',
					unchecked,
					'media-manager'
				),
				unchecked.toLocaleString()
			)
		);
	}

	return (
		<p className="media-manager-unused__summary">{ lines.join( ' ' ) }</p>
	);
}

/**
 * Files of one kind.
 *
 * @param {Object}   props           Props.
 * @param {string}   props.kind      image, document or media.
 * @param {string}   props.scanned   When the results shown were found.
 * @param {?Object}  props.counts    Totals for this kind.
 * @param {Function} props.onCounts  Called with the totals for every kind.
 * @param {string}   props.exportUrl CSV export URL, without filters.
 * @return {JSX.Element} List.
 */
export default function FileList( {
	kind,
	scanned,
	counts,
	onCounts,
	exportUrl,
} ) {
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ selection, setSelection ] = useState( [] );
	const [ result, setResult ] = useState( { items: [], total: 0 } );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const [ folders, setFolders ] = useState( [] );
	const [ reloads, setReloads ] = useState( 0 );

	const filters = filtersFromView( kind, view );
	const query = JSON.stringify( {
		...filters,
		page: view.page,
		per_page: view.perPage,
	} );

	useEffect( () => {
		fetchFolders( false ).then(
			( tree ) =>
				setFolders( [
					{
						value: NO_FOLDER,
						label: __( 'Not in a folder', 'media-manager' ),
					},
					...flattenFolderOptions( tree.folders ).map(
						( { id, path } ) => ( { value: id, label: path } )
					),
				] ),
			// The list still works without a folder filter.
			() => {}
		);
	}, [] );

	useEffect( () => {
		let isCurrent = true;
		setIsLoading( true );
		fetchFiles( JSON.parse( query ) ).then(
			( response ) => {
				if ( ! isCurrent ) {
					return;
				}
				const { page, per_page: perPage } = JSON.parse( query );
				const lastPage = Math.max(
					1,
					Math.ceil( response.total / perPage )
				);
				onCounts( response.counts );
				if ( page > lastPage ) {
					// Keeping the last files on a page empties it.
					setView( ( current ) => ( { ...current, page: lastPage } ) );
					return;
				}
				setResult( response );
				setLoadError( '' );
				setIsLoading( false );
			},
			( error ) => {
				if ( isCurrent ) {
					setLoadError( error.message );
					setIsLoading( false );
				}
			}
		);

		return () => {
			isCurrent = false;
		};
	}, [ query, scanned, reloads, onCounts ] );

	const keep = useCallback( async ( ids, shouldKeep ) => {
		try {
			const { updated } = await keepFiles( ids, shouldKeep );
			const content = shouldKeep
				? sprintf(
						/* translators: %d: number of files. */
						_n(
							'%d file kept. It won’t be listed as unused again.',
							'%d files kept. They won’t be listed as unused again.',
							updated.length,
							'media-manager'
						),
						updated.length
				  )
				: sprintf(
						/* translators: %d: number of files. */
						_n(
							'%d file is no longer kept.',
							'%d files are no longer kept.',
							updated.length,
							'media-manager'
						),
						updated.length
				  );
			setMessage( { content, undo: shouldKeep ? updated : null } );
			setSelection( [] );
			setReloads( ( count ) => count + 1 );
		} catch ( error ) {
			setMessage( { content: error.message, isError: true } );
		}
	}, [] );

	const fields = useMemo( () => getFields( folders ), [ folders ] );
	const actions = useMemo(
		() => [
			{
				id: 'keep',
				label: __( 'Keep', 'media-manager' ),
				icon: pin,
				isPrimary: true,
				supportsBulk: true,
				isEligible: ( item ) =>
					item.can_edit &&
					[ 'unused', 'possible', 'unchecked' ].includes(
						item.status
					),
				callback: ( items ) =>
					keep(
						items.map( ( { id } ) => id ),
						true
					),
			},
			{
				id: 'stop-keeping',
				label: __( 'Stop keeping', 'media-manager' ),
				supportsBulk: true,
				isEligible: ( item ) =>
					item.can_edit &&
					item.status === 'protected' &&
					item.protected_by === 'keep',
				callback: ( items ) =>
					keep(
						items.map( ( { id } ) => id ),
						false
					),
			},
			{
				id: 'mentions',
				label: __( 'Where it’s mentioned', 'media-manager' ),
				icon: search,
				isPrimary: true,
				isEligible: ( item ) => item.has_mentions,
				RenderModal: Mentions,
			},
		],
		[ keep ]
	);

	// Fixed to the window, so it's in view however far down the list you are.
	const messages = message
		? [
				{
					id: message.content,
					content: message.content,
					explicitDismiss: !! message.isError,
					actions: message.undo
						? [
								{
									label: __( 'Undo', 'media-manager' ),
									onClick: () => keep( message.undo, false ),
								},
						  ]
						: [],
				},
		  ]
		: [];
	const isFiltered = !! filters.search || !! filters.folder;

	return (
		<>
			{ kind === 'document' && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Documents are often linked from emails, search engines and other websites, which a scan can’t see. Check before removing any.',
						'media-manager'
					) }
				</Notice>
			) }
			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }
			{ counts && <Summary counts={ counts } /> }
			<div className="media-manager-unused__list">
				<DataViews
					data={ result.items }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					selection={ selection }
					onChangeSelection={ setSelection }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ isLoading }
					paginationInfo={ {
						totalItems: result.total,
						totalPages: Math.ceil( result.total / view.perPage ),
					} }
					defaultLayouts={ DEFAULT_LAYOUTS }
					searchLabel={ __( 'Search files', 'media-manager' ) }
					isItemClickable={ ( item ) => !! item.edit_link }
					renderItemLink={ ( { item, ...props } ) => (
						<a href={ item.edit_link } { ...props } />
					) }
					empty={
						<p>
							{ filters.status === 'unused' && ! isFiltered
								? __( 'No unused files found.', 'media-manager' )
								: __(
										'No files match these filters.',
										'media-manager'
								  ) }
						</p>
					}
					header={
						<Button
							variant="tertiary"
							size="compact"
							href={ addQueryArgs( exportUrl, filters ) }
						>
							{ __( 'Export CSV', 'media-manager' ) }
						</Button>
					}
				/>
			</div>
			<SnackbarList
				className="media-manager-unused__messages"
				notices={ messages }
				onRemove={ () => setMessage( null ) }
			/>
		</>
	);
}

import { Button, Notice } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { backup, trash } from '@wordpress/icons';

import { fetchBin, fetchMatchingBin } from '../api';
import { CHANGES, messageAfter, withoutProblems } from '../changes';
import { runChange } from '../runChange';
import ChangeAll from './ChangeAll';
import ConfirmChange from './ConfirmChange';
import Messages from './Messages';

const DEFAULT_LAYOUTS = {
	table: {},
	grid: { layout: { previewSize: 180 } },
};

const DEFAULT_VIEW = {
	type: 'table',
	page: 1,
	perPage: 20,
	search: '',
	filters: [],
	sort: { field: 'time', direction: 'desc' },
	titleField: 'title',
	mediaField: 'thumbnail',
	descriptionField: 'filename',
	fields: [ 'size', 'time', 'user', 'folder' ],
	layout: {},
};

const DELETE_WARNING = __(
	'This deletes the files from the server. It can’t be undone.',
	'media-manager'
);

const ALL = {
	restore: {
		title: __( 'Restore all matching files?', 'media-manager' ),
		confirmLabel: __( 'Restore all', 'media-manager' ),
		warning: __(
			'This puts the files back on the site and in the Media Library.',
			'media-manager'
		),
	},
	delete: {
		title: __( 'Delete all matching files permanently?', 'media-manager' ),
		confirmLabel: __( 'Delete all permanently', 'media-manager' ),
		isDestructive: true,
		warning: DELETE_WARNING,
	},
};

const PLAIN = { enableSorting: false, filterBy: false };

const FIELDS = [
	{
		id: 'thumbnail',
		label: __( 'Preview', 'media-manager' ),
		...PLAIN,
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
	{ id: 'filename', label: __( 'File', 'media-manager' ), ...PLAIN },
	{
		id: 'size',
		label: __( 'Size', 'media-manager' ),
		type: 'integer',
		filterBy: false,
		render: ( { item } ) =>
			item.no_file
				? __( 'File was already missing', 'media-manager' )
				: item.size_label,
	},
	{
		id: 'time',
		label: __( 'Moved to bin', 'media-manager' ),
		filterBy: false,
		render: ( { item } ) =>
			dateI18n( getSettings().formats.datetime, item.time ),
	},
	{ id: 'user', label: __( 'By', 'media-manager' ), ...PLAIN },
	{
		id: 'folder',
		label: __( 'Folder', 'media-manager' ),
		...PLAIN,
		render: ( { item } ) => item.folders.join( ', ' ),
	},
];

/**
 * Files in the bin.
 *
 * @param {Object}   props         Props.
 * @param {Function} props.onCount Called with the number of files in the bin.
 * @return {JSX.Element} List.
 */
export default function BinList( { onCount } ) {
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ selection, setSelection ] = useState( [] );
	const [ result, setResult ] = useState( { items: [], total: 0 } );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const [ reloads, setReloads ] = useState( 0 );
	// Action being done to every matching file.
	const [ all, setAll ] = useState( '' );

	const query = JSON.stringify( {
		search: view.search || '',
		orderby: view.sort?.field ?? 'time',
		order: view.sort?.direction ?? 'desc',
		page: view.page,
		per_page: view.perPage,
	} );

	useEffect( () => {
		let isCurrent = true;
		setIsLoading( true );
		fetchBin( JSON.parse( query ) ).then(
			( response ) => {
				if ( ! isCurrent ) {
					return;
				}
				const { page, per_page: perPage } = JSON.parse( query );
				const lastPage = Math.max(
					1,
					Math.ceil( response.total / perPage )
				);
				onCount( response.count );
				if ( page > lastPage ) {
					// Restoring or deleting the last files on a page empties it.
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
	}, [ query, reloads, onCount ] );

	const afterChange = useCallback( ( action, result ) => {
		setMessage( messageAfter( action, result ) );
		setSelection( [] );
		setReloads( ( count ) => count + 1 );
	}, [] );

	const actions = useMemo(
		() => [
			{
				id: 'restore',
				label: __( 'Restore', 'media-manager' ),
				icon: backup,
				isPrimary: true,
				supportsBulk: true,
				isEligible: ( item ) => item.can_change,
				callback: async ( items ) =>
					afterChange(
						'restore',
						await runChange(
							items.map( ( { id } ) => id ),
							CHANGES.restore.request
						)
					),
			},
			{
				id: 'delete',
				label: __( 'Delete permanently', 'media-manager' ),
				icon: trash,
				isPrimary: true,
				isDestructive: true,
				supportsBulk: true,
				isEligible: ( item ) => item.can_change,
				RenderModal: ( props ) => (
					<ConfirmChange
						{ ...props }
						change={ CHANGES.delete.request }
						confirmLabel={ __(
							'Delete permanently',
							'media-manager'
						) }
						isDestructive
						onDone={ ( result ) =>
							afterChange( 'delete', withoutProblems( result ) )
						}
					>
						<p>{ DELETE_WARNING }</p>
					</ConfirmChange>
				),
			},
		],
		[ afterChange ]
	);

	return (
		<>
			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }
			<p className="media-manager-unused__summary">
				{ __(
					'These files are off the site and out of the Media Library. They stay here until you restore them or delete them permanently.',
					'media-manager'
				) }
				{ result.size &&
					' ' +
						sprintf(
							/* translators: %s: size, e.g. 1.2 GB. */
							__( 'They still take up %s on the server.', 'media-manager' ),
							result.size
						) }
			</p>
			<div className="media-manager-unused__list">
				<DataViews
					data={ result.items }
					fields={ FIELDS }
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
					searchLabel={ __( 'Search the bin', 'media-manager' ) }
					header={
						! isLoading &&
						result.total > 1 && (
							<>
								<Button
									variant="tertiary"
									size="compact"
									aria-haspopup="dialog"
									onClick={ () => setAll( 'restore' ) }
								>
									{ sprintf(
										/* translators: %s: number of files. */
										__( 'Restore all %s', 'media-manager' ),
										result.total.toLocaleString()
									) }
								</Button>
								<Button
									variant="tertiary"
									size="compact"
									isDestructive
									aria-haspopup="dialog"
									onClick={ () => setAll( 'delete' ) }
								>
									{ sprintf(
										/* translators: %s: number of files. */
										__(
											'Delete all %s permanently',
											'media-manager'
										),
										result.total.toLocaleString()
									) }
								</Button>
							</>
						)
					}
					empty={
						<p>
							{ view.search
								? __( 'No files match that search.', 'media-manager' )
								: __( 'The bin is empty.', 'media-manager' ) }
						</p>
					}
				/>
			</div>
			{ all && (
				<ChangeAll
					title={ ALL[ all ].title }
					confirmLabel={ ALL[ all ].confirmLabel }
					isDestructive={ ALL[ all ].isDestructive }
					load={ () => fetchMatchingBin( view.search || '' ) }
					scope={ view.search && `“${ view.search }”` }
					change={ CHANGES[ all ].request }
					onDone={ ( done ) =>
						afterChange( all, withoutProblems( done ) )
					}
					onClose={ () => setAll( '' ) }
				>
					<p>{ ALL[ all ].warning }</p>
				</ChangeAll>
			) }
			<Messages message={ message } onRemove={ () => setMessage( null ) } />
		</>
	);
}

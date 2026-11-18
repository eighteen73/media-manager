/**
 * withoutOrphanedFolders tests.
 */

import { withoutOrphanedFolders } from './withoutOrphanedFolders';

const tree = [
	{
		id: 1,
		name: 'Pages',
		is_system_root: true,
		children: [
			{ id: 2, name: 'Delivery & Returns', children: [] },
			{
				id: 3,
				name: 'Delivery & Returns (#37)',
				is_orphaned: true,
				children: [],
			},
			{
				id: 4,
				name: 'Old page',
				is_orphaned: true,
				children: [ { id: 5, name: 'Kept child', children: [] } ],
			},
		],
	},
];

const ids = ( nodes ) =>
	nodes.flatMap( ( node ) => [ node.id, ...ids( node.children || [] ) ] );

describe( 'withoutOrphanedFolders', () => {
	it( 'drops orphaned leaf folders', () => {
		expect( ids( withoutOrphanedFolders( tree ) ) ).toEqual( [
			1, 2, 4, 5,
		] );
	} );

	it( 'keeps orphans listed in keepIds', () => {
		expect( ids( withoutOrphanedFolders( tree, [ 3 ] ) ) ).toEqual( [
			1, 2, 3, 4, 5,
		] );
	} );

	it( 'keeps an orphan that still contains folders', () => {
		const result = withoutOrphanedFolders( tree );
		const orphanParent = result[ 0 ].children.find(
			( node ) => node.id === 4
		);
		expect( orphanParent.children.map( ( node ) => node.id ) ).toEqual( [
			5,
		] );
	} );
} );

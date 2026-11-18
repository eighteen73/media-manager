/**
 * withoutInactiveFolders tests.
 */

import { withoutInactiveFolders } from './withoutInactiveFolders';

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
				id: 6,
				name: 'Hero block test',
				is_inactive: true,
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

describe( 'withoutInactiveFolders', () => {
	it( 'drops orphaned and inactive leaf folders', () => {
		expect( ids( withoutInactiveFolders( tree ) ) ).toEqual( [
			1, 2, 4, 5,
		] );
	} );

	it( 'keeps hidden folders listed in keepIds', () => {
		expect( ids( withoutInactiveFolders( tree, [ 3, 6 ] ) ) ).toEqual( [
			1, 2, 3, 6, 4, 5,
		] );
	} );

	it( 'keeps an orphan that still contains folders', () => {
		const result = withoutInactiveFolders( tree );
		const orphanParent = result[ 0 ].children.find(
			( node ) => node.id === 4
		);
		expect( orphanParent.children.map( ( node ) => node.id ) ).toEqual( [
			5,
		] );
	} );
} );

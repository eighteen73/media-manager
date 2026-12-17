/**
 * decodeFolderNames tests.
 */

import {
	decodeFolderNames,
	decodeFolderTreeResponse,
} from './decodeFolderNames';

describe( 'decodeFolderNames', () => {
	it( 'decodes entities in names at every depth', () => {
		const tree = decodeFolderNames( [
			{
				id: 1,
				name: 'Pages',
				children: [
					{ id: 2, name: 'Delivery &amp; Returns', children: [] },
					{ id: 3, name: 'Terms &#038; Conditions', children: [] },
					{ id: 4, name: 'Tom&#8217;s page', children: [] },
				],
			},
		] );

		expect( tree[ 0 ].children.map( ( node ) => node.name ) ).toEqual( [
			'Delivery & Returns',
			'Terms & Conditions',
			'Tom’s page',
		] );
	} );

	it( 'decodes only once', () => {
		// A folder really named "Fish &amp; Chips" is stored double-encoded.
		const [ node ] = decodeFolderNames( [
			{ id: 1, name: 'Fish &amp;amp; Chips', children: [] },
		] );
		expect( node.name ).toBe( 'Fish &amp; Chips' );
	} );

	it( 'keeps other fields and does not mutate input', () => {
		const input = [
			{ id: 7, name: 'A &amp; B', is_orphaned: true, children: [] },
		];
		const [ node ] = decodeFolderNames( input );

		expect( node ).toMatchObject( { id: 7, is_orphaned: true } );
		expect( input[ 0 ].name ).toBe( 'A &amp; B' );
	} );

	it( 'decodes the folders in a REST response', () => {
		const response = decodeFolderTreeResponse( {
			summary: { all_count: 2 },
			folders: [ { id: 1, name: 'A &amp; B', children: [] } ],
		} );

		expect( response.summary ).toEqual( { all_count: 2 } );
		expect( response.folders[ 0 ].name ).toBe( 'A & B' );
		expect( decodeFolderTreeResponse( null ) ).toBeNull();
	} );
} );

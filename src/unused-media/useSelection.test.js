import { act, renderHook } from '@testing-library/react';

import useSelection, { forAllMatching } from './useSelection';

const actions = [
	{ id: 'bin', supportsBulk: true, isEligible: ( { ok } ) => ok },
	{ id: 'look' },
];
const items = [
	{ id: 1, ok: true },
	{ id: 2, ok: true },
	{ id: 3, ok: false },
];
const setUp = ( props ) =>
	renderHook( ( changes ) => useSelection( { ...changes } ), {
		initialProps: { query: 'a', items, total: 9, actions, ...props },
	} );

describe( 'useSelection', () => {
	it( 'can be extended once every row that can change is selected', () => {
		const { result } = setUp();
		act( () => result.current.change( [ '1' ] ) );
		expect( result.current.isPage ).toBe( false );
		act( () => result.current.change( [ '1', '2' ] ) );
		expect( result.current.isPage ).toBe( true );
		expect( result.current.isAll ).toBe( false );
		act( () => result.current.extend() );
		expect( result.current.isAll ).toBe( true );
	} );

	it( 'goes back to the page when a row changes', () => {
		const { result } = setUp();
		act( () => result.current.change( [ '1', '2' ] ) );
		act( () => result.current.extend() );
		act( () => result.current.change( [ '1' ] ) );
		act( () => result.current.change( [ '1', '2' ] ) );
		expect( result.current.isAll ).toBe( false );
	} );

	it( 'clears when something else is shown', () => {
		const { result, rerender } = setUp();
		act( () => result.current.change( [ '1', '2' ] ) );
		act( () => result.current.extend() );
		rerender( { query: 'b', items, total: 9, actions } );
		expect( result.current.selection ).toEqual( [] );
		expect( result.current.isAll ).toBe( false );
	} );

	it.each( [
		[ 'there are no more', { total: 3 } ],
		[ 'only one row can change', { items: [ items[ 0 ], items[ 2 ] ] } ],
		[ 'it isn’t allowed', { canExtend: false } ],
	] )( 'can’t be extended when %s', ( _, props ) => {
		const { result } = setUp( props );
		act( () => result.current.change( [ '1', '2' ] ) );
		expect( result.current.isPage ).toBe( false );
	} );
} );

describe( 'forAllMatching', () => {
	it( 'sends the toolbar to every file, and a row to itself', () => {
		const all = jest.fn();
		const one = jest.fn();
		const callback = jest.fn();
		const look = { id: 'look', RenderModal: () => null };
		const [ bin, keep, unchanged ] = forAllMatching(
			[
				{ id: 'bin', supportsBulk: true, RenderModal: () => null },
				{ id: 'keep', supportsBulk: true, callback },
				look,
			],
			all,
			one
		);

		// DataViews opens its own dialog if this is there at all.
		expect( 'RenderModal' in bin ).toBe( false );
		bin.callback( items );
		expect( all.mock.calls[ 0 ][ 0 ].id ).toBe( 'bin' );
		bin.callback( [ items[ 0 ] ] );
		expect( one.mock.calls[ 0 ][ 1 ] ).toBe( items[ 0 ] );
		keep.callback( items );
		expect( callback ).not.toHaveBeenCalled();
		keep.callback( [ items[ 0 ] ] );
		expect( callback ).toHaveBeenCalledTimes( 1 );
		expect( unchanged ).toBe( look );
	} );
} );

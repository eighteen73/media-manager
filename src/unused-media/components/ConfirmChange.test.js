import { act, fireEvent, render, screen } from '@testing-library/react';

import ConfirmChange from './ConfirmChange';

// Its newest version can't be loaded in Jest: some of its packages only ship as ES modules.
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick, disabled } ) => (
		<button onClick={ onClick } disabled={ disabled }>
			{ children }
		</button>
	),
	Notice: ( { children } ) => <div>{ children }</div>,
} ) );

const many = Array.from( { length: 1200 }, ( _, index ) => index + 1 );
const items = [ { id: 1, title: 'One' }, { id: 2, title: 'Two' } ];
const click = ( name ) =>
	act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name } ) );
	} );

/**
 * Show the dialog the way DataViews does: closing it removes it.
 *
 * @param {Function} change Change.
 * @param {Object}   props  Other props.
 * @return {Object} Mocks and a way to close it.
 */
function open( change, props = { items } ) {
	const onDone = jest.fn();
	const closeModal = jest.fn( () => view.unmount() );
	const view = render(
		<ConfirmChange
			{ ...props }
			change={ change }
			closeModal={ closeModal }
			confirmLabel="Go"
			onDone={ onDone }
		/>
	);
	return { onDone, closeModal, close: view.unmount };
}

it( 'closes and reports when every file was changed', async () => {
	const result = { done: [ 1, 2 ], refused: [], count: 2 };
	const change = jest.fn().mockResolvedValue( result );
	const { onDone } = open( change );

	await click( 'Go' );
	expect( change ).toHaveBeenCalledWith( [ 1, 2 ] );
	expect( onDone ).toHaveBeenCalledTimes( 1 );
	expect( onDone ).toHaveBeenCalledWith(
		expect.objectContaining( result )
	);
} );

it( 'stays open to list files that were left alone', async () => {
	const result = {
		done: [ 1 ],
		refused: [ { id: 2, title: 'Two', reason: 'It’s in use.' } ],
		count: 1,
	};
	const { onDone, close } = open( jest.fn().mockResolvedValue( result ) );

	await click( 'Go' );
	expect( screen.getByText( 'Done: 1. Left alone: 1.' ) ).toBeTruthy();
	expect( screen.getByText( 'It’s in use.' ) ).toBeTruthy();
	expect( onDone ).not.toHaveBeenCalled();

	close();
	expect( onDone ).toHaveBeenCalledWith(
		expect.objectContaining( result )
	);
} );

it( 'shows an error and can be tried again', async () => {
	const change = jest
		.fn()
		.mockRejectedValueOnce( new Error( 'The bin is busy.' ) )
		.mockResolvedValue( { done: [ 1, 2 ], refused: [], count: 2 } );
	const { onDone } = open( change );

	await click( 'Go' );
	expect( screen.getByText( 'The bin is busy.' ) ).toBeTruthy();
	await click( 'Go' );
	expect( onDone ).toHaveBeenCalledTimes( 1 );
} );

it( 'reports a change that finishes after it was closed', async () => {
	const result = { done: [ 1, 2 ], refused: [], count: 2 };
	let finish;
	const { onDone, close } = open(
		() => new Promise( ( resolve ) => ( finish = resolve ) )
	);

	await click( 'Go' );
	close();
	expect( onDone ).not.toHaveBeenCalled();
	await act( async () => finish( result ) );
	expect( onDone ).toHaveBeenCalledWith(
		expect.objectContaining( result )
	);
} );

it( 'does nothing when cancelled', async () => {
	const change = jest.fn();
	const { onDone } = open( change );
	await click( 'Cancel' );
	expect( change ).not.toHaveBeenCalled();
	expect( onDone ).not.toHaveBeenCalled();
} );

describe( 'with many files', () => {
	// Answers each request when told to, as the server does after a few seconds.
	const steps = () => {
		const waiting = [];
		return {
			change: jest.fn(
				( ids ) =>
					new Promise( ( resolve, reject ) =>
						waiting.push( { ids, resolve, reject } )
					)
			),
			next: ( reached ) =>
				act( async () => {
					const { ids, resolve } = waiting.shift();
					resolve( {
						done: ids.slice( 0, reached ),
						refused: [],
						left: ids.slice( reached ),
					} );
				} ),
			fail: () =>
				act( async () =>
					waiting.shift().reject( new Error( 'Offline.' ) )
				),
		};
	};

	it( 'works through them all and shows how far it has got', async () => {
		const { change, next } = steps();
		const { onDone } = open( change, { ids: many } );

		await click( 'Go' );
		expect( change.mock.calls[ 0 ][ 0 ] ).toHaveLength( 500 );
		await next( 300 );
		expect( screen.getByRole( 'progressbar' ).value ).toBe( 300 );
		expect( screen.getByText( '300 of 1,200 files' ) ).toBeTruthy();
		// Starts with the ones there wasn't time for.
		expect( change.mock.calls[ 1 ][ 0 ][ 0 ] ).toBe( 301 );
		await next( 500 );
		await next( 500 );
		expect( onDone.mock.calls[ 0 ][ 0 ].done ).toEqual( many );
	} );

	it( 'stops after the current step', async () => {
		const { change, next } = steps();
		const { onDone, close } = open( change, { ids: many } );

		await click( 'Go' );
		await click( 'Stop' );
		await next( 500 );
		expect( change ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByText( /Done: 500.*Not reached before you stopped: 700/ )
		).toBeTruthy();
		close();
		expect( onDone.mock.calls[ 0 ][ 0 ].done ).toHaveLength( 500 );
	} );

	it( 'carries on from where an error stopped it', async () => {
		const { change, next, fail } = steps();
		const { onDone } = open( change, { ids: many } );

		await click( 'Go' );
		await next( 500 );
		await fail();
		expect( screen.getByText( 'Offline.' ) ).toBeTruthy();
		await click( 'Carry on' );
		expect( change.mock.calls[ 2 ][ 0 ][ 0 ] ).toBe( 501 );
		await next( 500 );
		await next( 200 );
		expect( onDone ).toHaveBeenCalledTimes( 1 );
		expect( onDone.mock.calls[ 0 ][ 0 ].done ).toEqual( many );
	} );

	it( 'reports what was done if it’s closed after an error', async () => {
		const { change, next, fail } = steps();
		const { onDone } = open( change, { ids: many } );

		await click( 'Go' );
		await next( 500 );
		await fail();
		await click( 'Close' );
		expect( onDone ).toHaveBeenCalledTimes( 1 );
		expect( onDone.mock.calls[ 0 ][ 0 ].done ).toHaveLength( 500 );
	} );

	it( 'warns before leaving the page only while working', async () => {
		const { change, next } = steps();
		const leave = () => {
			const event = new Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( event );
			return event.defaultPrevented;
		};
		open( change, { ids: many.slice( 0, 200 ), autoStart: true } );

		await act( async () => {} );
		expect( leave() ).toBe( true );
		await next( 200 );
		expect( leave() ).toBe( false );
	} );
} );

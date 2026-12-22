import { act, fireEvent, render, screen } from '@testing-library/react';

import { continueScan, startScan } from '../api';
import App from './App';

jest.mock( '../api', () => ( {
	continueScan: jest.fn(),
	startScan: jest.fn(),
} ) );
// Its newest version can't be loaded in Jest: some of its packages only ship as ES modules.
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick, disabled } ) => (
		<button onClick={ onClick } disabled={ disabled }>
			{ children }
		</button>
	),
	Notice: ( { children, actions = [] } ) => (
		<div>
			{ children }
			{ actions.map( ( { label, onClick } ) => (
				<button key={ label } onClick={ onClick }>
					{ label }
				</button>
			) ) }
		</div>
	),
	TabPanel: ( { tabs, children } ) => children( tabs[ 0 ] ),
} ) );
// The list is covered by the browser tests.
jest.mock( './BinList', () => () => <div>bin</div> );
jest.mock( './FileList', () => ( { kind } ) => <div>{ `list of ${ kind }` }</div> );

const state = ( changes ) => ( {
	status: 'none',
	done: 0,
	total: 9,
	step: 'Checking settings',
	error: '',
	finished: '',
	...changes,
} );
const running = state( { status: 'running', done: 3 } );
const complete = state( {
	status: 'complete',
	done: 8,
	finished: '2026-12-22T10:00:00+00:00',
} );
const open = ( scan ) =>
	act( async () => {
		render( <App scan={ scan } exportUrl="" /> );
	} );
const click = ( name ) =>
	act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name } ) );
	} );

beforeEach( () => {
	continueScan.mockReset();
	startScan.mockReset();
} );

describe( 'Unused Media screen', () => {
	it( 'waits to be asked before the first scan', async () => {
		await open( state() );
		expect( continueScan ).not.toHaveBeenCalled();
		expect( screen.queryByText( /^list of/ ) ).toBeNull();
	} );

	it( 'runs a scan to the end, then shows the list', async () => {
		startScan.mockResolvedValue( running );
		continueScan
			.mockResolvedValueOnce( { ...running, done: 7 } )
			.mockResolvedValueOnce( complete );
		await open( state() );
		await click( 'Scan media' );

		expect( startScan ).toHaveBeenCalledWith( false );
		expect( continueScan ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByText( 'list of image' ) ).toBeTruthy();
		expect( screen.queryByRole( 'progressbar' ) ).toBeNull();
	} );

	it( 'carries on with a scan that was already running', async () => {
		continueScan.mockReturnValue( new Promise( () => {} ) );
		await open( running );
		expect( continueScan ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByRole( 'progressbar', { name: 'Checking settings…' } )
		).toHaveProperty( 'value', 3 );
	} );

	it( 'follows a scan someone else started', async () => {
		startScan.mockRejectedValue( { code: 'media_manager_scan_running' } );
		continueScan.mockResolvedValue( complete );
		await open( state() );
		await click( 'Scan media' );
		expect( screen.getByText( 'list of image' ) ).toBeTruthy();
		expect( screen.queryByText( 'Continue' ) ).toBeNull();
	} );

	it( 'can continue after losing the connection', async () => {
		continueScan
			.mockRejectedValueOnce( { code: 'fetch_error', message: 'Offline' } )
			.mockResolvedValueOnce( complete );
		await open( running );
		expect( continueScan ).toHaveBeenCalledTimes( 1 );
		await click( 'Continue' );
		expect( screen.getByText( 'list of image' ) ).toBeTruthy();
	} );

	it( 'starts again after a scan fails', async () => {
		continueScan.mockRejectedValueOnce( {
			code: 'media_manager_scan_failed',
			message: 'It broke',
		} );
		await open( running );
		expect( screen.queryByRole( 'button', { name: 'Continue' } ) ).toBeNull();
		startScan.mockResolvedValue( running );
		continueScan.mockResolvedValue( complete );
		await click( 'Scan again' );
		expect( startScan ).toHaveBeenCalledWith( true );
		expect( screen.getByText( 'list of image' ) ).toBeTruthy();
	} );
} );

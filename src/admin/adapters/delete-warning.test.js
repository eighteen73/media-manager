/**
 * Delete-warning adapter tests.
 */

import apiFetch from '@wordpress/api-fetch';
import {
	confirmDeleteIfInUse,
	deleteLinkAttachmentId,
	installDeleteWarnings,
} from './delete-warning';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const IN_USE = {
	items: {
		5: {
			title: 'Placeholder',
			uses: [
				{
					type: 'featured',
					post_id: 2,
					title: 'Home',
					post_type: 'Page',
				},
			],
		},
	},
};

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'delete warning', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
	} );

	it( 'goes ahead without asking when nothing is in use', async () => {
		apiFetch.mockResolvedValue( { items: { 5: { uses: [] } } } );

		await expect( confirmDeleteIfInUse( [ 5 ] ) ).resolves.toBe( true );
		expect( window.confirm ).not.toHaveBeenCalled();
	} );

	it( 'asks when in use and respects the answer', async () => {
		apiFetch.mockResolvedValue( IN_USE );
		window.confirm = jest.fn( () => false );

		await expect( confirmDeleteIfInUse( [ 5 ] ) ).resolves.toBe( false );
		expect( window.confirm.mock.calls[ 0 ][ 0 ] ).toContain(
			'Featured image of “Home” (Page)'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: 'media-manager/v1/usage?ids[]=5',
		} );
	} );

	it( 'never blocks a delete when the lookup fails', async () => {
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await expect( confirmDeleteIfInUse( [ 5 ] ) ).resolves.toBe( true );
	} );

	it( 'reads the attachment ID from permanent delete links only', () => {
		const link = ( href ) => Object.assign( document.createElement( 'a' ), { href } );

		expect(
			deleteLinkAttachmentId(
				link( '/wp-admin/post.php?post=5&action=delete&_wpnonce=x' )
			)
		).toBe( 5 );
		expect(
			deleteLinkAttachmentId(
				link( '/wp-admin/post.php?post=5&action=trash&_wpnonce=x' )
			)
		).toBe( 0 );
	} );

	it( 'checks usage before core’s own delete in the media modal', async () => {
		apiFetch.mockResolvedValue( IN_USE );
		const coreDelete = jest.fn();
		function Details() {}
		Details.prototype.deleteAttachment = coreDelete;
		window.wp = { media: { view: { Attachment: { Details } } } };

		installDeleteWarnings();

		const view = new Details();
		view.model = { get: () => 5 };
		const event = { preventDefault: jest.fn() };

		window.confirm = jest.fn( () => false );
		view.deleteAttachment( event );
		await flush();
		expect( coreDelete ).not.toHaveBeenCalled();

		window.confirm = jest.fn( () => true );
		view.deleteAttachment( event );
		await flush();
		expect( coreDelete ).toHaveBeenCalledWith( event );
	} );
} );

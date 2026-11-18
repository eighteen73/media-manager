/**
 * AttachmentFolderField tests (attachment details › Folders).
 */

import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch } from '@wordpress/data';
import { STORE_NAME, registerStore } from '../store';
import AttachmentFolderField from './AttachmentFolderField';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// Shaped like GET media-manager/v1/folders: names exactly as WordPress stores them.
const FOLDERS_RESPONSE = {
	summary: { all_count: 0, uncategorized_count: 0 },
	folders: [
		{
			id: 10,
			name: 'Pages',
			is_system_root: true,
			children: [
				{
					id: 70,
					name: 'Delivery &amp; Returns',
					is_generated: true,
					children: [],
				},
				{
					id: 62,
					name: 'Delivery &amp; Returns (#37)',
					is_generated: true,
					is_orphaned: true,
					children: [],
				},
			],
		},
	],
};

describe( 'AttachmentFolderField', () => {
	beforeAll( () => {
		registerStore();
	} );

	beforeEach( async () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.startsWith( 'media-manager/v1/folders' )
					? FOLDERS_RESPONSE
					: {}
			)
		);
		window.mediaManagerAdmin = { capabilities: { assign: true } };
		// Real store + api.js, so the decoding done on fetch is what's under test.
		await dispatch( STORE_NAME ).loadFolders();
	} );

	it( 'shows "&" rather than "&amp;" in folder names', async () => {
		render(
			<AttachmentFolderField
				attachmentId={ 5 }
				folderIds={ [] }
				canAssign
			/>
		);

		expect(
			await screen.findByLabelText( 'Delivery & Returns' )
		).toBeInTheDocument();
		expect( document.body.textContent ).not.toContain( '&amp;' );
	} );

	it( 'hides orphaned folders the item is not in', async () => {
		render(
			<AttachmentFolderField
				attachmentId={ 5 }
				folderIds={ [] }
				canAssign
			/>
		);

		await screen.findByLabelText( 'Delivery & Returns' );
		expect(
			screen.queryByLabelText( 'Delivery & Returns (#37)' )
		).not.toBeInTheDocument();
	} );

	it( 'shows an orphan the item is in and keeps it when toggling others', async () => {
		render(
			<AttachmentFolderField
				attachmentId={ 5 }
				folderIds={ [ 62 ] }
				canAssign
			/>
		);

		const orphan = await screen.findByLabelText(
			'Delivery & Returns (#37)'
		);
		expect( orphan ).toBeChecked();

		fireEvent.click( screen.getByLabelText( 'Delivery & Returns' ) );

		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: 'media-manager/v1/assignments',
					data: expect.objectContaining( {
						folder_ids: [ 62, 70 ],
					} ),
				} )
			)
		);
	} );
} );

/**
 * UploadFolderSelect tests.
 */

import { render, screen, fireEvent } from '@testing-library/react';
import UploadFolderSelect from './UploadFolderSelect';

describe( 'UploadFolderSelect', () => {
	it( 'renders Choose folder and nested options', () => {
		render(
			<UploadFolderSelect
				folders={ [
					{
						id: 1,
						name: 'Reports',
						children: [ { id: 2, name: '2026', children: [] } ],
					},
				] }
				value={ null }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getByRole( 'combobox' ) ).toBeInTheDocument();
		expect( screen.getAllByText( 'Choose folder' ).length ).toBeGreaterThan(
			0
		);
		expect( screen.getByText( 'Reports' ) ).toBeInTheDocument();
		expect( screen.getByText( '— 2026' ) ).toBeInTheDocument();
	} );

	it( 'emits null for placeholder and folder id for selection', () => {
		const onChange = jest.fn();

		render(
			<UploadFolderSelect
				folders={ [ { id: 9, name: 'Uploads', children: [] } ] }
				value={ 9 }
				onChange={ onChange }
			/>
		);

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: '' },
		} );
		expect( onChange ).toHaveBeenCalledWith( null );

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: '9' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 9 );
	} );

	it( 'hides orphaned folders unless one is the current choice', () => {
		const folders = [
			{ id: 1, name: 'Delivery & Returns', children: [] },
			{
				id: 2,
				name: 'Delivery & Returns (#37)',
				is_orphaned: true,
				children: [],
			},
		];

		const { rerender } = render(
			<UploadFolderSelect
				folders={ folders }
				value={ null }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.queryByText( 'Delivery & Returns (#37)' )
		).not.toBeInTheDocument();

		rerender(
			<UploadFolderSelect
				folders={ folders }
				value={ 2 }
				onChange={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toHaveValue( '2' );
	} );

	it( 'can be disabled', () => {
		render(
			<UploadFolderSelect
				folders={ [] }
				value={ null }
				onChange={ jest.fn() }
				disabled
			/>
		);

		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );
} );

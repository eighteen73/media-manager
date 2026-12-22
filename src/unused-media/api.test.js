import { filtersFromView } from './api';

describe( 'filtersFromView', () => {
	it( 'turns a view into filters the server understands', () => {
		expect(
			filtersFromView( 'document', {
				search: 'form',
				filters: [
					{ field: 'status', operator: 'is', value: 'possible' },
					{ field: 'folder', operator: 'is', value: -1 },
				],
				sort: { field: 'title', direction: 'asc' },
			} )
		).toEqual( {
			kind: 'document',
			status: 'possible',
			folder: -1,
			search: 'form',
			orderby: 'title',
			order: 'asc',
		} );
	} );

	it( 'shows everything, biggest first, when nothing is chosen', () => {
		// DataViews leaves the value undefined while a filter is being picked.
		const filters = [ { field: 'status', operator: 'is', value: undefined } ];
		expect( filtersFromView( 'image', { filters } ) ).toEqual( {
			kind: 'image',
			status: '',
			folder: 0,
			search: '',
			orderby: 'size',
			order: 'desc',
		} );
	} );
} );

/**
 * formatUsageWarning tests.
 */

import { formatUsageWarning } from './usageWarning';

const featured = {
	type: 'featured',
	post_id: 2,
	title: 'Home',
	post_type: 'Page',
	hidden: false,
};
const content = {
	type: 'content',
	post_id: 9,
	title: 'Delivery &amp; Returns',
	post_type: 'Page',
	hidden: false,
};
const setting = { type: 'setting', label: 'Site logo', post_id: 0 };
const hidden = { type: 'featured', post_id: 0, title: '', hidden: true };

describe( 'formatUsageWarning', () => {
	it( 'returns null when nothing is in use', () => {
		expect( formatUsageWarning( {}, [ 5 ] ) ).toBeNull();
		expect(
			formatUsageWarning( { 5: { title: 'A', uses: [] } }, [ 5 ] )
		).toBeNull();
	} );

	it( 'lists each use of a single file, decoding titles', () => {
		const message = formatUsageWarning(
			{
				5: {
					title: 'Placeholder',
					uses: [ featured, content, setting, hidden ],
				},
			},
			[ 5 ]
		);

		expect( message ).toContain( '“Placeholder” is used in:' );
		expect( message ).toContain( '• Featured image of “Home” (Page)' );
		expect( message ).toContain(
			'• Content of “Delivery & Returns” (Page)'
		);
		expect( message ).toContain( '• Site logo' );
		expect( message ).toContain( '• 1 item you can’t view' );
		expect( message ).toContain( 'Delete anyway?' );
	} );

	it( 'describes custom fields and posts in the Trash', () => {
		const message = formatUsageWarning(
			{
				5: {
					title: 'Station',
					uses: [
						{ ...featured, type: 'field' },
						{ ...content, trashed: true },
					],
				},
			},
			[ 5 ]
		);

		expect( message ).toContain( '• Custom field of “Home” (Page)' );
		expect( message ).toContain(
			'• Content of “Delivery & Returns” (Page, in the Trash)'
		);
	} );

	it( 'caps long lists', () => {
		const uses = Array.from( { length: 8 }, ( _, i ) => ( {
			...content,
			post_id: i + 1,
		} ) );
		const message = formatUsageWarning(
			{ 5: { title: 'Logo', uses } },
			[ 5 ]
		);

		expect( message.match( /Content of/g ) ).toHaveLength( 5 );
		expect( message ).toContain( '• and 3 more places' );
	} );

	it( 'summarises per file for bulk deletes', () => {
		const message = formatUsageWarning(
			{
				5: { title: 'Logo', uses: [ featured, setting ] },
				6: { title: 'Unused', uses: [] },
				7: { title: 'Hero', uses: [ content ] },
			},
			[ 5, 6, 7 ]
		);

		expect( message ).toContain( '2 of the selected files are in use:' );
		expect( message ).toContain( '• “Logo” (used in 2 places)' );
		expect( message ).toContain( '• “Hero” (used in 1 place)' );
		expect( message ).not.toContain( 'Unused' );
	} );
} );

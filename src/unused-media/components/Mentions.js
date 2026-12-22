import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { describeUse } from '../../admin/utils/usageWarning';
import { fetchMentions } from '../api';

const CERTAINTY = {
	possible: __( 'May not be a real use', 'media-manager' ),
	revision: __( 'Old revision', 'media-manager' ),
};

/**
 * One place a file is mentioned.
 *
 * @param {Object} props         Props.
 * @param {Object} props.mention Mention.
 * @param {number} props.fileId  File being looked at.
 * @return {JSX.Element} List item.
 */
function Mention( { mention, fileId } ) {
	const text = mention.hidden
		? __( 'Something you don’t have permission to view', 'media-manager' )
		: describeUse( mention );
	const notes = [
		CERTAINTY[ mention.strength ],
		mention.attachment_id !== fileId &&
			sprintf(
				/* translators: %d: media ID. */
				__( 'as #%d', 'media-manager' ),
				mention.attachment_id
			),
	].filter( Boolean );

	return (
		<li>
			{ mention.edit_link ? (
				<a href={ mention.edit_link }>{ text }</a>
			) : (
				text
			) }
			{ notes.length > 0 && (
				<span className="media-manager-unused__note">
					{ notes.join( ', ' ) }
				</span>
			) }
		</li>
	);
}

/**
 * Everywhere the last scan found a file mentioned.
 *
 * @param {Object}   props       Props.
 * @param {Object[]} props.items The file, as DataViews passes it.
 * @return {JSX.Element} Modal content.
 */
export default function Mentions( { items } ) {
	const { id } = items[ 0 ];
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let isCurrent = true;
		fetchMentions( id ).then(
			( response ) => isCurrent && setResult( response ),
			( reason ) => isCurrent && setError( reason.message )
		);

		return () => {
			isCurrent = false;
		};
	}, [ id ] );

	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	}
	if ( ! result ) {
		return <Spinner />;
	}
	if ( ! result.mentions.length ) {
		return (
			<p>
				{ __(
					'Whatever mentioned this file has since been deleted.',
					'media-manager'
				) }
			</p>
		);
	}

	return (
		<>
			<ul className="media-manager-unused__mentions">
				{ result.mentions.map( ( mention, index ) => (
					<Mention key={ index } mention={ mention } fileId={ id } />
				) ) }
			</ul>
			{ result.more && (
				<p>
					{ __( 'Only the first 100 are shown.', 'media-manager' ) }
				</p>
			) }
		</>
	);
}

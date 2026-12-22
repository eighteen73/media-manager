import { SnackbarList } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * What just happened, fixed to the window so it's in view however far down the list you are.
 *
 * @param {Object}   props          Props.
 * @param {?Object}  props.message  From messageAfter().
 * @param {Function} props.onUndo   Called with the action and IDs that undo it.
 * @param {Function} props.onRemove Called when it's dismissed or times out.
 * @return {JSX.Element} Messages.
 */
export default function Messages( { message, onUndo, onRemove } ) {
	const notices = message
		? [
				{
					id: message.content,
					content: message.content,
					explicitDismiss: !! message.isError,
					actions: message.undo
						? [
								{
									label: __( 'Undo', 'media-manager' ),
									onClick: () =>
										onUndo( message.undo.action, message.undo.ids ),
								},
						  ]
						: [],
				},
		  ]
		: [];

	return (
		<SnackbarList
			className="media-manager-unused__messages"
			notices={ notices }
			onRemove={ onRemove }
		/>
	);
}

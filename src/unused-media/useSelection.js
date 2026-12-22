/**
 * Selected rows, and whether that's been extended to every file matching the filters.
 */

import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';

/**
 * Follow and control the selection.
 *
 * @param {Object}   options           Options.
 * @param {string}   options.query     What's being shown. Changing it clears the selection.
 * @param {Object[]} options.items     Rows on the page.
 * @param {number}   options.total     Rows matching the filters, on any page.
 * @param {Object[]} options.actions   DataViews actions.
 * @param {boolean}  options.canExtend Whether it can be extended.
 * @return {Object} Selected IDs, and functions to change, extend and clear them. `isPage` is whether the whole page is selected and more files match, and `isAll` whether those are selected too.
 */
export default function useSelection( {
	query,
	items,
	total,
	actions,
	canExtend = true,
} ) {
	const [ selection, setSelection ] = useState( [] );
	const [ isExtended, setIsExtended ] = useState( false );

	// The same rows the list's own "Select all" ticks.
	const selectable = useMemo(
		() =>
			items
				.filter( ( item ) =>
					actions.some(
						( { supportsBulk, isEligible } ) =>
							supportsBulk && ( ! isEligible || isEligible( item ) )
					)
				)
				.map( ( { id } ) => String( id ) ),
		[ items, actions ]
	);
	const isPage =
		canExtend &&
		total > items.length &&
		// One selected row looks the same as using that row's own buttons.
		selectable.length > 1 &&
		selectable.every( ( id ) => selection.includes( id ) );

	const change = useCallback( ( ids ) => {
		setSelection( ids );
		setIsExtended( false );
	}, [] );
	const clear = useCallback( () => change( [] ), [ change ] );
	const extend = useCallback( () => setIsExtended( true ), [] );

	useEffect( clear, [ query, clear ] );

	return {
		selection,
		change,
		clear,
		extend,
		isPage,
		isAll: isPage && isExtended,
	};
}

/**
 * Make actions apply to every matching file while they're all selected.
 *
 * Each row's own buttons still apply only to that row.
 *
 * @param {Object[]} actions   DataViews actions.
 * @param {Function} chooseAll Called with an action, to do it to every matching file.
 * @param {Function} chooseOne Called with an action that has a dialog and the row to do it to.
 * @return {Object[]} DataViews actions.
 */
export function forAllMatching( actions, chooseAll, chooseOne ) {
	return actions.map( ( action ) => {
		if ( ! action.supportsBulk ) {
			return action;
		}

		// An action with a dialog can't also have a callback.
		const { RenderModal, callback, ...rest } = action;
		return {
			...rest,
			callback: ( items, context ) => {
				if ( items.length > 1 ) {
					return chooseAll( action );
				}
				return RenderModal
					? chooseOne( action, items[ 0 ] )
					: callback( items, context );
			},
		};
	} );
}

/**
 * Tools → Unused Media.
 */

import { createRoot } from '@wordpress/element';

import App from './components/App';
import './index.scss';

const root = document.getElementById( 'media-manager-unused' );

if ( root ) {
	createRoot( root ).render( <App { ...window.mediaManagerUnused } /> );
}

const defaultConfig = require( '@wordpress/scripts/config/jest-unit.config' );

module.exports = {
	...defaultConfig,
	setupFilesAfterEnv: [
		...( defaultConfig.setupFilesAfterEnv || [] ),
		'<rootDir>/src/admin/setup-tests.js',
	],
	// @wordpress/element ships its own React 18 alongside a root React 19.
	// Resolve every import to element's copy so components that use hooks
	// render under Testing Library with a single React.
	moduleNameMapper: {
		...( defaultConfig.moduleNameMapper || {} ),
		'^react$': '<rootDir>/node_modules/@wordpress/element/node_modules/react',
		'^react/(.*)$':
			'<rootDir>/node_modules/@wordpress/element/node_modules/react/$1',
		'^react-dom$':
			'<rootDir>/node_modules/@wordpress/element/node_modules/react-dom',
		'^react-dom/(.*)$':
			'<rootDir>/node_modules/@wordpress/element/node_modules/react-dom/$1',
	},
};

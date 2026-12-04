import { render } from '@testing-library/react';
import QuickActions from './QuickActions';

/**
 * The "Additional Services" shortcut opens the add-on screen the menu uses
 * (admin.php?page=mhm-rentiva-addons), not the plain WordPress post list
 * that screen replaced.
 */
describe( 'dashboard quick actions', () => {
	test( 'Additional Services opens the add-on screen', () => {
		const { getByText } = render( <QuickActions adminUrl="https://example.test/wp-admin/" /> );
		const link = getByText( 'Additional Services' ).closest( 'a' );

		expect( link.getAttribute( 'href' ) ).toBe( 'https://example.test/wp-admin/admin.php?page=mhm-rentiva-addons' );
	} );
} );

/**
 * A row the staff add to the handover box names the box's own form, as the
 * fields PHP draws do (HandoverMetaBox::own_fields): left to WordPress' edit
 * form, Enter in it would save the booking and drop what was typed in the box.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const source = fs.readFileSync( path.join( __dirname, '../../assets/js/admin/handover.js' ), 'utf8' );

function draw() {
	document.body.innerHTML = `
		<form id="post"><div data-mhm-handover data-booking="7"><div data-mhm-handover-form>
			<div><ol class="mhm-handover__rows" data-list="damages" data-keys="area,note"></ol>
			<button type="button" data-mhm-handover-add="damages">+</button></div>
			<div><ol class="mhm-handover__rows" data-list="drivers"></ol>
			<button type="button" data-mhm-handover-add="drivers">+</button></div>
		</div></div></form>
		<form id="mhm-handover-form"></form>`;
	window.mhmHandover = { formId: 'mhm-handover-form', area: 'Where', note: 'Note', driver: 'Driver', seen: 'Seen', classOk: 'Class', remove: 'Remove' };
}

test.each( [ [ 'damages', 2 ], [ 'drivers', 3 ] ] )( 'an added %s row does not belong to the edit form', ( list, count ) => {
	draw();
	window.eval( source );
	document.querySelector( `[data-mhm-handover-add="${ list }"]` ).click();

	const fields = [ ...document.querySelectorAll( `[data-list="${ list }"] input, [data-list="${ list }"] textarea` ) ];
	expect( fields.length ).toBeGreaterThanOrEqual( count );
	fields.forEach( ( field ) => expect( field.form.id ).toBe( 'mhm-handover-form' ) );
} );

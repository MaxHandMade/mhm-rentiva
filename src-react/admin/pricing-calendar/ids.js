/** Element ids that focus is sent to from another component. */
const PREFIX = 'mhm-pricing-calendar';

export const SWITCH_ID = `${ PREFIX }-enabled`;
export const addId = ( kind ) => `${ PREFIX }-add-${ kind }`;
export const editId = ( id ) => `${ PREFIX }-edit-${ id }`;

import { Component } from '@wordpress/element';
import { report } from '../columns';

const Content = ( { render } ) => render();

/**
 * One header, cell or field of an extension column. What fails in there stays
 * in there: the rest of the screen holds a draft that is not saved yet. The
 * next render of the screen tries it again, since the period may have changed.
 *
 * @param {Object}   props
 * @param {string}   props.columnKey  For the log.
 * @param {Function} props.render     Returns what to show.
 * @param {string}   [props.fallback] Shown instead after a failure.
 */
export default class ColumnPart extends Component {
	state = { failed: false };

	static getDerivedStateFromError() {
		return { failed: true };
	}

	componentDidCatch( error ) {
		report( new Error( `Pricing calendar column "${ this.props.columnKey }" failed: ${ error }`, { cause: error } ) );
	}

	// A failure updates the state only, so this cannot loop.
	componentDidUpdate( { render } ) {
		if ( this.state.failed && render !== this.props.render ) {
			this.setState( { failed: false } );
		}
	}

	render() {
		return this.state.failed ? this.props.fallback ?? null : <Content render={ this.props.render } />;
	}
}

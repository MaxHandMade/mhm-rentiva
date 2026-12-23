import { Component } from '@wordpress/element';

const Content = ( { render } ) => render();

/**
 * One header, cell or field of an extension column. What fails in there stays
 * in there: the rest of the screen holds a draft that is not saved yet.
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
		// eslint-disable-next-line no-console -- The column's author has to find it.
		console.error( `Pricing calendar column "${ this.props.columnKey }" failed.`, error );
	}

	render() {
		return this.state.failed ? this.props.fallback ?? null : <Content render={ this.props.render } />;
	}
}

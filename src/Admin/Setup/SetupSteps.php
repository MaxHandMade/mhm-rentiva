<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Setup;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The steps of the setup wizard.
 *
 * The plugin brings five. A theme that builds the whole site puts its own in
 * their place through `mhmrentiva_setup_steps`; the wizard then draws, links
 * and saves only what is registered here.
 *
 * @since 6.8.0
 */
final class SetupSteps {

	/**
	 * Version of the contract below. Raised only when a step written for the
	 * previous version would stop working.
	 */
	public const API_VERSION = 1;

	/**
	 * The registered steps, in order.
	 *
	 * @return array<string, array{id:string,label:string,render:callable,is_complete:callable,save:?callable,capability:string,enqueue:?callable}>
	 */
	public static function all(): array
	{
		$defaults = SetupWizard::default_steps();

		/**
		 * Filters the steps of the setup wizard.
		 *
		 * Each entry is keyed by its id (as `sanitize_key()` leaves it, not a number) and holds:
		 * - label:       string, shown in the step bar.
		 * - render:      callable, prints the body of the step.
		 * - is_complete: callable, returns whether the step is done.
		 * - capability:  string, needed to see and to save the step.
		 * - save:        callable or null, the `admin_post_*` handler of the step's
		 *                form. Null for a step that saves through its own endpoint.
		 * - enqueue:     callable or null, loads the assets; runs only while the
		 *                step is open.
		 *
		 * An entry that misses one of the first four is dropped. An empty result
		 * brings the plugin's own steps back.
		 *
		 * @since 6.8.0
		 *
		 * @param array<string, array<string, mixed>> $steps       The plugin's own steps.
		 * @param int                                 $api_version Version of this contract.
		 */
		$filtered = apply_filters('mhmrentiva_setup_steps', $defaults, self::API_VERSION);

		$steps = array();
		foreach (is_array($filtered) ? $filtered : array() as $id => $step) {
			$valid = self::validate( (string) $id, $step);
			if (null === $valid) {
				_doing_it_wrong(
					'mhmrentiva_setup_steps',
					esc_html(sprintf('The setup step "%s" was left out: it needs a matching id, a label, a capability, and callable render and is_complete.', (string) $id)),
					'6.8.0'
				);
				continue;
			}
			$steps[ $valid['id'] ] = $valid;
		}

		return array() === $steps ? $defaults : $steps;
	}

	/**
	 * One step, or null when it is not registered.
	 *
	 * @return array{id:string,label:string,render:callable,is_complete:callable,save:?callable,capability:string,enqueue:?callable}|null
	 */
	public static function get(string $id): ?array
	{
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Id of the first step.
	 */
	public static function first(): string
	{
		return (string) array_key_first(self::all());
	}

	/**
	 * Id of the step after this one; '' after the last one or an unknown one.
	 */
	public static function next(string $id): string
	{
		$ids      = array_keys(self::all());
		$position = array_search($id, $ids, true);

		return false === $position ? '' : (string) ( $ids[ $position + 1 ] ?? '' );
	}

	/**
	 * @param mixed $step
	 * @return array{id:string,label:string,render:callable,is_complete:callable,save:?callable,capability:string,enqueue:?callable}|null
	 */
	private static function validate(string $id, $step): ?array
	{
		// A number is what an entry added without a key gets; PHP would hand it back as an integer.
		if ('' === $id || is_numeric($id) || sanitize_key($id) !== $id || ! is_array($step)) {
			return null;
		}

		$step += array(
			'id'          => $id,
			'label'       => '',
			'render'      => null,
			'is_complete' => null,
			'save'        => null,
			'capability'  => '',
			'enqueue'     => null,
		);

		$usable = $step['id'] === $id
			&& is_string($step['label']) && '' !== $step['label']
			&& is_string($step['capability']) && '' !== $step['capability']
			&& is_callable($step['render'])
			&& is_callable($step['is_complete'])
			&& ( null === $step['save'] || is_callable($step['save']) )
			&& ( null === $step['enqueue'] || is_callable($step['enqueue']) );

		return $usable ? $step : null;
	}
}

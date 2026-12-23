<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PricingCalendar;

use WP_Error;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Turns an untrusted calendar payload into the exact array to store. Writes
 * nothing: the save and the live preview both call it.
 *
 * The caller compares serialized bytes, so what the client did not change
 * keeps its stored value and type (JSON turns 1.0 into 1). It is not checked
 * either: the migration carries values and rows the rules below would refuse,
 * and they must not block saving something else. A period that differs in any
 * field is checked in full.
 */
final class PricingCalendarValidator {

	public const ERROR_CODE = 'mhmrentiva_invalid_calendar';

	private const MIN_MULTIPLIER  = 0.1;
	private const MAX_MULTIPLIER  = 100.0;
	private const MAX_NAME_LENGTH = 100;

	/** Overlap checking compares every pair of periods. */
	private const MAX_PERIODS = 200;

	/** More would not help the manager, and the live preview sends them on every edit. */
	private const MAX_OVERLAPS_PER_ROW = 3;

	/** Limits of one owner's `extensions` value: serialized bytes, array levels. */
	private const MAX_EXTENSION_BYTES = 65536;
	private const MAX_EXTENSION_DEPTH = 4;

	/** A leap year: 02-29 is a valid end of a yearly range. */
	private const LEAP_YEAR = 2028;

	/**
	 * Field errors in payload order.
	 *
	 * @var list<array{path: string, message: string}>
	 */
	private array $errors = array();

	/**
	 * Stored periods by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $stored_periods = array();

	/**
	 * Temporary id => generated id.
	 *
	 * @var array<string, string>
	 */
	private array $id_map = array();

	/** False once a row's id could not be resolved. */
	private bool $ids_resolved = true;

	private function __construct()
	{
	}

	/**
	 * @param array<string, mixed> $payload The client's calendar.
	 * @param array<string, mixed> $stored  The stored calendar, or PricingCalendar::explicit_default().
	 * @return array{calendar: array<string, mixed>, id_map: array<string, string>, deleted_ids: list<string>}|WP_Error
	 *         The error carries array( 'status' => 400, 'fields' => list of {path, message} ).
	 */
	public static function validate(array $payload, array $stored)
	{
		return ( new self() )->run($payload, $stored);
	}

	/**
	 * The name of a period as the calendar screen shows it: a built-in season
	 * in the current language, and " (n)" for the later parts of a season the
	 * migration had to split.
	 *
	 * @param array<string, mixed> $period
	 */
	public static function period_label(array $period): string
	{
		$name = is_string($period['name'] ?? null) ? $period['name'] : '';
		switch ($period['preset'] ?? null) {
			case 'spring':
				$name = __('Spring', 'mhm-rentiva');
				break;
			case 'summer':
				$name = __('Summer', 'mhm-rentiva');
				break;
			case 'autumn':
				$name = __('Autumn', 'mhm-rentiva');
				break;
			case 'winter':
				$name = __('Winter', 'mhm-rentiva');
				break;
		}

		$part = $period['part'] ?? 1;
		if (is_int($part) && $part > 1) {
			/* translators: 1: season name, 2: part number of a season that is split over the year. */
			return sprintf(__('%1$s (%2$d)', 'mhm-rentiva'), $name, $part);
		}
		return $name;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $stored
	 * @return array{calendar: array<string, mixed>, id_map: array<string, string>, deleted_ids: list<string>}|WP_Error
	 */
	private function run(array $payload, array $stored)
	{
		foreach ($stored['periods'] as $period) {
			$this->stored_periods[ $period['id'] ] = $period;
		}

		$enabled = $payload['enabled'] ?? null;
		if (! is_bool($enabled)) {
			$this->error('enabled', __('Choose whether the calendar prices are on or off.', 'mhm-rentiva'));
		}

		$base = $this->multiplier($payload['base_multiplier'] ?? null, $stored['base_multiplier'], 'base_multiplier');

		$sent     = is_array($payload['weekdays'] ?? null) ? $payload['weekdays'] : array();
		$weekdays = array();
		for ($day = 1; $day <= 7; $day++) {
			$weekdays[ $day ] = $this->multiplier($sent[ $day ] ?? null, $stored['weekdays'][ $day ], 'weekdays.' . $day);
		}

		$periods     = $this->periods($payload['periods'] ?? null);
		$deleted_ids = array_values(array_diff(array_map('strval', array_keys($this->stored_periods)), array_column($periods, 'id')));

		// An owner translates its temporary ids with the map, so it cannot judge
		// its data while the map is incomplete.
		$extensions = $this->ids_resolved ? $this->extensions($stored['extensions'], $payload, $deleted_ids) : array();

		if (array() !== $this->errors) {
			return new WP_Error(
				self::ERROR_CODE,
				__('Some fields need your attention.', 'mhm-rentiva'),
				array(
					'status' => 400,
					'fields' => $this->errors,
				)
			);
		}

		return array(
			// Key order is part of the stored bytes: as PricingCalendar::explicit_default().
			'calendar'    => array(
				'version'         => 1,
				'enabled'         => $enabled,
				'base_multiplier' => $base,
				'weekdays'        => $weekdays,
				'periods'         => $periods,
				'extensions'      => $extensions,
			),
			'id_map'      => $this->id_map,
			'deleted_ids' => $deleted_ids,
		);
	}

	/**
	 * The periods to store, in the client's order. Rows that cannot be read
	 * are left out; an error is recorded for each.
	 *
	 * @param mixed $sent
	 * @return list<array<string, mixed>>
	 */
	private function periods($sent): array
	{
		// A missing list must not read as "delete every period".
		if (! is_array($sent) || ! array_is_list($sent)) {
			$this->ids_resolved = false;
			$this->error('periods', __('The list of periods could not be read. Reload the page and try again.', 'mhm-rentiva'));
			return array();
		}
		if (count($sent) > self::MAX_PERIODS) {
			$this->ids_resolved = false;
			$this->error(
				'periods',
				/* translators: %s: the largest number of periods the calendar can hold. */
				sprintf(__('The calendar can hold at most %s periods.', 'mhm-rentiva'), number_format_i18n(self::MAX_PERIODS))
			);
			return array();
		}

		$periods    = array();
		$comparable = array();
		$seen       = array();
		foreach ($sent as $index => $row) {
			$path = 'periods.' . $index;
			if (! is_array($row)) {
				$this->ids_resolved = false;
				$this->error($path, self::unreadable_period());
				continue;
			}

			$sent_id = is_string($row['id'] ?? null) ? $row['id'] : '';
			if (isset($seen[ $sent_id ])) {
				$this->ids_resolved = false;
				$this->error($path . '.id', __('This period is listed more than once.', 'mhm-rentiva'));
				continue;
			}
			if ('' !== $sent_id) {
				$seen[ $sent_id ] = true;
			}

			$old     = $this->stored_periods[ $sent_id ] ?? null;
			$id      = null !== $old ? $sent_id : $this->new_id($sent_id, $path . '.id');
			$period  = null !== $old && self::is_untouched($row, $old) ? $old : $this->period($id, $row, $old, $path);
			$changed = $period !== $old;

			$periods[] = $period;
			if (self::has_valid_dates($period)) {
				$comparable[] = array(
					'path'    => $path . '.start',
					'period'  => $period,
					'changed' => $changed,
				);
			}
		}

		$this->check_overlaps($comparable);
		return $periods;
	}

	/**
	 * The permanent id of a row that is not stored yet; '' with an error when
	 * the row does not carry a temporary id.
	 */
	private function new_id(string $sent_id, string $path): string
	{
		if (1 === preg_match('/^tmp_[0-9]+$/D', $sent_id)) {
			do {
				$id = 'p_' . bin2hex(random_bytes(4));
				// Ids this save deletes stay reserved too: data kept elsewhere for
				// a deleted period must not attach to a new one. Nothing records
				// the ids of earlier deletions; an owner removes its data on
				// mhmrentiva_pricing_calendar_saved.
			} while (isset($this->stored_periods[ $id ]) || in_array($id, $this->id_map, true));

			$this->id_map[ $sent_id ] = $id;
			return $id;
		}

		$this->ids_resolved = false;
		$this->error(
			$path,
			1 === preg_match('/^p_[0-9a-f]{8}$/D', $sent_id)
				? __('This period no longer exists. Reload the page to see the current calendar.', 'mhm-rentiva')
				: self::unreadable_period()
		);
		return '';
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $old
	 */
	private static function is_untouched(array $row, array $old): bool
	{
		return ( $row['kind'] ?? null ) === $old['kind']
			&& ( $row['start'] ?? null ) === $old['start']
			&& ( $row['end'] ?? null ) === $old['end']
			&& self::number($row['multiplier'] ?? null) === self::number($old['multiplier'])
			&& self::is_same_name($row, $old);
	}

	/**
	 * Whether the row still carries the stored name; whitespace that cleaning
	 * removes is not a rename.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $old
	 */
	private static function is_same_name(array $row, array $old): bool
	{
		$stored = $old['name'] ?? '';
		$sent   = $row['name'] ?? '';
		return $sent === $stored || ( is_string($sent) && sanitize_text_field($sent) === $stored );
	}

	/**
	 * Check every field of a new or changed row.
	 *
	 * @param array<string, mixed>      $row
	 * @param array<string, mixed>|null $old The stored row, null for a new one.
	 * @return array<string, mixed>
	 */
	private function period(string $id, array $row, ?array $old, string $path): array
	{
		$kind = $row['kind'] ?? null;
		if (null !== $old && $kind !== $old['kind']) {
			$this->error($path . '.kind', __('A saved season cannot become a special period, or the other way round. Delete it and add a new one.', 'mhm-rentiva'));
			$kind = null;
		} elseif (! in_array($kind, array( 'range', 'special' ), true)) {
			$this->error($path . '.kind', __('Choose a season or a special period.', 'mhm-rentiva'));
			$kind = null;
		}

		$period = array(
			'id'   => $id,
			'kind' => $kind,
			'name' => is_string($row['name'] ?? null) ? sanitize_text_field($row['name']) : '',
		);
		if (null !== $old && self::is_same_name($row, $old)) {
			$period['name'] = $old['name'] ?? '';
			// Only the stored row says which built-in season this is.
			$period += array_intersect_key($old, array_flip(array( 'preset', 'part' )));
		} elseif (mb_strlen($period['name'], 'UTF-8') > self::MAX_NAME_LENGTH) {
			$this->error(
				$path . '.name',
				/* translators: %s: the largest number of characters. */
				sprintf(__('The name can have at most %s characters.', 'mhm-rentiva'), number_format_i18n(self::MAX_NAME_LENGTH))
			);
		}
		if ('' === $period['name']) {
			$this->error($path . '.name', __('Enter a name.', 'mhm-rentiva'));
		}

		$valid = true;
		foreach (array( 'start', 'end' ) as $field) {
			$period[ $field ] = is_string($row[ $field ] ?? null) ? $row[ $field ] : '';
			// Without a kind there is no date format to check against.
			if (null !== $kind && ! self::is_date($kind, $period[ $field ])) {
				$valid = false;
				$this->error(
					$path . '.' . $field,
					'range' === $kind ? __('Please enter a valid day and month.', 'mhm-rentiva') : __('Please enter a valid date.', 'mhm-rentiva')
				);
			}
		}
		if ($valid && 'special' === $kind && strcmp($period['end'], $period['start']) < 0) {
			$this->error($path . '.end', __('The end date cannot be before the start date.', 'mhm-rentiva'));
		}

		$period['multiplier'] = $this->multiplier($row['multiplier'] ?? null, null, $path . '.multiplier');

		return $period;
	}

	/**
	 * A checked multiplier; the stored value itself when it did not change.
	 *
	 * @param mixed $sent
	 * @param mixed $stored Null when there is nothing to keep.
	 * @return mixed
	 */
	private function multiplier($sent, $stored, string $path)
	{
		$number = self::number($sent);
		if (null !== $number && self::number($stored) === $number) {
			return $stored;
		}
		if (null === $number || $number < self::MIN_MULTIPLIER || $number > self::MAX_MULTIPLIER) {
			$this->error(
				$path,
				sprintf(
					/* translators: 1: smallest multiplier, 2: largest multiplier. */
					__('Enter a multiplier between %1$s and %2$s.', 'mhm-rentiva'),
					number_format_i18n(self::MIN_MULTIPLIER, 1),
					number_format_i18n(self::MAX_MULTIPLIER)
				)
			);
		}
		return $number;
	}

	/**
	 * @param mixed $value
	 */
	private static function number($value): ?float
	{
		if (! ( is_int($value) || is_float($value) || is_string($value) ) || ! is_numeric($value)) {
			return null;
		}
		$number = (float) $value;
		return is_finite($number) ? $number : null;
	}

	/**
	 * A real `MM-DD` (range) or `YYYY-MM-DD` (special) day.
	 */
	private static function is_date(string $kind, string $value): bool
	{
		if ('range' === $kind) {
			$value = self::LEAP_YEAR . '-' . $value;
		}
		return 1 === preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $part)
			&& checkdate( (int) $part[2], (int) $part[3], (int) $part[1]);
	}

	/**
	 * @param array<string, mixed> $period
	 */
	private static function has_valid_dates(array $period): bool
	{
		return null !== $period['kind']
			&& self::is_date($period['kind'], $period['start'])
			&& self::is_date($period['kind'], $period['end'])
			&& ( 'range' === $period['kind'] || strcmp($period['start'], $period['end']) <= 0 );
	}

	/**
	 * Periods of one kind may not share a day. Two stored rows that already
	 * did are left alone; otherwise every new or changed row of the pair gets
	 * the error, for the first few periods it meets.
	 *
	 * @param list<array{path: string, period: array<string, mixed>, changed: bool}> $rows Rows with valid dates.
	 */
	private function check_overlaps(array $rows): void
	{
		$messages = array();
		foreach ($rows as $i => $row) {
			if (! $row['changed']) {
				continue;
			}
			$found = 0;
			foreach ($rows as $j => $other) {
				if ($i === $j || $row['period']['kind'] !== $other['period']['kind'] || ! self::share_a_day($row['period'], $other['period'])) {
					continue;
				}
				// Built once per named period: formatting dates for every pair is slow.
				$messages[ $j ] ??= self::overlap_message($other['period']);
				$this->error($row['path'], $messages[ $j ]);
				if (++$found >= self::MAX_OVERLAPS_PER_ROW) {
					break;
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $other A period with valid dates.
	 */
	private static function overlap_message(array $other): string
	{
		$label = self::period_label($other);
		$start = self::display_date($other['kind'], $other['start']);
		$end   = self::display_date($other['kind'], $other['end']);

		if ('' === $label) {
			/* translators: 1: first day of another period, 2: its last day. */
			return sprintf(__('Overlaps a period without a name (%1$s → %2$s).', 'mhm-rentiva'), $start, $end);
		}
		/* translators: 1: name of another period, 2: its first day, 3: its last day. */
		return sprintf(__('Overlaps %1$s (%2$s → %3$s).', 'mhm-rentiva'), $label, $start, $end);
	}

	/**
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function share_a_day(array $a, array $b): bool
	{
		foreach (self::spans($a) as $first) {
			foreach (self::spans($b) as $second) {
				if (strcmp($first[0], $second[1]) <= 0 && strcmp($second[0], $first[1]) <= 0) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The period as start/end pairs that never wrap: a yearly range that passes
	 * New Year is two.
	 *
	 * @param array<string, mixed> $period
	 * @return list<array{string, string}>
	 */
	private static function spans(array $period): array
	{
		if (strcmp($period['start'], $period['end']) <= 0) {
			return array( array( $period['start'], $period['end'] ) );
		}
		return array( array( $period['start'], '12-31' ), array( '01-01', $period['end'] ) );
	}

	/**
	 * A day in the site's language: with the site's date format, or without a
	 * year for a yearly range.
	 */
	public static function display_date(string $kind, string $value): string
	{
		$is_range = 'range' === $kind;
		$day      = new \DateTimeImmutable( ( $is_range ? self::LEAP_YEAR . '-' : '' ) . $value, new \DateTimeZone('UTC'));
		$format   = $is_range
			/* translators: PHP date format for a day and month without a year, e.g. "1 December". See https://www.php.net/manual/datetime.format.php */
			? _x('j F', 'day and month date format', 'mhm-rentiva')
			: (string) get_option('date_format', 'Y-m-d');
		return (string) wp_date($format, $day->getTimestamp(), $day->getTimezone());
	}

	/**
	 * The `extensions` to store. The client's value is never stored: only an
	 * owner's callback can change its key, so without one the stored data stays.
	 *
	 * @param array<string, mixed> $stored
	 * @param array<string, mixed> $payload
	 * @param list<string>         $deleted_ids
	 * @return array<string, mixed>
	 */
	private function extensions(array $stored, array $payload, array $deleted_ids): array
	{
		/**
		 * Filters the data other plugins keep in the pricing calendar.
		 *
		 * Runs on every save and every live preview, so a callback must not
		 * write anything. It reads its own key from $payload['extensions'],
		 * replaces temporary ids using $id_map, drops deleted ids and returns
		 * $extensions with only its own key changed. $payload is the client's
		 * raw request; its other fields may still be refused.
		 *
		 * To refuse the data return a WP_Error; its data may hold
		 * array( 'fields' => array( array( 'path' => 'extensions.owner.field', 'message' => '...' ) ) ).
		 * For an error in one period's data, end the path with the period id the
		 * client sent (a temporary one included): the period's form then shows it.
		 *
		 * @param array    $extensions  The stored extensions, by owner.
		 * @param array    $payload     The client's calendar.
		 * @param string[] $id_map      Temporary period id => permanent id.
		 * @param string[] $deleted_ids Stored period ids the client removed.
		 */
		$extensions = apply_filters('mhmrentiva_pricing_calendar_extensions', $stored, $payload, $this->id_map, $deleted_ids);

		if ($extensions instanceof WP_Error) {
			$this->owner_errors($extensions);
			return array();
		}
		if (! is_array($extensions)) {
			$this->error('extensions', self::bad_extension());
			return array();
		}

		foreach ($extensions as $owner => $value) {
			if (array_key_exists($owner, $stored) && $stored[ $owner ] === $value) {
				continue;
			}
			// The type check comes first: serialize() throws on a closure.
			if (! self::is_plain_data($value, self::MAX_EXTENSION_DEPTH)
				|| strlen(serialize($value)) > self::MAX_EXTENSION_BYTES // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Measures the size this value takes in the stored option.
			) {
				$this->error('extensions.' . $owner, self::bad_extension());
			}
		}

		return $extensions;
	}

	/**
	 * Take over the field errors of an owner; its plain messages when it sent none.
	 */
	private function owner_errors(WP_Error $error): void
	{
		$data   = $error->get_error_data();
		$fields = is_array($data) && is_array($data['fields'] ?? null) ? $data['fields'] : array();
		$found  = false;
		foreach ($fields as $field) {
			if (is_array($field) && is_string($field['path'] ?? null) && is_string($field['message'] ?? null)) {
				$this->error($field['path'], $field['message']);
				$found = true;
			}
		}
		if ($found) {
			return;
		}

		$message = implode(' ', array_filter($error->get_error_messages(), 'is_string'));
		$this->error('extensions', '' !== $message ? $message : self::bad_extension());
	}

	/**
	 * Scalars, null and arrays at most $levels deep. No objects: the option is
	 * unserialized on every read.
	 *
	 * @param mixed $value
	 */
	private static function is_plain_data($value, int $levels): bool
	{
		if (! is_array($value)) {
			return null === $value || ( is_scalar($value) && ( ! is_float($value) || is_finite($value) ) );
		}
		if (0 === $levels) {
			return false;
		}
		foreach ($value as $item) {
			if (! self::is_plain_data($item, $levels - 1)) {
				return false;
			}
		}
		return true;
	}

	private static function unreadable_period(): string
	{
		return __('This period could not be read. Reload the page and try again.', 'mhm-rentiva');
	}

	private static function bad_extension(): string
	{
		return __('Another plugin sent calendar data that is not valid or is too large.', 'mhm-rentiva');
	}

	private function error(string $path, string $message): void
	{
		$this->errors[] = array(
			'path'    => $path,
			'message' => $message,
		);
	}
}

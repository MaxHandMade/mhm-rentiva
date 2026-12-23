<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PricingCalendar;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What a calendar draft would charge, for the calendar screen (spec §8.2).
 *
 * The rules come from the pricing resolver and the amounts from
 * RentalPricing, so the screen cannot show a price a booking would not get.
 * Writes nothing.
 */
final class PricingCalendarPreview {

	private const MONTHS = 12;

	/**
	 * The rule of every day from the 1st of this month, 12 calendar months,
	 * as if the period switch were on.
	 *
	 * @param array<string, mixed>  $draft  A validated calendar.
	 * @param array<string, mixed>  $stored The stored calendar it would replace.
	 * @param array<string, string> $id_map The client's temporary id => id in $draft.
	 * @return list<array{date: string, kind: string, value: float, period_id: ?string, source: string, label: ?string, saved: bool}>
	 *         `saved` is false on a day whose period is new or edited.
	 */
	public static function days(array $draft, array $stored, array $id_map): array
	{
		$client_ids     = array_flip($id_map);
		$stored_periods = array_column($stored['periods'], null, 'id');
		$periods        = array();
		foreach ($draft['periods'] as $period) {
			$id             = $period['id'];
			$periods[ $id ] = array(
				'id'    => $client_ids[ $id ] ?? $id,
				'label' => PricingCalendarValidator::period_label($period),
				'saved' => ( $stored_periods[ $id ] ?? null ) === $period,
			);
		}

		$first = new \DateTimeImmutable(SiteTime::month_start(), new \DateTimeZone('UTC'));
		$count = (int) $first->diff($first->modify('+' . self::MONTHS . ' months'))->days;
		$dates = array();
		for ($i = 0; $i < $count; $i++) {
			$dates[] = $first->modify("+{$i} day")->format('Y-m-d');
		}

		return PricingCalendar::with_calendar(
			self::switched_on($draft),
			static function () use ($dates, $periods): array {
				$days = array();
				foreach ($dates as $date) {
					$rule   = self::rule($date);
					$period = $periods[ (string) $rule['period_id'] ] ?? null;
					$days[] = array(
						'date'      => $date,
						'kind'      => $rule['kind'],
						'value'     => $rule['value'],
						'period_id' => $period['id'] ?? null,
						'source'    => $rule['source'],
						'label'     => $period['label'] ?? null,
						'saved'     => $period['saved'] ?? true,
					);
				}
				return $days;
			},
			// Any price: the screen asks for a vehicle that has one.
			1.0
		);
	}

	/**
	 * What one day costs under the draft, under the stored calendar, and
	 * under the draft with its period switch on.
	 *
	 * @param array<string, mixed>      $draft  A validated calendar.
	 * @param array<string, mixed>|null $stored Null when nothing can be priced from what is stored.
	 * @param string                    $date   A real `Y-m-d`.
	 * @return array<string, mixed> date, weekday_label, draft, saved (null without $stored),
	 *                              if_enabled (null when the draft's switch is on).
	 */
	public static function lookup(array $draft, ?array $stored, string $date, float $price_per_day): array
	{
		return array(
			'date'          => $date,
			'weekday_label' => self::weekday_label($date),
			'draft'         => self::price($draft, $date, $price_per_day),
			'saved'         => null === $stored ? null : self::price($stored, $date, $price_per_day),
			'if_enabled'    => $draft['enabled'] ? null : self::price(self::switched_on($draft), $date, $price_per_day),
		);
	}

	/**
	 * One day's price and the steps that lead to it, in the order the engine
	 * applies them; a step that changes nothing is left out.
	 *
	 * @param array<string, mixed> $calendar
	 * @return array{steps: list<array{label: string, value: float, type: string}>, total: float}
	 */
	private static function price(array $calendar, string $date, float $price_per_day): array
	{
		$rule    = PricingCalendar::with_calendar($calendar, static fn(): array => self::rule($date), $price_per_day);
		$base    = RentalPricing::base_multiplier($calendar);
		$weekday = PricingCalendar::weekday_multiplier($calendar, (int) self::noon($date)->format('N'));
		$day     = RentalPricing::day_price($rule, RentalPricing::daily_price($price_per_day, $base), $weekday);

		$names = array_column($calendar['periods'], null, 'id');
		$name  = isset($names[ (string) $rule['period_id'] ])
			? PricingCalendarValidator::period_label($names[ (string) $rule['period_id'] ])
			: __('Price rule of another plugin', 'mhm-rentiva');

		$steps = array();
		if ('fixed' === $rule['kind']) {
			$steps[] = self::step($name, $rule['value'], 'fixed');
		} else {
			if (1.0 !== $base) {
				$steps[] = self::step(__('Base price multiplier', 'mhm-rentiva'), $base, 'base');
			}
			if (1.0 !== $rule['value']) {
				$steps[] = self::step($name, $rule['value'], 'period');
			}
		}
		if (1.0 !== $day['weekday_multiplier']) {
			$steps[] = self::step(self::weekday_label($date), $day['weekday_multiplier'], 'weekday');
		}

		return array(
			'steps' => $steps,
			'total' => $day['standard'] + $day['extra'],
		);
	}

	/**
	 * @return array{label: string, value: float, type: string}
	 */
	private static function step(string $label, float $value, string $type): array
	{
		return array(
			'label' => $label,
			'value' => $value,
			'type'  => $type,
		);
	}

	/**
	 * The rule of a day for no vehicle in particular.
	 *
	 * @return array{kind: string, value: float, period_id: ?string, source: string, weekday: bool}
	 */
	private static function rule(string $date): array
	{
		return PricingCalendar::rule_for_date(
			0,
			$date,
			array(
				'start_ts'   => 0,
				'days'       => 0,
				'vehicle_id' => 0,
				'booking_id' => null,
				'booked_ts'  => time(),
				'purpose'    => 'preview',
			)
		);
	}

	/**
	 * @param array<string, mixed> $calendar
	 * @return array<string, mixed>
	 */
	private static function switched_on(array $calendar): array
	{
		$calendar['enabled'] = true;
		return $calendar;
	}

	private static function weekday_label(string $date): string
	{
		$noon = self::noon($date);
		return (string) wp_date('l', $noon->getTimestamp(), $noon->getTimezone());
	}

	private static function noon(string $date): \DateTimeImmutable
	{
		return new \DateTimeImmutable($date . ' 12:00', new \DateTimeZone('UTC'));
	}
}

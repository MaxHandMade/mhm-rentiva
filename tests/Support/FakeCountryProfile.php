<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\CountryProfile\CountryProfile;

/**
 * A minimal country profile for the tests: counts its register() calls.
 */
final class FakeCountryProfile implements CountryProfile
{
	public int $registered = 0;

	public function __construct(private string $code)
	{
	}

	public function id(): string
	{
		return $this->code;
	}

	public function label(): string
	{
		return 'Fake ' . $this->code;
	}

	public function recommended(): array
	{
		return array();
	}

	public function fields(): array
	{
		return array();
	}

	public function register(): void
	{
		++$this->registered;
	}
}

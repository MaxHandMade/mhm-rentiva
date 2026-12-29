<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * The visitor's side of a password-protected vehicle: the cookie WordPress
 * sets once the password form has been sent.
 */
trait VehiclePassword
{
	private function enter_password(string $password): void
	{
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = wp_slash(( new \PasswordHash(8, true) )->HashPassword($password));
	}

	private function forget_password(): void
	{
		unset($_COOKIE[ 'wp-postpass_' . COOKIEHASH ]);
	}
}

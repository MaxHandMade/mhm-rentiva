<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A booking's lock could not be had in time: somebody else is deciding on the
 * booking right now. Nothing was decided; the caller tries again later.
 */
final class BookingMutexBusy extends \RuntimeException {

}

<?php
/**
 * Test template: prints the sealed document the way the real templates do.
 *
 * @package MHMRentiva
 */

defined( 'ABSPATH' ) || exit;
?>
<p>Document follows.</p>
<?php echo $data['legal_document']['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already passed through wp_kses_post(). ?>

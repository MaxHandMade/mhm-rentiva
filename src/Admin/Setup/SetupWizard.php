<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Setup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\FrontendColorsSection;
use MHMRentiva\Admin\Vehicle\Samples\SampleScreen;
use MHMRentiva\Core\Color\RvsColorTokens;



use MHMRentiva\Helpers\Html;

final class SetupWizard {

	use \MHMRentiva\Admin\Core\Traits\AdminHelperTrait;



	public const PAGE_SLUG         = 'mhm-rentiva-setup';
	private const OPTION_COMPLETED = 'mhmrentiva_setup_completed';
	private const OPTION_REDIRECT  = 'mhmrentiva_setup_redirect';

	/**
	 * Set when step 4 has been saved at least once (the summary's evidence;
	 * the currency setting always has a default, so it proves nothing).
	 */
	private const OPTION_FRONTEND_SAVED = 'mhmrentiva_setup_frontend_saved';

	public static function register(): void
	{
		add_action('admin_init', array( self::class, 'maybe_redirect' ));
		add_action('admin_notices', array( self::class, 'show_permalink_notice' ));
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_assets' ));
		add_filter('removable_query_args', array( self::class, 'removable_query_args' ));

		add_action('admin_post_mhmrentiva_setup_create_pages', array( self::class, 'handle_create_pages' ));
		add_action('admin_post_mhmrentiva_setup_save_email', array( self::class, 'handle_save_email' ));
		add_action('admin_post_mhmrentiva_setup_save_frontend', array( self::class, 'handle_save_frontend' ));
		add_action('admin_post_mhmrentiva_setup_finish', array( self::class, 'handle_finish' ));
		add_action('admin_post_mhmrentiva_setup_skip', array( self::class, 'handle_skip' ));
		add_action('admin_post_mhmrentiva_dismiss_permalink_notice', array( self::class, 'handle_dismiss_permalink_notice' ));
	}

	public static function register_menu(): void
	{
		add_submenu_page(
			'mhm-rentiva',
			__('Setup Wizard', 'mhm-rentiva'),
			__('Setup Wizard', 'mhm-rentiva'),
			'manage_options',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	public static function enqueue_assets(string $hook): void
	{
		if (strpos($hook, 'mhm-rentiva-setup') === false) {
			return;
		}

		// The stylesheet reads ui-core tokens, declared on .mhmui-admin by the kit.
		AssetManager::enqueue_kit('admin');
		add_filter('admin_body_class', array( self::class, 'add_body_class' ));

		$css_path = MHMRENTIVA_PLUGIN_DIR . 'assets/css/admin/setup-wizard.css';
		if (file_exists($css_path)) {
			// Literal dependency: the style-token gate reads registrations literally.
			wp_enqueue_style(
				'mhm-rentiva-setup-wizard',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/setup-wizard.css',
				array( 'mhmuicore-admin' ),
				MHMRENTIVA_VERSION . '.' . filemtime($css_path)
			);
		}

		// The samples screen stands in for the step, so the step's own assets stay out.
		if (self::is_samples_view()) {
			if (current_user_can('manage_options')) {
				SampleScreen::enqueue(self::step_url(self::last_step()));
			}
			return;
		}

		$step = SetupSteps::get(self::get_current_step());
		if (null !== $step && null !== $step['enqueue'] && current_user_can($step['capability'])) {
			( $step['enqueue'] )();
		}
	}

	/**
	 * Whether the request asks for "Delete the sample vehicles" in place of a
	 * step. `view` only chooses what is drawn, as `step` does (see
	 * get_current_step()); the screen's own requests are REST calls with a
	 * nonce and a capability check.
	 */
	private static function is_samples_view(): bool
	{
		return 'samples' === sanitize_key(wp_unslash($_GET['view'] ?? ''));
	}

	private static function last_step(): string
	{
		return (string) array_key_last(self::get_steps());
	}

	/**
	 * The Colors field and its preview, as on Settings > Frontend. The saved
	 * palette is attached here because RvsColorTokens::attach_admin() only runs
	 * on the Settings screen.
	 */
	private static function enqueue_step_frontend(): void
	{
		FrontendColorsSection::enqueue_picker_assets();
		RvsColorTokens::attach();
	}

	/**
	 * Core strips one-shot notice flags such as `saved` from the address bar
	 * after a redirect; the accent fallback flag joins them, so a reload does
	 * not show the warning again.
	 *
	 * @param string[] $args
	 * @return string[]
	 */
	public static function removable_query_args(array $args): array
	{
		$args[] = 'mhmrentiva_accent';
		return $args;
	}

	/**
	 * Scope class for the kit's tokens on the wizard screen.
	 */
	public static function add_body_class(string $classes): string
	{
		return $classes . ' mhmui-admin ';
	}

	/**
	 * Notice after a save redirect. The query flags only choose a message;
	 * nothing is authorised by them.
	 */
	private static function render_saved_notice(): void
	{
		$saved  = sanitize_key(wp_unslash($_GET['saved'] ?? ''));
		$accent = sanitize_key(wp_unslash($_GET['mhmrentiva_accent'] ?? ''));

		if ('1' === $saved) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__('Settings saved.', 'mhm-rentiva') . '</p></div>';
		}
		if ('auto' === $accent) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__('No custom color was chosen, so the accent color stays Automatic.', 'mhm-rentiva') . '</p></div>';
		}
	}

	public function render_page(): void
	{
		if (! current_user_can('manage_options')) {
			return;
		}

		// The samples screen belongs to the end of the setup: the bar shows the last step.
		$samples      = self::is_samples_view();
		$current_step = $samples ? self::last_step() : self::get_current_step();
		$steps        = self::get_steps();

		$buttons = array(
			array(
				'text'   => esc_html__('Documentation', 'mhm-rentiva'),
				'url'    => \MHMRentiva\Admin\Core\Utilities\UXHelper::get_docs_url(),
				'class'  => 'button button-secondary',
				'icon'   => 'dashicons-book-alt',
				'target' => '_blank',
			),
		);

		$title = sprintf(
			'%s <span class="version-badge">v%s</span>',
			esc_html( (string) get_admin_page_title()),
			esc_html(MHMRENTIVA_VERSION)
		);

		echo '<div class="wrap mhm-setup-wrapper">';
		$this->render_admin_header($title, $buttons);

		echo '<p>' . esc_html__('Follow the steps below to prepare MHM Rentiva on a fresh WordPress installation. You can re-open this wizard later from the MHM Rentiva menu.', 'mhm-rentiva') . '</p>';

		self::render_saved_notice();
		self::render_step_navigation($steps, $current_step);
		?>
		<div class="mhm-setup-step">
			<?php
			$step = SetupSteps::get($current_step);
			if ($samples) {
				SampleScreen::render();
			} elseif (null !== $step && current_user_can($step['capability'])) {
				( $step['render'] )();
			} else {
				echo '<p>' . esc_html__('You are not allowed to perform this action.', 'mhm-rentiva') . '</p>';
			}
			?>
		</div>
		</div>
		<?php
	}

	private static function render_step_navigation(array $steps, string $current_step): void
	{
		// Narrow screens show this line in place of the bar (setup-wizard.css).
		echo '<p class="mhm-setup-step-line">' . esc_html(
			sprintf(
				/* translators: 1: number of the open step, 2: how many steps there are, 3: name of the open step. */
				__('Step %1$s of %2$s: %3$s', 'mhm-rentiva'),
				number_format_i18n( (int) array_search($current_step, array_keys($steps), true) + 1),
				number_format_i18n(count($steps)),
				(string) ( $steps[ $current_step ] ?? '' )
			)
		) . '</p>';

		$done   = self::completed_steps();
		$number = 0;
		echo '<ol class="mhm-setup-steps">';
		foreach ($steps as $key => $label) {
			++$number;
			$is_current = $key === $current_step;
			$is_done    = $done[ $key ] ?? false;
			$classes    = array();
			if ($is_current) {
				$classes[] = 'current';
			}
			if ($is_done) {
				$classes[] = 'completed';
			}

			echo '<li class="' . esc_attr(implode(' ', $classes)) . '"' . ( $is_current ? ' aria-current="step"' : '' ) . '>';
			// The current step shows its number even when done; a done step
			// shows a tick with its state spelled out for screen readers.
			if ($is_done && ! $is_current) {
				echo '<span class="mhm-setup-steps__num" aria-hidden="false">✓<span class="screen-reader-text">' . esc_html__('Completed', 'mhm-rentiva') . '</span></span>';
			} else {
				echo '<span class="mhm-setup-steps__num" aria-hidden="true">' . esc_html(number_format_i18n($number)) . '</span>';
			}
			echo '<a href="' . esc_url(self::step_url($key)) . '">' . esc_html($label) . '</a></li>';
		}
		echo '</ol>';
	}

	private static function render_step_system(): void
	{
		$checks = self::get_system_checks();
		?>
		<h2><?php esc_html_e('Step 1: System Requirements', 'mhm-rentiva'); ?></h2>
		<p><?php esc_html_e('We scanned your WordPress environment to ensure MHM Rentiva can run reliably. Resolve any item marked as required before continuing.', 'mhm-rentiva'); ?></p>
		<div class="mhm-setup-table-wrap">
		<table class="mhm-setup-table mhm-system-table">
			<thead>
				<tr>
					<th><?php esc_html_e('Requirement', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Current Value', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Recommended', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Status', 'mhm-rentiva'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($checks as $check) : ?>
					<tr>
						<td><?php echo esc_html($check['label']); ?></td>
						<td><?php echo esc_html($check['current']); ?></td>
						<td><?php echo esc_html($check['expected']); ?></td>
						<td>
							<?php
							Html::echo_markup( self::format_status_badge($check['status']) );
							?>
							<?php if (! empty($check['message'])) : ?>
								<div class="mhm-system-note"><?php self::render_check_note( (string) $check['message']); ?></div>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
		self::render_system_actions(self::has_blocking_check());
	}

	/**
	 * Skip, and on to whichever step is registered next. While a required check
	 * fails the way on is a disabled button that says why.
	 */
	private static function render_system_actions(bool $locked): void
	{
		$next  = SetupSteps::next('system');
		$label = 'pages' === $next ? __('Continue to Required Pages', 'mhm-rentiva') : __('Continue', 'mhm-rentiva');
		?>
		<div class="mhm-step-actions">
			<a class="button button-large align-left" href="<?php echo esc_url(self::skip_url()); ?>"><?php esc_html_e('Skip wizard', 'mhm-rentiva'); ?></a>
			<?php if ('' !== $next && $locked) : ?>
				<span class="mhm-step-actions__reason" id="mhm-setup-locked"><?php esc_html_e('Resolve the items marked "Required" to continue.', 'mhm-rentiva'); ?></span>
				<button type="button" class="button button-primary button-large" disabled aria-describedby="mhm-setup-locked"><?php echo esc_html($label); ?></button>
			<?php elseif ('' !== $next) : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url(self::step_url($next)); ?>"><?php echo esc_html($label); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}


	private static function render_step_pages(): void
	{
		$required_pages = self::get_required_pages();
		?>
		<h2><?php esc_html_e('Step 2: Required Pages', 'mhm-rentiva'); ?></h2>
		<p><?php esc_html_e('MHM Rentiva uses dedicated WordPress pages for booking, confirmation and customer account screens. Create missing pages automatically or link existing ones.', 'mhm-rentiva'); ?></p>
		<div class="mhm-setup-table-wrap">
		<table class="mhm-setup-table">
			<thead>
				<tr>
					<th><?php esc_html_e('Page', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Shortcode', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Status', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Recommended URL', 'mhm-rentiva'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($required_pages as $page) : ?>
					<?php
					$page_id = self::locate_shortcode_page($page['shortcode']);
					$status  = $page_id ? __('Present', 'mhm-rentiva') : __('Missing', 'mhm-rentiva');
					?>
					<tr>
						<td><?php echo esc_html($page['label']); ?></td>
						<td><code><?php echo esc_html($page['shortcode']); ?></code></td>
						<td>
							<?php
							if ($page_id) {
								printf(
									'<span class="status-present">%1$s</span> <a href="%2$s" target="_blank">%3$s</a>',
									esc_html($status),
									esc_url(get_edit_post_link($page_id)),
									esc_html__('Edit', 'mhm-rentiva')
								);
							} else {
								echo '<span class="status-missing">' . esc_html($status) . '</span>';
							}
							?>
						</td>
						<td><code><?php echo esc_html(self::page_url_for($page, $page_id ? (int) $page_id : null)); ?></code></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<form method="post" class="mhm-setup-inline-actions" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<?php wp_nonce_field('mhmrentiva_setup_pages'); ?>
			<input type="hidden" name="action" value="mhmrentiva_setup_create_pages">
			<button type="submit" class="button button-primary"><?php esc_html_e('Create Missing Pages', 'mhm-rentiva'); ?></button>
			<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=mhm-rentiva-shortcode-pages')); ?>" target="_blank">
				<?php esc_html_e('Open Shortcode Pages', 'mhm-rentiva'); ?>
			</a>
		</form>
		<div class="mhm-step-actions">
			<a class="button button-secondary button-large align-left" href="<?php echo esc_url(self::step_url(self::step_before('pages'))); ?>">&larr; <?php esc_html_e('Back', 'mhm-rentiva'); ?></a>
			<?php $next = SetupSteps::next('pages'); ?>
			<?php if ('' !== $next) : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url(self::step_url($next)); ?>"><?php echo esc_html('email' === $next ? __('Continue to Email', 'mhm-rentiva') : __('Continue', 'mhm-rentiva')); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_step_email(): void
	{
		$sender_name   = SettingsCore::get('mhmrentiva_email_from_name', get_bloginfo('name'));
		$sender_email  = SettingsCore::get('mhmrentiva_email_from_address', get_option('admin_email'));
		$reply_address = SettingsCore::get('mhmrentiva_email_reply_to', get_option('admin_email'));
		$test_mode     = SettingsCore::get('mhmrentiva_email_test_mode', '0');
		$test_address  = SettingsCore::get('mhmrentiva_email_test_address', get_option('admin_email'));
		$send_enabled  = SettingsCore::get('mhmrentiva_email_send_enabled', '1');
		$auto_enabled  = SettingsCore::get('mhmrentiva_email_auto_send', '1');
		$log_enabled   = SettingsCore::get('mhmrentiva_email_log_enabled', '1');
		?>
		<h2><?php esc_html_e('Step 3: Email & Notifications', 'mhm-rentiva'); ?></h2>
		<p><?php esc_html_e('Configure the sender information and enable automatic notifications for bookings.', 'mhm-rentiva'); ?></p>

		<div class="mhm-setup-info">
			<strong class="mhm-setup-info__title"><?php esc_html_e('Important: Email Delivery Security', 'mhm-rentiva'); ?></strong>
			<p>
				<?php esc_html_e('The default WordPress email system can be unreliable depending on server configuration, causing your emails to fall into Spam/Junk folders.', 'mhm-rentiva'); ?>
			</p>
			<p>
				<?php esc_html_e('For uninterrupted communication and delivery of booking notifications, please install and configure an SMTP Plugin.', 'mhm-rentiva'); ?>
			</p>
			<p class="mhm-setup-info__plugins">
				<strong><?php esc_html_e('Recommended Plugins:', 'mhm-rentiva'); ?></strong>
				<a href="https://wordpress.org/plugins/wp-mail-smtp/" target="_blank">WP Mail SMTP</a> <?php esc_html_e('or', 'mhm-rentiva'); ?>
				<a href="https://wordpress.org/plugins/fluent-smtp/" target="_blank">Fluent SMTP</a>
			</p>
		</div>

		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<?php wp_nonce_field('mhmrentiva_setup_email'); ?>
			<input type="hidden" name="action" value="mhmrentiva_setup_save_email">
			<div class="mhm-setup-rows">
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-sender-name"><?php esc_html_e('Sender Name', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="text" id="mhm-setup-sender-name" name="sender_name" class="regular-text" value="<?php echo esc_attr($sender_name); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-sender-email"><?php esc_html_e('Sender Email', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="email" id="mhm-setup-sender-email" name="sender_email" class="regular-text" value="<?php echo esc_attr($sender_email); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-reply-address"><?php esc_html_e('Reply-To Address', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="email" id="mhm-setup-reply-address" name="reply_address" class="regular-text" value="<?php echo esc_attr($reply_address); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<span class="mhm-setup-row__label"><?php esc_html_e('Test Mode', 'mhm-rentiva'); ?></span>
					<div class="mhm-setup-row__field">
						<label>
							<input type="checkbox" name="test_mode" value="1" <?php checked($test_mode, '1'); ?> />
							<?php esc_html_e('Enable test mode (emails will be sent only to the test address)', 'mhm-rentiva'); ?>
						</label>
					</div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-test-address"><?php esc_html_e('Test Email Address', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="email" id="mhm-setup-test-address" name="test_address" class="regular-text" value="<?php echo esc_attr($test_address); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<span class="mhm-setup-row__label"><?php esc_html_e('Automation', 'mhm-rentiva'); ?></span>
					<div class="mhm-setup-row__field mhm-setup-row__field--stack">
						<label><input type="checkbox" name="send_enabled" value="1" <?php checked($send_enabled, '1'); ?> /> <?php esc_html_e('Email sending enabled', 'mhm-rentiva'); ?></label>
						<label><input type="checkbox" name="auto_enabled" value="1" <?php checked($auto_enabled, '1'); ?> /> <?php esc_html_e('Automatic email sending enabled', 'mhm-rentiva'); ?></label>
						<label><input type="checkbox" name="log_enabled" value="1" <?php checked($log_enabled, '1'); ?> /> <?php esc_html_e('Log emails in the email log post type', 'mhm-rentiva'); ?></label>
					</div>
				</div>
			</div>
			<div class="mhm-step-actions">
				<a class="button button-secondary button-large align-left" href="<?php echo esc_url(self::step_url(self::step_before('email'))); ?>">&larr; <?php esc_html_e('Back', 'mhm-rentiva'); ?></a>
				<button type="submit" class="button button-primary button-large"><?php esc_html_e('Save & Continue', 'mhm-rentiva'); ?></button>
			</div>
		</form>
		<?php
	}

	private static function render_step_frontend(): void
	{
		// The one house predicate, not a local class_exists() of its own — see
		// CurrencyHelper::woocommerce_is_active().
		if (CurrencyHelper::woocommerce_is_active()) {
			$currency                = CurrencyHelper::get_currency_code();
			$is_woocommerce_currency = true;
		} else {
			$currency                = SettingsCore::get('mhmrentiva_currency', 'USD');
			$is_woocommerce_currency = false;
		}

		$currency_position = SettingsCore::get('mhmrentiva_currency_position', 'right_space');
		$currencies        = CurrencyHelper::get_currency_list_for_dropdown();

		// Get currency symbol for position examples
		$currency_symbol = CurrencyHelper::get_currency_symbol($currency);

		$positions         = array(
			/* translators: %s: currency symbol */
			'left'        => sprintf(__('Left (%s100)', 'mhm-rentiva'), $currency_symbol),
			/* translators: %s: currency symbol */
			'left_space'  => sprintf(__('Left Space (%s 100)', 'mhm-rentiva'), $currency_symbol),
			/* translators: %s: currency symbol */
			'right'       => sprintf(__('Right (100%s)', 'mhm-rentiva'), $currency_symbol),
			/* translators: %s: currency symbol */
			'right_space' => sprintf(__('Right Space (100 %s)', 'mhm-rentiva'), $currency_symbol),
		);
		$default_days      = (int) SettingsCore::get('mhmrentiva_default_rental_days', 1);
		$min_days          = (int) SettingsCore::get('mhmrentiva_vehicle_min_rental_days', 1);
		$max_days          = (int) SettingsCore::get('mhmrentiva_vehicle_max_rental_days', 30);
		?>
		<h2><?php esc_html_e('Step 4: Frontend & Display', 'mhm-rentiva'); ?></h2>
		<p><?php esc_html_e('Fine tune the visible defaults that appear on booking forms and vehicle cards.', 'mhm-rentiva'); ?></p>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<?php wp_nonce_field('mhmrentiva_setup_frontend'); ?>
			<input type="hidden" name="action" value="mhmrentiva_setup_save_frontend">
			<div class="mhm-setup-rows">
				<div class="mhm-setup-row">
					<?php if ($is_woocommerce_currency) : ?>
						<span class="mhm-setup-row__label"><?php esc_html_e('Currency', 'mhm-rentiva'); ?></span>
					<?php else : ?>
						<label class="mhm-setup-row__label" for="mhm-setup-currency"><?php esc_html_e('Currency', 'mhm-rentiva'); ?></label>
					<?php endif; ?>
					<div class="mhm-setup-row__field">
						<?php if ($is_woocommerce_currency) : ?>
							<p class="description">
								<strong><?php esc_html_e('Managed by WooCommerce:', 'mhm-rentiva'); ?></strong>
								<?php echo esc_html($currencies[ $currency ] ?? $currency); ?>
							</p>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to WooCommerce settings */
									esc_html__('To change the currency, please visit %s.', 'mhm-rentiva'),
									'<a href="' . esc_url(admin_url('admin.php?page=wc-settings')) . '" target="_blank">' . esc_html__('WooCommerce Settings', 'mhm-rentiva') . '</a>'
								);
								?>
							</p>
						<?php else : ?>
							<select id="mhm-setup-currency" name="currency">
								<?php foreach ($currencies as $code => $label) : ?>
									<option value="<?php echo esc_attr($code); ?>" <?php selected($currency, $code); ?>>
										<?php echo esc_html($label); ?>
									</option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
					</div>
				</div>
				<div class="mhm-setup-row">
					<?php if ($is_woocommerce_currency) : ?>
						<span class="mhm-setup-row__label"><?php esc_html_e('Currency Position', 'mhm-rentiva'); ?></span>
					<?php else : ?>
						<label class="mhm-setup-row__label" for="mhm-setup-currency-position"><?php esc_html_e('Currency Position', 'mhm-rentiva'); ?></label>
					<?php endif; ?>
					<div class="mhm-setup-row__field">
						<?php if ($is_woocommerce_currency) : ?>
							<?php
							$wc_pos    = get_option('woocommerce_currency_pos');
							$pos_label = $positions[ $wc_pos ] ?? $wc_pos;
							?>
							<p class="description">
								<strong><?php esc_html_e('Managed by WooCommerce:', 'mhm-rentiva'); ?></strong>
								<?php echo esc_html($pos_label); ?>
							</p>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to WooCommerce settings */
									esc_html__('To change the position, please visit %s.', 'mhm-rentiva'),
									'<a href="' . esc_url(admin_url('admin.php?page=wc-settings')) . '" target="_blank">' . esc_html__('WooCommerce Settings', 'mhm-rentiva') . '</a>'
								);
								?>
							</p>
						<?php else : ?>
							<select id="mhm-setup-currency-position" name="currency_position">
								<?php foreach ($positions as $pos => $label) : ?>
									<option value="<?php echo esc_attr($pos); ?>" <?php selected($currency_position, $pos); ?>>
										<?php echo esc_html($label); ?>
									</option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
					</div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-default-days"><?php esc_html_e('Default Rental Days', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="number" id="mhm-setup-default-days" class="small-text" name="default_days" min="1" max="30" value="<?php echo esc_attr($default_days); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-min-days"><?php esc_html_e('Minimum Rental Days', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="number" id="mhm-setup-min-days" class="small-text" name="min_days" min="1" max="365" value="<?php echo esc_attr($min_days); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<label class="mhm-setup-row__label" for="mhm-setup-max-days"><?php esc_html_e('Maximum Rental Days', 'mhm-rentiva'); ?></label>
					<div class="mhm-setup-row__field"><input type="number" id="mhm-setup-max-days" class="small-text" name="max_days" min="<?php echo esc_attr(max(1, $min_days)); ?>" max="365" value="<?php echo esc_attr($max_days); ?>" /></div>
				</div>
				<div class="mhm-setup-row">
					<span class="mhm-setup-row__label"><?php esc_html_e('Accent color', 'mhm-rentiva'); ?></span>
					<div class="mhm-setup-row__field">
						<?php FrontendColorsSection::render_fields(); ?>
						<p class="description"><?php esc_html_e('Same setting as Settings › Frontend & Display › Colors.', 'mhm-rentiva'); ?></p>
					</div>
				</div>
			</div>
			<div class="mhm-step-actions">
				<a class="button button-secondary button-large align-left" href="<?php echo esc_url(self::step_url(self::step_before('frontend'))); ?>">&larr; <?php esc_html_e('Back', 'mhm-rentiva'); ?></a>
				<button type="submit" class="button button-primary button-large"><?php esc_html_e('Save & Continue', 'mhm-rentiva'); ?></button>
			</div>
		</form>
		<?php
	}

	private static function render_step_summary(): void
	{
		$steps     = self::get_steps();
		$done      = self::completed_steps();
		$completed = get_option(self::OPTION_COMPLETED, '0') === '1';
		?>
		<h2><?php esc_html_e('Final Step: Summary & Tests', 'mhm-rentiva'); ?></h2>
		<p><?php esc_html_e('Review the checklist below and run a quick booking to confirm everything is ready.', 'mhm-rentiva'); ?></p>
		<div class="mhm-setup-table-wrap">
		<table class="mhm-setup-table mhm-setup-table--compact">
			<thead>
				<tr>
					<th><?php esc_html_e('Step', 'mhm-rentiva'); ?></th>
					<th><?php esc_html_e('Status', 'mhm-rentiva'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($steps as $slug => $label) : ?>
					<tr>
						<td><?php echo esc_html($label); ?></td>
						<td>
							<?php
							Html::echo_markup( self::format_status_badge(! empty($done[ $slug ]) ? 'ok' : 'warning') );
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>

		<div class="mhm-summary-actions">
			<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=mhm-rentiva-settings')); ?>"><?php esc_html_e('Open Settings', 'mhm-rentiva'); ?></a>
			<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=mhm-rentiva-shortcode-pages')); ?>"><?php esc_html_e('Review Shortcode Pages', 'mhm-rentiva'); ?></a>
			<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=mhm-rentiva-settings&tab=email-templates')); ?>"><?php esc_html_e('Send Test Email', 'mhm-rentiva'); ?></a>
		</div>

		<?php
		// Check if permalink structure is set to plain (not SEO-friendly)
		$permalink_structure = get_option('permalink_structure');
		$is_plain_permalink  = empty($permalink_structure);

		if ($is_plain_permalink || $permalink_structure === '') :
			?>
			<div class="mhm-setup-warning">
				<strong><?php esc_html_e('Important: Permalink Settings', 'mhm-rentiva'); ?></strong>
				<p><?php esc_html_e('Your WordPress permalink structure is set to "Plain". For the frontend pages to work correctly, please update your permalink settings to a SEO-friendly structure (e.g., "Post name").', 'mhm-rentiva'); ?></p>
				<p class="mhm-setup-warning__actions">
					<a class="button button-primary" href="<?php echo esc_url(admin_url('options-permalink.php')); ?>" target="_blank">
						<?php esc_html_e('Open Permalink Settings', 'mhm-rentiva'); ?>
					</a>
					<span class="description">
						<?php esc_html_e('After updating, click "Save Changes" to refresh permalinks.', 'mhm-rentiva'); ?>
					</span>
				</p>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<?php wp_nonce_field('mhmrentiva_setup_finish'); ?>
			<input type="hidden" name="action" value="mhmrentiva_setup_finish">
			<?php
			if ($completed) {
				echo '<p>' . esc_html__('Setup wizard was completed previously. You can still finish again to return to the dashboard.', 'mhm-rentiva') . '</p>';
			}
			?>
			<div class="mhm-step-actions">
				<a class="button button-secondary button-large align-left" href="<?php echo esc_url(self::step_url(self::step_before('summary'))); ?>">&larr; <?php esc_html_e('Back', 'mhm-rentiva'); ?></a>
				<a class="button button-secondary button-large" href="<?php echo esc_url(admin_url('admin.php?page=mhm-rentiva-dashboard')); ?>"><?php esc_html_e('Go to Dashboard', 'mhm-rentiva'); ?></a>
				<button type="submit" class="button button-primary button-large"><?php esc_html_e('Complete Setup', 'mhm-rentiva'); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Ends the request unless the step is still registered and this user may
	 * save it. A tab left open on a step that has since been replaced must not
	 * write anything.
	 *
	 * The nonce is checked by each handler right after this call, not in here:
	 * Plugin Check looks for it in the function that reads the request.
	 */
	private static function authorize_save(string $step_id): void
	{
		$step = SetupSteps::get($step_id);
		if (! current_user_can('manage_options') || ( null !== $step && ! current_user_can($step['capability']) )) {
			wp_die(esc_html__('You are not allowed to perform this action.', 'mhm-rentiva'), '', array( 'response' => 403 ));
		}
		if (null === $step) {
			wp_die(
				esc_html__('This step is no longer part of the setup wizard. Nothing was saved.', 'mhm-rentiva'),
				'',
				array(
					'response'  => 403,
					'link_url'  => esc_url(self::step_url(SetupSteps::first())),
					'link_text' => esc_html__('Setup Wizard', 'mhm-rentiva'),
				)
			);
		}
	}

	public static function handle_create_pages(): void
	{
		self::authorize_save('pages');
		check_admin_referer('mhmrentiva_setup_pages');

		$created = 0;
		foreach (self::get_required_pages() as $page) {
			if (! self::locate_shortcode_page($page['shortcode'])) {
				$new_id = self::create_page($page);
				if ($new_id) {
					++$created;
					ShortcodeUrlManager::clear_cache($page['shortcode']);
				}
			}
		}

		wp_safe_redirect(self::step_url('pages', array( 'created' => (string) $created )));
		exit;
	}

	public static function handle_save_email(): void
	{
		self::authorize_save('email');
		check_admin_referer('mhmrentiva_setup_email');

		$settings                                  = get_option('mhmrentiva_settings', array());
		$settings['mhmrentiva_email_from_name']    = \MHMRentiva\Admin\Core\Security\VerifiedRequest::from($_POST)->line('sender_name');
		$settings['mhmrentiva_email_from_address'] = sanitize_email(wp_unslash($_POST['sender_email'] ?? ''));
		$settings['mhmrentiva_email_reply_to']     = sanitize_email(wp_unslash($_POST['reply_address'] ?? ''));
		$settings['mhmrentiva_email_test_mode']    = isset($_POST['test_mode']) ? '1' : '0';
		$settings['mhmrentiva_email_test_address'] = sanitize_email(wp_unslash($_POST['test_address'] ?? ''));
		$settings['mhmrentiva_email_send_enabled'] = isset($_POST['send_enabled']) ? '1' : '0';
		$settings['mhmrentiva_email_auto_send']    = isset($_POST['auto_enabled']) ? '1' : '0';
		$settings['mhmrentiva_email_log_enabled']  = isset($_POST['log_enabled']) ? '1' : '0';
		update_option('mhmrentiva_settings', $settings);

		wp_safe_redirect(self::step_url(self::step_after_save('email'), array( 'saved' => '1' )));
		exit;
	}

	public static function handle_save_frontend(): void
	{
		self::authorize_save('frontend');
		check_admin_referer('mhmrentiva_setup_frontend');

		$settings = get_option('mhmrentiva_settings', array());

		// While WooCommerce owns the currency the field is not shown, so it is
		// not posted: writing a fallback here would silently replace Rentiva's own.
		if (! CurrencyHelper::woocommerce_is_active() && isset($_POST['currency'])) {
			$settings['mhmrentiva_currency'] = sanitize_text_field(wp_unslash($_POST['currency']));
		}

		$accent_saved_as_auto = false;
		// The same field as Settings > Frontend > Colors, through the same sanitizer.
		// Only its two keys are read; the tab branch is not used (it would empty the
		// tab's other texts).
		if (isset($_POST['mhmrentiva_settings']) && is_array($_POST['mhmrentiva_settings'])) {
			// Read in the nonce-verified scope; sanitize_accent_settings() then
			// validates the enum and the hex.
			$accent = SettingsSanitizer::sanitize_accent_settings(
				array(
					'mhmrentiva_accent_mode'  => sanitize_key(wp_unslash($_POST['mhmrentiva_settings']['mhmrentiva_accent_mode'] ?? '')),
					'mhmrentiva_accent_color' => sanitize_text_field(wp_unslash($_POST['mhmrentiva_settings']['mhmrentiva_accent_color'] ?? '')),
				)
			);
			$settings             = array_merge($settings, $accent);
			$accent_saved_as_auto = in_array('mhmrentiva_accent_color_empty', array_column(get_settings_errors('mhmrentiva_settings'), 'code'), true);
		}

		if (CurrencyHelper::woocommerce_is_active()) {
			$settings['mhmrentiva_currency_position'] = get_option('woocommerce_currency_pos', 'right_space');
		} else {
			$currency_position                        = sanitize_text_field(wp_unslash($_POST['currency_position'] ?? 'right_space'));
			$allowed_positions                        = array( 'left', 'left_space', 'right', 'right_space' );
			$settings['mhmrentiva_currency_position'] = in_array($currency_position, $allowed_positions, true) ? $currency_position : 'right_space';
		}

		// Read in the scope that verified the nonce above, like the other fields here.
		$default_days = isset($_POST['default_days']) ? absint(wp_unslash($_POST['default_days'])) : 1;
		$min_days     = isset($_POST['min_days']) ? absint(wp_unslash($_POST['min_days'])) : 1;
		$max_days     = isset($_POST['max_days']) ? absint(wp_unslash($_POST['max_days'])) : 30;

		$settings['mhmrentiva_default_rental_days']     = (string) max(1, min(30, $default_days));
		$settings['mhmrentiva_vehicle_min_rental_days'] = (string) max(1, min(365, $min_days));
		$settings['mhmrentiva_vehicle_max_rental_days'] = (string) max( (int) $settings['mhmrentiva_vehicle_min_rental_days'], min(365, $max_days));

		update_option('mhmrentiva_settings', $settings);
		update_option(self::OPTION_FRONTEND_SAVED, '1');

		$args = array( 'saved' => '1' );
		if ($accent_saved_as_auto) {
			$args['mhmrentiva_accent'] = 'auto';
		}
		wp_safe_redirect(self::step_url(self::step_after_save('frontend'), $args));
		exit;
	}

	public static function handle_finish(): void
	{
		self::authorize_save('summary');
		check_admin_referer('mhmrentiva_setup_finish');

		update_option(self::OPTION_COMPLETED, '1');
		delete_option(self::OPTION_REDIRECT);

		// Check permalink structure and set a transient notice if needed
		$permalink_structure = get_option('permalink_structure');
		if (empty($permalink_structure)) {
			set_transient('mhmrentiva_permalink_notice', '1', HOUR_IN_SECONDS);
		}

		/**
		 * Fires after "Complete Setup", before the browser is sent to the dashboard.
		 *
		 * @since 6.8.0
		 */
		do_action('mhmrentiva_setup_finished');

		wp_safe_redirect(admin_url('admin.php?page=mhm-rentiva-dashboard'));
		exit;
	}

	public static function handle_skip(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You are not allowed to perform this action.', 'mhm-rentiva'));
		}
		check_admin_referer('mhmrentiva_setup_skip');
		update_option(self::OPTION_COMPLETED, '1');
		delete_option(self::OPTION_REDIRECT);

		/**
		 * Fires after "Skip wizard", before the browser is sent to the dashboard.
		 *
		 * @since 6.8.0
		 */
		do_action('mhmrentiva_setup_skipped');

		wp_safe_redirect(admin_url('admin.php?page=mhm-rentiva-dashboard'));
		exit;
	}

	public static function handle_dismiss_permalink_notice(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You are not allowed to perform this action.', 'mhm-rentiva'));
		}
		check_admin_referer('mhmrentiva_dismiss_permalink_notice');
		delete_transient('mhmrentiva_permalink_notice');
		wp_safe_redirect(admin_url('admin.php?page=mhm-rentiva-dashboard'));
		exit;
	}

	public static function maybe_redirect(): void
	{
		if (! is_admin() || ! current_user_can('manage_options')) {
			return;
		}

		if (wp_doing_ajax()) {
			return;
		}

		// A form being sent (a settings page, the wizard's own admin-post.php)
		// must reach its handler; the redirect waits for the next page view.
		if ('get' !== sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
			return;
		}

		// Do not hijack the screen when several plugins are activated at once:
		// WordPress sets `activate-multi` on bulk activation, and the admin should
		// stay on the bulk-activation results screen. (Presence check only; the
		// value is never used, so no nonce/sanitization is required here.)
		if (isset($_GET['activate-multi'])) {
			return;
		}

		$should_redirect = get_option(self::OPTION_REDIRECT, '0') === '1';
		$completed       = get_option(self::OPTION_COMPLETED, '0') === '1';

		if ($should_redirect && ! $completed) {
			delete_option(self::OPTION_REDIRECT);
			if (! self::is_wizard_page()) {
				wp_safe_redirect(self::step_url(SetupSteps::first()));
				exit;
			}
		}
	}

	public static function show_permalink_notice(): void
	{
		if (! current_user_can('manage_options')) {
			return;
		}

		// Only show notice if transient is set (after setup completion)
		if (! get_transient('mhmrentiva_permalink_notice')) {
			return;
		}

		// Check if permalink structure is still plain
		$permalink_structure = get_option('permalink_structure');
		if (! empty($permalink_structure)) {
			// Permalink is already set, delete transient
			delete_transient('mhmrentiva_permalink_notice');
			return;
		}

		// Show notice only on MHM Rentiva pages
		$screen = get_current_screen();
		if (! $screen || strpos($screen->id, 'mhm-rentiva') === false) {
			return;
		}

		$permalink_url = admin_url('options-permalink.php');
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e('Important: Permalink Settings Required', 'mhm-rentiva'); ?></strong>
			</p>
			<p>
				<?php esc_html_e('Your WordPress permalink structure is set to "Plain". For the frontend pages (booking form, account pages, etc.) to work correctly, please update your permalink settings to a SEO-friendly structure.', 'mhm-rentiva'); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url($permalink_url); ?>">
					<?php esc_html_e('Open Permalink Settings', 'mhm-rentiva'); ?>
				</a>
				<a class="button button-link" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=mhmrentiva_dismiss_permalink_notice'), 'mhmrentiva_dismiss_permalink_notice')); ?>">
					<?php esc_html_e('Dismiss', 'mhm-rentiva'); ?>
				</a>
			</p>
		</div>
		<?php
	}

	private static function is_wizard_page(): bool
	{
		// wp-admin/admin.php resolves $_GET['page'] into the $plugin_page global
		// before admin_init runs, so the screen can be identified without this
		// class reaching into the request itself.
		return isset($GLOBALS['plugin_page']) && $GLOBALS['plugin_page'] === self::PAGE_SLUG;
	}

	/**
	 * The plugin's own five steps, before `mhmrentiva_setup_steps`. Read them
	 * through SetupSteps::all().
	 *
	 * @return array<string, array{id:string,label:string,render:callable,is_complete:callable,save:?callable,capability:string,enqueue:?callable}>
	 */
	public static function default_steps(): array
	{
		return array(
			'system'   => self::default_step('system', __('System Check', 'mhm-rentiva'), self::render_step_system(...), null),
			'pages'    => self::default_step('pages', __('Required Pages', 'mhm-rentiva'), self::render_step_pages(...), array( self::class, 'handle_create_pages' )),
			'email'    => self::default_step('email', __('Email Settings', 'mhm-rentiva'), self::render_step_email(...), array( self::class, 'handle_save_email' )),
			'frontend' => self::default_step('frontend', __('Frontend & Display', 'mhm-rentiva'), self::render_step_frontend(...), array( self::class, 'handle_save_frontend' ), self::enqueue_step_frontend(...)),
			'summary'  => self::default_step('summary', __('Summary & Tests', 'mhm-rentiva'), self::render_step_summary(...), array( self::class, 'handle_finish' )),
		);
	}

	/**
	 * @return array{id:string,label:string,render:callable,is_complete:callable,save:?callable,capability:string,enqueue:?callable}
	 */
	private static function default_step(string $id, string $label, callable $render, ?callable $save, ?callable $enqueue = null): array
	{
		return array(
			'id'          => $id,
			'label'       => $label,
			'render'      => $render,
			'is_complete' => static fn (): bool => self::is_step_completed($id),
			'save'        => $save,
			'capability'  => 'manage_options',
			'enqueue'     => $enqueue,
		);
	}

	/**
	 * The registered steps for the step bar and the summary.
	 *
	 * @return array<string, string> id => label
	 */
	private static function get_steps(): array
	{
		return array_column(SetupSteps::all(), 'label', 'id');
	}

	/**
	 * What each registered step says about itself.
	 *
	 * @return array<string, bool> id => done
	 */
	private static function completed_steps(): array
	{
		return array_map(static fn (array $step): bool => (bool) ( $step['is_complete'] )(), SetupSteps::all());
	}

	/**
	 * Which wizard step the request asks for.
	 *
	 * `step` is a display parameter of the wizard's own navigation links: it
	 * changes no state and the value is validated against the known step list
	 * below, so an unknown or hostile value can only land on step one. It cannot
	 * be read off the `query_vars` whitelist the way the list-table filters are,
	 * because WP::parse_request() never runs for an admin.php page; and putting a
	 * nonce on plain "next step" links would break the wizard for anyone who
	 * reloads it later. WPCS therefore reports NonceVerification.Recommended on
	 * the read below -- left visible rather than annotated away.
	 */
	private static function get_current_step(): string
	{
		$steps = array_keys(self::get_steps());
		// sanitize_key() returns '' for a non-scalar, so `?step[]=x` needs no
		// separate array guard and the read stays a single expression.
		$requested = sanitize_key(wp_unslash($_GET['step'] ?? ''));

		if ($requested !== '' && in_array($requested, $steps, true)) {
			return $requested;
		}
		return $steps[0];
	}

	/**
	 * Address of a wizard step.
	 *
	 * @param array<string, string> $args More query arguments.
	 */
	public static function step_url(string $step, array $args = array()): string
	{
		$url = add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE_SLUG,
					'step' => $step,
				),
				$args
			),
			admin_url('admin.php')
		);
		return $url;
	}

	/**
	 * The step registered before this one; the first step has only itself.
	 */
	private static function step_before(string $step): string
	{
		$ids      = array_keys(SetupSteps::all());
		$position = array_search($step, $ids, true);

		return $ids[ max(0, (int) $position - 1) ];
	}

	/**
	 * Where a save goes on to: the next step, or the same one after the last.
	 */
	private static function step_after_save(string $step): string
	{
		$next = SetupSteps::next($step);

		return '' === $next ? $step : $next;
	}

	private static function skip_url(): string
	{
		return wp_nonce_url(
			admin_url('admin-post.php?action=mhmrentiva_setup_skip'),
			'mhmrentiva_setup_skip'
		);
	}

	private static function get_required_pages(): array
	{
		$pages = array(
			array(
				'label'     => __('Booking Form', 'mhm-rentiva'),
				'shortcode' => 'rentiva_booking_form',
			),
			array(
				'label'     => __('Unified Search', 'mhm-rentiva'),
				'shortcode' => 'rentiva_unified_search',
			),
			array(
				'label'     => __('Search Results', 'mhm-rentiva'),
				'shortcode' => 'rentiva_search_results',
			),
			array(
				'label'     => __('Vehicle Details', 'mhm-rentiva'),
				'shortcode' => 'rentiva_vehicle_details',
			),
			array(
				'label'     => __('Vehicles List', 'mhm-rentiva'),
				'shortcode' => 'rentiva_vehicles_list',
			),
			array(
				'label'     => __('Contact Form', 'mhm-rentiva'),
				'shortcode' => 'rentiva_contact',
			),
		);

		return $pages;
	}

	/**
	 * The slug "Create Missing Pages" gives a page: its translated label.
	 */
	private static function page_slug(array $page): string
	{
		return sanitize_title($page['label']);
	}

	/**
	 * The address step 2 shows for a page: the real one when the page exists,
	 * otherwise the one creating it will produce, uniqueness suffix included,
	 * so the table never names an address no button makes.
	 */
	private static function page_url_for(array $page, ?int $page_id = null): string
	{
		if ($page_id) {
			$permalink = get_permalink($page_id);
			if (is_string($permalink) && '' !== $permalink) {
				return wp_make_link_relative($permalink);
			}
		}

		// Plain permalinks: the address will be ?page_id=N, unknown until the
		// page exists, and /slug/ would 404 — show none rather than a wrong one.
		if ('' === (string) get_option('permalink_structure')) {
			return '—';
		}

		$slug = wp_unique_post_slug(self::page_slug($page), 0, 'publish', 'page', 0);
		return wp_make_link_relative(home_url(user_trailingslashit($slug, 'page')));
	}

	private static function locate_shortcode_page(string $shortcode)
	{
		if (! class_exists(ShortcodeUrlManager::class)) {
			return null;
		}

		return ShortcodeUrlManager::get_page_id($shortcode);
	}

	private static function create_page(array $page): ?int
	{
		// The plugin's own block, wide-aligned, rather than a bare [shortcode]:
		// a shortcode sits in the theme's content width (TT5: 645 px, so the
		// vehicles list rendered 565 px wide in a 1440 px window), while the block
		// takes the theme's wide size and stays editable in the block editor.
		// locate_shortcode_page() recognises the block form, so the page still
		// reads as present afterwards.
		$block    = 'mhm-rentiva/' . str_replace('_', '-', substr($page['shortcode'], strlen('rentiva_')));
		$content  = '<!-- wp:' . $block . ' {"align":"wide"} /-->';
		$existing = self::locate_shortcode_page($page['shortcode']);
		if ($existing) {
			return $existing;
		}

		// $wp_error = true, and the 0 case checked explicitly: WordPress
		// returns 0 on failure by default, so an is_wp_error()-only guard
		// returned 0 from a method whose contract is ?int. The caller happens
		// to treat 0 as falsy today, but "failed" must not be spelled as a
		// post ID for the next caller.
		$post_id = wp_insert_post(
			array(
				'post_title'   => $page['label'],
				'post_name'    => self::page_slug($page),
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_type'    => 'page',
			),
			true
		);

		if (is_wp_error($post_id) || (int) $post_id <= 0) {
			return null;
		}

		return (int) $post_id;
	}

	private static function get_system_checks(): array
	{
		global $wpdb;

		// The minimums are the plugin header's, the values WordPress itself
		// enforces on install and update; a second copy here went stale (it
		// said PHP 7.4 / WordPress 6.0 while the header said 8.1 / 6.7).
		$requires   = get_file_data(MHMRENTIVA_PLUGIN_FILE, array(
			'wp'  => 'Requires at least',
			'php' => 'Requires PHP',
		));
		$min_php    = (string) $requires['php'];
		$min_wp     = (string) $requires['wp'];
		$php_ok     = version_compare(PHP_VERSION, $min_php, '>=');
		$wp_version = get_bloginfo('version');
		$wp_ok      = version_compare($wp_version, $min_wp, '>=');
		$db_version = $wpdb instanceof \wpdb ? $wpdb->db_version() : __('Unknown', 'mhm-rentiva');
		$memory_mb  = self::memory_limit_mb();

		$checks = array(
			array(
				'label'    => __('WooCommerce', 'mhm-rentiva'),
				'current'  => class_exists('WooCommerce') ? __('Installed', 'mhm-rentiva') : __('Missing', 'mhm-rentiva'),
				'expected' => __('Active', 'mhm-rentiva'),
				'status'   => class_exists('WooCommerce') ? 'ok' : 'fail',
				'message'  => class_exists('WooCommerce') ? '' : __('WooCommerce is required for payments and account management.', 'mhm-rentiva'),
			),
			array(
				'label'    => __('PHP Version', 'mhm-rentiva'),
				'current'  => PHP_VERSION,
				'expected' => $min_php . '+',
				'status'   => $php_ok ? 'ok' : 'fail',
				/* translators: %s: minimum PHP version, e.g. 8.2. */
				'message'  => $php_ok ? '' : sprintf(__('Update PHP to %s or higher.', 'mhm-rentiva'), $min_php),
			),
			array(
				'label'    => __('WordPress Version', 'mhm-rentiva'),
				'current'  => $wp_version,
				'expected' => $min_wp . '+',
				'status'   => $wp_ok ? 'ok' : 'fail',
				'message'  => $wp_ok ? '' : __('Please update WordPress to the latest version.', 'mhm-rentiva'),
			),
			array(
				'label'    => __('Database Version', 'mhm-rentiva'),
				'current'  => (string) $db_version,
				'expected' => __('MySQL 5.7+ / MariaDB 10.3+', 'mhm-rentiva'),
				'status'   => 'ok',
				'message'  => '',
			),
			array(
				'label'    => __('PHP Memory Limit', 'mhm-rentiva'),
				'current'  => $memory_mb >= 9999 ? __('Unlimited', 'mhm-rentiva') : sprintf('%d MB', $memory_mb),
				'expected' => __('256 MB recommended', 'mhm-rentiva'),
				'status'   => $memory_mb >= 256 ? 'ok' : ( $memory_mb >= 128 ? 'warning' : 'fail' ),
				'message'  => $memory_mb >= 256 ? '' : sprintf(
					/* translators: %s: link to wp-config.php documentation */
					__('Add %s to your wp-config.php file to increase memory.', 'mhm-rentiva'),
					"<code>define('WP_MEMORY_LIMIT', '256M');</code>"
				),
			),
		);

		$max_execution = (int) ini_get('max_execution_time');
		$checks[]      = array(
			'label'    => __('PHP max_execution_time', 'mhm-rentiva'),
			'current'  => $max_execution ? sprintf('%d s', $max_execution) : __('Unlimited', 'mhm-rentiva'),
			'expected' => __('60s+', 'mhm-rentiva'),
			'status'   => $max_execution >= 60 || $max_execution === 0 ? 'ok' : 'warning',
			'message'  => $max_execution >= 60 || $max_execution === 0 ? '' : __('Increase max_execution_time to 60 seconds for large imports.', 'mhm-rentiva'),
		);

		$https    = is_ssl() || ( defined('FORCE_SSL_ADMIN') && constant('FORCE_SSL_ADMIN') );
		$checks[] = array(
			'label'    => __('HTTPS / SSL', 'mhm-rentiva'),
			'current'  => $https ? __('Enabled', 'mhm-rentiva') : __('Not detected', 'mhm-rentiva'),
			'expected' => __('Valid SSL certificate', 'mhm-rentiva'),
			'status'   => $https ? 'ok' : 'warning',
			'message'  => $https ? '' : __('Install an SSL certificate to secure customer data.', 'mhm-rentiva'),
		);

		$cron_enabled = ! defined('DISABLE_WP_CRON') || ! constant('DISABLE_WP_CRON');
		$checks[]     = array(
			'label'    => __('WP-Cron', 'mhm-rentiva'),
			'current'  => $cron_enabled ? __('Active', 'mhm-rentiva') : __('Disabled', 'mhm-rentiva'),
			'expected' => __('Required for scheduled emails & jobs', 'mhm-rentiva'),
			'status'   => $cron_enabled ? 'ok' : 'warning',
			'message'  => $cron_enabled ? '' : __('Enable WP-Cron or set a real cron job for reminders.', 'mhm-rentiva'),
		);

		$email_layer = self::is_smtp_layer_detected();
		$checks[]    = array(
			'label'    => __('Email Delivery', 'mhm-rentiva'),
			'current'  => $email_layer ? __('SMTP/Provider detected', 'mhm-rentiva') : __('Default wp_mail()', 'mhm-rentiva'),
			'expected' => __('SMTP provider recommended', 'mhm-rentiva'),
			'status'   => $email_layer ? 'ok' : 'warning',
			'message'  => $email_layer ? '' : __('Configure SMTP (WP Mail SMTP, Post SMTP, etc.) for reliable delivery.', 'mhm-rentiva'),
		);

		return $checks;
	}

	/**
	 * A check's note may carry a `<code>` snippet (the memory limit's define).
	 */
	private static function render_check_note(string $message): void
	{
		echo wp_kses($message, array( 'code' => array() ));
	}

	private static function format_status_badge(string $status): string
	{
		$labels = array(
			'ok'      => __('Ready', 'mhm-rentiva'),
			'warning' => __('Warning', 'mhm-rentiva'),
			'fail'    => __('Required', 'mhm-rentiva'),
		);
		$text   = $labels[ $status ] ?? __('Unknown', 'mhm-rentiva');

		// Not `.mhm-status`: the ui-core kit's admin.css styles that name unscoped.
		return sprintf(
			'<span class="mhm-setup-badge mhm-setup-badge--%1$s">%2$s</span>',
			esc_attr($status),
			esc_html($text)
		);
	}

	/**
	 * Get PHP memory limit in megabytes
	 *
	 * Priority:
	 * 1. PHP ini_get('memory_limit') - the actual server limit
	 * 2. WP_MEMORY_LIMIT constant - WordPress internal limit (fallback)
	 *
	 * Special handling:
	 * - "-1" means unlimited memory (returns PHP_INT_MAX equivalent in MB)
	 * - Empty or invalid values fall back to WP_MEMORY_LIMIT
	 *
	 * @return int Memory limit in MB
	 */
	private static function memory_limit_mb(): int
	{
		// 1. Get PHP's actual memory limit (this is the real server limit)
		$php_limit = ini_get('memory_limit');

		// 2. Handle unlimited memory (-1)
		if ($php_limit === '-1') {
			return 9999; // Return a high value to indicate unlimited
		}

		// 3. Try to parse the PHP limit first
		$bytes = 0;
		if (!empty($php_limit)) {
			if (function_exists('wp_convert_hr_to_bytes')) {
				$bytes = wp_convert_hr_to_bytes($php_limit);
			} else {
				$bytes = self::parse_size_to_bytes($php_limit);
			}
		}

		// 4. Fallback to WP_MEMORY_LIMIT if PHP limit is invalid or zero
		if ($bytes <= 0 && defined('WP_MEMORY_LIMIT')) {
			$wp_limit = constant('WP_MEMORY_LIMIT');
			if ($wp_limit === '-1') {
				return 9999;
			}
			if (function_exists('wp_convert_hr_to_bytes')) {
				$bytes = wp_convert_hr_to_bytes($wp_limit);
			} else {
				$bytes = self::parse_size_to_bytes($wp_limit);
			}
		}

		// 5. Return 0 if still invalid
		if ($bytes <= 0) {
			return 0;
		}

		return (int) floor($bytes / 1048576); // Convert to MB
	}

	/**
	 * Parse human readable size string to bytes
	 *
	 * @param string $size Size string like "256M", "512K", "1G"
	 * @return int Size in bytes
	 */
	private static function parse_size_to_bytes(string $size): int
	{
		$size = trim($size);
		if (empty($size)) {
			return 0;
		}

		$last  = strtoupper(substr($size, -1));
		$value = (int) $size;

		switch ($last) {
			case 'G':
				$value *= 1024;
				// fall through
			case 'M':
				$value *= 1024;
				// fall through
			case 'K':
				$value *= 1024;
		}

		return $value;
	}

	/**
	 * Whether a check marked "Required" fails.
	 */
	public static function has_blocking_check(): bool
	{
		return ! self::are_system_checks_ok();
	}

	private static function are_system_checks_ok(): bool
	{
		foreach (self::get_system_checks() as $check) {
			if ($check['status'] === 'fail') {
				return false;
			}
		}
		return true;
	}

	private static function is_step_completed(string $step): bool
	{
		switch ($step) {
			case 'system':
				return self::are_system_checks_ok();
			case 'pages':
				return self::are_required_pages_present();
			case 'email':
				return (bool) SettingsCore::get('mhmrentiva_email_from_address', '');
			case 'frontend':
				// A wizard finished before this flag existed counts as saved.
				return get_option(self::OPTION_FRONTEND_SAVED, '0') === '1'
					|| get_option(self::OPTION_COMPLETED, '0') === '1';
			case 'summary':
				return get_option(self::OPTION_COMPLETED, '0') === '1';
			default:
				return false;
		}
	}

	private static function are_required_pages_present(): bool
	{
		foreach (self::get_required_pages() as $page) {
			if (! self::locate_shortcode_page($page['shortcode'])) {
				return false;
			}
		}
		return true;
	}

	private static function is_smtp_layer_detected(): bool
	{
		$hooks = array( 'phpmailer_init', 'wp_mail', 'pre_wp_mail' );
		foreach ($hooks as $hook) {
			if (has_filter($hook)) {
				return true;
			}
		}

		$constants = array(
			'WP_MAIL_SMTP_VERSION',
			'FLUENTMAIL_PLUGIN_VERSION',
			'FLUENTMAIL_VERSION',
			'POST_SMTP_VER',
			'POSTSMTP_VER',
			'SENDGRID_VERSION',
			'MAILBANK_PLUGIN_VERSION',
		);
		foreach ($constants as $constant) {
			if (defined($constant)) {
				return true;
			}
		}

		$actions = array(
			'wp_mail_smtp_init',
			'fluentmail_loaded',
			'post_smtp_init',
			'mailbank_loaded',
		);
		foreach ($actions as $action) {
			if (did_action($action)) {
				return true;
			}
		}

		$classes = array(
			'FluentMail\\App\\Plugin',
			'FluentMail\\App\\Services\\Mailer',
			'Postman',
			'PostmanWpMailBinder',
			'Mail_Bank',
			'Sendgrid_For_WordPress',
		);
		foreach ($classes as $class) {
			if (class_exists($class)) {
				return true;
			}
		}

		if (function_exists('wp_mail_smtp')) {
			return true;
		}

		return false;
	}
}

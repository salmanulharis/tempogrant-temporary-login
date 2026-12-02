<?php
/**
 * Dialogs used on the access screen.
 *
 * Variables: $plugin (Plugin), $network (bool).
 *
 * @package SecureTempLogin
 */

use SecureTempLogin\Grant;
use SecureTempLogin\Guard;
use SecureTempLogin\Util;

defined( 'ABSPATH' ) || exit;

$sectl_settings = $plugin->settings;
$sectl_roles    = $network ? array() : $plugin->service->assignable_roles( get_current_user_id() );
$sectl_default  = (string) $sectl_settings->get( 'default_role' );
$sectl_wc       = function_exists( 'wc_get_page_permalink' );
$sectl_risky    = Guard::risky_active_plugins();
?>
<dialog id="sectl-grant-dialog" class="sectl-dialog sectl-dialog--wide" aria-labelledby="sectl-grant-title">
	<form id="sectl-grant-form" class="sectl-form" novalidate>
		<header class="sectl-dialog__header">
			<h2 id="sectl-grant-title" data-create="<?php esc_attr_e( 'Create access link', 'secure-temporary-login' ); ?>" data-edit="<?php esc_attr_e( 'Edit access', 'secure-temporary-login' ); ?>"><?php esc_html_e( 'Create access link', 'secure-temporary-login' ); ?></h2>
			<button type="button" class="sectl-dialog__close" data-sectl-close aria-label="<?php esc_attr_e( 'Close', 'secure-temporary-login' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
		</header>

		<div class="sectl-dialog__body">
			<div class="sectl-form-error" role="alert" hidden></div>

			<div class="sectl-field-grid">
				<div class="sectl-field">
					<label for="sectl-f-label"><?php esc_html_e( 'Who is this for?', 'secure-temporary-login' ); ?> <span class="sectl-optional"><?php esc_html_e( '(optional)', 'secure-temporary-login' ); ?></span></label>
					<input type="text" id="sectl-f-label" name="label" maxlength="191" autocomplete="off" placeholder="<?php esc_attr_e( 'e.g. Jane – Acme Support', 'secure-temporary-login' ); ?>">
				</div>
				<div class="sectl-field">
					<label for="sectl-f-contact_email"><?php esc_html_e( 'E-mail', 'secure-temporary-login' ); ?> <span class="sectl-optional"><?php esc_html_e( '(optional)', 'secure-temporary-login' ); ?></span></label>
					<input type="email" id="sectl-f-contact_email" name="contact_email" autocomplete="off" aria-describedby="sectl-f-contact_email-help">
					<p class="description" id="sectl-f-contact_email-help"><?php esc_html_e( 'Only used to send the link and notifications. It is not added to the account.', 'secure-temporary-login' ); ?></p>
				</div>
			</div>

			<?php if ( $network ) : ?>
				<input type="hidden" name="network" value="1">
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This creates network-wide Super Admin access. Super Admins can manage every site, network plugins and themes. Only grant it when truly necessary.', 'secure-temporary-login' ); ?></p></div>
			<?php else : ?>
				<div class="sectl-field">
					<label for="sectl-f-role"><?php esc_html_e( 'Role', 'secure-temporary-login' ); ?></label>
					<select id="sectl-f-role" name="role" required>
						<?php foreach ( $sectl_roles as $sectl_slug => $sectl_name ) : ?>
							<option value="<?php echo esc_attr( $sectl_slug ); ?>" <?php selected( $sectl_default, $sectl_slug ); ?>><?php echo esc_html( $sectl_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>

			<fieldset class="sectl-field sectl-choice-group">
				<legend><?php esc_html_e( 'Access level', 'secure-temporary-login' ); ?></legend>
				<label class="sectl-choice">
					<input type="radio" name="access_mode" value="<?php echo esc_attr( Grant::ACCESS_RESTRICT ); ?>">
					<span class="sectl-choice__body">
						<strong><span class="dashicons dashicons-shield" aria-hidden="true"></span> <?php esc_html_e( 'Restricted', 'secure-temporary-login' ); ?> <em class="sectl-tag"><?php esc_html_e( 'Recommended', 'secure-temporary-login' ); ?></em></strong>
						<span><?php esc_html_e( 'Everything the role allows, except installing, editing or deleting plugins and themes, activating inactive plugins, importing, editing files and posting unfiltered HTML.', 'secure-temporary-login' ); ?></span>
					</span>
				</label>
				<label class="sectl-choice">
					<input type="radio" name="access_mode" value="<?php echo esc_attr( Grant::ACCESS_FULL ); ?>">
					<span class="sectl-choice__body">
						<strong><span class="dashicons dashicons-unlock" aria-hidden="true"></span> <?php esc_html_e( 'Full', 'secure-temporary-login' ); ?></strong>
						<span><?php esc_html_e( 'Every capability of the role, including installing and editing code.', 'secure-temporary-login' ); ?></span>
					</span>
				</label>
				<div class="notice notice-warning inline sectl-full-warning" hidden>
					<p><?php esc_html_e( 'Anyone who can install or edit code can run anything on your site and could bypass every restriction, including expiry, for example by planting a backdoor. Only give full access to people you would trust with your server.', 'secure-temporary-login' ); ?></p>
				</div>
				<p class="description"><?php esc_html_e( 'At every level, temporary users cannot manage users, open registration or change the default role, create application passwords or API keys, change their own account, or disable this plugin. Restricted users can switch other plugins off and back on, but cannot activate plugins that are currently inactive.', 'secure-temporary-login' ); ?></p>
				<?php if ( $sectl_risky ) : ?>
					<div class="notice notice-warning inline sectl-risky-warning">
						<p>
							<?php
							/* translators: %s: comma separated plugin names. */
							echo esc_html( sprintf( __( 'Active plugins that let administrators run code, edit files or change user roles: %s. A temporary administrator could use them to get around restricted access. Prefer a lower role, or grant administrator access only to people you trust.', 'secure-temporary-login' ), implode( ', ', $sectl_risky ) ) );
							?>
						</p>
					</div>
				<?php endif; ?>
			</fieldset>

			<fieldset class="sectl-field sectl-expiry">
				<legend><?php esc_html_e( 'Access expires', 'secure-temporary-login' ); ?></legend>
				<div class="sectl-inline-fields">
					<label class="screen-reader-text" for="sectl-f-expiry"><?php esc_html_e( 'Expiry', 'secure-temporary-login' ); ?></label>
					<select id="sectl-f-expiry" name="expiry_choice">
						<option value="keep" hidden><?php esc_html_e( 'Keep current expiry', 'secure-temporary-login' ); ?></option>
						<optgroup label="<?php esc_attr_e( 'After', 'secure-temporary-login' ); ?>">
							<?php foreach ( Util::expiry_presets() as $sectl_key => $sectl_preset ) : ?>
								<option value="<?php echo esc_attr( $sectl_key ); ?>"><?php echo esc_html( $sectl_preset['label'] ); ?></option>
							<?php endforeach; ?>
							<option value="duration"><?php esc_html_e( 'Custom duration…', 'secure-temporary-login' ); ?></option>
						</optgroup>
						<optgroup label="<?php esc_attr_e( 'Other', 'secure-temporary-login' ); ?>">
							<option value="date"><?php esc_html_e( 'On a specific date…', 'secure-temporary-login' ); ?></option>
							<?php if ( $sectl_settings->get( 'allow_never' ) ) : ?>
								<option value="never"><?php esc_html_e( 'Never (not recommended)', 'secure-temporary-login' ); ?></option>
							<?php endif; ?>
						</optgroup>
					</select>

					<span class="sectl-duration" data-sectl-for="duration" hidden>
						<label class="screen-reader-text" for="sectl-f-expiry_amount"><?php esc_html_e( 'Amount', 'secure-temporary-login' ); ?></label>
						<input type="number" id="sectl-f-expiry_amount" name="expiry_amount" min="1" step="1" value="2" class="small-text">
						<label class="screen-reader-text" for="sectl-f-expiry_unit"><?php esc_html_e( 'Unit', 'secure-temporary-login' ); ?></label>
						<select id="sectl-f-expiry_unit" name="expiry_unit">
							<option value="minutes"><?php esc_html_e( 'minutes', 'secure-temporary-login' ); ?></option>
							<option value="hours"><?php esc_html_e( 'hours', 'secure-temporary-login' ); ?></option>
							<option value="days" selected><?php esc_html_e( 'days', 'secure-temporary-login' ); ?></option>
							<option value="weeks"><?php esc_html_e( 'weeks', 'secure-temporary-login' ); ?></option>
							<option value="months"><?php esc_html_e( 'months', 'secure-temporary-login' ); ?></option>
							<option value="years"><?php esc_html_e( 'years', 'secure-temporary-login' ); ?></option>
						</select>
					</span>

					<span data-sectl-for="date" hidden>
						<label class="screen-reader-text" for="sectl-f-expiry_date"><?php esc_html_e( 'Expiry date and time', 'secure-temporary-login' ); ?></label>
						<input type="datetime-local" id="sectl-f-expiry_date" name="expiry_date">
					</span>
				</div>

				<div class="sectl-expiry-start" data-sectl-for="relative">
					<span class="sectl-expiry-start__label"><?php esc_html_e( 'Start the countdown', 'secure-temporary-login' ); ?></span>
					<label><input type="radio" name="expiry_start" value="now" checked> <?php esc_html_e( 'now', 'secure-temporary-login' ); ?></label>
					<label><input type="radio" name="expiry_start" value="first_login"> <?php esc_html_e( 'at first sign-in', 'secure-temporary-login' ); ?></label>
				</div>
				<p class="description sectl-current-expiry" hidden></p>
				<div class="notice notice-warning inline" data-sectl-for="never" hidden>
					<p><?php esc_html_e( 'This access will stay valid until you revoke it. Review it regularly.', 'secure-temporary-login' ); ?></p>
				</div>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: timezone name. */ __( 'Times use the site timezone (%s).', 'secure-temporary-login' ), wp_timezone_string() ) ); ?></p>
			</fieldset>

			<div class="sectl-field sectl-send-email" hidden>
				<label><input type="checkbox" name="send_email" value="1"> <?php esc_html_e( 'E-mail the link to this address now', 'secure-temporary-login' ); ?></label>
			</div>

			<details class="sectl-advanced">
				<summary><?php esc_html_e( 'Advanced options', 'secure-temporary-login' ); ?> <span class="sectl-advanced__hint"><?php esc_html_e( 'start time, usage limit, IP allowlist, landing page, language', 'secure-temporary-login' ); ?></span></summary>
				<div class="sectl-advanced__body">
					<div class="sectl-field-grid">
						<div class="sectl-field">
							<label for="sectl-f-starts_at"><?php esc_html_e( 'Access starts', 'secure-temporary-login' ); ?></label>
							<input type="datetime-local" id="sectl-f-starts_at" name="starts_at" aria-describedby="sectl-f-starts_at-help">
							<p class="description" id="sectl-f-starts_at-help"><?php esc_html_e( 'Leave empty to start immediately.', 'secure-temporary-login' ); ?></p>
						</div>
						<div class="sectl-field">
							<label for="sectl-f-max_uses"><?php esc_html_e( 'Usage limit', 'secure-temporary-login' ); ?></label>
							<input type="number" id="sectl-f-max_uses" name="max_uses" min="0" step="1" placeholder="<?php esc_attr_e( 'Unlimited', 'secure-temporary-login' ); ?>" aria-describedby="sectl-f-max_uses-help">
							<p class="description" id="sectl-f-max_uses-help"><?php esc_html_e( 'How many times the link can be used to sign in. 1 = single use.', 'secure-temporary-login' ); ?></p>
						</div>
					</div>

					<div class="sectl-field">
						<label for="sectl-f-allowed_ips"><?php esc_html_e( 'Allowed IP addresses', 'secure-temporary-login' ); ?></label>
						<textarea id="sectl-f-allowed_ips" name="allowed_ips" rows="2" placeholder="203.0.113.7&#10;198.51.100.0/24" aria-describedby="sectl-f-allowed_ips-help"></textarea>
						<p class="description" id="sectl-f-allowed_ips-help">
							<?php
							/* translators: %s: current IP address. */
							echo esc_html( sprintf( __( 'One IP address or CIDR range per line. Leave empty to allow any location. Enforced at sign-in and on every request. Your IP: %s', 'secure-temporary-login' ), Util::client_ip() ) );
							?>
						</p>
					</div>

					<div class="sectl-field-grid">
						<div class="sectl-field">
							<label for="sectl-f-redirect_type"><?php esc_html_e( 'After sign-in, go to', 'secure-temporary-login' ); ?></label>
							<select id="sectl-f-redirect_type" name="redirect_type">
								<option value="dashboard"><?php esc_html_e( 'Dashboard', 'secure-temporary-login' ); ?></option>
								<option value="home"><?php esc_html_e( 'Home page', 'secure-temporary-login' ); ?></option>
								<?php if ( $sectl_wc ) : ?>
									<option value="myaccount"><?php esc_html_e( 'WooCommerce: My account', 'secure-temporary-login' ); ?></option>
								<?php endif; ?>
								<option value="page"><?php esc_html_e( 'A page…', 'secure-temporary-login' ); ?></option>
								<option value="url"><?php esc_html_e( 'A specific address on this site…', 'secure-temporary-login' ); ?></option>
							</select>
						</div>
						<div class="sectl-field" data-sectl-for="redirect-page" hidden>
							<label for="sectl-f-redirect_page"><?php esc_html_e( 'Page', 'secure-temporary-login' ); ?></label>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'redirect_page',
									'id'                => 'sectl-f-redirect_page',
									'show_option_none'  => esc_html__( '— Select —', 'secure-temporary-login' ),
									'option_none_value' => '0',
									'post_status'       => array( 'publish', 'private' ),
								)
							);
							?>
						</div>
						<div class="sectl-field" data-sectl-for="redirect-url" hidden>
							<label for="sectl-f-redirect_url"><?php esc_html_e( 'Address', 'secure-temporary-login' ); ?></label>
							<input type="text" id="sectl-f-redirect_url" name="redirect_url" placeholder="/wp-admin/edit.php">
						</div>
					</div>

					<div class="sectl-field-grid">
						<div class="sectl-field">
							<label for="sectl-f-locale"><?php esc_html_e( 'Language', 'secure-temporary-login' ); ?></label>
							<?php
							wp_dropdown_languages(
								array(
									'name'      => 'locale',
									'id'        => 'sectl-f-locale',
									'selected'  => '',
									'languages' => get_available_languages(),
									'show_available_translations' => false,
									'show_option_site_default' => true,
								)
							);
							?>
						</div>
						<div class="sectl-field sectl-field--check">
							<label><input type="checkbox" name="require_confirm" value="1"> <?php esc_html_e( 'Show a confirmation page before signing in', 'secure-temporary-login' ); ?></label>
							<p class="description"><?php esc_html_e( 'Prevents link scanners and previews from using the link.', 'secure-temporary-login' ); ?></p>
						</div>
					</div>

					<div class="sectl-field">
						<label for="sectl-f-notes"><?php esc_html_e( 'Internal notes', 'secure-temporary-login' ); ?></label>
						<textarea id="sectl-f-notes" name="notes" rows="2" maxlength="2000" placeholder="<?php esc_attr_e( 'e.g. Ticket #482 – checkout bug', 'secure-temporary-login' ); ?>"></textarea>
					</div>
				</div>
			</details>
		</div>

		<footer class="sectl-dialog__footer">
			<button type="button" class="button" data-sectl-close><?php esc_html_e( 'Cancel', 'secure-temporary-login' ); ?></button>
			<button type="submit" class="button button-primary" data-create="<?php esc_attr_e( 'Create access link', 'secure-temporary-login' ); ?>" data-edit="<?php esc_attr_e( 'Save changes', 'secure-temporary-login' ); ?>"><?php esc_html_e( 'Create access link', 'secure-temporary-login' ); ?></button>
		</footer>
	</form>
</dialog>

<dialog id="sectl-result-dialog" class="sectl-dialog" aria-labelledby="sectl-result-title">
	<header class="sectl-dialog__header sectl-dialog__header--success">
		<h2 id="sectl-result-title"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <span class="sectl-result-heading"><?php esc_html_e( 'Access link ready', 'secure-temporary-login' ); ?></span></h2>
	</header>
	<div class="sectl-dialog__body">
		<p class="sectl-result-summary"></p>
		<label for="sectl-result-link" class="sectl-label"><?php esc_html_e( 'Sign-in link', 'secure-temporary-login' ); ?></label>
		<div class="sectl-copy-row">
			<input type="text" id="sectl-result-link" readonly spellcheck="false">
			<button type="button" class="button button-primary" data-sectl-copy="#sectl-result-link"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span> <?php esc_html_e( 'Copy', 'secure-temporary-login' ); ?></button>
		</div>
		<p class="sectl-result-note sectl-result-note--once"><span class="dashicons dashicons-info" aria-hidden="true"></span> <?php esc_html_e( 'Copy this link now. For your security it will not be shown again — you can always generate a new one.', 'secure-temporary-login' ); ?></p>
		<p class="sectl-result-note sectl-result-note--stored"><span class="dashicons dashicons-info" aria-hidden="true"></span> <?php esc_html_e( 'You can copy this link again later from the list.', 'secure-temporary-login' ); ?></p>
		<p class="sectl-result-note"><?php esc_html_e( 'Anyone with this link can sign in. Share it only through a channel you trust.', 'secure-temporary-login' ); ?></p>
		<div class="sectl-result-email" hidden>
			<button type="button" class="button" data-sectl-send-email><span class="dashicons dashicons-email" aria-hidden="true"></span> <span class="sectl-result-email__label"></span></button>
		</div>
		<p class="sectl-result-status" role="status" aria-live="polite"></p>
	</div>
	<footer class="sectl-dialog__footer">
		<button type="button" class="button button-primary" data-sectl-close><?php esc_html_e( 'Done', 'secure-temporary-login' ); ?></button>
	</footer>
</dialog>

<dialog id="sectl-extend-dialog" class="sectl-dialog" aria-labelledby="sectl-extend-title">
	<form id="sectl-extend-form" novalidate>
		<header class="sectl-dialog__header">
			<h2 id="sectl-extend-title" data-extend="<?php esc_attr_e( 'Extend access', 'secure-temporary-login' ); ?>" data-reactivate="<?php esc_attr_e( 'Reactivate access', 'secure-temporary-login' ); ?>"><?php esc_html_e( 'Extend access', 'secure-temporary-login' ); ?></h2>
			<button type="button" class="sectl-dialog__close" data-sectl-close aria-label="<?php esc_attr_e( 'Close', 'secure-temporary-login' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
		</header>
		<div class="sectl-dialog__body">
			<p class="sectl-extend-intro"></p>
			<div class="sectl-form-error" role="alert" hidden></div>
			<fieldset class="sectl-field">
				<legend class="sectl-extend-legend"><?php esc_html_e( 'Add', 'secure-temporary-login' ); ?></legend>
				<div class="sectl-quick">
					<label><input type="radio" name="extend" value="3600"> <span><?php esc_html_e( '1 hour', 'secure-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="86400" checked> <span><?php esc_html_e( '1 day', 'secure-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="604800"> <span><?php esc_html_e( '7 days', 'secure-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="2592000"> <span><?php esc_html_e( '30 days', 'secure-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="custom"> <span><?php esc_html_e( 'Custom', 'secure-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="until"> <span><?php esc_html_e( 'Until date', 'secure-temporary-login' ); ?></span></label>
					<?php if ( $sectl_settings->get( 'allow_never' ) ) : ?>
						<label><input type="radio" name="extend" value="never"> <span><?php esc_html_e( 'Never expire', 'secure-temporary-login' ); ?></span></label>
					<?php endif; ?>
				</div>
			</fieldset>
			<div class="sectl-inline-fields" data-sectl-for="extend-custom" hidden>
				<label class="screen-reader-text" for="sectl-x-amount"><?php esc_html_e( 'Amount', 'secure-temporary-login' ); ?></label>
				<input type="number" id="sectl-x-amount" name="amount" min="1" value="2" class="small-text">
				<label class="screen-reader-text" for="sectl-x-unit"><?php esc_html_e( 'Unit', 'secure-temporary-login' ); ?></label>
				<select id="sectl-x-unit" name="unit">
					<option value="hours"><?php esc_html_e( 'hours', 'secure-temporary-login' ); ?></option>
					<option value="days" selected><?php esc_html_e( 'days', 'secure-temporary-login' ); ?></option>
					<option value="weeks"><?php esc_html_e( 'weeks', 'secure-temporary-login' ); ?></option>
					<option value="months"><?php esc_html_e( 'months', 'secure-temporary-login' ); ?></option>
				</select>
			</div>
			<div class="sectl-field" data-sectl-for="extend-until" hidden>
				<label for="sectl-x-until"><?php esc_html_e( 'New expiry', 'secure-temporary-login' ); ?></label>
				<input type="datetime-local" id="sectl-x-until" name="until">
			</div>
		</div>
		<footer class="sectl-dialog__footer">
			<button type="button" class="button" data-sectl-close><?php esc_html_e( 'Cancel', 'secure-temporary-login' ); ?></button>
			<button type="submit" class="button button-primary" data-extend="<?php esc_attr_e( 'Extend', 'secure-temporary-login' ); ?>" data-reactivate="<?php esc_attr_e( 'Reactivate', 'secure-temporary-login' ); ?>"><?php esc_html_e( 'Extend', 'secure-temporary-login' ); ?></button>
		</footer>
	</form>
</dialog>

<dialog id="sectl-confirm-dialog" class="sectl-dialog sectl-dialog--narrow" aria-labelledby="sectl-confirm-title" aria-describedby="sectl-confirm-message">
	<header class="sectl-dialog__header">
		<h2 id="sectl-confirm-title"></h2>
	</header>
	<div class="sectl-dialog__body">
		<p id="sectl-confirm-message"></p>
	</div>
	<footer class="sectl-dialog__footer">
		<button type="button" class="button" data-sectl-cancel><?php esc_html_e( 'Cancel', 'secure-temporary-login' ); ?></button>
		<button type="button" class="button button-primary" data-sectl-ok></button>
	</footer>
</dialog>

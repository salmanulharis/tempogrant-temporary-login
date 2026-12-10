<?php
/**
 * Dialogs used on the access screen.
 *
 * Variables: $plugin (Plugin), $network (bool).
 *
 * @package TempoGrant
 */

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Guard;
use TempoGrant\TemporaryLogin\Util;

defined( 'ABSPATH' ) || exit;

$tempogrant_settings = $plugin->settings;
$tempogrant_roles    = $network ? array() : $plugin->service->assignable_roles( get_current_user_id() );
$tempogrant_default  = (string) $tempogrant_settings->get( 'default_role' );
$tempogrant_wc       = function_exists( 'wc_get_page_permalink' );
$tempogrant_risky    = Guard::risky_active_plugins();
?>
<dialog id="tempogrant-grant-dialog" class="tempogrant-dialog tempogrant-dialog--wide" aria-labelledby="tempogrant-grant-title">
	<form id="tempogrant-grant-form" class="tempogrant-form" novalidate>
		<header class="tempogrant-dialog__header">
			<h2 id="tempogrant-grant-title" data-create="<?php esc_attr_e( 'Create access link', 'tempogrant-temporary-login' ); ?>" data-edit="<?php esc_attr_e( 'Edit access', 'tempogrant-temporary-login' ); ?>"><?php esc_html_e( 'Create access link', 'tempogrant-temporary-login' ); ?></h2>
			<button type="button" class="tempogrant-dialog__close" data-tempogrant-close aria-label="<?php esc_attr_e( 'Close', 'tempogrant-temporary-login' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
		</header>

		<div class="tempogrant-dialog__body">
			<div class="tempogrant-form-error" role="alert" hidden></div>

			<div class="tempogrant-field-grid">
				<div class="tempogrant-field">
					<label for="tempogrant-f-label"><?php esc_html_e( 'Who is this for?', 'tempogrant-temporary-login' ); ?> <span class="tempogrant-optional"><?php esc_html_e( '(optional)', 'tempogrant-temporary-login' ); ?></span></label>
					<input type="text" id="tempogrant-f-label" name="label" maxlength="191" autocomplete="off" placeholder="<?php esc_attr_e( 'e.g. Jane – Acme Support', 'tempogrant-temporary-login' ); ?>">
				</div>
				<div class="tempogrant-field">
					<label for="tempogrant-f-contact_email"><?php esc_html_e( 'E-mail', 'tempogrant-temporary-login' ); ?> <span class="tempogrant-optional"><?php esc_html_e( '(optional)', 'tempogrant-temporary-login' ); ?></span></label>
					<input type="email" id="tempogrant-f-contact_email" name="contact_email" autocomplete="off" aria-describedby="tempogrant-f-contact_email-help">
					<p class="description" id="tempogrant-f-contact_email-help"><?php esc_html_e( 'Only used to send the link and notifications. It is not added to the account.', 'tempogrant-temporary-login' ); ?></p>
				</div>
			</div>

			<?php if ( $network ) : ?>
				<input type="hidden" name="network" value="1">
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This creates network-wide Super Admin access. Super Admins can manage every site, network plugins and themes. Only grant it when truly necessary.', 'tempogrant-temporary-login' ); ?></p></div>
			<?php else : ?>
				<div class="tempogrant-field">
					<label for="tempogrant-f-role"><?php esc_html_e( 'Role', 'tempogrant-temporary-login' ); ?></label>
					<select id="tempogrant-f-role" name="role" required>
						<?php foreach ( $tempogrant_roles as $tempogrant_slug => $tempogrant_name ) : ?>
							<option value="<?php echo esc_attr( $tempogrant_slug ); ?>" <?php selected( $tempogrant_default, $tempogrant_slug ); ?>><?php echo esc_html( $tempogrant_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>

			<fieldset class="tempogrant-field tempogrant-choice-group">
				<legend><?php esc_html_e( 'Access level', 'tempogrant-temporary-login' ); ?></legend>
				<label class="tempogrant-choice">
					<input type="radio" name="access_mode" value="<?php echo esc_attr( Grant::ACCESS_RESTRICT ); ?>">
					<span class="tempogrant-choice__body">
						<strong><span class="dashicons dashicons-shield" aria-hidden="true"></span> <?php esc_html_e( 'Restricted', 'tempogrant-temporary-login' ); ?> <em class="tempogrant-tag"><?php esc_html_e( 'Recommended', 'tempogrant-temporary-login' ); ?></em></strong>
						<span><?php esc_html_e( 'Everything the role allows, except installing, editing or deleting plugins and themes, activating inactive plugins, importing, editing files and posting unfiltered HTML.', 'tempogrant-temporary-login' ); ?></span>
					</span>
				</label>
				<label class="tempogrant-choice">
					<input type="radio" name="access_mode" value="<?php echo esc_attr( Grant::ACCESS_FULL ); ?>">
					<span class="tempogrant-choice__body">
						<strong><span class="dashicons dashicons-unlock" aria-hidden="true"></span> <?php esc_html_e( 'Full', 'tempogrant-temporary-login' ); ?></strong>
						<span><?php esc_html_e( 'Every capability of the role, including installing and editing code.', 'tempogrant-temporary-login' ); ?></span>
					</span>
				</label>
				<div class="notice notice-warning inline tempogrant-full-warning" hidden>
					<p><?php esc_html_e( 'Anyone who can install or edit code can run anything on your site and could bypass every restriction, including expiry, for example by planting a backdoor. Only give full access to people you would trust with your server.', 'tempogrant-temporary-login' ); ?></p>
				</div>
				<p class="description"><?php esc_html_e( 'At every level, temporary users cannot manage users, open registration or change the default role, create application passwords or API keys, change their own account, or disable this plugin. Restricted users can switch other plugins off and back on, but cannot activate plugins that are currently inactive.', 'tempogrant-temporary-login' ); ?></p>
				<?php if ( $tempogrant_risky ) : ?>
					<div class="notice notice-warning inline tempogrant-risky-warning">
						<p>
							<?php
							/* translators: %s: comma separated plugin names. */
							echo esc_html( sprintf( __( 'Active plugins that let administrators run code, edit files or change user roles: %s. A temporary administrator could use them to get around restricted access. Prefer a lower role, or grant administrator access only to people you trust.', 'tempogrant-temporary-login' ), implode( ', ', $tempogrant_risky ) ) );
							?>
						</p>
					</div>
				<?php endif; ?>
			</fieldset>

			<fieldset class="tempogrant-field tempogrant-expiry">
				<legend><?php esc_html_e( 'Access expires', 'tempogrant-temporary-login' ); ?></legend>
				<div class="tempogrant-inline-fields">
					<label class="screen-reader-text" for="tempogrant-f-expiry"><?php esc_html_e( 'Expiry', 'tempogrant-temporary-login' ); ?></label>
					<select id="tempogrant-f-expiry" name="expiry_choice">
						<option value="keep" hidden><?php esc_html_e( 'Keep current expiry', 'tempogrant-temporary-login' ); ?></option>
						<optgroup label="<?php esc_attr_e( 'After', 'tempogrant-temporary-login' ); ?>">
							<?php foreach ( Util::expiry_presets() as $tempogrant_key => $tempogrant_preset ) : ?>
								<option value="<?php echo esc_attr( $tempogrant_key ); ?>"><?php echo esc_html( $tempogrant_preset['label'] ); ?></option>
							<?php endforeach; ?>
							<option value="duration"><?php esc_html_e( 'Custom duration…', 'tempogrant-temporary-login' ); ?></option>
						</optgroup>
						<optgroup label="<?php esc_attr_e( 'Other', 'tempogrant-temporary-login' ); ?>">
							<option value="date"><?php esc_html_e( 'On a specific date…', 'tempogrant-temporary-login' ); ?></option>
							<?php if ( $tempogrant_settings->get( 'allow_never' ) ) : ?>
								<option value="never"><?php esc_html_e( 'Never (not recommended)', 'tempogrant-temporary-login' ); ?></option>
							<?php endif; ?>
						</optgroup>
					</select>

					<span class="tempogrant-duration" data-tempogrant-for="duration" hidden>
						<label class="screen-reader-text" for="tempogrant-f-expiry_amount"><?php esc_html_e( 'Amount', 'tempogrant-temporary-login' ); ?></label>
						<input type="number" id="tempogrant-f-expiry_amount" name="expiry_amount" min="1" step="1" value="2" class="small-text">
						<label class="screen-reader-text" for="tempogrant-f-expiry_unit"><?php esc_html_e( 'Unit', 'tempogrant-temporary-login' ); ?></label>
						<select id="tempogrant-f-expiry_unit" name="expiry_unit">
							<option value="minutes"><?php esc_html_e( 'minutes', 'tempogrant-temporary-login' ); ?></option>
							<option value="hours"><?php esc_html_e( 'hours', 'tempogrant-temporary-login' ); ?></option>
							<option value="days" selected><?php esc_html_e( 'days', 'tempogrant-temporary-login' ); ?></option>
							<option value="weeks"><?php esc_html_e( 'weeks', 'tempogrant-temporary-login' ); ?></option>
							<option value="months"><?php esc_html_e( 'months', 'tempogrant-temporary-login' ); ?></option>
							<option value="years"><?php esc_html_e( 'years', 'tempogrant-temporary-login' ); ?></option>
						</select>
					</span>

					<span data-tempogrant-for="date" hidden>
						<label class="screen-reader-text" for="tempogrant-f-expiry_date"><?php esc_html_e( 'Expiry date and time', 'tempogrant-temporary-login' ); ?></label>
						<input type="datetime-local" id="tempogrant-f-expiry_date" name="expiry_date">
					</span>
				</div>

				<div class="tempogrant-expiry-start" data-tempogrant-for="relative">
					<span class="tempogrant-expiry-start__label"><?php esc_html_e( 'Start the countdown', 'tempogrant-temporary-login' ); ?></span>
					<label><input type="radio" name="expiry_start" value="now" checked> <?php esc_html_e( 'now', 'tempogrant-temporary-login' ); ?></label>
					<label><input type="radio" name="expiry_start" value="first_login"> <?php esc_html_e( 'at first sign-in', 'tempogrant-temporary-login' ); ?></label>
				</div>
				<p class="description tempogrant-current-expiry" hidden></p>
				<div class="notice notice-warning inline" data-tempogrant-for="never" hidden>
					<p><?php esc_html_e( 'This access will stay valid until you revoke it. Review it regularly.', 'tempogrant-temporary-login' ); ?></p>
				</div>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: timezone name. */ __( 'Times use the site timezone (%s).', 'tempogrant-temporary-login' ), wp_timezone_string() ) ); ?></p>
			</fieldset>

			<div class="tempogrant-field tempogrant-send-email" hidden>
				<label><input type="checkbox" name="send_email" value="1"> <?php esc_html_e( 'E-mail the link to this address now', 'tempogrant-temporary-login' ); ?></label>
			</div>

			<details class="tempogrant-advanced">
				<summary><?php esc_html_e( 'Advanced options', 'tempogrant-temporary-login' ); ?> <span class="tempogrant-advanced__hint"><?php esc_html_e( 'start time, usage limit, IP allowlist, landing page, language', 'tempogrant-temporary-login' ); ?></span></summary>
				<div class="tempogrant-advanced__body">
					<div class="tempogrant-field-grid">
						<div class="tempogrant-field">
							<label for="tempogrant-f-starts_at"><?php esc_html_e( 'Access starts', 'tempogrant-temporary-login' ); ?></label>
							<input type="datetime-local" id="tempogrant-f-starts_at" name="starts_at" aria-describedby="tempogrant-f-starts_at-help">
							<p class="description" id="tempogrant-f-starts_at-help"><?php esc_html_e( 'Leave empty to start immediately.', 'tempogrant-temporary-login' ); ?></p>
						</div>
						<div class="tempogrant-field">
							<label for="tempogrant-f-max_uses"><?php esc_html_e( 'Usage limit', 'tempogrant-temporary-login' ); ?></label>
							<input type="number" id="tempogrant-f-max_uses" name="max_uses" min="0" step="1" placeholder="<?php esc_attr_e( 'Unlimited', 'tempogrant-temporary-login' ); ?>" aria-describedby="tempogrant-f-max_uses-help">
							<p class="description" id="tempogrant-f-max_uses-help"><?php esc_html_e( 'How many times the link can be used to sign in. 1 = single use.', 'tempogrant-temporary-login' ); ?></p>
						</div>
					</div>

					<div class="tempogrant-field">
						<label for="tempogrant-f-allowed_ips"><?php esc_html_e( 'Allowed IP addresses', 'tempogrant-temporary-login' ); ?></label>
						<textarea id="tempogrant-f-allowed_ips" name="allowed_ips" rows="2" placeholder="203.0.113.7&#10;198.51.100.0/24" aria-describedby="tempogrant-f-allowed_ips-help"></textarea>
						<p class="description" id="tempogrant-f-allowed_ips-help">
							<?php
							/* translators: %s: current IP address. */
							echo esc_html( sprintf( __( 'One IP address or CIDR range per line. Leave empty to allow any location. Enforced at sign-in and on every request. Your IP: %s', 'tempogrant-temporary-login' ), Util::client_ip() ) );
							?>
						</p>
					</div>

					<div class="tempogrant-field-grid">
						<div class="tempogrant-field">
							<label for="tempogrant-f-redirect_type"><?php esc_html_e( 'After sign-in, go to', 'tempogrant-temporary-login' ); ?></label>
							<select id="tempogrant-f-redirect_type" name="redirect_type">
								<option value="dashboard"><?php esc_html_e( 'Dashboard', 'tempogrant-temporary-login' ); ?></option>
								<option value="home"><?php esc_html_e( 'Home page', 'tempogrant-temporary-login' ); ?></option>
								<?php if ( $tempogrant_wc ) : ?>
									<option value="myaccount"><?php esc_html_e( 'WooCommerce: My account', 'tempogrant-temporary-login' ); ?></option>
								<?php endif; ?>
								<option value="page"><?php esc_html_e( 'A page…', 'tempogrant-temporary-login' ); ?></option>
								<option value="url"><?php esc_html_e( 'A specific address on this site…', 'tempogrant-temporary-login' ); ?></option>
							</select>
						</div>
						<div class="tempogrant-field" data-tempogrant-for="redirect-page" hidden>
							<label for="tempogrant-f-redirect_page"><?php esc_html_e( 'Page', 'tempogrant-temporary-login' ); ?></label>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'redirect_page',
									'id'                => 'tempogrant-f-redirect_page',
									'show_option_none'  => esc_html__( '— Select —', 'tempogrant-temporary-login' ),
									'option_none_value' => '0',
									'post_status'       => array( 'publish', 'private' ),
								)
							);
							?>
						</div>
						<div class="tempogrant-field" data-tempogrant-for="redirect-url" hidden>
							<label for="tempogrant-f-redirect_url"><?php esc_html_e( 'Address', 'tempogrant-temporary-login' ); ?></label>
							<input type="text" id="tempogrant-f-redirect_url" name="redirect_url" placeholder="/wp-admin/edit.php">
						</div>
					</div>

					<div class="tempogrant-field-grid">
						<div class="tempogrant-field">
							<label for="tempogrant-f-locale"><?php esc_html_e( 'Language', 'tempogrant-temporary-login' ); ?></label>
							<?php
							// Without a translations list, wp_dropdown_languages() asks api.wordpress.org for one.
							// Use core's cached list when it exists, otherwise the installed locales: never a remote request.
							$tempogrant_languages    = get_available_languages();
							$tempogrant_translations = get_site_transient( 'available_translations' );
							$tempogrant_translations = is_array( $tempogrant_translations ) ? $tempogrant_translations : array();
							foreach ( $tempogrant_languages as $tempogrant_locale ) {
								if ( ! isset( $tempogrant_translations[ $tempogrant_locale ] ) ) {
									$tempogrant_translations[ $tempogrant_locale ] = array(
										'language'    => $tempogrant_locale,
										'native_name' => $tempogrant_locale,
										'iso'         => array( 1 => strtok( $tempogrant_locale, '_' ) ),
									);
								}
							}
							$tempogrant_translations['en_US'] = array(
								'language'    => 'en_US',
								'native_name' => 'English (United States)',
								'iso'         => array( 1 => 'en' ),
							);
							wp_dropdown_languages(
								array(
									'name'         => 'locale',
									'id'           => 'tempogrant-f-locale',
									'selected'     => '',
									'languages'    => $tempogrant_languages,
									'translations' => $tempogrant_translations,
									'show_available_translations' => false,
									'show_option_site_default' => true,
								)
							);
							?>
						</div>
						<div class="tempogrant-field tempogrant-field--check">
							<label><input type="checkbox" name="require_confirm" value="1"> <?php esc_html_e( 'Show a confirmation page before signing in', 'tempogrant-temporary-login' ); ?></label>
							<p class="description"><?php esc_html_e( 'Prevents link scanners and previews from using the link.', 'tempogrant-temporary-login' ); ?></p>
						</div>
					</div>

					<div class="tempogrant-field">
						<label for="tempogrant-f-notes"><?php esc_html_e( 'Internal notes', 'tempogrant-temporary-login' ); ?></label>
						<textarea id="tempogrant-f-notes" name="notes" rows="2" maxlength="2000" placeholder="<?php esc_attr_e( 'e.g. Ticket #482 – checkout bug', 'tempogrant-temporary-login' ); ?>"></textarea>
					</div>
				</div>
			</details>
		</div>

		<footer class="tempogrant-dialog__footer">
			<button type="button" class="button" data-tempogrant-close><?php esc_html_e( 'Cancel', 'tempogrant-temporary-login' ); ?></button>
			<button type="submit" class="button button-primary" data-create="<?php esc_attr_e( 'Create access link', 'tempogrant-temporary-login' ); ?>" data-edit="<?php esc_attr_e( 'Save changes', 'tempogrant-temporary-login' ); ?>"><?php esc_html_e( 'Create access link', 'tempogrant-temporary-login' ); ?></button>
		</footer>
	</form>
</dialog>

<dialog id="tempogrant-result-dialog" class="tempogrant-dialog" aria-labelledby="tempogrant-result-title">
	<header class="tempogrant-dialog__header tempogrant-dialog__header--success">
		<h2 id="tempogrant-result-title"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <span class="tempogrant-result-heading"><?php esc_html_e( 'Access link ready', 'tempogrant-temporary-login' ); ?></span></h2>
	</header>
	<div class="tempogrant-dialog__body">
		<p class="tempogrant-result-summary"></p>
		<label for="tempogrant-result-link" class="tempogrant-label"><?php esc_html_e( 'Sign-in link', 'tempogrant-temporary-login' ); ?></label>
		<div class="tempogrant-copy-row">
			<input type="text" id="tempogrant-result-link" readonly spellcheck="false">
			<button type="button" class="button button-primary" data-tempogrant-copy="#tempogrant-result-link"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span> <?php esc_html_e( 'Copy', 'tempogrant-temporary-login' ); ?></button>
		</div>
		<p class="tempogrant-result-note tempogrant-result-note--once"><span class="dashicons dashicons-info" aria-hidden="true"></span> <?php esc_html_e( 'Copy this link now. For your security it will not be shown again — you can always generate a new one.', 'tempogrant-temporary-login' ); ?></p>
		<p class="tempogrant-result-note tempogrant-result-note--stored"><span class="dashicons dashicons-info" aria-hidden="true"></span> <?php esc_html_e( 'You can copy this link again later from the list.', 'tempogrant-temporary-login' ); ?></p>
		<p class="tempogrant-result-note"><?php esc_html_e( 'Anyone with this link can sign in. Share it only through a channel you trust.', 'tempogrant-temporary-login' ); ?></p>
		<div class="tempogrant-result-email" hidden>
			<button type="button" class="button" data-tempogrant-send-email><span class="dashicons dashicons-email" aria-hidden="true"></span> <span class="tempogrant-result-email__label"></span></button>
		</div>
		<p class="tempogrant-result-status" role="status" aria-live="polite"></p>
	</div>
	<footer class="tempogrant-dialog__footer">
		<button type="button" class="button button-primary" data-tempogrant-close><?php esc_html_e( 'Done', 'tempogrant-temporary-login' ); ?></button>
	</footer>
</dialog>

<dialog id="tempogrant-extend-dialog" class="tempogrant-dialog" aria-labelledby="tempogrant-extend-title">
	<form id="tempogrant-extend-form" novalidate>
		<header class="tempogrant-dialog__header">
			<h2 id="tempogrant-extend-title" data-extend="<?php esc_attr_e( 'Extend access', 'tempogrant-temporary-login' ); ?>" data-reactivate="<?php esc_attr_e( 'Reactivate access', 'tempogrant-temporary-login' ); ?>"><?php esc_html_e( 'Extend access', 'tempogrant-temporary-login' ); ?></h2>
			<button type="button" class="tempogrant-dialog__close" data-tempogrant-close aria-label="<?php esc_attr_e( 'Close', 'tempogrant-temporary-login' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
		</header>
		<div class="tempogrant-dialog__body">
			<p class="tempogrant-extend-intro"></p>
			<div class="tempogrant-form-error" role="alert" hidden></div>
			<fieldset class="tempogrant-field">
				<legend class="tempogrant-extend-legend"><?php esc_html_e( 'Add', 'tempogrant-temporary-login' ); ?></legend>
				<div class="tempogrant-quick">
					<label><input type="radio" name="extend" value="3600"> <span><?php esc_html_e( '1 hour', 'tempogrant-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="86400" checked> <span><?php esc_html_e( '1 day', 'tempogrant-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="604800"> <span><?php esc_html_e( '7 days', 'tempogrant-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="2592000"> <span><?php esc_html_e( '30 days', 'tempogrant-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="custom"> <span><?php esc_html_e( 'Custom', 'tempogrant-temporary-login' ); ?></span></label>
					<label><input type="radio" name="extend" value="until"> <span><?php esc_html_e( 'Until date', 'tempogrant-temporary-login' ); ?></span></label>
					<?php if ( $tempogrant_settings->get( 'allow_never' ) ) : ?>
						<label><input type="radio" name="extend" value="never"> <span><?php esc_html_e( 'Never expire', 'tempogrant-temporary-login' ); ?></span></label>
					<?php endif; ?>
				</div>
			</fieldset>
			<div class="tempogrant-inline-fields" data-tempogrant-for="extend-custom" hidden>
				<label class="screen-reader-text" for="tempogrant-x-amount"><?php esc_html_e( 'Amount', 'tempogrant-temporary-login' ); ?></label>
				<input type="number" id="tempogrant-x-amount" name="amount" min="1" value="2" class="small-text">
				<label class="screen-reader-text" for="tempogrant-x-unit"><?php esc_html_e( 'Unit', 'tempogrant-temporary-login' ); ?></label>
				<select id="tempogrant-x-unit" name="unit">
					<option value="hours"><?php esc_html_e( 'hours', 'tempogrant-temporary-login' ); ?></option>
					<option value="days" selected><?php esc_html_e( 'days', 'tempogrant-temporary-login' ); ?></option>
					<option value="weeks"><?php esc_html_e( 'weeks', 'tempogrant-temporary-login' ); ?></option>
					<option value="months"><?php esc_html_e( 'months', 'tempogrant-temporary-login' ); ?></option>
				</select>
			</div>
			<div class="tempogrant-field" data-tempogrant-for="extend-until" hidden>
				<label for="tempogrant-x-until"><?php esc_html_e( 'New expiry', 'tempogrant-temporary-login' ); ?></label>
				<input type="datetime-local" id="tempogrant-x-until" name="until">
			</div>
		</div>
		<footer class="tempogrant-dialog__footer">
			<button type="button" class="button" data-tempogrant-close><?php esc_html_e( 'Cancel', 'tempogrant-temporary-login' ); ?></button>
			<button type="submit" class="button button-primary" data-extend="<?php esc_attr_e( 'Extend', 'tempogrant-temporary-login' ); ?>" data-reactivate="<?php esc_attr_e( 'Reactivate', 'tempogrant-temporary-login' ); ?>"><?php esc_html_e( 'Extend', 'tempogrant-temporary-login' ); ?></button>
		</footer>
	</form>
</dialog>

<dialog id="tempogrant-confirm-dialog" class="tempogrant-dialog tempogrant-dialog--narrow" aria-labelledby="tempogrant-confirm-title" aria-describedby="tempogrant-confirm-message">
	<header class="tempogrant-dialog__header">
		<h2 id="tempogrant-confirm-title"></h2>
	</header>
	<div class="tempogrant-dialog__body">
		<p id="tempogrant-confirm-message"></p>
	</div>
	<footer class="tempogrant-dialog__footer">
		<button type="button" class="button" data-tempogrant-cancel><?php esc_html_e( 'Cancel', 'tempogrant-temporary-login' ); ?></button>
		<button type="button" class="button button-primary" data-tempogrant-ok></button>
	</footer>
</dialog>

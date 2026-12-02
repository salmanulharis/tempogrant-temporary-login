<?php
/**
 * Settings tab.
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin\Admin;

use SecureTempLogin\Grant;
use SecureTempLogin\Plugin;
use SecureTempLogin\Settings;
use SecureTempLogin\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page.
 */
final class Settings_Page {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Field name helper.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function name( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key         Key.
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @return void
	 */
	private function checkbox( $key, $label, $description = '' ) {
		$id = 'sectl-set-' . $key;
		?>
		<div class="sectl-check">
			<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $this->name( $key ) ); ?>" value="1" <?php checked( (bool) $this->plugin->settings->get( $key ) ); ?><?php echo $description ? ' aria-describedby="' . esc_attr( $id ) . '-desc"' : ''; ?>>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php if ( $description ) : ?>
				<p class="description" id="<?php echo esc_attr( $id ); ?>-desc"><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public function render() {
		$s       = $this->plugin->settings;
		$roles   = wp_roles()->get_names();
		$visible = (array) $s->get( 'visible_roles' );
		?>
		<form method="post" action="options.php" class="sectl-settings">
			<?php settings_fields( 'sectl_settings_group' ); ?>

			<section class="sectl-card" aria-labelledby="sectl-set-defaults">
				<h2 id="sectl-set-defaults"><?php esc_html_e( 'Defaults for new access', 'secure-temporary-login' ); ?></h2>
				<div class="sectl-field-grid">
					<div class="sectl-field">
						<label for="sectl-set-default_role"><?php esc_html_e( 'Default role', 'secure-temporary-login' ); ?></label>
						<select id="sectl-set-default_role" name="<?php echo esc_attr( $this->name( 'default_role' ) ); ?>">
							<?php foreach ( $roles as $slug => $name ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s->get( 'default_role' ), $slug ); ?>><?php echo esc_html( translate_user_role( $name ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="sectl-field">
						<label for="sectl-set-default_expiry"><?php esc_html_e( 'Default expiry', 'secure-temporary-login' ); ?></label>
						<select id="sectl-set-default_expiry" name="<?php echo esc_attr( $this->name( 'default_expiry' ) ); ?>">
							<?php foreach ( Util::expiry_presets() as $key => $preset ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s->get( 'default_expiry' ), $key ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<fieldset class="sectl-field">
					<legend><?php esc_html_e( 'Default access level', 'secure-temporary-login' ); ?></legend>
					<label class="sectl-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'default_access_mode' ) ); ?>" value="<?php echo esc_attr( Grant::ACCESS_RESTRICT ); ?>" <?php checked( $s->get( 'default_access_mode' ), Grant::ACCESS_RESTRICT ); ?>> <?php esc_html_e( 'Restricted (recommended)', 'secure-temporary-login' ); ?></label>
					<label class="sectl-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'default_access_mode' ) ); ?>" value="<?php echo esc_attr( Grant::ACCESS_FULL ); ?>" <?php checked( $s->get( 'default_access_mode' ), Grant::ACCESS_FULL ); ?>> <?php esc_html_e( 'Full', 'secure-temporary-login' ); ?></label>
					<p class="description"><?php esc_html_e( 'Restricted access blocks installing, editing and deleting plugins and themes, activating inactive plugins, importers, file editing and unfiltered HTML. You can still choose per link.', 'secure-temporary-login' ); ?></p>
				</fieldset>

				<fieldset class="sectl-field">
					<legend><?php esc_html_e( 'Roles offered when creating access', 'secure-temporary-login' ); ?></legend>
					<p class="description"><?php esc_html_e( 'Leave all unchecked to offer every role you are allowed to assign.', 'secure-temporary-login' ); ?></p>
					<div class="sectl-role-grid">
						<?php foreach ( $roles as $slug => $name ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $this->name( 'visible_roles' ) ); ?>[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $visible, true ) ); ?>> <?php echo esc_html( translate_user_role( $name ) ); ?></label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<?php $this->checkbox( 'require_confirm', __( 'Show a confirmation page before signing in (recommended)', 'secure-temporary-login' ), __( 'E-mail security scanners and chat link previews open links automatically. The confirmation step makes sure only a real click signs someone in or uses up a single-use link.', 'secure-temporary-login' ) ); ?>
			</section>

			<section class="sectl-card" aria-labelledby="sectl-set-security">
				<h2 id="sectl-set-security"><?php esc_html_e( 'Link security', 'secure-temporary-login' ); ?></h2>
				<fieldset class="sectl-field">
					<legend class="screen-reader-text"><?php esc_html_e( 'Link storage', 'secure-temporary-login' ); ?></legend>
					<label class="sectl-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'store_links' ) ); ?>" value="0" <?php checked( ! $s->get( 'store_links' ) ); ?>> <strong><?php esc_html_e( 'Show each link only once (recommended)', 'secure-temporary-login' ); ?></strong></label>
					<p class="description sectl-indent"><?php esc_html_e( 'Only a one-way hash is stored. If a link is lost, generate a new one.', 'secure-temporary-login' ); ?></p>
					<label class="sectl-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'store_links' ) ); ?>" value="1" <?php checked( (bool) $s->get( 'store_links' ) ); ?>> <strong><?php esc_html_e( 'Store links encrypted so they can be copied again', 'secure-temporary-login' ); ?></strong></label>
					<p class="description sectl-indent"><?php esc_html_e( 'Links are encrypted with a key derived from the secret keys in wp-config.php. Anyone with both the database and wp-config.php could recover them. Switching back to “only once” deletes all stored links.', 'secure-temporary-login' ); ?></p>
				</fieldset>

				<?php $this->checkbox( 'allow_never', __( 'Allow “Never expires”', 'secure-temporary-login' ) ); ?>
				<div class="notice notice-warning inline sectl-inline-warning" data-sectl-show-if="allow_never">
					<p><?php esc_html_e( 'Access without an expiry stays valid until you revoke it, which defeats the main safety net of temporary access. Use it only for ongoing arrangements you review regularly.', 'secure-temporary-login' ); ?></p>
				</div>
			</section>

			<section class="sectl-card" aria-labelledby="sectl-set-cleanup">
				<h2 id="sectl-set-cleanup"><?php esc_html_e( 'Expired and revoked accounts', 'secure-temporary-login' ); ?></h2>
				<p class="description"><?php esc_html_e( 'When access ends, the account immediately loses its role, sessions and password, so it cannot be used. Keeping it preserves the history and lets you reactivate access later.', 'secure-temporary-login' ); ?></p>
				<fieldset class="sectl-field">
					<legend class="screen-reader-text"><?php esc_html_e( 'Cleanup', 'secure-temporary-login' ); ?></legend>
					<label class="sectl-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'cleanup_enabled' ) ); ?>" value="0" <?php checked( ! $s->get( 'cleanup_enabled' ) ); ?>> <?php esc_html_e( 'Keep disabled accounts (recommended)', 'secure-temporary-login' ); ?></label>
					<div class="sectl-radio">
						<input type="radio" id="sectl-set-cleanup-on" name="<?php echo esc_attr( $this->name( 'cleanup_enabled' ) ); ?>" value="1" <?php checked( (bool) $s->get( 'cleanup_enabled' ) ); ?>>
						<label for="sectl-set-cleanup-on"><?php esc_html_e( 'Permanently delete them after', 'secure-temporary-login' ); ?></label>
						<input type="number" id="sectl-set-cleanup_days" class="small-text" min="0" max="3650" name="<?php echo esc_attr( $this->name( 'cleanup_days' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'cleanup_days' ) ); ?>" aria-label="<?php esc_attr_e( 'Number of days before deletion', 'secure-temporary-login' ); ?>">
						<?php esc_html_e( 'days', 'secure-temporary-login' ); ?>
					</div>
				</fieldset>
				<div class="sectl-field">
					<label for="sectl-set-reassign_to"><?php esc_html_e( 'When a temporary user is deleted, give their content to', 'secure-temporary-login' ); ?></label>
					<select id="sectl-set-reassign_to" name="<?php echo esc_attr( $this->name( 'reassign_to' ) ); ?>">
						<option value="0"><?php esc_html_e( 'The person who created the access', 'secure-temporary-login' ); ?></option>
						<?php foreach ( $this->reassign_candidates() as $sectl_user ) : ?>
							<option value="<?php echo esc_attr( (string) $sectl_user->ID ); ?>" <?php selected( (int) $s->get( 'reassign_to' ), (int) $sectl_user->ID ); ?>><?php echo esc_html( $sectl_user->display_name . ' (' . $sectl_user->user_login . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Content is never deleted. If the chosen person is unavailable, the first administrator receives it.', 'secure-temporary-login' ); ?></p>
				</div>
			</section>

			<section class="sectl-card" aria-labelledby="sectl-set-notify">
				<h2 id="sectl-set-notify"><?php esc_html_e( 'Notifications', 'secure-temporary-login' ); ?></h2>
				<fieldset class="sectl-field">
					<legend><?php esc_html_e( 'Send an e-mail when', 'secure-temporary-login' ); ?></legend>
					<?php
					$this->checkbox( 'notify_first_login', __( 'someone signs in for the first time', 'secure-temporary-login' ) );
					$this->checkbox( 'notify_every_login', __( 'someone signs in (every time)', 'secure-temporary-login' ) );
					$this->checkbox( 'notify_blocked', __( 'a valid link is blocked (expired, revoked, wrong IP, limit reached)', 'secure-temporary-login' ) );
					?>
				</fieldset>
				<fieldset class="sectl-field">
					<legend><?php esc_html_e( 'Recipients', 'secure-temporary-login' ); ?></legend>
					<?php
					$this->checkbox( 'notify_creator', __( 'The administrator who created the access', 'secure-temporary-login' ) );
					/* translators: %s: site admin e-mail address. */
					$this->checkbox( 'notify_admin_email', sprintf( __( 'Site administration e-mail (%s)', 'secure-temporary-login' ), get_option( 'admin_email' ) ) );
					?>
					<label for="sectl-set-notify_extra"><?php esc_html_e( 'Additional addresses', 'secure-temporary-login' ); ?></label>
					<input type="text" class="regular-text" id="sectl-set-notify_extra" name="<?php echo esc_attr( $this->name( 'notify_extra' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'notify_extra' ) ); ?>" placeholder="security@example.com, ops@example.com">
				</fieldset>
				<details class="sectl-advanced">
				<summary><?php esc_html_e( 'Customize the e-mail sent to guests', 'secure-temporary-login' ); ?> <span class="sectl-advanced__hint"><?php esc_html_e( 'subject and message of the link e-mail', 'secure-temporary-login' ); ?></span></summary>
				<div class="sectl-advanced__body">
				<div class="sectl-field">
					<label for="sectl-set-email_subject"><?php esc_html_e( 'Link e-mail subject', 'secure-temporary-login' ); ?></label>
					<input type="text" class="large-text" id="sectl-set-email_subject" name="<?php echo esc_attr( $this->name( 'email_subject' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'email_subject' ) ); ?>">
				</div>
				<div class="sectl-field">
					<label for="sectl-set-email_body"><?php esc_html_e( 'Link e-mail message', 'secure-temporary-login' ); ?></label>
					<textarea class="large-text" rows="8" id="sectl-set-email_body" name="<?php echo esc_attr( $this->name( 'email_body' ) ); ?>" aria-describedby="sectl-placeholders"><?php echo esc_textarea( (string) $s->get( 'email_body' ) ); ?></textarea>
					<p class="description" id="sectl-placeholders">
						<?php esc_html_e( 'Placeholders:', 'secure-temporary-login' ); ?>
						<code>{name}</code> <code>{site_name}</code> <code>{site_url}</code> <code>{role}</code> <code>{expires}</code> <code>{login_link}</code>
					</p>
				</div>
				</div>
				</details>
			</section>

			<section class="sectl-card" aria-labelledby="sectl-set-log">
				<h2 id="sectl-set-log"><?php esc_html_e( 'Activity log', 'secure-temporary-login' ); ?></h2>
				<?php $this->checkbox( 'track_activity', __( 'Record key actions of temporary users', 'secure-temporary-login' ), __( 'Content published, updated or deleted, media uploads, plugin and theme changes, important settings and WooCommerce order status changes.', 'secure-temporary-login' ) ); ?>
				<?php $this->checkbox( 'anonymize_ip', __( 'Anonymize IP addresses in the log', 'secure-temporary-login' ) ); ?>
				<div class="sectl-field">
					<label for="sectl-set-log_retention_days"><?php esc_html_e( 'Keep log entries for', 'secure-temporary-login' ); ?></label>
					<input type="number" class="small-text" min="0" max="3650" id="sectl-set-log_retention_days" name="<?php echo esc_attr( $this->name( 'log_retention_days' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'log_retention_days' ) ); ?>">
					<?php esc_html_e( 'days (0 keeps them forever)', 'secure-temporary-login' ); ?>
				</div>
			</section>

			<section class="sectl-card" aria-labelledby="sectl-set-uninstall">
				<h2 id="sectl-set-uninstall"><?php esc_html_e( 'Uninstall', 'secure-temporary-login' ); ?></h2>
				<?php $this->checkbox( 'delete_on_uninstall', __( 'When the plugin is deleted, remove all temporary users, logs and settings', 'secure-temporary-login' ), __( 'Content created by temporary users is reassigned, not deleted. Deactivating the plugin always disables every temporary account, whatever this setting.', 'secure-temporary-login' ) ); ?>
			</section>

			<?php submit_button(); ?>
		</form>

		<section class="sectl-card sectl-card--danger" aria-labelledby="sectl-set-emergency">
			<h2 id="sectl-set-emergency"><?php esc_html_e( 'Emergency', 'secure-temporary-login' ); ?></h2>
			<p><?php esc_html_e( 'Immediately revoke every active temporary access on this site and sign everyone out. You can reactivate individual access afterwards.', 'secure-temporary-login' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sectl-confirm="<?php esc_attr_e( 'Revoke all active temporary access now? Everyone using a temporary link will be signed out.', 'secure-temporary-login' ); ?>">
				<?php wp_nonce_field( 'sectl_tools' ); ?>
				<input type="hidden" name="action" value="sectl_tools">
				<input type="hidden" name="tool" value="revoke_all">
				<input type="hidden" name="_back" value="<?php echo esc_url( Admin::page_url( array( 'tab' => 'settings' ) ) ); ?>">
				<button type="submit" class="button sectl-button-danger"><?php esc_html_e( 'Revoke all access now', 'secure-temporary-login' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Users who can receive content of deleted temporary users (never temporary users).
	 *
	 * @return \WP_User[]
	 */
	private function reassign_candidates() {
		return get_users(
			array(
				'capability' => array( 'edit_posts' ),
				'orderby'    => 'display_name',
				'number'     => 500,
				'fields'     => array( 'ID', 'display_name', 'user_login' ),
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin settings screen only.
					array(
						'key'     => '_sectl_grant_id',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}
}

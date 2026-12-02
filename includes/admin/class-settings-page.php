<?php
/**
 * Settings tab.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Settings;
use TempoGrant\TemporaryLogin\Util;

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
		$id = 'tempogrant-set-' . $key;
		?>
		<div class="tempogrant-check">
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
		<form method="post" action="options.php" class="tempogrant-settings">
			<?php settings_fields( 'tempogrant_settings_group' ); ?>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-defaults">
				<h2 id="tempogrant-set-defaults"><?php esc_html_e( 'Defaults for new access', 'tempogrant-temporary-login' ); ?></h2>
				<div class="tempogrant-field-grid">
					<div class="tempogrant-field">
						<label for="tempogrant-set-default_role"><?php esc_html_e( 'Default role', 'tempogrant-temporary-login' ); ?></label>
						<select id="tempogrant-set-default_role" name="<?php echo esc_attr( $this->name( 'default_role' ) ); ?>">
							<?php foreach ( $roles as $slug => $name ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s->get( 'default_role' ), $slug ); ?>><?php echo esc_html( translate_user_role( $name ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="tempogrant-field">
						<label for="tempogrant-set-default_expiry"><?php esc_html_e( 'Default expiry', 'tempogrant-temporary-login' ); ?></label>
						<select id="tempogrant-set-default_expiry" name="<?php echo esc_attr( $this->name( 'default_expiry' ) ); ?>">
							<?php foreach ( Util::expiry_presets() as $key => $preset ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s->get( 'default_expiry' ), $key ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<fieldset class="tempogrant-field">
					<legend><?php esc_html_e( 'Default access level', 'tempogrant-temporary-login' ); ?></legend>
					<label class="tempogrant-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'default_access_mode' ) ); ?>" value="<?php echo esc_attr( Grant::ACCESS_RESTRICT ); ?>" <?php checked( $s->get( 'default_access_mode' ), Grant::ACCESS_RESTRICT ); ?>> <?php esc_html_e( 'Restricted (recommended)', 'tempogrant-temporary-login' ); ?></label>
					<label class="tempogrant-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'default_access_mode' ) ); ?>" value="<?php echo esc_attr( Grant::ACCESS_FULL ); ?>" <?php checked( $s->get( 'default_access_mode' ), Grant::ACCESS_FULL ); ?>> <?php esc_html_e( 'Full', 'tempogrant-temporary-login' ); ?></label>
					<p class="description"><?php esc_html_e( 'Restricted access blocks installing, editing and deleting plugins and themes, activating inactive plugins, importers, file editing and unfiltered HTML. You can still choose per link.', 'tempogrant-temporary-login' ); ?></p>
				</fieldset>

				<fieldset class="tempogrant-field">
					<legend><?php esc_html_e( 'Roles offered when creating access', 'tempogrant-temporary-login' ); ?></legend>
					<p class="description"><?php esc_html_e( 'Leave all unchecked to offer every role you are allowed to assign.', 'tempogrant-temporary-login' ); ?></p>
					<div class="tempogrant-role-grid">
						<?php foreach ( $roles as $slug => $name ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $this->name( 'visible_roles' ) ); ?>[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $visible, true ) ); ?>> <?php echo esc_html( translate_user_role( $name ) ); ?></label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<?php $this->checkbox( 'require_confirm', __( 'Show a confirmation page before signing in (recommended)', 'tempogrant-temporary-login' ), __( 'E-mail security scanners and chat link previews open links automatically. The confirmation step makes sure only a real click signs someone in or uses up a single-use link.', 'tempogrant-temporary-login' ) ); ?>
			</section>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-security">
				<h2 id="tempogrant-set-security"><?php esc_html_e( 'Link security', 'tempogrant-temporary-login' ); ?></h2>
				<fieldset class="tempogrant-field">
					<legend class="screen-reader-text"><?php esc_html_e( 'Link storage', 'tempogrant-temporary-login' ); ?></legend>
					<label class="tempogrant-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'store_links' ) ); ?>" value="0" <?php checked( ! $s->get( 'store_links' ) ); ?>> <strong><?php esc_html_e( 'Show each link only once (recommended)', 'tempogrant-temporary-login' ); ?></strong></label>
					<p class="description tempogrant-indent"><?php esc_html_e( 'Only a one-way hash is stored. If a link is lost, generate a new one.', 'tempogrant-temporary-login' ); ?></p>
					<label class="tempogrant-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'store_links' ) ); ?>" value="1" <?php checked( (bool) $s->get( 'store_links' ) ); ?>> <strong><?php esc_html_e( 'Store links encrypted so they can be copied again', 'tempogrant-temporary-login' ); ?></strong></label>
					<p class="description tempogrant-indent"><?php esc_html_e( 'Links are encrypted with a key derived from the secret keys in wp-config.php. Anyone with both the database and wp-config.php could recover them. Switching back to “only once” deletes all stored links.', 'tempogrant-temporary-login' ); ?></p>
				</fieldset>

				<?php $this->checkbox( 'allow_never', __( 'Allow “Never expires”', 'tempogrant-temporary-login' ) ); ?>
				<div class="notice notice-warning inline tempogrant-inline-warning" data-tempogrant-show-if="allow_never">
					<p><?php esc_html_e( 'Access without an expiry stays valid until you revoke it, which defeats the main safety net of temporary access. Use it only for ongoing arrangements you review regularly.', 'tempogrant-temporary-login' ); ?></p>
				</div>
			</section>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-cleanup">
				<h2 id="tempogrant-set-cleanup"><?php esc_html_e( 'Expired and revoked accounts', 'tempogrant-temporary-login' ); ?></h2>
				<p class="description"><?php esc_html_e( 'When access ends, the account immediately loses its role, sessions and password, so it cannot be used. Keeping it preserves the history and lets you reactivate access later.', 'tempogrant-temporary-login' ); ?></p>
				<fieldset class="tempogrant-field">
					<legend class="screen-reader-text"><?php esc_html_e( 'Cleanup', 'tempogrant-temporary-login' ); ?></legend>
					<label class="tempogrant-radio"><input type="radio" name="<?php echo esc_attr( $this->name( 'cleanup_enabled' ) ); ?>" value="0" <?php checked( ! $s->get( 'cleanup_enabled' ) ); ?>> <?php esc_html_e( 'Keep disabled accounts (recommended)', 'tempogrant-temporary-login' ); ?></label>
					<div class="tempogrant-radio">
						<input type="radio" id="tempogrant-set-cleanup-on" name="<?php echo esc_attr( $this->name( 'cleanup_enabled' ) ); ?>" value="1" <?php checked( (bool) $s->get( 'cleanup_enabled' ) ); ?>>
						<label for="tempogrant-set-cleanup-on"><?php esc_html_e( 'Permanently delete them after', 'tempogrant-temporary-login' ); ?></label>
						<input type="number" id="tempogrant-set-cleanup_days" class="small-text" min="0" max="3650" name="<?php echo esc_attr( $this->name( 'cleanup_days' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'cleanup_days' ) ); ?>" aria-label="<?php esc_attr_e( 'Number of days before deletion', 'tempogrant-temporary-login' ); ?>">
						<?php esc_html_e( 'days', 'tempogrant-temporary-login' ); ?>
					</div>
				</fieldset>
				<div class="tempogrant-field">
					<label for="tempogrant-set-reassign_to"><?php esc_html_e( 'When a temporary user is deleted, give their content to', 'tempogrant-temporary-login' ); ?></label>
					<select id="tempogrant-set-reassign_to" name="<?php echo esc_attr( $this->name( 'reassign_to' ) ); ?>">
						<option value="0"><?php esc_html_e( 'The person who created the access', 'tempogrant-temporary-login' ); ?></option>
						<?php foreach ( $this->reassign_candidates() as $tempogrant_user ) : ?>
							<option value="<?php echo esc_attr( (string) $tempogrant_user->ID ); ?>" <?php selected( (int) $s->get( 'reassign_to' ), (int) $tempogrant_user->ID ); ?>><?php echo esc_html( $tempogrant_user->display_name . ' (' . $tempogrant_user->user_login . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Content is never deleted. If the chosen person is unavailable, the first administrator receives it.', 'tempogrant-temporary-login' ); ?></p>
				</div>
			</section>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-notify">
				<h2 id="tempogrant-set-notify"><?php esc_html_e( 'Notifications', 'tempogrant-temporary-login' ); ?></h2>
				<fieldset class="tempogrant-field">
					<legend><?php esc_html_e( 'Send an e-mail when', 'tempogrant-temporary-login' ); ?></legend>
					<?php
					$this->checkbox( 'notify_first_login', __( 'someone signs in for the first time', 'tempogrant-temporary-login' ) );
					$this->checkbox( 'notify_every_login', __( 'someone signs in (every time)', 'tempogrant-temporary-login' ) );
					$this->checkbox( 'notify_blocked', __( 'a valid link is blocked (expired, revoked, wrong IP, limit reached)', 'tempogrant-temporary-login' ) );
					?>
				</fieldset>
				<fieldset class="tempogrant-field">
					<legend><?php esc_html_e( 'Recipients', 'tempogrant-temporary-login' ); ?></legend>
					<?php
					$this->checkbox( 'notify_creator', __( 'The administrator who created the access', 'tempogrant-temporary-login' ) );
					/* translators: %s: site admin e-mail address. */
					$this->checkbox( 'notify_admin_email', sprintf( __( 'Site administration e-mail (%s)', 'tempogrant-temporary-login' ), get_option( 'admin_email' ) ) );
					?>
					<label for="tempogrant-set-notify_extra"><?php esc_html_e( 'Additional addresses', 'tempogrant-temporary-login' ); ?></label>
					<input type="text" class="regular-text" id="tempogrant-set-notify_extra" name="<?php echo esc_attr( $this->name( 'notify_extra' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'notify_extra' ) ); ?>" placeholder="security@example.com, ops@example.com">
				</fieldset>
				<details class="tempogrant-advanced">
				<summary><?php esc_html_e( 'Customize the e-mail sent to guests', 'tempogrant-temporary-login' ); ?> <span class="tempogrant-advanced__hint"><?php esc_html_e( 'subject and message of the link e-mail', 'tempogrant-temporary-login' ); ?></span></summary>
				<div class="tempogrant-advanced__body">
				<div class="tempogrant-field">
					<label for="tempogrant-set-email_subject"><?php esc_html_e( 'Link e-mail subject', 'tempogrant-temporary-login' ); ?></label>
					<input type="text" class="large-text" id="tempogrant-set-email_subject" name="<?php echo esc_attr( $this->name( 'email_subject' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'email_subject' ) ); ?>">
				</div>
				<div class="tempogrant-field">
					<label for="tempogrant-set-email_body"><?php esc_html_e( 'Link e-mail message', 'tempogrant-temporary-login' ); ?></label>
					<textarea class="large-text" rows="8" id="tempogrant-set-email_body" name="<?php echo esc_attr( $this->name( 'email_body' ) ); ?>" aria-describedby="tempogrant-placeholders"><?php echo esc_textarea( (string) $s->get( 'email_body' ) ); ?></textarea>
					<p class="description" id="tempogrant-placeholders">
						<?php esc_html_e( 'Placeholders:', 'tempogrant-temporary-login' ); ?>
						<code>{name}</code> <code>{site_name}</code> <code>{site_url}</code> <code>{role}</code> <code>{expires}</code> <code>{login_link}</code>
					</p>
				</div>
				</div>
				</details>
			</section>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-log">
				<h2 id="tempogrant-set-log"><?php esc_html_e( 'Activity log', 'tempogrant-temporary-login' ); ?></h2>
				<?php $this->checkbox( 'track_activity', __( 'Record key actions of temporary users', 'tempogrant-temporary-login' ), __( 'Content published, updated or deleted, media uploads, plugin and theme changes, important settings and WooCommerce order status changes.', 'tempogrant-temporary-login' ) ); ?>
				<?php $this->checkbox( 'anonymize_ip', __( 'Anonymize IP addresses in the log', 'tempogrant-temporary-login' ) ); ?>
				<div class="tempogrant-field">
					<label for="tempogrant-set-log_retention_days"><?php esc_html_e( 'Keep log entries for', 'tempogrant-temporary-login' ); ?></label>
					<input type="number" class="small-text" min="0" max="3650" id="tempogrant-set-log_retention_days" name="<?php echo esc_attr( $this->name( 'log_retention_days' ) ); ?>" value="<?php echo esc_attr( (string) $s->get( 'log_retention_days' ) ); ?>">
					<?php esc_html_e( 'days (0 keeps them forever)', 'tempogrant-temporary-login' ); ?>
				</div>
			</section>

			<section class="tempogrant-card" aria-labelledby="tempogrant-set-uninstall">
				<h2 id="tempogrant-set-uninstall"><?php esc_html_e( 'Uninstall', 'tempogrant-temporary-login' ); ?></h2>
				<?php $this->checkbox( 'delete_on_uninstall', __( 'When the plugin is deleted, remove all temporary users, logs and settings', 'tempogrant-temporary-login' ), __( 'Content created by temporary users is reassigned, not deleted. Deactivating the plugin always disables every temporary account, whatever this setting.', 'tempogrant-temporary-login' ) ); ?>
			</section>

			<?php submit_button(); ?>
		</form>

		<section class="tempogrant-card tempogrant-card--danger" aria-labelledby="tempogrant-set-emergency">
			<h2 id="tempogrant-set-emergency"><?php esc_html_e( 'Emergency', 'tempogrant-temporary-login' ); ?></h2>
			<p><?php esc_html_e( 'Immediately revoke every active temporary access on this site and sign everyone out. You can reactivate individual access afterwards.', 'tempogrant-temporary-login' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-tempogrant-confirm="<?php esc_attr_e( 'Revoke all active temporary access now? Everyone using a temporary link will be signed out.', 'tempogrant-temporary-login' ); ?>">
				<?php wp_nonce_field( 'tempogrant_tools' ); ?>
				<input type="hidden" name="action" value="tempogrant_tools">
				<input type="hidden" name="tool" value="revoke_all">
				<input type="hidden" name="_back" value="<?php echo esc_url( Admin::page_url( array( 'tab' => 'settings' ) ) ); ?>">
				<button type="submit" class="button tempogrant-button-danger"><?php esc_html_e( 'Revoke all access now', 'tempogrant-temporary-login' ); ?></button>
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
						'key'     => '_tempogrant_grant_id',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}
}

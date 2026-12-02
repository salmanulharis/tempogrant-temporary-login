<?php
/**
 * Empty state shown before any access exists.
 *
 * @package TempoGrant
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="tempogrant-empty">
	<div class="tempogrant-empty__icon" aria-hidden="true"><span class="dashicons dashicons-admin-network"></span></div>
	<h2><?php esc_html_e( 'Give someone temporary access — without sharing a password', 'tempogrant-temporary-login' ); ?></h2>
	<p><?php esc_html_e( 'Create a private sign-in link for a developer, support agent or guest editor. Access is restricted by default, ends automatically, and you can revoke it at any time.', 'tempogrant-temporary-login' ); ?></p>
	<ul class="tempogrant-empty__points">
		<li><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e( 'No password to share or reset afterwards', 'tempogrant-temporary-login' ); ?></li>
		<li><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php esc_html_e( 'Expires on its own — extend with one click', 'tempogrant-temporary-login' ); ?></li>
		<li><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Every sign-in and key action is logged', 'tempogrant-temporary-login' ); ?></li>
	</ul>
	<button type="button" class="button button-primary button-hero" data-tempogrant-action="create"><?php esc_html_e( 'Create your first access link', 'tempogrant-temporary-login' ); ?></button>
</div>

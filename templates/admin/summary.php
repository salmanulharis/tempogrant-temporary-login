<?php
/**
 * Summary cards above the access list.
 *
 * Variables: $counts (array).
 *
 * @package TempoGrant
 */

use TempoGrant\TemporaryLogin\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$tempogrant_cards = array(
	array(
		'view'  => 'active',
		'count' => $counts['active'],
		'label' => __( 'Active', 'tempogrant-temporary-login' ),
		'tone'  => 'active',
		'icon'  => 'yes-alt',
	),
	array(
		'view'  => 'scheduled',
		'count' => $counts['scheduled'],
		'label' => __( 'Scheduled', 'tempogrant-temporary-login' ),
		'tone'  => 'scheduled',
		'icon'  => 'calendar-alt',
	),
	array(
		'view'  => 'expiring',
		'count' => $counts['expiring'],
		'label' => __( 'Expiring within 24 hours', 'tempogrant-temporary-login' ),
		'tone'  => 'soon',
		'icon'  => 'clock',
	),
	array(
		'view'  => 'expired',
		'count' => $counts['expired'] + $counts['revoked'],
		'label' => __( 'Expired or revoked', 'tempogrant-temporary-login' ),
		'tone'  => 'ended',
		'icon'  => 'lock',
	),
);
?>
<ul class="tempogrant-summary" aria-label="<?php esc_attr_e( 'Overview', 'tempogrant-temporary-login' ); ?>">
	<?php foreach ( $tempogrant_cards as $tempogrant_card ) : ?>
		<li class="tempogrant-summary__item tempogrant-summary__item--<?php echo esc_attr( $tempogrant_card['tone'] ); ?>">
			<a href="<?php echo esc_url( Admin::page_url( array( 'view' => $tempogrant_card['view'] ) ) ); ?>">
				<span class="dashicons dashicons-<?php echo esc_attr( $tempogrant_card['icon'] ); ?>" aria-hidden="true"></span>
				<span class="tempogrant-summary__count"><?php echo esc_html( number_format_i18n( $tempogrant_card['count'] ) ); ?></span>
				<span class="tempogrant-summary__label"><?php echo esc_html( $tempogrant_card['label'] ); ?></span>
			</a>
		</li>
	<?php endforeach; ?>
</ul>

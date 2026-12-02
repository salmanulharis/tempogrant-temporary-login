<?php
/**
 * Summary cards above the access list.
 *
 * Variables: $counts (array).
 *
 * @package SecureTempLogin
 */

use SecureTempLogin\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$sectl_cards = array(
	array(
		'view'  => 'active',
		'count' => $counts['active'],
		'label' => __( 'Active', 'secure-temporary-login' ),
		'tone'  => 'active',
		'icon'  => 'yes-alt',
	),
	array(
		'view'  => 'scheduled',
		'count' => $counts['scheduled'],
		'label' => __( 'Scheduled', 'secure-temporary-login' ),
		'tone'  => 'scheduled',
		'icon'  => 'calendar-alt',
	),
	array(
		'view'  => 'expiring',
		'count' => $counts['expiring'],
		'label' => __( 'Expiring within 24 hours', 'secure-temporary-login' ),
		'tone'  => 'soon',
		'icon'  => 'clock',
	),
	array(
		'view'  => 'expired',
		'count' => $counts['expired'] + $counts['revoked'],
		'label' => __( 'Expired or revoked', 'secure-temporary-login' ),
		'tone'  => 'ended',
		'icon'  => 'lock',
	),
);
?>
<ul class="sectl-summary" aria-label="<?php esc_attr_e( 'Overview', 'secure-temporary-login' ); ?>">
	<?php foreach ( $sectl_cards as $sectl_card ) : ?>
		<li class="sectl-summary__item sectl-summary__item--<?php echo esc_attr( $sectl_card['tone'] ); ?>">
			<a href="<?php echo esc_url( Admin::page_url( array( 'view' => $sectl_card['view'] ) ) ); ?>">
				<span class="dashicons dashicons-<?php echo esc_attr( $sectl_card['icon'] ); ?>" aria-hidden="true"></span>
				<span class="sectl-summary__count"><?php echo esc_html( number_format_i18n( $sectl_card['count'] ) ); ?></span>
				<span class="sectl-summary__label"><?php echo esc_html( $sectl_card['label'] ); ?></span>
			</a>
		</li>
	<?php endforeach; ?>
</ul>

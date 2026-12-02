<?php
/**
 * Standalone page for temporary login links: confirmation and status messages.
 *
 * Variables: $view (array) prepared by Authenticator::render().
 *
 * @package SecureTempLogin
 */

defined( 'ABSPATH' ) || exit;

$sectl_site = get_bloginfo( 'name' );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="no-referrer">
	<title><?php echo esc_html( $view['title'] . ' ‹ ' . $sectl_site ); ?></title>
	<?php
	wp_site_icon();
	wp_print_styles( array( 'sectl-access' ) );
	?>
</head>
<body class="sectl-access sectl-access--<?php echo esc_attr( $view['state'] ); ?>">
	<main class="sectl-card" aria-labelledby="sectl-title">
		<p class="sectl-site"><?php echo esc_html( $sectl_site ); ?></p>

		<?php if ( 'open' === $view['state'] ) : ?>
			<div class="sectl-icon sectl-icon--key" aria-hidden="true"></div>
			<h1 id="sectl-title" data-error-title="<?php esc_attr_e( 'Link incomplete', 'secure-temporary-login' ); ?>"><?php esc_html_e( 'Opening your sign-in link…', 'secure-temporary-login' ); ?></h1>
			<p class="sectl-lead" id="sectl-open-status" role="status" aria-live="polite"><?php esc_html_e( 'One moment, please.', 'secure-temporary-login' ); ?></p>
			<p class="sectl-error" id="sectl-open-error" role="alert" hidden><?php esc_html_e( 'This sign-in link is incomplete. Open the full link from your message, or ask the site administrator for a new one.', 'secure-temporary-login' ); ?></p>
			<noscript><p class="sectl-error"><?php esc_html_e( 'Please enable JavaScript to use this sign-in link. It keeps the private part of the link out of server logs.', 'secure-temporary-login' ); ?></p></noscript>
			<form method="post" action="<?php echo esc_url( $view['action_url'] ); ?>" id="sectl-open-form">
				<input type="hidden" name="sectl_access" value="">
			</form>
			<?php wp_print_scripts( array( 'sectl-access' ) ); ?>

		<?php elseif ( 'confirm' === $view['state'] ) : ?>
			<div class="sectl-icon sectl-icon--key" aria-hidden="true"></div>
			<h1 id="sectl-title"><?php esc_html_e( 'Sign in with temporary access', 'secure-temporary-login' ); ?></h1>
			<p class="sectl-lead">
				<?php
				printf(
					/* translators: 1: person name, 2: role name. */
					esc_html__( 'You are about to sign in as %1$s with the %2$s role.', 'secure-temporary-login' ),
					'<strong>' . esc_html( $view['name'] ) . '</strong>',
					'<strong>' . esc_html( $view['role'] ) . '</strong>'
				);
				?>
			</p>
			<p class="sectl-meta"><?php echo esc_html( $view['expires'] ); ?></p>

			<?php if ( $view['current'] ) : ?>
				<p class="sectl-notice" role="note">
					<?php
					/* translators: %s: name of the currently signed-in user. */
					printf( esc_html__( 'You are currently signed in as %s. Continuing will sign you out first.', 'secure-temporary-login' ), '<strong>' . esc_html( $view['current'] ) . '</strong>' );
					?>
				</p>
			<?php endif; ?>

			<?php if ( $view['error'] ) : ?>
				<p class="sectl-error" role="alert"><?php echo esc_html( $view['error'] ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $view['action_url'] ); ?>">
				<input type="hidden" name="sectl_access" value="<?php echo esc_attr( $view['token'] ); ?>">
				<input type="hidden" name="_sectl_nonce" value="<?php echo esc_attr( $view['nonce'] ); ?>">
				<button type="submit" class="sectl-button"><?php esc_html_e( 'Continue to sign in', 'secure-temporary-login' ); ?></button>
			</form>
			<p class="sectl-fineprint"><?php esc_html_e( 'This private link signs you in without a password. Do not share it.', 'secure-temporary-login' ); ?></p>

		<?php else : ?>
			<div class="sectl-icon sectl-icon--<?php echo esc_attr( 'ended' === $view['reason'] ? 'done' : 'lock' ); ?>" aria-hidden="true"></div>
			<h1 id="sectl-title"><?php echo esc_html( $view['title'] ); ?></h1>
			<p class="sectl-lead"><?php echo esc_html( $view['message'] ); ?></p>
			<?php if ( $view['detail'] ) : ?>
				<p class="sectl-meta"><?php echo esc_html( $view['detail'] ); ?></p>
			<?php endif; ?>
			<p><a class="sectl-link" href="<?php echo esc_url( home_url( '/' ) ); ?>">
				<?php
				/* translators: %s: site name. */
				printf( esc_html__( 'Go to %s', 'secure-temporary-login' ), esc_html( $sectl_site ) );
				?>
			</a></p>
		<?php endif; ?>
	</main>
</body>
</html>

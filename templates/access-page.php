<?php
/**
 * Standalone page for temporary login links: confirmation and status messages.
 *
 * Variables: $view (array) prepared by Authenticator::render().
 *
 * @package TempoGrant
 */

defined( 'ABSPATH' ) || exit;

$tempogrant_site = get_bloginfo( 'name' );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="no-referrer">
	<title><?php echo esc_html( $view['title'] . ' ‹ ' . $tempogrant_site ); ?></title>
	<?php
	wp_site_icon();
	wp_print_styles( array( 'tempogrant-access' ) );
	?>
</head>
<body class="tempogrant-access tempogrant-access--<?php echo esc_attr( $view['state'] ); ?>">
	<main class="tempogrant-card" aria-labelledby="tempogrant-title">
		<p class="tempogrant-site"><?php echo esc_html( $tempogrant_site ); ?></p>

		<?php if ( 'open' === $view['state'] ) : ?>
			<div class="tempogrant-icon tempogrant-icon--key" aria-hidden="true"></div>
			<h1 id="tempogrant-title" data-error-title="<?php esc_attr_e( 'Link incomplete', 'tempogrant-temporary-login' ); ?>"><?php esc_html_e( 'Opening your sign-in link…', 'tempogrant-temporary-login' ); ?></h1>
			<p class="tempogrant-lead" id="tempogrant-open-status" role="status" aria-live="polite"><?php esc_html_e( 'One moment, please.', 'tempogrant-temporary-login' ); ?></p>
			<p class="tempogrant-error" id="tempogrant-open-error" role="alert" hidden><?php esc_html_e( 'This sign-in link is incomplete. Open the full link from your message, or ask the site administrator for a new one.', 'tempogrant-temporary-login' ); ?></p>
			<noscript><p class="tempogrant-error"><?php esc_html_e( 'Please enable JavaScript to use this sign-in link. It keeps the private part of the link out of server logs.', 'tempogrant-temporary-login' ); ?></p></noscript>
			<form method="post" action="<?php echo esc_url( $view['action_url'] ); ?>" id="tempogrant-open-form">
				<input type="hidden" name="tempogrant_access" value="">
				<input type="hidden" name="_tempogrant_open" value="<?php echo esc_attr( $view['nonce'] ); ?>">
			</form>
			<?php wp_print_scripts( array( 'tempogrant-access' ) ); ?>

		<?php elseif ( 'confirm' === $view['state'] ) : ?>
			<div class="tempogrant-icon tempogrant-icon--key" aria-hidden="true"></div>
			<h1 id="tempogrant-title"><?php esc_html_e( 'Sign in with temporary access', 'tempogrant-temporary-login' ); ?></h1>
			<p class="tempogrant-lead">
				<?php
				printf(
					/* translators: 1: person name, 2: role name. */
					esc_html__( 'You are about to sign in as %1$s with the %2$s role.', 'tempogrant-temporary-login' ),
					'<strong>' . esc_html( $view['name'] ) . '</strong>',
					'<strong>' . esc_html( $view['role'] ) . '</strong>'
				);
				?>
			</p>
			<p class="tempogrant-meta"><?php echo esc_html( $view['expires'] ); ?></p>

			<?php if ( $view['current'] ) : ?>
				<p class="tempogrant-notice" role="note">
					<?php
					/* translators: %s: name of the currently signed-in user. */
					printf( esc_html__( 'You are currently signed in as %s. Continuing will sign you out first.', 'tempogrant-temporary-login' ), '<strong>' . esc_html( $view['current'] ) . '</strong>' );
					?>
				</p>
			<?php endif; ?>

			<?php if ( $view['error'] ) : ?>
				<p class="tempogrant-error" role="alert"><?php echo esc_html( $view['error'] ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $view['action_url'] ); ?>">
				<input type="hidden" name="tempogrant_access" value="<?php echo esc_attr( $view['token'] ); ?>">
				<input type="hidden" name="_tempogrant_nonce" value="<?php echo esc_attr( $view['nonce'] ); ?>">
				<button type="submit" class="tempogrant-button"><?php esc_html_e( 'Continue to sign in', 'tempogrant-temporary-login' ); ?></button>
			</form>
			<p class="tempogrant-fineprint"><?php esc_html_e( 'This private link signs you in without a password. Do not share it.', 'tempogrant-temporary-login' ); ?></p>

		<?php else : ?>
			<div class="tempogrant-icon tempogrant-icon--<?php echo esc_attr( 'ended' === $view['reason'] ? 'done' : 'lock' ); ?>" aria-hidden="true"></div>
			<h1 id="tempogrant-title"><?php echo esc_html( $view['title'] ); ?></h1>
			<p class="tempogrant-lead"><?php echo esc_html( $view['message'] ); ?></p>
			<?php if ( $view['detail'] ) : ?>
				<p class="tempogrant-meta"><?php echo esc_html( $view['detail'] ); ?></p>
			<?php endif; ?>
			<p><a class="tempogrant-link" href="<?php echo esc_url( home_url( '/' ) ); ?>">
				<?php
				/* translators: %s: site name. */
				printf( esc_html__( 'Go to %s', 'tempogrant-temporary-login' ), esc_html( $tempogrant_site ) );
				?>
			</a></p>
		<?php endif; ?>
	</main>
</body>
</html>

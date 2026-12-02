<?php
/**
 * Plugin Name:       Secure Temporary Login
 * Description:       Create secure, self-expiring login links for temporary users. Restricted access by default, instant revocation, usage limits, IP allowlists and a complete activity log.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Secure Temporary Login Contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       secure-temporary-login
 * Domain Path:       /languages
 *
 * WC requires at least: 7.0
 * WC tested up to:      11.3
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin;

defined( 'ABSPATH' ) || exit;

define( 'SECTL_VERSION', '1.0.1' );
define( 'SECTL_DB_VERSION', 1 );
define( 'SECTL_FILE', __FILE__ );
define( 'SECTL_DIR', plugin_dir_path( __FILE__ ) );
define( 'SECTL_URL', plugin_dir_url( __FILE__ ) );
define( 'SECTL_BASENAME', plugin_basename( __FILE__ ) );

require_once SECTL_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Installer::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'instance' ), 5 );

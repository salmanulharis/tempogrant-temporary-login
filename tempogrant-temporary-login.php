<?php
/**
 * Plugin Name:       TempoGrant – Temporary Login
 * Description:       Share access, not passwords. Create secure, self-expiring login links for temporary users, with restricted access by default, instant revocation, usage limits, IP allowlists and a complete activity log.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            techbysh
 * Author URI:        https://profiles.wordpress.org/techbysh/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tempogrant-temporary-login
 * Domain Path:       /languages
 *
 * WC requires at least: 7.0
 * WC tested up to:      11.3
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

define( 'TEMPOGRANT_VERSION', '1.1.0' );
define( 'TEMPOGRANT_DB_VERSION', 1 );
define( 'TEMPOGRANT_FILE', __FILE__ );
define( 'TEMPOGRANT_DIR', plugin_dir_path( __FILE__ ) );
define( 'TEMPOGRANT_URL', plugin_dir_url( __FILE__ ) );
define( 'TEMPOGRANT_BASENAME', plugin_basename( __FILE__ ) );

require_once TEMPOGRANT_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Installer::class, 'deactivate' ) );

// Priority 1: an upgrade from Secure Temporary Login is completed before either plugin boots (both boot at 5).
add_action( 'plugins_loaded', array( Plugin::class, 'load' ), 1 );

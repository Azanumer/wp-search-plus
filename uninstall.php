<?php
/**
 * Uninstall WP Search Plus — remove the settings option.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'wsp_settings' );

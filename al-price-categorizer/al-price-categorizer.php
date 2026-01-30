<?php
/**
 * Plugin Name: AL Price Categorizer
 * Description: Categorizes WooCommerce products by price. Includes WP-CLI command + Admin UI with progress bar, logging, and email report.
 * Version: 0.0.0
 * Author: Ageless Literature LLC
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// Plugin file reference constant for hooks (used by other classes)
define( 'AL_PRICE_CATEGORIZER_FILE', __FILE__ );

// Core engine
require_once __DIR__ . '/includes/class-al-price-engine.php';

// Admin UI
if ( is_admin() ) {
    require_once __DIR__ . '/includes/class-al-price-admin.php';
    new AL_Price_Admin_Page();
}

// WP-CLI
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once __DIR__ . '/includes/class-al-price-cli.php';
    WP_CLI::add_command( 'al', 'AL_Price_CLI' );
}

// Cron handler
require_once __DIR__ . '/includes/class-al-price-cron.php';
new AL_Price_Cron();

<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class AL_Price_Cron {

    const RUNNING_FLAG = 'al_price_categorizer_running';

    public function __construct() {
        add_action( 'al_price_categorizer_cron', [ $this, 'run_incremental' ] );

        // Attach activation/deactivation hooks using the main plugin file
        register_activation_hook( AL_PRICE_CATEGORIZER_FILE, [ $this, 'schedule_cron' ] );
        register_deactivation_hook( AL_PRICE_CATEGORIZER_FILE, [ $this, 'unschedule_cron' ] );
    }

    /**
     * Schedule daily run at 2 AM.
     */
    public function schedule_cron() {
        if ( ! wp_next_scheduled( 'al_price_categorizer_cron' ) ) {
            wp_schedule_event( strtotime( '02:00:00' ), 'daily', 'al_price_categorizer_cron' );
        }
    }

    /**
     * Clear scheduled cron.
     */
    public function unschedule_cron() {
        wp_clear_scheduled_hook( 'al_price_categorizer_cron' );
    }

    /**
     * Cron job: incremental categorization.
     */
    public function run_incremental() {

        // Prevent overlapping runs
        if ( get_transient( self::RUNNING_FLAG ) ) {
            AL_Price_Engine::log( "Cron: skipped (already running)" );
            return;
        }

        set_transient( self::RUNNING_FLAG, 1, HOUR_IN_SECONDS );
        AL_Price_Engine::log( "Cron: incremental run started" );

        AL_Price_Engine::run_incremental();

        AL_Price_Engine::log( "Cron: incremental run finished" );
        delete_transient( self::RUNNING_FLAG );
    }
}

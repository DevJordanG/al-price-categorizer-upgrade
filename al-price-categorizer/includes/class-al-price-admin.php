<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin UI + AJAX controller for AL Price Categorizer.
 *
 * - Tools page under WP Admin
 * - JS-powered tab UI (Run / Preview / Analytics)
 * - Full categorization runs (batch AJAX)
 * - Preview mode (summary + diff)
 * - Analytics dashboard
 * - Snapshot + rollback controls (Run tab)
 */
class AL_Price_Admin_Page {

    const PROGRESS_TRANSIENT = 'al_price_categorizer_progress';

    public function __construct() {

        // Register admin page under Tools → Price Categorization
        add_action( 'admin_menu', [ $this, 'add_page' ] );

        // Only load the JS + Chart.js when needed
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );

        /* ---------------------------
           AJAX ACTIONS
           --------------------------- */

        // Full run
        add_action( 'wp_ajax_al_price_start',  [ $this, 'ajax_start' ] );
        add_action( 'wp_ajax_al_price_batch',  [ $this, 'ajax_batch' ] );

        // Preview mode
        add_action( 'wp_ajax_al_price_preview_summary', [ $this, 'ajax_preview_summary' ] );
        add_action( 'wp_ajax_al_price_preview_details', [ $this, 'ajax_preview_details' ] );

        // Analytics dashboard
        add_action( 'wp_ajax_al_price_analytics', [ $this, 'ajax_analytics' ] );

        // Snapshot + rollback
        add_action( 'wp_ajax_al_snapshot_create',   [ $this, 'ajax_snapshot_create' ] );
        add_action( 'wp_ajax_al_snapshot_rollback', [ $this, 'ajax_snapshot_rollback' ] );

        // System state check (for hung runs)
        add_action('wp_ajax_al_price_state', [ $this, 'ajax_state' ]);
        add_action('wp_ajax_al_price_rollback', [ $this, 'ajax_rollback' ]);

    }

    /**
     * Add admin tools page.
     */
    public function add_page() {
        add_management_page(
            'Price Categorization',
            'Price Categorization',
            'manage_woocommerce',
            'al-price-categorizer',
            [ $this, 'render' ]
        );
    }

    /**
     * Load JS + Chart.js only on our admin page.
     */
    public function enqueue_scripts( $hook ) {

        if ( $hook !== 'tools_page_al-price-categorizer' ) {
            return;
        }

        // Chart.js for analytics dashboard.
        wp_enqueue_script(
            'al-price-chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js',
            [],
            '4.4.0',
            true
        );

        // Our admin controller JS.
        wp_enqueue_script(
            'al-price-admin',
            plugin_dir_url( __DIR__ ) . 'assets/js/al-price-admin.js',
            [ 'jquery', 'al-price-chartjs' ],
            '1.4.0',
            true
        );

        wp_localize_script(
            'al-price-admin',
            'ALPriceCategorizer',
            [
                'ajax_url'   => admin_url( 'admin-ajax.php' ),
                'nonce'      => wp_create_nonce( 'al_price_nonce' ),
                'batch_size' => 50,
            ]
        );
    }

    /**
     * Render the admin UI with tabs:
     * - Run
     * - Preview
     * - Analytics
     */
    public function render() {
        ?>
        <div class="wrap">
            <h1>AL Price Categorization Tool</h1>

            <!-- TAB NAVIGATION -->
            <h2 class="nav-tab-wrapper al-nav-tabs" style="margin-top:20px;">
                <a href="#" class="nav-tab nav-tab-active" data-tab="run">Run</a>
                <a href="#" class="nav-tab" data-tab="preview">Preview</a>
                <a href="#" class="nav-tab" data-tab="analytics">Analytics</a>
            </h2>

            <!-- =====================================================
                 RUN TAB (FULL CATEGORIZATION + SNAPSHOT)
                 ===================================================== -->
            <?php $snapshot = AL_Price_Engine::get_snapshot_info(); ?>
            <div id="al-tab-run" class="al-tab-panel">
                <p>This runs a full categorization on all products. Safe to run anytime.</p>

                <h3 style="margin-top:25px;">Snapshot &amp; Rollback</h3>
                <p>Before running categorization, you can save a snapshot of all price-category assignments so you can roll back if needed.</p>

                <table class="widefat striped" style="max-width:600px; margin-bottom:15px;">
                    <tbody>
                        <tr>
                            <td><strong>Last Snapshot</strong></td>
                            <td>
                                <?php if ( $snapshot ) : ?>
                                    <?php echo date( 'Y-m-d H:i:s', $snapshot['created_at'] ); ?>
                                <?php else : ?>
                                    <em>No snapshots found.</em>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td><strong>Products Saved</strong></td>
                            <td><?php echo $snapshot ? intval( $snapshot['saved'] ) : '-'; ?></td>
                        </tr>
                    </tbody>
                </table>

                <button id="al-snapshot-create" class="button">
                    Create Snapshot
                </button>

                <button id="al-snapshot-rollback"
                        class="button button-secondary"
                        style="margin-left:10px;"
                    <?php echo $snapshot ? '' : 'disabled'; ?>>
                    Rollback Snapshot
                </button>

                <div id="al-snapshot-warning" style="display:none; margin-top:20px; padding:15px; border:1px solid #cc0000; background:#fff5f5;">
                    <strong>⚠ A previous run did not finish correctly.</strong><br>
                    Your catalog may be partially updated.<br><br>

                    <button id="al-rollback-btn" class="button button-secondary">
                        Roll Back to Last Snapshot
                    </button>

                    <div id="al-rollback-result" style="margin-top:10px;"></div>
                </div>

                <div id="al-snapshot-message" style="margin-top:10px;"></div>

                <hr style="margin:25px 0;">

                <h3>Full Categorization</h3>

                <button id="al-price-start" class="button button-primary">
                    Run Full Categorization
                </button>

                <div id="al-price-progress-container" style="margin-top:15px; max-width:400px; display:none;">
                    <div style="background:#f1f1f1; border:1px solid #ccc; height:24px; width:100%; border-radius:4px; overflow:hidden;">
                        <div id="al-price-progress-bar" style="height:100%; width:0%; background:#2271b1;"></div>
                    </div>
                    <p id="al-price-progress-text" style="margin-top:5px;">0%</p>
                </div>

                <div id="al-price-result-message" style="margin-top:15px;"></div>
            </div>

            <!-- =====================================================
                 PREVIEW TAB (SUMMARY + DIFF)
                 ===================================================== -->
            <div id="al-tab-preview" class="al-tab-panel" style="display:none;">
                <p>Preview mode shows what <strong>would</strong> change without modifying data.</p>

                <button id="al-preview-btn" class="button">Preview Changes</button>

                <!-- Summary -->
                <div id="al-preview-summary" style="display:none; margin-top:20px;">
                    <h3>Summary</h3>
                    <table class="widefat striped" style="max-width:600px;">
                        <tbody>
                            <tr><td>Total Products</td><td><strong id="al-prev-total"></strong></td></tr>
                            <tr><td>New Products</td><td><strong id="al-prev-new"></strong></td></tr>
                            <tr><td>Price Changed</td><td><strong id="al-prev-changed"></strong></td></tr>
                            <tr><td>Invalid Prices</td><td><strong id="al-prev-invalid"></strong></td></tr>
                            <tr><td>Total Updates Needed</td><td><strong id="al-prev-updates"></strong></td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Expand / Collapse -->
                <div id="al-preview-details-toggle" style="display:none; margin-top:15px;">
                    <button id="al-preview-details-btn" class="button">Show Detailed Changes</button>
                </div>

                <!-- Detailed diff -->
                <div id="al-preview-details" style="display:none; margin-top:20px;">
                    <h3>Products That Would Be Updated</h3>

                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Title</th>
                                <th>Old Price</th>
                                <th>New Price</th>
                                <th>Old Bucket</th>
                                <th>New Bucket</th>
                            </tr>
                        </thead>
                        <tbody id="al-preview-details-body"></tbody>
                    </table>

                    <div id="al-preview-pagination" style="margin-top:15px;"></div>
                </div>
            </div>

            <!-- =====================================================
                 ANALYTICS TAB
                 ===================================================== -->
            <div id="al-tab-analytics" class="al-tab-panel" style="display:none; margin-top:20px;">
                <h2>Catalog Analytics</h2>
                <p>A quick snapshot of how products are distributed across buckets.</p>

                <div id="al-analytics-loading">Loading analytics…</div>

                <div id="al-analytics-content" style="display:none;">

                    <!-- Quick metrics -->
                    <div style="display:flex; gap:20px; flex-wrap:wrap; margin-bottom:20px;">
                        <div class="al-analytics-card">
                            <strong>Total Products</strong><br>
                            <span id="al-analytics-total">-</span>
                        </div>

                        <div class="al-analytics-card">
                            <strong>Invalid / Zero Price</strong><br>
                            <span id="al-analytics-invalid">-</span>
                        </div>
                    </div>

                    <!-- Chart -->
                    <canvas id="al-analytics-chart" height="160"></canvas>

                    <h3 style="margin-top:30px;">Price Bucket Breakdown</h3>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th>Bucket</th>
                                <th>Products</th>
                                <th>Avg Price</th>
                                <th>Min Price</th>
                                <th>Max Price</th>
                            </tr>
                        </thead>
                        <tbody id="al-analytics-buckets-body"></tbody>
                    </table>

                </div>
            </div>
        </div>
        <?php
    }

    /* ===============================================================
       PREVIEW MODE AJAX
       =============================================================== */

    public function ajax_preview_summary() {

        check_ajax_referer( 'al_price_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }

        $preview = AL_Price_Engine::preview_changes();
        wp_send_json_success( $preview['summary'] );
    }

    public function ajax_preview_details() {

        check_ajax_referer( 'al_price_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }

        $page     = isset( $_GET['page'] ) ? max( 1, intval( $_GET['page'] ) ) : 1;
        $per_page = 50;
        $offset   = ( $page - 1 ) * $per_page;

        $preview = AL_Price_Engine::preview_changes();
        $details = $preview['details'];

        $total     = count( $details );
        $max_pages = max( 1, ceil( $total / $per_page ) );

        $rows = array_slice( $details, $offset, $per_page );

        wp_send_json_success( [
            'page'      => $page,
            'max_pages' => $max_pages,
            'rows'      => $rows,
            'total'     => $total,
        ] );
    }

    /* ===============================================================
       ANALYTICS DASHBOARD AJAX
       =============================================================== */

    public function ajax_analytics() {

        check_ajax_referer( 'al_price_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }

        $data = AL_Price_Engine::get_analytics();

        wp_send_json_success( $data );
    }

    /* ===============================================================
       FULL RUN (START + BATCH)
   =============================================================== */

    /**
     * Initialize full categorization run.
     */
    public function ajax_start() {

        check_ajax_referer('al_price_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        // Create safety snapshot before modifying categories
        $snapshot = AL_Price_Engine::create_snapshot();

        // Mark system state so we can detect if a run hangs or fails
        AL_Price_Engine::mark_state('RUNNING', [
            'snapshot_created' => $snapshot['created_at'],
        ]);

        $total = AL_Price_Engine::get_total_products();

        if ($total <= 0) {
            AL_Price_Engine::mark_state('SUCCESS');
            wp_send_json_success([
                'total'     => 0,
                'processed' => 0,
                'done'      => true,
                'message'   => 'No products found.',
            ]);
        }

        $state = [
            'total'      => $total,
            'processed'  => 0,
            'started_at' => time(),
        ];

        // Store progress data for subsequent ajax_batch calls
        set_transient(self::PROGRESS_TRANSIENT, $state, HOUR_IN_SECONDS);

        AL_Price_Engine::log("Admin full run started. Total: {$total}.");

        wp_send_json_success([
            'total'     => $total,
            'processed' => 0,
            'done'      => false,
        ]);
    }

    /**
     * Process one batch during full run.
     */
    public function ajax_batch() {

        check_ajax_referer('al_price_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            AL_Price_Engine::mark_state('FAILED');
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $state = get_transient(self::PROGRESS_TRANSIENT);

        // Ping the heartbeat so fail-safe knows this run is still alive
        AL_Price_Engine::update_heartbeat();

        if (empty($state)) {
            AL_Price_Engine::mark_state('FAILED');
            wp_send_json_error(['message' => 'No active run. Start again.'], 400);
        }

        $total      = (int) $state['total'];
        $processed  = (int) $state['processed'];
        $started_at = (int) $state['started_at'];

        $batch_size = isset($_POST['batch_size'])
            ? max(1, intval($_POST['batch_size']))
            : 50;

        // Run the full categorization batch
        $stats = AL_Price_Engine::process_batch_full($processed, $batch_size, true);

        $processed += $stats['scanned'];
        $done = false;

        if ($processed >= $total || $stats['scanned'] <= 0) {

            // Finished successfully
            delete_transient(self::PROGRESS_TRANSIENT);

            AL_Price_Engine::mark_state('SUCCESS');
            AL_Price_Engine::log("Admin full run finished. Processed {$processed}.");

            AL_Price_Engine::send_report(
                'admin-full',
                $total,
                $processed,
                $stats['updated'] ?? 0,
                $started_at,
                time()
            );

            $done = true;

        } else {

            // Save progress for next batch
            $state['processed'] = $processed;
            set_transient(self::PROGRESS_TRANSIENT, $state, HOUR_IN_SECONDS);
        }

        wp_send_json_success([
            'total'     => $total,
            'processed' => $processed,
            'done'      => $done,
        ]);
    }


/* ===============================================================
       SNAPSHOT + ROLLBACK AJAX
   =============================================================== */

    /**
     * Manual snapshot creation (optional UI button).
     */
    public function ajax_snapshot_create() {

        check_ajax_referer('al_price_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $result = AL_Price_Engine::create_snapshot();

        wp_send_json_success([
            'message'  => "Snapshot created ({$result['saved']} products stored).",
            'snapshot' => $result,
        ]);
    }

    /**
     * Roll back to the last snapshot.
     */
    public function ajax_snapshot_rollback() {

        check_ajax_referer('al_price_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $result = AL_Price_Engine::rollback_snapshot();

        if (!$result['success']) {
            AL_Price_Engine::mark_state('FAILED');
            wp_send_json_error([
                'message' => 'No snapshot available to restore.'
            ]);
        }

        // Success - clear state
        AL_Price_Engine::clear_state();

        wp_send_json_success([
            'message'  => "Rollback successful ({$result['restored']} products restored).",
            'snapshot' => $result,
        ]);
    }

    /* ===============================================================
       FAIL-SAFE STATE + ROLLBACK AJAX (used by JS warning banner)
       =============================================================== */

    /**
     * Return current engine state so JS can detect hung runs.
     */
    public function ajax_state() {

        check_ajax_referer( 'al_price_nonce', 'nonce' );

        // No capability needed just to read state, but you could add it if you want:
        // if ( ! current_user_can( 'manage_woocommerce' ) ) { ... }

        $state = AL_Price_Engine::get_state();
        wp_send_json_success( $state );
    }

    /**
     * Roll back via fail-safe warning banner.
     */
    public function ajax_rollback() {

        check_ajax_referer( 'al_price_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }

        $result = AL_Price_Engine::rollback_snapshot();

        if ( ! $result['success'] ) {
            AL_Price_Engine::mark_state( 'FAILED' );
            wp_send_json_error( [
                'message' => 'Rollback failed: ' . ( $result['reason'] ?? 'unknown' ),
            ] );
        }

        // On success, clear the state so the warning goes away
        AL_Price_Engine::clear_state();

        wp_send_json_success( [
            'message'  => 'Snapshot rollback completed.',
            'restored' => $result['restored'],
            'touched'  => $result['touched'],
            'created'  => $result['created_at'],
        ] );
    }
}

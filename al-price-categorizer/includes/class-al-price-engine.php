<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class AL_Price_Engine {

    const META_LAST_PRICE   = '_al_price_categorizer_last_price';
    const SNAPSHOT_OPTION   = 'al_price_categorizer_snapshot_v1';
    const STATE_OPTION = 'al_price_categorizer_state';


    /**
     * Price ranges definition.
     */
    public static function get_price_groups() {
        return [
            'Less than $10,000'      => [0, 10000],
            '$10,000 - $50,000'      => [10000, 50000],
            '$50,000 - $100,000'     => [50000, 100000],
            'More than $100,000'     => [100000, 999999999],
        ];
    }

    /**
     * Ensure price categories exist and return [label => term_id].
     */
    public static function ensure_categories() {
        $price_groups      = self::get_price_groups();
        $category_term_ids = [];

        foreach ( $price_groups as $label => $range ) {
            $slug     = sanitize_title( $label );
            $existing = get_term_by( 'slug', $slug, 'product_cat' );

            if ( $existing ) {
                $category_term_ids[ $label ] = $existing->term_id;
            } else {
                $created = wp_insert_term( $label, 'product_cat', [ 'slug' => $slug ] );
                if ( ! is_wp_error( $created ) ) {
                    $category_term_ids[ $label ] = $created['term_id'];
                }
            }
        }

        return $category_term_ids;
    }

    /**
     * Get total number of products we care about (simple + variable).
     */
    public static function get_total_products() {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return 0;
        }

        $result = wc_get_products( [
            'status'   => 'publish',
            'limit'    => 1,
            'type'     => [ 'simple', 'variable' ],
            'paginate' => true,
        ] );

        return isset( $result->total ) ? intval( $result->total ) : 0;
    }

    /**
     * Helper: get the numeric price for a product.
     */
    protected static function get_product_price( $product ) {
        if ( ! $product ) {
            return 0.0;
        }

        $price = $product->get_price();

        return floatval( $price );
    }

    /**
     * Helper: get last known price from meta.
     */
    protected static function get_last_price( $product_id ) {
        $stored = get_post_meta( $product_id, self::META_LAST_PRICE, true );
        if ( $stored === '' || $stored === null ) {
            return null;
        }

        return floatval( $stored );
    }

    /**
     * Helper: update last known price meta.
     */
    protected static function set_last_price( $product_id, $price ) {
        update_post_meta( $product_id, self::META_LAST_PRICE, $price );
    }

    /**
     * Detect which bucket a price belongs to.
     */
    public static function detect_bucket( $price, $price_groups ) {
        foreach ( $price_groups as $label => $range ) {
            list( $min, $max ) = $range;
            if ( $price >= $min && $price < $max ) {
                return $label;
            }
        }
        return null;
    }

    /**
     * Decide if a product needs re-categorization in incremental mode.
     *
     * - If no last price stored → new product → process.
     * - If last price != current price → changed → process.
     * - Otherwise, skip.
     */
    protected static function needs_update( $product_id, $current_price ) {
        $last_price = self::get_last_price( $product_id );

        if ( $last_price === null ) {
            // Never seen before → treat as new.
            return true;
        }

        if ( floatval( $last_price ) !== floatval( $current_price ) ) {
            return true;
        }

        return false;
    }

    /**
     * Process a batch in FULL mode.
     *
     * This recategorizes every product in the batch, regardless of whether
     * the price changed, and updates last-known price meta.
     *
     * @param int  $offset
     * @param int  $limit
     * @param bool $do_log
     * @return array ['scanned' => int, 'updated' => int]
     */
    public static function process_batch_full( $offset, $limit, $do_log = true ) {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return [ 'scanned' => 0, 'updated' => 0 ];
        }

        $price_groups      = self::get_price_groups();
        $category_term_ids = self::ensure_categories();

        $products = wc_get_products( [
            'status' => 'publish',
            'limit'  => $limit,
            'offset' => $offset,
            'type'   => [ 'simple', 'variable' ],
            'return' => 'ids',
        ] );

        if ( empty( $products ) ) {
            return [ 'scanned' => 0, 'updated' => 0 ];
        }

        $scanned = 0;
        $updated = 0;

        foreach ( $products as $product_id ) {
            $scanned++;

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $price = self::get_product_price( $product );

            // Skip products with no usable price.
            if ( $price <= 0 ) {
                if ( $do_log ) {
                    self::log( "FULL: Skipped product ID {$product_id} — no valid price." );
                }
                self::set_last_price( $product_id, $price );
                continue;
            }

            $matched = false;

            foreach ( $price_groups as $label => $range ) {
                list( $min, $max ) = $range;

                if ( $price >= $min && $price < $max ) {

                    $target_term_id = $category_term_ids[ $label ];

                    // Remove existing price categories from this product
                    wp_remove_object_terms(
                        $product_id,
                        array_values( $category_term_ids ),
                        'product_cat'
                    );

                    // Assign correct category
                    wp_set_object_terms(
                        $product_id,
                        $target_term_id,
                        'product_cat',
                        true
                    );

                    self::set_last_price( $product_id, $price );

                    if ( $do_log ) {
                        self::log( "FULL: Product ID {$product_id} categorized as '{$label}' (price: {$price})." );
                    }

                    $updated++;
                    $matched = true;
                    break;
                }
            }

            if ( ! $matched ) {
                if ( $do_log ) {
                    self::log( "FULL: Product ID {$product_id} had price {$price} but did not match any range." );
                }
                self::set_last_price( $product_id, $price );
            }
        }

        return [
            'scanned' => $scanned,
            'updated' => $updated,
        ];
    }

    /**
     * Process a batch in INCREMENTAL mode.
     *
     * Only products whose price changed (or are new) get recategorized.
     *
     * @param int  $offset
     * @param int  $limit
     * @param bool $do_log
     * @return array ['scanned' => int, 'updated' => int]
     */
    public static function process_batch_incremental( $offset, $limit, $do_log = true ) {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return [ 'scanned' => 0, 'updated' => 0 ];
        }

        $price_groups      = self::get_price_groups();
        $category_term_ids = self::ensure_categories();

        $products = wc_get_products( [
            'status' => 'publish',
            'limit'  => $limit,
            'offset' => $offset,
            'type'   => [ 'simple', 'variable' ],
            'return' => 'ids',
        ] );

        if ( empty( $products ) ) {
            return [ 'scanned' => 0, 'updated' => 0 ];
        }

        $scanned = 0;
        $updated = 0;

        foreach ( $products as $product_id ) {
            $scanned++;

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $price = self::get_product_price( $product );

            // Store last price even if 0, but skip processing.
            if ( $price <= 0 ) {
                if ( $do_log ) {
                    self::log( "INCREMENTAL: Skipped product ID {$product_id} — no valid price." );
                }
                self::set_last_price( $product_id, $price );
                continue;
            }

            // Check if price changed or is new.
            if ( ! self::needs_update( $product_id, $price ) ) {
                // No change: nothing to do.
                continue;
            }

            $matched = false;

            foreach ( $price_groups as $label => $range ) {
                list( $min, $max ) = $range;

                if ( $price >= $min && $price < $max ) {

                    $target_term_id = $category_term_ids[ $label ];

                    // Remove existing price categories from this product
                    wp_remove_object_terms(
                        $product_id,
                        array_values( $category_term_ids ),
                        'product_cat'
                    );

                    // Assign correct category
                    wp_set_object_terms(
                        $product_id,
                        $target_term_id,
                        'product_cat',
                        true
                    );

                    self::set_last_price( $product_id, $price );

                    if ( $do_log ) {
                        self::log( "INCREMENTAL: Product ID {$product_id} recategorized as '{$label}' (price: {$price})." );
                    }

                    $updated++;
                    $matched = true;
                    break;
                }
            }

            if ( ! $matched ) {
                if ( $do_log ) {
                    self::log( "INCREMENTAL: Product ID {$product_id} had price {$price} but did not match any range." );
                }
                self::set_last_price( $product_id, $price );
            }
        }

        return [
            'scanned' => $scanned,
            'updated' => $updated,
        ];
    }

    /**
     * Convenience: run full categorization over the whole catalog.
     */
    public static function run_full() {
        $total      = self::get_total_products();
        $batch_size = 50;
        $offset     = 0;

        $total_scanned = 0;
        $total_updated = 0;

        $started_at = time();
        self::log( "Full run started. Total products: {$total}." );

        while ( $offset < $total ) {
            $stats = self::process_batch_full( $offset, $batch_size, true );
            if ( $stats['scanned'] <= 0 ) {
                break;
            }

            $total_scanned += $stats['scanned'];
            $total_updated += $stats['updated'];
            $offset        += $batch_size;
        }

        $ended_at = time();
        self::log( "Full run finished. Scanned {$total_scanned} products, updated {$total_updated}." );

        self::send_report( 'full', $total, $total_scanned, $total_updated, $started_at, $ended_at );

        return [
            'total'   => $total,
            'scanned' => $total_scanned,
            'updated' => $total_updated,
        ];
    }

        /**
     * Optimized full run for CLI.
     *
     * - Uses wc_product_meta_lookup for fast price reads.
     * - Avoids wc_get_product() entirely.
     * - Defers term counting for better performance.
     *
     * @param int $batch_size  Number of products per batch (recommended 300–1000).
     * @return array ['total' => int, 'scanned' => int, 'updated' => int]
     */
    public static function run_full_cli_optimized( $batch_size = 500 ) {
        global $wpdb;

        // WooCommerce must exist
        if ( ! function_exists( 'wc_get_products' ) ) {
            return [
                'total'   => 0,
                'scanned' => 0,
                'updated' => 0,
            ];
        }

        // Same product universe as get_total_products() (simple + variable)
        $total = self::get_total_products();
        if ( $total <= 0 ) {
            return [
                'total'   => 0,
                'scanned' => 0,
                'updated' => 0,
            ];
        }

        $price_groups      = self::get_price_groups();
        $category_term_ids = self::ensure_categories();

        $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';

        // Check once if lookup table exists
        static $lookup_exists = null;
        if ( $lookup_exists === null ) {
            $lookup_exists = (bool) $wpdb->get_var(
                $wpdb->prepare(
                    "SHOW TABLES LIKE %s",
                    $lookup_table
                )
            );
        }

        $offset         = 0;
        $total_scanned  = 0;
        $total_updated  = 0;
        $started_at     = time();

        self::log( "CLI optimized full run started. Total products: {$total}. Batch size: {$batch_size}." );

        // Defer term/comment counting to speed up bulk term ops
        if ( function_exists( 'wp_defer_term_counting' ) ) {
            wp_defer_term_counting( true );
        }
        if ( function_exists( 'wp_defer_comment_counting' ) ) {
            wp_defer_comment_counting( true );
        }

        while ( $offset < $total ) {

            // Prefer Woo's lookup table for speed and correctness.
            if ( $lookup_exists ) {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "
                        SELECT l.product_id AS product_id, l.min_price AS price
                        FROM {$lookup_table} l
                        INNER JOIN {$wpdb->posts} p
                            ON p.ID = l.product_id
                        WHERE p.post_status = 'publish'
                          AND p.post_type = 'product'
                          AND l.product_type IN ('simple','variable')
                        ORDER BY l.product_id ASC
                        LIMIT %d OFFSET %d
                        ",
                        $batch_size,
                        $offset
                    ),
                    ARRAY_A
                );
            } else {
                // Fallback: use wc_get_products + _price meta if lookup table missing.
                $ids = wc_get_products( [
                    'status' => 'publish',
                    'type'   => [ 'simple', 'variable' ],
                    'limit'  => $batch_size,
                    'offset' => $offset,
                    'return' => 'ids',
                ] );

                if ( empty( $ids ) ) {
                    break;
                }

                $rows = [];
                foreach ( $ids as $pid ) {
                    $rows[] = [
                        'product_id' => $pid,
                        'price'      => (float) get_post_meta( $pid, '_price', true ),
                    ];
                }
            }

            if ( empty( $rows ) ) {
                break;
            }

            foreach ( $rows as $row ) {
                $product_id = (int) ( $row['product_id'] ?? 0 );
                $price      = isset( $row['price'] ) ? (float) $row['price'] : 0.0;

                if ( $product_id <= 0 ) {
                    continue;
                }

                $total_scanned++;

                // No usable price → just update last price and skip.
                if ( $price <= 0 ) {
                    self::set_last_price( $product_id, $price );
                    continue;
                }

                $matched = false;

                foreach ( $price_groups as $label => $range ) {
                    list( $min, $max ) = $range;

                    if ( $price >= $min && $price < $max ) {

                        $target_term_id = $category_term_ids[ $label ];

                        // Remove existing price categories from this product
                        wp_remove_object_terms(
                            $product_id,
                            array_values( $category_term_ids ),
                            'product_cat'
                        );

                        // Assign correct category
                        wp_set_object_terms(
                            $product_id,
                            $target_term_id,
                            'product_cat',
                            true
                        );

                        self::set_last_price( $product_id, $price );

                        $total_updated++;
                        $matched = true;
                        break;
                    }
                }

                if ( ! $matched ) {
                    // Price didn't fit any bucket, but still update "last price"
                    self::set_last_price( $product_id, $price );
                }
            }

            // Move by the actual number of rows processed
            $offset += count( $rows );
        }

        if ( function_exists( 'wp_defer_term_counting' ) ) {
            wp_defer_term_counting( false );
        }
        if ( function_exists( 'wp_defer_comment_counting' ) ) {
            wp_defer_comment_counting( false );
        }

        $ended_at = time();

        self::log( "CLI optimized full run finished. Scanned {$total_scanned} products, updated {$total_updated}." );

        self::send_report(
            'cli-optimized',
            $total,
            $total_scanned,
            $total_updated,
            $started_at,
            $ended_at
        );

        return [
            'total'   => $total,
            'scanned' => $total_scanned,
            'updated' => $total_updated,
        ];
    }


    /**
     * Convenience: run incremental categorization over the whole catalog.
     *
     * Scans all products but only recategorizes products whose price is new/changed.
     */
    public static function run_incremental() {
        $total      = self::get_total_products();
        $batch_size = 50;
        $offset     = 0;

        $total_scanned = 0;
        $total_updated = 0;

        $started_at = time();
        self::log( "Incremental run started. Total products: {$total}." );

        while ( $offset < $total ) {
            $stats = self::process_batch_incremental( $offset, $batch_size, true );
            if ( $stats['scanned'] <= 0 ) {
                break;
            }

            $total_scanned += $stats['scanned'];
            $total_updated += $stats['updated'];
            $offset        += $batch_size;
        }

        $ended_at = time();
        self::log( "Incremental run finished. Scanned {$total_scanned} products, updated {$total_updated}." );

        self::send_report( 'incremental', $total, $total_scanned, $total_updated, $started_at, $ended_at );

        return [
            'total'   => $total,
            'scanned' => $total_scanned,
            'updated' => $total_updated,
        ];
    }

    /**
     * Append a line to the log file in uploads dir.
     */
    public static function log( $message ) {
        $upload_dir = wp_upload_dir();
        if ( empty( $upload_dir['basedir'] ) ) {
            return;
        }

        $file = trailingslashit( $upload_dir['basedir'] ) . 'al-price-categorizer.log';

        $timestamp = current_time( 'mysql' );
        $line      = "[{$timestamp}] {$message}\n";

        @file_put_contents( $file, $line, FILE_APPEND );
    }

    /**
     * Send completion report email.
     *
     * @param string $context   'cli', 'admin', 'full', 'incremental', 'snapshot', 'rollback'
     * @param int    $total
     * @param int    $scanned
     * @param int    $updated
     * @param int    $started_at (timestamp)
     * @param int    $ended_at   (timestamp)
     */
    public static function send_report( $context, $total, $scanned, $updated, $started_at, $ended_at ) {
        $upload_dir = wp_upload_dir();
        $log_path   = ! empty( $upload_dir['basedir'] )
            ? trailingslashit( $upload_dir['basedir'] ) . 'al-price-categorizer.log'
            : 'Unavailable';

        $duration = max( 0, $ended_at - $started_at );

        $subject = '[AL] Price Categorization Completed (' . strtoupper( $context ) . ')';

        $body  = "Price categorization run completed.\n\n";
        $body .= "Context:   {$context}\n";
        $body .= "Total products (eligible): {$total}\n";
        $body .= "Products scanned:          {$scanned}\n";
        $body .= "Products updated:          {$updated}\n";
        $body .= "Started at: " . date( 'Y-m-d H:i:s', $started_at ) . "\n";
        $body .= "Ended at:   " . date( 'Y-m-d H:i:s', $ended_at ) . "\n";
        $body .= "Duration:   {$duration} seconds\n\n";
        $body .= "Log file: {$log_path}\n";

        $to = apply_filters( 'al_price_categorizer_report_email', 'dev@agelessliterature.com', $context );

        wp_mail( $to, $subject, $body );
    }

    /**
     * Preview which products WOULD be updated in incremental mode.
     *
     * Does NOT change any data.
     *
     * Returns:
     * [
     *   'summary' => [
     *       'total_products'      => int,
     *       'new_products'        => int,
     *       'price_changed'       => int,
     *       'invalid_price'       => int,
     *       'total_updates'       => int,
     *   ],
     *   'details' => [
     *       [ 'id' => 123, 'title' => 'Book', 'old_price' => 50, 'new_price' => 75, 'old_bucket' => 'x', 'new_bucket' => 'y' ],
     *   ]
     * ]
     */
    public static function preview_changes( $limit = null, $offset = null ) {

        $products_query = [
            'status' => 'publish',
            'type'   => [ 'simple', 'variable' ],
            'return' => 'ids',
            'limit'  => $limit ?? -1,
            'offset' => $offset ?? 0,
        ];

        $product_ids = wc_get_products( $products_query );
        if ( empty( $product_ids ) ) {
            return [
                'summary' => [
                    'total_products'  => 0,
                    'new_products'    => 0,
                    'price_changed'   => 0,
                    'invalid_price'   => 0,
                    'total_updates'   => 0,
                ],
                'details' => [],
            ];
        }

        $price_groups      = self::get_price_groups();
        self::ensure_categories(); // make sure categories exist
        $summary = [
            'total_products'  => 0,
            'new_products'    => 0,
            'price_changed'   => 0,
            'invalid_price'   => 0,
            'total_updates'   => 0,
        ];

        $details = [];

        foreach ( $product_ids as $product_id ) {

            $summary['total_products']++;

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $price = floatval( $product->get_price() );
            if ( $price <= 0 ) {
                $summary['invalid_price']++;
                continue;
            }

            $last_price = self::get_last_price( $product_id );

            // Case: new product
            if ( $last_price === null ) {
                $summary['new_products']++;
                $summary['total_updates']++;

                $details[] = [
                    'id'         => $product_id,
                    'title'      => $product->get_name(),
                    'old_price'  => null,
                    'new_price'  => $price,
                    'old_bucket' => null,
                    'new_bucket' => self::detect_bucket( $price, $price_groups ),
                ];
                continue;
            }

            // Case: same price → no change
            if ( floatval( $last_price ) === $price ) {
                continue;
            }

            // Price changed
            $summary['price_changed']++;
            $summary['total_updates']++;

            $old_bucket = self::detect_bucket( $last_price, $price_groups );
            $new_bucket = self::detect_bucket( $price, $price_groups );

            $details[] = [
                'id'         => $product_id,
                'title'      => $product->get_name(),
                'old_price'  => $last_price,
                'new_price'  => $price,
                'old_bucket' => $old_bucket,
                'new_bucket' => $new_bucket,
            ];
        }

        return [
            'summary' => $summary,
            'details' => $details,
        ];
    }

    /**
     * Basic analytics snapshot.
     */
    public static function get_analytics() {

        if ( ! function_exists( 'wc_get_products' ) ) {
            return [
                'total_products' => 0,
                'invalid_price'  => 0,
                'buckets'        => [],
            ];
        }

        $price_groups = self::get_price_groups();

        $bucket_stats = [];
        foreach ( $price_groups as $label => $range ) {
            $bucket_stats[ $label ] = [
                'label'     => $label,
                'count'     => 0,
                'sum'       => 0.0,
                'min'       => null,
                'max'       => null,
            ];
        }

        $total   = 0;
        $invalid = 0;

        $product_ids = wc_get_products( [
            'status' => 'publish',
            'type'   => [ 'simple', 'variable' ],
            'limit'  => -1,
            'return' => 'ids',
        ] );

        foreach ( $product_ids as $product_id ) {
            $total++;

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $price = floatval( $product->get_price() );

            if ( $price <= 0 ) {
                $invalid++;
                continue;
            }

            $bucket = self::detect_bucket( $price, $price_groups );
            if ( ! $bucket || ! isset( $bucket_stats[ $bucket ] ) ) {
                continue;
            }

            $stats = &$bucket_stats[ $bucket ];

            $stats['count']++;
            $stats['sum'] += $price;

            if ( $stats['min'] === null || $price < $stats['min'] ) {
                $stats['min'] = $price;
            }
            if ( $stats['max'] === null || $price > $stats['max'] ) {
                $stats['max'] = $price;
            }
        }

        $buckets_out = [];
        foreach ( $bucket_stats as $label => $stats ) {
            $avg = $stats['count'] > 0 ? round( $stats['sum'] / $stats['count'], 2 ) : 0;

            $buckets_out[] = [
                'label'      => $label,
                'count'      => $stats['count'],
                'avg_price'  => $avg,
                'min_price'  => $stats['min'] !== null ? $stats['min'] : 0,
                'max_price'  => $stats['max'] !== null ? $stats['max'] : 0,
            ];
        }

        return [
            'total_products' => $total,
            'invalid_price'  => $invalid,
            'buckets'        => $buckets_out,
        ];
    }

    /* ============================================================
       SNAPSHOT + ROLLBACK
       ============================================================ */

    /**
     * Return lightweight snapshot metadata for the admin Run tab.
     *
     * Used ONLY for displaying snapshot status (not restoring).
     *
     * @return array|null
     */
    public static function get_snapshot_info() {

        $snapshot = get_option( self::SNAPSHOT_OPTION );

        if ( empty( $snapshot ) || ! is_array( $snapshot ) ) {
            return null;
        }

        return [
            'created_at'        => isset( $snapshot['created_at'] ) ? intval( $snapshot['created_at'] ) : null,
            'total_products'    => isset( $snapshot['total_products'] ) ? intval( $snapshot['total_products'] ) : 0,
            'saved'             => isset( $snapshot['products'] ) ? count( $snapshot['products'] ) : 0,
        ];
    }

    /**
     * Create a snapshot of current price-category assignments.
     *
     * Only stores product_cat terms that belong to our price buckets.
     * Safe to call before a full run.
     *
     * @return array Stats about the snapshot.
     */
    public static function create_snapshot() {

        if ( ! function_exists( 'wc_get_products' ) ) {
            return [
                'total_products'         => 0,
                'with_price_categories'  => 0,
                'saved'                  => 0,
            ];
        }

        $category_term_ids = self::ensure_categories();
        $price_term_ids    = array_values( $category_term_ids );

        $product_ids = wc_get_products( [
            'status' => 'publish',
            'type'   => [ 'simple', 'variable' ],
            'limit'  => -1,
            'return' => 'ids',
        ] );

        $snapshot = [
            'created_at'        => time(),
            'price_term_ids'    => $price_term_ids,
            'total_products'    => count( $product_ids ),
            'products'          => [],
        ];

        $with_price_terms = 0;

        foreach ( $product_ids as $product_id ) {
            $terms = wp_get_object_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] );
            if ( is_wp_error( $terms ) || empty( $terms ) ) {
                continue;
            }

            $current_price_terms = array_values( array_intersect( $terms, $price_term_ids ) );

            if ( empty( $current_price_terms ) ) {
                continue;
            }

            $snapshot['products'][ $product_id ] = $current_price_terms;
            $with_price_terms++;
        }

        update_option( self::SNAPSHOT_OPTION, $snapshot, false );

        self::log( "Snapshot created. Total products: {$snapshot['total_products']}. Products with price categories: {$with_price_terms}." );

        return [
            'total_products'        => $snapshot['total_products'],
            'with_price_categories' => $with_price_terms,
            'saved'                 => count( $snapshot['products'] ),
            'created_at'            => $snapshot['created_at'],
        ];
    }

    /**
     * Roll back to the last snapshot of price-category assignments.
     *
     * This wipes current price bucket terms from products and restores
     * whatever was recorded in the snapshot for those products.
     *
     * @return array Stats about the rollback.
     */
    public static function rollback_snapshot() {

        $snapshot = get_option( self::SNAPSHOT_OPTION );

        if ( empty( $snapshot ) || ! is_array( $snapshot ) || empty( $snapshot['products'] ) ) {
            return [
                'success'     => false,
                'reason'      => 'no_snapshot',
                'restored'    => 0,
                'touched'     => 0,
                'created_at'  => null,
            ];
        }

        if ( ! function_exists( 'wc_get_products' ) ) {
            return [
                'success'     => false,
                'reason'      => 'wc_missing',
                'restored'    => 0,
                'touched'     => 0,
                'created_at'  => $snapshot['created_at'] ?? null,
            ];
        }

        $category_term_ids = self::ensure_categories();
        $current_price_term_ids = array_values( $category_term_ids );

        $product_ids = wc_get_products( [
            'status' => 'publish',
            'type'   => [ 'simple', 'variable' ],
            'limit'  => -1,
            'return' => 'ids',
        ] );

        $restored = 0;
        $touched  = 0;

        foreach ( $product_ids as $product_id ) {

            $terms = wp_get_object_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] );
            if ( is_wp_error( $terms ) ) {
                continue;
            }

            $current_price_terms = array_values( array_intersect( $terms, $current_price_term_ids ) );
            $has_snapshot        = isset( $snapshot['products'][ $product_id ] );

            // If product has no price terms and no snapshot entry, nothing to do.
            if ( empty( $current_price_terms ) && ! $has_snapshot ) {
                continue;
            }

            // Remove all current price bucket terms from this product.
            if ( ! empty( $current_price_terms ) ) {
                wp_remove_object_terms(
                    $product_id,
                    $current_price_term_ids,
                    'product_cat'
                );
                $touched++;
            }

            // If snapshot had price categories for this product, restore them.
            if ( $has_snapshot ) {
                $desired_terms = array_map( 'intval', (array) $snapshot['products'][ $product_id ] );

                if ( ! empty( $desired_terms ) ) {
                    wp_set_object_terms(
                        $product_id,
                        $desired_terms,
                        'product_cat',
                        true
                    );
                    $restored++;
                }
            }
        }

        self::log( "Snapshot rollback completed. Touched {$touched} products, restored price categories for {$restored} products." );

        return [
            'success'     => true,
            'reason'      => null,
            'restored'    => $restored,
            'touched'     => $touched,
            'created_at'  => $snapshot['created_at'] ?? null,
        ];
    }


    public static function mark_state($status, $data = []) {
        $state = array_merge([
            'status'     => $status,     // RUNNING / SUCCESS / FAILED
            'started_at' => time(),
            'updated_at' => time(),
        ], $data);

        update_option(self::STATE_OPTION, $state, false);
    }

    public static function update_heartbeat() {
        $state = get_option(self::STATE_OPTION, []);
        $state['updated_at'] = time();
        update_option(self::STATE_OPTION, $state, false);
    }

    public static function get_state() {
        return get_option(self::STATE_OPTION, []);
    }

    public static function clear_state() {
        delete_option(self::STATE_OPTION);
    }

}

<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * High-performance WP-CLI commands for AL Price Categorizer.
 *
 * Usage:
 *   wp al-price full --batch=1000
 *   wp al-price incremental --batch=1000
 *
 * Defaults:
 *   --batch (optional) default: 500
 *
 * Notes:
 *   - Only includes published products with product_type = simple or variable.
 *   - Auction products are explicitly excluded.
 */
if ( defined( 'WP_CLI' ) && WP_CLI ) {

    class AL_Price_CLI {

        /**
         * Register the CLI command.
         */
        public static function register() {
            \WP_CLI::add_command( 'al-price', __CLASS__ );
        }

        /**
         * Full recategorization over the entire catalog.
         *
         * ## OPTIONS
         *
         * [--batch=<size>]
         * : Number of products per batch. Default 500.
         *
         * ## EXAMPLES
         *
         *    wp al-price full
         *    wp al-price full --batch=1000
         *
         * @subcommand full
         */
        public function full( $args, $assoc_args ) {
            $batch_size = isset( $assoc_args['batch'] ) ? max( 50, intval( $assoc_args['batch'] ) ) : 500;

            if ( ! function_exists( 'wc_get_products' ) ) {
                \WP_CLI::error( 'WooCommerce is required for this command.' );
            }

            $total = $this->count_eligible_products();
            if ( $total <= 0 ) {
                \WP_CLI::warning( 'No eligible simple/variable products found.' );
                return;
            }

            // Create snapshot for safety
            $snapshot = AL_Price_Engine::create_snapshot();
            \WP_CLI::log( sprintf(
                'Snapshot created at %s (stored %d products).',
                date( 'Y-m-d H:i:s', $snapshot['created_at'] ),
                $snapshot['saved']
            ) );

            $started_at = time();

            $price_groups      = AL_Price_Engine::get_price_groups();
            $category_term_ids = AL_Price_Engine::ensure_categories();

            $processed      = 0;
            $updated_total  = 0;

            // Disable term counting while churn through assignments for speed
            if ( function_exists( 'wp_defer_term_counting' ) ) {
                wp_defer_term_counting( true );
            }

            \WP_CLI::log( sprintf(
                'Starting FULL CLI run on %d products (batch size: %d)…',
                $total,
                $batch_size
            ) );

            while ( $processed < $total ) {

                $rows = $this->fetch_batch_full( $batch_size, $processed );
                if ( empty( $rows ) ) {
                    break;
                }

                list( $scanned, $updated ) = $this->apply_batch_full(
                    $rows,
                    $price_groups,
                    $category_term_ids
                );

                $processed     += $scanned;
                $updated_total += $updated;

                \WP_CLI::log( sprintf(
                    'Processed %d / %d (updated this batch: %d)…',
                    $processed,
                    $total,
                    $updated
                ) );
            }

            if ( function_exists( 'wp_defer_term_counting' ) ) {
                wp_defer_term_counting( false );
            }

            $ended_at = time();

            AL_Price_Engine::send_report(
                'cli-full',
                $total,
                $processed,
                $updated_total,
                $started_at,
                $ended_at
            );

            \WP_CLI::success( sprintf(
                'CLI FULL run complete. Scanned: %d, Updated: %d, Duration: %ds',
                $processed,
                $updated_total,
                max( 0, $ended_at - $started_at )
            ) );
        }

        /**
         * Incremental recategorization:
         * - Only products whose price is new/changed are updated.
         *
         * ## OPTIONS
         *
         * [--batch=<size>]
         * : Number of products per batch. Default 500.
         *
         * ## EXAMPLES
         *
         *    wp al-price incremental
         *    wp al-price incremental --batch=1500
         *
         * @subcommand incremental
         */
        public function incremental( $args, $assoc_args ) {
            $batch_size = isset( $assoc_args['batch'] ) ? max( 50, intval( $assoc_args['batch'] ) ) : 500;

            if ( ! function_exists( 'wc_get_products' ) ) {
                \WP_CLI::error( 'WooCommerce is required for this command.' );
            }

            $total = $this->count_eligible_products();
            if ( $total <= 0 ) {
                \WP_CLI::warning( 'No eligible simple/variable products found.' );
                return;
            }

            // Snapshot before incremental as well (cheap + safe)
            $snapshot = AL_Price_Engine::create_snapshot();
            \WP_CLI::log( sprintf(
                'Snapshot created at %s (stored %d products).',
                date( 'Y-m-d H:i:s', $snapshot['created_at'] ),
                $snapshot['saved']
            ) );

            $started_at = time();

            $price_groups      = AL_Price_Engine::get_price_groups();
            $category_term_ids = AL_Price_Engine::ensure_categories();

            $processed      = 0;
            $updated_total  = 0;

            if ( function_exists( 'wp_defer_term_counting' ) ) {
                wp_defer_term_counting( true );
            }

            \WP_CLI::log( sprintf(
                'Starting INCREMENTAL CLI run on %d products (batch size: %d)…',
                $total,
                $batch_size
            ) );

            while ( $processed < $total ) {

                $rows = $this->fetch_batch_incremental( $batch_size, $processed );
                if ( empty( $rows ) ) {
                    break;
                }

                list( $scanned, $updated ) = $this->apply_batch_incremental(
                    $rows,
                    $price_groups,
                    $category_term_ids
                );

                $processed     += $scanned;
                $updated_total += $updated;

                \WP_CLI::log( sprintf(
                    'Processed %d / %d (updated this batch: %d)…',
                    $processed,
                    $total,
                    $updated
                ) );
            }

            if ( function_exists( 'wp_defer_term_counting' ) ) {
                wp_defer_term_counting( false );
            }

            $ended_at = time();

            AL_Price_Engine::send_report(
                'cli-incremental',
                $total,
                $processed,
                $updated_total,
                $started_at,
                $ended_at
            );

            \WP_CLI::success( sprintf(
                'CLI INCREMENTAL run complete. Scanned: %d, Updated: %d, Duration: %ds',
                $processed,
                $updated_total,
                max( 0, $ended_at - $started_at )
            ) );
        }

        /* ------------------------------------------------------------------
         * INTERNAL HELPERS
         * ------------------------------------------------------------------ */

        /**
         * Count eligible products (published simple + variable only, no auctions).
         */
        protected function count_eligible_products() {
            global $wpdb;

            $posts  = $wpdb->posts;
            $terms  = $wpdb->terms;
            $tt     = $wpdb->term_taxonomy;
            $tr     = $wpdb->term_relationships;

            $sql = "
                SELECT COUNT(DISTINCT p.ID)
                FROM {$posts} p
                INNER JOIN {$tr} tr_rel
                    ON tr_rel.object_id = p.ID
                INNER JOIN {$tt} ttax
                    ON ttax.term_taxonomy_id = tr_rel.term_taxonomy_id
                   AND ttax.taxonomy = 'product_type'
                INNER JOIN {$terms} t
                    ON t.term_id = ttax.term_id
                   AND t.slug IN ('simple', 'variable')
                WHERE p.post_type   = 'product'
                  AND p.post_status = 'publish'
            ";

            return (int) $wpdb->get_var( $sql );
        }

        /**
         * Fetch a batch of eligible product IDs (simple + variable only).
         *
         * @return int[] product IDs
         */
        protected function fetch_ids_batch( $limit, $offset ) {
            global $wpdb;

            $posts  = $wpdb->posts;
            $terms  = $wpdb->terms;
            $tt     = $wpdb->term_taxonomy;
            $tr     = $wpdb->term_relationships;

            $sql = $wpdb->prepare("
                SELECT DISTINCT p.ID
                FROM {$posts} p
                INNER JOIN {$tr} tr_rel
                    ON tr_rel.object_id = p.ID
                INNER JOIN {$tt} ttax
                    ON ttax.term_taxonomy_id = tr_rel.term_taxonomy_id
                   AND ttax.taxonomy = 'product_type'
                INNER JOIN {$terms} t
                    ON t.term_id = ttax.term_id
                   AND t.slug IN ('simple', 'variable')
                WHERE p.post_type   = 'product'
                  AND p.post_status = 'publish'
                ORDER BY p.ID ASC
                LIMIT %d OFFSET %d
            ", $limit, $offset );

            return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
        }

        /**
         * Determine once whether wc_product_meta_lookup exists.
         */
        protected function lookup_table_exists() {
            global $wpdb;

            static $exists = null;
            if ( $exists !== null ) {
                return $exists;
            }

            $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';
            $exists = (bool) $wpdb->get_var(
                $wpdb->prepare( "SHOW TABLES LIKE %s", $lookup_table )
            );

            return $exists;
        }

        /**
         * Get price map [product_id => price] for a set of IDs.
         */
        protected function get_price_map( array $ids ) {
            global $wpdb;

            if ( empty( $ids ) ) {
                return [];
            }

            $ids_placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

            $prices = [];

            if ( $this->lookup_table_exists() ) {
                $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';

                $sql = $wpdb->prepare(
                    "
                    SELECT product_id, min_price
                    FROM {$lookup_table}
                    WHERE product_id IN ($ids_placeholders)
                    ",
                    ...$ids
                );

                $rows = $wpdb->get_results( $sql, ARRAY_A );
                foreach ( $rows as $row ) {
                    $prices[ (int) $row['product_id'] ] = (float) $row['min_price'];
                }
            } else {
                // Fallback to _price meta
                $meta = $wpdb->postmeta;

                $sql = $wpdb->prepare(
                    "
                    SELECT post_id, meta_value
                    FROM {$meta}
                    WHERE meta_key = '_price'
                      AND post_id IN ($ids_placeholders)
                    ",
                    ...$ids
                );

                $rows = $wpdb->get_results( $sql, ARRAY_A );
                foreach ( $rows as $row ) {
                    $prices[ (int) $row['post_id'] ] = (float) $row['meta_value'];
                }
            }

            return $prices;
        }

        /**
         * Get last_price map [product_id => last_price] for a set of IDs.
         */
        protected function get_last_price_map( array $ids ) {
            global $wpdb;

            if ( empty( $ids ) ) {
                return [];
            }

            $meta = $wpdb->postmeta;
            $ids_placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

            $sql = $wpdb->prepare(
                "
                SELECT post_id, meta_value
                FROM {$meta}
                WHERE meta_key = %s
                  AND post_id IN ($ids_placeholders)
                ",
                AL_Price_Engine::META_LAST_PRICE,
                ...$ids
            );

            $rows = $wpdb->get_results( $sql, ARRAY_A );

            $map = [];
            foreach ( $rows as $row ) {
                $map[ (int) $row['post_id'] ] = $row['meta_value'];
            }

            return $map;
        }

        /**
         * Fetch a batch for FULL mode: returns objects with ->ID, ->price.
         */
        protected function fetch_batch_full( $limit, $offset ) {
            $ids = $this->fetch_ids_batch( $limit, $offset );
            if ( empty( $ids ) ) {
                return [];
            }

            $prices_map = $this->get_price_map( $ids );

            $rows = [];
            foreach ( $ids as $id ) {
                $rows[] = (object) [
                    'ID'    => $id,
                    'price' => isset( $prices_map[ $id ] ) ? $prices_map[ $id ] : 0.0,
                ];
            }

            return $rows;
        }

        /**
         * Fetch a batch for INCREMENTAL mode: objects with ->ID, ->price, ->last_price.
         */
        protected function fetch_batch_incremental( $limit, $offset ) {
            $ids = $this->fetch_ids_batch( $limit, $offset );
            if ( empty( $ids ) ) {
                return [];
            }

            $prices_map     = $this->get_price_map( $ids );
            $last_price_map = $this->get_last_price_map( $ids );

            $rows = [];
            foreach ( $ids as $id ) {
                $rows[] = (object) [
                    'ID'         => $id,
                    'price'      => isset( $prices_map[ $id ] ) ? $prices_map[ $id ] : 0.0,
                    'last_price' => isset( $last_price_map[ $id ] ) ? $last_price_map[ $id ] : null,
                ];
            }

            return $rows;
        }

        /**
         * Apply FULL mode categorization for a batch of rows.
         *
         * @param array $rows
         * @param array $price_groups
         * @param array $category_term_ids
         * @return array [scanned, updated]
         */
        protected function apply_batch_full( array $rows, array $price_groups, array $category_term_ids ) {
            $scanned = 0;
            $updated = 0;

            foreach ( $rows as $row ) {
                $product_id = (int) $row->ID;
                $scanned++;

                $price = floatval( $row->price );

                if ( $price <= 0 ) {
                    // store last price even if invalid so preview logic remains correct
                    update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );
                    // (Optional) Log; comment out if you want fully silent
                    // AL_Price_Engine::log( "CLI FULL: Skipped product ID {$product_id} — no valid price." );
                    continue;
                }

                $bucket_label = AL_Price_Engine::detect_bucket( $price, $price_groups );
                if ( ! $bucket_label || empty( $category_term_ids[ $bucket_label ] ) ) {
                    update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );
                    // AL_Price_Engine::log( "CLI FULL: Product ID {$product_id} price {$price} did not match any range." );
                    continue;
                }

                $target_term_id = $category_term_ids[ $bucket_label ];

                // Remove old price bucket terms
                wp_remove_object_terms(
                    $product_id,
                    array_values( $category_term_ids ),
                    'product_cat'
                );

                // Assign new bucket
                wp_set_object_terms(
                    $product_id,
                    $target_term_id,
                    'product_cat',
                    true
                );

                update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );

                $updated++;
            }

            return [ $scanned, $updated ];
        }

        /**
         * Apply INCREMENTAL categorization for a batch (only changed/new prices).
         *
         * @param array $rows
         * @param array $price_groups
         * @param array $category_term_ids
         * @return array [scanned, updated]
         */
        protected function apply_batch_incremental( array $rows, array $price_groups, array $category_term_ids ) {
            $scanned = 0;
            $updated = 0;

            foreach ( $rows as $row ) {
                $product_id = (int) $row->ID;
                $scanned++;

                $price = floatval( $row->price );
                $last_price = ( $row->last_price === null || $row->last_price === '' )
                    ? null
                    : floatval( $row->last_price );

                if ( $price <= 0 ) {
                    update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );
                    // AL_Price_Engine::log( "CLI INC: Skipped product ID {$product_id} — no valid price." );
                    continue;
                }

                // If we have a last_price and it's the same, skip
                if ( $last_price !== null && $last_price === $price ) {
                    continue;
                }

                $bucket_label = AL_Price_Engine::detect_bucket( $price, $price_groups );
                if ( ! $bucket_label || empty( $category_term_ids[ $bucket_label ] ) ) {
                    update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );
                    // AL_Price_Engine::log( "CLI INC: Product ID {$product_id} price {$price} did not match any range." );
                    continue;
                }

                $target_term_id = $category_term_ids[ $bucket_label ];

                wp_remove_object_terms(
                    $product_id,
                    array_values( $category_term_ids ),
                    'product_cat'
                );

                wp_set_object_terms(
                    $product_id,
                    $target_term_id,
                    'product_cat',
                    true
                );

                update_post_meta( $product_id, AL_Price_Engine::META_LAST_PRICE, $price );

                $updated++;
            }

            return [ $scanned, $updated ];
        }
    }

    // Register the command with WP-CLI
    AL_Price_CLI::register();
}

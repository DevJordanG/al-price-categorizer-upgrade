=== AL Price Categorizer ===
Contributors: Ageless Literature Dev Team
Requires at least: 5.8
Tested up to: 6.5+
Requires PHP: 7.4+
Stable tag: 1.5.0
License: GPLv2 or later

== Description ==

AL Price Categorizer automatically assigns WooCommerce products into structured price buckets, ensuring each product always belongs to exactly one price category. This system is built specifically for large catalogs and enterprise reliability. It includes:

• Full AJAX-powered admin interface
• Snapshot + rollback fail-safe system
• Preview mode (see changes before running)
• Analytics dashboard with charts
• High-performance WP-CLI engine (2–5× faster)
• Logging + automatic email reports
• Simple + Variable product support
• Auction product exclusion (UA Pro & Free)

This tool ensures your store remains clean, organized, and consistently categorized based on product pricing.

== Features ==

• Assigns products into one of four buckets:
– Less than $10,000
– $10,000 – $50,000
– $50,000 – $100,000
– More than $100,000

• Guarantees each product always has exactly one bucket
• Removes outdated price categories before assigning new ones
• Supports both FULL and INCREMENTAL runs
• Skips products with no price
• Excludes auction products
• Handles large catalogs using batch processing
• Comprehensive logging
• Automatic email report at completion
• Highly extendable architecture

== Installation ==

Upload the folder al-price-categorizer to /wp-content/plugins/

Activate the plugin in WordPress Admin → Plugins

Ensure WooCommerce is installed and active

The plugin does not run automatically; you initiate processing through either the admin UI or WP-CLI.

== Admin Panel Usage ==

Navigate to:
WordPress Admin → Tools → Price Categorization

The admin panel includes:

1. Full Categorization (Run Tab)

• Performs a complete price recategorization
• Uses AJAX batching with UI progress bar
• Detects stalls/crashes
• Sends completion email

2. Snapshot & Rollback

• Create a snapshot before changes
• Roll back instantly if needed
• Plugin detects incomplete runs and warns you
• Rollback affects only price-bucket terms

3. Preview Mode

• Shows what WOULD change before updating products
• Displays:
– New products
– Price changes
– Old bucket → new bucket
• Includes pagination for large result sets

4. Analytics Dashboard

• Total product counts
• Invalid price count
• Bucket distribution
• Average/min/max per bucket
• Visual chart output

== WP-CLI Usage ==

Navigate to your WordPress root directory:

cd /var/www/wordpress

Run a FULL recategorization:

wp al-price full

Run with a custom batch size:

wp al-price full --batch=1000

Run INCREMENTAL mode (only changed/new prices):

wp al-price incremental
wp al-price incremental --batch=1500

CLI Engine features:

• High-performance SQL-based scanner
• Avoids wc_get_product() for speed
• Defers term counts to accelerate writes
• Creates snapshot automatically
• Logs run steps
• Sends summary email

== Log File ==

All activity is logged at:

/wp-content/uploads/al-price-categorizer.log

Logs include:

• Start and end timestamps
• Product ID updates
• Price details
• Batch counts
• Snapshot creation
• Rollback operations
• CLI vs Admin distinctions

== Email Reports ==

At the end of every run (admin or CLI), a summary email is sent to:

dev@agelessliterature.com

Email contains:

• Total products scanned
• Total updated
• Duration of process
• Execution context (CLI, Admin, Snapshot, Rollback)
• Log file location

== Snapshot & Fail-Safe System ==

The plugin automatically ensures safe recovery and data consistency:

• Every run begins with a snapshot
• If a run freezes, the system marks the state as FAILED
• Admin displays a warning in these cases
• Rollback restores stored price bucket terms
• Only relevant taxonomy terms are restored
• Non-bucket categories are unaffected

== Customization ==

The plugin architecture supports easy extension. Developers may:

• Change price ranges
• Add new buckets
• Modify category slugs
• Change report email address
• Add filters for vendor/product-type exclusions
• Customize logging
• Adjust batch sizes

== Notes ==

• Auction products (UA Free & Pro) are automatically excluded
• Products with invalid or zero price are skipped safely
• Runs are idempotent — safe to repeat indefinitely
• WP-CLI is significantly faster for large datasets

== Changelog ==

= 1.0.0 =
• Added snapshot + rollback system
• Added run-state fail-safe detection
• Added Preview Changes interface
• Added Analytics dashboard with charts
• Added optimized WP-CLI processor (2–5× faster)
• Improved category detection logic
• Excluded auction products (UA Free + Pro)
• Added pagination to preview mode

= 0.0.2 =
• Added admin progress bar with AJAX batching
• Added WP-CLI support
• Added email reporting
• Improved category cleanup logic

= 0.0.1 =
• Initial release of the pricing engine

== Author ==
Ageless Literature Development Team
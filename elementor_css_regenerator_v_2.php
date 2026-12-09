<?php
/**
 * Plugin Name: Elementor CSS Regenerator (Improved)
 * Plugin URI: https://example.com
 * Description: Improved version - regenerates missing Elementor CSS files on-demand with safer locks, better hooks, CDN-friendly headers, admin UI, and WP-CLI support.
 * Version: 2.0.0
 * Author: gmars
 * License: GPL v2 or later
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

if ( ! class_exists( 'ECR_Elementor_CSS_Regenerator' ) ) :

final class ECR_Elementor_CSS_Regenerator {

    /** Option key */
    const OPTION_KEY = 'ecr_options_v2';

    /** Transient prefix for locks */
    const LOCK_PREFIX = 'ecr_lock_';

    /** Singleton instance */
    private static $instance;

    /** Default options */
    private $defaults = [
        'debug' => false,
        'log_to_wp' => false,
        'lock_ttl' => 30, // seconds
        'wait_max_seconds' => 2, // how long to wait for another process to finish
    ];

    /** Options (merged) */
    private $options;

    /** Get instance */
    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->options = wp_parse_args( (array) get_option( self::OPTION_KEY, [] ), $this->defaults );

        // Use parse_request early for static file-like URLs
        add_action( 'parse_request', [ $this, 'maybe_handle_elementor_css_request' ], 0 );

        // Admin UI
        add_action( 'admin_menu', [ $this, 'register_settings_page' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );

        // Provide a manual regenerate action via admin post
        add_action( 'admin_post_ecr_regenerate', [ $this, 'admin_regenerate_action' ] );

        // WP-CLI command
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            WP_CLI::add_command( 'ecr', [ $this, 'wp_cli_command' ] );
        }
    }

    /** Early handler for elementor css missing file requests */
    public function maybe_handle_elementor_css_request( \WP $wp ) {
        // Fast path: only look at REQUEST_URI
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

        // Quick string check
        if ( false === strpos( $uri, '/elementor/css/' ) ) {
            return; // not our concern
        }

        // Extract filename without query string
        $filename = basename( strtok( $uri, '?' ) );

        // Validate filename pattern strictly
        if ( ! preg_match( '/^(post|loop)-(\d+)\.css$/', $filename, $m ) ) {
            return;
        }

        $type = $m[1];
        $id   = (int) $m[2];

        if ( $id <= 0 ) {
            return;
        }

        // Only proceed if Elementor appears to be loaded - but do not fatal if not
        if ( ! did_action( 'elementor/loaded' ) ) {
            $this->debug( 'Elementor not loaded; skipping regen.' );
            return;
        }

        // Try to regenerate and serve
        $this->handle_regen_request( $type, $id );

        // After serving, stop further WP parsing
        exit;
    }

    /** Core logic for regeneration + serving */
    private function handle_regen_request( $type, $id ) {
        // Build path to expected file
        $upload_dir = wp_upload_dir();
        $css_path   = trailingslashit( $upload_dir['basedir'] ) . 'elementor/css/' . $type . '-' . $id . '.css';

        // If file already exists, serve it immediately (fast path)
        if ( file_exists( $css_path ) ) {
            $this->serve_css_file( $css_path );
            return;
        }

        // Acquire lock with transient
        $lock_key = self::LOCK_PREFIX . $type . '_' . $id;

        if ( get_transient( $lock_key ) ) {
            // Another process is regenerating; wait with a non-blocking loop (usleep)
            $this->debug( "Lock present for $type-$id; entering wait loop" );
            $this->wait_for_file( $css_path );

            if ( file_exists( $css_path ) ) {
                $this->serve_css_file( $css_path );
                return;
            }

            $this->debug( "File still missing after wait for $type-$id" );
            return; // give up gracefully
        }

        // Set lock (site transient for multisite compatibility)
        set_transient( $lock_key, true, (int) $this->options['lock_ttl'] );

        // Validate post/template exists and is built with Elementor
        if ( ! $this->post_exists_and_is_elementor( $id ) ) {
            $this->debug( "Post $id doesn't exist or isn't Elementor-built" );
            delete_transient( $lock_key );
            return;
        }

        // Attempt regeneration using Elementor safe API
        $success = $this->regenerate_css_via_elementor( $type, $id );

        // Remove lock
        delete_transient( $lock_key );

        if ( $success && file_exists( $css_path ) ) {
            $this->serve_css_file( $css_path );
            return;
        }

        $this->debug( "Regeneration attempted but file not found for $type-$id" );
    }

    /** Non-blocking wait loop for another process to finish and create the file */
    private function wait_for_file( $path ) {
        $max = max( 0, (int) $this->options['wait_max_seconds'] );
        $interval_us = 200000; // 0.2s
        $iterations = max( 1, (int) ceil( ( $max * 1000000 ) / $interval_us ) );

        for ( $i = 0; $i < $iterations; $i++ ) {
            if ( file_exists( $path ) ) {
                return true;
            }
            // sleep a short amount without blocking other processes (usleep still blocks current thread but is fine)
            usleep( $interval_us );
        }
        return false;
    }

    /** Check post existence and whether built with Elementor */
    private function post_exists_and_is_elementor( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return false;
        }

        // Safe checks for Elementor internals
        if ( ! class_exists( '\Elementor\Plugin' ) ) {
            return false;
        }

        try {
            $document = \Elementor\Plugin::$instance->documents->get( $post_id );
            if ( $document && method_exists( $document, 'is_built_with_elementor' ) ) {
                return (bool) $document->is_built_with_elementor();
            }
        } catch ( \Throwable $e ) {
            $this->debug( 'Elementor document check error: ' . $e->getMessage() );
            return false;
        }

        return false;
    }

    /** Regenerate CSS using Elementor APIs with safety checks */
    private function regenerate_css_via_elementor( $type, $id ) {
        // Ensure Elementor classes exist
        if ( ! class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
            $this->debug( 'Elementor CSS Post class missing' );
            return false;
        }

        try {
            // Try to get a frontend document if possible (some versions expose different APIs)
            if ( method_exists( \Elementor\Plugin::$instance->documents, 'get_doc_for_frontend' ) ) {
                \Elementor\Plugin::$instance->documents->get_doc_for_frontend( $id );
            }

            $css_file = \Elementor\Core\Files\CSS\Post::create( $id );
            if ( ! $css_file ) {
                $this->debug( "Failed to create CSS Post object for $id" );
                return false;
            }

            // Force update/flush
            if ( method_exists( $css_file, 'update' ) ) {
                $css_file->update();
                $this->debug( "CSS updated for $id" );
                return true;
            }

            // If update() not available, try save() as fallback
            if ( method_exists( $css_file, 'save' ) ) {
                $css_file->save();
                $this->debug( "CSS saved for $id (fallback)" );
                return true;
            }

            $this->debug( 'No known CSS writer method found' );
            return false;

        } catch ( \Throwable $e ) {
            $this->debug( 'Error regenerating CSS: ' . $e->getMessage() );
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! empty( $this->options['log_to_wp'] ) ) {
                error_log( 'ECR: ' . $e->getMessage() );
            }
            return false;
        }
    }

    /** Serve the CSS file with cache-friendly headers and proper output handling */
    private function serve_css_file( $file_path ) {
        if ( ! file_exists( $file_path ) ) {
            return;
        }

        // Overwrite code that may have set 404
        if ( function_exists( 'status_header' ) ) {
            status_header( 200 );
        }

        // Clean output buffers to ensure headers can be sent reliably
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }

        // Compute ETag and Last-Modified
        $last_modified = gmdate( 'D, d M Y H:i:s', filemtime( $file_path ) ) . ' GMT';
        $etag = '"' . md5_file( $file_path ) . '"';

        // Check conditional requests from client
        if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && stripslashes( $_SERVER['HTTP_IF_NONE_MATCH'] ) === $etag ) {
            header( 'HTTP/1.1 304 Not Modified' );
            exit;
        }

        if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) && strtotime( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) >= filemtime( $file_path ) ) {
            header( 'HTTP/1.1 304 Not Modified' );
            exit;
        }

        header_remove(); // Remove previously set headers to avoid conflicts
        header( 'Content-Type: text/css; charset=UTF-8' );
        header( 'Content-Length: ' . filesize( $file_path ) );
        header( 'Cache-Control: public, max-age=31536000, immutable' );
        header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + 31536000 ) . ' GMT' );
        header( 'Last-Modified: ' . $last_modified );
        header( 'ETag: ' . $etag );

        // Output file content
        readfile( $file_path );
        flush();
        exit;
    }

    /** Admin: register settings page */
    public function register_settings_page() {
        add_options_page(
            'Elementor CSS Regenerator',
            'Elementor CSS Regenerator',
            'manage_options',
            'ecr-settings',
            [ $this, 'render_settings_page' ]
        );
    }

    /** Admin: register settings */
    public function register_settings() {
        register_setting( 'ecr_options_group', self::OPTION_KEY, [ $this, 'sanitize_options' ] );

        add_settings_section( 'ecr_main', 'Main Settings', null, 'ecr-settings' );

        add_settings_field( 'debug', 'Enable debug', [ $this, 'render_field_checkbox' ], 'ecr-settings', 'ecr_main', [
            'label_for' => 'debug',
            'name' => 'debug',
        ] );

        add_settings_field( 'log_to_wp', 'Log errors to WP debug.log', [ $this, 'render_field_checkbox' ], 'ecr-settings', 'ecr_main', [
            'label_for' => 'log_to_wp',
            'name' => 'log_to_wp',
        ] );

        add_settings_field( 'lock_ttl', 'Lock TTL (seconds)', [ $this, 'render_field_number' ], 'ecr-settings', 'ecr_main', [
            'label_for' => 'lock_ttl',
            'name' => 'lock_ttl',
            'min' => 5,
            'max' => 300,
        ] );

        add_settings_field( 'wait_max_seconds', 'Max wait seconds when locked', [ $this, 'render_field_number' ], 'ecr-settings', 'ecr_main', [
            'label_for' => 'wait_max_seconds',
            'name' => 'wait_max_seconds',
            'min' => 0,
            'max' => 10,
        ] );
    }

    public function sanitize_options( $input ) {
        $san = [];
        $san['debug'] = ! empty( $input['debug'] ) ? true : false;
        $san['log_to_wp'] = ! empty( $input['log_to_wp'] ) ? true : false;
        $san['lock_ttl'] = max( 5, intval( $input['lock_ttl'] ?? $this->defaults['lock_ttl'] ) );
        $san['wait_max_seconds'] = max( 0, min( 10, intval( $input['wait_max_seconds'] ?? $this->defaults['wait_max_seconds'] ) ) );
        $this->options = wp_parse_args( $san, $this->defaults );
        return $this->options;
    }

    public function render_field_checkbox( $args ) {
        $name = $args['name'];
        $val = ! empty( $this->options[ $name ] ) ? '1' : '0';
        printf( '<input type="checkbox" id="%1$s" name="%2$s[%1$s]" value="1" %3$s />', esc_attr( $name ), esc_attr( self::OPTION_KEY ), checked( $val, '1', false ) );
    }

    public function render_field_number( $args ) {
        $name = $args['name'];
        $min = isset( $args['min'] ) ? intval( $args['min'] ) : 0;
        $max = isset( $args['max'] ) ? intval( $args['max'] ) : 9999;
        $val = intval( $this->options[ $name ] ?? 0 );
        printf( '<input type="number" id="%1$s" name="%2$s[%1$s]" min="%3$d" max="%4$d" value="%5$d" />', esc_attr( $name ), esc_attr( self::OPTION_KEY ), $min, $max, $val );
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>Elementor CSS Regenerator (Improved)</h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'ecr_options_group' );
                do_settings_sections( 'ecr-settings' );
                submit_button();
                ?>
            </form>

            <h2>Manual Tools</h2>
            <p>Use the button below to attempt regeneration for a specific post or template. This is intended for administrators.</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'ecr_manual_regen', 'ecr_nonce' ); ?>
                <input type="hidden" name="action" value="ecr_regenerate" />
                <label for="ecr_id">Post / Template ID:</label>
                <input type="number" name="ecr_id" id="ecr_id" required />
                <select name="ecr_type">
                    <option value="post">post</option>
                    <option value="loop">loop</option>
                </select>
                <?php submit_button( 'Regenerate now', 'primary', 'submit', true ); ?>
            </form>
        </div>
        <?php
    }

    /** Admin action handler for manual regeneration */
    public function admin_regenerate_action() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions' );
        }

        if ( ! isset( $_POST['ecr_nonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['ecr_nonce'] ), 'ecr_manual_regen' ) ) {
            wp_die( 'Invalid nonce' );
        }

        $id = isset( $_POST['ecr_id'] ) ? intval( $_POST['ecr_id'] ) : 0;
        $type = isset( $_POST['ecr_type'] ) && in_array( $_POST['ecr_type'], [ 'post', 'loop' ], true ) ? $_POST['ecr_type'] : 'post';

        if ( $id <= 0 ) {
            wp_safe_redirect( add_query_arg( 'ecr_msg', 'invalid_id', wp_get_referer() ) );
            exit;
        }

        // Run regen attempt (this will use same internals)
        $this->handle_regen_request( $type, $id );

        wp_safe_redirect( add_query_arg( 'ecr_msg', 'done', wp_get_referer() ) );
        exit;
    }

    /** WP-CLI command to regenerate CSS for posts/templates */
    public function wp_cli_command( $args, $assoc_args ) {
        if ( empty( $args ) || ! in_array( $args[0], [ 'regen', 'regenerate' ], true ) ) {
            WP_CLI::error( 'Usage: wp ecr regen <post_id> [--type=post|loop]' );
            return;
        }

        $post_id = isset( $args[1] ) ? intval( $args[1] ) : 0;
        $type = isset( $assoc_args['type'] ) ? $assoc_args['type'] : 'post';

        if ( $post_id <= 0 ) {
            WP_CLI::error( 'Invalid post id' );
            return;
        }

        WP_CLI::log( "Attempting regeneration for $type-$post_id" );
        $this->regenerate_css_via_elementor( $type, $post_id );
        WP_CLI::success( 'Done (check uploads/elementor/css/)' );
    }

    /** Simple debug helper controlled by options */
    private function debug( $message ) {
        if ( empty( $this->options['debug'] ) ) {
            return;
        }
        $msg = 'ECR: ' . $message;
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! empty( $this->options['log_to_wp'] ) ) {
            error_log( $msg );
        }
    }
}

// Initialize
ECR_Elementor_CSS_Regenerator::instance();

endif;

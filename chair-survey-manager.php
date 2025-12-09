<?php
/**
 * Plugin Name: Chair Survey Manager
 * Description: Scan chair barcode, load/save SurveyJS questionnaires, upload images to Media Library, admin reports & CSV export.
 * Version: 1.2
 * Author: Your Name
 * Text Domain: chair-survey-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Chair_Survey_Manager {
    const TABLE = 'chair_survey_data';

    public function __construct() {
        register_activation_hook( __FILE__, [ $this, 'activate' ] );

        add_action( 'rest_api_init', [ $this, 'register_api_routes' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
        add_shortcode( 'chair_survey_manager', [ $this, 'shortcode' ] );
        add_action( 'admin_menu', [ $this, 'admin_menu' ] );
    }

    /* Activation: create DB table */
    public function activate() {
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            barcode VARCHAR(191) NOT NULL,
            data LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY barcode_unique (barcode)
        ) {$charset_collate};";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
    }

    /* REST routes */
    public function register_api_routes() {
        register_rest_route( 'chair-survey/v1', '/survey', [
            'methods' => 'GET',
            'callback' => [ $this, 'rest_get_survey_definition' ],
            'permission_callback' => '__return_true'
        ] );

        register_rest_route( 'chair-survey/v1', '/chair/(?P<barcode>[-0-9A-Za-z_]+)', [
            'methods' => 'GET',
            'callback' => [ $this, 'rest_get_chair' ],
            'permission_callback' => function() {
                // allow logged-in users or (optionally) public reads:
                return is_user_logged_in() || true;
            }
        ] );

        register_rest_route( 'chair-survey/v1', '/chair', [
            'methods' => 'POST',
            'callback' => [ $this, 'rest_save_chair' ],
            'permission_callback' => function() {
                // write requires at least an authenticated user; adjust as needed
                return is_user_logged_in();
            },
            'args' => [
                'barcode' => [ 'required' => true, 'type' => 'string' ],
                'data'    => [ 'required' => true ],
            ],
        ] );

        register_rest_route( 'chair-survey/v1', '/upload', [
            'methods' => 'POST',
            'callback' => [ $this, 'handle_image_upload' ],
            'permission_callback' => function() {
                return is_user_logged_in() && current_user_can( 'upload_files' );
            },
        ] );
    }

    /* Survey definition endpoint */
    public function rest_get_survey_definition( WP_REST_Request $request ) {
        // NOTE: You can later make this editable from admin options.
        $survey_json = [
            "title" => "Chair Inspection",
            "showCompletedPage" => false,
            "pages" => [
                [
                    "name" => "page1",
                    "elements" => [
                        [
                            "type" => "text",
                            "name" => "chair_label",
                            "title" => "Chair Label",
                            "isRequired" => true
                        ],
                        [
                            "type" => "text",
                            "name" => "barcode",
                            "title" => "Barcode",
                            "readOnly" => true
                        ],
                        [
                            "type" => "html",
                            "name" => "scan_button",
                            "html" => "<button type='button' id='scanBarcodeBtn' class='sv-btn'>Scan Barcode</button>"
                        ],
                        [
                            "type" => "radiogroup",
                            "name" => "status",
                            "title" => "Status",
                            "choices" => [ "Available", "In Use", "Damaged", "Maintenance" ]
                        ],
                        [
                            "type" => "file",
                            "name" => "damage_image",
                            "title" => "Upload image of chair",
                            "storeDataAsText" => false,
                            "showPreview" => true,
                            "maxSize" => 10240000,
                            "acceptedTypes" => "image/*"
                        ],
                        [
                            "type" => "comment",
                            "name" => "notes",
                            "title" => "Notes / observations"
                        ],
                        [
                            "type" => "rating",
                            "name" => "comfort_rating",
                            "title" => "Comfort (1-5)",
                            "rateMax" => 5
                        ]
                    ]
                ]
            ]
        ];

        return rest_ensure_response( $survey_json );
    }

    /* Get chair by barcode */
    public function rest_get_chair( WP_REST_Request $request ) {
        global $wpdb;
        $barcode = sanitize_text_field( $request['barcode'] );
        $table_name = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE barcode = %s", $barcode ), ARRAY_A );

        if ( ! $row ) {
            return rest_ensure_response( [
                'found' => false,
                'barcode' => $barcode,
            ] );
        }

        $data = json_decode( $row['data'], true );
        return rest_ensure_response( [
            'found' => true,
            'barcode' => $barcode,
            'data' => $data,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ] );
    }

    /* Save chair survey */
    public function rest_save_chair( WP_REST_Request $request ) {
        global $wpdb;
        $barcode = sanitize_text_field( $request->get_param( 'barcode' ) );
        $data    = $request->get_param( 'data' );

        if ( ! $barcode ) {
            return new WP_Error( 'no_barcode', 'Barcode required', [ 'status' => 400 ] );
        }

        $table_name = $wpdb->prefix . self::TABLE;
        $json = wp_json_encode( $data );

        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$table_name} WHERE barcode = %s", $barcode ) );

        if ( $existing ) {
            $updated = $wpdb->update(
                $table_name,
                [ 'data' => $json, 'updated_at' => current_time( 'mysql', 1 ) ],
                [ 'id' => $existing->id ],
                [ '%s', '%s' ],
                [ '%d' ]
            );

            if ( false === $updated ) {
                return new WP_Error( 'db_error', 'Failed to update', [ 'status' => 500 ] );
            }
        } else {
            $inserted = $wpdb->insert(
                $table_name,
                [ 'barcode' => $barcode, 'data' => $json, 'created_at' => current_time( 'mysql', 1 ), 'updated_at' => current_time( 'mysql', 1 ) ],
                [ '%s', '%s', '%s', '%s' ]
            );

            if ( false === $inserted ) {
                return new WP_Error( 'db_error', 'Failed to save', [ 'status' => 500 ] );
            }
        }

        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE barcode = %s", $barcode ), ARRAY_A );

        return rest_ensure_response( [
            'saved' => true,
            'barcode' => $barcode,
            'updated_at' => $row['updated_at'],
        ] );
    }

    /* Upload image to Media Library */
    public function handle_image_upload( WP_REST_Request $request ) {
        if ( empty( $_FILES['file'] ) ) {
            return new WP_Error( 'no_file', 'No file uploaded', [ 'status' => 400 ] );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            return new WP_Error( 'forbidden', 'Not allowed', [ 'status' => 403 ] );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // Use media_handle_upload which expects $_FILES index (we use 'file')
        $attachment_id = media_handle_upload( 'file', 0 );

        if ( is_wp_error( $attachment_id ) ) {
            return $attachment_id;
        }

        $url = wp_get_attachment_url( $attachment_id );

        return rest_ensure_response( [
            'success' => true,
            'url' => $url,
            'attachment_id' => $attachment_id
        ] );
    }

    /* Enqueue frontend assets */
    public function enqueue_assets() {
        $plugin_url = plugin_dir_url( __FILE__ );

        // SurveyJS (core & knockout) and default CSS
        wp_enqueue_style( 'surveyjs-core-css', 'https://unpkg.com/survey-core/defaultV2.css', [], null );
        wp_enqueue_script( 'survey-core', 'https://unpkg.com/survey-core@1.9.87/survey.core.min.js', [], null, true );
        wp_enqueue_script( 'survey-ko', 'https://unpkg.com/survey-knockout@1.9.87/survey.ko.min.js', [ 'survey-core' ], null, true );

        // Quagga
        wp_enqueue_script( 'quagga', 'https://unpkg.com/quagga@0.12.1/dist/quagga.min.js', [], null, true );

        // Plugin assets
        wp_enqueue_style( 'chair-survey-style', $plugin_url . 'assets/css/chair-survey-style.css', [], filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/chair-survey-style.css' ) );
        wp_enqueue_script( 'chair-survey-frontend', $plugin_url . 'assets/js/chair-survey-frontend.js', [ 'jquery', 'survey-core', 'quagga' ], filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/chair-survey-frontend.js' ), true );

        wp_localize_script( 'chair-survey-frontend', 'ChairSurveyConfig', [
            'restBase' => esc_url_raw( rest_url( 'chair-survey/v1' ) ),
            'nonce' => wp_create_nonce( 'wp_rest' )
        ] );
    }

    /* Enqueue admin assets for report page */
    public function enqueue_admin_assets( $hook ) {
        $screen = get_current_screen();
        // Only on our plugin admin page
        if ( $screen && $screen->id === 'toplevel_page_chair-survey' ) {
            $plugin_url = plugin_dir_url( __FILE__ );
            wp_enqueue_style( 'chair-survey-admin-style', $plugin_url . 'assets/css/chair-survey-style.css', [], filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/chair-survey-style.css' ) );
            wp_enqueue_script( 'chair-survey-admin', $plugin_url . 'assets/js/chair-survey-admin.js', [], filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/chair-survey-admin.js' ), true );
            wp_localize_script( 'chair-survey-admin', 'ChairSurveyAdmin', [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce' => wp_create_nonce( 'chair_survey_admin' )
            ] );
        }
    }

    /* Shortcode (frontend UI) */
    public function shortcode( $atts = [] ) {
        ob_start();
        ?>
        <div id="chair-survey-app" class="chair-survey-app">
            <header>
                <h3>Chair Survey Manager</h3>
            </header>

            <section id="scanner-section" class="scanner">
                <div>
                    <button id="start-scanner" class="button">Start Camera Scanner</button>
                    <button id="stop-scanner" class="button">Stop Camera</button>
                </div>
                <div class="scanner-ui">
                    <div id="scanner-video-wrapper">
                        <video id="scanner-video"
                            autoplay
                            playsinline
                            muted
                            style="width:100%;height:100%;object-fit:cover;">
                        </video></div>
                    <div id="scanner-overlay"></div>
                </div>

                <div class="manual-input">
                    <label>Or enter barcode manually:</label>
                    <input id="manual-barcode" type="text" placeholder="Scan or enter barcode" />
                    <button id="load-barcode" class="button">Load</button>
                </div>

                <div id="scan-feedback" class="scan-feedback" aria-live="polite"></div>
            </section>

            <section id="survey-section" class="survey-section" style="display:none;">
                <div class="meta">
                    <span id="chair-barcode-display"></span>
                    <span id="last-updated-display"></span>
                </div>

                <div id="surveyContainer"></div>

                <div class="actions">
                    <button id="save-survey" class="button">Save</button>
                    <button id="reset-survey" class="button">Reset</button>
                </div>

                <div id="save-feedback" class="save-feedback" aria-live="polite"></div>
            </section>
        </div>

        <!-- Inline scanner modal used by "Scan Barcode" button inside Survey -->
        <div id="barcodeScannerModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.7);z-index:99999;padding:40px;">
            <div style="background:#fff;padding:20px;border-radius:8px;max-width:700px;margin:auto;position:relative;">
                <h3>Scan Barcode</h3>
                <div style="width:100%;max-height:480px;overflow:hidden;"> 
                    <video id="barcodeScannerVideo"
                        autoplay
                        playsinline
                        muted
                        style="width:100%;height:auto;object-fit:cover;">
                    </video>
                </div>
                <div style="margin-top:8px;">
                    <button id="closeScanner" class="button">Close</button>
                </div>
            </div>
        </div>

        <?php
        return ob_get_clean();
    }

    /* Admin menu & page */
    public function admin_menu() {
        add_menu_page(
            'Chair Survey', 'Chair Survey', 'manage_options',
            'chair-survey', [ $this, 'admin_page_reports' ],
            'dashicons-clipboard', 26
        );
    }

    public function admin_page_reports() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        // Handle CSV export
        if ( isset( $_GET['action'] ) && $_GET['action'] === 'export_csv' ) {
            if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'chair_survey_export' ) ) {
                wp_die( 'Permission denied' );
            }

            $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY updated_at DESC", ARRAY_A );
            header( 'Content-Type: text/csv; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename=chair-survey-export-' . date( 'Ymd-His' ) . '.csv' );
            $output = fopen( 'php://output', 'w' );
            fputcsv( $output, [ 'barcode', 'status', 'updated_at', 'json' ] );
            if ( $rows ) {
                foreach ( $rows as $row ) {
                    $data = json_decode( $row['data'], true );
                    $status = $data['status'] ?? '';
                    fputcsv( $output, [ $row['barcode'], $status, $row['updated_at'], json_encode( $data ) ] );
                }
            }
            fclose( $output );
            exit;
        }

        $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY updated_at DESC", ARRAY_A );

        echo '<div class="wrap">';
        echo '<h1>Chair Survey Reports</h1>';
        $export_url = wp_nonce_url( add_query_arg( 'action', 'export_csv' ), 'chair_survey_export' );
        echo '<p><a class="button" href="' . esc_url( $export_url ) . '">Export CSV</a></p>';

        echo '<table class="widefat fixed striped">';
        echo '<thead>
                <tr>
                    <th>Barcode</th>
                    <th>Status</th>
                    <th>Photo</th>
                    <th>Last Updated</th>
                    <th>Actions</th>
                </tr>
              </thead><tbody>';

        if ( ! $rows ) {
            echo '<tr><td colspan="5">No survey results found.</td></tr>';
        } else {
            foreach ( $rows as $row ) {
                $data = json_decode( $row['data'], true );
                $status = isset( $data['status'] ) ? esc_html( $data['status'] ) : '<em>Unknown</em>';
                $barcode = esc_html( $row['barcode'] );
                $updated = esc_html( $row['updated_at'] );

                // thumbnail from first URL in damage_image (if present)
                $thumb = '';
                if ( ! empty( $data['damage_image'] ) && is_array( $data['damage_image'] ) ) {
                    $first = $data['damage_image'][0];
                    $thumb_url = esc_url( $first );
                    $thumb = "<img src='{$thumb_url}' style='max-width:100px;height:auto;border-radius:4px;' />";
                }

                $json_attr = esc_attr( wp_json_encode( $data ) );

                echo "<tr>
                        <td>{$barcode}</td>
                        <td>{$status}</td>
                        <td>{$thumb}</td>
                        <td>{$updated}</td>
                        <td>
                            <button class='button view-json' data-json='{$json_attr}'>View</button>
                        </td>
                      </tr>";
            }
        }

        echo '</tbody></table>';
        echo '</div>';

        // modal markup + inline script
        echo '
        <div id="jsonModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.6);padding:60px;z-index:9999;">
            <div style="background:#fff;padding:20px;max-width:900px;margin:auto;position:relative;border-radius:8px;">
                <h2>Survey Data</h2>
                <pre id="jsonContent" style="white-space:pre-wrap;background:#f7f7f7;padding:15px;border-radius:5px;max-height:60vh;overflow:auto;"></pre>
                <button id="jsonClose" class="button">Close</button>
            </div>
        </div>

        <script>
            document.addEventListener("DOMContentLoaded", function() {
                document.querySelectorAll(".view-json").forEach(btn => {
                    btn.addEventListener("click", function() {
                        let json = JSON.parse(this.dataset.json);
                        document.getElementById("jsonContent").textContent = JSON.stringify(json, null, 2);
                        document.getElementById("jsonModal").style.display = "block";
                    });
                });
                document.getElementById("jsonClose").addEventListener("click", function(){
                    document.getElementById("jsonModal").style.display = "none";
                });
            });
        </script>';
    }
}

new Chair_Survey_Manager();

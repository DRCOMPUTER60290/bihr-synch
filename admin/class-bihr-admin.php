<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/modules/trait-admin-orders.php';
require_once __DIR__ . '/modules/trait-admin-schedules.php';
require_once __DIR__ . '/modules/trait-admin-settings.php';
require_once __DIR__ . '/modules/trait-admin-products.php';
require_once __DIR__ . '/modules/trait-admin-catalogs.php';
require_once __DIR__ . '/modules/trait-admin-images.php';
require_once __DIR__ . '/modules/trait-admin-queue.php';
require_once __DIR__ . '/modules/trait-admin-import.php';
require_once __DIR__ . '/modules/trait-admin-vehicles.php';

class BihrWI_Admin {
    use BihrWI_Admin_Orders;
    use BihrWI_Admin_Schedules;
    use BihrWI_Admin_Settings;
    use BihrWI_Admin_Products;
    use BihrWI_Admin_Catalogs;
    use BihrWI_Admin_Images;
    use BihrWI_Admin_Queue;
    use BihrWI_Admin_Import;
    use BihrWI_Admin_Vehicles;

    protected $logger;
    protected $api_client;
    protected $product_sync;
    protected $category_translator;

    public function __construct( $worker = false ) {
        $this->logger               = new BihrWI_Logger();
        $this->api_client           = new BihrWI_API_Client( $this->logger );
        $this->product_sync         = new BihrWI_Product_Sync( $this->logger );
        $this->category_translator  = new BihrWI_Category_Translator( $this->logger );
        if ( $worker ) {
            return;
        }
        new BihrWI_Admin_Category_Ajax( $this->category_translator );

        add_action( 'admin_menu', array( $this, 'register_menus' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

        // Handlers des formulaires
        add_action( 'admin_post_bihrwi_authenticate', array( $this, 'handle_authenticate' ) );
        add_action( 'admin_post_bihrwi_clear_logs', array( $this, 'handle_clear_logs' ) );
        add_action( 'admin_post_bihrwi_spawn_cron', array( $this, 'handle_spawn_cron' ) );
        add_action( 'admin_post_bihrwi_start_prices_generation', array( $this, 'handle_start_prices_generation' ) );
        add_action( 'admin_post_bihrwi_import_product', array( $this, 'handle_import_product' ) );
        add_action( 'admin_post_bihrwi_merge_catalogs', array( $this, 'handle_merge_catalogs' ) );
		add_action( 'admin_post_bihrwi_check_prices_now', array( $this, 'handle_check_prices_now' ) );
		add_action( 'admin_post_bihrwi_reset_data', array( $this, 'handle_reset_data' ) );
		add_action( 'admin_post_bihrwi_download_all_catalogs', array( $this, 'handle_download_all_catalogs' ) );
        add_action( 'admin_post_bihrwi_import_vehicles', array( $this, 'handle_import_vehicles' ) );
        if ( function_exists('bwi_fs') && bwi_fs()->is__premium_only() ) {
            add_action( 'admin_post_bihrwi_import_compatibility', array( $this, 'handle_import_compatibility' ) );
            add_action( 'admin_post_bihrwi_import_all_compatibility', array( $this, 'handle_import_all_compatibility' ) );
        }
        add_action( 'admin_post_bihrwi_save_cat_whitelist', array( $this, 'handle_save_cat_whitelist' ) );
        add_action( 'admin_post_bihrwi_save_prices_schedule', array( $this, 'handle_save_prices_schedule' ) );
        add_action( 'admin_post_bihrwi_run_prices_cron_now', array( $this, 'handle_run_prices_cron_now' ) );
        // Import massif en tâche de fond (type "WP-CLI" mais lancé depuis l'admin)
        add_action( 'admin_post_bihrwi_start_mass_import', array( $this, 'handle_start_mass_import' ) );

        // Handlers AJAX
        add_action( 'wp_ajax_bihrwi_download_all_catalogs_ajax', array( $this, 'ajax_download_all_catalogs' ) );
        add_action( 'wp_ajax_bihrwi_start_catalog_download', array( $this, 'ajax_start_catalog_download' ) );
        add_action( 'wp_ajax_bihrwi_check_catalog_download_status', array( $this, 'ajax_check_catalog_download_status' ) );
        add_action( 'wp_ajax_bihrwi_merge_catalogs_ajax', array( $this, 'ajax_merge_catalogs' ) );
        add_action( 'wp_ajax_bihrwi_import_single_product', array( $this, 'ajax_import_single_product' ) );
        add_action( 'wp_ajax_bihrwi_import_products_batch', array( $this, 'ajax_import_products_batch' ) );
        add_action( 'wp_ajax_bihrwi_download_pending_images', array( $this, 'ajax_download_pending_images' ) );
        add_action( 'wp_ajax_bihrwi_count_pending_images', array( $this, 'ajax_count_pending_images' ) );
        add_action( 'wp_ajax_bihrwi_stop_mass_import', array( $this, 'ajax_stop_mass_import' ) );
        add_action( 'wp_ajax_bihrwi_kill_cli_import', array( $this, 'ajax_kill_cli_import' ) );
        add_action( 'wp_ajax_bihrwi_start_image_download_bg', array( $this, 'ajax_start_image_download_bg' ) );
        add_action( 'wp_ajax_bihrwi_stop_image_download_bg',  array( $this, 'ajax_stop_image_download_bg' ) );
        add_action( 'wp_ajax_bihrwi_image_download_status',   array( $this, 'ajax_image_download_status' ) );
        add_action( 'wp_ajax_bihr_refresh_stock', array( $this, 'ajax_refresh_stock' ) );
        add_action( 'wp_ajax_bihrwi_import_vehicles', array( $this, 'ajax_import_vehicles' ) );
        if ( function_exists('bwi_fs') && bwi_fs()->is__premium_only() ) {
            add_action( 'wp_ajax_bihrwi_import_compatibility', array( $this, 'ajax_import_compatibility' ) );
            add_action( 'wp_ajax_bihrwi_import_all_compatibility', array( $this, 'ajax_import_all_compatibility' ) );
            add_action( 'wp_ajax_bihrwi_create_compatibility_tables', array( $this, 'ajax_create_compatibility_tables' ) );
            add_action( 'wp_ajax_bihrwi_import_vehicles_async', array( $this, 'ajax_import_vehicles_async' ) );
            add_action( 'wp_ajax_bihrwi_clear_compatibility', array( $this, 'ajax_clear_compatibility' ) );
            add_action( 'wp_ajax_bihrwi_upload_vehicles_zip', array( $this, 'ajax_upload_vehicles_zip' ) );
            add_action( 'wp_ajax_bihrwi_upload_links_zip', array( $this, 'ajax_upload_links_zip' ) );
            add_action( 'wp_ajax_bihrwi_upload_new_catalog_zip', array( $this, 'ajax_upload_new_catalog_zip' ) );
            add_action( 'wp_ajax_bihrwi_scan_catalog_folder', array( $this, 'ajax_scan_catalog_folder' ) );
            add_action( 'wp_ajax_bihrwi_import_new_catalog_vehicles', array( $this, 'ajax_import_new_catalog_vehicles' ) );
            add_action( 'wp_ajax_bihrwi_import_new_catalog_links', array( $this, 'ajax_import_new_catalog_links' ) );
        }
        add_action( 'wp_ajax_bihrwi_get_order_data', array( $this, 'ajax_get_order_data' ) );
        add_action( 'wp_ajax_bihr_toggle_beginner_mode', array( $this, 'ajax_toggle_beginner_mode' ) );

        // Handlers pour recalcul catégories depuis cat-ref-full
        add_action( 'wp_ajax_bihr_rebuild_cat_levels', array( $this, 'ajax_rebuild_cat_levels' ) );
        add_action( 'wp_ajax_bihr_get_cat_children', array( $this, 'ajax_get_cat_children' ) );
        add_action( 'wp_ajax_bihr_get_all_filtered_ids', array( $this, 'ajax_get_all_filtered_ids' ) );
        add_action( 'wp_ajax_bihr_test_openai_key', array( $this, 'ajax_test_openai_key' ) );

        // Handlers traduction catégories — délégués à BihrWI_Admin_Category_Ajax (instancié ci-dessus)

        // Handlers pour synchronisation automatique des stocks
        add_action( 'admin_post_bihrwi_save_stock_sync_settings', array( $this, 'handle_save_stock_sync_settings' ) );
        add_action( 'wp_ajax_bihrwi_manual_stock_sync', array( $this, 'ajax_manual_stock_sync' ) );
        add_action( 'wp_ajax_bihrwi_browser_start_import', array( $this, 'ajax_browser_start_import' ) );
        add_action( 'wp_ajax_bihrwi_browser_import_chunk', array( $this, 'ajax_browser_import_chunk' ) );
        add_action( 'wp_ajax_bihrwi_browser_queue_status', array( $this, 'ajax_browser_queue_status' ) );
        add_action( 'wp_ajax_bihrwi_browser_clear_queue', array( $this, 'ajax_browser_clear_queue' ) );
        add_action( 'wp_ajax_bihrwi_deduplicate_products', array( $this, 'ajax_deduplicate_products' ) );

        // WP-Cron hooks pour synchronisation automatique
        // Initialiser le WP-Cron si activé
        add_action( 'init', array( $this, 'setup_stock_sync_cron' ) );
        add_action( 'init', array( $this, 'setup_prices_schedule_cron' ) );


    }

	/**
	 * Charge les assets CSS et JS pour l'admin
	 */
	public function enqueue_admin_assets( $hook ) {
		// Charge uniquement sur les pages du plugin
		if ( strpos( $hook, 'bihrwi' ) === false && strpos( $hook, 'bihr' ) === false ) {
			return;
		}

		wp_enqueue_style(
			'bihr-admin-css',
			BIHRWI_PLUGIN_URL . 'admin/css/bihr-admin.css',
			array(),
			filemtime( BIHRWI_PLUGIN_DIR . 'admin/css/bihr-admin.css' )
		);

		wp_enqueue_script(
			'bihr-progress-js',
			BIHRWI_PLUGIN_URL . 'admin/js/bihr-progress.js',
			array( 'jquery' ),
			filemtime( BIHRWI_PLUGIN_DIR . 'admin/js/bihr-progress.js' ),
			true
		);

        add_filter( 'admin_body_class', static function( $classes ) {
            return $classes . ' bihr-workspace ';
        } );
        if ( 'bihr-dashboard' === ( $_GET['page'] ?? '' ) ) {
            wp_enqueue_script( 'bihr-workflow', BIHRWI_PLUGIN_URL . 'admin/js/workflow.js', array(), BIHRWI_VERSION, true );
        }
        wp_enqueue_style( 'bihr-tasks', BIHRWI_PLUGIN_URL . 'admin/css/tasks.css', array( 'bihr-admin-css' ), BIHRWI_VERSION );
        wp_enqueue_script( 'bihr-tasks', BIHRWI_PLUGIN_URL . 'admin/js/tasks.js', array( 'bihr-progress-js' ), BIHRWI_VERSION, true );

		wp_localize_script(
			'bihr-progress-js',
			'bihrProgressData',
			array(
				'nonce'          => wp_create_nonce( 'bihrwi_ajax_nonce' ),
				'ajaxurl'        => admin_url( 'admin-ajax.php' ),
			)
		);

		// Charger le JS des filtres dépendants uniquement sur la page bihr-products
		$current_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_products_page = ( $current_screen && 'bihr-products' === $current_screen->id ) ||
		                    ( isset( $_GET['page'] ) && 'bihr-products' === wp_unslash( $_GET['page'] ) );

		if ( $is_products_page ) {
			wp_enqueue_script(
				'bihr-category-filters-ajax',
				BIHRWI_PLUGIN_URL . 'assets/admin/category-filters-ajax.js',
				array( 'jquery' ),
				BIHRWI_VERSION,
				true
			);

			wp_localize_script(
				'bihr-category-filters-ajax',
				'bihrCategoryFiltersData',
				array(
					'nonce'   => wp_create_nonce( 'bihrwi_ajax_nonce' ),
					'ajaxurl' => admin_url( 'admin-ajax.php' ),
				)
			);
		}
	}

    public function register_menus() {
        // Menu principal avec dashboard
        add_menu_page(
            __( 'BIHR WooCommerce', 'bihr-synch' ),
            __( 'BIHR', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-dashboard',
            array( $this, 'render_dashboard_page' ),
            'dashicons-cart',
            56
        );

        // Dashboard (page d'accueil)
        add_submenu_page(
            'bihr-dashboard',
            __( 'Dashboard BIHR', 'bihr-synch' ),
            __( '🏠 Accueil', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-dashboard',
            array( $this, 'render_dashboard_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Authentification Bihr', 'bihr-synch' ),
            __( '🔐 Authentification', 'bihr-synch' ),
            'manage_options',
            'bihr-auth',
            array( $this, 'render_auth_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Logs Bihr', 'bihr-synch' ),
            __( '📊 Logs', 'bihr-synch' ),
            'manage_options',
            'bihr-logs',
            array( $this, 'render_logs_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Catégories traduites', 'bihr-synch' ),
            __( '🏷️ Catégories FR', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-categories-fr',
            array( $this, 'render_categories_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Produits Bihr', 'bihr-synch' ),
            __( '📦 Produits BIHR', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-products',
            array( $this, 'render_products_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Paramètres Commandes', 'bihr-synch' ),
            __( '🛒 Commandes', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-orders',
            array( $this, 'render_orders_settings_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Gestion des marges', 'bihr-synch' ),
            __( '💰 Marges', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-margins',
            array( $this, 'render_margins_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Produits Importés', 'bihr-synch' ),
            __( '✅ Produits Importés', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-imported-products',
            array( $this, 'render_imported_products_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Compatibilité Véhicules', 'bihr-synch' ),
            __( '🚗 Compatibilité', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-compatibility',
            array( $this, 'render_compatibility_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Synchronisation SKU (Compatibilité)', 'bihr-synch' ),
            __( '🔄 Synchro SKU', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-sku-sync-compat',
            array( $this, 'render_sku_sync_compat_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Aide & Tutoriels', 'bihr-synch' ),
            __( '📚 Aide', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-help',
            array( $this, 'render_help_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Tutoriel Complet', 'bihr-synch' ),
            __( '📖 Tuto', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-tutorial',
            array( $this, 'render_tutorial_page' )
        );

        add_submenu_page(
            'bihr-dashboard',
            __( 'Diagnostic WP‑Cron', 'bihr-synch' ),
            __( '⚙️ WP‑Cron', 'bihr-synch' ),
            'manage_woocommerce',
            'bihr-wpcron',
            array( $this, 'render_wpcron_diagnostic_page' )
        );
    }

    public function render_dashboard_page() {
        include BIHRWI_PLUGIN_DIR . 'admin/views/dashboard-page.php';
    }

    public function render_auth_page() {
        $username   = get_option( 'bihrwi_username', '' );
        $password   = bihrwi_decrypt_credential( get_option( 'bihrwi_password', '' ) );
        $openai_key = bihrwi_decrypt_credential( get_option( 'bihrwi_openai_key', '' ) );
        $last_token = get_transient( 'bihrwi_api_token' );

        include BIHRWI_PLUGIN_DIR . 'admin/views/auth-page.php';
    }

    public function render_sku_sync_compat_page() {
        // Blocage premium
        if ( ! bwi_fs()->can_use_premium_code() ) {
            echo '<div class="notice notice-error"><p>Cette page est réservée à la version Pro. <a href="' . esc_url( bwi_fs()->get_upgrade_url() ) . '" target="_blank">Passer à la version Pro</a></p></div>';
            return;
        }
        if ( function_exists('bwi_fs') && bwi_fs()->is__premium_only() ) {
            include BIHRWI_PLUGIN_DIR . 'admin/views/sku-sync-compatibility-page.php';
        }
    }

    /**
     * Affiche la page de diagnostic WP‑Cron
     */
    public function render_help_page() {
        include BIHRWI_PLUGIN_DIR . 'admin/views/help-page.php';
    }

    public function render_tutorial_page() {
        include BIHRWI_PLUGIN_DIR . 'admin/views/tutorial-page.php';
    }

    public function render_wpcron_diagnostic_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }
        // Blocage premium
        if ( ! bwi_fs()->can_use_premium_code() ) {
            echo '<div class="notice notice-error"><p>Cette page est réservée à la version Pro. <a href="' . esc_url( bwi_fs()->get_upgrade_url() ) . '" target="_blank">Passer à la version Pro</a></p></div>';
            return;
        }
        include BIHRWI_PLUGIN_DIR . 'admin/views/wpcron-diagnostic.php';
    }

    public function render_logs_page() {
        $log_contents = $this->logger->get_log_contents();

        // Si une tâche WP-Cron Prices est due, tenter de la déclencher immédiatement
        $due = wp_next_scheduled( 'bihrwi_auto_prices_generation' );
        if ( $due && time() >= $due ) {
            $this->logger->log( 'Logs: tâche WP-Cron Prices due — tentative de déclenchement.' );
            if ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
                if ( function_exists( 'spawn_cron' ) ) {
                    spawn_cron();
                } else {
                    wp_remote_post( site_url( 'wp-cron.php' ), array( 'timeout' => 3 ) );
                }
            } else {
                $this->logger->log( 'Logs: WP-Cron désactivé (DISABLE_WP_CRON). Utilisez un cron serveur.' );
            }
        }
        include BIHRWI_PLUGIN_DIR . 'admin/views/logs-page.php';
    }

    public function render_products_page() {
        // Vérifier les permissions
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Vous n\'avez pas les permissions nécessaires pour accéder à cette page.', 'bihr-synch' ) );
        }

        // Vérifier le nonce si présent (filtres appliqués)
        if ( isset( $_GET['bihrwi_filter_nonce_field'] ) ) {
            if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['bihrwi_filter_nonce_field'] ) ), 'bihrwi_filter_nonce' ) ) {
                wp_die( esc_html__( 'Erreur de sécurité. Veuillez réessayer.', 'bihr-synch' ) );
            }
        }

        global $wpdb;

        $current_page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $per_page     = 20;

        // Récupération des filtres existants
        $filter_search    = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
        $filter_stock     = isset( $_GET['stock_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['stock_filter'] ) ) : '';
        $filter_price_min = isset( $_GET['price_min'] ) ? sanitize_text_field( wp_unslash( $_GET['price_min'] ) ) : '';
        $filter_price_max = isset( $_GET['price_max'] ) ? sanitize_text_field( wp_unslash( $_GET['price_max'] ) ) : '';
        $filter_category  = isset( $_GET['category_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['category_filter'] ) ) : '';
        $sort_by          = isset( $_GET['sort_by'] ) ? sanitize_text_field( wp_unslash( $_GET['sort_by'] ) ) : '';

        // Nouveaux filtres hiérarchiques basés sur les colonnes cat_l1 / cat_l2 / cat_l3 de wp_bihr_products.
        $filter_cat_l1 = isset( $_GET['cat_l1'] ) ? sanitize_text_field( wp_unslash( $_GET['cat_l1'] ) ) : '';
        $filter_cat_l2 = isset( $_GET['cat_l2'] ) ? sanitize_text_field( wp_unslash( $_GET['cat_l2'] ) ) : '';
        $filter_cat_l3 = isset( $_GET['cat_l3'] ) ? sanitize_text_field( wp_unslash( $_GET['cat_l3'] ) ) : '';
        $filter_cat_l2_not = isset( $_GET['cat_l2_not'] ) ? sanitize_text_field( wp_unslash( $_GET['cat_l2_not'] ) ) : '';

        // Calculer d'abord le total pour pouvoir borner la pagination (évite les pages vides)
        $total                  = $this->product_sync->get_products_count( $filter_search, $filter_stock, $filter_price_min, $filter_price_max, $filter_category, $filter_cat_l1, $filter_cat_l2, $filter_cat_l3, $filter_cat_l2_not );
        $debug_count_last_query = $wpdb->last_query;
        $debug_count_last_error = $wpdb->last_error;
        $total_pages            = max( 1, (int) ceil( $total / $per_page ) );

        // Si on demande une page au-delà du total, revenir à la dernière page valide
        if ( $current_page > $total_pages ) {
            $current_page = $total_pages;
        }

        $products                  = $this->product_sync->get_products( $current_page, $per_page, $filter_search, $filter_stock, $filter_price_min, $filter_price_max, $filter_category, $sort_by, $filter_cat_l1, $filter_cat_l2, $filter_cat_l3, $filter_cat_l2_not );
        $debug_products_last_query = $wpdb->last_query;
        $debug_products_last_error = $wpdb->last_error;

        // Récupérer la liste des catégories disponibles pour le dropdown (catégories Bihr internes)
        $available_categories = $this->product_sync->get_distinct_categories();

        // Listes pour les filtres de niveaux CategoryPath (cat_l1 / cat_l2 / cat_l3).
        $available_cat_l1 = $this->product_sync->get_distinct_cat_level1();
        $available_cat_l2 = ! empty( $filter_cat_l1 ) ? $this->product_sync->get_distinct_cat_level2( $filter_cat_l1 ) : array();
        $available_cat_l3 = ( ! empty( $filter_cat_l1 ) && ! empty( $filter_cat_l2 ) ) ? $this->product_sync->get_distinct_cat_level3( $filter_cat_l1, $filter_cat_l2 ) : array();

        // Debug optionnel (affiché dans la vue uniquement si demandé)
        $bihrwi_debug = isset( $_GET['bihrwi_debug'] ) ? (int) $_GET['bihrwi_debug'] : 0;

        // On transmet à la vue si l'utilisateur a accès aux fonctionnalités Pro (licence active ou essai)
        $is_premium = bwi_fs()->can_use_premium_code();

        // Whitelist des catégories autorisées à l'import
        $cat_l1_whitelist = get_option( 'bihrwi_cat_l1_whitelist', array() );
        if ( ! is_array( $cat_l1_whitelist ) ) {
            $cat_l1_whitelist = array();
        }

        // Passer cat_l2_not à la vue pour conserver l'état du preset actif
        $filter_cat_l2_not = isset( $filter_cat_l2_not ) ? $filter_cat_l2_not : '';

        include BIHRWI_PLUGIN_DIR . 'admin/views/products-page.php';
    }

    public function render_imported_products_page() {
        // Blocage premium
        if ( ! bwi_fs()->can_use_premium_code() ) {
            echo '<div class="notice notice-error"><p>Cette page est réservée à la version Pro. <a href="' . esc_url( bwi_fs()->get_upgrade_url() ) . '" target="_blank">Passer à la version Pro</a></p></div>';
            return;
        }
        // Blocage premium
        if ( ! bwi_fs()->can_use_premium_code() ) {
            echo '<div class="notice notice-error"><p>Cette page est réservée à la version Pro. <a href="' . esc_url( bwi_fs()->get_upgrade_url() ) . '" target="_blank">Passer à la version Pro</a></p></div>';
            return;
        }
        include BIHRWI_PLUGIN_DIR . 'admin/views/imported-products-page.php';
    }

    public function render_compatibility_page() {
        include BIHRWI_PLUGIN_DIR . 'admin/views/compatibility-page.php';
    }

    // =========================================================================
    // TRADUCTION DES CATÉGORIES
    // =========================================================================

    /**
     * Page admin : liste des traductions BIHR → Français
     */
    public function render_categories_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Accès non autorisé.', 'bihr-synch' ) );
        }
        include BIHRWI_PLUGIN_DIR . 'admin/views/categories-page.php';
    }


}

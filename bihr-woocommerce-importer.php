<?php
/**
 * Plugin Name: bihr Synch
 * Description: Import des catalogues Bihr (Prix, Images, Attributs, Stocks) et création de produits dans votre boutique en ligne.
 * Author: DrComputer60290 - Albert Benjamin
 * Author URI: https://drcomputer60290.fr
 * Version: 3.0.0
 * Text Domain: bihr-synch
 * Domain Path: /languages
 * License: GPLv2 or later
 *
 * Développé par: DrComputer60290
 * Entreprise: DrComputer60290
 * Représentant: M. Albert Benjamin
 * Adresse: 81 rue René Cassin, 60290 Laigneville, France
 * Email: webmaster@drcomputer60290.fr
 * Téléphone: 07 86 99 08 35
 * Site web: https://drcomputer60290.fr
 *
 * Co-éditeur IA: Claude Sonnet 4.6 (Anthropic) — assistance à la conception et au développement
 */

// Sécurité de base
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Charger la config sensible si elle existe (config.php doit être .gitignoré)
$config_file = dirname( __FILE__ ) . '/config.php';
if ( file_exists( $config_file ) ) {
    require_once $config_file;
}

if ( ! defined( 'BIHRWI_FREEMIUS_GATEKEEPER' ) ) {
    define( 'BIHRWI_FREEMIUS_GATEKEEPER', '' );
}

if ( ! function_exists( 'bwi_fs' ) ) {
    // Create a helper function for easy SDK access.
    function bwi_fs() {
        global $bwi_fs;

        if ( ! isset( $bwi_fs ) ) {
            // Include Freemius SDK.
            require_once dirname( __FILE__ ) . '/freemius/start.php';

            $bwi_fs = fs_dynamic_init( array(
                'id'                  => '22615',
                'slug'                => 'bihr-synch',
                'type'                => 'plugin',
                'public_key'          => 'pk_9339663c54962dd345ba8f2dfd5bd',
                'is_premium'          => true,
                'premium_suffix'      => 'Professional',
                'has_premium_version' => true,
                'has_addons'          => false,
                'has_paid_plans'      => true,
                'wp_org_gatekeeper'   => BIHRWI_FREEMIUS_GATEKEEPER,
                'trial'               => array(
                    'days'               => 7,
                    'is_require_payment' => false,
                ),
                'menu'                => array(
                    'slug'           => 'bihr-dashboard',
                    'support'        => true,
                ),
            ) );
        }

        return $bwi_fs;
    }

    // Init Freemius.
    bwi_fs();
    // Signal that SDK was initiated.
    do_action( 'bwi_fs_loaded' );
}
// Constantes
define( 'BIHRWI_VERSION', '3.0.0' );
define( 'BIHRWI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BIHRWI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Une installation peut placer ses journaux hors de la racine publique.
if ( ! defined( 'BIHRWI_LOG_DIR' ) ) {
    define( 'BIHRWI_LOG_DIR', WP_CONTENT_DIR . '/uploads/bihr-import' );
}
$bihr_log_id = get_option( 'bihrwi_log_id' );
if ( ! $bihr_log_id ) {
    add_option( 'bihrwi_log_id', bin2hex( random_bytes( 20 ) ), '', true );
    $bihr_log_id = get_option( 'bihrwi_log_id' );
}
define( 'BIHRWI_LOG_FILE', BIHRWI_LOG_DIR . '/bihr-' . $bihr_log_id . '.log' );
unset( $bihr_log_id );
define( 'BIHRWI_IMAGE_BASE_URL', 'https://api.mybihr.com' );
define( 'BIHRWI_BATCH_SIZE', 50 );
define( 'BIHRWI_MAX_BATCH_SIZE', 100 );
define( 'BIHRWI_API_POLL_INTERVAL_SECONDS', 5 );
define( 'BIHRWI_MAX_CATALOG_ATTEMPTS', 120 );
define( 'BIHRWI_TOKEN_CACHE_MINUTES', 25 );

// Autoloader via Composer (si disponible) ou fallback manuel
if ( file_exists( BIHRWI_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
    require_once BIHRWI_PLUGIN_DIR . 'vendor/autoload.php';
}

// Charger les classes legacy (includes/) pour compatibilité ascendante
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-logger.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-api-client.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-ai-enrichment.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-product-sync.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-order-sync.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-vehicle-compatibility.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-vehicle-filter.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-product-filter.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-category-path.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-category-filters.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-category-translator.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-product-validator.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-rate-limiter.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-csv-parser.php';
require_once BIHRWI_PLUGIN_DIR . 'admin/class-bihr-admin-category-ajax.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-connection.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-stock-schedule.php';
require_once BIHRWI_PLUGIN_DIR . 'admin/class-bihr-admin.php';
require_once BIHRWI_PLUGIN_DIR . 'admin/class-bihr-setup.php';
BihrWI_Setup::register();
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-image-queue.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-tasks.php';
BihrWI_Tasks::register();
require_once __DIR__ . '/includes/class-bihr-workflow.php';
BihrWI_Workflow::register();
if ( is_admin() ) {
    require_once __DIR__ . '/admin/class-bihr-console.php';
    BihrWI_Console::register();
}
require_once BIHRWI_PLUGIN_DIR . 'admin/class-bihr-tools.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-rest-controller.php';
require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-schema.php';

// Charger les alias de compatibilité des namespaces
if ( file_exists( BIHRWI_PLUGIN_DIR . 'src/class-alias-loader.php' ) ) {
    require_once BIHRWI_PLUGIN_DIR . 'src/class-alias-loader.php';
}

// Enregistrement des commandes WP-CLI (import massif en ligne de commande)
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once BIHRWI_PLUGIN_DIR . 'includes/class-bihr-cli.php';
    WP_CLI::add_command( 'bihr', 'BihrWI_CLI_Commands' );
}

// Activation : création table + dossier logs
register_activation_hook( __FILE__, 'bihrwi_activate_plugin' );

function bihrwi_activate_plugin() {
    // Dossier logs
    $log_dir = WP_CONTENT_DIR . '/uploads/bihr-import';
    if ( ! file_exists( $log_dir ) ) {
        wp_mkdir_p( $log_dir );
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    WP_Filesystem();
    global $wp_filesystem;

    // Protéger le dossier contre l'accès web direct et l'exécution PHP
    if ( ! $wp_filesystem->exists( $log_dir . '/.htaccess' ) ) {
        $wp_filesystem->put_contents( $log_dir . '/.htaccess', "deny from all\n" );
    }
    if ( ! $wp_filesystem->exists( $log_dir . '/index.php' ) ) {
        $wp_filesystem->put_contents( $log_dir . '/index.php', '<?php // Silence is golden.' );
    }

    // Exécuter les migrations de schéma
    BihrWI_Schema::init();
}

// Charge les traductions du domaine bihr-synch
add_action( 'plugins_loaded', function() {
    load_plugin_textdomain( 'bihr-synch', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}, 0 );

// Ajoute un intervalle "tous les 5 minutes" pour WP-Cron
add_filter( 'cron_schedules', function( $schedules ) {
    if ( ! isset( $schedules['five_minutes'] ) ) {
        $schedules['five_minutes'] = array(
            'interval' => 300,
            'display'  => __( 'Every 5 Minutes', 'bihr-synch' ),
        );
    }

    // Ajoute un intervalle hebdomadaire si absent (WordPress ne le fournit pas par défaut)
    if ( ! isset( $schedules['weekly'] ) ) {
        $schedules['weekly'] = array(
            'interval' => 604800, // 7 jours
            'display'  => __( 'Every Week', 'bihr-synch' ),
        );
    }

    if ( ! isset( $schedules['biweekly'] ) ) {
        $schedules['biweekly'] = array(
            'interval' => 1209600, // 14 jours
            'display'  => __( 'Every 2 Weeks', 'bihr-synch' ),
        );
    }
    return $schedules;
} );

// Hook cron pour vérifier l'état du catalog Prices
add_action( 'bihrwi_check_prices_catalog_event', function() {
    $key = 'bihrwi_lock_prices';
    $token = BihrWI_Tasks::acquire( $key );
    if ( ! $token ) {
        BihrWI_Tasks::later( 'bihrwi_check_prices_catalog_event', 300 );
        return;
    }
    try {
        bihrwi_check_prices_catalog();
    } finally {
        BihrWI_Tasks::release( $key, $token );
    }
} );

/**
 * Vérifie en tâche de fond (CRON) si le catalog Prices est prêt,
 * et télécharge le fichier dès que le status passe à DONE.
 */
function bihrwi_check_prices_catalog() {
    $logger = new BihrWI_Logger();
    $api    = new BihrWI_API_Client( $logger );

    $status_data = get_option( 'bihrwi_prices_generation', array() );

    // Si aucun ticket à surveiller, on ne fait rien
    if ( empty( $status_data['ticket_id'] ) ) {
        return;
    }

    try {
        $ticket_id = $status_data['ticket_id'];

        $logger->log( 'CRON: Vérification du status du catalog Prices pour ticket_id=' . $ticket_id );

        // Compter le nombre de tentatives pour éviter une boucle infinie
        $attempts = isset( $status_data['attempts'] ) ? intval( $status_data['attempts'] ) : 0;
        $attempts++;
        
        // Si plus de 24 tentatives (2 heures), abandonner
        if ( $attempts > 24 ) {
            $logger->log( 'CRON: Prices - Abandon après 24 tentatives (2 heures).' );
            delete_option( 'bihrwi_prices_generation' );
            return;
        }

        // Même une erreur réseau consomme une tentative et conserve une reprise.
        $status_data['attempts'] = $attempts;
        update_option( 'bihrwi_prices_generation', $status_data );
        BihrWI_Tasks::later( 'bihrwi_check_prices_catalog_event', 300 );
        $status_response = $api->get_catalog_status( $ticket_id );
        if ( empty( $status_response['status'] ) ) {
            $logger->log( 'CRON: Réponse status invalide pour Prices.' );
            return;
        }

        $status = strtoupper( $status_response['status'] );

        // On mémorise le dernier statut et la dernière vérification pour l'affichage dans l'admin
        $status_data['last_status']  = $status;
        $status_data['last_checked'] = current_time( 'mysql' );
        $status_data['attempts']     = $attempts;
        update_option( 'bihrwi_prices_generation', $status_data );

        // Toujours en traitement côté Bihr
        if ( $status === 'PROCESSING' ) {
            $logger->log( 'CRON: Prices toujours en PROCESSING, on réessaiera plus tard.' );
            
            // Replanifier une nouvelle vérification dans 5 minutes
            if ( ! wp_next_scheduled( 'bihrwi_check_prices_catalog_event' ) ) {
                wp_schedule_single_event( time() + 300, 'bihrwi_check_prices_catalog_event' );
                $logger->log( 'CRON: Nouvelle vérification planifiée dans 5 minutes.' );
            }
            
            return;
        }

        // Erreur de génération
        if ( $status === 'ERROR' ) {
            $error_msg = isset( $status_response['error'] ) ? $status_response['error'] : 'Erreur inconnue.';
            $logger->log( 'CRON: Prices en ERROR : ' . $error_msg );
            delete_option( 'bihrwi_prices_generation' );
            return;
        }

        // Fichier prêt
        if ( $status === 'DONE' && ! empty( $status_response['downloadId'] ) ) {
            $download_id = $status_response['downloadId'];
            $logger->log( 'CRON: Prices DONE, récupération du fichier avec DownloadId=' . $download_id );

            $file_path = $api->download_catalog_file( $download_id, 'prices' );

            if ( $file_path ) {
                $logger->log( 'CRON: Fichier Prices téléchargé : ' . $file_path );
                
                // Extraire le ZIP dans le dossier d'import
                $product_sync    = new BihrWI_Product_Sync( $logger );
                $extracted_count = $product_sync->extract_zip_to_import_dir( $file_path );
                
                if ( $extracted_count > 0 ) {
                    $logger->log( "CRON: Prices extrait avec succès - {$extracted_count} fichier(s) CSV." );

                    // Fusion automatique des catalogues après extraction
                    try {
                        $logger->log( 'CRON: Démarrage de la fusion automatique des catalogues…' );
                        $total_products = $product_sync->merge_catalogs_from_directory();

                        if ( $total_products > 0 ) {
                            $logger->log( "CRON: Fusion automatique réussie — {$total_products} produits consolidés." );
                        } else {
                            $logger->log( 'CRON: Fusion automatique — aucun produit consolidé (peut-être fichiers manquants).' );
                        }
                    } catch ( Exception $merge_e ) {
                        $logger->log( 'CRON: Exception lors de la fusion automatique: ' . $merge_e->getMessage() );
                    }
                } else {
                    $logger->log( 'CRON: Échec de l\'extraction du ZIP Prices.' );
                }
            } else {
                $logger->log( 'CRON: Échec du téléchargement du fichier Prices.' );
                return;
            }

            wp_clear_scheduled_hook( 'bihrwi_check_prices_catalog_event' );
            // Génération terminée, on nettoie
            delete_option( 'bihrwi_prices_generation' );
        }

    } catch ( Exception $e ) {
        $logger->log( 'CRON: Exception pendant la vérification Prices : ' . $e->getMessage() );
    }
}

/**
 * Migre automatiquement les credentials stockés en clair vers le format chiffré.
 */
add_action( 'plugins_loaded', 'bihrwi_migrate_credentials', 5 );
function bihrwi_migrate_credentials() {
    $options = array( 'bihrwi_password', 'bihrwi_openai_key' );
    foreach ( $options as $option ) {
        $value = get_option( $option, '' );
        if ( '' !== $value && 0 !== strpos( $value, 'enc:' ) ) {
            update_option( $option, bihrwi_encrypt_credential( $value ) );
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                error_log( '[BIHR] Migration automatique du credential ' . $option . ' vers le format chiffré.' );
            }
        }
    }
}

// Initialisation de la REST API
new BihrWI_REST_Controller();

// Vérification et mise à jour du schéma de base de données
add_action( 'plugins_loaded', array( 'BihrWI_Schema', 'init' ), 1 );

// Enregistrement des blocs Gutenberg
add_action( 'init', function() {
    $blocks = array(
        'vehicle-filter',
        'product-filter',
    );

    foreach ( $blocks as $block ) {
        $json = BIHRWI_PLUGIN_DIR . 'blocks/' . $block . '/block.json';
        if ( file_exists( $json ) ) {
            register_block_type( $json );
        }
    }
} );

// Initialisation de l'admin
add_action( 'plugins_loaded', function() {
    if ( is_admin() ) {
        new BihrWI_Admin();
        new BihrWI_Tools();
        // Filtres de catégories WooCommerce pour la page bihr-products.
        $bihr_category_filters = new BihrWI_Category_Filters();
        $bihr_category_filters->init();
    }

    // Initialisation de la synchronisation automatique des commandes
    if ( class_exists( 'WooCommerce' ) ) {
        $logger     = new BihrWI_Logger();
        $api_client = new BihrWI_API_Client( $logger );
        new BihrWI_Order_Sync( $logger, $api_client );
    }
    
    // Initialisation du filtre véhicule (frontend)
    if ( class_exists( 'WooCommerce' ) ) {
        new BihrWI_Vehicle_Filter();
        
        // Initialisation du filtre produit (frontend)
        new BihrWI_Product_Filter();
    }
} );




<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Product_Images {
    private $logger;
    private $table_name;

    public function __construct( BihrWI_Logger $logger ) {
        global $wpdb;
        $this->logger = $logger;
        $this->table_name = $wpdb->prefix . 'bihr_products';
    }


    /**
     * Télécharge les images en attente (_bihr_pending_image_url) par lot.
     * Retourne le nombre d'images restantes après traitement.
     */
    public function download_pending_images_batch( $limit = 20 ) {
        global $wpdb;
        @set_time_limit( 300 );

        // Requête directe SQL : évite get_posts() qui charge les objets post en mémoire
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url'
             LIMIT %d",
            $limit
        ) );

        foreach ( $post_ids as $post_id ) {
            $this->process_pending_image( (int) $post_id );
        }

        // COUNT direct : évite le get_posts(posts_per_page=-1) qui chargeait tous les IDs
        return (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url'"
        );
    }

    public function download_pending_images_parallel( $limit = 50, $concurrent = 5 ) {
        global $wpdb;
        @set_time_limit( 300 );

        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url'
             LIMIT %d",
            $limit
        ) );

        if ( empty( $post_ids ) ) {
            return 0;
        }

        // Charger toutes les URLs en attente en une seule requête postmeta
        $pending_map = array(); // post_id => image_url
        foreach ( $post_ids as $post_id ) {
            $post_id   = (int) $post_id;
            $image_url = get_post_meta( $post_id, '_bihr_pending_image_url', true );
            if ( empty( $image_url ) ) {
                delete_post_meta( $post_id, '_bihr_pending_image_url' );
                continue;
            }
            if ( ! preg_match( '#^https?://#i', $image_url ) ) {
                $image_url = rtrim( BIHRWI_IMAGE_BASE_URL, '/' ) . '/' . ltrim( $image_url, '/' );
            }
            $pending_map[ $post_id ] = $image_url;
        }

        // Batch pre-check : une seule requête pour toutes les URLs déjà téléchargées
        $existing_map = array(); // image_url => attachment_id
        if ( ! empty( $pending_map ) ) {
            $all_urls = array_unique( array_values( $pending_map ) );
            $ph       = implode( ',', array_fill( 0, count( $all_urls ), '%s' ) );
            $rows     = $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $wpdb->prepare(
                    "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                     WHERE meta_key = '_bihr_image_source' AND meta_value IN ({$ph})",
                    ...$all_urls
                ),
                ARRAY_A
            );
            foreach ( $rows as $row ) {
                $existing_map[ $row['meta_value'] ] = (int) $row['post_id'];
            }
        }

        $items = array();
        foreach ( $pending_map as $post_id => $image_url ) {
            if ( isset( $existing_map[ $image_url ] ) ) {
                set_post_thumbnail( $post_id, $existing_map[ $image_url ] );
                if ( (int) get_post_thumbnail_id( $post_id ) === $existing_map[ $image_url ] ) {
                    delete_post_meta( $post_id, '_bihr_pending_image_url' );
                }
                continue;
            }

            $items[] = array(
                'post_id'   => $post_id,
                'image_url' => $image_url,
            );
        }

        if ( empty( $items ) ) {
            return (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
                 WHERE meta_key = '_bihr_pending_image_url'"
            );
        }

        $processed = 0;
        $chunks = array_chunk( $items, $concurrent );

        foreach ( $chunks as $chunk ) {
            $mh = curl_multi_init();
            $curl_handles = array();

            foreach ( $chunk as $i => $item ) {
                $ch = curl_init();
                curl_setopt_array( $ch, array(
                    CURLOPT_URL            => $item['image_url'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 30,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 3,
                ) );
                curl_multi_add_handle( $mh, $ch );
                $curl_handles[ $i ] = $ch;
            }

            $running = null;
            do {
                curl_multi_exec( $mh, $running );
                curl_multi_select( $mh, 0.5 );
            } while ( $running > 0 );

            foreach ( $chunk as $i => $item ) {
                $ch = $curl_handles[ $i ];
                $http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
                $data = curl_multi_getcontent( $ch );
                $error = curl_error( $ch );
                curl_multi_remove_handle( $mh, $ch );
                curl_close( $ch );

                if ( $error || $http_code >= 400 || empty( $data ) ) {
                    $this->logger->log( sprintf(
                        'Erreur download parallèle [%d] %s - %s',
                        $http_code,
                        $item['image_url'],
                        $error
                    ) );
                    continue;
                }

                $tmp = wp_tempnam( basename( parse_url( $item['image_url'], PHP_URL_PATH ) ) );
                if ( false === $tmp ) {
                    continue;
                }
                file_put_contents( $tmp, $data );

                $parsed_url = wp_parse_url( $item['image_url'] );
                $file_type = wp_check_filetype_and_ext( $tmp, basename( $parsed_url['path'] ) );

                if ( ! $file_type['ext'] && function_exists( 'mime_content_type' ) ) {
                    $mime = mime_content_type( $tmp );
                    $mime_to_ext = array(
                        'image/jpeg' => 'jpg',
                        'image/jpg'  => 'jpg',
                        'image/png'  => 'png',
                        'image/gif'  => 'gif',
                        'image/webp' => 'webp',
                    );
                    if ( isset( $mime_to_ext[ $mime ] ) ) {
                        $file_type['ext']  = $mime_to_ext[ $mime ];
                        $file_type['type'] = $mime;
                    }
                }

                $filename = basename( $parsed_url['path'] );
                if ( ! empty( $file_type['ext'] ) ) {
                    $path_info = pathinfo( $filename );
                    if ( empty( $path_info['extension'] ) || ! in_array( strtolower( $path_info['extension'] ), array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ) ) ) {
                        $filename = $path_info['filename'] . '.' . $file_type['ext'];
                    }
                }

                $file_array = array(
                    'name'     => $filename,
                    'tmp_name' => $tmp,
                    'type'     => $file_type['type'],
                );

                add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
                $attachment_id = media_handle_sideload( $file_array, $item['post_id'] );
                remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
                if ( is_wp_error( $attachment_id ) ) {
                    $this->logger->log( 'Erreur media_handle_sideload parallèle : ' . $attachment_id->get_error_message() );
                    if ( file_exists( $tmp ) ) {
                        wp_delete_file( $tmp );
                    }
                    continue;
                }

                set_post_thumbnail( $item['post_id'], $attachment_id );
                update_post_meta( $attachment_id, '_bihr_image_source', esc_url_raw( $item['image_url'] ) );
                if ( (int) get_post_thumbnail_id( $item['post_id'] ) === (int) $attachment_id ) {
                    delete_post_meta( $item['post_id'], '_bihr_pending_image_url' );
                    $processed++;
                }
            }

            curl_multi_close( $mh );
        }

        $this->logger->log( sprintf( 'Images téléchargées (parallèle) : %d traitées sur %d.', $processed, count( $items ) ) );

        return (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url'"
        );
    }

    /**
     * Re-synchronise _bihr_pending_image_url depuis wp_bihr_products.image_url.
     *
     * À appeler après un re-téléchargement + re-fusion du catalogue BIHR pour
     * rafraîchir les tokens ?context= expirés dans les URLs d'images en attente.
     *
     * @return array { updated: int, skipped: int, no_code: int }
     */
    public function sync_pending_image_urls_from_db(): array {
        global $wpdb;

        // Récupère tous les post_id avec une image en attente + leur _bihr_product_code en une seule requête
        $rows = $wpdb->get_results(
            "SELECT pm_img.post_id, pm_code.meta_value AS product_code
             FROM {$wpdb->postmeta} pm_img
             INNER JOIN {$wpdb->postmeta} pm_code
               ON pm_code.post_id = pm_img.post_id
               AND pm_code.meta_key = '_bihr_product_code'
             WHERE pm_img.meta_key = '_bihr_pending_image_url'",
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            return array( 'updated' => 0, 'skipped' => 0, 'no_code' => 0 );
        }

        // Groupe par product_code → liste de post_ids
        $code_to_posts = array();
        foreach ( $rows as $row ) {
            $code = $row['product_code'];
            $code_to_posts[ $code ][] = (int) $row['post_id'];
        }

        // Récupère les image_url fraîches depuis wp_bihr_products en une seule requête
        $codes       = array_keys( $code_to_posts );
        $placeholders = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $fresh_urls = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT product_code, image_url FROM {$this->table_name} WHERE product_code IN ($placeholders)",
                ...$codes
            ),
            OBJECT_K
        ); // keyed by product_code

        $updated  = 0;
        $skipped  = 0;
        $no_code  = 0;

        foreach ( $code_to_posts as $code => $post_ids ) {
            if ( ! isset( $fresh_urls[ $code ] ) || empty( $fresh_urls[ $code ]->image_url ) ) {
                $no_code += count( $post_ids );
                continue;
            }

            $fresh_url = $fresh_urls[ $code ]->image_url;
            if ( ! preg_match( '#^https?://#i', $fresh_url ) ) {
                $fresh_url = rtrim( BIHRWI_IMAGE_BASE_URL, '/' ) . '/' . ltrim( $fresh_url, '/' );
            }

            foreach ( $post_ids as $post_id ) {
                $current = get_post_meta( $post_id, '_bihr_pending_image_url', true );
                // Normalise l'URL courante pour comparer sans le ?context=
                $current_base = strtok( $current, '?' );
                $fresh_base   = strtok( $fresh_url, '?' );

                if ( $current_base === $fresh_base && $current === $fresh_url ) {
                    $skipped++;
                    continue;
                }

                update_post_meta( $post_id, '_bihr_pending_image_url', $fresh_url );
                $updated++;
            }
        }

        return array( 'updated' => $updated, 'skipped' => $skipped, 'no_code' => $no_code );
    }

    private function image_error_message( WP_Error $error ): string {
        $message = preg_replace( '~https?://\S+~i', '[URL]', wp_strip_all_tags( $error->get_error_message() ) );
        return $error->get_error_code() . ' — ' . wp_html_excerpt( $message, 180, '…' );
    }

    private $image_error = '';

    public function last_image_error(): string {
        return $this->image_error;
    }

    private $fresh_urls = array();
    private $prefetched = array();
    private $attachments = array();

    private function normalize_url( $image_url ) {
        $image_url = str_replace( ' ', '%20', html_entity_decode( trim( $image_url ), ENT_QUOTES, 'UTF-8' ) );
        if ( 0 === strpos( $image_url, '//' ) ) {
            $image_url = 'https:' . $image_url;
        } elseif ( ! preg_match( '#^https?://#i', $image_url ) ) {
            $image_url = rtrim( BIHRWI_IMAGE_BASE_URL, '/' ) . '/' . ltrim( $image_url, '/' );
        }

        return $image_url;
    }

    // Une lecture des URL signées et des pièces jointes pour tout le groupe.
    public function prepare_images( $ids ) {
        global $wpdb;
        update_meta_cache( 'post', $ids );
        $codes = array();
        foreach ( $ids as $id ) {
            $codes[ $id ] = get_post_meta( $id, '_bihr_product_code', true );
        }
        $marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
        $fresh = $wpdb->get_results( $wpdb->prepare(
            "SELECT product_code, image_url FROM {$this->table_name} WHERE product_code IN ($marks)", array_values( $codes )
        ), OBJECT_K );
        $urls = array();
        foreach ( $codes as $id => $code ) {
            $url = trim( (string) ( $fresh[ $code ]->image_url ?? '' ) );
            $this->fresh_urls[ $id ] = $url;
            $urls[] = $this->normalize_url( $url ?: get_post_meta( $id, '_bihr_pending_image_url', true ) );
        }
        $keys = array_map( 'esc_url_raw', $urls );
        $existing = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key='_bihr_image_source' AND meta_value IN ($marks)", $keys
        ) );
        $this->attachments = array_fill_keys( $keys, 0 );
        foreach ( $existing as $row ) {
            $this->attachments[ $row->meta_value ] = (int) $row->post_id;
        }

        if ( ! function_exists( 'curl_multi_exec' ) || ! class_exists( 'WpOrg\Requests\Requests' )
            || ! apply_filters( 'bihrwi_parallel_images', true )
            || defined( 'WP_PROXY_HOST' ) || ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $requests = array();
        foreach ( array_unique( $urls ) as $url ) {
            if ( ! empty( $this->attachments[ esc_url_raw( $url ) ] ) || 0 !== strpos( $url, 'https://' )
                || ! wp_http_validate_url( $url ) ) {
                continue;
            }
            $requests[ $url ] = array( 'url' => $url, 'type' => 'GET', 'headers' => array(), 'data' => array() );
        }
        if ( count( $requests ) < 2 ) {
            return;
        }
        try {
            $responses = \WpOrg\Requests\Requests::request_multiple( $requests, array(
                'timeout' => 10, 'connect_timeout' => 4, 'follow_redirects' => false,
                'verify' => ABSPATH . WPINC . '/certificates/ca-bundle.crt', 'max_bytes' => 4194305,
            ) );
            foreach ( $responses as $url => $response ) {
                if ( 200 === ( $response->status_code ?? 0 ) && strlen( $response->body ) <= 4194304 ) {
                    $tmp = wp_tempnam( 'bihr' );
                    if ( $tmp && file_put_contents( $tmp, $response->body ) === strlen( $response->body ) ) {
                        $this->prefetched[ $url ] = $tmp;
                    } elseif ( $tmp ) {
                        wp_delete_file( $tmp );
                    }
                }
            }
        } catch ( Throwable $e ) {
            // Les requêtes non abouties suivent le chemin WordPress standard.
        }
    }

    public function __destruct() {
        foreach ( $this->prefetched as $tmp ) {
            if ( is_file( $tmp ) ) {
                wp_delete_file( $tmp );
            }
        }
    }

    public function process_pending_image( int $post_id ): bool {
        global $wpdb;
        $pending = get_post_meta( $post_id, '_bihr_pending_image_url', true );
        $this->image_error = 'Produit ou adresse d’image introuvable.';
        if ( empty( $pending ) || ! get_post( $post_id ) ) {
            return false;
        }

        // Les liens signés de la file peuvent dater d'un ancien catalogue.
        $code = get_post_meta( $post_id, '_bihr_product_code', true );
        $fresh = $this->fresh_urls[ $post_id ] ?? ( $code !== '' ? $wpdb->get_var( $wpdb->prepare(
            "SELECT image_url FROM {$this->table_name} WHERE product_code = %s LIMIT 1", $code
        ) ) : null );
        $url = trim( (string) $fresh ) ?: $pending;
        $attachment_id = $this->download_and_attach_image( $url, $post_id );
        if ( ! $attachment_id ) {
            return false;
        }
        $this->image_error = 'Adresse modifiée pendant le traitement.';
        if ( get_post_meta( $post_id, '_bihr_pending_image_url', true ) !== $pending ) {
            return false;
        }
        $this->image_error = 'WordPress n’a pas associé la miniature.';
        set_post_thumbnail( $post_id, $attachment_id );
        if ( (int) get_post_thumbnail_id( $post_id ) !== (int) $attachment_id ) {
            return false;
        }
        $this->image_error = 'Impossible de retirer l’image de la file.';
        return delete_post_meta( $post_id, '_bihr_pending_image_url', wp_slash( $pending ) );
    }

    /**
     * Télécharge et attache une image à un produit WooCommerce
     */
    public function download_and_attach_image( $image_url, $post_id ) {

        $image_url = $this->normalize_url( $image_url );
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        // Vérifie si on a déjà une image avec cette URL (évite les doublons)
        $existing_id = $this->find_existing_attachment_by_url( $image_url );
        if ( $existing_id && wp_attachment_is_image( $existing_id ) ) {
            $this->logger->log( 'Image déjà présente (attachment_id=' . $existing_id . ').' );
            return $existing_id;
        }

        // Télécharge l'image avec media_sideload_image
        $tmp = $this->prefetched[ $image_url ] ?? download_url( $image_url, 20 );

        if ( is_wp_error( $tmp ) ) {
            $data = $tmp->get_error_data();
            $status = isset( $data['code'] ) ? (int) $data['code'] : 0;
            $this->image_error = $status ? 'HTTP ' . $status : $this->image_error_message( $tmp );
            if ( in_array( $status, array( 403, 404 ), true ) ) {
                $this->image_error .= ' — vérifiez l’accès et actualisez le catalogue BIHR.';
            }
            $this->logger->log( 'Erreur download_url #' . $post_id . ' : ' . $this->image_error );
            return 0;
        }

        // Le nom fourni par le serveur peut être sans extension ou dépasser 255 octets.
        $mime = wp_get_image_mime( $tmp );
        $extensions = array(
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
            'image/webp' => 'webp', 'image/avif' => 'avif',
        );
        if ( ! isset( $extensions[ $mime ] ) ) {
            $this->image_error = 'Réponse vide, format non reconnu ou page HTML à la place de l’image.';
            $this->logger->log( 'Image #' . $post_id . ' : ' . $this->image_error );
            wp_delete_file( $tmp );
            return 0;
        }
        $file_array = array(
            'name'     => 'bihr-' . $post_id . '.' . $extensions[ $mime ],
            'tmp_name' => $tmp,
            'type'     => $mime,
        );

        add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
        $attachment_id = media_handle_sideload( $file_array, $post_id );
        remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );

        if ( is_wp_error( $attachment_id ) ) {
            $this->image_error = 'Médiathèque — ' . $this->image_error_message( $attachment_id );
            $this->logger->log( 'Erreur media_handle_sideload #' . $post_id . ' : ' . $this->image_error );
            if ( file_exists( $tmp ) ) {
                wp_delete_file( $tmp );
            }
            return 0;
        }

        // On stocke la source dans un meta pour éviter les doublons plus tard
        update_post_meta( $attachment_id, '_bihr_image_source', esc_url_raw( $image_url ) );

        $this->attachments[ esc_url_raw( $image_url ) ] = $attachment_id;
        return $attachment_id;
    }

    /**
     * Retrouve un attachment existant par son meta _bihr_image_source (SQL direct, sans WP_Query).
     */
    public function find_existing_attachment_by_url( $image_url ) {
        if ( isset( $this->attachments[ esc_url_raw( $image_url ) ] ) ) {
            return $this->attachments[ esc_url_raw( $image_url ) ];
        }
        global $wpdb;

        $post_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_image_source' AND meta_value = %s
             LIMIT 1",
            esc_url_raw( $image_url )
        ) );

        return $post_id ? (int) $post_id : 0;
    }
}

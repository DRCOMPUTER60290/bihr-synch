<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Catalog_Merge {
    /* =========================================================
     *      FUSION DES CATALOGUES CSV -> TABLE wp_bihr_products
     * ======================================================= */

    /**
     * Fusionne les différents catalogues CSV présents dans wp-content/uploads/bihr-import/
     */
    public function merge_catalogs_from_directory( $callback = null ) {
        $upload_dir = WP_CONTENT_DIR . '/uploads/bihr-import';

        if ( ! is_dir( $upload_dir ) ) {
            wp_mkdir_p( $upload_dir );
        }

        $this->logger->log( '========================================' );
        $this->logger->log( '=== DÉBUT FUSION DES CATALOGUES ===' );
        $this->logger->log( '========================================' );
        $this->logger->log( 'Dossier de recherche: ' . $upload_dir );

        // 1) Tentative "mode Extended seul" : si les fichiers cat-extended-full-*.csv
        // contiennent déjà toutes les données, on peut construire directement
        // la liste des produits sans dépendre des autres catalogues.
        $extended_master_products = $this->build_products_from_extended_full( $upload_dir, $callback );
        if ( ! empty( $extended_master_products ) ) {
            $this->logger->log( 'Mode Extended seul: utilisation directe de cat-extended-full pour construire les produits.' );

            $count = $this->save_merged_products( $extended_master_products, $callback );

            $this->logger->log( 'TOTAL FUSIONNÉ (Extended seul): ' . count( $extended_master_products ) . ' produits uniques' );
            $this->logger->log( 'Produits enregistrés: ' . $count );
            $this->logger->log( '=== FIN FUSION (mode Extended seul) ===' );

            return $count;
        }

        // Recherche des différents fichiers (le plus récent pour chaque type)
        // IMPORTANT : on utilise des patterns STRICTS pour References et ExtendedReferences
        // afin d'éviter les collisions entre cat-ref-full-*.csv et cat-extref-full-*.csv.
        $files = array(
            'references'         => $this->find_latest_references_file( $upload_dir ),
            'extendedreferences' => $this->find_latest_extreferences_file( $upload_dir ),
            'prices'             => $this->find_latest_catalog_file( $upload_dir, 'prices' ),
            'images'             => $this->find_latest_catalog_file( $upload_dir, 'images' ),
            'inventory'          => $this->find_latest_catalog_file( $upload_dir, 'inventory' ),
            'attributes'         => $this->find_latest_catalog_file( $upload_dir, 'attributes' ),
        );

        $this->logger->log( '--- Fichiers catalogues trouvés ---' );
        foreach ( $files as $type => $file ) {
            if ( $file ) {
                $this->logger->log( "✓ {$type}: " . basename( $file ) );
            } else {
                $this->logger->log( "✗ {$type}: MANQUANT" );
            }
        }

        $references_data         = array();
        $extendedreferences_data = array();
        $prices_data             = array();
        $images_data             = array();
        $inventory_data          = array();
        $attributes_data         = array();

        $this->logger->log( '--- Parsing des fichiers CSV ---' );

        if ( ! empty( $files['references'] ) ) {
            $this->logger->log( 'Parsing References...' );
            $references_data = $this->csv_parser->parse_references_csv( $files['references'] );
            $this->logger->log( "✓ References: " . count( $references_data ) . " produits" );
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier References manquant - les noms de produits ne seront pas disponibles!' );
        }

        if ( ! empty( $files['extendedreferences'] ) ) {
            $this->logger->log( 'Parsing ExtendedReferences...' );
            // ExtendedReferences peut être divisé en plusieurs fichiers (_A, _B, etc.)
            // On cherche à la racine ET dans les sous-dossiers.
            $all_extref_files = $this->find_files_in_dir_and_subdirs( $upload_dir, 'cat-extref-full-*.csv' );

            if ( ! empty( $all_extref_files ) ) {
                $this->logger->log( 'ExtendedReferences trouvé en ' . count( $all_extref_files ) . ' parties' );
                foreach ( $all_extref_files as $extref_file ) {
                    $this->logger->log( '  - Lecture: ' . basename( $extref_file ) );
                    $partial_data = $this->csv_parser->parse_extendedreferences_csv( $extref_file );
                    $this->logger->log( '    → ' . count( $partial_data ) . ' produits' );

                    // Merge intelligent : ne pas écraser la catégorie si elle existe déjà
                    foreach ( $partial_data as $code => $data ) {
                        if ( ! isset( $extendedreferences_data[ $code ] ) ) {
                            // Nouveau produit : on l'ajoute tel quel
                            $extendedreferences_data[ $code ] = $data;
                        } else {
                            // Produit existant : on merge SAUF la catégorie si elle existe déjà
                            foreach ( $data as $key => $value ) {
                                if ( $key === 'category' && isset( $extendedreferences_data[ $code ]['category'] ) && ! empty( $extendedreferences_data[ $code ]['category'] ) ) {
                                    // Garder la première catégorie trouvée
                                    continue;
                                }
                                $extendedreferences_data[ $code ][ $key ] = $value;
                            }
                        }
                    }
                }
                $this->logger->log( "✓ ExtendedReferences total: " . count( $extendedreferences_data ) . " produits" );
            } else {
                $extendedreferences_data = $this->csv_parser->parse_extendedreferences_csv( $files['extendedreferences'] );
                $this->logger->log( "✓ ExtendedReferences: " . count( $extendedreferences_data ) . " produits" );
            }
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier ExtendedReferences manquant - les descriptions longues ne seront pas disponibles!' );
        }

        if ( ! empty( $files['prices'] ) ) {
            $this->logger->log( 'Parsing Prices...' );
            $prices_data = $this->csv_parser->parse_prices_csv( $files['prices'] );
            $this->logger->log( "✓ Prices: " . count( $prices_data ) . " produits" );
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier Prices manquant!' );
        }

        if ( ! empty( $files['images'] ) ) {
            $this->logger->log( 'Parsing Images...' );
            $images_data = $this->csv_parser->parse_images_csv( $files['images'] );
            $this->logger->log( "✓ Images: " . count( $images_data ) . " produits" );
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier Images manquant!' );
        }

        if ( ! empty( $files['inventory'] ) ) {
            $this->logger->log( 'Parsing Inventory (Stock)...' );
            $inventory_data = $this->csv_parser->parse_inventory_csv( $files['inventory'] );
            $this->logger->log( "✓ Inventory: " . count( $inventory_data ) . " produits" );
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier Inventory manquant!' );
        }

        if ( ! empty( $files['attributes'] ) ) {
            $this->logger->log( 'Parsing Attributes...' );
            $attributes_data = $this->csv_parser->parse_attributes_csv( $files['attributes'] );
            $this->logger->log( "✓ Attributes: " . count( $attributes_data ) . " produits" );
        } else {
            $this->logger->log( '⚠ ATTENTION: Fichier Attributes manquant!' );
        }

        $this->logger->log( '--- Fusion des données par code produit ---' );

        // Fusion par code produit
        $merged = array();

        // Références comme base principale
        foreach ( $references_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array();
            }
            $merged[ $code ] = array_merge( $merged[ $code ], $row );
        }

        // ExtendedReferences : on fusionne en priorité pour écraser les descriptions de base
        foreach ( $extendedreferences_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array( 'product_code' => $code );
            }

            // Fusionner les données SAUF le nom et la catégorie s'ils existent déjà
            foreach ( $row as $key => $value ) {
                // Ne pas écraser le nom s'il est déjà défini (priorité à References)
                if ( $key === 'name' && isset( $merged[ $code ]['name'] ) && ! empty( $merged[ $code ]['name'] ) ) {
                    continue;
                }
                // Ne pas écraser la catégorie si elle est déjà définie
                if ( $key === 'category' && isset( $merged[ $code ]['category'] ) && ! empty( $merged[ $code ]['category'] ) ) {
                    continue;
                }
                $merged[ $code ][ $key ] = $value;
            }
        }

        // On ajoute ce qui n'est pas encore présent
        foreach ( $prices_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array( 'product_code' => $code );
            }
            $merged[ $code ] = array_merge( $merged[ $code ], $row );
        }

        foreach ( $images_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array( 'product_code' => $code );
            }
            $merged[ $code ] = array_merge( $merged[ $code ], $row );
        }

        foreach ( $inventory_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array( 'product_code' => $code );
            }
            $merged[ $code ] = array_merge( $merged[ $code ], $row );
        }

        foreach ( $attributes_data as $code => $row ) {
            if ( ! isset( $merged[ $code ] ) ) {
                $merged[ $code ] = array( 'product_code' => $code );
            }
            $merged[ $code ] = array_merge( $merged[ $code ], $row );
        }

        // Log d'un exemple de produit fusionné pour debug
        if ( ! empty( $merged ) ) {
            $first_merged = reset( $merged );
            $first_code = key( $merged );
            reset( $merged );
            $this->logger->log( '--- Exemple de produit fusionné ---' );
            $this->logger->log( 'Code: ' . $first_code );
            $this->logger->log( 'Nom: ' . ( isset( $first_merged['name'] ) ? $first_merged['name'] : 'NULL' ) );
            $this->logger->log( 'Prix: ' . ( isset( $first_merged['dealer_price_ht'] ) ? $first_merged['dealer_price_ht'] . '€' : 'NULL' ) );
            $this->logger->log( 'Stock: ' . ( isset( $first_merged['stock_level'] ) ? $first_merged['stock_level'] : 'NULL' ) );
            $this->logger->log( 'Image: ' . ( isset( $first_merged['image_url'] ) ? 'OUI' : 'NON' ) );
            $this->logger->log( 'Description: ' . ( isset( $first_merged['description'] ) ? substr( $first_merged['description'], 0, 80 ) . '...' : 'NULL' ) );
        }

        // Appliquer les catégories hiérarchiques depuis cat-extended-full-*.csv (source unique désormais)
        $this->logger->log( '--- Catégories hiérarchiques depuis cat-extended-full (source principale) ---' );
        $extended_categories = $this->load_extended_full_categories( $upload_dir );
        if ( ! empty( $extended_categories ) ) {
            $this->apply_extended_categories_fallback( $merged, $extended_categories );
        } else {
            $this->logger->log( 'ExtendedFull: aucun catalogue cat-extended-full-* détecté, aucun fallback appliqué.' );
        }

        $this->logger->log( '--- Statistiques de fusion ---' );
        $this->logger->log( 'References: ' . count( $references_data ) . ' entrées' );
        $this->logger->log( 'ExtendedReferences: ' . count( $extendedreferences_data ) . ' entrées' );
        $this->logger->log( 'Prices: ' . count( $prices_data ) . ' entrées' );
        $this->logger->log( 'Images: ' . count( $images_data ) . ' entrées' );
        $this->logger->log( 'Inventory: ' . count( $inventory_data ) . ' entrées' );
        $this->logger->log( 'Attributes: ' . count( $attributes_data ) . ' entrées' );
        $this->logger->log( 'TOTAL FUSIONNÉ: ' . count( $merged ) . ' produits uniques' );

        // Libérer la mémoire des arrays source — plus nécessaires pour la sauvegarde
        unset( $references_data, $extendedreferences_data, $prices_data, $images_data, $inventory_data, $attributes_data );
        gc_collect_cycles();

        // Écriture dans la table wp_bihr_products
        $this->logger->log( '--- Sauvegarde dans la base de données ---' );
        $count = $this->save_merged_products( $merged, $callback );

        $this->logger->log( '========================================' );
        $this->logger->log( '✓ FUSION TERMINÉE: ' . $count . ' produits enregistrés' );
        $this->logger->log( '========================================' );

        return $count;
    }
}

<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Catalog_Reader {
    /**
     * Trouve le fichier CSV le plus récent contenant un mot clé (fallback générique).
     * Cherche à la racine ET dans les sous-dossiers directs (nouveau format BIHR).
     * NOTE : pour References et ExtendedReferences on privilégie les helpers
     * dédiés avec des patterns stricts.
     */
    protected function find_latest_catalog_file( $dir, $keyword ) {
        $dir     = trailingslashit( $dir );
        $files   = glob( $dir . '*' . $keyword . '*.csv' );
        $files   = is_array( $files ) ? $files : array();

        // Recherche dans les sous-dossiers (nouveau format BIHR)
        $subdirs = glob( $dir . '*', GLOB_ONLYDIR );
        if ( ! empty( $subdirs ) ) {
            foreach ( $subdirs as $subdir ) {
                $sub = glob( trailingslashit( $subdir ) . '*' . $keyword . '*.csv' );
                if ( ! empty( $sub ) ) {
                    $files = array_merge( $files, $sub );
                }
            }
        }

        if ( empty( $files ) ) {
            $this->logger->log( "Aucun fichier trouvé pour keyword '{$keyword}' (racine + sous-dossiers)." );
            return '';
        }

        usort(
            $files,
            function( $a, $b ) {
                return filemtime( $b ) - filemtime( $a );
            }
        );

        $this->logger->log( "Fichier (fallback) trouvé pour '{$keyword}': " . basename( $files[0] ) );
        return $files[0];
    }

    /**
     * Cherche les fichiers CSV correspondant à un pattern strict dans le dossier
     * donné ET dans ses sous-dossiers directs (nouveau format BIHR).
     *
     * @param string $base_dir Dossier racine.
     * @param string $pattern  Pattern glob (ex: 'cat-ref-full-*.csv').
     * @return string[] Chemins absolus triés du plus récent au plus ancien.
     */
    private function find_files_in_dir_and_subdirs( string $base_dir, string $pattern ): array {
        $base_dir = trailingslashit( $base_dir );
        $files    = glob( $base_dir . $pattern );
        $files    = is_array( $files ) ? $files : array();

        $subdirs = glob( $base_dir . '*', GLOB_ONLYDIR );
        if ( ! empty( $subdirs ) ) {
            foreach ( $subdirs as $subdir ) {
                $sub = glob( trailingslashit( $subdir ) . $pattern );
                if ( ! empty( $sub ) ) {
                    $files = array_merge( $files, $sub );
                }
            }
        }

        if ( ! empty( $files ) ) {
            usort(
                $files,
                function( $a, $b ) {
                    return filemtime( $b ) - filemtime( $a );
                }
            );
        }

        return $files;
    }

    /**
     * Trouve le fichier de références principal (cat-ref-full-*.csv) le plus récent.
     * Cherche à la racine ET dans les sous-dossiers (nouveau format BIHR).
     * Fallback sur recherche générique *ref*.csv si aucun fichier strict trouvé.
     */
    protected function find_latest_references_file( $dir ) {
        $files = $this->find_files_in_dir_and_subdirs( $dir, 'cat-ref-full-*.csv' );

        if ( ! empty( $files ) ) {
            $this->logger->log( 'Fichier References (strict) trouvé: ' . basename( $files[0] ) );
            return $files[0];
        }

        $this->logger->log( 'Aucun cat-ref-full-*.csv trouvé, fallback sur recherche générique *ref*.csv' );
        return $this->find_latest_catalog_file( $dir, 'ref' );
    }

    /**
     * Trouve le fichier ExtendedReferences (cat-extref-full-*.csv) le plus récent.
     * Cherche à la racine ET dans les sous-dossiers (nouveau format BIHR).
     * Fallback sur recherche générique *extref*.csv si aucun fichier strict trouvé.
     */
    protected function find_latest_extreferences_file( $dir ) {
        $files = $this->find_files_in_dir_and_subdirs( $dir, 'cat-extref-full-*.csv' );

        if ( ! empty( $files ) ) {
            $this->logger->log( 'Fichier ExtendedReferences (strict) trouvé: ' . basename( $files[0] ) );
            return $files[0];
        }

        $this->logger->log( 'Aucun cat-extref-full-*.csv trouvé, fallback sur recherche générique *extref*.csv' );
        return $this->find_latest_catalog_file( $dir, 'extref' );
    }

    /**
     * Charge les catégories hiérarchiques depuis les fichiers cat-extended-full-*.csv
     * extraits dans le dossier d'import.
     *
     * Retourne un tableau associatif:
     *   [PartNumber] => [ 'cat_l1' => Category1, 'cat_l2' => Category2, 'cat_l3' => Category3 ]
     *
     * Fallback silencieux si aucun fichier n'est présent.
     */
    protected function load_extended_full_categories( $dir ) {
        $extended = array();

        // Cherche les fichiers cat-extended-full-*.csv à la racine ET dans les sous-dossiers
        $files = $this->find_files_in_dir_and_subdirs( $dir, 'cat-extended-full-*.csv' );

        if ( empty( $files ) ) {
            $this->logger->log( 'ExtendedFull: aucun fichier cat-extended-full-*.csv trouvé dans ' . $dir . ' (racine + sous-dossiers).' );
            return $extended;
        }

        $total_rows        = 0;
        $total_with_cats   = 0;

        $this->logger->log( 'ExtendedFull: ' . count( $files ) . ' fichier(s) détecté(s) pour les catégories étendues.' );

        foreach ( $files as $file_path ) {
            $basename = basename( $file_path );
            $this->logger->log( 'ExtendedFull: parsing ' . $basename );

            if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
                $this->logger->log( 'ExtendedFull: fichier non lisible, ignoré: ' . $file_path );
                continue;
            }

            $handle = fopen( $file_path, 'r' );
            if ( false === $handle ) {
                $this->logger->log( 'ExtendedFull: impossible d\'ouvrir le fichier: ' . $file_path );
                continue;
            }

            // Gestion BOM UTF-8 éventuel
            $bom = fread( $handle, 3 );
            if ( $bom !== "\xEF\xBB\xBF" ) {
                rewind( $handle );
            }

            // Détection du séparateur sur la première ligne lisible
            $first_line = fgets( $handle );
            rewind( $handle );
            if ( $bom === "\xEF\xBB\xBF" ) {
                fread( $handle, 3 ); // Skip BOM
            }
            $delimiter = ( substr_count( $first_line, ';' ) > substr_count( $first_line, ',' ) ) ? ';' : ',';

            // Lecture de l'en-tête
            $header = fgetcsv( $handle, 0, $delimiter );
            if ( false === $header ) {
                fclose( $handle );
                $this->logger->log( 'ExtendedFull: impossible de lire l\'en-tête CSV dans ' . $basename );
                continue;
            }

            $header = array_map(
                function( $h ) {
                    return strtolower( trim( $h ) );
                },
                $header
            );

            // Index des colonnes
            $idx_partnumber = array_search( 'partnumber', $header, true );
            $idx_cat1       = array_search( 'category1', $header, true );
            $idx_cat2       = array_search( 'category2', $header, true );
            $idx_cat3       = array_search( 'category3', $header, true );

            if ( false === $idx_partnumber ) {
                fclose( $handle );
                $this->logger->log( 'ExtendedFull: colonne PartNumber introuvable dans ' . $basename . ', fichier ignoré.' );
                continue;
            }

            // Parcours des lignes
            while ( ( $data = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
                if ( empty( $data ) || count( $data ) < ( $idx_partnumber + 1 ) ) {
                    continue;
                }

                $total_rows++;

                $partnumber = trim( (string) $data[ $idx_partnumber ] );
                if ( $partnumber === '' ) {
                    continue;
                }

                $cat1 = ( false !== $idx_cat1 && isset( $data[ $idx_cat1 ] ) ) ? trim( (string) $data[ $idx_cat1 ] ) : '';
                $cat2 = ( false !== $idx_cat2 && isset( $data[ $idx_cat2 ] ) ) ? trim( (string) $data[ $idx_cat2 ] ) : '';
                $cat3 = ( false !== $idx_cat3 && isset( $data[ $idx_cat3 ] ) ) ? trim( (string) $data[ $idx_cat3 ] ) : '';

                if ( $cat1 === '' && $cat2 === '' && $cat3 === '' ) {
                    continue;
                }

                $extended[ $partnumber ] = array(
                    'cat_l1' => $cat1 !== '' ? $cat1 : null,
                    'cat_l2' => $cat2 !== '' ? $cat2 : null,
                    'cat_l3' => $cat3 !== '' ? $cat3 : null,
                );

                $total_with_cats++;
            }

            fclose( $handle );
        }

        $this->logger->log(
            sprintf(
                'ExtendedFull: %d lignes lues, %d produits avec catégories hiérarchiques.',
                $total_rows,
                $total_with_cats
            )
        );

        return $extended;
    }

    /**
     * Mode "Extended seul" : construit une liste complète de produits
     * à partir des fichiers cat-extended-full-*.csv lorsque ceux-ci
     * contiennent déjà toutes les informations nécessaires
     * (code produit, nom, prix, stock, images, catégories 1/2/3, etc.).
     *
     * Retourne un tableau:
     *   [ProductCode] => [
     *      'product_code'    => string,
     *      'new_part_number' => string|null,
     *      'name'            => string|null,
     *      'description'     => string|null,
     *      'dealer_price_ht' => float|null,
     *      'stock_level'     => int|null,
     *      'image_url'       => string|null,
     *      'category'        => string|null, // macro (Category1)
     *      'cat_l1'          => string|null,
     *      'cat_l2'          => string|null,
     *      'cat_l3'          => string|null,
     *   ]
     *
     * Si aucun fichier n'est trouvé ou qu'aucune ligne exploitable
     * n'est présente, retourne un tableau vide.
     */
    protected function build_products_from_extended_full( $dir, $callback = null, &$job = null ) {
        $products = array();

        // Cherche les fichiers cat-extended-full-*.csv à la racine ET dans les sous-dossiers
        $files = $job ? array( $job['files'][0] ) : $this->find_files_in_dir_and_subdirs( $dir, 'cat-extended-full-*.csv' );
        if ( empty( $files ) ) {
            $this->logger->log( 'ExtendedFull Master: aucun fichier cat-extended-full-*.csv trouvé dans ' . $dir . ' (racine + sous-dossiers).' );
            return $products;
        }

        $total_rows    = 0;
        $total_built   = 0;
        $total_files   = count( $files );
        $file_index    = 0;

        $this->logger->log( 'ExtendedFull Master: ' . $total_files . ' fichier(s) détecté(s).' );

        foreach ( $files as $file_path ) {
            $file_index++;
            $basename = basename( $file_path );
            $this->logger->log( 'ExtendedFull Master: parsing ' . $basename );

            if ( $callback ) {
                call_user_func( $callback, 'file_start', $basename, $file_index, $total_files, array( 'filename' => $basename ) );
            }

            if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
                $this->logger->log( 'ExtendedFull Master: fichier non lisible, ignoré: ' . $file_path );
                continue;
            }

            $handle = fopen( $file_path, 'r' );
            if ( false === $handle ) {
                $this->logger->log( 'ExtendedFull Master: impossible d\'ouvrir le fichier: ' . $file_path );
                continue;
            }

            // Gestion BOM UTF-8 éventuel
            $bom = fread( $handle, 3 );
            if ( $bom !== "\xEF\xBB\xBF" ) {
                rewind( $handle );
            }

            // Détection du séparateur sur la première ligne lisible
            $first_line = fgets( $handle );
            rewind( $handle );
            if ( $bom === "\xEF\xBB\xBF" ) {
                fread( $handle, 3 ); // Skip BOM
            }
            $delimiter = ( substr_count( $first_line, ';' ) > substr_count( $first_line, ',' ) ) ? ';' : ',';

            // Lecture de l'en-tête
            $header = fgetcsv( $handle, 0, $delimiter );
            if ( false === $header ) {
                fclose( $handle );
                $this->logger->log( 'ExtendedFull Master: impossible de lire l\'en-tête CSV dans ' . $basename );
                continue;
            }

            $header = array_map(
                function( $h ) {
                    return strtolower( trim( $h ) );
                },
                $header
            );

            // Index utiles
            $idx_partnumber   = array_search( 'partnumber', $header, true );
            $idx_productname  = array_search( 'productname', $header, true );
            $idx_designation  = array_search( 'designation', $header, true );
            $idx_price_ht     = array_search( 'retailpriceexcludingtax', $header, true );
            $idx_price_base   = array_search( 'basedealerpriceexcludingtax', $header, true );
            $idx_stock        = array_search( 'stockvalue', $header, true );
            $idx_htmldesc     = array_search( 'htmldescription', $header, true );
            $idx_desc         = array_search( 'description', $header, true );
            $idx_cat1         = array_search( 'category1', $header, true );
            $idx_cat2         = array_search( 'category2', $header, true );
            $idx_cat3         = array_search( 'category3', $header, true );
            $idx_picture1     = array_search( 'picture1', $header, true );
            $idx_picture2     = array_search( 'picture2', $header, true );

            if ( false === $idx_partnumber ) {
                fclose( $handle );
                $this->logger->log( 'ExtendedFull Master: colonne PartNumber introuvable dans ' . $basename . ', fichier ignoré.' );
                continue;
            }

            if ( $job && $job['offset'] && fseek( $handle, $job['offset'] ) !== 0 ) {
                fclose( $handle );
                throw new RuntimeException( 'Reprise CSV impossible.' );
            }
            while ( ( $data = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
                if ( empty( $data ) || count( $data ) < ( $idx_partnumber + 1 ) ) {
                    continue;
                }

                $total_rows++;

                $partnumber = trim( (string) $data[ $idx_partnumber ] );
                if ( $partnumber === '' ) {
                    continue;
                }

                $code = $partnumber;

                // Nom du produit
                $name = '';
                if ( false !== $idx_productname && isset( $data[ $idx_productname ] ) && $data[ $idx_productname ] !== '' ) {
                    $name = trim( (string) $data[ $idx_productname ] );
                } elseif ( false !== $idx_designation && isset( $data[ $idx_designation ] ) && $data[ $idx_designation ] !== '' ) {
                    $name = trim( (string) $data[ $idx_designation ] );
                }

                // Description
                $description = '';
                if ( false !== $idx_desc && isset( $data[ $idx_desc ] ) && $data[ $idx_desc ] !== '' ) {
                    $description = trim( (string) $data[ $idx_desc ] );
                } elseif ( false !== $idx_htmldesc && isset( $data[ $idx_htmldesc ] ) && $data[ $idx_htmldesc ] !== '' ) {
                    $description = trim( (string) $data[ $idx_htmldesc ] );
                }

                // Prix HT (en priorité RetailPriceExcludingTax, sinon BaseDealerPriceExcludingTax)
                $price_ht = null;
                if ( false !== $idx_price_ht && isset( $data[ $idx_price_ht ] ) && is_numeric( str_replace( ',', '.', $data[ $idx_price_ht ] ) ) ) {
                    $price_ht = (float) str_replace( ',', '.', $data[ $idx_price_ht ] );
                } elseif ( false !== $idx_price_base && isset( $data[ $idx_price_base ] ) && is_numeric( str_replace( ',', '.', $data[ $idx_price_base ] ) ) ) {
                    $price_ht = (float) str_replace( ',', '.', $data[ $idx_price_base ] );
                }

                // Stock
                $stock_level = null;
                if ( false !== $idx_stock && isset( $data[ $idx_stock ] ) && preg_match( '/^\d+$/D', trim( $data[ $idx_stock ] ) ) ) {
                    $stock_level = (int) $data[ $idx_stock ];
                }

                // Image principale
                $image_url = '';
                if ( false !== $idx_picture1 && isset( $data[ $idx_picture1 ] ) && $data[ $idx_picture1 ] !== '' ) {
                    $image_url = trim( (string) $data[ $idx_picture1 ] );
                } elseif ( false !== $idx_picture2 && isset( $data[ $idx_picture2 ] ) && $data[ $idx_picture2 ] !== '' ) {
                    $image_url = trim( (string) $data[ $idx_picture2 ] );
                }

                // Catégories 1/2/3
                $cat1 = ( false !== $idx_cat1 && isset( $data[ $idx_cat1 ] ) ) ? trim( (string) $data[ $idx_cat1 ] ) : '';
                $cat2 = ( false !== $idx_cat2 && isset( $data[ $idx_cat2 ] ) ) ? trim( (string) $data[ $idx_cat2 ] ) : '';
                $cat3 = ( false !== $idx_cat3 && isset( $data[ $idx_cat3 ] ) ) ? trim( (string) $data[ $idx_cat3 ] ) : '';

                $products[ $code ] = array(
                    'product_code'    => $code,
                    'new_part_number' => $code,
                    'name'            => $name ?: null,
                    'description'     => $description ?: null,
                    'dealer_price_ht' => $price_ht,
                    'stock_level'     => $stock_level,
                    'image_url'       => $image_url ?: null,
                    // Category1 sert de macro-catégorie + Niveau 1
                    'category'        => $cat1 ?: null,
                    'cat_l1'          => $cat1 !== '' ? $cat1 : null,
                    'cat_l2'          => $cat2 !== '' ? $cat2 : null,
                    'cat_l3'          => $cat3 !== '' ? $cat3 : null,
                );

                $total_built++;
                if ( $job && $total_built >= $job['limit'] ) {
                    break;
                }
            }

            if ( $job ) {
                $job['bytes'] += ftell( $handle ) - $job['offset'];
                $job['offset'] = ftell( $handle );
                if ( feof( $handle ) ) {
                    array_shift( $job['files'] );
                    $job['offset'] = 0;
                }
            }
            fclose( $handle );

            if ( $callback ) {
                call_user_func( $callback, 'file_done', $basename, $file_index, $total_files, array(
                    'filename' => $basename,
                    'count'    => $total_built,
                ) );
            }
        }

        $this->logger->log(
            sprintf(
                'ExtendedFull Master: %d lignes lues, %d produits construits.',
                $total_rows,
                $total_built
            )
        );

        return $products;
    }

    /**
     * Lit un CSV et retourne un tableau associatif (en minuscules pour les clés)
     */
    protected function read_csv_assoc( $file_path ) {
        $rows = array();
        $wp_filesystem = $this->get_wp_filesystem();

        if ( ! $wp_filesystem->exists( $file_path ) ) {
            return $rows;
        }

        $content = $wp_filesystem->get_contents( $file_path );
        if ( false === $content ) {
            return $rows;
        }

        $lines = explode( "\n", $content );
        if ( empty( $lines ) ) {
            return $rows;
        }

        // Détection du séparateur ; ou ,
        $first_line = $lines[0];
        $delimiter = ( substr_count( $first_line, ';' ) > substr_count( $first_line, ',' ) ) ? ';' : ',';

        $header = str_getcsv( $first_line, $delimiter );
        if ( ! $header ) {
            return $rows;
        }

        $header = array_map(
            function( $h ) {
                return strtolower( trim( $h ) );
            },
            $header
        );

        for ( $i = 1; $i < count( $lines ); $i++ ) {
            $line = trim( $lines[ $i ] );
            if ( empty( $line ) ) {
                continue;
            }

            $data = str_getcsv( $line, $delimiter );
            if ( count( $data ) !== count( $header ) ) {
                continue;
            }

            $row = array();
            foreach ( $header as $j => $key ) {
                $row[ $key ] = isset( $data[ $j ] ) ? $data[ $j ] : '';
            }

            $rows[] = $row;
        }

        return $rows;
    }
}

<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Catalog_Archives {
    /**
     * Extrait un fichier ZIP vers le dossier d'import.
     * Gère automatiquement les ZIPs BIHR qui contiennent des sous-dossiers
     * (Extended/, HardPart/, RiderGear/, etc.) introduits lors de la mise à jour
     * de compatibilité BIHR : les CSV des sous-dossiers sont aplatis à la racine
     * avec le nommage attendu par les parseurs.
     *
     * Retourne le nombre de fichiers CSV disponibles après extraction.
     */
    public function extract_zip_to_import_dir( $zip_file, $destination = null ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $import_dir = $destination ?? WP_CONTENT_DIR . '/uploads/bihr-import/';

        if ( ! is_dir( $import_dir ) ) {
            wp_mkdir_p( $import_dir );
        }

        if ( ! file_exists( $zip_file ) ) {
            $this->logger->log( "Fichier ZIP introuvable: {$zip_file}" );
            return 0;
        }

        WP_Filesystem();

        $unzipped = unzip_file( $zip_file, $import_dir );

        if ( is_wp_error( $unzipped ) ) {
            $this->logger->log( 'Erreur extraction ZIP: ' . $unzipped->get_error_message() );
            return 0;
        }

        // Aplatir les sous-dossiers créés par BIHR (nouveau format de compatibilité)
        $moved = $this->flatten_csv_subdirectories( $import_dir );
        if ( $moved > 0 ) {
            $this->logger->log( "Aplatissement sous-dossiers BIHR: {$moved} fichier(s) CSV déplacé(s) à la racine." );
        }

        // Compte tous les fichiers CSV (racine + sous-dossiers résiduels)
        $all_csv   = $this->collect_csv_files_recursive( $import_dir );
        $count     = count( $all_csv );

        if ( $count > 0 && $count <= 20 ) {
            $this->logger->log( "Fichiers CSV disponibles: " . implode( ', ', array_map( 'basename', $all_csv ) ) );
        }

        $this->logger->log( "Extraction ZIP réussie: {$count} fichier(s) CSV dans {$import_dir}" );

        if ( file_exists( $zip_file ) ) {
            wp_delete_file( $zip_file );
        }

        return $count;
    }

    /**
     * Aplatie les sous-dossiers générés par les nouvelles archives BIHR.
     *
     * BIHR organise désormais ses catalogues en sous-dossiers :
     *   Extended/  → fichiers "Extended Full" (toutes données en un fichier)
     *   HardPart/  → fichiers pièces détachées (catégorie B)
     *   RiderGear/ → fichiers équipement pilote (catégorie A)
     *
     * Les fichiers sont renommés pour correspondre aux patterns attendus par
     * les parseurs (cat-extended-full-*, cat-extref-full-*_A, *_B, etc.),
     * sauf s'ils portent déjà un nom reconnu.
     *
     * @param string $import_dir Chemin absolu vers wp-content/uploads/bihr-import/
     * @return int Nombre de fichiers CSV déplacés.
     */
    protected function flatten_csv_subdirectories( string $import_dir ): int {
        $subdirs = glob( trailingslashit( $import_dir ) . '*', GLOB_ONLYDIR );
        if ( empty( $subdirs ) ) {
            return 0;
        }

        // Correspondance nom de dossier → préfixe de fichier cible + suffixe de catégorie
        $folder_map = array(
            'extended'  => array( 'prefix' => 'cat-extended-full', 'suffix' => '' ),
            'hardpart'  => array( 'prefix' => 'cat-extref-full',   'suffix' => '_B' ),
            'ridergear' => array( 'prefix' => 'cat-extref-full',   'suffix' => '_A' ),
        );

        $timestamp = gmdate( 'Ymd-His' );
        $moved     = 0;

        foreach ( $subdirs as $subdir ) {
            $folder_key  = strtolower( basename( $subdir ) );
            $csv_files   = glob( trailingslashit( $subdir ) . '*.csv' );

            if ( empty( $csv_files ) ) {
                $this->logger->log( "Sous-dossier vide ou sans CSV: " . basename( $subdir ) );
                @rmdir( $subdir );
                continue;
            }

            $this->logger->log( "Sous-dossier BIHR détecté: " . basename( $subdir ) . " (" . count( $csv_files ) . " fichier(s) CSV)" );

            foreach ( $csv_files as $csv_path ) {
                $original_base = pathinfo( $csv_path, PATHINFO_FILENAME );

                // Si le fichier porte déjà un nom reconnu, on le conserve tel quel.
                if ( preg_match( '/^cat-(extended|extref|ref)-full-/i', $original_base ) ) {
                    $target_name = $original_base . '.csv';
                } elseif ( isset( $folder_map[ $folder_key ] ) ) {
                    $map    = $folder_map[ $folder_key ];
                    $target_name = $map['prefix'] . '-BIHR-' . $timestamp . $map['suffix'] . '-' . sanitize_file_name( $original_base ) . '.csv';
                } else {
                    // Sous-dossier inconnu : on déplace avec un préfixe générique.
                    $target_name = 'bihr-catalog-' . $folder_key . '-' . sanitize_file_name( $original_base ) . '.csv';
                }

                $destination = trailingslashit( $import_dir ) . $target_name;

                // Évite d'écraser un fichier plus récent déjà présent.
                if ( file_exists( $destination ) && filemtime( $destination ) > filemtime( $csv_path ) ) {
                    $destination = trailingslashit( $import_dir ) . pathinfo( $target_name, PATHINFO_FILENAME ) . '-' . uniqid() . '.csv';
                }

                if ( rename( $csv_path, $destination ) ) {
                    $this->logger->log( "  → " . basename( $subdir ) . '/' . basename( $csv_path ) . " renommé en " . basename( $destination ) );
                    $moved++;
                } else {
                    $this->logger->log( "  ✗ Erreur déplacement: " . $csv_path );
                }
            }

            // Tente de supprimer le sous-dossier maintenant vide.
            @rmdir( $subdir );
        }

        return $moved;
    }

    /**
     * Collecte récursivement tous les fichiers CSV depuis un dossier
     * (racine + sous-dossiers directs, profondeur 1).
     *
     * @param string $dir Dossier racine.
     * @return string[] Chemins absolus des fichiers CSV.
     */
    protected function collect_csv_files_recursive( string $dir ): array {
        $dir     = trailingslashit( $dir );
        $files   = glob( $dir . '*.csv' );
        $files   = is_array( $files ) ? $files : array();

        $subdirs = glob( $dir . '*', GLOB_ONLYDIR );
        if ( ! empty( $subdirs ) ) {
            foreach ( $subdirs as $subdir ) {
                $sub_csv = glob( trailingslashit( $subdir ) . '*.csv' );
                if ( ! empty( $sub_csv ) ) {
                    $files = array_merge( $files, $sub_csv );
                }
            }
        }

        return $files;
    }
}

<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Product_Pricing {
    /**
     * Vide le cache static des marges (appelé en début de batch).
     */
    public function reset_margin_cache(): void {
        self::$margin_settings_cache = null;
    }

    /**
     * Calcule le prix de vente avec application de la marge configurée
     *
     * @param float $supplier_price Prix fournisseur HT
     * @param string $category Catégorie du produit
     * @return float Prix de vente HT avec marge appliquée
     */
    protected function calculate_price_with_margin( $supplier_price, $category = '' ) {
        if ( null === self::$margin_settings_cache ) {
            self::$margin_settings_cache = get_option( 'bihrwi_margin_settings', array(
                'default_margin_type' => 'percentage',
                'default_margin_value' => 0,
                'category_margins' => array(),
                'price_range_margins' => array(),
                'priority' => 'specific'
            ) );
        }

        // Si priorité globale uniquement, appliquer la marge par défaut
        if ( self::$margin_settings_cache['priority'] === 'global' ) {
            return $this->apply_margin(
                $supplier_price,
                self::$margin_settings_cache['default_margin_type'],
                self::$margin_settings_cache['default_margin_value']
            );
        }

        // Priorité spécifique : chercher dans l'ordre Tranche de prix → Catégorie → Défaut

        // 1. Vérifier les tranches de prix
        if ( ! empty( self::$margin_settings_cache['price_range_margins'] ) ) {
            foreach ( self::$margin_settings_cache['price_range_margins'] as $range ) {
                if ( ! $range['enabled'] ) {
                    continue;
                }

                $min = floatval( $range['min'] );
                $max = floatval( $range['max'] );

                if ( $supplier_price >= $min && $supplier_price <= $max ) {
                    $this->logger->debug( sprintf(
                        'Marge appliquée (tranche %.2f-%.2f€): %s %s',
                        $min, $max, $range['value'], $range['type'] === 'percentage' ? '%' : '€'
                    ) );

                    return $this->apply_margin( $supplier_price, $range['type'], $range['value'] );
                }
            }
        }

        // 2. Vérifier la marge par catégorie
        if ( ! empty( $category ) && ! empty( self::$margin_settings_cache['category_margins'] ) ) {
            $cat_key = sanitize_key( $category );

            if ( isset( self::$margin_settings_cache['category_margins'][ $cat_key ] ) ) {
                $cat_margin = self::$margin_settings_cache['category_margins'][ $cat_key ];

                if ( $cat_margin['enabled'] ) {
                    $this->logger->debug( sprintf(
                        'Marge appliquée (catégorie %s): %s %s',
                        $category, $cat_margin['value'], $cat_margin['type'] === 'percentage' ? '%' : '€'
                    ) );

                    return $this->apply_margin( $supplier_price, $cat_margin['type'], $cat_margin['value'] );
                }
            }
        }

        // 3. Appliquer la marge par défaut
        if ( self::$margin_settings_cache['default_margin_value'] > 0 ) {
            $this->logger->debug( sprintf(
                'Marge appliquée (par défaut): %s %s',
                self::$margin_settings_cache['default_margin_value'],
                self::$margin_settings_cache['default_margin_type'] === 'percentage' ? '%' : '€'
            ) );
        }

        return $this->apply_margin(
            $supplier_price,
            self::$margin_settings_cache['default_margin_type'],
            self::$margin_settings_cache['default_margin_value']
        );
    }

    /**
     * Applique une marge sur un prix
     *
     * @param float $price Prix de base
     * @param string $type Type de marge ('percentage' ou 'fixed')
     * @param float $value Valeur de la marge
     * @return float Prix avec marge appliquée
     */
    protected function apply_margin( $price, $type, $value ) {
        if ( $value <= 0 ) {
            return $price;
        }

        if ( $type === 'percentage' ) {
            // Marge en pourcentage
            return $price * ( 1 + ( $value / 100 ) );
        } else {
            // Marge fixe en euros
            return $price + $value;
        }
    }
}

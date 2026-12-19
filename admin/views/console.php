<?php
defined( 'ABSPATH' ) || exit;
$connected = (bool) get_transient( 'bihrwi_api_token' );
?>
<div class="wrap b3">
    <div class="b3-head">
        <h1><?php echo esc_html( self::PAGES[ $page ] ); ?></h1>
        <a href="?page=bihr-auth"><?php echo $connected ? '● Session BIHR active' : ( get_option( 'bihrwi_username' ) ? 'Compte configuré' : 'Connecter BIHR' ); ?></a>
    </div>
    <?php if ( 'bihr-settings' === $page ) : ?>
        <section>
            <h2>Affichage</h2>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'bihrwi_expert' ); ?>
                <input type="hidden" name="action" value="bihrwi_expert">
                <label><input type="checkbox" name="expert" <?php checked( self::expert() ); ?>> Mode expert · afficher tous les outils dans le menu</label>
                <button class="button">Enregistrer</button>
            </form>
            <h2>Configuration et outils</h2>
            <div class="b3-grid">
                <a href="?page=bihr-dashboard&amp;classic=1">Tableau de bord classique</a>
                <?php foreach ( $submenu['bihr-dashboard'] as $entry ) :
                    if ( ! isset( self::PAGES[ $entry[2] ] ) && current_user_can( $entry[1] ) && 0 === strpos( $entry[2], 'bihr-' ) ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $entry[2] ) ); ?>"><?php echo esc_html( wp_strip_all_tags( $entry[0] ) ); ?></a>
                    <?php endif;
                endforeach; ?>
            </div>
        </section>
    <?php elseif ( 'bihr-catalogue' === $page ) :
        $q = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
        $num = max( 1, absint( $_GET['num'] ?? 1 ) );
        $items = ( new BihrWI_Product_Sync( new BihrWI_Logger() ) )->get_products( $num, 25, $q );
        ?>
        <section>
            <form method="get">
                <input type="hidden" name="page" value="bihr-catalogue">
                <input type="search" aria-label="Produit ou référence" name="q" placeholder="Produit ou référence" value="<?php echo esc_attr( $q ); ?>">
                <button class="button">Rechercher</button>
                <a href="?page=bihr-products">Filtres et import avancé</a>
                <a href="?page=bihr-imported-products">Produits importés</a>
            </form>
            <table class="widefat striped"><thead><tr><th>Référence</th><th>Produit</th><th>Prix HT</th><th>Stock</th><th>Boutique</th></tr></thead><tbody>
            <?php foreach ( $items as $item ) : ?>
                <tr><?php foreach ( array( $item->product_code, $item->name, $item->dealer_price_ht, $item->stock_level, $item->product_id ? 'Lié' : 'Non lié' ) as $value ) : ?>
                    <td><?php echo esc_html( $value ?? '—' ); ?></td>
                <?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php if ( ! $items ) : ?><p>Aucun résultat. <a href="?page=bihr-sync">Ouvrir les synchronisations</a></p><?php endif; ?>
            <?php foreach ( array( -1 => 'Précédent', 1 => 'Suivant' ) as $step => $label ) :
                if ( $num + $step > 0 && ( $step < 0 || count( $items ) === 25 ) ) : ?>
                    <a class="button" href="<?php echo esc_url( add_query_arg( 'num', $num + $step ) ); ?>"><?php echo esc_html( $label ); ?></a>
                <?php endif;
            endforeach; ?>
        </section>
    <?php else :
        $metrics = $wpdb->get_row( "SELECT COUNT(*) AS total, COUNT(NULLIF(product_id,0)) AS linked FROM {$wpdb->prefix}bihr_products" );
        $pending = BihrWI_Image_Queue::status()['remaining'];
        if ( current_user_can( 'manage_options' ) && ! get_option( 'bihrwi_username' ) ) : ?>
            <p><a class="button button-primary" href="?page=bihr-setup">Configurer BIHR en 4 étapes</a></p>
        <?php endif; ?>
        <div class="b3-grid">
            <?php foreach ( array( 'Références' => $metrics->total, 'Produits liés' => $metrics->linked, 'Images en attente' => $pending ) as $label => $value ) : ?>
                <div><?php echo esc_html( $label ); ?><strong><?php echo esc_html( number_format_i18n( $value ) ); ?></strong></div>
            <?php endforeach; ?>
            <div>Erreurs du traitement<strong id="b3-errors">—</strong></div>
        </div>
        <section id="b3-run" data-nonce="<?php echo esc_attr( wp_create_nonce( BihrWI_Workflow::KEY ) ); ?>">
            <div class="b3-head">
                <h2 id="b3-label" aria-live="polite">Synchronisation</h2>
                <div>
                    <?php foreach ( array( 'start' => 'Synchroniser maintenant', 'pause' => 'Pause', 'resume' => 'Reprendre', 'stop' => 'Arrêter' ) as $action => $text ) : ?>
                        <button hidden class="button <?php echo 'start' === $action ? 'button-primary' : ''; ?>" data-cmd="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $text ); ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <progress max="100" value="0" aria-label="Progression globale"></progress>
            <p id="b3-stats"></p><p id="b3-error" role="alert"></p>
            <p>Met à jour les tarifs avec vos marges, les stocks disponibles dans Extended et les images en attente. Le traitement continue avec WP-Cron.</p>
            <details><summary>Options du prochain lancement</summary>
                <p><label><input type="checkbox" id="b3-create"> Publier les nouvelles références complètes des catégories autorisées</label></p>
                <p><?php echo esc_html( implode( ', ', (array) get_option( 'bihrwi_cat_l1_whitelist', array() ) ) ?: 'Toutes les catégories sont autorisées.' ); ?> <a href="?page=bihr-products">Vérifier la sélection</a></p>
                <?php if ( ( new BihrWI_AI_Enrichment() )->is_enabled() ) : ?>
                    <label><input type="checkbox" id="b3-ai" disabled> Enrichir les nouvelles descriptions après les images (API payante)</label>
                <?php endif; ?>
            </details>
        </section>
        <?php if ( 'bihr-sync' === $page ) : ?>
            <p><a href="?page=bihr-imported-products">Stocks en temps réel et planning</a> · <a href="?page=bihr-products">Tarifs, imports et planning</a> · <a href="?page=bihr-wpcron">Diagnostic WP-Cron</a></p>
            <?php include __DIR__ . '/tasks.php'; ?>
        <?php endif; ?>
        <section><h2>Dernières synchronisations</h2>
            <?php $history = get_option( BihrWI_Workflow::HISTORY, array() );
            if ( ! $history ) : ?><p>Aucun traitement terminé.</p><?php endif;
            foreach ( $history as $run ) : ?>
                <p><?php echo esc_html( wp_date( 'd/m/Y H:i', $run['started'] ) . ' · ' . ( 'done' === $run['state'] ? 'Terminé' : 'Arrêté' ) .
                    sprintf( ' · %d créations · %d mises à jour · %d images · %d erreurs', $run['created'], $run['updated'], $run['images'], $run['errors'] ) ); ?></p>
            <?php endforeach; ?>
            <a href="?page=bihr-dashboard&amp;classic=1">Tableau de bord classique</a>
        </section>
    <?php endif; ?>
</div>

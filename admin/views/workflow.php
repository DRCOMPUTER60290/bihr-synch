<?php
defined( 'ABSPATH' ) || exit;
$status = BihrWI_Workflow::status();
?>
<details class="bihr-workflow" <?php echo in_array( $status['state'], array( 'running', 'paused', 'failed' ), true ) ? 'open' : ''; ?>>
<summary>Synchronisation rapide</summary>
<section id="b3-run" data-nonce="<?php echo esc_attr( wp_create_nonce( BihrWI_Workflow::KEY ) ); ?>">
    <header>
        <h2 id="b3-label" aria-live="polite">Synchronisation</h2>
        <div>
            <?php foreach ( array( 'start' => 'Synchroniser maintenant', 'pause' => 'Pause', 'resume' => 'Reprendre', 'stop' => 'Arrêter' ) as $action => $text ) : ?>
                <button hidden class="button <?php echo 'start' === $action ? 'button-primary' : ''; ?>" data-cmd="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $text ); ?></button>
            <?php endforeach; ?>
        </div>
    </header>
    <progress max="100" value="0" aria-label="Progression globale"></progress>
    <p>Erreurs du traitement · <strong id="b3-errors">—</strong></p>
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
<details><summary>Dernières synchronisations</summary>
<?php $history = get_option( BihrWI_Workflow::HISTORY, array() );
if ( ! $history ) : ?><p>Aucun traitement terminé.</p><?php endif;
foreach ( $history as $run ) : ?>
    <p><?php echo esc_html( wp_date( 'd/m/Y H:i', $run['started'] ) . ' · ' . ( 'done' === $run['state'] ? 'Terminé' : 'Arrêté' ) .
        sprintf( ' · %d créations · %d mises à jour · %d images · %d erreurs', $run['created'], $run['updated'], $run['images'], $run['errors'] ) ); ?></p>
<?php endforeach; ?>
</details>
</details>

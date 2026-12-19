<?php
defined( 'ABSPATH' ) || exit;
$position = array_search( $step, array_keys( BihrWI_Setup::STEPS ), true );
$checks = BihrWI_Setup::checks();
$orders = (bool) get_option( 'bihrwi_auto_sync_orders', 1 );
$checkout = (bool) get_option( 'bihrwi_auto_checkout', 1 );
?>
<div class="wrap bihr-setup">
    <h1>Configurer BIHR</h1>
    <ol aria-label="Étapes de configuration">
        <?php foreach ( BihrWI_Setup::STEPS as $id => $title ) : ?>
            <li <?php if ( $step === $id ) echo 'aria-current="step"'; ?>><?php echo esc_html( $title ); ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if ( $error ) : ?>
        <div class="notice notice-error" role="alert"><p><?php echo esc_html( $error ); ?></p></div>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="bihrwi_setup">
        <input type="hidden" name="step" value="<?php echo esc_attr( $step ); ?>">
        <?php wp_nonce_field( 'bihrwi_setup', 'bihrwi_nonce' ); ?>
        <div class="bihr-step">
            <span>Étape <?php echo (int) $position + 1; ?> sur 4</span>
            <?php if ( 'check' === $step ) : ?>
                <h2>Vérifions la boutique</h2>
                <p>Les réglages sont enregistrés à chaque étape. Vous pouvez quitter cet écran et reprendre depuis le menu BIHR.</p>
                <dl>
                    <?php foreach ( $checks as $label => $ok ) : ?>
                        <dt><?php echo esc_html( $label ); ?></dt>
                        <dd class="<?php echo $ok ? 'ready' : 'attention'; ?>"><?php echo $ok ? 'Prêt' : 'À corriger'; ?></dd>
                    <?php endforeach; ?>
                </dl>
                <?php if ( in_array( false, $checks, true ) ) : ?>
                    <p class="attention">Activez WooCommerce, vérifiez l’extension PHP OpenSSL et les droits d’écriture dans wp-content/uploads/bihr-import, puis rechargez cette page.</p>
                <?php endif; ?>
            <?php elseif ( 'connect' === $step ) : ?>
                <h2>Connecter le compte fournisseur</h2>
                <p>Le test contacte BIHR. Les identifiants sont enregistrés uniquement si la connexion réussit.</p>
                <label for="bihr-user">Identifiant BIHR</label>
                <input id="bihr-user" name="username" autocomplete="username" required value="<?php echo esc_attr( get_option( 'bihrwi_username', '' ) ); ?>">
                <label for="bihr-pass">Mot de passe BIHR</label>
                <input id="bihr-pass" type="password" name="password" autocomplete="current-password" aria-describedby="bihr-password-help" <?php if ( ! get_option( 'bihrwi_password' ) ) echo 'required'; ?>>
                <p id="bihr-password-help"><?php echo get_option( 'bihrwi_password' ) ? 'Laissez vide pour réutiliser le mot de passe du même compte.' : 'Pour une première connexion, la transmission automatique des commandes reste désactivée par défaut.'; ?></p>
                <?php if ( get_option( 'bihrwi_username' ) && $orders ) : ?>
                    <p class="attention">La transmission automatique des commandes est active. Un changement de compte modifie leur destinataire.</p>
                <?php endif; ?>
            <?php elseif ( 'stock' === $step ) : ?>
                <h2>Actualiser les stocks</h2>
                <p>Réglage actuel · <?php echo esc_html( $schedule ); ?></p>
                <label for="bihr-mode">Fréquence</label>
                <select id="bihr-mode" name="mode">
                    <option value="keep">Conserver le réglage actuel</option>
                    <option value="manual">Uniquement sur demande</option>
                    <option value="daily">Tous les jours</option>
                    <option value="weekly">Chaque dimanche</option>
                </select>
                <label for="bihr-time">Heure de départ pour les nouvelles planifications</label>
                <input id="bihr-time" type="time" name="time" value="<?php echo esc_attr( $stock['time'] ?? '02:00' ); ?>">
                <p>Fuseau de la boutique · <?php echo esc_html( wp_timezone_string() ); ?>. Pour un grand catalogue, prévoyez plusieurs heures de traitement.</p>
                <?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
                    <p class="attention">WP-Cron est désactivé. Vérifiez le déclenchement des tâches par votre serveur.</p>
                <?php endif; ?>
            <?php else : ?>
                <h2>Vérifier les réglages enregistrés</h2>
                <dl>
                    <dt>Compte BIHR</dt><dd><?php echo esc_html( get_option( 'bihrwi_username' ) ); ?></dd>
                    <dt>Stocks</dt><dd><?php echo esc_html( $schedule ); ?></dd>
                    <dt>Commandes</dt><dd><?php echo ! $orders ? 'Transmission désactivée' : ( $checkout ? 'Validation automatique' : 'Validation manuelle chez BIHR' ); ?></dd>
                </dl>
                <p>Terminer cet assistant ne lance aucun import. Vérifiez les <a href="<?php echo esc_url( admin_url( 'admin.php?page=bihr-orders' ) ); ?>">réglages des commandes</a> avant la mise en service.</p>
            <?php endif; ?>
        </div>
        <footer>
            <button type="submit" class="button button-primary" name="move" value="next" <?php disabled( in_array( false, $checks, true ) ); ?>>
                <?php echo esc_html( array( 'Continuer', 'Tester et enregistrer', 'Enregistrer et continuer', 'Terminer' )[ $position ] ); ?>
            </button>
            <?php if ( $position ) : ?>
                <button type="submit" class="button" name="move" value="back" formnovalidate>Retour</button>
            <?php endif; ?>
        </footer>
    </form>
    <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=bihr-dashboard' ) ); ?>">Quitter et reprendre plus tard</a></p>
</div>

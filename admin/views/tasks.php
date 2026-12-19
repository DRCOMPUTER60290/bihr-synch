<?php
defined( 'ABSPATH' ) || exit;
if ( ! current_user_can( 'manage_woocommerce' ) ) {
    return;
}
?>
<section class="bihr-activity" aria-label="Activité BIHR">
    <header>
        <h2>Activité</h2>
        <span class="bihr-updated" role="status">Lecture des tâches…</span>
        <button type="button" class="button bihr-reload">Actualiser</button>
    </header>
    <div class="bihr-jobs">
        <?php foreach ( array(
            'products' => array( 'Import produits', 'bihr-products', 'products' ),
            'images'   => array( 'Images', 'bihr-products', 'format-image' ),
            'stock'    => array( 'Stocks', 'bihr-imported-products', 'archive' ),
            'prices'   => array( 'Tarifs', 'bihr-products', 'tag' ),
        ) as $job => $item ) : ?>
            <a data-job="<?php echo esc_attr( $job ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $item[1] ) ); ?>">
                <span><span aria-hidden="true" class="dashicons dashicons-<?php echo esc_attr( $item[2] ); ?>"></span><?php echo esc_html( $item[0] ); ?></span>
                <strong>—</strong>
                <progress hidden value="0" max="100" aria-label="<?php echo esc_attr( $item[0] ); ?>"></progress>
                <small></small>
            </a>
        <?php endforeach; ?>
    </div>
    <footer><span class="bihr-cron"></span>
        <?php if ( current_user_can( 'manage_options' ) ) : ?>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=bihr-logs' ) ); ?>">Consulter les journaux →</a>
        <?php endif; ?>
    </footer>
</section>

jQuery(function ($) {
    'use strict';
    const panel = $('.bihr-activity');
    if (!panel.length) return;
    let timer, loading = false;
    const number = n => Number(n).toLocaleString('fr-FR');
    function show(key, job) {
        const card = panel.find('[data-job="' + key + '"]');
        const ok = Number(job.success || job.done || 0);
        const failed = Number(job.failed || 0);
        const total = Number(job.total || 0);
        const done = key === 'images' ? ok : ok + failed;
        const remaining = Math.max(0, total - done);
        const pct = total ? Math.min(100, 100 * done / total) : 0;
        const paused = job.stopped || (key === 'images' && !job.started && remaining);
        const status = paused ? 'En attente' : remaining ? 'À traiter' : 'Traités';
        card.toggleClass('has-error', failed > 0);
        card.find('strong').text(total ? number(done) + ' / ' + number(total) : 'Aucune tâche');
        card.find('progress').prop('hidden', !total).val(pct);
        card.find('small').text(total ? status + ' · ' + number(remaining) + ' restants · ' + number(failed) + ' en erreur' : '');
        if (key === 'stock' && total) {
            $('#manual-progress-bar').css('width', pct + '%');
            $('#manual-progress-text').text(number(ok) + ' réussis · ' + number(failed) + ' en erreur');
            $('#manual-sync-message').text(job.active ? 'Synchronisation en cours' : 'Synchronisation terminée');
        }
        return remaining && !paused;
    }
    function refresh() {
        clearTimeout(timer);
        if (document.hidden || loading) return;
        loading = true;
        let interval = 60000;
        const updated = panel.find('.bihr-updated');
        panel.find('button').prop('disabled', true);
        $.ajax({
            url: bihrProgressData.ajaxurl, type: 'POST', timeout: 20000, dataType: 'json',
            data: {action: 'bihrwi_tasks', nonce: bihrProgressData.nonce}
        }).done(function (response) {
            if (!response.success) {
                updated.text('Suivi indisponible. Rechargez la page.');
                return;
            }
            const data = response.data;
            ['products', 'images', 'stock'].forEach(function (key) {
                if (show(key, data[key])) interval = 6000;
            });
            const prices = panel.find('[data-job="prices"]');
            prices.find('strong').text(data.prices.active ? 'Génération en cours' : 'En attente');
            prices.find('small').text(data.prices.last ? 'Dernier lancement · ' + data.prices.last : 'Aucun lancement enregistré');
            if (data.prices.active) interval = 10000;
            panel.find('.bihr-cron').text(data.cron ? 'WP-Cron activé' : 'WP-Cron désactivé · Vérifiez le cron serveur');
            updated.text(data.warning ? 'Erreur de traitement dans la dernière heure. Consultez les journaux.' :
                'Mis à jour à ' + new Date().toLocaleTimeString('fr-FR'));
        }).fail(function () {
            updated.text('Données non actualisées. Vérifiez la connexion ou rechargez la page.');
        }).always(function () {
            loading = false;
            panel.find('button').prop('disabled', false);
            timer = setTimeout(refresh, interval);
        });
    }
    panel.find('.bihr-reload').on('click', refresh);
    $(document).on('visibilitychange bihr:refresh', refresh);
    $('#bihr-download-pending-images, #bihr-stop-image-download').on('click', () => setTimeout(refresh, 1500));
    refresh();
});

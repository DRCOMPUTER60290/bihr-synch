(() => {
    const run = document.querySelector('#b3-run');
    if (!run) return;
    const field = name => document.getElementById('b3-' + name);
    const buttons = run.querySelectorAll('[data-cmd]');
    const states = {
        idle: ['start'], running: ['pause', 'stop'], paused: ['resume', 'stop'],
        failed: ['resume', 'stop'], stopped: ['start'], done: ['start']
    };
    const labels = {paused: 'En pause', failed: 'Échec', stopped: 'Arrêté'};
    let timer, pending, busy = false, previous;
    const format = n => Number(n || 0).toLocaleString('fr-FR');
    field('create').onchange = () => {
        if (field('ai')) field('ai').disabled = !field('create').checked;
    };
    function render(job) {
        const {state, percent} = job;
        field('label').textContent = [labels[state], job.label, percent + ' %'].filter(Boolean).join(' · ');
        run.querySelector('progress').value = percent;
        field('errors').textContent = format(job.errors);
        field('error').textContent = job.error || '';
        buttons.forEach(b => { b.hidden = !states[state].includes(b.dataset.cmd); });
        run.querySelector('details').hidden = !states[state].includes('start');
        const stats = [];
        if (job.read) stats.push(format(job.read) + ' références lues', format(job.created) + ' créations',
            format(job.updated) + ' mises à jour', format(job.unchanged) + ' inchangés');
        if (job.skipped) stats.push(format(job.skipped) + ' créations ignorées (données incomplètes)');
        if (job.incomplete) stats.push(format(job.incomplete) + ' prix ou stocks manquants');
        if (job.remaining != null) stats.push(format(job.images) + ' images associées', format(job.remaining) + ' en attente');
        if (job.queued) stats.push('IA ' + job.processed + '/' + job.queued);
        if (job.eta) stats.push('Catalogue ≈ ' + Math.ceil(job.eta / 60) + ' min de traitement');
        field('stats').textContent = stats.join(' · ');
        if (previous === 'running' && ['done', 'stopped'].includes(state)) window.location.reload();
        previous = state;
    }
    async function send(cmd) {
        if (busy) { pending = cmd; return; }
        clearTimeout(timer);
        busy = true;
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                body: new URLSearchParams({
                    action: 'bihrwi_workflow', _ajax_nonce: run.dataset.nonce, cmd,
                    create: Number(field('create').checked), ai: Number(!!field('ai')?.checked)
                })
            });
            if (response.status === 409) {
                field('stats').textContent = 'Commande en attente de la fin du lot…';
                timer = setTimeout(() => send(cmd), 1500);
                return;
            }
            const result = await response.json();
            if (!result.success) throw new Error();
            const j = result.data;
            render(j);
            const active = j.state === 'running';
            timer = setTimeout(() => send(active ? 'tick' : 'status'),
                active ? (j.stage === 'wait' ? 5000 : 1100) : 15000);
        } catch {
            field('error').textContent = 'Suivi indisponible. Nouvelle vérification dans 10 secondes. Si le problème persiste, rechargez la page.';
            timer = setTimeout(() => send('status'), 10000);
        } finally {
            busy = false;
            if (pending) {
                const next = pending;
                pending = null;
                send(next);
            }
        }
    }
    buttons.forEach(b => b.onclick = () => {
        if (b.dataset.cmd === 'start' && field('create').checked &&
            !window.confirm('Publier toutes les nouvelles références complètes des catégories autorisées ?')) return;
        send(b.dataset.cmd);
    });
    send('status');
})();

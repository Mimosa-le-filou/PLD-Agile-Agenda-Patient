// Suppression logique d'une évaluation (UC5) ou d'un bilan de déchocage (UC8) depuis le dossier du séjour
// (components/evaluation_history.php ; l'adresse d'envoi est l'attribut action du formulaire de la carte) :
// - « Supprimer… » ouvre une fenêtre modale de confirmation (le formulaire de la carte y est déplacé, puis remis
//   en place à la fermeture) qui demande l'authentification FACTICE du médecin et un motif facultatif ;
// - « Confirmer la suppression » envoie POST /evaluations/delete en AJAX : corps FormData (id, idPractitioner,
//   password, reason, jeton CSRF dans le champ csrf), en-têtes Accept: application/json et X-Requested-With ;
// - succès {ok: true, id, message} : la carte est retirée immédiatement de l'historique, le compteur et le
//   message de confirmation sont mis à jour (état vide si c'était la dernière) ;
// - refus {ok: false, errors} : 422 erreur sous le champ (médecin, mot de passe, motif), 403 / 404 message dans
//   la fenêtre (404 : déjà supprimée par un autre praticien, la carte est retirée).
// Sans JavaScript (ou sans <dialog>), le formulaire se déplie sous la carte et part en POST classique.

(function () {
    const history = document.querySelector('[data-evaluation-history]');
    if (!history || typeof HTMLDialogElement !== 'function') {
        return;
    }

    const GENERIC_ERROR = 'La suppression a échoué. Veuillez réessayer.';
    const dialog = document.createElement('dialog');
    dialog.className = 'auth-dialog evaluation-delete-dialog';
    document.body.appendChild(dialog);

    let current = null; // { details, form }

    function clearErrors(form) {
        form.querySelectorAll('.field-error, .form-error').forEach(el => el.remove());
        form.querySelectorAll('.has-error').forEach(row => row.classList.remove('has-error'));
        form.querySelectorAll('[aria-invalid]').forEach(input => input.removeAttribute('aria-invalid'));
    }

    function showError(form, name, message) {
        const input = name ? form.querySelector(`[name="${CSS.escape(name)}"]`) : null;
        const row = input ? input.closest('.form-row') : null;
        const p = document.createElement('p');
        p.setAttribute('role', 'alert');
        p.textContent = message;
        if (row) {
            p.className = 'field-error';
            row.classList.add('has-error');
            row.appendChild(p);
            input.setAttribute('aria-invalid', 'true');
        } else {
            p.className = 'form-error';
            form.querySelector('.form-actions').before(p);
        }
    }

    function close() {
        if (dialog.open) {
            dialog.close();
        }
    }

    // À la fermeture (Annuler, Échap, succès), le formulaire retourne dans sa carte, vidé.
    dialog.addEventListener('close', () => {
        if (!current) {
            return;
        }
        clearErrors(current.form);
        current.form.reset();
        current.details.appendChild(current.form);
        current.details.open = false;
        current = null;
    });

    function updateCount() {
        const count = history.querySelectorAll('[data-evaluation-item]').length;
        const label = history.querySelector('[data-evaluation-count]');
        if (label) {
            label.textContent = `Historique du séjour · ${count} évaluation${count > 1 ? 's' : ''} `
                + `enregistrée${count > 1 ? 's' : ''}`;
        }
        if (count === 0) {
            history.querySelector('[data-evaluation-empty]')?.removeAttribute('hidden');
            history.querySelector('[data-evaluation-list-header]')?.setAttribute('hidden', '');
        }
    }

    function removeCard(id, message) {
        history.querySelector(`[data-evaluation-item="${CSS.escape(String(id))}"]`)?.remove();
        updateCount();
        const status = history.querySelector('[data-evaluation-removed]');
        if (status) {
            status.querySelector('[data-evaluation-removed-text]').textContent = message;
            status.hidden = false;
        }
        history.querySelectorAll('.record-evaluations__saved:not([data-evaluation-removed])')
            .forEach(el => { el.hidden = true; });
        document.getElementById('titre-evaluations')?.scrollIntoView({ block: 'start' });
    }

    history.querySelectorAll('details[data-evaluation-delete]').forEach(details => {
        const form = details.querySelector('form[data-evaluation-delete-form]');
        const summary = details.querySelector('summary');
        if (!form || !summary) {
            return;
        }
        const cancel = form.querySelector('[data-evaluation-delete-cancel]');
        if (cancel) {
            cancel.hidden = false;
            cancel.addEventListener('click', close);
        }

        summary.addEventListener('click', event => {
            event.preventDefault();
            current = { details, form };
            dialog.setAttribute('aria-labelledby', form.getAttribute('aria-labelledby') || '');
            dialog.appendChild(form);
            dialog.showModal();
            form.querySelector('select, input:not([type="hidden"])')?.focus();
        });

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.dataset.sending === '1') {
                return;
            }
            form.dataset.sending = '1';
            const buttons = form.querySelectorAll('button');
            buttons.forEach(button => { button.disabled = true; });
            clearErrors(form);

            let status = 0;
            let data = null;
            try {
                const response = await fetch(form.getAttribute('action'), {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                status = response.status;
                data = await response.json();
            } catch (e) {
                data = null;
            }
            delete form.dataset.sending;
            buttons.forEach(button => { button.disabled = false; });

            if (data && data.ok) {
                close();
                removeCard(data.id, data.message);
                // Puis le dossier est rechargé : l'évaluation rejoint « Évaluations supprimées » (retour PO) et,
                // pour un bilan de déchocage, le bouton de création redevient disponible (UC8).
                if (data.idEpisodeOfCare) {
                    window.location.assign(`/sejour?id=${encodeURIComponent(data.idEpisodeOfCare)}`
                        + `&evaluationRemoved=${encodeURIComponent(data.id)}#titre-evaluations`);
                }
                return;
            }
            if (status === 404 && data) {
                // Déjà supprimée (par un autre praticien) : elle n'a plus sa place dans l'historique.
                const id = form.querySelector('[name="id"]').value;
                close();
                removeCard(id, (data.errors && data.errors.form) || GENERIC_ERROR);
                return;
            }
            const errors = (data && data.errors) || {};
            if (Object.keys(errors).length === 0) {
                showError(form, null, GENERIC_ERROR);
            }
            Object.keys(errors).forEach(name => showError(form, name === 'form' ? null : name, errors[name]));
            form.querySelector('[aria-invalid="true"]')?.focus();
        });
    });
})();

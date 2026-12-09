// Petits formulaires du dossier présentés dans une fenêtre modale (retours PO du 02/12/2026, US-07) : observation
// complémentaire et restauration d'une évaluation, pose, changement de statut et retrait d'un diagnostic.
// Attend : details[data-dialog-form] > summary (le bouton) + form (data-ajax, envoyé par form.js).
// - le clic sur le bouton déplace le formulaire dans une <dialog> et l'ouvre ; à la fermeture (Annuler, Échap),
//   le formulaire revient sous son bouton, vidé de ses erreurs ;
// - l'envoi reste celui de form.js (POST AJAX avec le jeton CSRF, erreurs sous les champs, redirection au succès).
// Sans JavaScript (ou sans <dialog>), le formulaire se déplie sous son bouton et part en POST classique.

(function () {
    if (typeof HTMLDialogElement !== 'function') {
        return;
    }
    const blocks = document.querySelectorAll('details[data-dialog-form]');
    if (blocks.length === 0) {
        return;
    }

    const dialog = document.createElement('dialog');
    dialog.className = 'auth-dialog dialog-form-dialog';
    document.body.appendChild(dialog);
    let current = null; // { details, form }

    dialog.addEventListener('close', () => {
        if (!current) {
            return;
        }
        const { details, form } = current;
        form.querySelectorAll('.field-error, .form-error').forEach(el => el.remove());
        form.querySelectorAll('.has-error').forEach(row => row.classList.remove('has-error'));
        form.querySelectorAll('[aria-invalid]').forEach(input => input.removeAttribute('aria-invalid'));
        form.reset();
        details.appendChild(form);
        details.open = false;
        current = null;
    });

    blocks.forEach(details => {
        const summary = details.querySelector(':scope > summary');
        const form = details.querySelector(':scope > form');
        if (!summary || !form) {
            return;
        }
        const cancel = form.querySelector('[data-dialog-cancel]');
        if (cancel) {
            cancel.hidden = false;
            cancel.addEventListener('click', () => dialog.close());
        }
        summary.addEventListener('click', event => {
            event.preventDefault();
            if (dialog.open) {
                dialog.close();
            }
            current = { details, form };
            dialog.setAttribute('aria-labelledby', form.getAttribute('aria-labelledby') || '');
            dialog.appendChild(form);
            dialog.showModal();
            form.querySelector('select, textarea, input:not([type="hidden"])')?.focus();
        });
    });
})();

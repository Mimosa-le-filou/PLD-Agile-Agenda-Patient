// Formulaire d'évaluation médicale classique (src/View/pages/evaluation/form.php) : création (UC1) et
// modification (UC4, formulaire marqué data-old) ; même mécanique pour le bilan de déchocage
// (src/View/pages/evaluation/shock-room-form.php, UC2 : data-subject, 409 « bilan déjà enregistré ») :
// - le bloc d'authentification FACTICE du médecin ([data-evaluation-auth]) est placé dans une fenêtre modale
//   <dialog>, restée DANS le formulaire : ses champs (idPractitioner, password) partent avec la saisie ;
// - « Valider » vérifie d'abord les contrôles natifs de la saisie (date obligatoire, bornes), puis ouvre la
//   fenêtre ; « Confirmer et enregistrer » envoie le formulaire, que form.js poste en AJAX ;
// - après un refus (événement aura:form-errors de form.js, detail {status, data}) : la fenêtre reste ouverte si
//   l'erreur la concerne (médecin, mot de passe) ; sinon elle se ferme, un récapitulatif liste les champs à
//   corriger (lien vers chacun) et la saisie est conservée. Conflit 409 (modification concurrente) : bandeau
//   « Conflit de modification » avec le lien « Recharger les données à jour » ;
// - modification : les champs dont la valeur diffère de la valeur initiale (data-old) sont mis en évidence, et
//   leur nombre est rappelé dans la fenêtre ; sans changement, la fenêtre ne s'ouvre pas ;
// - les liens « Accès aux sections » ouvrent la section repliée visée avant d'y défiler ;
// - « DER : dépense énergétique au repos » est recalculée à chaque saisie du niveau d'agression : DER de base
//   (Harris et Benedict, calculée par le serveur, data-der-basal) × facteur ; en modification, la DER
//   enregistrée (data-der-saved) est gardée tant que le facteur est inchangé. Aperçu seulement : le serveur
//   refait le calcul à l'enregistrement.
// Sans JavaScript (ou sans <dialog>), le bloc reste visible en bas du formulaire : POST classique.
// Le serveur reste la garantie : ce script ne valide rien lui-même. Aucun appel réseau (form.js s'en charge).

(function () {
    const form = document.querySelector('form[data-evaluation-form]');
    if (!form) {
        return;
    }

    // Accès aux sections : ouvre le <details> visé.
    document.querySelectorAll('a[data-open-section]').forEach(link => {
        link.addEventListener('click', () => {
            const target = document.getElementById(link.hash.slice(1));
            if (target && target.tagName === 'DETAILS') {
                target.open = true;
            }
        });
    });

    // « 1,30 », « 1.3 » → 1.3 ; NaN si ce n'est pas un nombre.
    const decimal = value => Number.parseFloat(String(value).trim().replace(',', '.'));

    // Aperçu de la DER : DER de base × niveau d'agression, arrondie au kcal/j.
    const factorInput = form.querySelector('[data-der-factor]');
    const derOutput = form.querySelector('[data-der-output]');
    if (factorInput && derOutput) {
        const basal = Number.parseFloat(derOutput.dataset.derBasal);
        const saved = Number.parseInt(derOutput.dataset.derSaved || '', 10);
        const savedFactor = decimal(derOutput.dataset.derSavedFactor || '');
        const showDer = () => {
            const factor = decimal(factorInput.value);
            if (!Number.isNaN(saved) && factor === savedFactor) {
                derOutput.textContent = `${saved} kcal/j (enregistrée)`;
            } else if (Number.isNaN(basal)) {
                derOutput.textContent = 'Non calculable';
            } else if (factorInput.value.trim() === '' || Number.isNaN(factor) || !factorInput.checkValidity()) {
                derOutput.textContent = `Renseignez le niveau d'agression (DER de base : ${Math.round(basal)} kcal/j)`;
            } else if (factor < 1 || factor > 3) {
                // Bornes de EvaluationService::AGGRESSION_FACTOR (le serveur refuse en 422).
                derOutput.textContent = 'Niveau d\'agression hors bornes (de 1 à 3)';
            } else {
                derOutput.textContent = `${Math.round(basal * factor)} kcal/j`;
            }
        };
        factorInput.addEventListener('input', showDer);
        showDer();
    }

    // Modification (UC4) : valeurs initiales, par nom de champ.
    let initial = null;
    if (form.dataset.old) {
        try {
            initial = JSON.parse(form.dataset.old);
        } catch (e) {
            initial = null;
        }
    }

    // Champs saisis de l'évaluation (hors authentification et champs techniques).
    function editableControls() {
        return Array.from(form.elements).filter(control =>
            control.name && initial && Object.prototype.hasOwnProperty.call(initial, control.name)
        );
    }

    // Nombre saisi à la française ou non (« 13,2 », « 13.20 », « 045 ») : comparé par sa valeur.
    const NUMBER = /^\d+([.,]\d+)?$/;

    function isModified(control) {
        const before = initial[control.name] ?? '';
        const now = control.value.trim();
        if (NUMBER.test(before) && NUMBER.test(now)) {
            return decimal(before) !== decimal(now);
        }
        return before !== now;
    }

    function markModified(control) {
        const row = control.closest('.form-row');
        if (row) {
            row.classList.toggle('is-modified', isModified(control));
        }
    }

    function modifiedCount() {
        return editableControls().filter(isModified).length;
    }

    if (initial) {
        editableControls().forEach(control => {
            control.addEventListener('input', () => markModified(control));
            control.addEventListener('change', () => markModified(control));
            // Valeur reprise depuis le suivi des modifications (« Revenir à cette valeur ») : déjà modifiée.
            markModified(control);
        });
        // Section du champ repris ouverte, et curseur dans le champ.
        const restored = document.querySelector('[data-restored-field]');
        const restoredControl = restored
            ? form.querySelector(`[name="${CSS.escape(restored.dataset.restoredField)}"]`)
            : null;
        if (restoredControl) {
            const section = restoredControl.closest('details');
            if (section) {
                section.open = true;
            }
            restoredControl.focus({ preventScroll: true });
            restoredControl.scrollIntoView({ block: 'center' });
        }
    }

    const conflict = document.querySelector('[data-evaluation-conflict]');
    const summary = document.querySelector('[data-evaluation-errors]');

    // Récapitulatif des erreurs 422 hors fenêtre (retour PO : messages plus clairs) : l'erreur générale (ex.
    // évaluation vide) puis, pour chaque champ, « section › libellé : message », avec un lien qui ouvre la
    // section et place le focus sur le champ.
    function showSummary(errors) {
        if (!summary) {
            return;
        }
        summary.replaceChildren();
        const fields = Object.keys(errors).filter(name => {
            const control = form.querySelector(`[name="${CSS.escape(name)}"]`);
            return control && !control.closest('dialog');
        });
        const general = errors.form && !form.querySelector('[name="form"]') ? errors.form : null;
        if (fields.length === 0 && !general) {
            summary.hidden = true;
            return;
        }
        const title = document.createElement('p');
        title.className = 'evaluation-errors__title';
        const count = fields.length + (general ? 1 : 0);
        // Sujet du message : « L'évaluation » par défaut, « Le bilan de déchocage » (data-subject) pour l'UC2.
        const subject = form.dataset.subject || 'L\'évaluation';
        title.textContent = count > 1
            ? `${subject} n'a pas été enregistré${form.dataset.subject ? '' : 'e'} : ${count} points à corriger.`
            : `${subject} n'a pas été enregistré${form.dataset.subject ? '' : 'e'} : 1 point à corriger.`;
        const list = document.createElement('ul');
        if (general) {
            const item = document.createElement('li');
            item.textContent = general;
            list.appendChild(item);
        }
        fields.forEach(name => {
            const control = form.querySelector(`[name="${CSS.escape(name)}"]`);
            const label = control.id ? form.querySelector(`label[for="${CSS.escape(control.id)}"]`) : null;
            const section = control.closest('details[data-section-title]');
            const where = [
                section ? section.dataset.sectionTitle : null,
                label ? label.textContent.trim() : name,
            ].filter(Boolean).join(' › ');
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = control.id ? `#${control.id}` : '#evaluation-form';
            const strong = document.createElement('strong');
            strong.textContent = where;
            link.append(strong, ` : ${errors[name]}`);
            link.addEventListener('click', event => {
                event.preventDefault();
                if (section) {
                    section.open = true;
                }
                control.focus();
            });
            item.appendChild(link);
            list.appendChild(item);
        });
        summary.append(title, list);
        summary.hidden = false;
        summary.focus();
        summary.scrollIntoView({ block: 'start' });
    }

    const auth = form.querySelector('[data-evaluation-auth]');
    const validate = form.querySelector('[data-evaluation-validate]');
    if (!auth || !validate || typeof HTMLDialogElement !== 'function') {
        return;
    }

    const dialog = document.createElement('dialog');
    dialog.className = 'auth-dialog evaluation-auth-dialog';
    dialog.setAttribute('aria-labelledby', 'evaluation-auth-title');
    auth.parentNode.insertBefore(dialog, auth);
    dialog.appendChild(auth);
    auth.classList.add('auth-dialog__form');
    const actions = auth.querySelector('[data-evaluation-auth-actions]');
    if (actions) {
        actions.hidden = false;
    }
    // Le bouton de la page ouvre la fenêtre au lieu d'envoyer.
    validate.type = 'button';

    const dateInput = form.querySelector('[name="effectiveDateTime"]');
    const dateLabel = auth.querySelector('[data-evaluation-date]');
    const changesLabel = auth.querySelector('[data-evaluation-changes]');
    const practitioner = auth.querySelector('[name="idPractitioner"]');

    // « 2026-10-14T14:00 » (champ datetime-local) → « 14/10/2026 à 14:00 » ; valeur inattendue : telle quelle.
    function frenchDateTime(value) {
        const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})/.exec(value);
        return match ? `${match[3]}/${match[2]}/${match[1]} à ${match[4]}` : value;
    }

    // Contrôles natifs de la saisie, hors fenêtre (les champs de la fenêtre sont vérifiés à la confirmation).
    function firstInvalidOutsideDialog() {
        return Array.from(form.elements).find(control =>
            !dialog.contains(control) && typeof control.checkValidity === 'function' && !control.checkValidity()
        );
    }

    // Message près du bouton de validation (même emplacement que les erreurs hors champ de form.js).
    function showActionMessage(text) {
        const zone = form.querySelector('.evaluation-form__actions');
        zone.querySelectorAll('.form-error').forEach(el => el.remove());
        const p = document.createElement('p');
        p.className = 'form-error';
        p.setAttribute('role', 'alert');
        p.textContent = text;
        zone.appendChild(p);
    }

    validate.addEventListener('click', () => {
        const invalid = firstInvalidOutsideDialog();
        if (invalid) {
            // form-sections.js ouvre la section fautive sur l'événement « invalid ».
            invalid.reportValidity();
            return;
        }
        if (initial) {
            const count = modifiedCount();
            if (count === 0) {
                showActionMessage('Aucune modification à enregistrer : les valeurs sont celles de l\'évaluation.');
                return;
            }
            if (changesLabel) {
                changesLabel.textContent = count > 1 ? `${count} champs modifiés` : '1 champ modifié';
            }
        }
        if (dateInput && dateLabel) {
            dateLabel.textContent = frenchDateTime(dateInput.value);
        }
        dialog.showModal();
        (practitioner || auth.querySelector('input, select')).focus();
    });

    auth.querySelector('[data-auth-cancel]')?.addEventListener('click', () => dialog.close());

    form.addEventListener('aura:form-errors', event => {
        const detail = event.detail || {};
        const data = detail.data || {};
        const errors = data.errors || {};

        if (data.conflict && conflict) {
            // 409 : l'évaluation a changé depuis l'ouverture. Rien n'a été écrit ; la saisie reste à l'écran.
            dialog.close();
            if (summary) {
                summary.hidden = true;
            }
            // Bilan de déchocage déjà actif (UC2) : le lien mène au bilan existant.
            const existingLink = conflict.querySelector('[data-evaluation-conflict-link]');
            if (existingLink && data.existing) {
                existingLink.href = data.existing;
            }
            conflict.hidden = false;
            conflict.scrollIntoView({ block: 'center' });
            conflict.querySelector('a')?.focus();
            return;
        }
        if (dialog.open && dialog.querySelector('.has-error')) {
            dialog.querySelector('.has-error input, .has-error select')?.focus();
            return;
        }
        // Erreur de la saisie ou hors champ : on revient au formulaire, récapitulatif en tête.
        if (dialog.open) {
            dialog.close();
        }
        showSummary(errors);
        if (summary && summary.hidden) {
            const message = form.querySelector('.evaluation-form__actions .form-error');
            if (message) {
                message.scrollIntoView({ block: 'center' });
            }
        }
    });
})();

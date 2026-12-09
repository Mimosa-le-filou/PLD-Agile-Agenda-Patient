<?php

use Aura\Core\View;
use Aura\Domain\ClinicalImpressionNote;
use Aura\Service\EvaluationService;

/**
 * Section « Évaluations et suivi » du dossier du séjour :
 *  - UC3 (lecture seule, tous les praticiens) : évaluations actives du séjour, de la plus récente à la plus
 *    ancienne ; chacune se déplie (<details>) sur ses sections : examen et évaluation, un bloc par système
 *    renseigné, conclusion. État vide explicite avec raccourcis vers la création ;
 *  - UC1 : bouton « Nouvelle évaluation » (séjour en cours seulement) ;
 *  - UC2 : bouton « Bilan de déchocage » (séjour en cours sans bilan de déchocage actif ; sinon lien vers le bilan
 *    existant, un seul par séjour) ;
 *  - UC6 : un bilan de déchocage se déplie lui aussi, en lecture seule, sur les blocs de l'écran du service
 *    (EvaluationService::present() → ShockRoomService::presentSections()) ;
 *  - UC4 / UC7 : bouton « Modifier », vers le formulaire pré-rempli de l'évaluation classique ou du bilan ;
 *  - UC5 / UC8 : « Supprimer… » : formulaire de confirmation avec l'authentification factice du médecin (POST
 *    /evaluations/delete ou /evaluations/shock-room/delete, jeton CSRF). evaluation-delete.js le présente dans une
 *    fenêtre modale et l'envoie en AJAX ; sans JavaScript, il s'ouvre sous la carte et part en POST classique ;
 *  - suivi des modifications (retours PO) : sous chaque évaluation, qui l'a créée, modifiée, supprimée ou
 *    restaurée, quand, et pour chaque champ modifié l'ancienne et la nouvelle valeur, avec « Revenir à cette
 *    valeur » (formulaire de modification pré-rempli avec l'ancienne valeur) ;
 *  - retour PO du 02/12/2026 : observations complémentaires (retour d'analyses, réaction au traitement), ajoutées
 *    après coup par un médecin ; diagnostics posés à l'issue de l'évaluation, rappelés dans sa conclusion, et
 *    « Poser un diagnostic » depuis l'évaluation (US-07) ; journal des évaluations supprimées (repliées, en
 *    lecture seule, avec leur suivi et la restauration en cas d'erreur).
 * Modifier, supprimer, restaurer, compléter et diagnostiquer sont réservés aux médecins : l'application n'a pas
 * encore de connexion, les boutons sont donc visibles de tous mais l'action exige un médecin de la liste habilitée
 * (403 sinon). Soignants et externes consultent en lecture seule. dialog-form.js présente les petits formulaires
 * (observation, diagnostic, restauration) dans une fenêtre modale ; form.js les envoie en AJAX. Inclus par
 * pages/episode/record.php.
 *
 * @var list<array<string, mixed>> $evaluations vue-modèle de EvaluationService::history() (+ diagnoses)
 * @var ?array<string, mixed> $savedEvaluation évaluation qui vient d'être enregistrée ou modifiée, null sinon
 * @var ?int $evaluationChanges nombre de champs modifiés si $savedEvaluation vient d'être modifiée (UC4, UC7)
 * @var bool $evaluationRestored $savedEvaluation vient d'être restaurée
 * @var bool $evaluationNoteAdded une observation complémentaire vient d'être ajoutée à $savedEvaluation
 * @var bool $evaluationRemoved une évaluation vient d'être supprimée (retour sans JavaScript, UC5, UC8)
 * @var list<array<string, mixed>> $removedEvaluations vue-modèle de EvaluationService::removedHistory()
 * @var ?array<string, mixed> $diagnosisBlock vue-modèle de DiagnosisService::forEpisode(), null sans diagnostics
 * @var array<string, string> $doctors médecins habilités : idPractitioner => « Dr Prénom Nom »
 * @var string $csrfToken jeton CSRF de la session
 * @var int $idEpisodeOfCare
 * @var bool $ongoing séjour en cours : création possible
 */
$evaluationChanges = $evaluationChanges ?? null;
$evaluationRestored = $evaluationRestored ?? false;
$evaluationNoteAdded = $evaluationNoteAdded ?? false;
$evaluationRemoved = $evaluationRemoved ?? false;
$removedEvaluations = $removedEvaluations ?? [];
$diagnosisBlock = $diagnosisBlock ?? null;
$doctors = $doctors ?? [];
$csrfToken = $csrfToken ?? '';
$count = count($evaluations);
$newUrl = '/evaluations/new?idEpisodeOfCare=' . $idEpisodeOfCare;
$shockRoomUrl = '/evaluations/shock-room/new?idEpisodeOfCare=' . $idEpisodeOfCare;
// Bilan de déchocage actif du séjour (au plus un, contrainte uq_clinicalimpression_shockroom) : pas de second.
$activeShockRoom = null;
foreach ($evaluations as $item) {
    if ($item['kind'] === 'SHOCK_ROOM') {
        $activeShockRoom = $item;
        break;
    }
}
// Sections en lecture seule d'une évaluation (active ou supprimée).
$renderSections = static function (array $sections): string {
    $html = '';
    foreach ($sections as $section) {
        if ($section['lines'] === []) {
            continue;
        }
        $html .= '<section class="evaluation-card__section"><h4>' . View::e($section['title']) . '</h4><dl>';
        foreach ($section['lines'] as $line) {
            $html .= '<dt>' . View::e($line['label']) . '</dt><dd>' . View::e($line['value']) . '</dd>';
        }
        $html .= '</dl></section>';
    }

    return $html;
};
?>
<section class="record-evaluations" aria-labelledby="titre-evaluations" data-evaluation-history>
    <div class="record-evaluations__header">
        <div>
            <h2 class="record-subtitle" id="titre-evaluations">Évaluations et suivi</h2>
            <p class="record-evaluations__count" data-evaluation-count>
                Historique du séjour · <?= View::e($count) ?>
                évaluation<?= $count > 1 ? 's' : '' ?> enregistrée<?= $count > 1 ? 's' : '' ?>
            </p>
        </div>
        <?php if ($ongoing) : ?>
            <p class="page-actions">
                <a class="button" href="<?= View::e($newUrl) ?>">
                    <?= View::render('components/icon', ['name' => 'plus']) ?>
                    Nouvelle évaluation
                </a>
                <?php if ($activeShockRoom === null) : ?>
                    <a class="button button--secondary" href="<?= View::e($shockRoomUrl) ?>">
                        <?= View::render('components/icon', ['name' => 'plus']) ?>
                        Bilan de déchocage
                    </a>
                <?php else : ?>
                    <a class="button button--secondary" href="#evaluation-<?= View::e($activeShockRoom['id']) ?>"
                       title="Un seul bilan de déchocage actif par séjour">
                        Bilan de déchocage saisi
                    </a>
                <?php endif; ?>
            </p>
        <?php else : ?>
            <p class="record-evaluations__closed">Séjour en cours requis pour créer une évaluation.</p>
        <?php endif; ?>
    </div>

    <?php if ($savedEvaluation !== null && $evaluationChanges !== null) : ?>
        <p class="b3-success record-evaluations__saved" role="status">
            <?= View::render('components/icon', ['name' => 'circle-check']) ?>
            <?= $savedEvaluation['kind'] === 'SHOCK_ROOM' ? 'Bilan de déchocage' : 'Évaluation' ?>
            du <?= View::e($savedEvaluation['effectiveDateTime']) ?> modifié<?=
                $savedEvaluation['kind'] === 'SHOCK_ROOM' ? '' : 'e' ?> :
            <?= View::e($evaluationChanges) ?> champ<?= $evaluationChanges > 1 ? 's' : '' ?>
            mis à jour et tracé<?= $evaluationChanges > 1 ? 's' : '' ?>.
        </p>
    <?php elseif ($savedEvaluation !== null && $evaluationRestored) : ?>
        <p class="b3-success record-evaluations__saved" role="status">
            <?= View::render('components/icon', ['name' => 'circle-check']) ?>
            <?= View::e($savedEvaluation['title']) ?> du <?= View::e($savedEvaluation['effectiveDateTime']) ?>
            restauré<?= $savedEvaluation['kind'] === 'SHOCK_ROOM' ? '' : 'e' ?> : la restauration est tracée dans
            son suivi des modifications.
        </p>
    <?php elseif ($savedEvaluation !== null && $evaluationNoteAdded) : ?>
        <p class="b3-success record-evaluations__saved" role="status">
            <?= View::render('components/icon', ['name' => 'circle-check']) ?>
            Observation complémentaire ajoutée à « <?= View::e($savedEvaluation['title']) ?> » du
            <?= View::e($savedEvaluation['effectiveDateTime']) ?>.
        </p>
    <?php elseif ($savedEvaluation !== null) : ?>
        <p class="b3-success record-evaluations__saved" role="status">
            <?= View::render('components/icon', ['name' => 'circle-check']) ?>
            <?= $savedEvaluation['kind'] === 'SHOCK_ROOM'
                ? 'Bilan de déchocage enregistré le'
                : 'Évaluation ' . View::e(mb_strtolower($savedEvaluation['kindLabel'])) . ' enregistrée le' ?>
            <?= View::e($savedEvaluation['recordedAt'] ?? '') ?> par <?= View::e($savedEvaluation['practitioner']) ?>.
        </p>
    <?php endif; ?>
    <?php /* Message de suppression : rendu ici sans JavaScript (redirection), rempli par evaluation-delete.js. */ ?>
    <p class="b3-success record-evaluations__saved" role="status" data-evaluation-removed
        <?= $evaluationRemoved ? '' : ' hidden' ?>>
        <?= View::render('components/icon', ['name' => 'circle-check']) ?>
        <span data-evaluation-removed-text>Évaluation supprimée de l'historique. Elle reste conservée et tracée
            (RG10), dans « Évaluations supprimées » en bas de la section.</span>
    </p>

    <?php /* État vide : affiché d'emblée sans évaluation, ou par evaluation-delete.js après la dernière
             suppression. */ ?>
    <div data-evaluation-empty<?= $evaluations === [] ? '' : ' hidden' ?>>
        <?= View::render('components/empty_state', [
            'title' => 'Aucune évaluation enregistrée pour ce séjour.',
            'text' => $ongoing
                ? 'Commencez par l\'évaluation médicale classique par systèmes ou, pour une admission en urgence '
                    . 'vitale après SMUR / SAMU, par le bilan de déchocage.'
                : 'Le séjour est clos : aucune évaluation ne peut plus y être créée.',
            'icon' => 'clipboard-list',
        ]) ?>
        <?php if ($ongoing) : ?>
            <p class="record-evaluations__shortcut">
                <a class="button button--secondary" href="<?= View::e($newUrl) ?>">
                    <?= View::render('components/icon', ['name' => 'plus']) ?>
                    Nouvelle évaluation classique
                </a>
                <?php if ($activeShockRoom === null) : ?>
                    <a class="button button--secondary" href="<?= View::e($shockRoomUrl) ?>">
                        <?= View::render('components/icon', ['name' => 'plus']) ?>
                        Nouveau bilan de déchocage
                    </a>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>

    <?php if ($evaluations !== []) : ?>
        <div class="record-evaluations__list-header" data-evaluation-list-header>
            <h3>Toutes les évaluations du séjour</h3>
            <span>Du plus récent au plus ancien</span>
        </div>
        <ul class="evaluation-cards">
            <?php foreach ($evaluations as $evaluation) : ?>
                <?php
                $isSaved = $savedEvaluation !== null && $savedEvaluation['id'] === $evaluation['id'];
                $cardId = 'evaluation-' . $evaluation['id'];
                $editable = $evaluation['editable'] ?? false;
                $isShockRoom = $evaluation['kind'] === 'SHOCK_ROOM';
                $subject = $isShockRoom ? 'le bilan de déchocage' : 'l\'évaluation';
                $notes = $evaluation['notes'] ?? [];
                $linkedDiagnoses = $evaluation['diagnoses'] ?? [];
                ?>
                <li data-evaluation-item="<?= View::e($evaluation['id']) ?>">
                    <details class="evaluation-card" id="<?= View::e($cardId) ?>"
                        <?= $isSaved ? ' open' : '' ?>>
                        <summary>
                            <span class="evaluation-card__meta">
                                <span class="label evaluation-card__kind evaluation-card__kind--<?=
                                    View::e(strtolower($evaluation['kind'])) ?>"><?=
                                    View::e($evaluation['kindLabel']) ?></span>
                                <strong class="evaluation-card__date"><?=
                                    View::e($evaluation['effectiveDateTime']) ?></strong>
                                <span class="evaluation-card__author"><?= View::e($evaluation['practitioner']) ?></span>
                                <?php if ($evaluation['igs2'] !== null) : ?>
                                    <span class="evaluation-card__score">IGS II <?=
                                        View::e($evaluation['igs2']) ?></span>
                                <?php elseif ($evaluation['der'] !== null) : ?>
                                    <span class="evaluation-card__score">DER : <?= View::e($evaluation['der']) ?></span>
                                <?php endif; ?>
                                <?php if (($evaluation['modified'] ?? null) !== null) : ?>
                                    <span class="label evaluation-card__modified">Modifiée<?=
                                        ($evaluation['modificationCount'] ?? 0) > 1
                                            ? ' ' . View::e($evaluation['modificationCount']) . ' fois'
                                            : '' ?></span>
                                <?php endif; ?>
                                <?php if ($notes !== []) : ?>
                                    <span class="label evaluation-card__notes-count"><?= View::e(count($notes)) ?>
                                        observation<?= count($notes) > 1 ? 's' : '' ?>
                                        complémentaire<?= count($notes) > 1 ? 's' : '' ?></span>
                                <?php endif; ?>
                                <?php foreach ($linkedDiagnoses as $diagnosis) : ?>
                                    <span class="diagnosis-status diagnosis-status--<?=
                                        View::e(strtolower($diagnosis['status'])) ?>"><?=
                                        View::e($diagnosis['pathology']) ?> · <?=
                                        View::e($diagnosis['statusLabel']) ?></span>
                                <?php endforeach; ?>
                            </span>
                            <span class="evaluation-card__title"><?= View::e($evaluation['title']) ?></span>
                            <?php if ($evaluation['headline'] !== null) : ?>
                                <span class="evaluation-card__headline"><?= View::e($evaluation['headline']) ?></span>
                            <?php endif; ?>
                        </summary>
                        <div class="evaluation-card__body">
                            <p class="evaluation-card__readonly">
                                Lecture seule · données enregistrées et horodatées
                                <?php if (($evaluation['modified'] ?? null) !== null) : ?>
                                    · dernière modification le <?= View::e($evaluation['modified']) ?>
                                <?php endif; ?>
                            </p>
                            <?= $renderSections($evaluation['sections']) ?>

                            <?php /* Conclusion (retour PO) : diagnostics posés à l'issue de l'évaluation, qui
                                     guident la prescription. */ ?>
                            <?php if ($diagnosisBlock !== null) : ?>
                                <section class="evaluation-card__section evaluation-card__diagnoses">
                                    <h4>Diagnostics retenus à l'issue de <?= View::e($subject) ?></h4>
                                    <?php if ($linkedDiagnoses === []) : ?>
                                        <p class="not-recorded">Aucun diagnostic posé à l'issue de <?=
                                            View::e($subject) ?>.</p>
                                    <?php else : ?>
                                        <ul>
                                            <?php foreach ($linkedDiagnoses as $diagnosis) : ?>
                                                <li><a href="#diagnosis-<?= View::e($diagnosis['id']) ?>"><?=
                                                    View::e($diagnosis['pathology']) ?></a>
                                                    <span class="diagnosis-status diagnosis-status--<?=
                                                        View::e(strtolower($diagnosis['status'])) ?>"><?=
                                                        View::e($diagnosis['statusLabel']) ?></span></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </section>
                            <?php endif; ?>

                            <?php /* Observations complémentaires (retour PO) : ajoutées après coup, datées et
                                     signées, sans modifier l'évaluation. */ ?>
                            <?php if ($notes !== []) : ?>
                                <section class="evaluation-card__section evaluation-notes">
                                    <h4>Observations complémentaires</h4>
                                    <ol class="evaluation-notes__list">
                                        <?php foreach ($notes as $note) : ?>
                                            <li class="evaluation-notes__item">
                                                <p class="evaluation-notes__head">
                                                    <span class="label evaluation-notes__kind
                                                        evaluation-notes__kind--<?=
                                                        View::e(strtolower($note['kind'])) ?>"><?=
                                                        View::e($note['kindLabel']) ?></span>
                                                    le <?= View::e($note['date']) ?> par
                                                    <strong><?= View::e($note['author']) ?></strong>
                                                </p>
                                                <p class="evaluation-notes__text"><?= View::e($note['text']) ?></p>
                                            </li>
                                        <?php endforeach; ?>
                                    </ol>
                                </section>
                            <?php endif; ?>

                            <?php
                            /* Suivi des modifications (retours PO) : qui a fait quoi, quand, avec l'ancienne et la
                               nouvelle valeur de chaque champ, et « Revenir à cette valeur ». Visible de tous. */
                            $trail = $evaluation['trail'] ?? [];
                            ?>
                            <?php if ($trail !== []) : ?>
                                <?= View::render('components/evaluation_trail', [
                                    'trail' => $trail,
                                    'open' => $isSaved && $evaluationChanges !== null,
                                    'editUrl' => $editable ? ($evaluation['editUrl'] ?? null) : null,
                                ]) ?>
                            <?php endif; ?>

                            <?php if ($isShockRoom) : ?>
                                <p class="evaluation-card__readonly">Un seul bilan de déchocage actif par séjour :
                                    complétez-le ou corrigez-le avec « Modifier ».</p>
                            <?php endif; ?>
                            <?php if ($editable) : ?>
                                <div class="evaluation-card__actions">
                                    <span class="evaluation-card__actions-help">Réservé aux médecins</span>
                                    <?php /* Observation complémentaire : retour d'analyses, réaction au
                                             traitement. */ ?>
                                    <details class="dialog-form" data-dialog-form>
                                        <summary class="button button--secondary">
                                            <?= View::render('components/icon', ['name' => 'plus']) ?>
                                            Ajouter une observation<span class="sr-only"> à <?=
                                                View::e($subject) ?> du <?=
                                                View::e($evaluation['effectiveDateTime']) ?></span>
                                        </summary>
                                        <form class="dialog-form__form" method="post" action="/evaluations/notes/create"
                                              data-ajax aria-labelledby="<?= View::e($cardId) ?>-note-title">
                                            <h3 class="dialog-form__title" id="<?= View::e($cardId) ?>-note-title">
                                                Ajouter une observation complémentaire</h3>
                                            <p class="dialog-form__summary">
                                                <strong><?= View::e($evaluation['title']) ?></strong> du
                                                <?= View::e($evaluation['effectiveDateTime']) ?>. L'évaluation n'est
                                                pas modifiée : l'observation s'y ajoute, datée et signée.
                                            </p>
                                            <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
                                            <input type="hidden" name="id" value="<?= View::e($evaluation['id']) ?>">
                                            <?= View::render('components/field', ['field' => [
                                                'name' => 'kind', 'id' => $cardId . '-note-kind',
                                                'label' => 'Type d\'observation', 'type' => 'radio',
                                                'options' => ClinicalImpressionNote::KINDS, 'required' => true,
                                                'value' => ClinicalImpressionNote::KIND_ANALYSIS_RESULT, 'error' => '',
                                            ]]) ?>
                                            <?= View::render('components/field', ['field' => [
                                                'name' => 'text', 'id' => $cardId . '-note-text',
                                                'label' => 'Observation', 'type' => 'textarea', 'required' => true,
                                                'value' => '', 'error' => '',
                                                'placeholder' => 'ex. Scanner de contrôle : pas de saignement actif.',
                                                'attributes' => [
                                                    'rows' => '4',
                                                    'maxlength' => (string) EvaluationService::NOTE_MAX_LENGTH,
                                                ],
                                            ]]) ?>
                                            <?= View::render('components/doctor_auth', [
                                                'idPrefix' => $cardId . '-note', 'doctors' => $doctors,
                                            ]) ?>
                                            <div class="form-actions auth-dialog__actions">
                                                <button type="button" class="button button--secondary"
                                                        data-dialog-cancel hidden>Annuler</button>
                                                <button type="submit" class="button">Ajouter l'observation</button>
                                            </div>
                                        </form>
                                    </details>
                                    <?php if (
                                        $diagnosisBlock !== null && $ongoing && $diagnosisBlock['pathologies'] !== []
) : ?>
                                        <?= View::render('components/diagnosis_create_form', [
                                            'idEpisodeOfCare' => $idEpisodeOfCare,
                                            'idPrefix' => $cardId . '-diagnosis',
                                            'pathologies' => $diagnosisBlock['pathologies'],
                                            'statuses' => $diagnosisBlock['statuses'],
                                            'doctors' => $doctors,
                                            'csrfToken' => $csrfToken,
                                            'idClinicalImpression' => $evaluation['id'],
                                            'origin' => $evaluation['title'] . ' du '
                                                . $evaluation['effectiveDateTime'],
                                            'buttonLabel' => 'Poser un diagnostic',
                                        ]) ?>
                                    <?php endif; ?>
                                    <a class="button button--secondary"
                                       href="<?= View::e($evaluation['editUrl']) ?>">
                                        <?= View::render('components/icon', ['name' => 'pen-line']) ?>
                                        Modifier<span class="sr-only"> <?= View::e($subject) ?> du <?=
                                            View::e($evaluation['effectiveDateTime']) ?></span>
                                    </a>
                                    <?php /* Sans JavaScript : le formulaire se déplie ici. Avec : evaluation-delete.js
                                             l'ouvre dans une fenêtre modale. */ ?>
                                    <details class="evaluation-delete" data-evaluation-delete>
                                        <summary class="button button--danger">
                                            <?= View::render('components/icon', ['name' => 'trash']) ?>
                                            Supprimer…<span class="sr-only"> <?= View::e($subject) ?> du <?=
                                                View::e($evaluation['effectiveDateTime']) ?></span>
                                        </summary>
                                        <form class="evaluation-delete__form" method="post"
                                              action="<?= View::e($evaluation['deleteUrl']) ?>"
                                              data-evaluation-delete-form
                                              aria-labelledby="<?= View::e($cardId) ?>-delete-title">
                                            <h3 class="evaluation-delete__title"
                                                id="<?= View::e($cardId) ?>-delete-title">Supprimer <?=
                                                View::e($subject) ?></h3>
                                            <p class="evaluation-delete__summary">
                                                <strong><?= View::e($evaluation['title']) ?></strong> du
                                                <?= View::e($evaluation['effectiveDateTime']) ?>,
                                                <?= View::e($evaluation['practitioner']) ?>.
                                            </p>
                                            <p class="evaluation-delete__warning">
                                                <?= View::render('components/icon', ['name' => 'circle-alert']) ?>
                                                À réserver à une saisie erronée (ex. mauvais dossier). Elle
                                                disparaîtra de l'historique mais restera conservée en base,
                                                tracée à votre nom (RG10) et consultable dans « Évaluations
                                                supprimées », d'où elle pourra être restaurée.<?= $isShockRoom
                                                    ? ' Un nouveau bilan de déchocage pourra être saisi.'
                                                    : '' ?>
                                            </p>
                                            <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
                                            <input type="hidden" name="id" value="<?= View::e($evaluation['id']) ?>">
                                            <?= View::render('components/field', ['field' => [
                                                'name' => 'idPractitioner', 'id' => $cardId . '-delete-doctor',
                                                'label' => 'Médecin', 'type' => 'select', 'options' => $doctors,
                                                'empty' => 'Choisir le médecin', 'required' => true,
                                                'value' => '', 'error' => '',
                                            ]]) ?>
                                            <?= View::render('components/field', ['field' => [
                                                'name' => 'password', 'id' => $cardId . '-delete-password',
                                                'label' => 'Mot de passe', 'type' => 'password', 'required' => true,
                                                'value' => '', 'error' => '',
                                                'attributes' => ['autocomplete' => 'off'],
                                            ]]) ?>
                                            <?= View::render('components/field', ['field' => [
                                                'name' => 'reason', 'id' => $cardId . '-delete-reason',
                                                'label' => 'Motif (facultatif)', 'type' => 'text', 'value' => '',
                                                'error' => '', 'placeholder' => 'saisie dans le mauvais dossier',
                                                'attributes' => [
                                                    'maxlength' => (string) EvaluationService::REASON_MAX_LENGTH,
                                                ],
                                            ]]) ?>
                                            <p class="auth-dialog__notice">
                                                <?= View::render('components/icon', ['name' => 'info']) ?>
                                                Authentification de démonstration : le mot de passe n'est pas
                                                vérifié.
                                            </p>
                                            <div class="form-actions auth-dialog__actions">
                                                <button type="button" class="button button--secondary"
                                                        data-evaluation-delete-cancel hidden>Annuler</button>
                                                <button type="submit" class="button button--danger">
                                                    Confirmer la suppression
                                                </button>
                                            </div>
                                        </form>
                                    </details>
                                </div>
                            <?php endif; ?>
                        </div>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php /* Journal des évaluations supprimées (retour PO du 02/12/2026 : « mettre quelque part que ça a été
             supprimé ») : lecture seule, contenu au moment de la suppression, suivi complet, et restauration en cas
             d'erreur (POST /evaluations/restore, authentification factice). */ ?>
    <?php if ($removedEvaluations !== []) : ?>
        <details class="record-removed" id="titre-evaluations-supprimees"<?= $evaluationRemoved ? ' open' : '' ?>>
            <summary>Évaluations supprimées (<?= View::e(count($removedEvaluations)) ?>)</summary>
            <p class="record-removed__help">Conservées en base et tracées (RG10). En cas de suppression par erreur, un
                médecin peut les restaurer.</p>
            <ul class="evaluation-cards">
                <?php foreach ($removedEvaluations as $evaluation) : ?>
                    <?php $cardId = 'evaluation-supprimee-' . $evaluation['id']; ?>
                    <li data-removed-evaluation="<?= View::e($evaluation['id']) ?>">
                        <details class="evaluation-card evaluation-card--removed" id="<?= View::e($cardId) ?>">
                            <summary>
                                <span class="evaluation-card__meta">
                                    <span class="label evaluation-card__kind evaluation-card__kind--<?=
                                        View::e(strtolower($evaluation['kind'])) ?>"><?=
                                        View::e($evaluation['kindLabel']) ?></span>
                                    <strong class="evaluation-card__date"><?=
                                        View::e($evaluation['effectiveDateTime']) ?></strong>
                                    <span class="evaluation-card__author"><?=
                                        View::e($evaluation['practitioner']) ?></span>
                                    <span class="label evaluation-card__removed">Supprimée le <?=
                                        View::e($evaluation['removedAt']) ?><?= $evaluation['removedBy'] !== null
                                            ? ' par ' . View::e($evaluation['removedBy']) : '' ?></span>
                                </span>
                                <span class="evaluation-card__title"><?= View::e($evaluation['title']) ?></span>
                                <?php if ($evaluation['removalDetail'] !== null) : ?>
                                    <span class="evaluation-card__headline"><?=
                                        View::e($evaluation['removalDetail']) ?></span>
                                <?php endif; ?>
                            </summary>
                            <div class="evaluation-card__body">
                                <p class="evaluation-card__readonly">Lecture seule · contenu au moment de la
                                    suppression</p>
                                <?= $renderSections($evaluation['sections']) ?>
                                <?php if ($evaluation['trail'] !== []) : ?>
                                    <?= View::render('components/evaluation_trail', [
                                        'trail' => $evaluation['trail'],
                                    ]) ?>
                                <?php endif; ?>
                                <div class="evaluation-card__actions">
                                    <span class="evaluation-card__actions-help">Réservé aux médecins</span>
                                    <details class="dialog-form" data-dialog-form>
                                        <summary class="button button--secondary">
                                            <?= View::render('components/icon', ['name' => 'history']) ?>
                                            Restaurer…<span class="sr-only"> <?= View::e($evaluation['title']) ?> du
                                                <?= View::e($evaluation['effectiveDateTime']) ?></span>
                                        </summary>
                                        <form class="dialog-form__form" method="post" action="/evaluations/restore"
                                              data-ajax aria-labelledby="<?= View::e($cardId) ?>-restore-title">
                                            <h3 class="dialog-form__title" id="<?= View::e($cardId) ?>-restore-title">
                                                Restaurer <?= $evaluation['kind'] === 'SHOCK_ROOM'
                                                    ? 'le bilan de déchocage' : 'l\'évaluation' ?></h3>
                                            <p class="dialog-form__summary">
                                                <strong><?= View::e($evaluation['title']) ?></strong> du
                                                <?= View::e($evaluation['effectiveDateTime']) ?>, supprimé<?=
                                                    $evaluation['kind'] === 'SHOCK_ROOM' ? '' : 'e' ?> le
                                                <?= View::e($evaluation['removedAt']) ?>. Elle reviendra dans
                                                l'historique ; la restauration est tracée à votre nom.
                                            </p>
                                            <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
                                            <input type="hidden" name="id" value="<?= View::e($evaluation['id']) ?>">
                                            <?= View::render('components/doctor_auth', [
                                                'idPrefix' => $cardId . '-restore', 'doctors' => $doctors,
                                            ]) ?>
                                            <div class="form-actions auth-dialog__actions">
                                                <button type="button" class="button button--secondary"
                                                        data-dialog-cancel hidden>Annuler</button>
                                                <button type="submit" class="button">Confirmer la restauration</button>
                                            </div>
                                        </form>
                                    </details>
                                </div>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <p class="record-evaluations__note">Seules les évaluations non supprimées sont dans l'historique ; les
        évaluations supprimées restent consultables en bas de la section. Les actions médicales sont tracées au nom
        du praticien.</p>
</section>

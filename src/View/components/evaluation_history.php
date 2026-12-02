<?php

use Aura\Core\View;
use Aura\Service\EvaluationService;

/**
 * Section « Évaluations et suivi » du dossier du séjour :
 *  - UC3 (lecture seule, tous les praticiens) : évaluations actives du séjour, de la plus récente à la plus
 *    ancienne ; chacune se déplie (<details>) sur ses sections : examen et évaluation, un bloc par système
 *    renseigné, conclusion. Les évaluations supprimées (removedAt) ne sont jamais affichées. État vide explicite
 *    avec raccourci vers la création ;
 *  - UC1 : bouton « Nouvelle évaluation » (séjour en cours seulement) ;
 *  - UC2 : bouton « Bilan de déchocage » (séjour en cours sans bilan de déchocage actif ; sinon lien vers le bilan
 *    existant, un seul par séjour) ;
 *  - UC6 : un bilan de déchocage se déplie lui aussi, en lecture seule, sur les blocs de l'écran du service
 *    (EvaluationService::present() → ShockRoomService::presentSections()) ;
 *  - UC4 : bouton « Modifier » d'une évaluation classique, vers le formulaire pré-rempli ;
 *  - suivi des modifications (retour PO) : sous chaque évaluation, qui l'a créée puis modifiée, quand, et pour
 *    chaque champ modifié l'ancienne et la nouvelle valeur (traces AuditEvent, lecture seule) ;
 *  - UC5 : « Supprimer… » d'une évaluation classique : formulaire de confirmation avec l'authentification
 *    factice du médecin (POST /evaluations/delete, jeton CSRF). evaluation-delete.js le présente dans une
 *    fenêtre modale, l'envoie en AJAX et retire la carte de l'historique ; sans JavaScript, il s'ouvre sous la
 *    carte et part en POST classique.
 * Modifier et supprimer sont réservés aux médecins : l'application n'a pas encore de connexion, les boutons sont
 * donc visibles de tous mais l'action exige un médecin de la liste habilitée (403 sinon). Soignants et externes
 * consultent en lecture seule. Inclus par pages/episode/record.php.
 *
 * @var list<array<string, mixed>> $evaluations vue-modèle de EvaluationService::history()
 * @var ?array<string, mixed> $savedEvaluation évaluation qui vient d'être enregistrée ou modifiée, null sinon
 * @var ?int $evaluationChanges nombre de champs modifiés si $savedEvaluation vient d'être modifiée (UC4)
 * @var bool $evaluationRemoved une évaluation vient d'être supprimée (retour sans JavaScript, UC5)
 * @var array<string, string> $doctors médecins habilités : idPractitioner => « Dr Prénom Nom »
 * @var string $csrfToken jeton CSRF de la session
 * @var int $idEpisodeOfCare
 * @var bool $ongoing séjour en cours : création possible
 */
$evaluationChanges = $evaluationChanges ?? null;
$evaluationRemoved = $evaluationRemoved ?? false;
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
            Évaluation du <?= View::e($savedEvaluation['effectiveDateTime']) ?> modifiée :
            <?= View::e($evaluationChanges) ?> champ<?= $evaluationChanges > 1 ? 's' : '' ?>
            mis à jour et tracé<?= $evaluationChanges > 1 ? 's' : '' ?>.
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
            (RG10).</span>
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
                            <?php foreach ($evaluation['sections'] as $section) : ?>
                                <?php if ($section['lines'] === []) {
                                    continue;
                                } ?>
                                <section class="evaluation-card__section">
                                    <h4><?= View::e($section['title']) ?></h4>
                                    <dl>
                                        <?php foreach ($section['lines'] as $line) : ?>
                                            <dt><?= View::e($line['label']) ?></dt>
                                            <dd><?= View::e($line['value']) ?></dd>
                                        <?php endforeach; ?>
                                    </dl>
                                </section>
                            <?php endforeach; ?>

                            <?php
                            /* Suivi des modifications (retour PO) : qui a fait quoi, quand, avec l'ancienne et la
                               nouvelle valeur de chaque champ. Lecture seule, visible de tous les praticiens. */
                            $trail = $evaluation['trail'] ?? [];
                            ?>
                            <?php if ($trail !== []) : ?>
                                <?= View::render('components/evaluation_trail', [
                                    'trail' => $trail,
                                    'open' => $isSaved && $evaluationChanges !== null,
                                ]) ?>
                            <?php endif; ?>

                            <?php if ($evaluation['kind'] === 'SHOCK_ROOM') : ?>
                                <p class="evaluation-card__readonly">Un seul bilan de déchocage actif par séjour. Sa
                                    modification et sa suppression arriveront dans une prochaine version.</p>
                            <?php endif; ?>
                            <?php if ($editable) : ?>
                                <div class="evaluation-card__actions">
                                    <span class="evaluation-card__actions-help">Réservé aux médecins</span>
                                    <a class="button button--secondary"
                                       href="/evaluations/edit?id=<?= View::e($evaluation['id']) ?>">
                                        <?= View::render('components/icon', ['name' => 'pen-line']) ?>
                                        Modifier<span class="sr-only"> l'évaluation du <?=
                                            View::e($evaluation['effectiveDateTime']) ?></span>
                                    </a>
                                    <?php /* Sans JavaScript : le formulaire se déplie ici. Avec : evaluation-delete.js
                                             l'ouvre dans une fenêtre modale. */ ?>
                                    <details class="evaluation-delete" data-evaluation-delete>
                                        <summary class="button button--danger">
                                            <?= View::render('components/icon', ['name' => 'trash']) ?>
                                            Supprimer…<span class="sr-only"> l'évaluation du <?=
                                                View::e($evaluation['effectiveDateTime']) ?></span>
                                        </summary>
                                        <form class="evaluation-delete__form" method="post" action="/evaluations/delete"
                                              data-evaluation-delete-form
                                              aria-labelledby="<?= View::e($cardId) ?>-delete-title">
                                            <h3 class="evaluation-delete__title"
                                                id="<?= View::e($cardId) ?>-delete-title">Supprimer l'évaluation</h3>
                                            <p class="evaluation-delete__summary">
                                                <strong><?= View::e($evaluation['title']) ?></strong> du
                                                <?= View::e($evaluation['effectiveDateTime']) ?>,
                                                <?= View::e($evaluation['practitioner']) ?>.
                                            </p>
                                            <p class="evaluation-delete__warning">
                                                <?= View::render('components/icon', ['name' => 'circle-alert']) ?>
                                                À réserver à une évaluation saisie par erreur (ex. mauvais dossier).
                                                Elle disparaîtra de l'historique mais restera conservée en base et
                                                tracée à votre nom (RG10).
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
    <p class="record-evaluations__note">Seules les évaluations non supprimées sont affichées. Les actions médicales
        sont tracées au nom du praticien.</p>
</section>

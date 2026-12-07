<?php

use Aura\Core\View;
use Aura\Service\DiagnosisService;

/**
 * Bloc « Diagnostics du séjour » du dossier (US-07 ; retour PO du 02/12/2026 : « diagnostic après une
 * évaluation, relié à une pathologie, pour guider le diagnostic et la prescription ») :
 *  - diagnostics actifs, du plus récent au plus ancien : pathologie, badge de statut (Provisoire, Confirmé, Résolu,
 *    Écarté), évaluation d'origine, note, suivi (traces AuditEvent) ;
 *  - changement rapide de statut (changements admis seulement) et retrait (suppression logique), chacun avec
 *    l'authentification factice d'un médecin et le jeton CSRF (POST /diagnoses/status, /diagnoses/delete) ;
 *  - « Poser un diagnostic » (POST /diagnoses/create) ;
 *  - encart « Protocoles de soins suggérés » (diagnostics provisoires ou confirmés), avec le lien vers la
 *    prescription où ils sont proposés ;
 *  - diagnostics retirés, repliés, avec leur suivi (une suppression reste visible).
 * Les formulaires se déplient sous leur bouton ; dialog-form.js les présente dans une fenêtre modale et form.js
 * les envoie en AJAX. Inclus par pages/episode/record.php.
 *
 * @var array<string, mixed> $block vue-modèle de DiagnosisService::forEpisode() (+ saved, removed)
 * @var int $idEpisodeOfCare
 * @var bool $ongoing séjour en cours : un diagnostic ne se pose que sur un séjour en cours
 * @var string $csrfToken
 */
$diagnoses = $block['diagnoses'];
$removedDiagnoses = $block['removedDiagnoses'];
$doctors = $block['doctors'];
$suggested = $block['suggestedProtocols'];
$saved = $block['saved'] ?? null;
$count = count($diagnoses);
$statusClass = static fn (string $status): string => 'diagnosis-status diagnosis-status--' . strtolower($status);
?>
<section class="record-diagnoses" aria-labelledby="titre-diagnostics" data-diagnoses>
    <div class="record-evaluations__header">
        <div>
            <h2 class="record-subtitle" id="titre-diagnostics">Diagnostics du séjour</h2>
            <p class="record-evaluations__count">
                <?= View::e($count) ?> diagnostic<?= $count > 1 ? 's' : '' ?> actif<?= $count > 1 ? 's' : '' ?>
                · relié<?= $count > 1 ? 's' : '' ?> au référentiel des pathologies
            </p>
        </div>
        <?php if ($ongoing && $block['pathologies'] !== []) : ?>
            <div class="page-actions">
                <?= View::render('components/diagnosis_create_form', [
                    'idEpisodeOfCare' => $idEpisodeOfCare,
                    'idPrefix' => 'diagnosis-new',
                    'pathologies' => $block['pathologies'],
                    'statuses' => $block['statuses'],
                    'doctors' => $doctors,
                    'csrfToken' => $csrfToken,
                    'buttonLabel' => 'Poser un diagnostic',
                ]) ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($block['removed'] ?? false) : ?>
        <p class="b3-success record-evaluations__saved" role="status">
            <?= View::render('components/icon', ['name' => 'circle-check']) ?>
            Diagnostic retiré. Il reste conservé et tracé (RG10), dans « Diagnostics retirés ».
        </p>
    <?php endif; ?>

    <?php if ($diagnoses === []) : ?>
        <?= View::render('components/empty_state', [
            'title' => 'Aucun diagnostic posé pour ce séjour.',
            'text' => $ongoing
                ? 'Posez un diagnostic à l\'issue d\'une évaluation : la pathologie retenue guide la prescription '
                    . '(protocoles de soins suggérés).'
                : 'Le séjour est clos : aucun diagnostic ne peut plus y être posé.',
            'icon' => 'clipboard-list',
        ]) ?>
    <?php else : ?>
        <ul class="diagnosis-list">
            <?php foreach ($diagnoses as $diagnosis) : ?>
                <?php $prefix = 'diagnosis-' . $diagnosis['id']; ?>
                <li class="diagnosis-card<?= $saved !== null && (string) $saved === $diagnosis['id']
                    ? ' diagnosis-card--saved' : '' ?>" id="<?= View::e($prefix) ?>"
                    data-diagnosis="<?= View::e($diagnosis['id']) ?>">
                    <div class="diagnosis-card__head">
                        <strong class="diagnosis-card__pathology"><?= View::e($diagnosis['pathology']) ?></strong>
                        <span class="<?= View::e($statusClass($diagnosis['status'])) ?>"><?=
                            View::e($diagnosis['statusLabel']) ?></span>
                    </div>
                    <p class="diagnosis-card__meta">
                        Posé le <?= View::e($diagnosis['recordedDate']) ?>
                        <?php if ($diagnosis['evaluation'] !== null) : ?>
                            · à l'issue de
                            <a href="#evaluation-<?= View::e($diagnosis['idClinicalImpression']) ?>"><?=
                                View::e($diagnosis['evaluation']) ?></a>
                        <?php endif; ?>
                    </p>
                    <?php if ($diagnosis['note'] !== null) : ?>
                        <p class="diagnosis-card__note"><?= View::e($diagnosis['note']) ?></p>
                    <?php endif; ?>

                    <div class="evaluation-card__actions">
                        <span class="evaluation-card__actions-help">Réservé aux médecins</span>
                        <?php if ($diagnosis['transitions'] !== []) : ?>
                            <details class="dialog-form" data-dialog-form>
                                <summary class="button button--secondary">
                                    <?= View::render('components/icon', ['name' => 'pen-line']) ?>
                                    Changer le statut<span class="sr-only"> du diagnostic <?=
                                        View::e($diagnosis['pathology']) ?></span>
                                </summary>
                                <form class="dialog-form__form" method="post" action="/diagnoses/status" data-ajax
                                      aria-labelledby="<?= View::e($prefix) ?>-status-title">
                                    <h3 class="dialog-form__title" id="<?= View::e($prefix) ?>-status-title">Changer
                                        le statut du diagnostic</h3>
                                    <p class="dialog-form__summary">
                                        <strong><?= View::e($diagnosis['pathology']) ?></strong>
                                        · actuellement « <?= View::e($diagnosis['statusLabel']) ?> ».</p>
                                    <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
                                    <input type="hidden" name="id" value="<?= View::e($diagnosis['id']) ?>">
                                    <?= View::render('components/field', ['field' => [
                                        'name' => 'status', 'id' => $prefix . '-status', 'label' => 'Nouveau statut',
                                        'type' => 'radio', 'options' => $diagnosis['transitions'],
                                        'required' => true, 'value' => array_key_first($diagnosis['transitions']),
                                        'error' => '',
                                    ]]) ?>
                                    <?= View::render('components/doctor_auth', [
                                        'idPrefix' => $prefix . '-status', 'doctors' => $doctors,
                                    ]) ?>
                                    <div class="form-actions auth-dialog__actions">
                                        <button type="button" class="button button--secondary" data-dialog-cancel
                                                hidden>Annuler</button>
                                        <button type="submit" class="button">Enregistrer le statut</button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>
                        <details class="dialog-form" data-dialog-form>
                            <summary class="button button--danger">
                                <?= View::render('components/icon', ['name' => 'trash']) ?>
                                Retirer…<span class="sr-only"> le diagnostic <?=
                                    View::e($diagnosis['pathology']) ?></span>
                            </summary>
                            <form class="dialog-form__form" method="post" action="/diagnoses/delete" data-ajax
                                  aria-labelledby="<?= View::e($prefix) ?>-delete-title">
                                <h3 class="dialog-form__title" id="<?= View::e($prefix) ?>-delete-title">Retirer le
                                    diagnostic</h3>
                                <p class="evaluation-delete__warning">
                                    <?= View::render('components/icon', ['name' => 'circle-alert']) ?>
                                    À réserver à un diagnostic posé par erreur. Pour un diagnostic infirmé,
                                    préférez le statut « Écarté ». Le diagnostic retiré reste conservé et tracé
                                    (RG10).
                                </p>
                                <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= View::e($diagnosis['id']) ?>">
                                <?= View::render('components/doctor_auth', [
                                    'idPrefix' => $prefix . '-delete', 'doctors' => $doctors,
                                ]) ?>
                                <?= View::render('components/field', ['field' => [
                                    'name' => 'reason', 'id' => $prefix . '-delete-reason',
                                    'label' => 'Motif (facultatif)', 'type' => 'text', 'value' => '', 'error' => '',
                                    'attributes' => ['maxlength' => (string) DiagnosisService::REASON_MAX_LENGTH],
                                ]]) ?>
                                <div class="form-actions auth-dialog__actions">
                                    <button type="button" class="button button--secondary" data-dialog-cancel
                                            hidden>Annuler</button>
                                    <button type="submit" class="button button--danger">Confirmer le retrait</button>
                                </div>
                            </form>
                        </details>
                    </div>
                    <?= View::render('components/diagnosis_trail', ['trail' => $diagnosis['trail']]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php /* Protocoles suggérés : ce que les diagnostics en cours proposent à la prescription (CarePlan). */ ?>
    <div class="suggested-protocols" aria-labelledby="titre-protocoles-suggeres">
        <h3 id="titre-protocoles-suggeres">Protocoles de soins suggérés</h3>
        <?php if ($suggested === []) : ?>
            <p class="suggested-protocols__empty">Aucun protocole suggéré : aucun diagnostic provisoire ou
                confirmé ne correspond à un protocole du service.</p>
        <?php else : ?>
            <ul>
                <?php foreach ($suggested as $protocol) : ?>
                    <li>
                        <strong><?= View::e($protocol['title']) ?></strong>
                        <span class="suggested-protocols__why">— <?= View::e($protocol['pathology']) ?>
                            (<?= View::e(mb_strtolower($protocol['statusLabel'])) ?>)</span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($ongoing) : ?>
                <?php $prescriptionUrl = '/care-plans/new?idEpisodeOfCare=' . $idEpisodeOfCare
                    . '#suggested-protocols'; ?>
                <p><a class="button button--secondary" href="<?= View::e($prescriptionUrl) ?>">Prescrire à partir
                    d'un protocole suggéré</a></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if ($removedDiagnoses !== []) : ?>
        <details class="record-removed" id="titre-diagnostics-retires">
            <summary>Diagnostics retirés (<?= View::e(count($removedDiagnoses)) ?>)</summary>
            <ul class="diagnosis-list">
                <?php foreach ($removedDiagnoses as $diagnosis) : ?>
                    <li class="diagnosis-card diagnosis-card--removed">
                        <div class="diagnosis-card__head">
                            <strong class="diagnosis-card__pathology"><?= View::e($diagnosis['pathology']) ?></strong>
                            <span class="diagnosis-status diagnosis-status--removed">Retiré le <?=
                                View::e($diagnosis['removedAt']) ?></span>
                        </div>
                        <p class="diagnosis-card__meta">Posé le <?= View::e($diagnosis['recordedDate']) ?>, statut
                            au retrait : <?= View::e($diagnosis['statusLabel']) ?></p>
                        <?= View::render('components/diagnosis_trail', ['trail' => $diagnosis['trail']]) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</section>

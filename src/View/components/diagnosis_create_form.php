<?php

use Aura\Core\View;
use Aura\Service\DiagnosisService;

/**
 * Poser un diagnostic sur le séjour (US-07, POST /diagnoses/create, jeton CSRF, authentification factice) :
 * pathologie du référentiel, statut initial (provisoire ou confirmé), note, et l'évaluation d'origine quand le
 * formulaire est ouvert depuis une évaluation (retour PO : « diagnostic après une évaluation »). Dépliable sous
 * son bouton ; dialog-form.js le présente dans une fenêtre modale, form.js l'envoie en AJAX. Inclus par
 * components/diagnoses.php et components/evaluation_history.php.
 *
 * @var int $idEpisodeOfCare
 * @var string $idPrefix préfixe unique des identifiants
 * @var array<string, string> $pathologies pathologies proposées : idPathology => libellé
 * @var array<string, string> $statuses statuts initiaux : code => libellé
 * @var array<string, string> $doctors médecins habilités
 * @var string $csrfToken
 * @var ?string $idClinicalImpression évaluation d'origine (formulaire ouvert depuis une évaluation), null sinon
 * @var ?string $origin libellé de l'évaluation d'origine
 * @var string $buttonLabel libellé du bouton
 */
$idClinicalImpression = $idClinicalImpression ?? null;
$origin = $origin ?? null;
?>
<details class="dialog-form" data-dialog-form>
    <summary class="button button--secondary">
        <?= View::render('components/icon', ['name' => 'plus']) ?>
        <?= View::e($buttonLabel) ?>
    </summary>
    <form class="dialog-form__form" method="post" data-ajax
          action="/diagnoses/create?idEpisodeOfCare=<?= View::e($idEpisodeOfCare) ?>"
          aria-labelledby="<?= View::e($idPrefix) ?>-title">
        <h3 class="dialog-form__title" id="<?= View::e($idPrefix) ?>-title">Poser un diagnostic</h3>
        <?php if ($origin !== null) : ?>
            <p class="dialog-form__summary">À l'issue de : <strong><?= View::e($origin) ?></strong>.</p>
        <?php endif; ?>
        <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
        <?php if ($idClinicalImpression !== null) : ?>
            <input type="hidden" name="idClinicalImpression" value="<?= View::e($idClinicalImpression) ?>">
        <?php endif; ?>
        <?= View::render('components/field', ['field' => [
            'name' => 'idPathology', 'id' => $idPrefix . '-pathology', 'label' => 'Pathologie', 'type' => 'select',
            'options' => $pathologies, 'empty' => 'Choisir la pathologie', 'required' => true, 'value' => '',
            'error' => '',
            'help' => 'Référentiel des pathologies du service : elle relie le diagnostic aux protocoles de soins.',
        ]]) ?>
        <?= View::render('components/field', ['field' => [
            'name' => 'status', 'id' => $idPrefix . '-status', 'label' => 'Statut', 'type' => 'select',
            'options' => $statuses, 'required' => true, 'value' => 'PROVISIONAL', 'error' => '',
            'help' => 'Provisoire : évoqué, à confirmer. Confirmé : établi.',
        ]]) ?>
        <?= View::render('components/field', ['field' => [
            'name' => 'note', 'id' => $idPrefix . '-note', 'label' => 'Note (facultatif)', 'type' => 'textarea',
            'value' => '', 'error' => '',
            'attributes' => ['rows' => '2', 'maxlength' => (string) DiagnosisService::NOTE_MAX_LENGTH],
        ]]) ?>
        <?= View::render('components/doctor_auth', ['idPrefix' => $idPrefix, 'doctors' => $doctors]) ?>
        <div class="form-actions auth-dialog__actions">
            <button type="button" class="button button--secondary" data-dialog-cancel hidden>Annuler</button>
            <button type="submit" class="button">Poser le diagnostic</button>
        </div>
    </form>
</details>

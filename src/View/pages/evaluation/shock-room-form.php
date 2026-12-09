<?php

use Aura\Core\View;
use Aura\Domain\ClinicalScales;
use Aura\Domain\ShockRoomAssessment;
use Aura\Service\EvaluationService;
use Aura\Service\ShockRoomService;

/**
 * Nouveau bilan spécialisé « Déchocage » (UC2, sprint 4) : admission en urgence vitale après SMUR / SAMU. Les 4
 * blocs repliables de la spécification (contexte et relève SMUR, équipe et examen clinique, bilans et avis,
 * conclusion et IGS II), découpés en groupes aux titres et libellés de l'écran du service (captures du
 * 24/11/2026) : ShockRoomService::SECTIONS et ::FIELDS. Bandeau patient collant (RG2), menu du dossier à gauche,
 * compteur « n sur m renseignés » par bloc et accès aux sections à droite.
 *
 * Même mécanique que l'évaluation classique (pages/evaluation/form.php) : « Valider le bilan » ouvre la fenêtre
 * d'authentification factice du médecin (evaluation-form.js) ; « Confirmer et enregistrer » envoie le formulaire
 * en AJAX (form.js, POST /evaluations/shock-room/create) : erreurs 422 sous les champs et dans le récapitulatif,
 * sans perdre la saisie ; 409 si un bilan est déjà actif sur le séjour (bandeau avec le lien vers ce bilan). Sans
 * JavaScript, le bloc d'authentification reste visible en bas du formulaire et l'envoi est un POST classique.
 * Rendue par ShockRoomController::newForm() et, sans JavaScript, réaffichée en 422 par create().
 *
 * @var array<string, mixed> $banner vue-modèle de PatientRecordService::presentBanner()
 * @var array<string, mixed> $episodeOfCare vue-modèle de PatientRecordService::presentEpisodeOfCare()
 * @var int $idEpisodeOfCare
 * @var array<string, ?string> $reminders rappels du dossier (ATCD, traitement en cours) : libellé => valeur
 * @var array<string, string> $doctors médecins habilités : idPractitioner => « Dr Prénom Nom »
 * @var array<string, mixed> $values saisie (ShockRoomService::emptyInput() ou saisie refusée)
 * @var array<string, string> $errors erreurs par nom de champ, [] par défaut
 * @var string $formError erreur hors champ, '' par défaut
 * @var string $csrfToken jeton CSRF de la session
 * @var ?array<string, mixed> $evaluation bilan modifié (UC7, ShockRoomService::editForm()) : id, version,
 *      initialValues, practitioner, effectiveDateTime, recordedAt ; null en création
 * @var bool $conflict réaffichage après un conflit d'édition (409, sans JavaScript)
 * @var ?array<string, string> $restored valeur reprise depuis le suivi des modifications (retour PO), null sinon
 * @var ?string $restoreError valeur demandée qui ne peut pas être reprise, null sinon
 */
$errors = $errors ?? [];
$formError = $formError ?? '';
$reminders = $reminders ?? [];
$evaluation = $evaluation ?? null;
$conflict = $conflict ?? false;
$restored = $restored ?? null;
$restoreError = $restoreError ?? null;
$isEdit = $evaluation !== null;
$recordUrl = '/sejour?id=' . $idEpisodeOfCare;
$editUrl = $isEdit ? '/evaluations/shock-room/edit?id=' . $evaluation['id'] : '';
$fields = ShockRoomService::formFields();

// Valeur saisie d'un champ : « glasgowScore » ou région « lesions[head] ».
$value = static function (string $name) use ($values): string {
    if (preg_match('/^' . ShockRoomService::LESIONS . '\[([A-Za-z]+)\]$/', $name, $m) === 1) {
        $raw = $values[ShockRoomService::LESIONS][$m[1]] ?? '';
    } else {
        $raw = $values[$name] ?? '';
    }

    return is_string($raw) ? $raw : '';
};

// Description d'un champ pour components/field, selon son type dans ShockRoomService::FIELDS.
$field = static function (string $name) use ($fields, $value, $errors): array {
    $spec = $fields[$name];
    $id = 'shock-room-' . preg_replace('/[^A-Za-z0-9]+/', '-', $name);
    $item = [
        'name' => $name, 'id' => rtrim((string) $id, '-'), 'label' => $spec['label'],
        'value' => $value($name), 'error' => $errors[$name] ?? '',
    ];
    $range = static fn (array $s): string => $s['unit'] === ''
        ? sprintf('De %s à %s.', $s['min'], $s['max'])
        : sprintf('En %s, de %s à %s.', $s['unit'], $s['min'], $s['max']);

    return $item + match ($spec['type']) {
        'datetime' => [
            'type' => 'datetime-local', 'required' => true,
            'help' => 'Heure clinique d\'arrivée du patient ; l\'heure de saisie est enregistrée à part.',
        ],
        'select' => ['type' => 'select', 'options' => ClinicalScales::ARRIVAL_GRADES, 'empty' => 'Non renseigné'],
        'int' => ['type' => 'number', 'help' => $range($spec), 'attributes' => [
            'min' => (string) $spec['min'], 'max' => (string) $spec['max'], 'step' => '1', 'inputmode' => 'numeric',
        ]],
        'decimal' => ['type' => 'text', 'help' => $range($spec), 'attributes' => [
            'inputmode' => 'decimal', 'maxlength' => '6', 'autocomplete' => 'off',
            'pattern' => '[0-9]{1,4}([.,][0-9])?',
            'data-pattern-message' => 'Saisissez un nombre positif, par exemple 11,5.',
        ]],
        'textarea' => ['type' => 'textarea', 'attributes' => [
            'rows' => in_array($name, ['description', 'clinicalExamNote', 'summary'], true) ? '5' : '2',
            'maxlength' => (string) $spec['max'],
        ]],
        default => ['type' => 'text', 'attributes' => ['maxlength' => (string) $spec['max']]
            + ($name === 'orientation' ? ['list' => 'shock-room-orientations'] : [])],
    };
};

$sections = [];
foreach (ShockRoomService::SECTIONS as $id => $section) {
    $items = [];
    foreach ($section['groups'] as $title => $names) {
        $items[] = ['heading' => $title];
        if ($title === 'Observation médicale') {
            // Rappel du dossier, comme en tête de l'écran du service : lecture seule (modifiable depuis le dossier).
            foreach ($reminders as $label => $text) {
                $items[] = ['display' => $label, 'text' => $text];
            }
            $items[] = ['display' => 'Allergies', 'text' => 'Voir le bandeau patient'];
        }
        foreach ($names as $name) {
            if ($name !== ShockRoomService::LESIONS) {
                $items[] = $field($name);
                continue;
            }
            foreach (array_keys(ShockRoomAssessment::LESION_REGIONS) as $region) {
                $items[] = $field(ShockRoomService::lesionField($region));
            }
        }
    }
    $inputs = array_filter($items, static fn (array $item): bool => isset($item['name']));
    $filled = count(array_filter($inputs, static fn (array $f): bool => trim((string) $f['value']) !== ''));
    $failing = array_filter($inputs, static fn (array $f): bool => $f['error'] !== '');
    $sections[] = [
        'id' => $id,
        'title' => $section['title'],
        'items' => $items,
        'filled' => $filled,
        'total' => count($inputs),
        // Ouverte : le premier bloc, et tout bloc déjà renseigné (hors heure d'arrivée) ou en erreur.
        'open' => $sections === [] || $failing !== []
            || ($id !== 'context' && $filled > 0),
        'required' => array_filter($inputs, static fn (array $f): bool => !empty($f['required'])) !== [],
    ];
}
?>
<?= View::render('components/patient_banner', ['banner' => $banner]) ?>
<?= View::render('components/breadcrumb', ['items' => [
    ['label' => 'Patients', 'href' => '/patients'],
    ['label' => 'Séjour n° ' . $banner['episodeNumber'], 'href' => $recordUrl],
    ['label' => 'Évaluations et suivi', 'href' => $recordUrl . '#titre-evaluations'],
    ['label' => $isEdit
        ? 'Modifier le bilan de déchocage du ' . $evaluation['effectiveDateTime']
        : 'Nouveau bilan de déchocage'],
]]) ?>

<div class="record-layout">
<?= View::render('components/episode_menu', [
    'primary' => [
        'href' => '/agenda-patient?id=' . $idEpisodeOfCare,
        'label' => 'Agenda du jour',
        'icon' => 'calendar',
    ],
    'items' => [
        ['href' => $recordUrl . '#dossier-resume', 'label' => 'Dossier'],
        ['href' => $recordUrl . '#titre-allergies', 'label' => 'Allergies'],
        ['href' => $recordUrl . '#titre-dossier-complet', 'label' => 'Dossier complet'],
        ['href' => $recordUrl . '#titre-evaluations', 'label' => 'Évaluations et suivi', 'current' => true],
        ['href' => $recordUrl . '#titre-sejours', 'label' => 'Séjours du patient'],
        ['href' => $recordUrl . '#titre-prescriptions', 'label' => 'Prescriptions en cours'],
    ],
]) ?>

<section class="evaluation-form evaluation-form--shock-room">
    <div class="page-header">
        <?php if ($isEdit) : ?>
            <h1 class="form-title">Modifier le bilan de déchocage</h1>
            <p class="page-subtitle">Bilan du <?= View::e($evaluation['effectiveDateTime']) ?>
                par <?= View::e($evaluation['practitioner']) ?><?= $evaluation['recordedAt'] !== null
                    ? ', saisi le ' . View::e($evaluation['recordedAt'])
                    : '' ?></p>
        <?php else : ?>
            <h1 class="form-title">Nouveau bilan de déchocage</h1>
            <p class="page-subtitle">Bilan spécialisé · admission en urgence vitale après SMUR / SAMU</p>
        <?php endif; ?>
    </div>

    <?php if ($isEdit) : ?>
        <p class="evaluation-form__edit-notice">
            <?= View::render('components/icon', ['name' => 'info']) ?>
            Complétez le bilan (compte-rendu de scanner, avis chirurgical…) ou corrigez une saisie. Chaque champ
            modifié est tracé (ancienne et nouvelle valeur) au nom du médecin qui valide ; le médecin signataire du
            bilan ne change pas. Si un autre praticien modifie le bilan pendant votre saisie, l'enregistrement est
            refusé et vous serez invité à recharger les données à jour.
        </p>
        <?= View::render('components/restored_value', [
            'restored' => $restored, 'restoreError' => $restoreError,
        ]) ?>
        <?php /* Conflit d'édition (409) réaffiché sans JavaScript ; avec, evaluation-form.js montre ce bloc. */ ?>
        <div class="evaluation-conflict" role="alert" data-evaluation-conflict<?= $conflict ? '' : ' hidden' ?>>
            <p><strong>Conflit de modification.</strong> <?= View::e(ShockRoomService::EDIT_CONFLICT_MESSAGE) ?></p>
            <p><a class="button" href="<?= View::e($editUrl) ?>">Recharger les données à jour</a></p>
        </div>
    <?php else : ?>
        <?php /* Bilan déjà actif sur le séjour (409, une seule fiche par séjour) : rempli par
                 evaluation-form.js. */ ?>
        <div class="evaluation-conflict" role="alert" data-evaluation-conflict hidden>
            <p><strong>Bilan déjà enregistré.</strong> <?= View::e(ShockRoomService::CONFLICT_MESSAGE) ?></p>
            <p><a class="button" href="<?= View::e($recordUrl) ?>#titre-evaluations" data-evaluation-conflict-link>Voir
                le bilan de déchocage existant</a></p>
        </div>
    <?php endif; ?>
    <?php /* Récapitulatif des erreurs 422 (rempli par evaluation-form.js) : un lien par champ à corriger. */ ?>
    <div class="evaluation-errors" role="alert" tabindex="-1" data-evaluation-errors hidden></div>
    <div class="evaluation-form__required" id="evaluation-required-rules">
        <p class="evaluation-form__required-title">
            <?= View::render('components/icon', ['name' => 'circle-alert']) ?>
            Avant d'enregistrer
        </p>
        <ul>
            <li><strong>Obligatoire</strong> : la <strong>date et l'heure d'arrivée au déchocage</strong>
                (section 01), puis, dans la fenêtre de validation, le <strong>médecin</strong> et son <strong>mot de
                passe</strong>. Ces champs sont marqués <span class="req">*</span>
                <span class="req-badge">Obligatoire</span>.</li>
            <li><strong>Au moins un élément du bilan</strong> en plus de l'heure d'arrivée. Tous les autres champs
                sont facultatifs : le bilan se complète au fil de la prise en charge.</li>
            <li><strong>Bornes cliniques</strong> : score de Glasgow de 3 à 15, IGS II de 0 à 163, ISS de 0 à 75 ;
                durées, volumes et quantités positifs ou nuls.</li>
            <li><strong>Un seul bilan de déchocage actif par séjour.</strong> Un externe peut préparer la saisie ;
                l'enregistrement est validé et signé par un médecin.</li>
        </ul>
    </div>

    <form id="evaluation-form" class="evaluation-form__form" method="post" data-ajax data-evaluation-form
          data-subject="Le bilan de déchocage"
          action="<?= $isEdit
              ? '/evaluations/shock-room/update?id=' . View::e($evaluation['id'])
              : '/evaluations/shock-room/create?idEpisodeOfCare=' . View::e($idEpisodeOfCare) ?>"
        <?php if ($isEdit) : ?>
          data-old="<?= View::e(json_encode(
              $evaluation['initialValues'],
              JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT
          )) ?>"
          data-reload-url="<?= View::e($editUrl) ?>"
        <?php endif; ?>>
        <input type="hidden" name="csrf" value="<?= View::e($csrfToken) ?>">
        <?php if ($isEdit) : ?>
            <?php /* Empreinte des valeurs affichées : comparée par le serveur à l'enregistrement (409). */ ?>
            <input type="hidden" name="version" value="<?= View::e($evaluation['version']) ?>">
        <?php endif; ?>

        <?php foreach ($sections as $number => $section) : ?>
            <details class="form-section evaluation-section" id="section-<?= View::e($section['id']) ?>"
                     data-section-title="<?= View::e(sprintf('%02d %s', $number + 1, $section['title'])) ?>"
                     data-form-section<?= $section['open'] ? ' open' : '' ?>>
                <summary>
                    <span class="form-section__title">
                        <span class="evaluation-section__number"><?= sprintf('%02d', $number + 1) ?></span>
                        <?= View::e($section['title']) ?>
                        <?php if ($section['required']) : ?>
                            <span class="req-badge">Contient un champ obligatoire</span>
                        <?php endif; ?>
                    </span>
                    <span class="form-section__count" data-section-count
                          data-total="<?= View::e($section['total']) ?>">
                        <?= View::e($section['filled']) ?> sur <?= View::e($section['total']) ?>
                        renseigné<?= $section['filled'] > 1 ? 's' : '' ?>
                    </span>
                </summary>
                <div class="form-section__body">
                    <?php foreach ($section['items'] as $item) : ?>
                        <?php if (isset($item['heading'])) : ?>
                            <h3 class="evaluation-section__heading"><?= View::e($item['heading']) ?></h3>
                        <?php elseif (isset($item['display'])) : ?>
                            <div class="evaluation-computed">
                                <span class="evaluation-computed__label"><?= View::e($item['display']) ?></span>
                                <span class="evaluation-computed__value"><?= $item['text'] !== null
                                    ? View::e($item['text'])
                                    : '<span class="not-recorded">Non renseigné</span>' ?></span>
                            </div>
                        <?php else : ?>
                            <?= View::render('components/field', ['field' => $item]) ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($section['id'] === 'context') : ?>
                        <p class="field-help">
                            Antécédents, allergies et traitement en cours se modifient depuis le dossier du séjour.
                        </p>
                    <?php endif; ?>
                </div>
            </details>
        <?php endforeach; ?>
        <datalist id="shock-room-orientations">
            <?php foreach (ShockRoomService::ORIENTATIONS as $orientation) : ?>
                <option value="<?= View::e($orientation) ?>"></option>
            <?php endforeach; ?>
        </datalist>

        <?php /* Authentification FACTICE du médecin : sans JavaScript, bloc visible en bas du formulaire ;
                 avec, evaluation-form.js le place dans une fenêtre modale ouverte par « Valider le bilan ». */ ?>
        <fieldset class="evaluation-auth" id="evaluation-auth" data-evaluation-auth>
            <legend class="evaluation-auth__title" id="evaluation-auth-title">
                <?= $isEdit ? 'Enregistrer les modifications du bilan' : 'Enregistrer le bilan de déchocage' ?>
            </legend>
            <p class="evaluation-auth__summary">Vérifiez le patient et identifiez le médecin qui valide le bilan.</p>
            <p class="evaluation-auth__patient">
                <strong><?= View::e($banner['lastName'] . ' ' . $banner['firstName']) ?></strong>
                · Séjour <?= View::e($banner['episodeNumber']) ?><br>
                Bilan de déchocage · arrivée le <span data-evaluation-date><?= View::e(
                    EvaluationService::parseDateTime($value('effectiveDateTime'))?->format('d/m/Y à H:i') ?? ''
                ) ?></span>
                <?php if ($isEdit) : ?>
                    <br><span data-evaluation-changes>Modification du bilan existant</span>
                <?php endif; ?>
            </p>
            <?= View::render('components/field', ['field' => [
                'name' => 'idPractitioner', 'id' => 'evaluation-practitioner', 'label' => 'Médecin',
                'type' => 'select', 'options' => $doctors, 'empty' => 'Choisir le médecin', 'required' => true,
                'value' => $value('idPractitioner'), 'error' => $errors['idPractitioner'] ?? '',
            ]]) ?>
            <?= View::render('components/field', ['field' => [
                'name' => 'password', 'id' => 'evaluation-password', 'label' => 'Mot de passe', 'type' => 'password',
                'required' => true, 'value' => '', 'error' => $errors['password'] ?? '',
                'attributes' => ['autocomplete' => 'off'],
            ]]) ?>
            <p class="auth-dialog__notice">
                <?= View::render('components/icon', ['name' => 'info']) ?>
                Authentification de démonstration : le mot de passe n'est pas vérifié. L'enregistrement conserve la
                date de saisie et trace l'action au nom du médecin.
            </p>
            <div class="auth-dialog__actions" data-evaluation-auth-actions hidden>
                <button type="button" class="button button--secondary" data-auth-cancel>Revenir à la saisie</button>
                <button type="submit" class="button">Confirmer et enregistrer</button>
            </div>
        </fieldset>

        <div class="form-actions evaluation-form__actions">
            <a class="button button--secondary"
               href="<?= View::e($recordUrl) ?>#titre-evaluations">Retour au dossier</a>
            <span class="evaluation-form__hint">Validation médicale requise</span>
            <button type="submit" data-evaluation-validate><?= $isEdit
                ? 'Valider les modifications'
                : 'Valider le bilan' ?></button>
            <?php if ($formError !== '') : ?>
                <p class="form-error" role="alert"><?= View::e($formError) ?></p>
            <?php endif; ?>
        </div>
    </form>
</section>

<aside class="record-aside evaluation-toc" aria-labelledby="evaluation-toc-title">
    <h2 class="record-subtitle" id="evaluation-toc-title">Bilan de déchocage</h2>
    <p class="evaluation-toc__help">Accès aux sections</p>
    <ol class="evaluation-toc__list">
        <?php foreach ($sections as $section) : ?>
            <li>
                <a href="#section-<?= View::e($section['id']) ?>" data-open-section><?=
                    View::e($section['title']) ?></a>
            </li>
        <?php endforeach; ?>
    </ol>
    <p class="evaluation-toc__help">Les sections peuvent être repliées. L'identité et les allergies restent
        affichées pendant la saisie.</p>
    <p class="evaluation-toc__help"><span class="req">*</span> Champ obligatoire</p>
</aside>
</div>

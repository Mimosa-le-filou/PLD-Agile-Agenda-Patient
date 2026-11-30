<?php

use Aura\Core\DateInput;
use Aura\Core\View;

/**
 * Un champ de formulaire accessible : libellé associé, aide reliée par aria-describedby,
 * erreur serveur annoncée (role="alert", aria-invalid). Inclus par components/form.php,
 * components/part_form.php et la fenêtre de validation de pages/episode/record.php.
 *
 * @var array<string, mixed> $field description du champ :
 *      - name (obligatoire), id (name par défaut), label (ucfirst(name) par défaut) ;
 *      - type : text par défaut ; date (texte JJ/MM/AAAA, data-date-input), number, tel, email, password,
 *        time, hidden, heading (sous-titre), radio, checkbox-group, allergy-picker, select, textarea ;
 *      - value ('' par défaut ; liste des valeurs cochées pour checkbox-group et allergy-picker),
 *        error ('' sans erreur), required, help, placeholder, attributes (attributs HTML en plus) ;
 *      - options (radio, checkbox-group, select, allergy-picker), empty (libellé du choix vide d'un
 *        select), emptyMessage (liste vide), criticalities et criticalityOptions (allergy-picker) ;
 *      - button ['id', 'label'] (bouton à côté du champ), status (id d'une zone aria-live sous le champ),
 *        listbox (id d'une liste de suggestions, combobox de public/js/admission-search.js).
 */
$type     = $field['type'] ?? 'text';
$name     = $field['name'];
// Identifiant HTML : le nom par défaut ; un préfixe (« summary-lastName ») évite les doublons quand plusieurs
// formulaires de la même page ont un champ du même nom (parties du dossier).
$fieldId  = $field['id'] ?? $name;
$label    = $field['label'] ?? ucfirst($name);
$required = !empty($field['required']);
$value    = $field['value'] ?? '';
$error    = $field['error'] ?? '';
$errorId  = $fieldId . '-error';
// Aide contextuelle courte sous le libellé (formulaires longs) : reliée au champ par aria-describedby.
$help     = $field['help'] ?? '';
$helpId   = $fieldId . '-help';
// Attributs d'accessibilité : aria-describedby cumule l'aide et le message d'erreur (lecteurs d'écran).
$describedBy = array_filter([$help !== '' ? $helpId : null, $error !== '' ? $errorId : null]);
$ariaError = ($error !== '' ? ' aria-invalid="true"' : '')
    . ($describedBy !== [] ? ' aria-describedby="' . View::e(implode(' ', $describedBy)) . '"' : '');
// Attributs HTML supplémentaires (min, step, maxlength…), échappés : ['step' => '0.1']
$extra = $field['attributes'] ?? [];
// Exemple grisé : « placeholder » du champ, sauf s'il est déjà dans attributes.
if (isset($field['placeholder']) && !isset($extra['placeholder'])) {
    $extra['placeholder'] = $field['placeholder'];
}
// Date : champ texte JJ/MM/AAAA (le champ date natif n'accepte ni exemple ni format imposé) ; la valeur
// au format AAAA-MM-JJ est affichée à la française, le serveur reconvertit (Aura\Core\DateInput).
if ($type === 'date') {
    $type = 'text';
    $value = DateInput::fromIso(is_string($value) ? $value : '');
    $extra += [
        'placeholder' => DateInput::DISPLAY_FORMAT,
        'inputmode' => 'numeric',
        'maxlength' => '10',
        'autocomplete' => 'off',
        'pattern' => '\\d{2}/\\d{2}/\\d{4}',
        'data-date-input' => '',
    ];
}
$attributes = '';
foreach ($extra as $attrName => $attrValue) {
    $attributes .= ' ' . View::e($attrName) . '="' . View::e($attrValue) . '"';
}
// Bouton d'action à côté d'un champ texte : ['id' => 'ipp-rechercher', 'label' => 'Rechercher']
$button = $field['button'] ?? null;
// Identifiant d'une zone de message sous le champ, mise à jour par script (annoncée aux lecteurs d'écran)
$status = $field['status'] ?? null;
// Liste déroulante : libellé du choix vide (« Non renseigné ») si le champ est facultatif
$empty = $field['empty'] ?? null;
// Liste à cases (type checkbox-group) : $value est la liste des valeurs cochées
$checked = is_array($value) ? array_map('strval', $value) : [];
$isGroup = $type === 'radio' || $type === 'checkbox-group' || $type === 'allergy-picker';
// Liste de suggestions (combobox accessible) rendue après le champ : ['listbox' => 'id-de-la-liste']
$listbox = $field['listbox'] ?? null;
// Ligne du champ : form-row--required permet de mettre en évidence un champ obligatoire (formulaire d'évaluation).
$rowClass = 'form-row form-row--' . $type
    . ($required ? ' form-row--required' : '')
    . ($error !== '' ? ' has-error' : '');
?>
<?php if ($type === 'hidden') : ?>
<input type="hidden" id="<?= View::e($fieldId) ?>" name="<?= View::e($name) ?>" value="<?= View::e($value) ?>">
<?php elseif ($type === 'heading') : ?>
<div class="form-heading">
    <h2 class="form-subtitle" id="<?= View::e($fieldId) ?>"><?= View::e($label) ?></h2>
    <?php if ($help !== '') : ?>
        <p class="field-help"><?= View::e($help) ?></p>
    <?php endif; ?>
</div>
<?php else : ?>
<div class="<?= View::e($rowClass) ?>">
    <?php if ($isGroup) : ?>
        <span class="form-label" id="<?= View::e($fieldId) ?>-label"><?= View::e($label) ?></span>
    <?php else : ?>
        <label for="<?= View::e($fieldId) ?>"><?= View::e($label) ?></label>
    <?php endif; ?>
    <span class="req"><?= $required ? '*' : '' ?></span>
    <?php if ($help !== '') : ?>
        <p class="field-help" id="<?= View::e($helpId) ?>"><?= View::e($help) ?></p>
    <?php endif; ?>

    <?php if ($type === 'radio') : ?>
        <div class="radio-group" role="radiogroup" aria-labelledby="<?= View::e($fieldId) ?>-label">
            <?php foreach ($field['options'] as $optValue => $optLabel) : ?>
                <label>
                    <input type="radio" name="<?= View::e($name) ?>" value="<?= View::e($optValue) ?>"
                        <?= (string) $optValue === (string) $value ? 'checked' : '' ?><?= $ariaError ?>>
                    <?= View::e($optLabel) ?>
                </label>
            <?php endforeach; ?>
        </div>

    <?php elseif ($type === 'checkbox-group') : ?>
        <?php if (($field['options'] ?? []) === []) : ?>
            <p class="field-help field-help--warning">
                <?= View::e($field['emptyMessage'] ?? 'Aucune valeur disponible.') ?>
            </p>
        <?php else : ?>
            <div class="checkbox-group" role="group" aria-labelledby="<?= View::e($fieldId) ?>-label">
                <?php foreach ($field['options'] as $optValue => $optLabel) : ?>
                    <label>
                        <input type="checkbox" name="<?= View::e($name) ?>[]" value="<?= View::e($optValue) ?>"
                            <?= in_array((string) $optValue, $checked, true) ? 'checked' : '' ?><?= $ariaError ?>>
                        <?= View::e($optLabel) ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    <?php elseif ($type === 'allergy-picker') : ?>
        <?php if (($field['options'] ?? []) === []) : ?>
            <p class="field-help field-help--warning">
                <?= View::e($field['emptyMessage'] ?? 'Aucune valeur disponible.') ?>
            </p>
        <?php else : ?>
            <?= View::render('components/allergy_picker', [
                'name' => $name,
                'options' => $field['options'],
                'checked' => $checked,
                'criticalities' => $field['criticalities'] ?? [],
                'criticalityOptions' => $field['criticalityOptions'] ?? [],
                'ariaError' => $ariaError,
            ]) ?>
        <?php endif; ?>

    <?php elseif ($type === 'select') : ?>
        <select id="<?= View::e($fieldId) ?>" name="<?= View::e($name) ?>"
            <?= $required ? 'required' : '' ?><?= $attributes ?><?= $ariaError ?>>
            <?php if ($empty !== null) : ?>
                <option value=""<?= (string) $value === '' ? ' selected' : '' ?>><?= View::e($empty) ?></option>
            <?php endif; ?>
            <?php foreach ($field['options'] as $optValue => $optLabel) : ?>
                <option value="<?= View::e($optValue) ?>"
                    <?= (string) $optValue === (string) $value ? 'selected' : '' ?>>
                    <?= View::e($optLabel) ?>
                </option>
            <?php endforeach; ?>
        </select>

    <?php elseif ($type === 'textarea') : ?>
        <textarea id="<?= View::e($fieldId) ?>" name="<?= View::e($name) ?>"
            <?= $required ? 'required' : '' ?><?= $attributes ?><?= $ariaError ?>><?= View::e($value) ?></textarea>

    <?php else : ?>
        <?php if ($button !== null) : ?>
            <div class="field-group">
        <?php endif; ?>
        <input type="<?= View::e($type) ?>" id="<?= View::e($fieldId) ?>" name="<?= View::e($name) ?>"
            value="<?= View::e($value) ?>" <?= $required ? 'required' : '' ?><?= $attributes ?><?= $ariaError ?>>
        <?php if ($button !== null) : ?>
                <button type="button" class="field-button" id="<?= View::e($button['id']) ?>">
                    <?= View::e($button['label']) ?>
                </button>
            </div>
        <?php endif; ?>
        <?php if ($listbox !== null) : ?>
            <ul id="<?= View::e($listbox) ?>" class="suggestions" role="listbox"
                aria-label="Patients correspondants" hidden></ul>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($error !== '') : ?>
        <p class="field-error" id="<?= View::e($errorId) ?>" role="alert"><?= View::e($error) ?></p>
    <?php endif; ?>
    <?php if ($status !== null) : ?>
        <div class="field-status" id="<?= View::e($status) ?>" aria-live="polite"></div>
    <?php endif; ?>
</div>
<?php endif; ?>

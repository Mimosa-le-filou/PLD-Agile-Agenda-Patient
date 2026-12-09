<?php

use Aura\Core\View;

/**
 * Authentification FACTICE d'un médecin dans un petit formulaire du dossier (restauration ou observation
 * complémentaire d'une évaluation, diagnostics du séjour) : médecin de la liste habilitée (RG5) et mot de passe
 * exigé mais non vérifié. Même présentation que la fenêtre de suppression d'une évaluation.
 *
 * @var string $idPrefix préfixe unique des identifiants des champs
 * @var array<string, string> $doctors médecins habilités : idPractitioner => « Dr Prénom Nom »
 */
?>
<?= View::render('components/field', ['field' => [
    'name' => 'idPractitioner', 'id' => $idPrefix . '-doctor', 'label' => 'Médecin', 'type' => 'select',
    'options' => $doctors, 'empty' => 'Choisir le médecin', 'required' => true, 'value' => '', 'error' => '',
]]) ?>
<?= View::render('components/field', ['field' => [
    'name' => 'password', 'id' => $idPrefix . '-password', 'label' => 'Mot de passe', 'type' => 'password',
    'required' => true, 'value' => '', 'error' => '', 'attributes' => ['autocomplete' => 'off'],
]]) ?>
<p class="auth-dialog__notice">
    <?= View::render('components/icon', ['name' => 'info']) ?>
    Authentification de démonstration : le mot de passe n'est pas vérifié. L'action est tracée à votre nom.
</p>

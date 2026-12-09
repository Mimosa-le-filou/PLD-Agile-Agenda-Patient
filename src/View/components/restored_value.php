<?php

use Aura\Core\View;

/**
 * Bandeau « Revenir à cette valeur » (retour PO du 02/12/2026) en tête du formulaire de modification d'une
 * évaluation ou d'un bilan de déchocage : l'ancienne valeur d'un champ, choisie dans le suivi des modifications,
 * a été replacée dans le formulaire. Rien n'est enregistré tant que le médecin n'a pas validé. Inclus par
 * pages/evaluation/form.php et shock-room-form.php.
 *
 * @var ?array<string, string> $restored field, label, value, date, author ; null si aucune valeur reprise
 * @var ?string $restoreError valeur demandée qui ne peut pas être reprise, null sinon
 */
$restored = $restored ?? null;
$restoreError = $restoreError ?? null;
?>
<?php if ($restored !== null) : ?>
    <p class="evaluation-restored" role="status" data-restored-field="<?= View::e($restored['field']) ?>">
        <?= View::render('components/icon', ['name' => 'history']) ?>
        <span><strong><?= View::e($restored['label']) ?></strong> : la valeur d'avant la modification du
            <?= View::e($restored['date']) ?> (par <?= View::e($restored['author']) ?>) est replacée dans le
            formulaire : « <?= View::e($restored['value']) ?> ». Vérifiez puis validez : rien n'est enregistré avant
            votre validation.</span>
    </p>
<?php elseif ($restoreError !== null) : ?>
    <p class="form-error" role="alert"><?= View::e($restoreError) ?></p>
<?php endif; ?>

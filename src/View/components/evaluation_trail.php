<?php

use Aura\Core\View;
use Aura\Service\EvaluationService;

/**
 * Suivi des modifications d'une évaluation (retour PO : « est-ce qu'on laisse une trace de ce qui a été fait ? »
 * → oui, et on la montre) : qui a créé l'évaluation, qui l'a modifiée et quand, et pour chaque champ modifié
 * l'ancienne et la nouvelle valeur. Retour PO du 02/12/2026 : la suppression et la restauration y figurent, ainsi
 * que les observations complémentaires ; « Revenir à cette valeur » ouvre le formulaire de modification avec
 * l'ancienne valeur replacée (rien n'est enregistré avant la validation du médecin). Lecture seule, visible de
 * tous les praticiens ; les traces viennent d'AuditEvent (EvaluationService::presentTrail()). Inclus par
 * components/evaluation_history.php sous chaque évaluation (active ou supprimée) qui a au moins une trace.
 *
 * @var list<array{date: string, author: string, action: string, detail: ?string,
 *                 changes: list<array{label: string, old: ?string, new: ?string, field?: string,
 *                 idAuditEvent?: ?int, restorable?: bool}>}> $trail du plus récent
 * @var bool $open déplié d'emblée (évaluation qui vient d'être modifiée)
 * @var ?string $editUrl formulaire de modification de l'évaluation (« Revenir à cette valeur ») ; null pour une
 *      évaluation supprimée
 */
$open = $open ?? false;
$editUrl = $editUrl ?? null;
$count = count($trail);
$restoreHelp = 'Ouvre le formulaire de modification avec cette valeur ; rien n\'est enregistré avant votre '
    . 'validation';
$cell = static fn (?string $value): string => $value !== null
    ? View::e($value)
    : '<span class="not-recorded">vide</span>';
$modifier = static fn (string $action): string => match ($action) {
    EvaluationService::TRAIL_CREATION => 'creation',
    EvaluationService::TRAIL_REMOVAL => 'removal',
    EvaluationService::TRAIL_RESTORATION => 'restoration',
    EvaluationService::TRAIL_NOTE => 'note',
    default => 'modification',
};
?>
<details class="evaluation-trail"<?= $open ? ' open' : '' ?>>
    <summary>
        <?= View::render('components/icon', ['name' => 'history']) ?>
        Suivi des modifications
        <span class="evaluation-trail__count">(<?= View::e($count) ?> action<?= $count > 1 ? 's' : '' ?>)</span>
    </summary>
    <ol class="evaluation-trail__list">
        <?php foreach ($trail as $entry) : ?>
            <?php $changed = count($entry['changes']); ?>
            <li class="evaluation-trail__entry evaluation-trail__entry--<?= View::e($modifier($entry['action'])) ?>">
                <p class="evaluation-trail__head">
                    <strong><?= View::e($entry['action']) ?></strong>
                    le <?= View::e($entry['date']) ?>
                    par <strong><?= View::e($entry['author']) ?></strong>
                    <?php if ($changed > 0) : ?>
                        · <?= View::e($changed) ?> champ<?= $changed > 1 ? 's' : '' ?>
                    <?php endif; ?>
                </p>
                <?php if ($changed > 0) : ?>
                    <table class="evaluation-trail__changes<?= $editUrl !== null
                        ? ' evaluation-trail__changes--actions' : '' ?>">
                        <caption class="sr-only">Champs modifiés le <?= View::e($entry['date']) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col">Champ</th>
                                <th scope="col">Avant</th>
                                <th scope="col">Après</th>
                                <?php if ($editUrl !== null) : ?>
                                    <th scope="col"><span class="sr-only">Action</span></th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($entry['changes'] as $change) : ?>
                                <tr>
                                    <th scope="row"><?= View::e($change['label']) ?></th>
                                    <td class="evaluation-trail__old" data-label="Avant"><?=
                                        $cell($change['old']) ?></td>
                                    <td class="evaluation-trail__new" data-label="Après"><?=
                                        $cell($change['new']) ?></td>
                                    <?php if ($editUrl !== null) : ?>
                                        <?php
                                        $restoreUrl = ($change['restorable'] ?? false)
                                            && ($change['idAuditEvent'] ?? null) !== null
                                            ? $editUrl . '&restore=' . $change['idAuditEvent']
                                            : null;
                                        ?>
                                        <td class="evaluation-trail__restore">
                                            <?php if ($restoreUrl !== null) : ?>
                                                <a href="<?= View::e($restoreUrl) ?>"
                                                   title="<?= View::e($restoreHelp) ?>">
                                                    Revenir à cette valeur<span class="sr-only"> (<?=
                                                        View::e($change['label']) ?>)</span></a>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php elseif ($entry['detail'] !== null) : ?>
                    <p class="evaluation-trail__detail"><?= View::e($entry['detail']) ?></p>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</details>

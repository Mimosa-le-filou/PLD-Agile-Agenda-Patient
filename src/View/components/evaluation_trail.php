<?php

use Aura\Core\View;
use Aura\Service\EvaluationService;

/**
 * Suivi des modifications d'une évaluation (retour PO : « est-ce qu'on laisse une trace de ce qui a été fait ? »
 * → oui, et on la montre) : qui a créé l'évaluation, qui l'a modifiée et quand, et pour chaque champ modifié
 * l'ancienne et la nouvelle valeur. Lecture seule, visible de tous les praticiens ; les traces viennent
 * d'AuditEvent (EvaluationService::presentTrail()). Inclus par components/evaluation_history.php sous chaque
 * évaluation qui a au moins une trace.
 *
 * @var list<array{date: string, author: string, action: string, detail: ?string,
 *                 changes: list<array{label: string, old: ?string, new: ?string}>}> $trail du plus récent
 * @var bool $open déplié d'emblée (évaluation qui vient d'être modifiée)
 */
$open = $open ?? false;
$count = count($trail);
$cell = static fn (?string $value): string => $value !== null
    ? View::e($value)
    : '<span class="not-recorded">vide</span>';
$modifier = static fn (string $action): string => match ($action) {
    EvaluationService::TRAIL_CREATION => 'creation',
    EvaluationService::TRAIL_REMOVAL => 'removal',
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
                    <table class="evaluation-trail__changes">
                        <caption class="sr-only">Champs modifiés le <?= View::e($entry['date']) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col">Champ</th>
                                <th scope="col">Avant</th>
                                <th scope="col">Après</th>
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

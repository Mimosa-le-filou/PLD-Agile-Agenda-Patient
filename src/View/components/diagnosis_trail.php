<?php

use Aura\Core\View;

/**
 * Suivi d'un diagnostic du séjour (US-07) : pose, changements de statut et retrait, avec leur date et leur auteur
 * (traces AuditEvent, du plus récent au plus ancien). Lecture seule. Inclus par components/diagnoses.php.
 *
 * @var list<array{date: string, author: string, action: string, detail: ?string}> $trail
 */
if ($trail === []) {
    return;
}
?>
<details class="evaluation-trail diagnosis-trail">
    <summary>
        <?= View::render('components/icon', ['name' => 'history']) ?>
        Suivi du diagnostic
        <span class="evaluation-trail__count">(<?= View::e(count($trail)) ?>
            action<?= count($trail) > 1 ? 's' : '' ?>)</span>
    </summary>
    <ol class="evaluation-trail__list">
        <?php foreach ($trail as $entry) : ?>
            <li class="evaluation-trail__entry">
                <p class="evaluation-trail__head"><strong><?= View::e($entry['action']) ?></strong>
                    le <?= View::e($entry['date']) ?> par <strong><?= View::e($entry['author']) ?></strong></p>
                <?php if ($entry['detail'] !== null) : ?>
                    <p class="evaluation-trail__detail"><?= View::e($entry['detail']) ?></p>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</details>

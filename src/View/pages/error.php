<?php

use Aura\Core\View;

/**
 * Page d'erreur applicative (400, 403, 404…), rendue par View::error() depuis les contrôleurs et le
 * routeur (404 « Page introuvable. », public/index.php). Lien de retour vers la liste des patients.
 *
 * @var int $code code HTTP déjà envoyé
 * @var string $message explication lisible par le soignant
 * @var ?array{href: string, label: string} $link lien utile (ex. bilan existant en 409), null par défaut
 */
$link = $link ?? null;
?>
<section class="error" role="alert">
    <h1 class="form-title">
        <?= View::render('components/icon', ['name' => 'circle-alert']) ?>
        Erreur <?= View::e($code) ?>
    </h1>
    <p><?= View::e($message) ?></p>
    <p>
        <?php if ($link !== null) : ?>
            <a class="button" href="<?= View::e($link['href']) ?>"><?= View::e($link['label']) ?></a>
        <?php endif; ?>
        <a class="button button--secondary" href="/patients">Retour à la liste des patients</a>
    </p>
</section>

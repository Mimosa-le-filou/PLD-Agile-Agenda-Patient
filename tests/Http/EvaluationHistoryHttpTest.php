<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC3 de bout en bout (US-03, T3.5) : section « Évaluations et suivi » du dossier (GET /sejour?id=…). Tri par
 * heure clinique décroissante, masquage strict des évaluations supprimées (removedAt IS NOT NULL), état vide
 * explicite, lecture seule pour les soignants et externes (Modifier / Supprimer réservés aux médecins : refus
 * 403 d'un soignant), 404 pour un séjour inexistant. Données de database/test.sql : séjour 1 en cours, séjour 3
 * en cours sans évaluation, séjour 21 clos, PRA04 soignant.
 */
final class EvaluationHistoryHttpTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testHistoryIsSortedNewestFirstAndHidesRemovedEvaluations(): void
    {
        try {
            $morning = $this->createEvaluation('2026-10-14 08:00:00', 'Zzhist matin');
            $evening = $this->createEvaluation('2026-10-14 20:00:00', 'Zzhist soir');
            $removed = $this->createEvaluation('2026-10-14 12:00:00', 'Zzhist supprimée');
            $this->pdo()->prepare(
                'UPDATE ClinicalImpression SET removedAt = CURRENT_TIMESTAMP WHERE idClinicalImpression = ?'
            )->execute([$removed]);

            $page = $this->get('/sejour?id=1');
            self::assertSame(200, $page->status);
            // Historique actif : avant le journal des évaluations supprimées (retour PO du 02/12/2026).
            [$body, $journal] = explode('id="titre-evaluations-supprimees"', $page->body, 2) + [1 => ''];
            $eveningAt = strpos($body, 'Zzhist soir');
            $morningAt = strpos($body, 'Zzhist matin');
            self::assertNotFalse($eveningAt);
            self::assertNotFalse($morningAt);
            self::assertLessThan($morningAt, $eveningAt, 'antéchronologique : la plus récente d\'abord');
            self::assertStringNotContainsString('Zzhist supprimée', $body, 'removedAt IS NOT NULL : hors historique');
            self::assertStringNotContainsString('id="evaluation-' . $removed . '"', $page->body);
            self::assertStringContainsString('Zzhist supprimée', $journal, 'consultable dans le journal');
            self::assertStringContainsString('id="evaluation-supprimee-' . $removed . '"', $journal);
            self::assertMatchesRegularExpression(
                '/\b2\s+évaluations\s+enregistrées/u',
                $body,
                'compteur sans la supprimée'
            );
            self::assertStringContainsString('id="evaluation-' . $evening . '"', $body, 'carte dépliable');
            self::assertStringContainsString('A : éveillé (alert)', $body, 'détail en lecture seule');
            self::assertStringContainsString('Lecture seule', $body);
            self::assertStringContainsString('href="/evaluations/edit?id=' . $morning . '"', $body, 'Modifier (UC4)');
            self::assertStringContainsString('action="/evaluations/delete"', $body, 'Supprimer (UC5)');
            self::assertStringContainsString('Réservé aux médecins', $body);
            self::assertStringContainsString('/js/evaluation-delete.js', $page->body);
        } finally {
            $this->deleteEvaluations('Zzhist');
        }
    }

    public function testCaregiversOnlyReadEvaluations(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 08:00:00', 'Zzhist lecture');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $nurse = ['csrf' => $csrf, 'idPractitioner' => 'PRA04', 'password' => 'x'];

            $delete = $this->postForm('/evaluations/delete', ['id' => $id] + $nurse, self::JSON);
            self::assertSame(403, $delete->status, 'soignant : suppression refusée');

            $edit = $this->get('/evaluations/edit?id=' . $id);
            $update = $this->postForm('/evaluations/update?id=' . $id, [
                'csrf' => $this->csrfFrom($edit),
                'version' => $this->versionFrom($edit->body),
                'effectiveDateTime' => '2026-10-14T08:00',
                'summary' => 'Zzhist lecture corrigée',
            ] + $nurse, self::JSON);
            self::assertSame(403, $update->status, 'soignant : modification refusée');

            self::assertSame([], $this->auditTrail($id), 'aucune écriture');
            self::assertStringContainsString('Zzhist lecture', $this->get('/sejour?id=1')->body, 'toujours affichée');
        } finally {
            $this->deleteEvaluations('Zzhist');
        }
    }

    public function testEmptyStateAndUnknownEpisode(): void
    {
        $empty = $this->get('/sejour?id=3')->body;
        self::assertStringContainsString('Aucune évaluation enregistrée pour ce séjour.', $empty);
        self::assertStringContainsString('Nouvelle évaluation classique', $empty, 'raccourci vers l\'UC1');

        $closed = $this->get('/sejour?id=21')->body;
        self::assertStringContainsString('Le séjour est clos', $closed, 'pas de raccourci sur un séjour clos');

        self::assertSame(404, $this->get('/sejour?id=999999')->status, 'séjour inexistant');
    }

    private function versionFrom(string $body): string
    {
        if (preg_match('/name="version" value="([0-9a-f]{64})"/', $body, $m) !== 1) {
            self::fail('Aucune version dans le formulaire.');
        }

        return $m[1];
    }
}

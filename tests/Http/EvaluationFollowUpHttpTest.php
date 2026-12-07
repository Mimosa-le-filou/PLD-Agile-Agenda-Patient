<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * Retours PO du 02/12/2026, de bout en bout :
 *  - « ajouter des observations a posteriori » : POST /evaluations/notes/create (retour d'analyses, réaction au
 *    traitement), sur une évaluation classique ou un bilan de déchocage, sans modifier l'évaluation ; tracée ;
 *  - « que la suppression soit notée dans le suivi » et « si erreur, pouvoir revenir en arrière » : journal des
 *    évaluations supprimées et POST /evaluations/restore (fiches retirées avec l'évaluation rétablies, pas les
 *    autres) ;
 *  - « remodifier à partir de l'historique » : GET /evaluations/edit?id=…&restore=<trace> replace l'ancienne
 *    valeur dans le formulaire, sans rien écrire.
 */
final class EvaluationFollowUpHttpTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testDoctorAddsFollowUpObservationsWithoutChangingTheEvaluation(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 08:00:00', 'Zzfollow évaluation');
            $shockRoom = $this->createShockRoom('2026-10-14 06:00:00', 'Zzfollow bilan');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $fields = [
                'csrf' => $csrf, 'id' => $id, 'kind' => 'ANALYSIS_RESULT',
                'text' => 'Hémocultures positives à E. coli, antibiogramme en cours.',
                'idPractitioner' => 'PRA02', 'password' => 'x',
            ];

            $saved = $this->postForm('/evaluations/notes/create', $fields, self::JSON);
            self::assertSame(200, $saved->status, $saved->body);
            self::assertMatchesRegularExpression(
                '#^/sejour\?id=1&evaluation=' . $id . '&note=\d+\#evaluation-' . $id . '$#',
                (string) ($saved->json()['redirect'] ?? '')
            );
            $onShockRoom = $this->postForm('/evaluations/notes/create', [
                'id' => $shockRoom, 'kind' => 'TREATMENT_RESPONSE', 'text' => 'Bonne réponse au remplissage.',
            ] + $fields, self::JSON);
            self::assertSame(200, $onShockRoom->status, 'aussi sur un bilan de déchocage');

            $stmt = $this->pdo()->prepare(
                'SELECT kind, text, idPractitioner FROM ClinicalImpressionNote WHERE idClinicalImpression = ?'
            );
            $stmt->execute([$id]);
            self::assertSame(
                [['ANALYSIS_RESULT', 'Hémocultures positives à E. coli, antibiogramme en cours.', 'PRA02']],
                $stmt->fetchAll(\PDO::FETCH_NUM)
            );
            $summary = $this->pdo()->prepare('SELECT summary FROM ClinicalImpression WHERE idClinicalImpression = ?');
            $summary->execute([$id]);
            self::assertSame('Zzfollow évaluation', $summary->fetchColumn(), 'l\'évaluation n\'est pas modifiée');
            $trail = $this->auditTrail($id);
            self::assertSame('observation-complementaire', $trail[0]['field'] ?? null, 'tracée');
            self::assertStringStartsWith('Retour d\'analyses', (string) $trail[0]['detail']);

            $record = $this->get('/sejour?id=1&evaluation=' . $id . '&note=1')->body;
            self::assertStringContainsString('Observation complémentaire ajoutée', $record);
            self::assertStringContainsString('Observations complémentaires', $record);
            self::assertStringContainsString('Hémocultures positives à E. coli', $record);
            self::assertStringContainsString('Bonne réponse au remplissage.', $record);
            self::assertStringContainsString('Réaction au traitement', $record);
            self::assertStringContainsString('<strong>Observation complémentaire</strong>', $record, 'dans le suivi');
            self::assertStringContainsString('action="/evaluations/notes/create"', $record);
            self::assertStringContainsString('/js/dialog-form.js', $record);

            $url = '/evaluations/notes/create';
            self::assertSame(403, $this->postForm($url, ['csrf' => ''] + $fields, self::JSON)->status, 'CSRF');
            self::assertSame(
                403,
                $this->postForm($url, ['idPractitioner' => 'PRA04'] + $fields, self::JSON)->status,
                'soignant (RG5)'
            );
            $invalid = $this->postForm($url, ['kind' => 'X', 'text' => '', 'password' => ''] + $fields, self::JSON);
            self::assertSame(422, $invalid->status);
            self::assertEqualsCanonicalizing(['kind', 'text', 'password'], array_keys($invalid->json()['errors']));
            self::assertSame(404, $this->postForm($url, ['id' => '999999'] + $fields, self::JSON)->status);
            $stmt->execute([$id]);
            self::assertCount(1, $stmt->fetchAll(), 'aucune écriture sur refus');
        } finally {
            $this->deleteEvaluations('Zzfollow');
        }
    }

    public function testRemovedEvaluationIsListedAndCanBeRestored(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 08:00:00', 'Zzfollow à restaurer');
            $page = $this->get('/sejour?id=1');
            $csrf = $this->csrfFrom($page);
            $auth = ['csrf' => $csrf, 'idPractitioner' => 'PRA02', 'password' => 'x'];
            // Une fiche retirée lors d'une modification (avant la suppression) reste retirée à la restauration.
            $this->pdo()->prepare(
                "UPDATE ClinicalObservation SET removedAt = '2026-10-14 09:00:00'
                 WHERE idClinicalImpression = ? AND category = 'CARDIOVASCULAR'"
            )->execute([$id]);
            self::assertSame(200, $this->postForm('/evaluations/delete', [
                'id' => $id, 'reason' => 'Zzfollow erreur',
            ] + $auth, self::JSON)->status);

            $journal = explode('id="titre-evaluations-supprimees"', $this->get('/sejour?id=1')->body, 2)[1] ?? '';
            self::assertStringContainsString('Évaluations supprimées (', $this->get('/sejour?id=1')->body);
            self::assertStringContainsString('Zzfollow à restaurer', $journal, 'contenu consultable');
            self::assertStringContainsString('A : éveillé (alert)', $journal, 'fiches retirées avec elle');
            self::assertStringContainsString('motif : Zzfollow erreur', $journal, 'motif de la suppression');
            self::assertStringContainsString('action="/evaluations/restore"', $journal, 'restauration proposée');

            self::assertSame(
                422,
                $this->postForm('/evaluations/restore', ['id' => $id, 'password' => ''] + $auth, self::JSON)->status
            );
            self::assertSame(
                403,
                $this->postForm('/evaluations/restore', ['id' => $id, 'idPractitioner' => 'PRA04'] + $auth, self::JSON)
                    ->status
            );
            $restored = $this->postForm('/evaluations/restore', ['id' => $id] + $auth, self::JSON);
            self::assertSame(200, $restored->status, $restored->body);

            $observations = $this->pdo()->prepare(
                'SELECT category, removedAt IS NULL FROM ClinicalObservation WHERE idClinicalImpression = ?
                 ORDER BY category'
            );
            $observations->execute([$id]);
            self::assertSame(
                [['CARDIOVASCULAR', 0], ['NEUROLOGICAL', 1]],
                array_map(
                    static fn (array $r): array => [$r[0], (int) $r[1]],
                    $observations->fetchAll(\PDO::FETCH_NUM)
                ),
                'seules les fiches retirées avec l\'évaluation sont rétablies'
            );
            self::assertSame(['suppression', 'restauration'], array_column($this->auditTrail($id), 'field'));
            [$history] = explode('id="titre-evaluations-supprimees"', $this->get('/sejour?id=1')->body, 2);
            self::assertStringContainsString('id="evaluation-' . $id . '"', $history, 'de retour dans l\'historique');
        } finally {
            $this->deleteEvaluations('Zzfollow');
        }
    }

    public function testAnOldValueIsPutBackInTheEditFormWithoutSaving(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 08:00:00', 'Zzfollow synthèse initiale');
            $this->pdo()->prepare(
                "INSERT INTO AuditEvent (entity, entityId, field, oldValue, newValue, author)
                 VALUES ('ClinicalImpression', ?, 'summary', 'Zzfollow synthèse d''avant',
                         'Zzfollow synthèse initiale', 'Dr Karim Benali (médecin, authentification factice)')"
            )->execute([$id]);
            $idEvent = (string) $this->pdo()->lastInsertId();

            $record = $this->get('/sejour?id=1')->body;
            self::assertStringContainsString(
                'href="/evaluations/edit?id=' . $id . '&amp;restore=' . $idEvent . '"',
                $record,
                'lien « Revenir à cette valeur »'
            );

            $form = $this->get('/evaluations/edit?id=' . $id . '&restore=' . $idEvent);
            self::assertSame(200, $form->status);
            self::assertStringContainsString('>Zzfollow synthèse d&#039;avant</textarea>', $form->body);
            self::assertStringContainsString('data-restored-field="summary"', $form->body);
            self::assertStringContainsString('Synthèse clinique à l&#039;admission', $form->body);
            $summary = $this->pdo()->prepare('SELECT summary FROM ClinicalImpression WHERE idClinicalImpression = ?');
            $summary->execute([$id]);
            self::assertSame('Zzfollow synthèse initiale', $summary->fetchColumn(), 'rien n\'est écrit');
        } finally {
            $this->deleteEvaluations('Zzfollow');
        }
    }
}

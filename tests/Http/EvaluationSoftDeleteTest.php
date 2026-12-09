<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC5 de bout en bout (US-06, T6.4) : POST /evaluations/delete tel que l'envoie evaluation-delete.js (AJAX) ou
 * le formulaire sans JavaScript. Suppression logique (RG10) : removedAt renseigné sur l'évaluation et ses fiches,
 * lignes conservées, aucune requête DELETE dans le code de l'application, trace d'annulation dans AuditEvent,
 * évaluation retirée de l'historique. Refus 403 (jeton CSRF, soignant), 404 (inexistante, déjà supprimée), 422
 * (médecin ou mot de passe manquant). Données de database/test.sql : séjour 1, médecin PRA02, soignant PRA04.
 */
final class EvaluationSoftDeleteTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    /** Code de l'application qui écrit les évaluations : aucun DELETE SQL ne doit y figurer (RG10). */
    private const EVALUATION_SOURCES = [
        'src/Dao/ClinicalImpressionDao.php',
        'src/Dao/ClinicalObservationDao.php',
        'src/Dao/ShockRoomAssessmentDao.php',
        'src/Service/EvaluationService.php',
        'src/Controller/EvaluationController.php',
    ];

    public function testEvaluationIsRemovedLogicallyAndTraced(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzdelete erreur de dossier');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));

            $deleted = $this->postForm('/evaluations/delete', [
                'csrf' => $csrf,
                'id' => $id,
                'idPractitioner' => 'PRA02',
                'password' => 'x',
                'reason' => 'saisie dans le mauvais dossier',
            ], self::JSON);

            self::assertSame(200, $deleted->status, $deleted->body);
            self::assertTrue($deleted->json()['ok'] ?? false);
            self::assertSame($id, $deleted->json()['id'] ?? null, 'evaluation-delete.js retire cette carte');
            self::assertStringContainsString('14/10/2026 14:00', (string) ($deleted->json()['message'] ?? ''));

            $impression = $this->pdo()->prepare(
                'SELECT removedAt FROM ClinicalImpression WHERE idClinicalImpression = ?'
            );
            $impression->execute([$id]);
            self::assertNotNull($impression->fetchColumn(), 'ligne conservée, removedAt renseigné (RG10)');
            $observations = $this->pdo()->prepare(
                'SELECT COUNT(*), SUM(removedAt IS NOT NULL) FROM ClinicalObservation WHERE idClinicalImpression = ?'
            );
            $observations->execute([$id]);
            self::assertSame(['2', '2'], array_map('strval', $observations->fetch(\PDO::FETCH_NUM)), 'fiches suivies');

            $trail = $this->auditTrail($id);
            self::assertCount(1, $trail);
            self::assertSame('suppression', $trail[0]['field']);
            self::assertSame('STANDARD', $trail[0]['oldValue']);
            self::assertSame('Dr Karim Benali (médecin, authentification factice)', $trail[0]['author']);
            self::assertStringContainsString('RG10', (string) $trail[0]['detail']);
            self::assertStringContainsString('motif : saisie dans le mauvais dossier', (string) $trail[0]['detail']);

            [$history, $journal] = explode(
                'id="titre-evaluations-supprimees"',
                $this->get('/sejour?id=1')->body,
                2
            ) + [1 => ''];
            self::assertStringNotContainsString('Zzdelete erreur de dossier', $history, 'hors de l\'historique');
            self::assertStringContainsString('Zzdelete erreur de dossier', $journal, 'journal des suppressions');
            self::assertStringContainsString('motif : saisie dans le mauvais dossier', $journal, 'suppression notée');
            self::assertSame(
                404,
                $this->postForm('/evaluations/delete', [
                    'csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x',
                ], self::JSON)->status,
                'déjà supprimée'
            );
            self::assertSame(404, $this->get('/evaluations/edit?id=' . $id)->status, 'ne se modifie plus');
        } finally {
            $this->deleteEvaluations('Zzdelete');
        }
    }

    public function testRefusalsWriteNothing(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzdelete refus');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $doctor = ['id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x'];

            self::assertSame(403, $this->postForm('/evaluations/delete', $doctor, self::JSON)->status, 'sans CSRF');
            self::assertSame(
                403,
                $this->postForm(
                    '/evaluations/delete',
                    ['csrf' => $csrf, 'idPractitioner' => 'PRA04'] + $doctor,
                    self::JSON
                )->status,
                'soignant (RG5)'
            );
            $missing = $this->postForm(
                '/evaluations/delete',
                ['csrf' => $csrf, 'idPractitioner' => '', 'password' => ''] + $doctor,
                self::JSON
            );
            self::assertSame(422, $missing->status);
            self::assertEqualsCanonicalizing(
                ['idPractitioner', 'password'],
                array_keys($missing->json()['errors'] ?? [])
            );
            self::assertSame(
                404,
                $this->postForm(
                    '/evaluations/delete',
                    ['csrf' => $csrf, 'id' => '999999'] + $doctor,
                    self::JSON
                )->status,
                'inexistante'
            );

            $stmt = $this->pdo()->prepare('SELECT removedAt FROM ClinicalImpression WHERE idClinicalImpression = ?');
            $stmt->execute([$id]);
            self::assertNull($stmt->fetchColumn(), 'toujours active');
            self::assertSame([], $this->auditTrail($id));
        } finally {
            $this->deleteEvaluations('Zzdelete');
        }
    }

    public function testWithoutJavaScriptTheRecordShowsTheConfirmation(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzdelete sans js');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));

            $response = $this->postForm('/evaluations/delete', [
                'csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x',
            ]);

            self::assertSame(303, $response->status);
            $location = $response->headers['location'] ?? '';
            self::assertSame('/sejour?id=1&evaluationRemoved=' . $id . '#titre-evaluations', $location);
            $record = $this->get((string) strstr($location, '#', true))->body;
            self::assertMatchesRegularExpression(
                '/data-evaluation-removed\s*>/',
                $record,
                'message de suppression visible (sans attribut hidden)'
            );
        } finally {
            $this->deleteEvaluations('Zzdelete');
        }
    }

    public function testApplicationCodeHasNoSqlDelete(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::EVALUATION_SOURCES as $file) {
            $code = (string) file_get_contents($root . '/' . $file);
            self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b/i', $code, $file . ' : zéro DELETE SQL');
        }
    }
}

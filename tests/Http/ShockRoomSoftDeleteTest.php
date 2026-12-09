<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC8 de bout en bout (US-04, T4.5) : POST /evaluations/shock-room/delete tel que l'envoie evaluation-delete.js.
 * Suppression logique (RG10 : removedAt renseigné, lignes et bilan conservés, zéro DELETE SQL), trace d'annulation
 * dans AuditEvent, libération de shockRoomKey (un nouveau bilan peut être saisi), refus 403 / 404 / 422 sans
 * écriture ; puis, retour PO du 02/12/2026, le bilan supprimé reste visible dans le journal du dossier et peut être
 * restauré (409 si un autre bilan est actif entre-temps).
 */
final class ShockRoomSoftDeleteTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testShockRoomIsRemovedLogicallyAndFreesItsPlace(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrdelete erreur de dossier');
            $page = $this->get('/sejour?id=1');
            $csrf = $this->csrfFrom($page);
            self::assertSame(409, $this->get('/evaluations/shock-room/new?idEpisodeOfCare=1')->status, 'place prise');

            $response = $this->postForm('/evaluations/shock-room/delete', [
                'csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x',
                'reason' => 'saisie dans le mauvais dossier',
            ], self::JSON);

            self::assertSame(200, $response->status, $response->body);
            self::assertTrue($response->json()['ok'] ?? false);
            self::assertSame($id, $response->json()['id'] ?? null);
            self::assertSame(1, $response->json()['idEpisodeOfCare'] ?? null);

            $row = $this->pdo()->prepare(
                'SELECT c.removedAt, c.shockRoomKey, COUNT(s.idShockRoomAssessment) FROM ClinicalImpression c
                 LEFT JOIN ShockRoomAssessment s ON s.idClinicalImpression = c.idClinicalImpression
                 WHERE c.idClinicalImpression = ? GROUP BY c.idClinicalImpression'
            );
            $row->execute([$id]);
            [$removedAt, $key, $assessments] = $row->fetch(\PDO::FETCH_NUM);
            self::assertNotNull($removedAt, 'ligne conservée, removedAt renseigné (RG10)');
            self::assertNull($key, 'shockRoomKey libéré');
            self::assertSame('1', (string) $assessments, 'bilan conservé');

            $trail = $this->auditTrail($id);
            self::assertCount(1, $trail);
            self::assertSame('suppression', $trail[0]['field']);
            self::assertSame('SHOCK_ROOM', $trail[0]['oldValue']);
            self::assertSame('Dr Karim Benali (médecin, authentification factice)', $trail[0]['author']);
            self::assertStringContainsString('bilan de déchocage', (string) $trail[0]['detail']);
            self::assertStringContainsString('motif : saisie dans le mauvais dossier', (string) $trail[0]['detail']);

            // Place libérée : un nouveau bilan peut être saisi sur le séjour.
            $form = $this->get('/evaluations/shock-room/new?idEpisodeOfCare=1');
            self::assertSame(200, $form->status, 'la contrainte uq_clinicalimpression_shockroom libère la place');
            $created = $this->postForm('/evaluations/shock-room/create?idEpisodeOfCare=1', [
                'csrf' => $this->csrfFrom($form), 'effectiveDateTime' => '2026-10-14T10:00',
                'glasgowScore' => '14', 'summary' => 'Zzsrdelete nouveau bilan',
                'idPractitioner' => 'PRA01', 'password' => 'x',
            ], self::JSON);
            self::assertSame(200, $created->status, $created->body);

            [$history, $journal] = explode('id="titre-evaluations-supprimees"', $this->get('/sejour?id=1')->body, 2)
                + [1 => ''];
            self::assertStringNotContainsString('Zzsrdelete erreur de dossier', $history, 'hors de l\'historique');
            self::assertStringContainsString('Zzsrdelete nouveau bilan', $history);
            self::assertStringContainsString('Zzsrdelete erreur de dossier', $journal, 'suppression notée');
            self::assertMatchesRegularExpression('/Supprimée le [0-9\/]+ à [0-9:]+ par Dr Karim Benali/u', $journal);

            self::assertSame(404, $this->postForm('/evaluations/shock-room/delete', [
                'csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x',
            ], self::JSON)->status, 'déjà supprimé');
            self::assertSame(404, $this->get('/evaluations/shock-room/edit?id=' . $id)->status, 'ne se modifie plus');
        } finally {
            $this->deleteEvaluations('Zzsrdelete');
        }
    }

    public function testRefusedDeletionsWriteNothing(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrdelete refus');
            $standard = $this->createEvaluation('2026-10-14 14:00:00', 'Zzsrdelete classique');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $fields = ['csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x'];
            $url = '/evaluations/shock-room/delete';

            self::assertSame(403, $this->postForm($url, ['csrf' => ''] + $fields, self::JSON)->status, 'CSRF');
            self::assertSame(
                403,
                $this->postForm($url, ['idPractitioner' => 'PRA04'] + $fields, self::JSON)->status,
                'soignant (RG5)'
            );
            $missing = $this->postForm($url, ['idPractitioner' => '', 'password' => ''] + $fields, self::JSON);
            self::assertSame(422, $missing->status);
            self::assertEqualsCanonicalizing(['idPractitioner', 'password'], array_keys($missing->json()['errors']));
            self::assertSame(
                404,
                $this->postForm($url, ['id' => $standard] + $fields, self::JSON)->status,
                'une évaluation classique se supprime par /evaluations/delete (UC5)'
            );

            $active = $this->pdo()->prepare('SELECT removedAt FROM ClinicalImpression WHERE idClinicalImpression = ?');
            $active->execute([$id]);
            self::assertNull($active->fetchColumn(), 'toujours actif');
            self::assertSame([], $this->auditTrail($id));

            // Sans JavaScript : redirection 303 vers le dossier.
            $plain = $this->postForm($url, $fields);
            self::assertSame(303, $plain->status);
            self::assertSame(
                '/sejour?id=1&evaluationRemoved=' . $id . '#titre-evaluations',
                $plain->headers['location'] ?? null
            );
        } finally {
            $this->deleteEvaluations('Zzsrdelete');
        }
    }

    public function testRemovedShockRoomCanBeRestoredOnlyIfThePlaceIsFree(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrdelete à restaurer');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $auth = ['csrf' => $csrf, 'idPractitioner' => 'PRA02', 'password' => 'x'];
            self::assertSame(
                200,
                $this->postForm('/evaluations/shock-room/delete', ['id' => $id] + $auth, self::JSON)->status
            );
            $other = $this->createShockRoom('2026-10-14 10:00:00', 'Zzsrdelete remplaçant');

            $taken = $this->postForm('/evaluations/restore', ['id' => $id] + $auth, self::JSON);
            self::assertSame(409, $taken->status, 'un seul bilan actif par séjour');
            self::assertStringContainsString('Un autre bilan', (string) ($taken->json()['errors']['form'] ?? ''));

            $this->pdo()->prepare(
                'UPDATE ClinicalImpression SET removedAt = CURRENT_TIMESTAMP WHERE idClinicalImpression = ?'
            )->execute([$other]);
            $restored = $this->postForm('/evaluations/restore', ['id' => $id] + $auth, self::JSON);
            self::assertSame(200, $restored->status, $restored->body);
            self::assertSame(
                sprintf('/sejour?id=1&evaluation=%s&restored=1#evaluation-%s', $id, $id),
                $restored->json()['redirect'] ?? null
            );
            self::assertSame(
                ['suppression', 'restauration'],
                array_column($this->auditTrail($id), 'field'),
                'suppression puis restauration tracées'
            );
            $record = $this->get('/sejour?id=1&evaluation=' . $id . '&restored=1')->body;
            self::assertStringContainsString('restauré', $record);
            self::assertStringContainsString('<strong>Restauration</strong>', $record, 'dans le suivi');
            self::assertStringContainsString('<strong>Suppression</strong>', $record, 'la suppression reste notée');
            self::assertSame(
                404,
                $this->postForm('/evaluations/restore', ['id' => $id] + $auth, self::JSON)->status,
                'déjà actif'
            );
        } finally {
            $this->deleteEvaluations('Zzsrdelete');
        }
    }

    public function testShockRoomCodeNeverDeletesRows(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (
            [
                'src/Dao/ShockRoomAssessmentDao.php',
                'src/Dao/ClinicalImpressionDao.php',
                'src/Dao/ClinicalImpressionNoteDao.php',
                'src/Service/ShockRoomService.php',
                'src/Controller/ShockRoomController.php',
            ] as $file
        ) {
            self::assertDoesNotMatchRegularExpression(
                '/DELETE\s+FROM/i',
                (string) file_get_contents($root . '/' . $file),
                $file . ' : RG10, aucune suppression physique'
            );
        }
    }
}

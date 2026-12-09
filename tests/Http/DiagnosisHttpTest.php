<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * US-07 de bout en bout (T7.5) : diagnostics du séjour depuis le dossier et protocoles suggérés à la prescription.
 * POST /diagnoses/create (à l'issue d'une évaluation, retour PO), /diagnoses/status (cycle des statuts),
 * /diagnoses/delete (suppression logique RG10) et GET /diagnoses/suggested-protocols ; refus CSRF / 403 / 404 /
 * 409 / 422 sans écriture ; traçabilité AuditEvent. Données de database/test.sql : séjour 1 en cours, séjour 4
 * clos, pathologies PTH01 (sepsis, protocole actif PLD01) et PTH03 (protocole retiré PLD03), médecin PRA02,
 * soignant PRA04. Les diagnostics de test portent une note « Zzdiag ».
 */
final class DiagnosisHttpTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testDiagnosisPosedAfterAnEvaluationGuidesThePrescription(): void
    {
        try {
            $evaluation = $this->createEvaluation('2026-10-14 08:00:00', 'Zzdiag évaluation');
            $page = $this->get('/sejour?id=1');
            self::assertStringContainsString('id="titre-diagnostics"', $page->body, 'bloc du dossier');
            self::assertStringContainsString('action="/diagnoses/create?idEpisodeOfCare=1"', $page->body);
            self::assertStringContainsString(
                'name="idClinicalImpression" value="' . $evaluation . '"',
                $page->body,
                'retour PO : poser un diagnostic depuis l\'évaluation'
            );

            $saved = $this->postForm('/diagnoses/create?idEpisodeOfCare=1', [
                'csrf' => $this->csrfFrom($page), 'idPathology' => 'PTH01', 'status' => 'PROVISIONAL',
                'note' => 'Zzdiag foyer urinaire probable', 'idClinicalImpression' => $evaluation,
                'idPractitioner' => 'PRA02', 'password' => 'x',
            ], self::JSON);
            self::assertSame(200, $saved->status, $saved->body);
            $id = $this->diagnosisId('Zzdiag foyer urinaire probable');
            self::assertSame(
                sprintf('/sejour?id=1&diagnostic=%s#diagnostic-%s', $id, $id),
                $saved->json()['redirect'] ?? null
            );

            $row = $this->pdo()->prepare(
                'SELECT idPathology, idClinicalImpression, clinicalStatus, verificationStatus FROM EpisodeDiagnosis
                 WHERE idEpisodeDiagnosis = ?'
            );
            $row->execute([$id]);
            self::assertSame(['PTH01', $evaluation, 'ACTIVE', 'PROVISIONAL'], $row->fetch(\PDO::FETCH_NUM));
            $trail = $this->diagnosisTrail($id);
            self::assertSame([['creation', null, 'PROVISIONAL']], array_map(
                static fn (array $e): array => [$e['field'], $e['oldValue'], $e['newValue']],
                $trail
            ));
            self::assertStringContainsString('Sepsis et choc septique', (string) $trail[0]['detail']);
            self::assertStringContainsString('posé lors de l\'évaluation du 14/10/2026 08:00', $trail[0]['detail']);

            $record = $this->get('/sejour?id=1&diagnostic=' . $id)->body;
            self::assertStringContainsString('id="diagnosis-' . $id . '"', $record);
            self::assertStringContainsString('diagnosis-status--provisional', $record, 'badge de statut');
            self::assertStringContainsString('Diagnostics retenus à l\'issue de l&#039;évaluation', $record);
            self::assertStringContainsString('href="#diagnosis-' . $id . '"', $record, 'rappel dans l\'évaluation');
            self::assertStringContainsString('Choc septique : prise en charge initiale', $record, 'suggéré');
            self::assertStringNotContainsString('Sédation continue (ancienne version)', $record, 'protocole retiré');

            $json = $this->get('/diagnoses/suggested-protocols?idEpisodeOfCare=1');
            self::assertSame(200, $json->status);
            self::assertSame(['PLD01'], array_column($json->json()['protocols'] ?? [], 'idPlanDefinition'));
            self::assertSame(400, $this->get('/diagnoses/suggested-protocols?idEpisodeOfCare=x')->status);

            $prescription = $this->get('/care-plans/new?idEpisodeOfCare=1')->body;
            self::assertStringContainsString('Protocoles de soins suggérés', $prescription, 'encart du CarePlan');
            self::assertStringContainsString('data-suggested-protocol="PLD01"', $prescription);
        } finally {
            $this->deleteEvaluations('Zzdiag');
            $this->deleteDiagnoses('Zzdiag');
        }
    }

    public function testStatusLifecycleIsControlledAndTraced(): void
    {
        try {
            $id = $this->createDiagnosis('PTH01', 'Zzdiag cycle');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $change = fn (string $status): HttpResponse => $this->postForm('/diagnoses/status', [
                'csrf' => $csrf, 'id' => $id, 'status' => $status, 'idPractitioner' => 'PRA02', 'password' => 'x',
            ], self::JSON);

            self::assertSame(200, $change('CONFIRMED')->status, 'provisoire → confirmé');
            $same = $change('CONFIRMED');
            self::assertSame(422, $same->status, 'déjà confirmé');
            self::assertSame(200, $change('RESOLVED')->status, 'confirmé → résolu');
            $forbidden = $change('REFUTED');
            self::assertSame(422, $forbidden->status, 'résolu → écarté : non admis');
            self::assertStringContainsString(
                'possible : Confirmé',
                (string) ($forbidden->json()['errors']['status'] ?? '')
            );
            self::assertSame(
                [],
                $this->get('/diagnoses/suggested-protocols?idEpisodeOfCare=1')->json()['protocols'] ?? null,
                'une pathologie résolue ne guide plus la prescription'
            );
            self::assertSame(200, $change('CONFIRMED')->status, 'récidive : résolu → confirmé');

            self::assertSame(
                [['status', 'PROVISIONAL', 'CONFIRMED'], ['status', 'CONFIRMED', 'RESOLVED'],
                    ['status', 'RESOLVED', 'CONFIRMED']],
                array_map(
                    static fn (array $e): array => [$e['field'], $e['oldValue'], $e['newValue']],
                    array_slice($this->diagnosisTrail($id), 1)
                ),
                'chaque changement tracé, ancien → nouveau'
            );
            $row = $this->pdo()->prepare(
                'SELECT clinicalStatus, verificationStatus FROM EpisodeDiagnosis WHERE idEpisodeDiagnosis = ?'
            );
            $row->execute([$id]);
            self::assertSame(['ACTIVE', 'CONFIRMED'], $row->fetch(\PDO::FETCH_NUM));

            self::assertSame(403, $this->postForm('/diagnoses/status', [
                'csrf' => $csrf, 'id' => $id, 'status' => 'REFUTED', 'idPractitioner' => 'PRA04', 'password' => 'x',
            ], self::JSON)->status, 'soignant (RG5)');
            self::assertSame(403, $this->postForm('/diagnoses/status', [
                'csrf' => '', 'id' => $id, 'status' => 'REFUTED', 'idPractitioner' => 'PRA02', 'password' => 'x',
            ], self::JSON)->status, 'CSRF');
            self::assertSame(404, $this->postForm('/diagnoses/status', [
                'csrf' => $csrf, 'id' => '999999', 'status' => 'REFUTED', 'idPractitioner' => 'PRA02',
                'password' => 'x',
            ], self::JSON)->status);
        } finally {
            $this->deleteDiagnoses('Zzdiag');
        }
    }

    public function testInvalidDuplicateAndClosedStayDiagnosesAreRefused(): void
    {
        try {
            $other = $this->createEvaluation('2026-10-13 10:00:00', 'Zzdiag autre séjour', 2);
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $fields = [
                'csrf' => $csrf, 'idPathology' => 'PTH02', 'status' => 'CONFIRMED', 'note' => 'Zzdiag doublon',
                'idPractitioner' => 'PRA02', 'password' => 'x',
            ];
            self::assertSame(200, $this->postForm('/diagnoses/create?idEpisodeOfCare=1', $fields, self::JSON)->status);

            $duplicate = $this->postForm('/diagnoses/create?idEpisodeOfCare=1', $fields, self::JSON);
            self::assertSame(409, $duplicate->status, 'pathologie déjà diagnostiquée sur le séjour');
            self::assertStringContainsString(
                'déjà un diagnostic actif',
                (string) $duplicate->json()['errors']['idPathology']
            );

            $invalid = $this->postForm('/diagnoses/create?idEpisodeOfCare=1', [
                'idPathology' => 'PTH99', 'status' => 'RESOLVED', 'idClinicalImpression' => $other, 'password' => '',
            ] + $fields, self::JSON);
            self::assertSame(422, $invalid->status);
            self::assertEqualsCanonicalizing(
                ['idPathology', 'status', 'idClinicalImpression', 'password'],
                array_keys($invalid->json()['errors'])
            );
            self::assertSame(
                404,
                $this->postForm('/diagnoses/create?idEpisodeOfCare=4', $fields, self::JSON)->status,
                'séjour clos'
            );
            self::assertSame(
                403,
                $this->postForm(
                    '/diagnoses/create?idEpisodeOfCare=1',
                    ['idPractitioner' => 'PRA04'] + $fields,
                    self::JSON
                )->status
            );
            self::assertSame(
                403,
                $this->postForm('/diagnoses/create?idEpisodeOfCare=1', ['csrf' => ''] + $fields, self::JSON)->status
            );
            $count = $this->pdo()->prepare(
                "SELECT COUNT(*) FROM EpisodeDiagnosis WHERE note LIKE 'Zzdiag%' AND removedAt IS NULL"
            );
            $count->execute();
            self::assertSame('1', (string) $count->fetchColumn(), 'un seul diagnostic écrit');
        } finally {
            $this->deleteEvaluations('Zzdiag');
            $this->deleteDiagnoses('Zzdiag');
        }
    }

    public function testDiagnosisIsRemovedLogicallyAndStaysVisible(): void
    {
        try {
            $id = $this->createDiagnosis('PTH03', 'Zzdiag erreur');
            $csrf = $this->csrfFrom($this->get('/sejour?id=1'));
            $fields = [
                'csrf' => $csrf, 'id' => $id, 'idPractitioner' => 'PRA02', 'password' => 'x',
                'reason' => 'mauvais patient',
            ];

            $removed = $this->postForm('/diagnoses/delete', $fields, self::JSON);
            self::assertSame(200, $removed->status, $removed->body);
            $row = $this->pdo()->prepare('SELECT removedAt FROM EpisodeDiagnosis WHERE idEpisodeDiagnosis = ?');
            $row->execute([$id]);
            self::assertNotNull($row->fetchColumn(), 'ligne conservée (RG10)');
            $trail = $this->diagnosisTrail($id);
            self::assertSame('suppression', end($trail)['field']);
            self::assertStringContainsString('motif : mauvais patient', (string) end($trail)['detail']);

            $record = $this->get('/sejour?id=1&diagnosticRetire=' . $id)->body;
            self::assertStringContainsString('Diagnostics retirés (', $record, 'retour PO : suppression visible');
            self::assertStringContainsString('Diagnostic retiré', $record);
            self::assertSame(404, $this->postForm('/diagnoses/delete', $fields, self::JSON)->status, 'déjà retiré');

            // activeKey libère la pathologie : elle peut être diagnostiquée de nouveau.
            self::assertNotSame($id, $this->createDiagnosis('PTH03', 'Zzdiag reposé'));
        } finally {
            $this->deleteDiagnoses('Zzdiag');
        }
    }

    public function testDiagnosisCodeNeverDeletesRows(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['src/Dao/EpisodeDiagnosisDao.php', 'src/Service/DiagnosisService.php'] as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/DELETE\s+FROM/i',
                (string) file_get_contents($root . '/' . $file)
            );
        }
    }

    /** Pose un diagnostic provisoire sur le séjour 1 par l'interface et renvoie son identifiant. */
    private function createDiagnosis(string $idPathology, string $note): string
    {
        $response = $this->postForm('/diagnoses/create?idEpisodeOfCare=1', [
            'csrf' => $this->csrfFrom($this->get('/sejour?id=1')), 'idPathology' => $idPathology,
            'status' => 'PROVISIONAL', 'note' => $note, 'idPractitioner' => 'PRA02', 'password' => 'x',
        ], self::JSON);
        self::assertSame(200, $response->status, $response->body);

        return $this->diagnosisId($note);
    }

    private function diagnosisId(string $note): string
    {
        $stmt = $this->pdo()->prepare(
            'SELECT idEpisodeDiagnosis FROM EpisodeDiagnosis WHERE note = ? AND removedAt IS NULL'
        );
        $stmt->execute([$note]);

        return (string) $stmt->fetchColumn();
    }

    /** @return list<array{field: string, oldValue: ?string, newValue: ?string, detail: ?string}> */
    private function diagnosisTrail(string $id): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT field, oldValue, newValue, detail FROM AuditEvent
             WHERE entity = 'EpisodeDiagnosis' AND entityId = ? ORDER BY idAuditEvent"
        );
        $stmt->execute([$id]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}

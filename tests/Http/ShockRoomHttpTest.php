<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC2 de bout en bout (sprint 4, T4.5) : bouton « Bilan de déchocage » du dossier, formulaire en 4 blocs avec
 * bandeau patient (RG2), refus 400 / 404 / 403 / 422 du POST /evaluations/shock-room/create tel que l'envoie
 * form.js, création conjointe (ClinicalImpression SHOCK_ROOM + ShockRoomAssessment + AuditEvent), retour au
 * dossier, puis 409 pour un second bilan actif sur le séjour (unicité shockRoomKey), place libérée par la
 * suppression logique. Données de database/test.sql : séjour 1 en cours, séjour 21 clos, PRA04 soignant.
 * Les bilans créés (conclusion « Zzshock ») sont effacés dans un finally.
 */
final class ShockRoomHttpTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
    private const URL = '/evaluations/shock-room/create?idEpisodeOfCare=1';

    public function testFormIsReachableFromTheRecordWithItsFourBlocks(): void
    {
        $record = $this->get('/sejour?id=1');
        self::assertStringContainsString('href="/evaluations/shock-room/new?idEpisodeOfCare=1"', $record->body);

        $form = $this->get('/evaluations/shock-room/new?idEpisodeOfCare=1');
        self::assertSame(200, $form->status);
        self::assertStringContainsString('patient-banner', $form->body, 'RG2 : bandeau patient');
        foreach (
            [
                'Contexte et relève SMUR / SAMU', 'Équipe et examen clinique au déchocage',
                'Bilans paracliniques et avis extérieurs', 'Conclusion et score IGS II',
            ] as $block
        ) {
            self::assertStringContainsString($block, $form->body, 'bloc repliable de la spécification');
        }
        self::assertMatchesRegularExpression('/name="glasgowScore"[^>]*min="3" max="15"/', $form->body);
        self::assertMatchesRegularExpression('/name="igs2Score"[^>]*min="0" max="163"/', $form->body);
        self::assertStringContainsString('name="lesions[abdominal]"', $form->body, 'bilan lésionnel par région');
        self::assertStringContainsString('form-row--required', $form->body, 'heure d\'arrivée mise en évidence');
        self::assertStringContainsString('name="idPractitioner"', $form->body, 'authentification factice');

        self::assertSame(404, $this->get('/evaluations/shock-room/new?idEpisodeOfCare=999999')->status);
        self::assertSame(404, $this->get('/evaluations/shock-room/new?idEpisodeOfCare=21')->status, 'séjour clos');
        self::assertSame(400, $this->get('/evaluations/shock-room/new?idEpisodeOfCare=abc')->status);
    }

    public function testCreationIsRefusedThenSavedOnceAndAConflictFollows(): void
    {
        $csrf = $this->csrfFrom($this->get('/evaluations/shock-room/new?idEpisodeOfCare=1'));
        $input = [
            'effectiveDateTime' => '2026-10-14T14:00',
            'arrivalGrade' => 'B',
            'glasgowScore' => '15',
            'hemocue2' => '13,2',
            'crystalloidsVolumeMl' => '500',
            'lesions' => ['abdominal' => 'Pneumopéritoine'],
            'summary' => 'Zzshock laparotomie en urgence',
            'orientation' => 'Bloc opératoire',
            'igs2Score' => '32',
            'idPractitioner' => 'PRA01',
            'password' => 'x',
        ];

        try {
            self::assertSame(403, $this->postForm(self::URL, $input, self::JSON)->status, 'sans jeton CSRF');
            self::assertSame(
                403,
                $this->postForm(self::URL, ['csrf' => $csrf, 'idPractitioner' => 'PRA04'] + $input, self::JSON)->status,
                'soignant sans droit de validation (RG5)'
            );
            self::assertSame(
                404,
                $this->postForm(
                    '/evaluations/shock-room/create?idEpisodeOfCare=21',
                    ['csrf' => $csrf] + $input,
                    self::JSON
                )->status,
                'séjour clos'
            );
            $invalid = $this->postForm(
                self::URL,
                ['csrf' => $csrf, 'glasgowScore' => '16', 'igs2Score' => '-1', 'crystalloidsVolumeMl' => '-500']
                    + $input,
                self::JSON
            );
            self::assertSame(422, $invalid->status, 'bornes cliniques');
            self::assertEqualsCanonicalizing(
                ['glasgowScore', 'igs2Score', 'crystalloidsVolumeMl'],
                array_keys($invalid->json()['errors'] ?? []),
                'erreurs par champ pour form.js'
            );
            self::assertSame(0, $this->countShockRooms(), 'rien n\'est écrit');

            $saved = $this->postForm(self::URL, ['csrf' => $csrf] + $input, self::JSON);
            self::assertSame(200, $saved->status, $saved->body);
            $redirect = (string) ($saved->json()['redirect'] ?? '');
            self::assertMatchesRegularExpression('#^/sejour\?id=1&evaluation=(\d+)\#evaluation-\d+$#', $redirect);
            preg_match('#evaluation=(\d+)#', $redirect, $m);
            $id = $m[1];

            $row = $this->pdo()->prepare(
                'SELECT c.kind, c.idPractitioner, c.orientation, s.glasgowScore, s.hemocue2, s.igs2Score,
                        s.lesionDetails
                 FROM ClinicalImpression c JOIN ShockRoomAssessment s USING (idClinicalImpression)
                 WHERE c.idClinicalImpression = ?'
            );
            $row->execute([$id]);
            $bilan = $row->fetch(\PDO::FETCH_ASSOC);
            self::assertSame('SHOCK_ROOM', $bilan['kind'], 'insertion conjointe');
            self::assertSame('PRA01', $bilan['idPractitioner']);
            self::assertSame('Bloc opératoire', $bilan['orientation']);
            self::assertSame(['15', '13.2', '32'], [
                (string) $bilan['glasgowScore'], (string) $bilan['hemocue2'], (string) $bilan['igs2Score'],
            ]);
            self::assertSame(['abdominal' => 'Pneumopéritoine'], json_decode((string) $bilan['lesionDetails'], true));
            $trail = $this->auditTrail($id);
            self::assertCount(1, $trail, 'une trace de création');
            self::assertSame('creation', $trail[0]['field']);
            self::assertSame('SHOCK_ROOM', $trail[0]['newValue']);
            self::assertStringStartsWith('Dr ', $trail[0]['author']);

            $record = $this->get('/sejour?id=1&evaluation=' . $id)->body;
            self::assertStringContainsString('Bilan de déchocage enregistré le', $record, 'confirmation');
            self::assertStringContainsString('Zzshock laparotomie en urgence', $record, 'résumé dans l\'historique');
            self::assertStringContainsString('Bilan de déchocage saisi', $record, 'plus de second bouton');
            self::assertStringNotContainsString('href="/evaluations/shock-room/new?idEpisodeOfCare=1"', $record);

            // E1 : un second bilan actif sur le séjour est refusé (409), sans écriture.
            $second = $this->postForm(self::URL, ['csrf' => $csrf] + $input, self::JSON);
            self::assertSame(409, $second->status);
            self::assertTrue($second->json()['conflict'] ?? false);
            self::assertSame('/sejour?id=1&evaluation=' . $id . '#evaluation-' . $id, $second->json()['existing']);
            self::assertSame(1, $this->countShockRooms());
            $page = $this->get('/evaluations/shock-room/new?idEpisodeOfCare=1');
            self::assertSame(409, $page->status, 'formulaire refusé, lien vers le bilan existant');
            self::assertStringContainsString('#evaluation-' . $id, $page->body);

            // Suppression logique (UC8, prochain sprint, simulée ici) : shockRoomKey libère la place.
            $this->pdo()->prepare(
                'UPDATE ClinicalImpression SET removedAt = CURRENT_TIMESTAMP WHERE idClinicalImpression = ?'
            )->execute([$id]);
            self::assertSame(200, $this->get('/evaluations/shock-room/new?idEpisodeOfCare=1')->status);
        } finally {
            $this->deleteEvaluations('Zzshock');
        }
    }

    public function testWithoutJavascriptInvalidFormIsRedisplayedWithTheInput(): void
    {
        $csrf = $this->csrfFrom($this->get('/evaluations/shock-room/new?idEpisodeOfCare=1'));

        try {
            $page = $this->postForm(self::URL, [
                'csrf' => $csrf,
                'effectiveDateTime' => '2026-10-14T14:00',
                'glasgowScore' => '2',
                'summary' => 'Zzshock sans javascript',
                'idPractitioner' => 'PRA01',
                'password' => 'secret',
            ]);
            self::assertSame(422, $page->status);
            self::assertStringContainsString(
                'La valeur doit être comprise entre 3 et 15.',
                $page->body
            );
            self::assertStringContainsString('Zzshock sans javascript', $page->body, 'saisie conservée');
            self::assertStringNotContainsString('value="secret"', $page->body, 'mot de passe jamais réaffiché');
            self::assertSame(0, $this->countShockRooms());
        } finally {
            $this->deleteEvaluations('Zzshock');
        }
    }

    /** Bilans de déchocage actifs du séjour 1. */
    private function countShockRooms(): int
    {
        return (int) $this->pdo()->query(
            "SELECT COUNT(*) FROM ClinicalImpression WHERE idEpisodeOfCare = '1' AND shockRoomKey = 1"
        )->fetchColumn();
    }
}

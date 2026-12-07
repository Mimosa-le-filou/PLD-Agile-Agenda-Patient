<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC7 de bout en bout (US-04, T4.5) : GET /evaluations/shock-room/edit (formulaire pré-rempli, empreinte
 * « version », valeurs initiales « data-old ») puis POST /evaluations/shock-room/update tel que l'envoie form.js.
 * Modification nominale avec une trace AuditEvent exacte par champ modifié (oldValue → newValue), médecin
 * signataire inchangé (RG10) ; rejet de concurrence optimiste (409, rien n'est écrit) ; refus 403 / 404 / 422 ;
 * « Revenir à cette valeur » depuis le suivi des modifications (retour PO du 02/12/2026).
 * Données de database/test.sql : séjour 1, médecins PRA01 et PRA02, soignant PRA04.
 */
final class ShockRoomUpdateTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testFormIsPrefilledWithTheVersionFingerprint(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrupdate pré-rempli');

            $form = $this->get('/evaluations/shock-room/edit?id=' . $id);
            self::assertSame(200, $form->status);
            self::assertStringContainsString('Modifier le bilan de déchocage', $form->body);
            self::assertStringContainsString('patient-banner', $form->body, 'RG2 : bandeau patient');
            self::assertStringContainsString('action="/evaluations/shock-room/update?id=' . $id . '"', $form->body);
            self::assertMatchesRegularExpression('/name="version" value="[0-9a-f]{64}"/', $form->body);
            self::assertStringContainsString('data-old="', $form->body, 'valeurs initiales pour evaluation-form.js');
            self::assertMatchesRegularExpression('/name="glasgowScore"[^>]*value="15"/', $form->body);
            self::assertMatchesRegularExpression('/name="hemocue2"[^>]*value="13,2"/', $form->body, 'à la française');
            self::assertStringContainsString('>Zzsrupdate pré-rempli</textarea>', $form->body, 'conclusion');
            self::assertStringContainsString('Pneumopéritoine ; perforation digestive', $form->body, 'région');
            self::assertStringContainsString('Valider les modifications', $form->body);

            self::assertSame(404, $this->get('/evaluations/shock-room/edit?id=999999')->status, 'inexistant');
            self::assertSame(400, $this->get('/evaluations/shock-room/edit?id=abc')->status, 'identifiant invalide');
            $standard = $this->createEvaluation('2026-10-14 14:00:00', 'Zzsrupdate classique');
            self::assertSame(
                404,
                $this->get('/evaluations/shock-room/edit?id=' . $standard)->status,
                'une évaluation classique se modifie par /evaluations/edit (UC4)'
            );
        } finally {
            $this->deleteEvaluations('Zzsrupdate');
        }
    }

    public function testNominalUpdateIsTracedFieldByFieldAndKeepsTheSignatory(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrupdate initial');
            $input = [
                'glasgowScore' => '13',
                // Même valeur écrite autrement : pas une modification.
                'hemocue2' => '13.2',
                'lesions' => [
                    'abdominal' => 'Pneumopéritoine ; perforation digestive',
                    'head' => 'HSD aigu fronto-pariétal droit',
                ],
                'ctScanAssessment' => 'Scanner corps entier : pas de lésion vasculaire',
                'summary' => 'Zzsrupdate complété après scanner',
            ] + $this->formInput($this->get('/evaluations/shock-room/edit?id=' . $id));

            $saved = $this->postForm('/evaluations/shock-room/update?id=' . $id, $input, self::JSON);

            self::assertSame(200, $saved->status, $saved->body);
            self::assertSame(
                sprintf('/sejour?id=1&evaluation=%s&modifications=4#evaluation-%s', $id, $id),
                $saved->json()['redirect'] ?? null
            );
            self::assertSame([
                ['glasgowScore', '15', '13'],
                ['lesions[head]', null, 'HSD aigu fronto-pariétal droit'],
                ['ctScanAssessment', null, 'Scanner corps entier : pas de lésion vasculaire'],
                ['summary', 'Zzsrupdate initial', 'Zzsrupdate complété après scanner'],
            ], array_map(
                static fn (array $e): array => [$e['field'], $e['oldValue'], $e['newValue']],
                $this->auditTrail($id)
            ), 'une trace par champ modifié, dans l\'ordre de l\'écran');
            foreach ($this->auditTrail($id) as $event) {
                self::assertSame('Dr Karim Benali (médecin, authentification factice)', $event['author']);
                self::assertStringStartsWith('Modification du bilan de déchocage', (string) $event['detail']);
            }

            $row = $this->pdo()->prepare(
                'SELECT c.idPractitioner, c.summary, s.glasgowScore, s.hemocue2, s.ctScanAssessment, s.lesionDetails
                 FROM ClinicalImpression c JOIN ShockRoomAssessment s ON s.idClinicalImpression = c.idClinicalImpression
                 WHERE c.idClinicalImpression = ?'
            );
            $row->execute([$id]);
            $bilan = $row->fetch(\PDO::FETCH_ASSOC);
            self::assertSame('PRA01', $bilan['idPractitioner'], 'RG10 : le médecin signataire ne change pas');
            self::assertSame('13', (string) $bilan['glasgowScore']);
            self::assertSame('13.2', (string) $bilan['hemocue2']);
            self::assertSame('Zzsrupdate complété après scanner', $bilan['summary']);
            self::assertSame(
                [
                    'head' => 'HSD aigu fronto-pariétal droit',
                    'abdominal' => 'Pneumopéritoine ; perforation digestive',
                ],
                json_decode((string) $bilan['lesionDetails'], true),
                'régions dans l\'ordre de l\'écran'
            );

            $record = $this->get('/sejour?id=1&evaluation=' . $id . '&modifications=4')->body;
            self::assertMatchesRegularExpression('/Bilan de déchocage\s+du [0-9\/ :-]+ modifié :/u', $record);
            self::assertStringContainsString('4 champs', $record);
            self::assertMatchesRegularExpression(
                '#<th scope="row">Score de Glasgow</th>\s*<td[^>]*>15</td>\s*<td[^>]*>13</td>#u',
                $record,
                'suivi : libellé de l\'écran, ancienne et nouvelle valeur'
            );
            self::assertStringContainsString('Bilan lésionnel : Traumatisme crânien', $record);
            self::assertStringContainsString('Revenir', $record, 'retour PO : revenir à une valeur');
        } finally {
            $this->deleteEvaluations('Zzsrupdate');
        }
    }

    public function testConcurrentUpdateIsRejectedWithConflict(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrupdate concurrent');
            // Deux médecins ouvrent le formulaire en même temps.
            $first = $this->formInput($this->get('/evaluations/shock-room/edit?id=' . $id));
            $second = $this->formInput($this->get('/evaluations/shock-room/edit?id=' . $id));

            $ok = $this->postForm(
                '/evaluations/shock-room/update?id=' . $id,
                ['orthopedicConsult' => 'Zzsrupdate avis du premier'] + $first,
                self::JSON
            );
            self::assertSame(200, $ok->status, $ok->body);
            $traces = count($this->auditTrail($id));

            $late = $this->postForm(
                '/evaluations/shock-room/update?id=' . $id,
                ['orthopedicConsult' => 'Zzsrupdate avis du second', 'igs2Score' => '40'] + $second,
                self::JSON
            );
            self::assertSame(409, $late->status, 'HTTP 409 Conflict');
            self::assertTrue($late->json()['conflict'] ?? false);
            self::assertStringContainsString('Rechargez', (string) ($late->json()['errors']['form'] ?? ''));
            self::assertCount($traces, $this->auditTrail($id), 'aucune trace en plus');
            $stmt = $this->pdo()->prepare(
                'SELECT orthopedicConsult, igs2Score FROM ShockRoomAssessment WHERE idClinicalImpression = ?'
            );
            $stmt->execute([$id]);
            self::assertSame(
                ['Zzsrupdate avis du premier', '32'],
                array_map('strval', $stmt->fetch(\PDO::FETCH_NUM)),
                'rien n\'est écrasé'
            );

            // Sans JavaScript : formulaire réaffiché en 409, saisie conservée, lien de rechargement.
            $page = $this->postForm(
                '/evaluations/shock-room/update?id=' . $id,
                ['orthopedicConsult' => 'Zzsrupdate avis du second'] + $second
            );
            self::assertSame(409, $page->status);
            self::assertStringContainsString('Recharger les données à jour', $page->body);
            self::assertStringContainsString('Zzsrupdate avis du second', $page->body, 'saisie conservée');
        } finally {
            $this->deleteEvaluations('Zzsrupdate');
        }
    }

    public function testInvalidUnchangedAndForbiddenUpdatesAreRefused(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrupdate refus');
            $input = $this->formInput($this->get('/evaluations/shock-room/edit?id=' . $id));
            $url = '/evaluations/shock-room/update?id=' . $id;

            self::assertSame(403, $this->postForm($url, ['csrf' => ''] + $input, self::JSON)->status, 'CSRF');
            self::assertSame(
                403,
                $this->postForm($url, ['idPractitioner' => 'PRA04', 'igs2Score' => '40'] + $input, self::JSON)->status,
                'soignant sans droit de validation (RG5)'
            );
            $invalid = $this->postForm(
                $url,
                ['glasgowScore' => '16', 'smurDurationMinutes' => '-5', 'password' => ''] + $input,
                self::JSON
            );
            self::assertSame(422, $invalid->status);
            self::assertEqualsCanonicalizing(
                ['glasgowScore', 'smurDurationMinutes', 'password'],
                array_keys($invalid->json()['errors'] ?? []),
                'bornes cliniques et authentification, une erreur par champ'
            );
            $unchanged = $this->postForm($url, $input, self::JSON);
            self::assertSame(422, $unchanged->status, 'aucune modification');
            self::assertStringContainsString(
                'Aucune modification',
                (string) ($unchanged->json()['errors']['form'] ?? '')
            );
            $noVersion = $this->postForm($url, ['version' => '', 'igs2Score' => '40'] + $input, self::JSON);
            self::assertSame(422, $noVersion->status, 'version absente');
            self::assertSame(
                404,
                $this->postForm('/evaluations/shock-room/update?id=999999', $input, self::JSON)->status,
                'bilan inexistant'
            );
            self::assertSame([], $this->auditTrail($id), 'aucune écriture');
        } finally {
            $this->deleteEvaluations('Zzsrupdate');
        }
    }

    public function testAnOldValueCanBeTakenBackFromTheTrail(): void
    {
        try {
            $id = $this->createShockRoom('2026-10-14 09:00:00', 'Zzsrupdate retour');
            $other = $this->createEvaluation('2026-10-14 14:00:00', 'Zzsrupdate autre');
            $saved = $this->postForm(
                '/evaluations/shock-room/update?id=' . $id,
                ['glasgowScore' => '9'] + $this->formInput($this->get('/evaluations/shock-room/edit?id=' . $id)),
                self::JSON
            );
            self::assertSame(200, $saved->status, $saved->body);
            $event = $this->pdo()->prepare(
                "SELECT idAuditEvent FROM AuditEvent WHERE entity = 'ClinicalImpression' AND entityId = ?
                   AND field = 'glasgowScore'"
            );
            $event->execute([$id]);
            $idEvent = (string) $event->fetchColumn();

            $record = $this->get('/sejour?id=1')->body;
            self::assertStringContainsString(
                'href="/evaluations/shock-room/edit?id=' . $id . '&amp;restore=' . $idEvent . '"',
                $record,
                'lien « Revenir à cette valeur » dans le suivi'
            );

            $form = $this->get('/evaluations/shock-room/edit?id=' . $id . '&restore=' . $idEvent);
            self::assertSame(200, $form->status);
            self::assertMatchesRegularExpression('/name="glasgowScore"[^>]*value="15"/', $form->body, 'reprise');
            self::assertStringContainsString('data-restored-field="glasgowScore"', $form->body);
            self::assertStringContainsString('rien n\'est enregistré avant', $form->body);
            $stmt = $this->pdo()->prepare(
                'SELECT glasgowScore FROM ShockRoomAssessment WHERE idClinicalImpression = ?'
            );
            $stmt->execute([$id]);
            self::assertSame('9', (string) $stmt->fetchColumn(), 'rien n\'est écrit à l\'ouverture');

            // Trace d'une autre évaluation : refusée, le formulaire reste celui des valeurs en base.
            $foreign = $this->get('/evaluations/shock-room/edit?id=' . $id . '&restore=' . $idEvent . '0');
            self::assertSame(200, $foreign->status);
            self::assertStringContainsString('ne peut pas être reprise', $foreign->body);
            self::assertMatchesRegularExpression('/name="glasgowScore"[^>]*value="9"/', $foreign->body);
            self::assertNotSame('', $other);
        } finally {
            $this->deleteEvaluations('Zzsrupdate');
        }
    }

    /**
     * Saisie que le formulaire pré-rempli enverrait telle quelle pour un bilan créé par createShockRoom() : jeton
     * et version lus dans la page, valeurs du bilan de test, médecin PRA02 et mot de passe.
     *
     * @return array<string, mixed>
     */
    private function formInput(HttpResponse $form): array
    {
        self::assertSame(200, $form->status);
        preg_match('/name="version" value="([0-9a-f]{64})"/', $form->body, $version);
        preg_match('/name="effectiveDateTime"[^>]*value="([^"]*)"/', $form->body, $date);
        preg_match('#name="summary"[^>]*>([^<]*)</textarea>#', $form->body, $summary);
        preg_match('#name="orthopedicConsult"[^>]*>([^<]*)</textarea>#', $form->body, $orthopedic);

        return [
            'csrf' => $this->csrfFrom($form),
            'version' => $version[1] ?? '',
            'effectiveDateTime' => $date[1] ?? '',
            'arrivalGrade' => 'B',
            'smurDurationMinutes' => '45',
            'glasgowScore' => '15',
            'hemocue2' => '13,2',
            'description' => 'Accident de la voie publique, conducteur seul.',
            'efastResult' => 'eFAST normale',
            'lesions' => ['abdominal' => 'Pneumopéritoine ; perforation digestive'],
            'orthopedicConsult' => html_entity_decode($orthopedic[1] ?? '', ENT_QUOTES),
            'summary' => html_entity_decode($summary[1] ?? '', ENT_QUOTES),
            'orientation' => 'Bloc opératoire',
            'igs2Score' => '32',
            'idPractitioner' => 'PRA02',
            'password' => 'x',
        ];
    }
}

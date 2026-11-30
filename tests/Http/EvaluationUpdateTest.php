<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC4 de bout en bout (US-05, T5.5) : GET /evaluations/edit (formulaire pré-rempli, empreinte « version »,
 * valeurs initiales « data-old ») puis POST /evaluations/update tel que l'envoie form.js. Modification nominale
 * avec une trace AuditEvent exacte par champ modifié (oldValue → newValue), rejet de concurrence optimiste (409,
 * rien n'est écrit), erreurs 422 (saisie invalide, aucune modification) et 403 (jeton CSRF, soignant).
 * Données de database/test.sql : séjour 1, médecins PRA01 et PRA02, soignant PRA04.
 */
final class EvaluationUpdateTest extends HttpTestCase
{
    use EvaluationFixtures;

    private const JSON = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    public function testFormIsPrefilledWithTheVersionFingerprint(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzupdate pré-rempli');

            $form = $this->get('/evaluations/edit?id=' . $id);
            self::assertSame(200, $form->status);
            self::assertStringContainsString('Modifier l\'évaluation médicale', $form->body);
            self::assertStringContainsString('patient-banner', $form->body, 'RG2 : bandeau patient');
            self::assertStringContainsString('action="/evaluations/update?id=' . $id . '"', $form->body);
            self::assertStringContainsString('>Zzupdate pré-rempli</textarea>', $form->body, 'valeur en base');
            self::assertStringContainsString('value="2026-10-14T14:00"', $form->body);
            self::assertMatchesRegularExpression('/<option value="A"\s+selected>/', $form->body, 'liste pré-remplie');
            self::assertMatchesRegularExpression('/name="version" value="[0-9a-f]{64}"/', $form->body);
            self::assertStringContainsString('data-old="', $form->body, 'valeurs initiales pour evaluation-form.js');
            self::assertStringContainsString('<span class="req">*</span>', $form->body, 'obligatoires signalés');
            self::assertMatchesRegularExpression(
                '/form-row--required[^>]*>\s*<label for="evaluation-effectiveDateTime"/',
                $form->body,
                'retour PO : la date, obligatoire, est mise en évidence'
            );
            self::assertStringContainsString('Contient un champ obligatoire', $form->body, 'section repliée');
            self::assertStringContainsString('Avant d\'enregistrer', $form->body, 'règles rappelées en tête');

            self::assertSame(404, $this->get('/evaluations/edit?id=999999')->status, 'inexistante');
            self::assertSame(400, $this->get('/evaluations/edit?id=abc')->status, 'identifiant invalide');
        } finally {
            $this->deleteEvaluations('Zzupdate');
        }
    }

    public function testNominalUpdateIsTracedFieldByField(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzupdate initiale');
            $form = $this->get('/evaluations/edit?id=' . $id);
            $input = [
                'summary' => 'Zzupdate corrigée',
                'observations' => [
                    'NEUROLOGICAL' => ['value' => 'V', 'note' => 'G15'],
                    // Système vidé : sa fiche est retirée (suppression logique).
                    'CARDIOVASCULAR' => ['value' => '', 'interpretation' => ''],
                    // Résultat tardif : nouvelle fiche.
                    'HEMODYNAMIC' => ['note' => 'Scanner tardif : pas de saignement'],
                ],
            ] + $this->formInput($form);

            $saved = $this->postForm('/evaluations/update?id=' . $id, $input, self::JSON);

            self::assertSame(200, $saved->status, $saved->body);
            self::assertSame(
                sprintf('/sejour?id=1&evaluation=%s&modifications=5#evaluation-%s', $id, $id),
                $saved->json()['redirect'] ?? null
            );
            self::assertSame([
                ['summary', 'Zzupdate initiale', 'Zzupdate corrigée'],
                ['observations[NEUROLOGICAL][value]', 'A', 'V'],
                ['observations[CARDIOVASCULAR][value]', 'SINUS', null],
                ['observations[CARDIOVASCULAR][interpretation]', 'Sinusal régulier', null],
                ['observations[HEMODYNAMIC][note]', null, 'Scanner tardif : pas de saignement'],
            ], array_map(
                static fn (array $e): array => [$e['field'], $e['oldValue'], $e['newValue']],
                $this->auditTrail($id)
            ), 'une trace par champ modifié, avec l\'ancienne et la nouvelle valeur');
            foreach ($this->auditTrail($id) as $event) {
                self::assertSame('Dr Karim Benali (médecin, authentification factice)', $event['author']);
            }

            $stmt = $this->pdo()->prepare(
                'SELECT category, removedAt IS NOT NULL AS removed FROM ClinicalObservation
                 WHERE idClinicalImpression = ? ORDER BY CAST(idClinicalObservation AS UNSIGNED)'
            );
            $stmt->execute([$id]);
            self::assertSame(
                [['NEUROLOGICAL', 0], ['CARDIOVASCULAR', 1], ['HEMODYNAMIC', 0]],
                array_map(static fn (array $r): array => [$r['category'], (int) $r['removed']], $stmt->fetchAll()),
                'fiche vidée retirée (conservée), fiche ajoutée'
            );

            $record = $this->get('/sejour?id=1&evaluation=' . $id . '&modifications=5')->body;
            self::assertStringContainsString('modifiée :', $record, 'message de retour');
            self::assertStringContainsString('5 champs', $record);
            self::assertStringContainsString('Zzupdate corrigée', $record);
            self::assertStringContainsString('dernière modification le', $record);
            // Retour PO : suivi des modifications (qui, quand, quoi) sous l'évaluation.
            self::assertStringContainsString('Suivi des modifications', $record);
            self::assertMatchesRegularExpression(
                '#<strong>Modification</strong>\s+le [0-9/]+ à [0-9:]+\s+par <strong>Dr Karim Benali</strong>\s+'
                . '· 5\s+champs#u',
                $record,
                'auteur et nombre de champs'
            );
            self::assertMatchesRegularExpression(
                '#<th scope="row">Neurologique \(liste\)</th>\s*<td[^>]*>A : éveillé \(alert\)</td>\s*'
                . '<td[^>]*>V : répond à la voix</td>#u',
                $record,
                'ancienne et nouvelle valeur, libellés de la liste plutôt que les codes'
            );
        } finally {
            $this->deleteEvaluations('Zzupdate');
        }
    }

    public function testConcurrentUpdateIsRejectedWithConflict(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzupdate concurrente');
            // Deux médecins ouvrent le formulaire en même temps.
            $first = $this->formInput($this->get('/evaluations/edit?id=' . $id));
            $second = $this->formInput($this->get('/evaluations/edit?id=' . $id));

            $ok = $this->postForm(
                '/evaluations/update?id=' . $id,
                ['summary' => 'Zzupdate du premier'] + $first,
                self::JSON
            );
            self::assertSame(200, $ok->status, $ok->body);
            $traces = count($this->auditTrail($id));

            $late = $this->postForm(
                '/evaluations/update?id=' . $id,
                ['summary' => 'Zzupdate du second', 'description' => 'Écrase ?'] + $second,
                self::JSON
            );
            self::assertSame(409, $late->status, 'HTTP 409 Conflict');
            self::assertTrue($late->json()['conflict'] ?? false);
            self::assertStringContainsString('Rechargez', (string) ($late->json()['errors']['form'] ?? ''));
            self::assertCount($traces, $this->auditTrail($id), 'aucune trace en plus');
            $summary = $this->pdo()->prepare('SELECT summary FROM ClinicalImpression WHERE idClinicalImpression = ?');
            $summary->execute([$id]);
            self::assertSame('Zzupdate du premier', $summary->fetchColumn(), 'rien n\'est écrasé');

            // Sans JavaScript : formulaire réaffiché en 409 avec la saisie et le lien de rechargement.
            $page = $this->postForm('/evaluations/update?id=' . $id, ['summary' => 'Zzupdate du second'] + $second);
            self::assertSame(409, $page->status);
            self::assertStringContainsString('Recharger les données à jour', $page->body);
            self::assertStringContainsString('Zzupdate du second', $page->body, 'saisie conservée');
        } finally {
            $this->deleteEvaluations('Zzupdate');
        }
    }

    public function testInvalidUnchangedAndForbiddenUpdatesAreRefused(): void
    {
        try {
            $id = $this->createEvaluation('2026-10-14 14:00:00', 'Zzupdate refus');
            $input = $this->formInput($this->get('/evaluations/edit?id=' . $id));
            $url = '/evaluations/update?id=' . $id;

            self::assertSame(403, $this->postForm($url, ['csrf' => ''] + $input, self::JSON)->status, 'CSRF');
            self::assertSame(
                403,
                $this->postForm($url, ['idPractitioner' => 'PRA04'] + $input, self::JSON)->status,
                'soignant sans droit de validation (RG5)'
            );
            $invalid = $this->postForm(
                $url,
                ['aggressionFactor' => '9', 'password' => '', 'effectiveDateTime' => ''] + $input,
                self::JSON
            );
            self::assertSame(422, $invalid->status);
            self::assertEqualsCanonicalizing(
                ['aggressionFactor', 'password', 'effectiveDateTime'],
                array_keys($invalid->json()['errors'] ?? []),
                'erreurs par champ, messages clairs'
            );
            $unchanged = $this->postForm($url, $input, self::JSON);
            self::assertSame(422, $unchanged->status, 'aucune modification');
            self::assertStringContainsString(
                'Aucune modification',
                (string) ($unchanged->json()['errors']['form'] ?? '')
            );
            self::assertSame(
                404,
                $this->postForm('/evaluations/update?id=999999', $input, self::JSON)->status,
                'évaluation inexistante'
            );
            self::assertSame([], $this->auditTrail($id), 'aucune écriture');
        } finally {
            $this->deleteEvaluations('Zzupdate');
        }
    }

    /**
     * Saisie que le formulaire pré-rempli enverrait telle quelle : jeton, version, en-tête et fiches lues dans la
     * page, médecin PRA02 et mot de passe de la fenêtre d'authentification.
     *
     * @return array<string, mixed>
     */
    private function formInput(HttpResponse $form): array
    {
        self::assertSame(200, $form->status);
        preg_match('/name="version" value="([0-9a-f]{64})"/', $form->body, $version);
        preg_match(
            '/name="effectiveDateTime"[^>]*value="([^"]*)"|value="([^"]*)"[^>]*name="effectiveDateTime"/',
            $form->body,
            $date
        );
        preg_match('#name="summary"[^>]*>([^<]*)</textarea>#', $form->body, $summary);
        preg_match('#name="description"[^>]*>([^<]*)</textarea>#', $form->body, $description);

        return [
            'csrf' => $this->csrfFrom($form),
            'version' => $version[1] ?? '',
            'effectiveDateTime' => ($date[1] ?? '') !== '' ? $date[1] : ($date[2] ?? ''),
            'aggressionFactor' => '1,3',
            'description' => html_entity_decode($description[1] ?? '', ENT_QUOTES),
            'summary' => html_entity_decode($summary[1] ?? '', ENT_QUOTES),
            'observations' => [
                'NEUROLOGICAL' => ['value' => 'A', 'note' => 'G15'],
                'CARDIOVASCULAR' => ['value' => 'SINUS', 'interpretation' => 'Sinusal régulier'],
            ],
            'idPractitioner' => 'PRA02',
            'password' => 'x',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

/**
 * UC6 de bout en bout (sprint 4, T4.5) : un bilan de déchocage dans la section « Évaluations et suivi » du
 * dossier (GET /sejour?id=…). Badge « Déchocage », IGS II dans l'en-tête, détail en lecture seule par blocs de
 * l'écran du service (prise en charge SMUR, bilan lésionnel, conclusion et orientation), tri antéchronologique
 * avec les évaluations classiques, pas de Modifier / Supprimer (UC7 / UC8 au prochain sprint), bilan supprimé
 * masqué. État vide : raccourcis vers l'UC1 et l'UC2. Données de database/test.sql : séjour 1 en cours, séjour 3
 * en cours sans évaluation.
 */
final class ShockRoomHistoryHttpTest extends HttpTestCase
{
    use EvaluationFixtures;

    public function testShockRoomAssessmentIsShownReadOnlyAmongEvaluations(): void
    {
        try {
            $standard = $this->createEvaluation('2026-10-14 20:00:00', 'Zzshockhist classique du soir');
            $shockRoom = $this->createShockRoom('2026-10-14 09:00:00', 'Zzshockhist laparotomie');

            $body = $this->get('/sejour?id=1')->body;
            $eveningAt = strpos($body, 'Zzshockhist classique du soir');
            $shockAt = strpos($body, 'Zzshockhist laparotomie');
            self::assertNotFalse($eveningAt);
            self::assertNotFalse($shockAt);
            self::assertLessThan($shockAt, $eveningAt, 'antéchronologique, tous types confondus');

            self::assertStringContainsString('evaluation-card__kind--shock_room', $body, 'badge du type');
            self::assertMatchesRegularExpression('/IGS II\s+32/', $body, 'score de gravité dans l\'en-tête');
            foreach (['Prise en charge SMUR', 'Bilan lésionnel complet', 'Conclusion et orientation'] as $block) {
                self::assertStringContainsString($block, $body, 'bloc de l\'écran du service');
            }
            self::assertStringContainsString('Grade B : détresse stabilisée', $body, 'libellé du grade TRENAU');
            self::assertStringContainsString('45 min', $body, 'durée SMUR avec son unité');
            self::assertStringContainsString('13,2 g/dL', $body, 'Hémocue à la française');
            self::assertStringContainsString('Pneumopéritoine ; perforation digestive', $body, 'région lésionnelle');
            self::assertStringContainsString('Bloc opératoire', $body, 'orientation post déchocage');

            self::assertStringContainsString('href="/evaluations/edit?id=' . $standard . '"', $body);
            self::assertStringContainsString(
                'href="/evaluations/shock-room/edit?id=' . $shockRoom . '"',
                $body,
                'Modifier le bilan (UC7)'
            );
            self::assertStringNotContainsString('href="/evaluations/edit?id=' . $shockRoom . '"', $body);
            self::assertStringContainsString('action="/evaluations/shock-room/delete"', $body, 'Supprimer (UC8)');
            self::assertStringContainsString('Bilan de déchocage saisi', $body, 'un seul bilan actif par séjour');

            $this->pdo()->prepare(
                'UPDATE ClinicalImpression SET removedAt = CURRENT_TIMESTAMP WHERE idClinicalImpression = ?'
            )->execute([$shockRoom]);
            [$after, $journal] = explode(
                'id="titre-evaluations-supprimees"',
                $this->get('/sejour?id=1')->body,
                2
            ) + [1 => ''];
            self::assertStringNotContainsString('Zzshockhist laparotomie', $after, 'bilan supprimé hors historique');
            self::assertStringContainsString('Zzshockhist laparotomie', $journal, 'journal des suppressions');
            self::assertStringContainsString('href="/evaluations/shock-room/new?idEpisodeOfCare=1"', $after);
        } finally {
            $this->deleteEvaluations('Zzshockhist');
        }
    }

    public function testEmptyStateOffersBothKindsOfEvaluation(): void
    {
        $empty = $this->get('/sejour?id=3')->body;

        self::assertStringContainsString('Aucune évaluation enregistrée pour ce séjour.', $empty);
        self::assertStringContainsString('href="/evaluations/new?idEpisodeOfCare=3"', $empty, 'raccourci UC1');
        self::assertStringContainsString('Nouveau bilan de déchocage', $empty, 'raccourci UC2');
    }
}

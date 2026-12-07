<?php

declare(strict_types=1);

namespace Aura\Tests\Http;

use Aura\Dao\ClinicalImpressionDao;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalObservation;
use Aura\Domain\ShockRoomAssessment;
use DateTimeImmutable;
use PDO;

/**
 * Évaluations de test des suites HTTP (UC2 à UC6) : création directe en base (séjour 1 de database/test.sql,
 * médecin PRA01), synthèse préfixée par « Zz » pour le nettoyage, et effacement complet (évaluations, fiches,
 * traces) dans le finally de chaque test : la base du CI est partagée et le serveur n'a pas de transaction à
 * annuler. Les DELETE ne concernent que ces données de test : l'application n'en exécute aucun (RG10).
 */
trait EvaluationFixtures
{
    abstract protected function pdo(): PDO;

    /**
     * Évaluation classique du séjour 1 : fiche neurologique « A » (note G15) et fiche cardiovasculaire
     * « SINUS » (ECG). Renvoie son identifiant.
     */
    private function createEvaluation(string $at, string $summary, int $idEpisodeOfCare = 1): string
    {
        $date = new DateTimeImmutable($at);

        return (new ClinicalImpressionDao($this->pdo()))->insert(new ClinicalImpression(
            null,
            $idEpisodeOfCare,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            $date,
            description: 'Patient conscient.',
            aggressionFactor: 1.3,
            restingEnergyExpenditure: 1611,
            summary: $summary,
            observations: [
                new ClinicalObservation(null, '', ClinicalObservation::CATEGORY_NEUROLOGICAL, $date, 'A', 'G15'),
                new ClinicalObservation(
                    null,
                    '',
                    ClinicalObservation::CATEGORY_CARDIOVASCULAR,
                    $date,
                    'SINUS',
                    null,
                    'Sinusal régulier'
                ),
            ]
        ));
    }

    /**
     * Bilan de déchocage du séjour 1 (UC2) : grade B, Glasgow 15, Hémocue 13,2, bilan lésionnel abdominal, IGS II
     * 32, orientation bloc opératoire ; conclusion $summary. Renvoie l'identifiant de l'évaluation.
     */
    private function createShockRoom(string $at, string $summary, int $idEpisodeOfCare = 1): string
    {
        return (new ClinicalImpressionDao($this->pdo()))->insert(new ClinicalImpression(
            null,
            $idEpisodeOfCare,
            'PRA01',
            ClinicalImpression::KIND_SHOCK_ROOM,
            new DateTimeImmutable($at),
            description: 'Accident de la voie publique, conducteur seul.',
            summary: $summary,
            orientation: 'Bloc opératoire',
            shockRoomAssessment: new ShockRoomAssessment(
                null,
                '',
                arrivalGrade: 'B',
                smurDurationMinutes: 45,
                glasgowScore: 15,
                hemocue2: 13.2,
                efastResult: 'eFAST normale',
                lesionDetails: ['abdominal' => 'Pneumopéritoine ; perforation digestive'],
                igs2Score: 32
            )
        ));
    }

    /**
     * Efface les évaluations de test dont la synthèse commence par $prefix, leurs fiches, leur bilan de déchocage
     * et leurs traces.
     */
    private function deleteEvaluations(string $prefix): void
    {
        $stmt = $this->pdo()->prepare('SELECT idClinicalImpression FROM ClinicalImpression WHERE summary LIKE ?');
        $stmt->execute([$prefix . '%']);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->pdo()->prepare("DELETE FROM AuditEvent WHERE entity = 'ClinicalImpression' AND entityId = ?")
                ->execute([$id]);
            // Diagnostics posés à l'issue de l'évaluation (US-07) et leurs traces.
            $this->pdo()->prepare(
                "DELETE FROM AuditEvent WHERE entity = 'EpisodeDiagnosis' AND entityId IN (
                     SELECT idEpisodeDiagnosis FROM EpisodeDiagnosis WHERE idClinicalImpression = ?)"
            )->execute([$id]);
            $this->pdo()->prepare('DELETE FROM EpisodeDiagnosis WHERE idClinicalImpression = ?')->execute([$id]);
            $this->pdo()->prepare('DELETE FROM ClinicalImpressionNote WHERE idClinicalImpression = ?')->execute([$id]);
            $this->pdo()->prepare('DELETE FROM ClinicalObservation WHERE idClinicalImpression = ?')->execute([$id]);
            $this->pdo()->prepare('DELETE FROM ShockRoomAssessment WHERE idClinicalImpression = ?')->execute([$id]);
            $this->pdo()->prepare('DELETE FROM ClinicalImpression WHERE idClinicalImpression = ?')->execute([$id]);
        }
    }

    /**
     * Efface les diagnostics de test du séjour $idEpisodeOfCare dont la note commence par $prefix, et leurs traces.
     * Les diagnostics de test portent une note préfixée « Zz » : ceux de database/test.sql ne sont pas touchés.
     */
    private function deleteDiagnoses(string $prefix, int $idEpisodeOfCare = 1): void
    {
        $stmt = $this->pdo()->prepare(
            'SELECT idEpisodeDiagnosis FROM EpisodeDiagnosis WHERE idEpisodeOfCare = ? AND note LIKE ?'
        );
        $stmt->execute([(string) $idEpisodeOfCare, $prefix . '%']);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->pdo()->prepare("DELETE FROM AuditEvent WHERE entity = 'EpisodeDiagnosis' AND entityId = ?")
                ->execute([$id]);
            $this->pdo()->prepare('DELETE FROM EpisodeDiagnosis WHERE idEpisodeDiagnosis = ?')->execute([$id]);
        }
    }

    /**
     * Traces AuditEvent d'une évaluation, dans l'ordre d'écriture.
     *
     * @return list<array{field: string, oldValue: ?string, newValue: ?string, author: string, detail: ?string}>
     */
    private function auditTrail(string $id): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT field, oldValue, newValue, author, detail FROM AuditEvent
             WHERE entity = 'ClinicalImpression' AND entityId = ? ORDER BY idAuditEvent"
        );
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

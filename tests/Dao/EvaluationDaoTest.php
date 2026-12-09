<?php

declare(strict_types=1);

namespace Aura\Tests\Dao;

use Aura\Core\Database;
use Aura\Dao\CarePlanDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\ClinicalObservationDao;
use Aura\Dao\EpisodeDiagnosisDao;
use Aura\Dao\PathologyDao;
use Aura\Dao\PlanDefinitionDao;
use Aura\Dao\ShockRoomAssessmentDao;
use Aura\Domain\CarePlan;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalImpressionNote;
use Aura\Domain\ClinicalObservation;
use Aura\Domain\EpisodeDiagnosis;
use Aura\Domain\ShockRoomAssessment;
use DateTimeImmutable;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * DAO des évaluations patient (modèle v2, sprint 2) : ClinicalImpressionDao, ClinicalObservationDao,
 * ShockRoomAssessmentDao,
 * EpisodeDiagnosisDao. Insertion puis relecture, mise à jour, et isolation des lignes supprimées logiquement
 * (removedAt) : elles restent en base mais ne sont plus lues. Données de database/test.sql : séjour 1, praticien
 * PRA01, pathologies PTH01 à PTH03.
 *
 * Test d'intégration sur la base MariaDB du CI (variables DB_*), ignoré hors CI.
 * Tout est exécuté dans une transaction annulée à la fin : la base n'est pas modifiée.
 */
final class EvaluationDaoTest extends TestCase
{
    private PDO $pdo;

    private ClinicalImpressionDao $impressions;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST');
        $name = getenv('DB_NAME');
        if ($host === false || $host === '' || $name === false || $name === '') {
            $this->markTestSkipped('DB_HOST et DB_NAME non définis : test d\'intégration ignoré (hors CI).');
        }

        $this->pdo = Database::get();
        $this->pdo->beginTransaction();
        $this->impressions = new ClinicalImpressionDao($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testStandardImpressionIsSavedWithItsObservations(): void
    {
        $at = new DateTimeImmutable('2030-03-01 10:00:00');
        $impression = new ClinicalImpression(
            idClinicalImpression: null,
            idEpisodeOfCare: 1,
            idPractitioner: 'PRA01',
            kind: ClinicalImpression::KIND_STANDARD,
            effectiveDateTime: $at,
            description: 'Patient stable',
            aggressionFactor: 1.3,
            restingEnergyExpenditure: 1650,
            researchProtocols: 'Étude ZZ-SEPSIS',
            summary: 'Sepsis d\'origine urinaire',
            paraclinicalProposal: 'ECBU, hémocultures',
            therapeuticProposal: 'Antibiothérapie probabiliste',
            orientation: 'Maintien en réanimation',
            details: ['echocardiography' => 'FEVG visuelle 35-40 %'],
            observations: [
                // Volontairement dans le désordre : la lecture suit l'ordre de l'écran.
                $this->observation(ClinicalObservation::CATEGORY_URORENAL, '1', null, $at),
                $this->observation(ClinicalObservation::CATEGORY_NEUROLOGICAL, 'A', 'G15, pupilles symétriques', $at),
                new ClinicalObservation(
                    null,
                    '',
                    ClinicalObservation::CATEGORY_CARDIOVASCULAR,
                    $at,
                    'SINUS',
                    'FC 80 bpm',
                    'ECG : sinusal régulier, 70 bpm'
                ),
            ]
        );

        $id = $this->impressions->insert($impression);
        $saved = $this->impressions->findById($id);

        self::assertNotNull($saved);
        self::assertSame($id, $saved->getIdClinicalImpression());
        self::assertSame(1, $saved->getIdEpisodeOfCare());
        self::assertSame('PRA01', $saved->getIdPractitioner());
        self::assertFalse($saved->isShockRoom());
        self::assertEquals($at, $saved->getEffectiveDateTime());
        self::assertSame('Patient stable', $saved->getDescription());
        self::assertSame('Sepsis d\'origine urinaire', $saved->getSummary());
        self::assertSame('Étude ZZ-SEPSIS', $saved->getResearchProtocols());
        self::assertSame('ECBU, hémocultures', $saved->getParaclinicalProposal());
        self::assertSame('Antibiothérapie probabiliste', $saved->getTherapeuticProposal());
        self::assertSame(['echocardiography' => 'FEVG visuelle 35-40 %'], $saved->getDetails(), 'JSON relu');
        self::assertSame(1.3, $saved->getAggressionFactor());
        self::assertSame(1650, $saved->getRestingEnergyExpenditure());
        self::assertSame('Maintien en réanimation', $saved->getOrientation());
        self::assertNotNull($saved->getRecordedAt(), 'heure de saisie remplie par la base (RG10)');
        self::assertNull($saved->getShockRoomAssessment());
        self::assertSame(
            ['NEUROLOGICAL', 'CARDIOVASCULAR', 'URORENAL'],
            array_map(static fn(ClinicalObservation $o) => $o->getCategory(), $saved->getObservations())
        );
        $cardio = $saved->getObservations()[1];
        self::assertSame($id, $cardio->getIdClinicalImpression(), 'fiche rattachée à l\'évaluation créée');
        self::assertSame('SINUS', $cardio->getValueCodeableConcept());
        self::assertSame('ECG : sinusal régulier, 70 bpm', $cardio->getInterpretation());

        $ofEpisode = $this->impressions->findActiveByEpisodeOfCare(1);
        self::assertContains($id, $this->impressionIds($ofEpisode));
        self::assertSame([], $this->impressions->findActiveByEpisodeOfCare(999999), 'autre séjour : rien');
    }

    public function testShockRoomImpressionIsSavedWithItsAssessment(): void
    {
        $id = $this->impressions->insert($this->shockRoomImpression());
        $assessment = $this->impressions->findById($id)?->getShockRoomAssessment();

        self::assertNotNull($assessment);
        self::assertNotNull($assessment->getIdShockRoomAssessment());
        self::assertSame($id, $assessment->getIdClinicalImpression());
        self::assertSame('A', $assessment->getArrivalGrade());
        self::assertSame(9, $assessment->getGlasgowScore());
        self::assertSame(11.5, $assessment->getHemocue1());
        self::assertSame(2.5, $assessment->getCapillaryRefillSeconds());
        self::assertSame(1500, $assessment->getCrystalloidsVolumeMl());
        self::assertSame('3 orifices balistiques', $assessment->getCutaneousWounds());
        self::assertSame(34, $assessment->getIssScore());
        self::assertSame(
            [['region' => 'Thorax', 'lesion' => 'Pneumothorax droit']],
            $assessment->getLesionDetails(),
            'bilan lésionnel JSON relu'
        );
        self::assertSame(150, $assessment->getIgs2Score(), 'IGS II au-delà de 127 (TINYINT UNSIGNED)');
        self::assertNull($assessment->getOtherConsults());
    }

    public function testShockRoomAssessmentIsRefusedOnAStandardImpression(): void
    {
        $standard = new ClinicalImpression(
            null,
            1,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            new DateTimeImmutable('2030-03-01 10:00:00'),
            shockRoomAssessment: new ShockRoomAssessment(null, '', glasgowScore: 15)
        );
        try {
            $this->impressions->insert($standard);
            self::fail('Un bilan de déchocage joint à une évaluation classique doit être refusé.');
        } catch (LogicException) {
        }

        $idStandard = $this->impressions->insert(
            new ClinicalImpression(
                null,
                1,
                'PRA01',
                ClinicalImpression::KIND_STANDARD,
                new DateTimeImmutable('2030-03-01 10:00:00')
            )
        );
        $this->expectException(LogicException::class);
        (new ShockRoomAssessmentDao($this->pdo))->insert(new ShockRoomAssessment(null, $idStandard, glasgowScore: 15));
    }

    public function testUpdatesRewriteTheImpressionItsObservationAndItsAssessment(): void
    {
        $id = $this->impressions->insert($this->shockRoomImpression());
        $saved = $this->impressions->findById($id);
        self::assertNotNull($saved);

        $later = new DateTimeImmutable('2030-03-01 12:00:00');
        self::assertTrue($this->impressions->update(new ClinicalImpression(
            $id,
            1,
            'PRA01',
            ClinicalImpression::KIND_SHOCK_ROOM,
            $later,
            summary: 'Polytraumatisé stabilisé'
        )));
        $observation = $saved->getObservations()[0];
        $observations = new ClinicalObservationDao($this->pdo);
        self::assertTrue($observations->update(new ClinicalObservation(
            $observation->getIdClinicalObservation(),
            $id,
            $observation->getCategory(),
            $later,
            'NIV',
            'Relais VNI'
        )));
        $assessment = $saved->getShockRoomAssessment();
        self::assertNotNull($assessment);
        $shockRoom = new ShockRoomAssessmentDao($this->pdo);
        $rewritten = new ShockRoomAssessment($assessment->getIdShockRoomAssessment(), $id, glasgowScore: 13);
        self::assertTrue($shockRoom->update($rewritten));
        self::assertTrue($shockRoom->update($rewritten), 'réécriture à l\'identique : la ligne existe toujours');

        $reread = $this->impressions->findById($id);
        self::assertNotNull($reread);
        self::assertEquals($later, $reread->getEffectiveDateTime());
        self::assertSame('Polytraumatisé stabilisé', $reread->getSummary());
        self::assertNull($reread->getDescription(), 'tout l\'en-tête est réécrit');
        self::assertSame('NIV', $reread->getObservations()[0]->getValueCodeableConcept());
        self::assertSame(13, $reread->getShockRoomAssessment()?->getGlasgowScore());
        self::assertNull($reread->getShockRoomAssessment()?->getArrivalGrade());
    }

    public function testRemovedImpressionStaysInTheDatabaseButIsNoLongerRead(): void
    {
        $id = $this->impressions->insert($this->shockRoomImpression());

        self::assertTrue($this->impressions->softDelete($id));
        self::assertFalse($this->impressions->softDelete($id), 'déjà retirée');

        self::assertNull($this->impressions->findById($id));
        self::assertNotContains($id, $this->impressionIds($this->impressions->findActiveByEpisodeOfCare(1)));
        self::assertNull((new ShockRoomAssessmentDao($this->pdo))->findByClinicalImpression($id), 'le bilan suit');
        self::assertFalse($this->impressions->update(new ClinicalImpression(
            $id,
            1,
            'PRA01',
            ClinicalImpression::KIND_SHOCK_ROOM,
            new DateTimeImmutable('2030-03-02 08:00:00')
        )), 'une évaluation retirée ne se modifie plus');

        $stmt = $this->pdo->prepare('SELECT removedAt FROM ClinicalImpression WHERE idClinicalImpression = :id');
        $stmt->execute(['id' => $id]);
        self::assertNotNull($stmt->fetchColumn(), 'la ligne reste en base avec sa date de retrait (RG10)');
    }

    public function testRemovedObservationIsHiddenAndItsSystemCanBeFilledAgain(): void
    {
        $id = $this->impressions->insert($this->shockRoomImpression());
        $observations = new ClinicalObservationDao($this->pdo);
        $first = $observations->findByClinicalImpression($id)[0];
        $idFirst = (string) $first->getIdClinicalObservation();

        self::assertTrue($observations->softDelete($idFirst));
        self::assertFalse($observations->softDelete($idFirst), 'déjà retirée');
        self::assertNull($observations->findById($idFirst));
        self::assertSame([], $observations->findByClinicalImpression($id));
        self::assertFalse($observations->update($first), 'une fiche retirée ne se modifie plus');

        $idSecond = $observations->insert(new ClinicalObservation(
            null,
            $id,
            $first->getCategory(),
            new DateTimeImmutable('2030-03-01 11:00:00'),
            note: 'Nouvelle fiche du même système'
        ));
        self::assertNotSame($idFirst, $idSecond);
        self::assertSame(
            [$idSecond],
            array_map(
                static fn(ClinicalObservation $o) => $o->getIdClinicalObservation(),
                $observations->findByClinicalImpression($id)
            )
        );
    }

    public function testHistoryIsSortedByClinicalTimeWithObservationsLoadedTogether(): void
    {
        $early = $this->impressions->insert($this->standard('2030-03-01 08:00:00', 'Zzdao matin', 'A'));
        $late = $this->impressions->insert($this->standard('2030-03-01 18:00:00', 'Zzdao soir', 'V'));
        $removed = $this->impressions->insert($this->standard('2030-03-01 12:00:00', 'Zzdao midi', 'P'));
        $this->impressions->softDelete($removed);

        $history = array_values(array_filter(
            $this->impressions->findActiveByEpisodeOfCare('1'),
            static fn (ClinicalImpression $i): bool
                => in_array($i->getIdClinicalImpression(), [$early, $late, $removed], true)
        ));

        self::assertSame([$late, $early], $this->impressionIds($history), 'plus récente d\'abord, sans la supprimée');
        self::assertSame('V', $history[0]->getObservations()[0]->getValueCodeableConcept(), 'fiches de chacune');
        self::assertSame('A', $history[1]->getObservations()[0]->getValueCodeableConcept());
        self::assertSame(
            [$early => [], 'inconnue' => []],
            array_map(
                static fn (array $list): array => [],
                (new ClinicalObservationDao($this->pdo))->findByClinicalImpressions([$early, 'inconnue'])
            ),
            'groupées par évaluation, liste vide si aucune fiche'
        );
    }

    public function testOptimisticUpdateWritesOnlyIfTheRowIsStillAsRead(): void
    {
        $id = $this->impressions->insert($this->standard('2030-03-01 08:00:00', 'Zzdao lu', 'A'));
        $read = $this->impressions->findById($id);
        self::assertNotNull($read);

        // Un collègue modifie l'en-tête entre la lecture et l'écriture.
        $this->pdo->prepare('UPDATE ClinicalImpression SET summary = :s WHERE idClinicalImpression = :id')
            ->execute(['s' => 'Modifié par un collègue', 'id' => $id]);
        $mine = $this->withSummary($read, 'Ma correction');
        self::assertFalse($this->impressions->update($mine, $read), 'conflit : rien n\'est écrit');
        self::assertSame('Modifié par un collègue', $this->impressions->findById($id)?->getSummary());

        $fresh = $this->impressions->findById($id);
        self::assertNotNull($fresh);
        self::assertTrue($this->impressions->update($this->withSummary($fresh, 'Ma correction'), $fresh));
        self::assertSame('Ma correction', $this->impressions->findById($id)?->getSummary());
        self::assertTrue(
            $this->impressions->update($this->withSummary($fresh, 'Ma correction'), $fresh),
            'réécrite à l\'identique (même correction déjà appliquée) : pas un conflit'
        );

        $observation = $fresh->getObservations()[0];
        $changed = new ClinicalObservation(
            $observation->getIdClinicalObservation(),
            $id,
            $observation->getCategory(),
            $observation->getEffectiveDateTime(),
            'U'
        );
        self::assertTrue($this->impressions->updateObservation($changed, $observation));
        $other = new ClinicalObservation(
            $observation->getIdClinicalObservation(),
            $id,
            $observation->getCategory(),
            $observation->getEffectiveDateTime(),
            'P'
        );
        self::assertFalse(
            $this->impressions->updateObservation($other, $observation),
            'la fiche ne porte plus les valeurs lues (« A ») : conflit'
        );
        self::assertFalse($this->impressions->softDeleteObservation($observation), 'retrait refusé aussi');
        self::assertTrue($this->impressions->softDeleteObservation($changed));
    }

    public function testSoftDeleteOfAnImpressionAlsoRemovesItsObservationsWithoutDeletingRows(): void
    {
        $id = $this->impressions->insert($this->standard('2030-03-01 08:00:00', 'Zzdao à supprimer', 'A'));

        self::assertTrue($this->impressions->softDelete($id));

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS total, SUM(removedAt IS NOT NULL) AS removed FROM ClinicalObservation
             WHERE idClinicalImpression = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['total' => 1, 'removed' => 1], array_map('intval', $row), 'fiche conservée, retirée');
        self::assertNull($this->impressions->findForUpdate($id), 'plus lue, même verrouillée');
    }

    /** Évaluation classique du séjour 1 avec une fiche neurologique. */
    private function standard(string $at, string $summary, string $neurological): ClinicalImpression
    {
        $date = new DateTimeImmutable($at);

        return new ClinicalImpression(
            null,
            1,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            $date,
            summary: $summary,
            details: ['mgSummary1' => 'Zzdao'],
            observations: [$this->observation(ClinicalObservation::CATEGORY_NEUROLOGICAL, $neurological, null, $date)]
        );
    }

    private function withSummary(ClinicalImpression $impression, string $summary): ClinicalImpression
    {
        return new ClinicalImpression(
            $impression->getIdClinicalImpression(),
            $impression->getIdEpisodeOfCare(),
            $impression->getIdPractitioner(),
            $impression->getKind(),
            $impression->getEffectiveDateTime(),
            summary: $summary,
            details: $impression->getDetails()
        );
    }

    public function testDiagnosisIsSavedUpdatedAndRemovedLogically(): void
    {
        $idImpression = $this->impressions->insert($this->shockRoomImpression());
        $diagnoses = new EpisodeDiagnosisDao($this->pdo);
        $at = new DateTimeImmutable('2030-03-01 10:30:00');

        $id = $diagnoses->insert(new EpisodeDiagnosis(
            null,
            1,
            'PTH01',
            $at,
            idClinicalImpression: $idImpression,
            note: 'Foyer à préciser'
        ));
        $saved = $diagnoses->findById($id);
        self::assertNotNull($saved);
        self::assertSame('PTH01', $saved->getIdPathology());
        self::assertSame($idImpression, $saved->getIdClinicalImpression());
        self::assertEquals($at, $saved->getRecordedDate());
        self::assertSame(EpisodeDiagnosis::CLINICAL_ACTIVE, $saved->getClinicalStatus(), 'valeur par défaut');
        self::assertSame(EpisodeDiagnosis::VERIFICATION_PROVISIONAL, $saved->getVerificationStatus());
        self::assertTrue($saved->isActive(), 'suspecté mais en cours');
        self::assertSame([$id], $this->ids($diagnoses->findByClinicalImpression($idImpression)));
        self::assertContains($id, $this->ids($diagnoses->findByEpisodeOfCare(1)));

        self::assertTrue($diagnoses->updateStatus(
            $id,
            EpisodeDiagnosis::CLINICAL_ACTIVE,
            EpisodeDiagnosis::VERIFICATION_REFUTED,
            'Écarté'
        ));
        self::assertFalse($diagnoses->findById($id)?->isActive(), 'diagnostic écarté');
        self::assertTrue($diagnoses->updateStatus(
            $id,
            EpisodeDiagnosis::CLINICAL_ACTIVE,
            EpisodeDiagnosis::VERIFICATION_CONFIRMED,
            'Pyélonéphrite'
        ));
        self::assertTrue($diagnoses->findById($id)?->isActive());

        self::assertTrue($diagnoses->softDelete($id));
        self::assertFalse($diagnoses->softDelete($id), 'déjà retiré');
        self::assertNull($diagnoses->findById($id));
        self::assertNotContains($id, $this->ids($diagnoses->findByEpisodeOfCare(1)));
        self::assertFalse($diagnoses->updateStatus(
            $id,
            EpisodeDiagnosis::CLINICAL_RESOLVED,
            EpisodeDiagnosis::VERIFICATION_CONFIRMED,
            null
        ));

        $again = $diagnoses->insert(new EpisodeDiagnosis(null, 1, 'PTH01', $at));
        self::assertContains($again, $this->ids($diagnoses->findByEpisodeOfCare(1)), 'pathologie ressaisie');
    }

    public function testOnlyOneActiveShockRoomAssessmentPerEpisode(): void
    {
        $first = $this->impressions->insert($this->shockRoomImpression());
        try {
            $this->impressions->insert($this->shockRoomImpression());
            self::fail('Un second bilan de déchocage actif sur le séjour doit être refusé (UC2, shockRoomKey).');
        } catch (\PDOException $e) {
            self::assertSame(1062, $e->errorInfo[1] ?? null);
            self::assertStringContainsString('uq_clinicalimpression_shockroom', $e->getMessage());
        }
        self::assertSame(
            [$first],
            $this->impressionIds($this->impressions->findActiveByEpisodeOfCare(1)),
            'rien d\'écrit'
        );

        // Retirer le bilan (UC8) libère la place : un nouveau bilan peut être saisi.
        self::assertTrue($this->impressions->softDelete($first));
        self::assertNotSame($first, $this->impressions->insert($this->shockRoomImpression()));
    }

    public function testActiveShockRoomOfAnEpisodeIsFoundAndLoadedWithTheHistory(): void
    {
        $existing = $this->impressions->findActiveShockRoomId(1);
        if ($existing !== null) {
            self::markTestSkipped('Le séjour 1 a déjà un bilan de déchocage actif dans cette base.');
        }
        $standard = $this->impressions->insert($this->standard('2030-03-01 08:00:00', 'Zzdao classique', 'A'));
        $shockRoom = $this->impressions->insert($this->shockRoomImpression());

        self::assertSame($shockRoom, $this->impressions->findActiveShockRoomId(1), 'précondition de l\'UC2');
        self::assertNull($this->impressions->findActiveShockRoomId(3), 'autre séjour');

        // Historique : le bilan est chargé avec l'évaluation (requête groupée), pas pour l'évaluation classique.
        $history = [];
        foreach ($this->impressions->findActiveByEpisodeOfCare(1) as $impression) {
            $history[(string) $impression->getIdClinicalImpression()] = $impression;
        }
        self::assertSame(9, $history[$shockRoom]->getShockRoomAssessment()?->getGlasgowScore());
        self::assertSame(150, $history[$shockRoom]->getShockRoomAssessment()?->getIgs2Score());
        self::assertNull($history[$standard]->getShockRoomAssessment());

        // UC8 (prochain sprint) : le retrait libère la place.
        self::assertTrue($this->impressions->softDelete($shockRoom));
        self::assertNull($this->impressions->findActiveShockRoomId(1));
        self::assertSame([], (new ShockRoomAssessmentDao($this->pdo))->findByClinicalImpressions([$shockRoom]));
    }

    public function testPathologiesAreListedAlphabetically(): void
    {
        $labels = array_map(
            static fn($p) => $p->getLabel(),
            (new PathologyDao($this->pdo))->findAll()
        );

        self::assertContains('Sepsis et choc septique', $labels);
        $sorted = $labels;
        sort($sorted);
        self::assertSame($sorted, $labels);
    }

    public function testCarePlanKeepsTheImpressionItComesFrom(): void
    {
        $idImpression = $this->impressions->insert($this->shockRoomImpression());
        $carePlans = new CarePlanDao($this->pdo);

        $idCarePlan = $carePlans->insert(
            new CarePlan(null, 1, 'PRA01', 'MEDICAL', [], idClinicalImpression: $idImpression)
        );

        $saved = array_values(array_filter(
            $carePlans->findByEpisodeOfCare(1),
            static fn(CarePlan $c) => $c->getIdCarePlan() === $idCarePlan
        ));
        self::assertCount(1, $saved);
        self::assertSame($idImpression, $saved[0]->getIdClinicalImpression());
    }

    /** Fiche de déchocage complète : une fiche respiratoire et un bilan. */
    public function testShockRoomAssessmentUpdateWritesOnlyIfTheAssessmentIsStillAsRead(): void
    {
        if ($this->impressions->findActiveShockRoomId(1) !== null) {
            self::markTestSkipped('Le séjour 1 a déjà un bilan de déchocage actif dans cette base.');
        }
        $id = $this->impressions->insert($this->shockRoomImpression());
        $read = $this->impressions->findById($id)?->getShockRoomAssessment();
        self::assertNotNull($read);
        $changed = static fn (int $glasgow, array $lesions): ShockRoomAssessment => new ShockRoomAssessment(
            $read->getIdShockRoomAssessment(),
            $id,
            arrivalGrade: 'A',
            glasgowScore: $glasgow,
            hemocue1: 11.5,
            crystalloidsVolumeMl: 1500,
            capillaryRefillSeconds: 2.5,
            cutaneousWounds: '3 orifices balistiques',
            issScore: 34,
            lesionDetails: $lesions,
            igs2Score: 150
        );
        $newer = $changed(12, ['head' => 'HSD']);

        self::assertTrue($this->impressions->updateShockRoomAssessment($newer, $read), 'UC7 : bilan tel que lu');
        self::assertSame(12, $this->impressions->findById($id)?->getShockRoomAssessment()?->getGlasgowScore());
        self::assertFalse(
            $this->impressions->updateShockRoomAssessment($changed(7, []), $read),
            'concurrence optimiste : modifié depuis la lecture, rien n\'est écrit'
        );
        $after = $this->impressions->findById($id)?->getShockRoomAssessment();
        self::assertSame(12, $after?->getGlasgowScore());
        self::assertSame(['head' => 'HSD'], $after?->getLesionDetails());
        self::assertTrue(
            $this->impressions->updateShockRoomAssessment($newer, $newer),
            'réécriture identique : pas un conflit'
        );

        self::assertTrue($this->impressions->softDelete($id));
        self::assertFalse($this->impressions->updateShockRoomAssessment($newer, $newer), 'bilan supprimé');
    }

    public function testRemovedImpressionIsListedThenRestoredWithTheObservationsRemovedWithIt(): void
    {
        if ($this->impressions->findActiveShockRoomId(1) !== null) {
            self::markTestSkipped('Le séjour 1 a déjà un bilan de déchocage actif dans cette base.');
        }
        $id = $this->impressions->insert($this->shockRoomImpression());
        self::assertFalse($this->impressions->restore($id), 'actif : rien à restaurer');
        self::assertTrue($this->impressions->softDelete($id));

        $removed = [];
        foreach ($this->impressions->findRemovedByEpisodeOfCare(1) as $impression) {
            $removed[(string) $impression->getIdClinicalImpression()] = $impression;
        }
        self::assertArrayHasKey($id, $removed, 'journal des évaluations supprimées');
        self::assertNotNull($removed[$id]->getRemovedAt());
        self::assertCount(1, $removed[$id]->getObservations(), 'contenu au moment de la suppression');
        self::assertSame(9, $removed[$id]->getShockRoomAssessment()?->getGlasgowScore(), 'bilan lu aussi');
        self::assertNotNull($this->impressions->findRemovedForUpdate($id));
        self::assertNull($this->impressions->findRemovedForUpdate('999999'));

        // Un autre bilan occupe la place : la contrainte refuse la restauration.
        $other = $this->impressions->insert($this->shockRoomImpression());
        try {
            $this->impressions->restore($id);
            self::fail('Second bilan actif : la contrainte uq_clinicalimpression_shockroom doit refuser.');
        } catch (\PDOException $e) {
            self::assertSame(1062, (int) ($e->errorInfo[1] ?? 0));
        }
        self::assertTrue($this->impressions->softDelete($other));

        self::assertTrue($this->impressions->restore($id));
        $restored = $this->impressions->findById($id);
        self::assertNotNull($restored, 'de nouveau active');
        self::assertCount(1, $restored->getObservations(), 'fiche rétablie avec elle');
        self::assertSame($id, $this->impressions->findActiveShockRoomId(1));
        self::assertFalse($this->impressions->restore($id), 'déjà restaurée');
    }

    public function testFollowUpNotesAreLoadedWithTheirImpression(): void
    {
        $id = $this->impressions->insert($this->standard('2030-03-01 08:00:00', 'Zzdao notes', 'A'));
        $first = $this->impressions->insertNote(
            new ClinicalImpressionNote(null, $id, 'PRA02', ClinicalImpressionNote::KIND_ANALYSIS_RESULT, 'ECBU')
        );
        $this->impressions->insertNote(
            new ClinicalImpressionNote(null, $id, 'PRA01', ClinicalImpressionNote::KIND_TREATMENT_RESPONSE, 'Apyrexie')
        );

        $notes = $this->impressions->findById($id)?->getNotes() ?? [];
        self::assertSame(['ECBU', 'Apyrexie'], array_map(
            static fn (ClinicalImpressionNote $n): string => $n->getText(),
            $notes
        ), 'de la plus ancienne à la plus récente');
        self::assertSame($first, $notes[0]->getIdClinicalImpressionNote());
        self::assertSame('PRA02', $notes[0]->getIdPractitioner());
        self::assertNotNull($notes[0]->getRecordedAt(), 'heure fixée par la base');
        foreach ($this->impressions->findActiveByEpisodeOfCare(1) as $impression) {
            if ($impression->getIdClinicalImpression() === $id) {
                self::assertCount(2, $impression->getNotes(), 'chargées avec l\'historique');
            }
        }

        try {
            $this->impressions->insertNote(new ClinicalImpressionNote(null, $id, 'PRA02', 'INCONNU', 'x'));
            self::fail('Type inconnu : la contrainte chk_clinicalimpressionnote_kind doit refuser.');
        } catch (\PDOException) {
            self::assertCount(2, $this->impressions->findById($id)?->getNotes() ?? []);
        }
    }

    public function testActiveProtocolsOfThePathologiesAreFound(): void
    {
        $plans = (new PlanDefinitionDao($this->pdo))->findActiveByPathologies(['PTH01', 'PTH03', 'PTH01']);

        self::assertSame(['PLD01'], array_map(
            static fn ($plan): string => $plan->getIdPlanDefinition(),
            $plans
        ), 'PLD03 (PTH03) est retiré : non proposé');
        self::assertSame('Sepsis et choc septique', $plans[0]->getPathology());
        self::assertSame([], (new PlanDefinitionDao($this->pdo))->findActiveByPathologies([]));
        self::assertSame('AVC ischémique', (new PathologyDao($this->pdo))->findById('PTH02')?->getLabel());
        self::assertNull((new PathologyDao($this->pdo))->findById('PTH99'));
    }

    private function shockRoomImpression(): ClinicalImpression
    {
        $at = new DateTimeImmutable('2030-03-01 10:00:00');

        return new ClinicalImpression(
            idClinicalImpression: null,
            idEpisodeOfCare: 1,
            idPractitioner: 'PRA01',
            kind: ClinicalImpression::KIND_SHOCK_ROOM,
            effectiveDateTime: $at,
            description: 'Admission après SMUR',
            observations: [$this->observation(ClinicalObservation::CATEGORY_RESPIRATORY, 'INVASIVE', null, $at)],
            shockRoomAssessment: new ShockRoomAssessment(
                idShockRoomAssessment: null,
                idClinicalImpression: '',
                arrivalGrade: 'A',
                glasgowScore: 9,
                hemocue1: 11.5,
                crystalloidsVolumeMl: 1500,
                capillaryRefillSeconds: 2.5,
                cutaneousWounds: '3 orifices balistiques',
                issScore: 34,
                lesionDetails: [['region' => 'Thorax', 'lesion' => 'Pneumothorax droit']],
                igs2Score: 150
            )
        );
    }

    private function observation(
        string $category,
        ?string $valueCodeableConcept,
        ?string $note,
        DateTimeImmutable $at
    ): ClinicalObservation {
        return new ClinicalObservation(null, '', $category, $at, $valueCodeableConcept, $note);
    }

    /**
     * @param ClinicalImpression[] $impressions
     * @return list<?string>
     */
    private function impressionIds(array $impressions): array
    {
        return array_map(static fn(ClinicalImpression $i) => $i->getIdClinicalImpression(), $impressions);
    }

    /**
     * @param EpisodeDiagnosis[] $diagnoses
     * @return list<?string>
     */
    private function ids(array $diagnoses): array
    {
        return array_map(static fn(EpisodeDiagnosis $d) => $d->getIdEpisodeDiagnosis(), $diagnoses);
    }
}

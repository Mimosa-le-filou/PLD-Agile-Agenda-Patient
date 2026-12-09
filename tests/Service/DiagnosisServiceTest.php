<?php

declare(strict_types=1);

namespace Aura\Tests\Service;

use Aura\Dao\AllergyIntoleranceDao;
use Aura\Dao\AuditEventDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\EpisodeDiagnosisDao;
use Aura\Dao\EpisodeOfCareDao;
use Aura\Dao\PathologyDao;
use Aura\Dao\PatientDao;
use Aura\Dao\PlanDefinitionDao;
use Aura\Dao\ReferenceDataDao;
use Aura\Dao\SubstanceDao;
use Aura\Dao\Transaction;
use Aura\Domain\AuditEvent;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\EpisodeDiagnosis;
use Aura\Domain\EpisodeOfCare;
use Aura\Domain\Pathology;
use Aura\Domain\Patient;
use Aura\Domain\PlanDefinition;
use Aura\Service\DiagnosisService;
use Aura\Service\EvaluationRejected;
use Aura\Service\PatientRecordService;
use DateTimeImmutable;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Diagnostics du séjour (US-07, T7.5), sans base : statut affiché déduit des deux colonnes, cycle des statuts
 * (EpisodeDiagnosis::TRANSITIONS), refus 404 / 403 / 409 / 422 sans aucune écriture, traces AuditEvent
 * (création, changement de statut ancien → nouveau, retrait) et protocoles suggérés par les seuls diagnostics
 * provisoires ou confirmés.
 */
final class DiagnosisServiceTest extends TestCase
{
    /** @return array<string, array{string, string, string}> colonnes => statut affiché */
    public static function statusColumns(): array
    {
        return [
            'provisoire' => ['ACTIVE', 'PROVISIONAL', 'PROVISIONAL'],
            'confirmé' => ['ACTIVE', 'CONFIRMED', 'CONFIRMED'],
            'résolu' => ['RESOLVED', 'CONFIRMED', 'RESOLVED'],
            'écarté' => ['ACTIVE', 'REFUTED', 'REFUTED'],
            'écarté même résolu' => ['RESOLVED', 'REFUTED', 'REFUTED'],
        ];
    }

    #[DataProvider('statusColumns')]
    public function testDisplayedStatusComesFromBothColumns(
        string $clinical,
        string $verification,
        string $status
    ): void {
        self::assertSame($status, $this->diagnosis('1', 'PTH01', $clinical, $verification)->getStatus());
        if ($clinical !== 'RESOLVED' || $verification !== 'REFUTED') {
            self::assertSame([$clinical, $verification], EpisodeDiagnosis::columnsFor($status), 'aller-retour');
        }
    }

    public function testCreationIsTracedWithTheOriginEvaluation(): void
    {
        $diagnoses = $this->createMock(EpisodeDiagnosisDao::class);
        $diagnoses->method('findByEpisodeOfCare')->willReturn([]);
        $diagnoses->expects(self::once())->method('insert')
            ->with(self::callback(static fn (EpisodeDiagnosis $d): bool => $d->getIdPathology() === 'PTH01'
                && $d->getStatus() === EpisodeDiagnosis::STATUS_CONFIRMED
                && $d->getIdClinicalImpression() === '7'
                && $d->getNote() === 'Foyer urinaire'))
            ->willReturn('12');
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->with(self::callback(static fn (AuditEvent $e): bool => $e->getEntity() === 'EpisodeDiagnosis'
                && $e->getEntityId() === '12'
                && $e->getField() === 'creation'
                && $e->getNewValue() === 'CONFIRMED'
                && $e->getAuthor() === 'Dr Paul Martin (médecin, authentification factice)'
                && str_contains((string) $e->getDetail(), 'Diagnostic « Sepsis » confirmé, séjour 1, posé lors de '
                    . 'l\'évaluation du 14/10/2026 08:00')));
        $impressions = $this->createStub(ClinicalImpressionDao::class);
        $impressions->method('findById')->willReturn(new ClinicalImpression(
            '7',
            1,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            new DateTimeImmutable('2026-10-14 08:00')
        ));

        $id = $this->service($diagnoses, $audit, $impressions)->create(1, [
            'idPathology' => 'PTH01', 'status' => 'CONFIRMED', 'note' => 'Foyer urinaire',
            'idClinicalImpression' => '7', 'idPractitioner' => 'PRA02', 'password' => 'secret',
        ]);

        self::assertSame('12', $id);
    }

    public function testRefusedCreationsWriteNothing(): void
    {
        $diagnoses = $this->createMock(EpisodeDiagnosisDao::class);
        $diagnoses->method('findByEpisodeOfCare')->willReturn([$this->diagnosis('3', 'PTH01')]);
        $diagnoses->expects(self::never())->method('insert');
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::never())->method('insert');
        $service = $this->service($diagnoses, $audit);
        $input = ['idPathology' => 'PTH02', 'idPractitioner' => 'PRA02', 'password' => 'x'];

        $this->assertRejected(404, fn () => $this->service($diagnoses, $audit, null, null)->create(1, $input));
        $this->assertRejected(
            404,
            fn () => $this->service($diagnoses, $audit, null, new DateTimeImmutable('2026-10-12'))->create(1, $input)
        );
        $this->assertRejected(403, fn () => $service->create(1, ['idPractitioner' => 'PRA04'] + $input));
        $invalid = $this->assertRejected(422, fn () => $service->create(1, [
            'idPathology' => '', 'status' => 'RESOLVED', 'note' => str_repeat('x', 1001), 'password' => '',
        ] + $input));
        self::assertEqualsCanonicalizing(['idPathology', 'status', 'note', 'password'], array_keys($invalid->errors));
        $duplicate = $this->assertRejected(409, fn () => $service->create(1, ['idPathology' => 'PTH01'] + $input));
        self::assertStringContainsString('« Sepsis » a déjà un diagnostic', $duplicate->errors['idPathology']);
    }

    public function testConcurrentDuplicateIsAConflict(): void
    {
        $diagnoses = $this->createStub(EpisodeDiagnosisDao::class);
        $diagnoses->method('findByEpisodeOfCare')->willReturn([]);
        $duplicate = new PDOException('Duplicate entry for key uq_episodediagnosis_pathology');
        $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $diagnoses->method('insert')->willThrowException($duplicate);

        $this->assertRejected(409, fn () => $this->service($diagnoses)->create(1, [
            'idPathology' => 'PTH01', 'idPractitioner' => 'PRA02', 'password' => 'x',
        ]));
    }

    /** @return array<string, array{string, string, bool}> statut actuel, demandé, admis */
    public static function transitions(): array
    {
        return [
            'provisoire → confirmé' => ['PROVISIONAL', 'CONFIRMED', true],
            'provisoire → écarté' => ['PROVISIONAL', 'REFUTED', true],
            'provisoire → résolu' => ['PROVISIONAL', 'RESOLVED', false],
            'confirmé → résolu' => ['CONFIRMED', 'RESOLVED', true],
            'confirmé → provisoire (correction)' => ['CONFIRMED', 'PROVISIONAL', true],
            'résolu → confirmé (récidive)' => ['RESOLVED', 'CONFIRMED', true],
            'résolu → écarté' => ['RESOLVED', 'REFUTED', false],
            'écarté → provisoire' => ['REFUTED', 'PROVISIONAL', true],
            'écarté → confirmé' => ['REFUTED', 'CONFIRMED', false],
        ];
    }

    #[DataProvider('transitions')]
    public function testStatusTransitionsAreControlledAndTraced(string $from, string $to, bool $allowed): void
    {
        [$clinical, $verification] = EpisodeDiagnosis::columnsFor($from);
        $current = $this->diagnosis('5', 'PTH01', $clinical, $verification);
        $diagnoses = $this->createMock(EpisodeDiagnosisDao::class);
        $diagnoses->method('findById')->willReturn($current);
        $diagnoses->method('findForUpdate')->willReturn($current);
        $audit = $this->createMock(AuditEventDao::class);
        if ($allowed) {
            [$newClinical, $newVerification] = EpisodeDiagnosis::columnsFor($to);
            $diagnoses->expects(self::once())->method('updateStatus')
                ->with('5', $newClinical, $newVerification, null)->willReturn(true);
            $audit->expects(self::once())->method('insert')
                ->with(self::callback(static fn (AuditEvent $e): bool => $e->getField() === 'status'
                    && $e->getOldValue() === $from && $e->getNewValue() === $to
                    && str_contains((string) $e->getDetail(), 'Diagnostic « Sepsis » : ')));
        } else {
            $diagnoses->expects(self::never())->method('updateStatus');
            $audit->expects(self::never())->method('insert');
        }
        $call = fn () => $this->service($diagnoses, $audit)->changeStatus('5', [
            'status' => $to, 'idPractitioner' => 'PRA02', 'password' => 'x',
        ]);

        if ($allowed) {
            self::assertSame(['idEpisodeOfCare' => 1, 'status' => $to], $call());
        } else {
            self::assertArrayHasKey('status', $this->assertRejected(422, $call)->errors);
        }
    }

    public function testRemovalIsLogicalAndTraced(): void
    {
        $current = $this->diagnosis('5', 'PTH01');
        $diagnoses = $this->createMock(EpisodeDiagnosisDao::class);
        $diagnoses->method('findById')->willReturn($current);
        $diagnoses->method('findForUpdate')->willReturn($current);
        $diagnoses->expects(self::once())->method('softDelete')->with('5')->willReturn(true);
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->with(self::callback(static fn (AuditEvent $e): bool => $e->getField() === 'suppression'
                && $e->getOldValue() === 'PROVISIONAL' && $e->getNewValue() === null
                && $e->getDetail() === 'Retrait (RG10) du diagnostic « Sepsis » ; motif : doublon'));

        self::assertSame(['idEpisodeOfCare' => 1], $this->service($diagnoses, $audit)->softDelete('5', [
            'idPractitioner' => 'PRA02', 'password' => 'x', 'reason' => 'doublon',
        ]));

        $missing = $this->createStub(EpisodeDiagnosisDao::class);
        $missing->method('findById')->willReturn(null);
        $this->assertRejected(404, fn () => $this->service($missing)->softDelete('9', [
            'idPractitioner' => 'PRA02', 'password' => 'x',
        ]));
    }

    public function testOnlyProvisionalOrConfirmedDiagnosesSuggestProtocols(): void
    {
        $diagnoses = $this->createStub(EpisodeDiagnosisDao::class);
        $diagnoses->method('findByEpisodeOfCare')->willReturn([
            $this->diagnosis('1', 'PTH01', 'ACTIVE', 'CONFIRMED'),
            $this->diagnosis('2', 'PTH02', 'RESOLVED', 'CONFIRMED'),
            $this->diagnosis('3', 'PTH03', 'ACTIVE', 'REFUTED'),
        ]);
        $plans = $this->createMock(PlanDefinitionDao::class);
        $plans->expects(self::once())->method('findActiveByPathologies')->with(['PTH01'])
            ->willReturn([new PlanDefinition('PLD01', 'Choc septique', 'PTH01', 'Sepsis', true, [])]);

        self::assertSame([[
            'idPlanDefinition' => 'PLD01', 'title' => 'Choc septique', 'pathology' => 'Sepsis',
            'status' => 'CONFIRMED', 'statusLabel' => 'Confirmé',
        ]], $this->service($diagnoses, null, null, false, $plans)->getSuggestedPlanDefinitions('1'));
        self::assertSame([], $this->service($diagnoses)->getSuggestedPlanDefinitions('abc'), 'identifiant invalide');
    }

    /** @return EvaluationRejected le refus, pour vérifier ses erreurs */
    private function assertRejected(int $status, callable $call): EvaluationRejected
    {
        try {
            $call();
        } catch (EvaluationRejected $e) {
            self::assertSame($status, $e->status, implode(' ', $e->errors));

            return $e;
        }
        self::fail("Refus $status attendu.");
    }

    private function diagnosis(
        string $id,
        string $idPathology,
        string $clinical = 'ACTIVE',
        string $verification = 'PROVISIONAL'
    ): EpisodeDiagnosis {
        return new EpisodeDiagnosis(
            $id,
            1,
            $idPathology,
            new DateTimeImmutable('2026-10-14 09:00'),
            $clinical,
            $verification
        );
    }

    /**
     * Service sur des DAO doublés : séjour 1 (admis le 10/10/2026), en cours sauf $discharge ; null : séjour
     * inexistant. Pathologies PTH01 « Sepsis », PTH02 « AVC », PTH03 « SDRA » ; médecins PRA01, PRA02.
     */
    private function service(
        ?EpisodeDiagnosisDao $diagnoses = null,
        ?AuditEventDao $audit = null,
        ?ClinicalImpressionDao $impressions = null,
        DateTimeImmutable|null|false $discharge = false,
        ?PlanDefinitionDao $plans = null
    ): DiagnosisService {
        $episodes = $this->createStub(EpisodeOfCareDao::class);
        $episodes->method('findById')->willReturn($discharge === null ? null : new EpisodeOfCare(
            1,
            1,
            '2026-000101',
            new DateTimeImmutable('2026-10-10 08:15:00'),
            $discharge === false ? null : $discharge
        ));
        $episodes->method('findByPatient')->willReturn([]);
        $patients = $this->createStub(PatientDao::class);
        $patients->method('findById')
            ->willReturn(new Patient(1, '100000001', 'Simpson', 'Marge', new DateTimeImmutable('1958-03-14'), 'F'));
        $allergies = $this->createStub(AllergyIntoleranceDao::class);
        $allergies->method('findByPatient')->willReturn([]);
        $substances = $this->createStub(SubstanceDao::class);
        $substances->method('findAll')->willReturn([]);
        $references = $this->createStub(ReferenceDataDao::class);
        $references->method('doctors')->willReturn(['PRA01' => 'Dr Claire Morel', 'PRA02' => 'Dr Paul Martin']);
        $references->method('practitioners')->willReturn([]);
        $references->method('healthcareServices')->willReturn([]);
        $pathologies = $this->createStub(PathologyDao::class);
        $labels = ['PTH01' => 'Sepsis', 'PTH02' => 'AVC', 'PTH03' => 'SDRA'];
        $pathologies->method('findById')->willReturnCallback(
            static fn (string $id): ?Pathology => isset($labels[$id]) ? new Pathology($id, $labels[$id]) : null
        );
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $treatment): mixed => $treatment());

        return new DiagnosisService(
            $diagnoses ?? $this->createStub(EpisodeDiagnosisDao::class),
            $pathologies,
            $plans ?? $this->createStub(PlanDefinitionDao::class),
            $impressions ?? $this->createStub(ClinicalImpressionDao::class),
            $audit ?? $this->createStub(AuditEventDao::class),
            $transaction,
            new PatientRecordService(
                $episodes,
                $patients,
                $allergies,
                $substances,
                new DateTimeImmutable('2026-10-14'),
                $references
            ),
            $references,
            new DateTimeImmutable('2026-10-14 15:00')
        );
    }
}

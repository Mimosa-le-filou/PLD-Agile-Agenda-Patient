<?php

declare(strict_types=1);

namespace Aura\Tests\Service;

use Aura\Dao\AllergyIntoleranceDao;
use Aura\Dao\AuditEventDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\EpisodeOfCareDao;
use Aura\Dao\PatientDao;
use Aura\Dao\ReferenceDataDao;
use Aura\Dao\SubstanceDao;
use Aura\Dao\Transaction;
use Aura\Domain\AuditEvent;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalScales;
use Aura\Domain\EpisodeOfCare;
use Aura\Domain\Patient;
use Aura\Domain\ShockRoomAssessment;
use Aura\Service\EvaluationRejected;
use Aura\Service\EvaluationService;
use Aura\Service\PatientRecordService;
use Aura\Service\ShockRoomService;
use DateTimeImmutable;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Bilan de déchocage (UC2, sprint 4, T4.5), sans base : validate() est pure (horloge injectée) — bornes
 * cliniques Glasgow [3, 15], IGS II [0, 163], ISS [0, 75], durées et volumes ≥ 0 — et create() est testé avec des
 * DAO doublés : refus 404 / 403 / 409 (unicité du bilan actif, shockRoomKey) / 422 sans aucune écriture, création
 * conjointe ClinicalImpression SHOCK_ROOM + ShockRoomAssessment et trace AuditEvent dans la transaction.
 */
final class ShockRoomServiceTest extends TestCase
{
    private const NOW = '2026-10-14 15:00:00';

    public function testNominalInputIsAccepted(): void
    {
        self::assertSame([], $this->service()->validate($this->nominalInput()));
    }

    /** @return array<string, array{string, string, bool}> champ, valeur, acceptée */
    public static function clinicalBounds(): array
    {
        return [
            'Glasgow 3 (borne basse)' => ['glasgowScore', '3', true],
            'Glasgow 15 (borne haute)' => ['glasgowScore', '15', true],
            'Glasgow 2' => ['glasgowScore', '2', false],
            'Glasgow 16' => ['glasgowScore', '16', false],
            'Glasgow décimal' => ['glasgowScore', '14,5', false],
            'IGS II 0' => ['igs2Score', '0', true],
            'IGS II 163' => ['igs2Score', '163', true],
            'IGS II négatif' => ['igs2Score', '-1', false],
            'IGS II 164' => ['igs2Score', '164', false],
            'ISS 75' => ['issScore', '75', true],
            'ISS 76' => ['issScore', '76', false],
            'durée SMUR nulle' => ['smurDurationMinutes', '0', true],
            'durée SMUR négative' => ['smurDurationMinutes', '-5', false],
            'durée déchocage négative' => ['shockRoomDurationMinutes', '-1', false],
            'cristalloïdes négatifs' => ['crystalloidsVolumeMl', '-500', false],
            'cristalloïdes 500 mL' => ['crystalloidsVolumeMl', '500', true],
            'Hémocue à la virgule' => ['hemocue2', '13,2', true],
            'Hémocue au point' => ['hemocue2', '13.2', true],
            'Hémocue illisible' => ['hemocue2', 'treize', false],
            'TRC négatif' => ['capillaryRefillSeconds', '-2', false],
        ];
    }

    #[DataProvider('clinicalBounds')]
    public function testClinicalBoundsAreEnforced(string $field, string $value, bool $accepted): void
    {
        $errors = $this->service()->validate([$field => $value] + $this->nominalInput());

        if ($accepted) {
            self::assertSame([], $errors);
        } else {
            self::assertSame([$field], array_keys($errors), 'erreur sous le bon champ');
        }
    }

    public function testNegativeValueGetsAClearMessage(): void
    {
        $errors = $this->service()->validate(['igs2Score' => '-1'] + $this->nominalInput());

        self::assertStringContainsString('ne peut pas être négative', $errors['igs2Score']);
    }

    public function testArrivalTimeGradeLengthsAndEmptyAssessmentAreChecked(): void
    {
        $service = $this->service();

        self::assertArrayHasKey(
            'effectiveDateTime',
            $service->validate(['effectiveDateTime' => ''] + $this->nominalInput()),
            'obligatoire'
        );
        self::assertArrayHasKey(
            'effectiveDateTime',
            $service->validate(['effectiveDateTime' => '2026-10-14T17:00'] + $this->nominalInput()),
            'dans le futur'
        );
        self::assertArrayHasKey(
            'arrivalGrade',
            $service->validate(['arrivalGrade' => 'D'] + $this->nominalInput()),
            'grade TRENAU A, B ou C'
        );
        self::assertArrayHasKey(
            'traumaType',
            $service->validate(['traumaType' => str_repeat('x', 101)] + $this->nominalInput()),
            'VARCHAR(100)'
        );
        $input = $this->nominalInput();
        $input[ShockRoomService::LESIONS]['abdominal'] = str_repeat('x', ShockRoomService::LESION_MAX_LENGTH + 1);
        self::assertArrayHasKey('lesions[abdominal]', $service->validate($input), 'région du bilan lésionnel');

        $empty = $service->emptyInput();
        $empty['effectiveDateTime'] = '2026-10-14T14:00';
        self::assertSame(
            [ShockRoomService::FORM_ERROR],
            array_keys($service->validate($empty)),
            'l\'heure seule ne fait pas un bilan'
        );
    }

    public function testRefusalsWriteNothing(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->expects(self::never())->method('insert');
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::never())->method('insert');

        $this->assertRejected(404, fn () => $this->service($dao, $audit, null)->create(1, $this->nominalInput()));
        $closed = $this->episode(new DateTimeImmutable('2026-10-12 10:00:00'));
        $this->assertRejected(404, fn () => $this->service($dao, $audit, $closed)->create(1, $this->nominalInput()));
        $this->assertRejected(
            403,
            fn () => $this->service($dao, $audit)->create(1, ['idPractitioner' => 'PRA04'] + $this->nominalInput())
        );
        $rejected = $this->assertRejected(
            422,
            fn () => $this->service($dao, $audit)->create(1, [
                'glasgowScore' => '16', 'igs2Score' => '-3', 'password' => '',
                'effectiveDateTime' => '2026-10-09T23:00',
            ] + $this->nominalInput())
        );
        self::assertEqualsCanonicalizing(
            ['glasgowScore', 'igs2Score', 'password', 'effectiveDateTime'],
            array_keys($rejected->errors),
            'bornes, mot de passe et arrivée antérieure à l\'admission'
        );
    }

    public function testSecondActiveShockRoomOnTheEpisodeIsAConflict(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findActiveShockRoomId')->willReturn('42');
        $dao->expects(self::never())->method('insert');

        $rejected = $this->assertRejected(409, fn () => $this->service($dao)->create(1, $this->nominalInput()));
        self::assertSame(ShockRoomService::CONFLICT_MESSAGE, $rejected->errors[ShockRoomService::FORM_ERROR]);
    }

    public function testConcurrentCreationRefusedByTheUniqueKeyIsAConflict(): void
    {
        $duplicate = new PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key "
            . "'uq_clinicalimpression_shockroom'"
        );
        $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $dao = $this->createStub(ClinicalImpressionDao::class);
        $dao->method('findActiveShockRoomId')->willReturn(null);
        $dao->method('insert')->willThrowException($duplicate);

        $this->assertRejected(409, fn () => $this->service($dao)->create(1, $this->nominalInput()));
    }

    public function testCreationSavesTheImpressionWithItsAssessmentAndTracesIt(): void
    {
        $saved = null;
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findActiveShockRoomId')->willReturn(null);
        $dao->expects(self::once())->method('insert')
            ->willReturnCallback(static function (ClinicalImpression $impression) use (&$saved): string {
                $saved = $impression;
                return '77';
            });
        $trace = null;
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->willReturnCallback(static function (AuditEvent $event) use (&$trace): int {
                $trace = $event;
                return 1;
            });

        self::assertSame('77', $this->service($dao, $audit)->create(1, $this->nominalInput()));

        self::assertInstanceOf(ClinicalImpression::class, $saved);
        self::assertSame(ClinicalImpression::KIND_SHOCK_ROOM, $saved->getKind());
        self::assertSame('PRA01', $saved->getIdPractitioner(), 'signé par le médecin qui valide (RG10)');
        self::assertSame('2026-10-14 14:00', $saved->getEffectiveDateTime()->format('Y-m-d H:i'));
        self::assertSame('Accident de la voie publique, conducteur.', $saved->getDescription());
        self::assertSame('Laparotomie exploratrice en urgence.', $saved->getSummary());
        self::assertSame('Bloc opératoire', $saved->getOrientation());
        self::assertSame([], $saved->getObservations());

        $assessment = $saved->getShockRoomAssessment();
        self::assertInstanceOf(ShockRoomAssessment::class, $assessment);
        self::assertSame('B', $assessment->getArrivalGrade());
        self::assertSame(15, $assessment->getGlasgowScore());
        self::assertSame(45, $assessment->getSmurDurationMinutes());
        self::assertSame(13.2, $assessment->getHemocue2());
        self::assertSame(500, $assessment->getCrystalloidsVolumeMl());
        self::assertSame(32, $assessment->getIgs2Score());
        self::assertNull($assessment->getIssScore(), 'champ vide : NULL');
        self::assertSame(
            ['abdominal' => 'Pneumopéritoine ; perforation digestive'],
            $assessment->getLesionDetails(),
            'seules les régions renseignées'
        );

        self::assertInstanceOf(AuditEvent::class, $trace);
        self::assertSame(AuditEvent::ENTITY_CLINICAL_IMPRESSION, $trace->getEntity());
        self::assertSame('77', $trace->getEntityId());
        self::assertSame(ShockRoomService::AUDIT_FIELD_CREATED, $trace->getField());
        self::assertSame(ClinicalImpression::KIND_SHOCK_ROOM, $trace->getNewValue());
        self::assertSame('Dr Claire Morel (médecin, authentification factice)', $trace->getAuthor());
        self::assertStringContainsString('grade B, Glasgow 15, IGS II 32', (string) $trace->getDetail());
        self::assertStringNotContainsString('secret', (string) $trace->getDetail(), 'mot de passe jamais tracé');
    }

    public function testAssessmentIsPresentedByScreenBlocksForTheHistory(): void
    {
        $at = new DateTimeImmutable('2026-10-14 14:00:00');
        $impression = new ClinicalImpression(
            '5',
            1,
            'PRA01',
            ClinicalImpression::KIND_SHOCK_ROOM,
            $at,
            orientation: 'Réanimation',
            recordedAt: $at,
            shockRoomAssessment: new ShockRoomAssessment(
                '1',
                '5',
                arrivalGrade: 'A',
                glasgowScore: 9,
                hemocue1: 11.0,
                capillaryRefillSeconds: 2.5,
                lesionDetails: ['thoracic' => 'Pneumothorax droit'],
                igs2Score: 48
            )
        );

        $sections = ShockRoomService::presentSections($impression);
        $byTitle = [];
        foreach ($sections as $section) {
            foreach ($section['lines'] as $line) {
                $byTitle[$section['title']][$line['label']] = $line['value'];
            }
        }

        self::assertSame(
            ['Observation médicale', 'Prise en charge SMUR', 'Prise en charge au déchocage',
                'Bilan lésionnel complet', 'Conclusion et orientation'],
            array_keys($byTitle),
            'ordre de l\'écran, groupes vides omis'
        );
        self::assertSame(
            ClinicalScales::ARRIVAL_GRADES['A'],
            $byTitle['Observation médicale']['Grade à l\'arrivée']
        );
        self::assertSame('9', $byTitle['Prise en charge SMUR']['Score de Glasgow']);
        self::assertSame('11 g/dL', $byTitle['Prise en charge SMUR']['Hémocue n° 1']);
        self::assertSame('2,5 s', $byTitle['Prise en charge au déchocage']['Temps de recoloration cutanée (TRC)']);
        self::assertSame('Pneumothorax droit', $byTitle['Bilan lésionnel complet']['Traumatisme thoracique']);
        self::assertSame('48 points', $byTitle['Conclusion et orientation']['Score IGS II']);
        self::assertSame(
            ClinicalScales::ARRIVAL_GRADES['A'] . ' · Glasgow 9 · Orientation : Réanimation',
            ShockRoomService::headline($impression),
            'résumé sans conclusion'
        );

        $presented = EvaluationService::present($impression, ['PRA01' => 'Dr Claire Morel']);
        self::assertSame('Bilan de déchocage', $presented['title']);
        self::assertSame(48, $presented['igs2']);
        self::assertSame($sections, $presented['sections'], 'UC6 : même lecture dans l\'historique');
    }

    public function testFingerprintIgnoresHowTheSameNumberIsWritten(): void
    {
        $saved = ShockRoomService::toInput($this->savedShockRoom());
        $typed = ['hemocue2' => '13.2', 'glasgowScore' => '015'] + $saved;

        self::assertSame('13,2', ShockRoomService::normalized($typed)['hemocue2']);
        self::assertSame('15', ShockRoomService::normalized($typed)['glasgowScore']);
        self::assertSame(ShockRoomService::fingerprint($saved), ShockRoomService::fingerprint($typed));
        self::assertNotSame(
            ShockRoomService::fingerprint($saved),
            ShockRoomService::fingerprint(['glasgowScore' => '14'] + $saved),
            'tout changement d\'un champ change l\'empreinte'
        );
        self::assertSame('Bilan lésionnel : Traumatisme crânien', ShockRoomService::fieldLabel('lesions[head]'));
        self::assertSame(ClinicalScales::ARRIVAL_GRADES['B'], ShockRoomService::trailValue('arrivalGrade', 'B'));
        self::assertSame('45 min', ShockRoomService::trailValue('smurDurationMinutes', '45'));
        self::assertNull(ShockRoomService::trailValue('summary', ''));
    }

    public function testUpdateWritesOnlyWhatChangedAndTracesEachField(): void
    {
        $current = $this->savedShockRoom();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($current);
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::never())->method('update');
        $dao->expects(self::once())->method('updateShockRoomAssessment')
            ->with(
                self::callback(static fn (ShockRoomAssessment $a): bool => $a->getGlasgowScore() === 13
                    && $a->getIdShockRoomAssessment() === '3' && $a->getHemocue2() === 13.2),
                $current->getShockRoomAssessment()
            )
            ->willReturn(true);
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->with(self::callback(static fn (AuditEvent $e): bool => $e->getField() === 'glasgowScore'
                && $e->getOldValue() === '15' && $e->getNewValue() === '13'
                && $e->getAuthor() === 'Dr Paul Martin (médecin, authentification factice)'
                && $e->getDetail() === 'Modification du bilan de déchocage : Score de Glasgow'));

        $result = $this->service($dao, $audit)->update('7', $this->editInput($current, ['glasgowScore' => '13']));

        self::assertSame(['idEpisodeOfCare' => 1, 'changes' => 1], $result);
    }

    public function testStaleVersionIsAConflictAndWritesNothing(): void
    {
        $shown = $this->savedShockRoom();
        $changedMeanwhile = $this->savedShockRoom(14);
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($shown);
        $dao->method('findForUpdate')->willReturn($changedMeanwhile);
        $dao->expects(self::never())->method('update');
        $dao->expects(self::never())->method('updateShockRoomAssessment');
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::never())->method('insert');

        $conflict = $this->assertRejected(
            409,
            fn () => $this->service($dao, $audit)->update('7', $this->editInput($shown, ['glasgowScore' => '13']))
        );
        self::assertSame(ShockRoomService::EDIT_CONFLICT_MESSAGE, $conflict->errors['form']);
    }

    public function testRefusedUpdatesAndRemovalsWriteNothing(): void
    {
        $current = $this->savedShockRoom();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturnCallback(static fn (string $id): ?ClinicalImpression => match ($id) {
            '7' => $current,
            '8' => new ClinicalImpression('8', 1, 'PRA01', 'STANDARD', new DateTimeImmutable('2026-10-14 08:00')),
            default => null,
        });
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::never())->method('updateShockRoomAssessment');
        $dao->expects(self::never())->method('softDelete');
        $service = $this->service($dao);
        $input = $this->editInput($current, ['glasgowScore' => '13']);

        $this->assertRejected(404, fn () => $service->update('999', $input));
        $this->assertRejected(404, fn () => $service->update('8', $input), 'évaluation classique : UC4');
        $this->assertRejected(403, fn () => $service->update('7', ['idPractitioner' => 'PRA04'] + $input));
        $this->assertRejected(422, fn () => $service->update('7', ['glasgowScore' => '2'] + $input));
        $this->assertRejected(422, fn () => $service->update('7', ['version' => ''] + $input));
        $unchanged = $this->assertRejected(422, fn () => $service->update('7', $this->editInput($current, [])));
        self::assertSame(ShockRoomService::NO_CHANGE_MESSAGE, $unchanged->errors['form']);
        $auth = ['idPractitioner' => 'PRA02', 'password' => 'x'];
        $this->assertRejected(404, fn () => $service->softDelete('8', $auth));
        $this->assertRejected(422, fn () => $service->softDelete('7', ['idPractitioner' => '', 'password' => '']));
    }

    public function testRemovalIsLogicalAndTracedWithTheReason(): void
    {
        $current = $this->savedShockRoom();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($current);
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::once())->method('softDelete')->with('7')->willReturn(true);
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->with(self::callback(static fn (AuditEvent $e): bool => $e->getField() === 'suppression'
                && $e->getOldValue() === 'SHOCK_ROOM' && $e->getNewValue() === null
                && $e->getDetail() === 'Suppression logique (RG10) du bilan de déchocage du 14/10/2026 14:00, '
                    . 'séjour 1 ; motif : doublon'));

        self::assertSame(
            ['idEpisodeOfCare' => 1, 'effectiveDateTime' => '14/10/2026 14:00'],
            $this->service($dao, $audit)->softDelete('7', [
                'idPractitioner' => 'PRA02', 'password' => 'x', 'reason' => 'doublon',
            ])
        );
    }

    /** Bilan enregistré n° 7 (bilan n° 3) du séjour 1, signé PRA01 : grade B, Glasgow $glasgow, Hémocue 13,2. */
    private function savedShockRoom(int $glasgow = 15): ClinicalImpression
    {
        return new ClinicalImpression(
            '7',
            1,
            'PRA01',
            ClinicalImpression::KIND_SHOCK_ROOM,
            new DateTimeImmutable('2026-10-14 14:00'),
            summary: 'Laparotomie',
            orientation: 'Bloc opératoire',
            recordedAt: new DateTimeImmutable('2026-10-14 14:30'),
            shockRoomAssessment: new ShockRoomAssessment(
                '3',
                '7',
                arrivalGrade: 'B',
                glasgowScore: $glasgow,
                hemocue2: 13.2,
                lesionDetails: ['abdominal' => 'Pneumopéritoine']
            )
        );
    }

    /**
     * Saisie du formulaire de modification pré-rempli avec $impression (version comprise), modifiée par $changes,
     * validée par PRA02.
     *
     * @param array<string, string> $changes
     * @return array<string, mixed>
     */
    private function editInput(ClinicalImpression $impression, array $changes): array
    {
        $values = ShockRoomService::toInput($impression);

        return $changes + $values + [
            'version' => ShockRoomService::fingerprint($values),
            'idPractitioner' => 'PRA02',
            'password' => 'x',
        ];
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

    /** @return array<string, mixed> */
    private function nominalInput(): array
    {
        $input = $this->service()->emptyInput();
        $input['effectiveDateTime'] = '2026-10-14T14:00';
        $input['arrivalGrade'] = 'B';
        $input['traumaType'] = 'Occupant (VL/PL)';
        $input['traumaMechanism'] = 'Traumatisme fermé';
        $input['smurDurationMinutes'] = '45';
        $input['initialSystolicBp'] = '115';
        $input['glasgowScore'] = '15';
        $input['hemocue1'] = '11';
        $input['hemocue2'] = '13,2';
        $input['crystalloidsVolumeMl'] = '500';
        $input['description'] = 'Accident de la voie publique, conducteur.';
        $input['shockRoomDurationMinutes'] = '60';
        $input['efastResult'] = 'eFAST normale';
        $input[ShockRoomService::LESIONS]['abdominal'] = 'Pneumopéritoine ; perforation digestive';
        $input['summary'] = 'Laparotomie exploratrice en urgence.';
        $input['orientation'] = 'Bloc opératoire';
        $input['igs2Score'] = '32';
        $input['idPractitioner'] = 'PRA01';
        $input['password'] = 'secret';

        return $input;
    }

    private function episode(?DateTimeImmutable $discharge = null): EpisodeOfCare
    {
        return new EpisodeOfCare(1, 1, '2026-000101', new DateTimeImmutable('2026-10-10 08:15:00'), $discharge);
    }

    /** Service sur des DAO doublés ; séjour 1 en cours (admis le 10/10/2026) sauf $episode null passé exprès. */
    private function service(
        ?ClinicalImpressionDao $dao = null,
        ?AuditEventDao $audit = null,
        EpisodeOfCare|null|false $episode = false
    ): ShockRoomService {
        $episodes = $this->createStub(EpisodeOfCareDao::class);
        $episodes->method('findById')->willReturn($episode === false ? $this->episode() : $episode);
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
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $treatment): mixed => $treatment());

        return new ShockRoomService(
            $dao ?? $this->createStub(ClinicalImpressionDao::class),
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
            new DateTimeImmutable(self::NOW)
        );
    }
}

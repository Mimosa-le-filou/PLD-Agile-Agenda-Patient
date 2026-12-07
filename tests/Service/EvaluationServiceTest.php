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
use Aura\Domain\ClinicalObservation;
use Aura\Domain\EpisodeOfCare;
use Aura\Domain\Patient;
use Aura\Domain\Practitioner;
use Aura\Service\EvaluationRejected;
use Aura\Service\EvaluationService;
use Aura\Service\PatientRecordService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Évaluation médicale classique (sprint 2, UC1, champs de l'écran du service du 24/11/2026), sans base :
 * validate() est pure (horloge injectée) et createStandard() est testé avec des DAO doublés — refus 404 / 403 /
 * 422 sans aucune écriture, et création complète (évaluation, fiches renseignées seulement, compléments JSON, DER
 * calculée, trace AuditEvent au nom du médecin, dans la transaction).
 */
final class EvaluationServiceTest extends TestCase
{
    private const NOW = '2026-10-14 15:00:00';

    public function testNominalInputIsAccepted(): void
    {
        self::assertSame([], $this->service()->validate($this->nominalInput()));
    }

    public function testDateIsRequiredValidAndNotInTheFuture(): void
    {
        $service = $this->service();

        self::assertArrayHasKey(
            'effectiveDateTime',
            $service->validate(['effectiveDateTime' => ''] + $this->nominalInput()),
            'obligatoire'
        );
        self::assertArrayHasKey(
            'effectiveDateTime',
            $service->validate(['effectiveDateTime' => '2026-02-30T10:00'] + $this->nominalInput()),
            'date inexistante'
        );
        self::assertArrayHasKey(
            'effectiveDateTime',
            $service->validate(['effectiveDateTime' => '2026-10-14T16:00'] + $this->nominalInput()),
            'une heure dans le futur'
        );
        self::assertSame(
            [],
            $service->validate(['effectiveDateTime' => '2026-10-14T15:04'] + $this->nominalInput()),
            'quelques minutes d\'avance tolérées (horloge du poste)'
        );
    }

    public function testValueOutsideTheNormalizedListIsRejected(): void
    {
        $input = $this->nominalInput();
        $input['observations'][ClinicalObservation::CATEGORY_NEUROLOGICAL]['value'] = 'GCS15';

        $errors = $this->service()->validate($input);

        self::assertSame(['observations[NEUROLOGICAL][value]'], array_keys($errors), 'erreur sous le bon champ');
    }

    public function testAggressionFactorVentilationModeAndAuthorAreChecked(): void
    {
        $service = $this->service();

        self::assertArrayHasKey(
            'aggressionFactor',
            $service->validate(['aggressionFactor' => '0,8'] + $this->nominalInput()),
            'sous 1'
        );
        self::assertArrayHasKey(
            'aggressionFactor',
            $service->validate(['aggressionFactor' => '-1,3'] + $this->nominalInput()),
            'négatif'
        );
        self::assertArrayHasKey(
            'aggressionFactor',
            $service->validate(['aggressionFactor' => 'élevé'] + $this->nominalInput())
        );
        self::assertSame([], $service->validate(['aggressionFactor' => '1,30'] + $this->nominalInput()), 'virgule');
        self::assertArrayHasKey(
            'ventilationMode',
            $service->validate(['ventilationMode' => 'VNI'] + $this->nominalInput()),
            'VS/VC : liste blanche'
        );
        self::assertArrayHasKey(
            'initiallyCompletedBy',
            $service->validate(['initiallyCompletedBy' => '<script>'] + $this->nominalInput())
        );
    }

    public function testOtherInformationIsFreeTextOnlyAndSedationCanBeNone(): void
    {
        $input = $this->nominalInput();
        $input['observations'][ClinicalObservation::CATEGORY_SEDATION]['value'] = 'NONE';
        $input['observations'][ClinicalObservation::CATEGORY_CUTANEOUS]['note'] = 'Pansement au scarpa gauche';
        self::assertSame([], $this->service()->validate($input), 'sédation « Non » et note cutanéo-muqueuse');

        $input['observations'][ClinicalObservation::CATEGORY_BMR_SCREENING]['value'] = 'POSITIVE';
        self::assertArrayHasKey(
            'observations[BMR_SCREENING][value]',
            $this->service()->validate($input),
            'pas de liste pour les « Autres informations »'
        );
    }

    public function testAnEmptyEvaluationAndTooLongTextsAreRejected(): void
    {
        $service = $this->service();

        $errors = $service->validate($service->emptyInput());
        self::assertSame([EvaluationService::FORM_ERROR], array_keys($errors), 'heure seule : évaluation vide');

        $long = ['researchProtocols' => str_repeat('x', EvaluationService::RESEARCH_PROTOCOLS_MAX_LENGTH + 1)]
            + $this->nominalInput();
        self::assertArrayHasKey('researchProtocols', $service->validate($long), 'VARCHAR(255)');

        $input = $this->nominalInput();
        $input['observations'][ClinicalObservation::CATEGORY_ABDOMINAL]['interpretation'] = 'Rx ASP';
        self::assertArrayHasKey(
            'observations[ABDOMINAL][interpretation]',
            $service->validate($input),
            'pas d\'interprétation d\'examen pour ce système'
        );
    }

    public function testUnknownOrClosedEpisodeIsNotFoundAndNothingIsWritten(): void
    {
        foreach ([null, new DateTimeImmutable('2026-10-14 12:00:00')] as $discharge) {
            $dao = $this->createMock(ClinicalImpressionDao::class);
            $dao->expects(self::never())->method('insert');
            try {
                $this->service($dao, episode: $discharge === null ? null : $this->episode($discharge))
                    ->createStandard(1, $this->nominalInput());
                self::fail('Séjour inexistant ou clos : refus attendu.');
            } catch (EvaluationRejected $e) {
                self::assertSame(404, $e->status);
            }
        }
    }

    public function testPractitionerWithoutValidationRightIsForbidden(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->expects(self::never())->method('insert');

        try {
            $this->service($dao)->createStandard(1, ['idPractitioner' => 'PRA04'] + $this->nominalInput());
            self::fail('Un soignant (sans droit RG5) ne peut pas enregistrer une évaluation.');
        } catch (EvaluationRejected $e) {
            self::assertSame(403, $e->status);
        }
    }

    public function testUnknownInitialAuthorIsRefused(): void
    {
        try {
            $this->service()->createStandard(1, ['initiallyCompletedBy' => 'PRA99'] + $this->nominalInput());
            self::fail('Praticien inconnu : refus attendu.');
        } catch (EvaluationRejected $e) {
            self::assertSame(422, $e->status);
            self::assertSame(['initiallyCompletedBy'], array_keys($e->errors));
        }
    }

    public function testMissingAuthenticationAndDateBeforeAdmissionAreFieldErrors(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->expects(self::never())->method('insert');

        try {
            $this->service($dao)->createStandard(1, [
                'idPractitioner' => '',
                'password' => '   ',
                'effectiveDateTime' => '2026-10-09T08:00',
            ] + $this->nominalInput());
            self::fail('Saisie refusée attendue.');
        } catch (EvaluationRejected $e) {
            self::assertSame(422, $e->status);
            self::assertEqualsCanonicalizing(
                ['effectiveDateTime', 'idPractitioner', 'password'],
                array_keys($e->errors),
                'avant l\'admission du 10/10/2026, médecin et mot de passe manquants'
            );
        }
    }

    public function testStandardEvaluationIsSavedWithItsFilledObservationsAndTraced(): void
    {
        $saved = null;
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->expects(self::once())->method('insert')
            ->willReturnCallback(static function (ClinicalImpression $impression) use (&$saved): string {
                $saved = $impression;
                return '42';
            });
        $traced = null;
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->willReturnCallback(static function (AuditEvent $event) use (&$traced): int {
                $traced = $event;
                return 1;
            });

        $id = $this->service($dao, $audit)->createStandard(1, $this->nominalInput());

        self::assertSame('42', $id);
        self::assertInstanceOf(ClinicalImpression::class, $saved);
        self::assertSame(ClinicalImpression::KIND_STANDARD, $saved->getKind());
        self::assertSame('PRA01', $saved->getIdPractitioner(), 'médecin authentifié (factice)');
        self::assertEquals(new DateTimeImmutable('2026-10-14 14:00'), $saved->getEffectiveDateTime());
        self::assertSame(1.3, $saved->getAggressionFactor());
        // Harris et Benedict révisée, femme de 68 ans, 62,5 kg, 164 cm : 1 239,16 kcal/j × 1,3 = 1 611 kcal/j.
        self::assertSame(1611, $saved->getRestingEnergyExpenditure(), 'DER calculée, pas saisie');
        self::assertSame([
            'echocardiography' => 'FEVG 55 %',
            'ventilationMode' => 'VS',
            'initiallyCompletedBy' => 'PRA03',
            'mgAnamnesis' => 'Rupture AFS sur plaie radique',
        ], $saved->getDetails(), 'champs sans colonne propre dans details (JSON)');
        self::assertNull($saved->getOrientation(), 'pas d\'orientation dans l\'évaluation classique');
        self::assertSame(
            ['NEUROLOGICAL', 'CARDIOVASCULAR', 'CUTANEOUS'],
            array_map(static fn (ClinicalObservation $o): string => $o->getCategory(), $saved->getObservations()),
            'seuls les systèmes renseignés deviennent des fiches'
        );
        self::assertNull($saved->getObservations()[0]->getInterpretation(), 'champ vide : NULL');

        self::assertInstanceOf(AuditEvent::class, $traced);
        self::assertSame(AuditEvent::ENTITY_CLINICAL_IMPRESSION, $traced->getEntity());
        self::assertSame('42', $traced->getEntityId());
        self::assertSame(EvaluationService::AUDIT_FIELD_CREATED, $traced->getField());
        self::assertStringContainsString('Dr Claire Morel', $traced->getAuthor());
        self::assertStringContainsString('authentification factice', $traced->getAuthor());
        self::assertStringNotContainsString('secret', (string) $traced->getDetail(), 'mot de passe jamais tracé');
    }

    public function testPresentListsOnlyFilledSectionsWithListLabels(): void
    {
        $at = new DateTimeImmutable('2026-10-14 14:00');
        $view = EvaluationService::present(new ClinicalImpression(
            '7',
            1,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            $at,
            details: ['echocardiography' => 'FEVG 55 %', 'ventilationMode' => 'VS', 'mgSummary1' => 'Lambeau'],
            recordedAt: $at,
            observations: [new ClinicalObservation('1', '7', ClinicalObservation::CATEGORY_HEMODYNAMIC, $at, 'STABLE')]
        ), ['PRA01' => 'Dr Claire Morel']);

        self::assertSame('Dr Claire Morel', $view['practitioner']);
        self::assertSame('Hémodynamique stable', $view['headline'], 'libellé de la liste, pas le code');
        $respiratory = $view['sections'][3]['lines'] ?? [];
        self::assertSame('VS : ventilation spontanée', $respiratory[0]['value'] ?? null, 'VS/VC en tête');
        self::assertSame(
            ['Examen et évaluation', 'Cardiovasculaire', 'Hémodynamique', 'Respiratoire et pulmonaire', 'Conclusion'],
            array_column($view['sections'], 'title'),
            'ordre de l\'écran ; échocardiographie et VS/VC affichés même sans fiche de leur système'
        );
    }

    public function testToInputReproducesTheSavedEvaluationAndFingerprintDetectsEveryChange(): void
    {
        $impression = $this->savedImpression();
        $input = EvaluationService::toInput($impression);

        self::assertSame('2026-10-14T14:00', $input['effectiveDateTime']);
        self::assertSame('1,3', $input['aggressionFactor'], 'écrit à la française');
        self::assertSame('PRA03', $input['initiallyCompletedBy'], 'repris de details');
        self::assertSame('A', $input['observations']['NEUROLOGICAL']['value']);
        self::assertSame('', $input['observations']['HEMODYNAMIC']['note'], 'système non renseigné : vide');

        $version = EvaluationService::fingerprint($input);
        self::assertSame(64, strlen($version), 'SHA-256');
        self::assertSame(
            $version,
            EvaluationService::fingerprint(['aggressionFactor' => '1.30', 'idPractitioner' => 'PRA01'] + $input),
            '« 1.30 » vaut « 1,3 » ; l\'authentification ne fait pas partie de l\'empreinte'
        );
        $changed = $input;
        $changed['observations']['NEUROLOGICAL']['note'] = 'G14';
        self::assertNotSame($version, EvaluationService::fingerprint($changed), 'une note modifiée change la version');
    }

    public function testHistoryOfAnUnknownEpisodeIsNotFound(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->expects(self::never())->method('findActiveByEpisodeOfCare');

        try {
            $this->service($dao, null, null)->getHistoryByEpisode(999);
            self::fail('Séjour inexistant : 404 attendu.');
        } catch (EvaluationRejected $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testTrailGroupsEachSaveAndShowsWhoChangedWhatWithReadableValues(): void
    {
        $at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable('2026-10-15 ' . $time);
        $event = static fn (int $id, string $field, ?string $old, ?string $new, string $author, string $time) =>
            new AuditEvent($id, AuditEvent::ENTITY_CLINICAL_IMPRESSION, '9', $field, $old, $new, $author, $at($time));
        $doctor = 'Dr Paul Martin (médecin, authentification factice)';
        $creator = 'Dr Claire Morel (médecin, authentification factice)';

        // Du plus récent au plus ancien, comme AuditEventDao::findByEntities().
        $trail = EvaluationService::presentTrail([
            $event(4, 'observations[NEUROLOGICAL][value]', 'A', 'V', $doctor, '10:30:00'),
            $event(3, 'summary', 'Stable.', null, $doctor, '10:30:00'),
            $event(2, 'restingEnergyExpenditure', '1611', '1859', $creator, '09:00:00'),
            $event(1, EvaluationService::AUDIT_FIELD_CREATED, null, 'STANDARD', $creator, '08:00:00'),
        ], ['PRA01' => 'Dr Claire Morel']);

        self::assertSame(['Modification', 'Modification', 'Création'], array_column($trail, 'action'));
        self::assertSame('15/10/2026 à 10:30', $trail[0]['date']);
        self::assertSame('Dr Paul Martin', $trail[0]['author'], 'sans la mention de l\'authentification factice');
        self::assertSame([
            [
                'label' => 'Synthèse clinique à l\'admission', 'old' => 'Stable.', 'new' => null,
                'field' => 'summary', 'idAuditEvent' => 3, 'restorable' => true,
            ],
            [
                'label' => 'Neurologique (liste)', 'old' => 'A : éveillé (alert)', 'new' => 'V : répond à la voix',
                'field' => 'observations[NEUROLOGICAL][value]', 'idAuditEvent' => 4, 'restorable' => true,
            ],
        ], $trail[0]['changes'], 'un enregistrement = une entrée, champs dans l\'ordre d\'écriture');
        self::assertSame('1859 kcal/j', $trail[1]['changes'][0]['new']);
        self::assertFalse($trail[1]['changes'][0]['restorable'], 'la DER est recalculée, pas reprise');
        self::assertSame([], $trail[2]['changes']);
    }

    public function testFieldLabelsAreReadable(): void
    {
        self::assertSame('Synthèse clinique à l\'admission', EvaluationService::fieldLabel('summary'));
        self::assertSame('Neurologique (liste)', EvaluationService::fieldLabel('observations[NEUROLOGICAL][value]'));
        self::assertSame(
            'Cardiovasculaire (Interprétation de l\'ECG)',
            EvaluationService::fieldLabel('observations[CARDIOVASCULAR][interpretation]')
        );
    }

    public function testUpdateWritesOnlyChangedFieldsAndTracesEachOneWithOldAndNewValues(): void
    {
        $current = $this->savedImpression();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($current);
        $dao->method('findForUpdate')->willReturn($current);
        $updated = null;
        $dao->expects(self::once())->method('update')
            ->willReturnCallback(static function (
                ClinicalImpression $new,
                ClinicalImpression $expected
            ) use (
                &$updated,
                $current
            ): bool {
                self::assertSame($current, $expected, 'clause optimiste : valeurs lues');
                $updated = $new;
                return true;
            });
        $dao->expects(self::once())->method('updateObservation')
            ->with(
                self::callback(static fn (ClinicalObservation $o): bool => $o->getIdClinicalObservation() === '1'
                    && $o->getValueCodeableConcept() === 'V'),
                $current->getObservations()[0]
            )
            ->willReturn(true);
        $dao->expects(self::once())->method('softDeleteObservation')->with($current->getObservations()[1])
            ->willReturn(true);
        $dao->expects(self::once())->method('insertObservation')
            ->with(self::callback(static fn (ClinicalObservation $o): bool => $o->getCategory() === 'HEMODYNAMIC'), '9')
            ->willReturn('3');
        $events = [];
        $audit = $this->createMock(AuditEventDao::class);
        $audit->method('insert')->willReturnCallback(static function (AuditEvent $event) use (&$events): int {
            $events[] = $event;
            return count($events);
        });

        $input = EvaluationService::toInput($current);
        $input['version'] = EvaluationService::fingerprint($input);
        $input['summary'] = 'Amélioration.';
        $input['aggressionFactor'] = '1,5';
        $input['observations']['NEUROLOGICAL']['value'] = 'V';
        $input['observations']['CARDIOVASCULAR'] = ['value' => '', 'note' => '', 'interpretation' => ''];
        $input['observations']['HEMODYNAMIC']['note'] = 'Scanner tardif : pas de saignement actif';
        $input += ['idPractitioner' => 'PRA02', 'password' => 'x'];

        $result = $this->service($dao, $audit)->updateStandard('9', $input);

        self::assertSame(['idEpisodeOfCare' => 1, 'changes' => 6], $result, 'six champs saisis (la DER est déduite)');
        self::assertInstanceOf(ClinicalImpression::class, $updated);
        self::assertSame('9', $updated->getIdClinicalImpression());
        self::assertSame('PRA01', $updated->getIdPractitioner(), 'l\'auteur de l\'évaluation ne change pas');
        self::assertSame(1859, $updated->getRestingEnergyExpenditure(), 'DER recalculée : 1 239,16 × 1,5');
        $traces = [];
        foreach ($events as $event) {
            $traces[$event->getField()] = [$event->getOldValue(), $event->getNewValue()];
            self::assertSame('9', $event->getEntityId());
            self::assertStringStartsWith('Dr Paul Martin', $event->getAuthor(), 'médecin qui modifie');
        }
        self::assertSame([
            'aggressionFactor' => ['1,3', '1,5'],
            'summary' => ['Stable.', 'Amélioration.'],
            'observations[NEUROLOGICAL][value]' => ['A', 'V'],
            'observations[CARDIOVASCULAR][value]' => ['SINUS', null],
            'observations[CARDIOVASCULAR][interpretation]' => ['Sinusal', null],
            'observations[HEMODYNAMIC][note]' => [null, 'Scanner tardif : pas de saignement actif'],
            'restingEnergyExpenditure' => ['1611', '1859'],
        ], $traces, 'une trace par champ modifié, oldValue → newValue');
    }

    public function testUpdateOfAnEvaluationChangedMeanwhileIsAConflictWithoutAnyWrite(): void
    {
        $current = $this->savedImpression();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($current);
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::never())->method('update');
        $dao->expects(self::never())->method('updateObservation');
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::never())->method('insert');

        $displayed = EvaluationService::toInput($current);
        $displayed['summary'] = 'Version lue par le médecin avant la modification d\'un collègue.';
        $input = ['version' => EvaluationService::fingerprint($displayed), 'summary' => 'Ma correction']
            + $displayed + ['idPractitioner' => 'PRA01', 'password' => 'x'];

        try {
            $this->service($dao, $audit)->updateStandard('9', $input);
            self::fail('Conflit attendu.');
        } catch (EvaluationRejected $e) {
            self::assertSame(409, $e->status);
            self::assertSame(EvaluationService::CONFLICT_MESSAGE, $e->errors[EvaluationService::FORM_ERROR]);
        }
    }

    public function testUpdateIsRefusedWhenNothingChangesOrTheRequestIsNotAllowed(): void
    {
        $current = $this->savedImpression();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturnCallback(static fn (string $id) => $id === '9' ? $current : null);
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::never())->method('update');
        $service = $this->service($dao);
        $input = EvaluationService::toInput($current);
        $input += ['version' => EvaluationService::fingerprint($input), 'idPractitioner' => 'PRA01', 'password' => 'x'];

        $cases = [
            'aucune modification' => ['9', $input, 422],
            'version absente' => ['9', ['version' => ''] + $input, 422],
            'soignant (RG5)' => ['9', ['idPractitioner' => 'PRA04'] + $input, 403],
            'évaluation inconnue ou supprimée' => ['404', $input, 404],
        ];
        foreach ($cases as $case => [$id, $data, $status]) {
            try {
                $service->updateStandard($id, $data);
                self::fail($case . ' : refus attendu.');
            } catch (EvaluationRejected $e) {
                self::assertSame($status, $e->status, $case);
            }
        }
    }

    public function testSoftDeleteMarksTheEvaluationRemovedAndTracesTheCancellation(): void
    {
        $current = $this->savedImpression();
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturn($current);
        $dao->method('findForUpdate')->willReturn($current);
        $dao->expects(self::once())->method('softDelete')->with('9')->willReturn(true);
        $traced = null;
        $audit = $this->createMock(AuditEventDao::class);
        $audit->expects(self::once())->method('insert')
            ->willReturnCallback(static function (AuditEvent $event) use (&$traced): int {
                $traced = $event;
                return 1;
            });

        $result = $this->service($dao, $audit)->softDelete(
            '9',
            ['idPractitioner' => 'PRA02', 'password' => 'x', 'reason' => 'mauvais dossier']
        );

        self::assertSame(
            ['idEpisodeOfCare' => 1, 'effectiveDateTime' => '14/10/2026 14:00', 'observations' => 2],
            $result
        );
        self::assertInstanceOf(AuditEvent::class, $traced);
        self::assertSame(EvaluationService::AUDIT_FIELD_REMOVED, $traced->getField());
        self::assertSame('9', $traced->getEntityId());
        self::assertStringStartsWith('Dr Paul Martin', $traced->getAuthor());
        self::assertStringContainsString('RG10', (string) $traced->getDetail());
        self::assertStringContainsString('motif : mauvais dossier', (string) $traced->getDetail());
    }

    public function testSoftDeleteIsRefusedWithoutADoctorOrForAMissingEvaluation(): void
    {
        $dao = $this->createMock(ClinicalImpressionDao::class);
        $dao->method('findById')->willReturnCallback(fn (string $id) => $id === '9' ? $this->savedImpression() : null);
        $dao->expects(self::never())->method('softDelete');
        $service = $this->service($dao);

        $cases = [
            'soignant (RG5)' => ['9', ['idPractitioner' => 'PRA04', 'password' => 'x'], 403, []],
            'médecin et mot de passe manquants' => ['9', ['idPractitioner' => '', 'password' => ''], 422,
                ['idPractitioner', 'password']],
            'déjà supprimée' => ['8', ['idPractitioner' => 'PRA01', 'password' => 'x'], 404, ['form']],
        ];
        foreach ($cases as $case => [$id, $input, $status, $fields]) {
            try {
                $service->softDelete($id, $input);
                self::fail($case . ' : refus attendu.');
            } catch (EvaluationRejected $e) {
                self::assertSame($status, $e->status, $case);
                if ($fields !== []) {
                    self::assertEqualsCanonicalizing($fields, array_keys($e->errors), $case);
                }
            }
        }
    }

    /** Évaluation 9 enregistrée sur le séjour 1 : neurologique « A », cardiovasculaire « SINUS » avec ECG. */
    private function savedImpression(): ClinicalImpression
    {
        $at = new DateTimeImmutable('2026-10-14 14:00');

        return new ClinicalImpression(
            '9',
            1,
            'PRA01',
            ClinicalImpression::KIND_STANDARD,
            $at,
            description: 'Patient conscient.',
            aggressionFactor: 1.3,
            restingEnergyExpenditure: 1611,
            summary: 'Stable.',
            details: ['initiallyCompletedBy' => 'PRA03'],
            recordedAt: $at,
            observations: [
                new ClinicalObservation('1', '9', ClinicalObservation::CATEGORY_NEUROLOGICAL, $at, 'A', 'G15'),
                new ClinicalObservation(
                    '2',
                    '9',
                    ClinicalObservation::CATEGORY_CARDIOVASCULAR,
                    $at,
                    'SINUS',
                    null,
                    'Sinusal'
                ),
            ]
        );
    }

    /** Saisie complète et valide, telle que la lit EvaluationController::readInput(). */
    private function nominalInput(): array
    {
        $input = $this->service()->emptyInput();
        $input['effectiveDateTime'] = '2026-10-14T14:00';
        $input['description'] = 'Patient conscient, coopérant.';
        $input['initiallyCompletedBy'] = 'PRA03';
        $input['aggressionFactor'] = '1.3';
        $input['echocardiography'] = 'FEVG 55 %';
        $input['ventilationMode'] = 'VS';
        $input['observations'][ClinicalObservation::CATEGORY_CUTANEOUS] = [
            'value' => '', 'note' => 'Pansement et packing au scarpa gauche', 'interpretation' => '',
        ];
        $input['observations'][ClinicalObservation::CATEGORY_NEUROLOGICAL] = [
            'value' => 'A', 'note' => 'G15, pupilles symétriques', 'interpretation' => '',
        ];
        $input['observations'][ClinicalObservation::CATEGORY_CARDIOVASCULAR] = [
            'value' => 'SINUS', 'note' => '', 'interpretation' => 'Sinusal régulier, 70 bpm',
        ];
        $input['summary'] = 'Stable.';
        $input['mgAnamnesis'] = 'Rupture AFS sur plaie radique';
        $input['idPractitioner'] = 'PRA01';
        $input['password'] = 'secret';

        return $input;
    }

    private function episode(?DateTimeImmutable $discharge = null): EpisodeOfCare
    {
        return new EpisodeOfCare(
            1,
            1,
            '2026-000101',
            new DateTimeImmutable('2026-10-10 08:15:00'),
            $discharge,
            weight: 62.5,
            height: 164.0
        );
    }

    /** Service sur des DAO doublés ; séjour 1 en cours (admis le 10/10/2026) sauf $episode null passé exprès. */
    private function service(
        ?ClinicalImpressionDao $dao = null,
        ?AuditEventDao $audit = null,
        EpisodeOfCare|null|false $episode = false
    ): EvaluationService {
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
        $references->method('practitioners')->willReturn([
            'PRA01' => new Practitioner('PRA01', 'Morel', 'Claire', 'Médecin réanimateur', true),
            'PRA03' => new Practitioner('PRA03', 'Girard', 'Thomas', 'Interne', false),
        ]);
        $references->method('healthcareServices')->willReturn([]);
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $treatment): mixed => $treatment());

        return new EvaluationService(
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

<?php

declare(strict_types=1);

namespace Aura\Service;

use Aura\Dao\AuditEventDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\EpisodeDiagnosisDao;
use Aura\Dao\PathologyDao;
use Aura\Dao\PlanDefinitionDao;
use Aura\Dao\ReferenceDataDao;
use Aura\Dao\Transaction;
use Aura\Domain\AuditEvent;
use Aura\Domain\EpisodeDiagnosis;
use Aura\Domain\Pathology;
use Aura\Domain\PlanDefinition;
use DateTimeImmutable;
use PDOException;

/**
 * Diagnostics du séjour (US-07, HL7 FHIR Encounter.diagnosis / Condition ; table EpisodeDiagnosis) et protocoles
 * de soins qu'ils suggèrent (PlanDefinition). Retour PO du 02/12/2026 : « diagnostic après une évaluation, relié
 * à une pathologie, pour guider le diagnostic et la prescription ».
 *
 * Règles :
 *  - un diagnostic rattache une pathologie du référentiel (Pathology) à un séjour EN COURS (404 sinon), et
 *    éventuellement à l'évaluation active du séjour qui l'a fait poser (422 si elle n'est pas de ce séjour) ;
 *  - une pathologie n'a qu'un diagnostic actif par séjour (uq_episodediagnosis_pathology) : un doublon est refusé
 *    en 409 avant toute écriture, la contrainte reste le dernier rempart (erreur 1062 rendue en 409) ;
 *  - statuts PROVISIONAL / CONFIRMED / RESOLVED / REFUTED (EpisodeDiagnosis::STATUSES), changements limités à
 *    EpisodeDiagnosis::TRANSITIONS (422 sinon) ; chaque changement est tracé (oldValue → newValue) ;
 *  - retrait : suppression logique (RG10, removedAt = maintenant, aucun DELETE), tracée ; la pathologie peut de
 *    nouveau être diagnostiquée. Le diagnostic retiré reste visible dans le dossier avec son suivi ;
 *  - AUTHENTIFICATION FACTICE comme les évaluations : médecin de la liste habilitée (RG5, 403 sinon), mot de passe
 *    exigé mais non vérifié ; chaque écriture et sa trace AuditEvent sont dans une seule transaction ;
 *  - protocoles suggérés (getSuggestedPlanDefinitions()) : protocoles actifs des pathologies dont le diagnostic
 *    est provisoire ou confirmé (une pathologie résolue ou écartée ne guide plus la prescription).
 */
class DiagnosisService
{
    /** Clé d'erreur hors champ (même convention que les évaluations). */
    public const FORM_ERROR = EvaluationService::FORM_ERROR;

    /** Longueur maximale de la note d'un diagnostic (colonne TEXT). */
    public const NOTE_MAX_LENGTH = 1000;

    /** Longueur du motif facultatif de retrait (repris dans AuditEvent.detail, VARCHAR(200)). */
    public const REASON_MAX_LENGTH = EvaluationService::REASON_MAX_LENGTH;

    /** Pseudo-champs des traces AuditEvent. */
    public const AUDIT_FIELD_CREATED = 'creation';
    public const AUDIT_FIELD_STATUS = 'status';
    public const AUDIT_FIELD_REMOVED = 'suppression';

    /** Statuts proposés à la création : un diagnostic se pose évoqué ou établi. */
    public const INITIAL_STATUSES = [EpisodeDiagnosis::STATUS_PROVISIONAL, EpisodeDiagnosis::STATUS_CONFIRMED];

    public const AUTH_ERROR_FORBIDDEN = 'Seul un médecin habilité peut poser, modifier ou retirer un diagnostic.';

    public function __construct(
        private EpisodeDiagnosisDao $episodeDiagnosisDao,
        private PathologyDao $pathologyDao,
        private PlanDefinitionDao $planDefinitionDao,
        private ClinicalImpressionDao $clinicalImpressionDao,
        private AuditEventDao $auditEventDao,
        private Transaction $transaction,
        private PatientRecordService $patientRecordService,
        private ReferenceDataDao $referenceDataDao,
        private DateTimeImmutable $now = new DateTimeImmutable()
    ) {
    }

    /**
     * Pose un diagnostic sur un séjour en cours et le trace ; renvoie son identifiant.
     *
     * @param array<string, mixed> $input idPathology, status (INITIAL_STATUSES, provisoire par défaut), note,
     *                                    idClinicalImpression (facultatif), idPractitioner, password
     * @throws EvaluationRejected 404 séjour inexistant ou clos ; 403 praticien non habilité ; 409 pathologie déjà
     *                            diagnostiquée (diagnostic actif) ; 422 saisie invalide. Rien n'est écrit.
     */
    public function create(int $idEpisodeOfCare, array $input): string
    {
        $record = $this->patientRecordService->record($idEpisodeOfCare);
        if ($record === null) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare)],
                EvaluationRejected::NOT_FOUND
            );
        }
        if (!$record['episodeOfCare']['ongoing']) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => 'Ce séjour est clos : on ne peut plus y poser de diagnostic.'],
                EvaluationRejected::NOT_FOUND
            );
        }
        $idPractitioner = $this->authenticatedDoctor($input);

        $errors = [];
        $idPathology = self::text($input, 'idPathology');
        $pathology = $idPathology === '' ? null : $this->pathologyDao->findById($idPathology);
        if ($pathology === null) {
            $errors['idPathology'] = $idPathology === ''
                ? 'Choisissez la pathologie diagnostiquée.'
                : 'Pathologie inconnue du référentiel.';
        }
        $status = self::text($input, 'status') ?: EpisodeDiagnosis::STATUS_PROVISIONAL;
        if (!in_array($status, self::INITIAL_STATUSES, true)) {
            $errors['status'] = 'Un diagnostic se pose provisoire ou confirmé.';
        }
        $note = self::text($input, 'note');
        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            $errors['note'] = sprintf('%d caractères au plus.', self::NOTE_MAX_LENGTH);
        }
        $idClinicalImpression = self::text($input, 'idClinicalImpression');
        $evaluation = null;
        if ($idClinicalImpression !== '') {
            $evaluation = $this->clinicalImpressionDao->findById($idClinicalImpression);
            if ($evaluation === null || $evaluation->getIdEpisodeOfCare() !== $idEpisodeOfCare) {
                $errors['idClinicalImpression'] = 'Évaluation inconnue, supprimée ou d\'un autre séjour.';
            }
        }
        $errors += $this->authErrors($input, $idPractitioner, 'Choisissez le médecin qui pose le diagnostic.');
        if ($errors !== [] || $pathology === null) {
            throw new EvaluationRejected($errors);
        }
        $this->ensureNoActiveDuplicate($idEpisodeOfCare, $pathology);

        [$clinical, $verification] = EpisodeDiagnosis::columnsFor($status);
        $diagnosis = new EpisodeDiagnosis(
            idEpisodeDiagnosis: null,
            idEpisodeOfCare: $idEpisodeOfCare,
            idPathology: $pathology->getIdPathology(),
            recordedDate: $this->now,
            clinicalStatus: $clinical,
            verificationStatus: $verification,
            idClinicalImpression: $idClinicalImpression === '' ? null : $idClinicalImpression,
            note: $note === '' ? null : $note
        );
        $author = $this->authorLabel($idPractitioner);
        $origin = $evaluation === null
            ? ''
            : sprintf(
                ', posé lors %s du %s',
                $evaluation->isShockRoom() ? 'du bilan de déchocage' : 'de l\'évaluation',
                $evaluation->getEffectiveDateTime()->format('d/m/Y H:i')
            );

        try {
            return $this->transaction->run(function () use ($diagnosis, $pathology, $status, $author, $origin): string {
                $id = $this->episodeDiagnosisDao->insert($diagnosis);
                $this->auditEventDao->insert(new AuditEvent(
                    idAuditEvent: null,
                    entity: AuditEvent::ENTITY_EPISODE_DIAGNOSIS,
                    entityId: $id,
                    field: self::AUDIT_FIELD_CREATED,
                    oldValue: null,
                    newValue: $status,
                    author: $author,
                    detail: mb_substr(sprintf(
                        'Diagnostic « %s » %s, séjour %d%s',
                        $pathology->getLabel(),
                        mb_strtolower(EpisodeDiagnosis::STATUSES[$status]),
                        $diagnosis->getIdEpisodeOfCare(),
                        $origin
                    ), 0, 200)
                ));

                return $id;
            });
        } catch (PDOException $e) {
            // Deux médecins posent le même diagnostic au même moment : la contrainte refuse le second (1062).
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw self::duplicate($pathology, null);
            }
            throw $e;
        }
    }

    /**
     * Change le statut d'un diagnostic actif (EpisodeDiagnosis::TRANSITIONS) et le trace (ancien → nouveau).
     *
     * @param array<string, mixed> $input status, idPractitioner, password
     * @return array{idEpisodeOfCare: int, status: string}
     * @throws EvaluationRejected 404 diagnostic inexistant ou retiré ; 403 praticien non habilité ; 422 statut
     *                            inconnu, identique ou changement non admis. Rien n'est écrit.
     */
    public function changeStatus(string $idEpisodeDiagnosis, array $input): array
    {
        if ($this->episodeDiagnosisDao->findById($idEpisodeDiagnosis) === null) {
            throw self::notFound($idEpisodeDiagnosis);
        }
        $idPractitioner = $this->authenticatedDoctor($input);
        $status = self::text($input, 'status');
        $errors = isset(EpisodeDiagnosis::STATUSES[$status]) ? [] : ['status' => 'Choisissez le nouveau statut.'];
        $errors += $this->authErrors($input, $idPractitioner, 'Choisissez le médecin qui modifie le diagnostic.');
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use ($idEpisodeDiagnosis, $status, $author): array {
            $current = $this->episodeDiagnosisDao->findForUpdate($idEpisodeDiagnosis);
            if ($current === null) {
                throw self::notFound($idEpisodeDiagnosis);
            }
            $old = $current->getStatus();
            if ($old === $status) {
                throw new EvaluationRejected(['status' => sprintf(
                    'Le diagnostic est déjà « %s ».',
                    EpisodeDiagnosis::STATUSES[$status]
                )]);
            }
            if (!in_array($status, EpisodeDiagnosis::TRANSITIONS[$old], true)) {
                throw new EvaluationRejected(['status' => sprintf(
                    'Un diagnostic « %s » ne peut pas passer à « %s » (possible : %s).',
                    EpisodeDiagnosis::STATUSES[$old],
                    EpisodeDiagnosis::STATUSES[$status],
                    implode(', ', array_map(
                        static fn (string $s): string => EpisodeDiagnosis::STATUSES[$s],
                        EpisodeDiagnosis::TRANSITIONS[$old]
                    ))
                )]);
            }
            [$clinical, $verification] = EpisodeDiagnosis::columnsFor($status);
            $note = $current->getNote();
            if (!$this->episodeDiagnosisDao->updateStatus($idEpisodeDiagnosis, $clinical, $verification, $note)) {
                throw self::notFound($idEpisodeDiagnosis);
            }
            $pathology = $this->pathologyDao->findById($current->getIdPathology());
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_EPISODE_DIAGNOSIS,
                entityId: $idEpisodeDiagnosis,
                field: self::AUDIT_FIELD_STATUS,
                oldValue: $old,
                newValue: $status,
                author: $author,
                detail: mb_substr(sprintf(
                    'Diagnostic « %s » : %s → %s',
                    $pathology?->getLabel() ?? $current->getIdPathology(),
                    EpisodeDiagnosis::STATUSES[$old],
                    EpisodeDiagnosis::STATUSES[$status]
                ), 0, 200)
            ));

            return ['idEpisodeOfCare' => $current->getIdEpisodeOfCare(), 'status' => $status];
        });
    }

    /**
     * Retire un diagnostic posé par erreur (suppression logique RG10, aucun DELETE) et trace le retrait (motif
     * facultatif). La pathologie peut ensuite être diagnostiquée de nouveau.
     *
     * @param array<string, mixed> $input idPractitioner, password, reason (facultatif)
     * @return array{idEpisodeOfCare: int}
     * @throws EvaluationRejected 404 diagnostic inexistant ou déjà retiré ; 403 praticien non habilité ; 422
     *                            médecin, mot de passe ou motif invalide. Rien n'est écrit.
     */
    public function softDelete(string $idEpisodeDiagnosis, array $input): array
    {
        if ($this->episodeDiagnosisDao->findById($idEpisodeDiagnosis) === null) {
            throw self::notFound($idEpisodeDiagnosis);
        }
        $idPractitioner = $this->authenticatedDoctor($input);
        $errors = $this->authErrors($input, $idPractitioner, 'Choisissez le médecin qui retire le diagnostic.');
        $reason = self::text($input, 'reason');
        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            $errors['reason'] = sprintf('Motif : %d caractères au plus.', self::REASON_MAX_LENGTH);
        }
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use ($idEpisodeDiagnosis, $reason, $author): array {
            $current = $this->episodeDiagnosisDao->findForUpdate($idEpisodeDiagnosis);
            if ($current === null || !$this->episodeDiagnosisDao->softDelete($idEpisodeDiagnosis)) {
                throw self::notFound($idEpisodeDiagnosis);
            }
            $pathology = $this->pathologyDao->findById($current->getIdPathology());
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_EPISODE_DIAGNOSIS,
                entityId: $idEpisodeDiagnosis,
                field: self::AUDIT_FIELD_REMOVED,
                oldValue: $current->getStatus(),
                newValue: null,
                author: $author,
                detail: mb_substr(sprintf(
                    'Retrait (RG10) du diagnostic « %s »%s',
                    $pathology?->getLabel() ?? $current->getIdPathology(),
                    $reason === '' ? '' : ' ; motif : ' . $reason
                ), 0, 200)
            ));

            return ['idEpisodeOfCare' => $current->getIdEpisodeOfCare()];
        });
    }

    /**
     * Protocoles de soins suggérés pour le séjour (module de prescription, CarePlan) : protocoles actifs des
     * pathologies dont le diagnostic actif est provisoire ou confirmé, par pathologie puis par titre.
     *
     * @return list<array{idPlanDefinition: string, title: string, pathology: string, status: string,
     *                    statusLabel: string}>
     */
    public function getSuggestedPlanDefinitions(string $idEpisodeOfCare): array
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $idEpisodeOfCare) !== 1) {
            return [];
        }
        $statusByPathology = [];
        foreach ($this->episodeDiagnosisDao->findByEpisodeOfCare((int) $idEpisodeOfCare) as $diagnosis) {
            if (in_array($diagnosis->getStatus(), EpisodeDiagnosis::GUIDING_STATUSES, true)) {
                $statusByPathology[$diagnosis->getIdPathology()] = $diagnosis->getStatus();
            }
        }

        return array_map(
            static fn (PlanDefinition $plan): array => [
                'idPlanDefinition' => $plan->getIdPlanDefinition(),
                'title' => $plan->getTitle(),
                'pathology' => (string) $plan->getPathology(),
                'status' => $statusByPathology[(string) $plan->getIdPathology()],
                'statusLabel' => EpisodeDiagnosis::STATUSES[$statusByPathology[(string) $plan->getIdPathology()]],
            ],
            $this->planDefinitionDao->findActiveByPathologies(array_map('strval', array_keys($statusByPathology)))
        );
    }

    /**
     * Vue-modèle du bloc « Diagnostics du séjour » du dossier : diagnostics actifs (du plus récent au plus ancien)
     * et retirés, chacun avec son statut, ses changements possibles, l'évaluation d'origine et son suivi
     * (AuditEvent) ; pathologies proposées (sans celles déjà diagnostiquées) ; médecins habilités ; protocoles
     * suggérés.
     *
     * @param array<string, string> $evaluationLabels idClinicalImpression => libellé de l'évaluation (« Bilan de
     *        déchocage du 14/10/2026 - 14:00 »), pour l'origine d'un diagnostic
     * @return array<string, mixed>
     */
    public function forEpisode(int $idEpisodeOfCare, array $evaluationLabels = []): array
    {
        $pathologies = [];
        foreach ($this->pathologyDao->findAll() as $pathology) {
            $pathologies[$pathology->getIdPathology()] = $pathology->getLabel();
        }
        $active = $this->episodeDiagnosisDao->findByEpisodeOfCare($idEpisodeOfCare);
        $removed = $this->episodeDiagnosisDao->findRemovedByEpisodeOfCare($idEpisodeOfCare);
        $events = $this->auditEventDao->findByEntities(
            AuditEvent::ENTITY_EPISODE_DIAGNOSIS,
            array_map(
                static fn (EpisodeDiagnosis $d): string => (string) $d->getIdEpisodeDiagnosis(),
                [...$active, ...$removed]
            )
        );
        $present = static function (EpisodeDiagnosis $d) use ($pathologies, $events, $evaluationLabels): array {
            $id = (string) $d->getIdEpisodeDiagnosis();
            $status = $d->getStatus();
            $trail = array_map(
                static fn (AuditEvent $e): array => [
                    'date' => $e->getRecordedAt()?->format('d/m/Y à H:i') ?? '',
                    'author' => self::authorName($e->getAuthor()),
                    'action' => match ($e->getField()) {
                        self::AUDIT_FIELD_CREATED => 'Diagnostic posé',
                        self::AUDIT_FIELD_STATUS => 'Changement de statut',
                        self::AUDIT_FIELD_REMOVED => 'Retrait',
                        default => 'Modification',
                    },
                    'detail' => $e->getDetail(),
                ],
                $events[$id] ?? []
            );
            $idImpression = $d->getIdClinicalImpression();

            return [
                'id' => $id,
                'idPathology' => $d->getIdPathology(),
                'pathology' => $pathologies[$d->getIdPathology()] ?? $d->getIdPathology(),
                'status' => $status,
                'statusLabel' => EpisodeDiagnosis::STATUSES[$status],
                'transitions' => array_intersect_key(
                    EpisodeDiagnosis::STATUSES,
                    array_flip(EpisodeDiagnosis::TRANSITIONS[$status])
                ),
                'note' => $d->getNote(),
                'recordedDate' => $d->getRecordedDate()->format('d/m/Y à H:i'),
                'idClinicalImpression' => $idImpression,
                'evaluation' => $idImpression === null
                    ? null
                    : ($evaluationLabels[$idImpression] ?? 'Évaluation supprimée'),
                'removedAt' => $d->getRemovedAt()?->format('d/m/Y à H:i'),
                'trail' => $trail,
            ];
        };

        $taken = array_map(static fn (EpisodeDiagnosis $d): string => $d->getIdPathology(), $active);

        return [
            'diagnoses' => array_map($present, $active),
            'removedDiagnoses' => array_map($present, $removed),
            'pathologies' => array_diff_key($pathologies, array_flip($taken)),
            'statuses' => array_intersect_key(EpisodeDiagnosis::STATUSES, array_flip(self::INITIAL_STATUSES)),
            'doctors' => $this->referenceDataDao->doctors(),
            'suggestedProtocols' => $this->getSuggestedPlanDefinitions((string) $idEpisodeOfCare),
        ];
    }

    /**
     * Refus 409 si la pathologie a déjà un diagnostic actif sur le séjour (quel que soit son statut).
     *
     * @throws EvaluationRejected
     */
    private function ensureNoActiveDuplicate(int $idEpisodeOfCare, Pathology $pathology): void
    {
        foreach ($this->episodeDiagnosisDao->findByEpisodeOfCare($idEpisodeOfCare) as $diagnosis) {
            if ($diagnosis->getIdPathology() === $pathology->getIdPathology()) {
                throw self::duplicate($pathology, $diagnosis);
            }
        }
    }

    private static function duplicate(Pathology $pathology, ?EpisodeDiagnosis $existing): EvaluationRejected
    {
        return new EvaluationRejected(
            ['idPathology' => sprintf(
                'La pathologie « %s » a déjà un diagnostic actif sur ce séjour%s : changez son statut plutôt '
                . 'que d\'en poser un second.',
                $pathology->getLabel(),
                $existing === null ? '' : ' (' . mb_strtolower(EpisodeDiagnosis::STATUSES[$existing->getStatus()]) . ')'
            )],
            EvaluationRejected::CONFLICT
        );
    }

    /**
     * Médecin choisi dans la fenêtre d'authentification factice ('' si aucun) ; refus 403 hors liste (RG5).
     *
     * @param array<string, mixed> $input
     * @throws EvaluationRejected
     */
    private function authenticatedDoctor(array $input): string
    {
        $idPractitioner = self::text($input, 'idPractitioner');
        if ($idPractitioner !== '' && !isset($this->referenceDataDao->doctors()[$idPractitioner])) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => self::AUTH_ERROR_FORBIDDEN],
                EvaluationRejected::FORBIDDEN
            );
        }

        return $idPractitioner;
    }

    /**
     * Médecin et mot de passe de l'authentification factice renseignés.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private function authErrors(array $input, string $idPractitioner, string $practitionerMessage): array
    {
        $errors = [];
        if ($idPractitioner === '') {
            $errors['idPractitioner'] = $practitionerMessage;
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = EvaluationService::AUTH_ERROR_PASSWORD;
        }

        return $errors;
    }

    /** Auteur des traces AuditEvent : « Dr Prénom Nom (médecin, authentification factice) ». */
    private function authorLabel(string $idPractitioner): string
    {
        return mb_substr(
            ($this->referenceDataDao->doctors()[$idPractitioner] ?? $idPractitioner)
                . ' (médecin, authentification factice)',
            0,
            100
        );
    }

    /** Nom affiché d'un auteur de trace, sans la mention « (médecin, authentification factice) ». */
    private static function authorName(string $author): string
    {
        return preg_replace('/ \((?:médecin, )?authentification factice\)$/u', '', $author) ?? $author;
    }

    private static function notFound(string $idEpisodeDiagnosis): EvaluationRejected
    {
        return new EvaluationRejected(
            [self::FORM_ERROR => sprintf(
                'Aucun diagnostic actif ne porte l\'identifiant « %s » : il n\'existe pas ou a été retiré.',
                $idEpisodeDiagnosis
            )],
            EvaluationRejected::NOT_FOUND
        );
    }

    /** @param array<string, mixed> $input */
    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }
}

<?php

declare(strict_types=1);

namespace Aura\Service;

use Aura\Dao\AuditEventDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\ReferenceDataDao;
use Aura\Dao\Transaction;
use Aura\Domain\AuditEvent;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalImpressionNote;
use Aura\Domain\ClinicalObservation;
use Aura\Domain\ClinicalScales;
use DateTimeImmutable;

/**
 * Évaluations médicales d'un séjour : création (UC1, US-02), historique du dossier (UC3, US-03), modification
 * (UC4, US-05) et suppression logique (UC5, US-06) d'une évaluation médicale classique par systèmes.
 *
 * Règles :
 *  - validate() est pure (horloge injectée, aucune lecture en base) : champs obligatoires, valeurs des listes
 *    blanches de ClinicalScales, bornes du DER, longueurs des colonnes. Une erreur par champ, indexée par le nom
 *    du champ du formulaire (public/js/form.js l'affiche sous le champ) ;
 *  - le séjour doit exister et être en cours (E1, 404) ; l'évaluation ne peut pas précéder l'admission ;
 *  - AUTHENTIFICATION FACTICE, comme les parties du dossier (RecordSectionService) et les prescriptions : le
 *    médecin choisit son nom dans la liste des praticiens habilités (RG5) et saisit un mot de passe exigé mais
 *    NON vérifié ; un praticien hors liste est refusé (E2, 403) ;
 *  - tout ou rien : l'évaluation, ses fiches de suivi et la trace AuditEvent sont écrites dans une seule
 *    transaction (Transaction::run(), ids MAX + 1 FOR UPDATE dans les DAO) ; au moindre refus, rien n'est écrit ;
 *  - modification (UC4) : concurrence optimiste. Le formulaire porte l'empreinte (version) des valeurs affichées ;
 *    à l'enregistrement, l'évaluation est relue verrouillée (FOR UPDATE) et son empreinte recalculée : si elle a
 *    changé, un autre praticien l'a modifiée entre-temps (409, rien n'est écrit). Les UPDATE portent en plus la
 *    clause « valeurs encore égales à celles lues ». Une trace AuditEvent par champ modifié (oldValue, newValue) ;
 *  - suppression (UC5, RG10) : aucune requête DELETE ; removedAt = maintenant sur l'évaluation et ses fiches, et
 *    une trace d'annulation dans AuditEvent.
 */
class EvaluationService
{
    /** Clé d'erreur hors champ (affichée près du bouton d'envoi). */
    public const FORM_ERROR = 'form';

    /** Format des champs datetime-local du formulaire. */
    public const INPUT_DATE_FORMAT = 'Y-m-d\TH:i';

    /** Longueur maximale des champs de texte libre (colonnes TEXT), pour garder des fiches lisibles. */
    public const TEXT_MAX_LENGTH = 4000;

    /** Longueur de la colonne VARCHAR researchProtocols (schema.sql). */
    public const RESEARCH_PROTOCOLS_MAX_LENGTH = 255;

    /**
     * Borne clinique du niveau d'agression (facteur correctif du DER), contrôlée par l'application (la base n'exige
     * que > 0) : de 1 (aucune agression) à 3 (borne haute volontairement large : brûlés graves).
     */
    public const AGGRESSION_FACTOR = ['min' => 1.0, 'max' => 3.0];

    /** Avance tolérée sur l'horloge du serveur pour l'heure de l'évaluation (montre du poste un peu en avance). */
    private const FUTURE_TOLERANCE = '+5 minutes';

    /** Pseudo-champ de la trace AuditEvent écrite à la création d'une évaluation. */
    public const AUDIT_FIELD_CREATED = 'creation';

    /** Pseudo-champ de la trace AuditEvent écrite à la suppression logique d'une évaluation (UC5). */
    public const AUDIT_FIELD_REMOVED = 'suppression';

    /** Pseudo-champ de la trace AuditEvent écrite à la restauration d'une évaluation supprimée (retour PO). */
    public const AUDIT_FIELD_RESTORED = 'restauration';

    /** Pseudo-champ de la trace AuditEvent écrite à l'ajout d'une observation complémentaire (retour PO). */
    public const AUDIT_FIELD_NOTE = 'observation-complementaire';

    /** Actions du suivi des modifications d'une évaluation. */
    public const TRAIL_CREATION = 'Création';
    public const TRAIL_MODIFICATION = 'Modification';
    public const TRAIL_REMOVAL = 'Suppression';
    public const TRAIL_RESTORATION = 'Restauration';
    public const TRAIL_NOTE = 'Observation complémentaire';

    /** Longueur maximale d'une observation complémentaire (colonne TEXT, comme les champs libres). */
    public const NOTE_MAX_LENGTH = self::TEXT_MAX_LENGTH;

    /** Longueur affichée d'une valeur dans le suivi des modifications (la trace complète reste en base). */
    private const TRAIL_VALUE_LENGTH = 300;

    /** Longueur du motif facultatif de suppression (repris dans AuditEvent.detail, VARCHAR(200)). */
    public const REASON_MAX_LENGTH = 120;

    /**
     * Champs modifiables de l'en-tête, dans l'ordre de l'écran (UC4 : empreinte, comparaison, une trace par champ).
     * Les fiches observations[…] suivent. La DER n'en fait pas partie : elle est recalculée.
     */
    private const EDITABLE_FIELDS = [
        'effectiveDateTime', 'initiallyCompletedBy', 'aggressionFactor', 'researchProtocols', 'description',
        'echocardiography', 'ventilationMode', 'summary', 'paraclinicalProposal', 'therapeuticProposal',
        'mgAnamnesis', 'mgSummary1', 'mgSummary2',
    ];

    /** Parties d'une fiche de suivi => libellé (traces AuditEvent de l'UC4). */
    private const OBSERVATION_PARTS = ['value' => 'liste', 'note' => 'notes', 'interpretation' => 'interprétation'];

    public const CONFLICT_MESSAGE = 'Cette évaluation a été modifiée par un autre praticien depuis l\'ouverture du '
        . 'formulaire. Rechargez-la pour voir les données à jour, puis refaites vos corrections.';
    public const NO_CHANGE_MESSAGE = 'Aucune modification à enregistrer : les valeurs sont celles de l\'évaluation.';
    public const VERSION_MISSING_MESSAGE = 'Version de l\'évaluation inconnue : rechargez la page avant de la '
        . 'modifier.';

    /**
     * Champs de texte libre de l'en-tête : nom du champ => longueur maximale. Ceux de
     * ClinicalImpression::DETAIL_KEYS vont dans la colonne JSON details, les autres dans leur colonne.
     */
    private const HEADER_TEXTS = [
        'researchProtocols' => self::RESEARCH_PROTOCOLS_MAX_LENGTH,
        'description' => self::TEXT_MAX_LENGTH,
        'echocardiography' => self::TEXT_MAX_LENGTH,
        'summary' => self::TEXT_MAX_LENGTH,
        'paraclinicalProposal' => self::TEXT_MAX_LENGTH,
        'therapeuticProposal' => self::TEXT_MAX_LENGTH,
        'mgAnamnesis' => self::TEXT_MAX_LENGTH,
        'mgSummary1' => self::TEXT_MAX_LENGTH,
        'mgSummary2' => self::TEXT_MAX_LENGTH,
    ];

    /** Champs de texte qui suffisent à faire une évaluation non vide (avec les fiches de suivi). */
    private const CONTENT_TEXTS = [
        'description', 'echocardiography', 'summary', 'paraclinicalProposal', 'therapeuticProposal',
        'mgAnamnesis', 'mgSummary1', 'mgSummary2',
    ];

    /**
     * Libellés des champs de l'en-tête, repris de l'écran du service (mail du 24/11/2026) : formulaire, messages
     * d'erreur, lecture seule.
     */
    public const LABELS = [
        'effectiveDateTime' => 'Date et heure de l\'évaluation',
        'initiallyCompletedBy' => 'Document initialement complété par',
        'aggressionFactor' => 'DER : niveau d\'agression (facteur correctif)',
        'restingEnergyExpenditure' => 'DER : dépense énergétique au repos',
        'researchProtocols' => 'Protocoles de recherche',
        'description' => 'Évaluation générale (note)',
        'echocardiography' => 'Interprétation de l\'échocardiographie',
        'ventilationMode' => 'VS/VC',
        'summary' => 'Synthèse clinique à l\'admission',
        'paraclinicalProposal' => 'Proposition d\'examens paracliniques',
        'therapeuticProposal' => 'Proposition thérapeutique',
        'mgAnamnesis' => 'MG - Anamnèse',
        'mgSummary1' => 'MG - Synthèse 1',
        'mgSummary2' => 'MG - Synthèse 2',
        'orientation' => 'Orientation',
    ];

    public const AUTH_ERROR_PRACTITIONER = 'Choisissez le médecin qui enregistre l\'évaluation.';
    public const AUTH_ERROR_PASSWORD = 'Saisissez le mot de passe du médecin.';
    public const AUTH_ERROR_FORBIDDEN = 'Ce praticien n\'est pas habilité à enregistrer une évaluation médicale.';
    public const AUTH_ERROR_FORBIDDEN_CHANGE = 'Seul un médecin habilité peut modifier ou supprimer une évaluation '
        . 'médicale.';
    public const AUTH_ERROR_PRACTITIONER_DELETE = 'Choisissez le médecin qui supprime l\'évaluation.';
    public const AUTH_ERROR_FORBIDDEN_NOTE = 'Seul un médecin habilité peut ajouter une observation à une '
        . 'évaluation.';

    public function __construct(
        private ClinicalImpressionDao $clinicalImpressionDao,
        private AuditEventDao $auditEventDao,
        private Transaction $transaction,
        private PatientRecordService $patientRecordService,
        private ReferenceDataDao $referenceDataDao,
        private DateTimeImmutable $now = new DateTimeImmutable()
    ) {
    }

    /**
     * Saisie vide du formulaire, dans la forme lue par le contrôleur : tous les champs à '', heure de
     * l'évaluation à maintenant. Sert de valeurs par défaut au formulaire et de modèle aux tests.
     *
     * @return array<string, mixed>
     */
    public function emptyInput(): array
    {
        $observations = [];
        foreach (ClinicalObservation::STANDARD_FORM as $category) {
            $observations[$category] = ['value' => '', 'note' => '', 'interpretation' => ''];
        }

        return ['effectiveDateTime' => $this->now->format(self::INPUT_DATE_FORMAT)]
            + array_fill_keys(array_keys(self::HEADER_TEXTS), '')
            + ['initiallyCompletedBy' => '', 'aggressionFactor' => '', 'ventilationMode' => '']
            + ['observations' => $observations, 'idPractitioner' => '', 'password' => ''];
    }

    /**
     * Contrôle pur d'une saisie (sans l'authentification, vérifiée par createStandard()) : renvoie les erreurs
     * indexées par nom de champ du formulaire ([] si tout est valide).
     *
     * Champs attendus (chaînes, '' = non renseigné ; voir emptyInput()) : effectiveDateTime (obligatoire,
     * AAAA-MM-JJTHH:MM, pas dans le futur), initiallyCompletedBy (identifiant de praticien, son existence est
     * vérifiée par createStandard()), aggressionFactor, ventilationMode, les textes de HEADER_TEXTS et
     * observations[CATEGORIE][value|note|interpretation] pour les systèmes de ClinicalObservation::STANDARD_FORM.
     * La dépense énergétique au repos n'est pas saisie : elle est calculée (createStandard()).
     * Une évaluation entièrement vide est refusée (erreur FORM_ERROR).
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function validate(array $input): array
    {
        $errors = [];

        $effective = self::parseDateTime(self::text($input, 'effectiveDateTime'));
        if (self::text($input, 'effectiveDateTime') === '') {
            $errors['effectiveDateTime'] = 'La date et l\'heure de l\'évaluation sont obligatoires.';
        } elseif ($effective === null) {
            $errors['effectiveDateTime'] = 'Date et heure invalides (format attendu : JJ/MM/AAAA HH:MM).';
        } elseif ($effective > $this->now->modify(self::FUTURE_TOLERANCE)) {
            $errors['effectiveDateTime'] = 'L\'évaluation ne peut pas être datée dans le futur.';
        }

        $factor = self::text($input, 'aggressionFactor');
        if ($factor !== '') {
            $value = self::parseDecimal($factor);
            if ($value === null) {
                $errors['aggressionFactor'] = 'Le niveau d\'agression doit être un nombre (ex. 1,3).';
            } elseif ($value < self::AGGRESSION_FACTOR['min'] || $value > self::AGGRESSION_FACTOR['max']) {
                $errors['aggressionFactor'] = sprintf(
                    'Le niveau d\'agression doit être compris entre %s et %s.',
                    self::frenchNumber(self::AGGRESSION_FACTOR['min']),
                    self::frenchNumber(self::AGGRESSION_FACTOR['max'])
                );
            }
        }

        $ventilation = self::text($input, 'ventilationMode');
        if ($ventilation !== '' && !isset(ClinicalScales::VENTILATION_MODES[$ventilation])) {
            $errors['ventilationMode'] = 'VS/VC : valeur hors de la liste.';
        }

        if (preg_match('/^[A-Za-z0-9_-]{0,20}$/', self::text($input, 'initiallyCompletedBy')) !== 1) {
            $errors['initiallyCompletedBy'] = 'Praticien inconnu.';
        }

        foreach (self::HEADER_TEXTS as $field => $max) {
            if (mb_strlen(self::text($input, $field)) > $max) {
                $errors[$field] = sprintf('%s : %d caractères au plus.', self::LABELS[$field], $max);
            }
        }

        $observations = self::observationsInput($input);
        foreach ($observations as $category => $values) {
            $name = static fn (string $part): string => "observations[$category][$part]";
            $label = ClinicalObservation::CATEGORIES[$category];
            if ($values['value'] !== '' && !isset(ClinicalScales::OBSERVATION_LISTS[$category][$values['value']])) {
                $errors[$name('value')] = sprintf('%s : valeur hors de la liste normalisée.', $label);
            }
            foreach (['note', 'interpretation'] as $part) {
                if (mb_strlen($values[$part]) > self::TEXT_MAX_LENGTH) {
                    $errors[$name($part)] = sprintf('%s : %d caractères au plus.', $label, self::TEXT_MAX_LENGTH);
                }
            }
            if ($values['interpretation'] !== '' && !isset(ClinicalObservation::INTERPRETATIONS[$category])) {
                $errors[$name('interpretation')] = sprintf('%s : pas d\'interprétation d\'examen.', $label);
            }
        }

        if (!self::hasContent($input, $observations)) {
            $errors[self::FORM_ERROR] = 'L\'évaluation est vide : renseignez au moins l\'évaluation générale, un '
                . 'système ou la conclusion.';
        }

        return $errors;
    }

    /**
     * UC1 : enregistre une évaluation classique (STANDARD) et ses fiches de suivi renseignées, au nom du médecin
     * authentifié (factice), et la trace dans AuditEvent ; renvoie l'identifiant de l'évaluation.
     *
     * @param array<string, mixed> $input saisie (voir validate()) avec idPractitioner et password
     * @throws EvaluationRejected 404 séjour inexistant ou clos, 403 praticien non habilité, 422 saisie invalide ;
     *                            rien n'est écrit
     */
    public function createStandard(int $idEpisodeOfCare, array $input): string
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
                [self::FORM_ERROR => 'Ce séjour est clos : on ne peut plus y ajouter d\'évaluation.'],
                EvaluationRejected::NOT_FOUND
            );
        }

        $idPractitioner = $this->authenticatedDoctor($input, self::AUTH_ERROR_FORBIDDEN);
        $errors = $this->checkContext($input, $record, $this->validate($input));
        $effective = self::parseDateTime(self::text($input, 'effectiveDateTime'));
        if ($errors !== [] || $effective === null) {
            throw new EvaluationRejected($errors);
        }

        $impression = $this->buildStandard(
            $idEpisodeOfCare,
            $idPractitioner,
            $effective,
            $input,
            self::basalEnergyExpenditure($record['measures'] ?? [])
        );
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use ($impression, $author): string {
            $id = $this->clinicalImpressionDao->insert($impression);
            $categories = array_map(
                static fn (ClinicalObservation $o): string => ClinicalObservation::CATEGORIES[$o->getCategory()],
                $impression->getObservations()
            );
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                entityId: $id,
                field: self::AUDIT_FIELD_CREATED,
                oldValue: null,
                newValue: ClinicalImpression::KIND_STANDARD,
                author: $author,
                detail: mb_substr(sprintf(
                    'Évaluation classique du %s, séjour %d : %s',
                    $impression->getEffectiveDateTime()->format('d/m/Y H:i'),
                    $impression->getIdEpisodeOfCare(),
                    $categories === [] ? 'aucune fiche de suivi' : implode(', ', $categories)
                ), 0, 200)
            ));

            return $id;
        });
    }

    /**
     * UC4 : modifie une évaluation classique active au nom du médecin authentifié (factice) et trace chaque champ
     * modifié dans AuditEvent (oldValue → newValue). Saisie : celle de createStandard() plus « version »,
     * l'empreinte des valeurs affichées dans le formulaire (editForm()). La DER est recalculée si le niveau
     * d'agression change ; un système vidé retire sa fiche (suppression logique), un système nouvellement
     * renseigné en crée une.
     *
     * @param array<string, mixed> $input
     * @return array{idEpisodeOfCare: int, changes: int} séjour de l'évaluation et nombre de champs modifiés
     * @throws EvaluationRejected 404 évaluation inexistante, supprimée ou non classique ; 403 praticien non
     *                            habilité ; 409 évaluation modifiée entre-temps ; 422 saisie invalide ou aucune
     *                            modification. Rien n'est écrit.
     */
    public function updateStandard(string $idClinicalImpression, array $input): array
    {
        $impression = $this->activeStandard($idClinicalImpression);
        $idEpisodeOfCare = $impression->getIdEpisodeOfCare();
        $record = $this->patientRecordService->record($idEpisodeOfCare);
        if ($record === null) {
            throw self::notFound($idClinicalImpression);
        }

        $idPractitioner = $this->authenticatedDoctor($input, self::AUTH_ERROR_FORBIDDEN_CHANGE);
        $errors = $this->checkContext($input, $record, $this->validate($input));
        $version = self::text($input, 'version');
        if ($version === '' && !isset($errors[self::FORM_ERROR])) {
            $errors[self::FORM_ERROR] = self::VERSION_MISSING_MESSAGE;
        }
        $effective = self::parseDateTime(self::text($input, 'effectiveDateTime'));
        if ($errors !== [] || $effective === null) {
            throw new EvaluationRejected($errors);
        }

        $wanted = self::editableInput($input);
        $basal = self::basalEnergyExpenditure($record['measures'] ?? []);
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use (
            $idClinicalImpression,
            $idEpisodeOfCare,
            $input,
            $version,
            $wanted,
            $effective,
            $basal,
            $author
        ): array {
            // Relecture verrouillée : personne ne peut modifier l'évaluation entre la comparaison et l'écriture.
            $current = $this->clinicalImpressionDao->findForUpdate($idClinicalImpression);
            if ($current === null || $current->getKind() !== ClinicalImpression::KIND_STANDARD) {
                throw new EvaluationRejected(
                    [self::FORM_ERROR => 'Cette évaluation a été supprimée entre-temps : elle ne peut plus être '
                        . 'modifiée.'],
                    EvaluationRejected::NOT_FOUND
                );
            }
            $currentInput = self::editableInput(self::toInput($current));
            if (!hash_equals(self::fingerprint($currentInput), $version)) {
                throw self::conflict();
            }
            $changes = self::changes($currentInput, $wanted);
            if ($changes === []) {
                throw new EvaluationRejected([self::FORM_ERROR => self::NO_CHANGE_MESSAGE]);
            }
            $changed = count($changes);

            $updated = $this->buildStandard(
                $idEpisodeOfCare,
                $current->getIdPractitioner(),
                $effective,
                $input,
                $basal,
                $current
            );
            $headerChanged = array_filter(
                array_keys($changes),
                static fn (string $field): bool => !str_starts_with($field, 'observations[')
            ) !== [];
            if ($headerChanged && !$this->clinicalImpressionDao->update($updated, $current)) {
                throw self::conflict();
            }
            $this->applyObservationChanges($current, $updated, isset($changes['effectiveDateTime']));

            $oldDer = $current->getRestingEnergyExpenditure();
            $newDer = $updated->getRestingEnergyExpenditure();
            if ($oldDer !== $newDer) {
                $changes['restingEnergyExpenditure'] = [
                    $oldDer === null ? '' : (string) $oldDer,
                    $newDer === null ? '' : (string) $newDer,
                ];
            }
            foreach ($changes as $field => [$old, $new]) {
                $this->auditEventDao->insert(new AuditEvent(
                    idAuditEvent: null,
                    entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                    entityId: $idClinicalImpression,
                    field: $field,
                    oldValue: $old === '' ? null : $old,
                    newValue: $new === '' ? null : $new,
                    author: $author,
                    detail: mb_substr('Modification : ' . self::fieldLabel($field), 0, 200)
                ));
            }

            return ['idEpisodeOfCare' => $idEpisodeOfCare, 'changes' => $changed];
        });
    }

    /**
     * UC5 : suppression logique d'une évaluation classique saisie par erreur (RG10). Aucune requête DELETE :
     * removedAt = maintenant sur l'évaluation et ses fiches actives, et trace d'annulation dans AuditEvent (motif
     * facultatif). L'évaluation disparaît de l'historique mais reste en base.
     *
     * @param array<string, mixed> $input idPractitioner, password (authentification factice), reason (facultatif)
     * @return array{idEpisodeOfCare: int, effectiveDateTime: string, observations: int}
     * @throws EvaluationRejected 404 évaluation inexistante, déjà supprimée ou non classique ; 403 praticien non
     *                            habilité ; 422 médecin, mot de passe ou motif invalide. Rien n'est écrit.
     */
    public function softDelete(string $idClinicalImpression, array $input): array
    {
        $this->activeStandard($idClinicalImpression);
        $idPractitioner = $this->authenticatedDoctor($input, self::AUTH_ERROR_FORBIDDEN_CHANGE);

        $errors = [];
        if ($idPractitioner === '') {
            $errors['idPractitioner'] = self::AUTH_ERROR_PRACTITIONER_DELETE;
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = self::AUTH_ERROR_PASSWORD;
        }
        $reason = self::text($input, 'reason');
        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            $errors['reason'] = sprintf('Motif : %d caractères au plus.', self::REASON_MAX_LENGTH);
        }
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use ($idClinicalImpression, $reason, $author): array {
            $current = $this->clinicalImpressionDao->findForUpdate($idClinicalImpression);
            if (
                $current === null
                || $current->getKind() !== ClinicalImpression::KIND_STANDARD
                || !$this->clinicalImpressionDao->softDelete($idClinicalImpression)
            ) {
                throw self::notFound($idClinicalImpression);
            }
            $effective = $current->getEffectiveDateTime()->format('d/m/Y H:i');
            $observations = count($current->getObservations());
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                entityId: $idClinicalImpression,
                field: self::AUDIT_FIELD_REMOVED,
                oldValue: ClinicalImpression::KIND_STANDARD,
                newValue: null,
                author: $author,
                detail: mb_substr(sprintf(
                    'Suppression logique (RG10) de l\'évaluation classique du %s, séjour %d, %d fiche%s%s',
                    $effective,
                    $current->getIdEpisodeOfCare(),
                    $observations,
                    $observations > 1 ? 's' : '',
                    $reason === '' ? '' : ' ; motif : ' . $reason
                ), 0, 200)
            ));

            return [
                'idEpisodeOfCare' => $current->getIdEpisodeOfCare(),
                'effectiveDateTime' => $effective,
                'observations' => $observations,
            ];
        });
    }

    /**
     * Vue-modèle du formulaire de modification (GET /evaluations/edit, UC4) : celle de form(), pré-remplie avec
     * les valeurs en base, plus l'évaluation modifiée (auteur, dates, empreinte « version » pour la concurrence
     * optimiste, valeurs initiales « data-old »). null si l'évaluation n'existe pas, est supprimée ou n'est pas
     * une évaluation classique.
     *
     * @return array<string, mixed>|null
     */
    public function editForm(string $idClinicalImpression, ?int $restoreEvent = null): ?array
    {
        $impression = $this->clinicalImpressionDao->findById($idClinicalImpression);
        if ($impression === null || $impression->getKind() !== ClinicalImpression::KIND_STANDARD) {
            return null;
        }
        $form = $this->form($impression->getIdEpisodeOfCare());
        if ($form === null) {
            return null;
        }
        $values = self::toInput($impression);
        $editable = self::editableInput($values);
        $names = $this->practitioners();

        $form['values'] = $values + ['idPractitioner' => '', 'password' => ''];
        $form['evaluation'] = [
            'id' => $idClinicalImpression,
            'version' => self::fingerprint($editable),
            'initialValues' => self::flatten($editable),
            'practitioner' => $names[$impression->getIdPractitioner()] ?? $impression->getIdPractitioner(),
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format('d/m/Y à H:i'),
            'recordedAt' => $impression->getRecordedAt()?->format('d/m/Y à H:i'),
            'restingEnergyExpenditure' => $impression->getRestingEnergyExpenditure(),
        ];
        if ($restoreEvent !== null) {
            // « Revenir à cette valeur » depuis le suivi des modifications (retour PO du 02/12/2026).
            $form = self::restoredValue(
                $this->auditEventDao->findById($restoreEvent),
                $idClinicalImpression,
                array_keys(self::flatten($editable)),
                $form['values'],
                [self::class, 'fieldLabel'],
                static fn (string $field, ?string $value): ?string => self::trailValue($field, $value, $names)
            ) + $form;
        }

        return $form;
    }

    /**
     * « Revenir à cette valeur » (retour PO du 02/12/2026 : « si erreur, pouvoir remodifier à partir de
     * l'historique ») : replace dans la saisie $values l'ancienne valeur d'une trace de modification de
     * l'évaluation $idClinicalImpression. Rien n'est enregistré : le médecin vérifie le formulaire puis valide (la
     * modification est tracée comme toute autre). Pure ; partagée avec le bilan de déchocage (ShockRoomService).
     *
     * @param list<string> $fieldNames champs du formulaire qui peuvent être repris
     * @param array<string, mixed> $values saisie pré-remplie
     * @param callable(string): string $label libellé d'un champ
     * @param callable(string, ?string): ?string $display valeur lisible
     * @return array{values?: array<string, mixed>, restored?: array<string, string>, restoreError?: string}
     */
    public static function restoredValue(
        ?AuditEvent $event,
        string $idClinicalImpression,
        array $fieldNames,
        array $values,
        callable $label,
        callable $display
    ): array {
        if (
            $event === null
            || $event->getEntity() !== AuditEvent::ENTITY_CLINICAL_IMPRESSION
            || (string) $event->getEntityId() !== $idClinicalImpression
            || !in_array($event->getField(), $fieldNames, true)
        ) {
            return ['restoreError' => 'Cette valeur ne peut pas être reprise : la trace est inconnue ou ne concerne '
                . 'pas un champ modifiable de cette évaluation.'];
        }
        $old = $event->getOldValue() ?? '';
        $path = self::fieldPath($event->getField());
        $target = &$values;
        foreach ($path as $key) {
            if (!is_array($target)) {
                $target = [];
            }
            $target = &$target[$key];
        }
        $target = $old;
        unset($target);

        return [
            'values' => $values,
            'restored' => [
                'field' => $event->getField(),
                'label' => $label($event->getField()),
                'value' => $display($event->getField(), $old) ?? 'vide',
                'date' => $event->getRecordedAt()?->format('d/m/Y à H:i') ?? '',
                'author' => self::authorName($event->getAuthor()),
            ],
        ];
    }

    /**
     * Clés d'un nom de champ de formulaire : « summary » → [summary], « observations[NEUROLOGICAL][value] » →
     * [observations, NEUROLOGICAL, value], « lesions[head] » → [lesions, head].
     *
     * @return list<string>
     */
    private static function fieldPath(string $field): array
    {
        preg_match_all('/[^\[\]]+/', $field, $m);

        return $m[0];
    }

    /**
     * Restauration d'une évaluation supprimée par erreur (retour PO du 02/12/2026 : la suppression reste visible
     * dans le dossier et, en cas d'erreur, le médecin peut revenir en arrière). L'évaluation (classique ou bilan
     * de déchocage) et les fiches retirées avec elle redeviennent actives ; la restauration est tracée dans
     * AuditEvent au nom du médecin, comme la suppression.
     *
     * @param array<string, mixed> $input idPractitioner, password (authentification factice)
     * @return array{idEpisodeOfCare: int, kind: string, effectiveDateTime: string}
     * @throws EvaluationRejected 404 évaluation inexistante ou non supprimée ; 403 praticien non habilité ; 409
     *                            bilan de déchocage alors qu'un autre bilan est actif sur le séjour ; 422 médecin ou
     *                            mot de passe manquant. Rien n'est écrit.
     */
    public function restore(string $idClinicalImpression, array $input): array
    {
        $idPractitioner = $this->authenticatedDoctor($input, self::AUTH_ERROR_FORBIDDEN_CHANGE);
        $errors = [];
        if ($idPractitioner === '') {
            $errors['idPractitioner'] = 'Choisissez le médecin qui restaure l\'évaluation.';
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = self::AUTH_ERROR_PASSWORD;
        }
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        try {
            return $this->transaction->run(function () use ($idClinicalImpression, $author): array {
                $removed = $this->clinicalImpressionDao->findRemovedForUpdate($idClinicalImpression);
                if ($removed === null) {
                    throw new EvaluationRejected(
                        [self::FORM_ERROR => sprintf(
                            'Aucune évaluation supprimée ne porte l\'identifiant « %s » : elle n\'existe pas ou a '
                            . 'déjà été restaurée.',
                            $idClinicalImpression
                        )],
                        EvaluationRejected::NOT_FOUND
                    );
                }
                if (
                    $removed->isShockRoom()
                    && $this->clinicalImpressionDao->findActiveShockRoomId($removed->getIdEpisodeOfCare()) !== null
                ) {
                    throw self::shockRoomTaken();
                }
                if (!$this->clinicalImpressionDao->restore($idClinicalImpression)) {
                    throw self::notFound($idClinicalImpression);
                }
                $effective = $removed->getEffectiveDateTime()->format('d/m/Y H:i');
                $this->auditEventDao->insert(new AuditEvent(
                    idAuditEvent: null,
                    entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                    entityId: $idClinicalImpression,
                    field: self::AUDIT_FIELD_RESTORED,
                    oldValue: null,
                    newValue: $removed->getKind(),
                    author: $author,
                    detail: mb_substr(sprintf(
                        'Restauration %s du %s, séjour %d (supprimé%s le %s)',
                        $removed->isShockRoom() ? 'du bilan de déchocage' : 'de l\'évaluation classique',
                        $effective,
                        $removed->getIdEpisodeOfCare(),
                        $removed->isShockRoom() ? '' : 'e',
                        $removed->getRemovedAt()?->format('d/m/Y H:i') ?? '?'
                    ), 0, 200)
                ));

                return [
                    'idEpisodeOfCare' => $removed->getIdEpisodeOfCare(),
                    'kind' => $removed->getKind(),
                    'effectiveDateTime' => $effective,
                ];
            });
        } catch (\PDOException $e) {
            // Deux restaurations ou une restauration et une création au même moment : la contrainte tranche.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'shockroom')) {
                throw self::shockRoomTaken();
            }
            throw $e;
        }
    }

    /**
     * Observation complémentaire ajoutée à une évaluation active (classique ou bilan de déchocage) par un médecin
     * (retour PO du 02/12/2026) : retour d'analyses, réaction au traitement, autre point de suivi. L'évaluation
     * n'est pas modifiée ; la note est datée, signée et tracée dans AuditEvent (elle apparaît dans le suivi des
     * modifications). Possible aussi après la sortie : un résultat peut arriver plus tard.
     *
     * @param array<string, mixed> $input kind (clé de ClinicalImpressionNote::KINDS), text, idPractitioner,
     *                                    password (authentification factice)
     * @return array{idEpisodeOfCare: int, id: string} séjour et identifiant de la note
     * @throws EvaluationRejected 404 évaluation inexistante ou supprimée ; 403 praticien non habilité ; 422 saisie
     *                            invalide. Rien n'est écrit.
     */
    public function addNote(string $idClinicalImpression, array $input): array
    {
        if ($this->clinicalImpressionDao->findById($idClinicalImpression) === null) {
            throw self::notFoundAny($idClinicalImpression);
        }
        $idPractitioner = $this->authenticatedDoctor($input, self::AUTH_ERROR_FORBIDDEN_NOTE);
        $errors = [];
        $kind = self::text($input, 'kind');
        if (!isset(ClinicalImpressionNote::KINDS[$kind])) {
            $errors['kind'] = 'Choisissez le type d\'observation.';
        }
        $text = self::text($input, 'text');
        if ($text === '') {
            $errors['text'] = 'Saisissez l\'observation.';
        } elseif (mb_strlen($text) > self::NOTE_MAX_LENGTH) {
            $errors['text'] = sprintf('%d caractères au plus.', self::NOTE_MAX_LENGTH);
        }
        if ($idPractitioner === '') {
            $errors['idPractitioner'] = 'Choisissez le médecin qui ajoute l\'observation.';
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = self::AUTH_ERROR_PASSWORD;
        }
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use (
            $idClinicalImpression,
            $idPractitioner,
            $kind,
            $text,
            $author
        ): array {
            $current = $this->clinicalImpressionDao->findForUpdate($idClinicalImpression);
            if ($current === null) {
                throw self::notFoundAny($idClinicalImpression);
            }
            $id = $this->clinicalImpressionDao->insertNote(
                new ClinicalImpressionNote(null, $idClinicalImpression, $idPractitioner, $kind, $text)
            );
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                entityId: $idClinicalImpression,
                field: self::AUDIT_FIELD_NOTE,
                oldValue: null,
                newValue: $text,
                author: $author,
                detail: mb_substr(ClinicalImpressionNote::KINDS[$kind] . ' : ' . $text, 0, 200)
            ));

            return ['idEpisodeOfCare' => $current->getIdEpisodeOfCare(), 'id' => $id];
        });
    }

    /**
     * Évaluations supprimées d'un séjour (retour PO du 02/12/2026 : « mettre quelque part que ça a été
     * supprimé »), de la plus récemment supprimée à la plus ancienne, en lecture seule : contenu au moment de
     * la suppression, suivi des modifications complet (jusqu'à la suppression, avec l'auteur et le motif).
     *
     * @return list<array<string, mixed>>
     */
    public function removedHistory(int $idEpisodeOfCare): array
    {
        $names = $this->practitioners();
        $impressions = $this->clinicalImpressionDao->findRemovedByEpisodeOfCare($idEpisodeOfCare);
        $events = $this->auditEventDao->findByEntities(
            AuditEvent::ENTITY_CLINICAL_IMPRESSION,
            array_map(
                static fn (ClinicalImpression $i): string => (string) $i->getIdClinicalImpression(),
                $impressions
            )
        );

        return array_map(
            static function (ClinicalImpression $impression) use ($names, $events): array {
                $trail = self::presentTrail(
                    $events[(string) $impression->getIdClinicalImpression()] ?? [],
                    $names,
                    $impression->getKind()
                );
                $removal = null;
                foreach ($trail as $entry) {
                    if ($entry['action'] === self::TRAIL_REMOVAL) {
                        $removal = $entry;
                        break;
                    }
                }

                return self::present($impression, $names) + [
                    'removedAt' => $impression->getRemovedAt()?->format('d/m/Y à H:i'),
                    'removedBy' => $removal['author'] ?? null,
                    'removalDetail' => $removal['detail'] ?? null,
                    'trail' => $trail,
                ];
            },
            $impressions
        );
    }

    /**
     * Saisie du formulaire (forme de emptyInput(), sans l'authentification) qui reproduit une évaluation
     * enregistrée : pré-remplissage de la modification (UC4) et base de son empreinte. Pure.
     *
     * @return array<string, mixed>
     */
    public static function toInput(ClinicalImpression $impression): array
    {
        $observations = [];
        foreach (ClinicalObservation::STANDARD_FORM as $category) {
            $observations[$category] = ['value' => '', 'note' => '', 'interpretation' => ''];
        }
        foreach ($impression->getObservations() as $observation) {
            if (isset($observations[$observation->getCategory()])) {
                $observations[$observation->getCategory()] = [
                    'value' => $observation->getValueCodeableConcept() ?? '',
                    'note' => $observation->getNote() ?? '',
                    'interpretation' => $observation->getInterpretation() ?? '',
                ];
            }
        }
        $details = $impression->getDetails();
        $factor = $impression->getAggressionFactor();

        return [
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format(self::INPUT_DATE_FORMAT),
            'initiallyCompletedBy' => $details['initiallyCompletedBy'] ?? '',
            'aggressionFactor' => $factor === null ? '' : self::frenchNumber($factor),
            'researchProtocols' => $impression->getResearchProtocols() ?? '',
            'description' => $impression->getDescription() ?? '',
            'echocardiography' => $details['echocardiography'] ?? '',
            'ventilationMode' => $details['ventilationMode'] ?? '',
            'summary' => $impression->getSummary() ?? '',
            'paraclinicalProposal' => $impression->getParaclinicalProposal() ?? '',
            'therapeuticProposal' => $impression->getTherapeuticProposal() ?? '',
            'mgAnamnesis' => $details['mgAnamnesis'] ?? '',
            'mgSummary1' => $details['mgSummary1'] ?? '',
            'mgSummary2' => $details['mgSummary2'] ?? '',
            'observations' => $observations,
        ];
    }

    /**
     * Empreinte de version d'une saisie (UC4) : SHA-256 des champs modifiables normalisés (editableInput()). Deux
     * états identiques ont la même empreinte ; tout changement d'un champ la modifie.
     *
     * @param array<string, mixed> $input
     */
    public static function fingerprint(array $input): string
    {
        return hash('sha256', json_encode(self::editableInput($input), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Libellé lisible d'un champ du formulaire (traces et messages) : « Neurologique (liste) »,
     * « Synthèse clinique à l'admission »… Le nom technique s'il est inconnu.
     */
    public static function fieldLabel(string $field): string
    {
        if (isset(self::LABELS[$field])) {
            return self::LABELS[$field];
        }
        if (preg_match('/^observations\[([A-Z_]+)\]\[(value|note|interpretation)\]$/', $field, $m) === 1) {
            $category = ClinicalObservation::CATEGORIES[$m[1]] ?? $m[1];
            $part = $m[2] === 'interpretation'
                ? (ClinicalObservation::INTERPRETATIONS[$m[1]] ?? self::OBSERVATION_PARTS['interpretation'])
                : self::OBSERVATION_PARTS[$m[2]];

            return $category . ' (' . $part . ')';
        }

        return $field;
    }

    /**
     * UC3 : historique d'un séjour (évaluations actives, de la plus récente à la plus ancienne), après avoir
     * vérifié que le séjour existe.
     *
     * @return list<array<string, mixed>>
     * @throws EvaluationRejected 404 si le séjour n'existe pas
     */
    public function getHistoryByEpisode(int $idEpisodeOfCare): array
    {
        if ($this->patientRecordService->record($idEpisodeOfCare) === null) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare)],
                EvaluationRejected::NOT_FOUND
            );
        }

        return $this->history($idEpisodeOfCare);
    }

    /**
     * Médecins habilités (RG5) proposés dans la fenêtre d'authentification factice : idPractitioner =>
     * « Dr Prénom Nom ».
     *
     * @return array<string, string>
     */
    public function doctors(): array
    {
        return $this->referenceDataDao->doctors();
    }

    /**
     * Tous les praticiens, pour « Document initialement complété par » (un interne ou un externe peut avoir
     * commencé le document) : idPractitioner => « Dr Prénom Nom » pour un médecin, « Prénom Nom (rôle) »
     * sinon.
     *
     * @return array<string, string>
     */
    public function practitioners(): array
    {
        $list = [];
        foreach ($this->referenceDataDao->practitioners() as $id => $practitioner) {
            $role = $practitioner->getRole();
            $list[(string) $id] = $practitioner->canValidate()
                ? $practitioner->getDoctorName()
                : $practitioner->getFullName() . ($role !== null ? ' (' . $role . ')' : '');
        }

        return $list;
    }

    /**
     * Vue-modèle du formulaire de création (GET /evaluations/new) : bandeau (RG2), séjour, médecins et praticiens,
     * données générales calculées (surface corporelle, IMC, poids et Vt théoriques, DER de base), saisie par
     * défaut. null si le séjour n'existe pas.
     *
     * @return array<string, mixed>|null
     */
    public function form(int $idEpisodeOfCare): ?array
    {
        $record = $this->patientRecordService->record($idEpisodeOfCare);
        if ($record === null) {
            return null;
        }
        $measures = $record['measures'] ?? [];

        return [
            'banner' => $record['banner'],
            'episodeOfCare' => $record['episodeOfCare'],
            'idEpisodeOfCare' => $idEpisodeOfCare,
            'isOpen' => $record['episodeOfCare']['ongoing'],
            'doctors' => $this->doctors(),
            'practitioners' => $this->practitioners(),
            'derived' => DerivedMeasuresService::present(
                $measures['weightKg'] ?? null,
                $measures['heightCm'] ?? null,
                $measures['sex'] ?? null
            ),
            'basalEnergyExpenditure' => self::basalEnergyExpenditure($measures),
            'values' => $this->emptyInput(),
            // Création (UC1) ; editForm() renseigne l'évaluation modifiée (UC4).
            'evaluation' => null,
        ];
    }

    /**
     * UC3 : évaluations actives du séjour, de la plus récente à la plus ancienne, prêtes à afficher dans le
     * dossier (lecture seule), chacune avec son suivi des modifications (retour PO : « qui a modifié, et quoi »).
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $idEpisodeOfCare): array
    {
        $names = $this->practitioners();
        $impressions = $this->clinicalImpressionDao->findActiveByEpisodeOfCare($idEpisodeOfCare);
        $events = $this->auditEventDao->findByEntities(
            AuditEvent::ENTITY_CLINICAL_IMPRESSION,
            array_map(
                static fn (ClinicalImpression $i): string => (string) $i->getIdClinicalImpression(),
                $impressions
            )
        );

        return array_map(
            static function (ClinicalImpression $impression) use ($names, $events): array {
                $id = (string) $impression->getIdClinicalImpression();
                $trail = self::presentTrail($events[$id] ?? [], $names, $impression->getKind());
                $modifications = array_values(array_filter(
                    $trail,
                    static fn (array $entry): bool => $entry['action'] === self::TRAIL_MODIFICATION
                ));
                $last = $modifications[0] ?? null;
                $shockRoom = $impression->isShockRoom();

                return self::present($impression, $names) + [
                    // Évaluation classique (UC4, UC5) et bilan de déchocage (UC7, UC8) : chacun ses écrans.
                    'editable' => true,
                    'editUrl' => ($shockRoom ? '/evaluations/shock-room/edit?id=' : '/evaluations/edit?id=') . $id,
                    'deleteUrl' => $shockRoom ? '/evaluations/shock-room/delete' : '/evaluations/delete',
                    'modified' => $last === null ? null : $last['date'] . ' par ' . $last['author'],
                    'modificationCount' => count($modifications),
                    'trail' => $trail,
                ];
            },
            $impressions
        );
    }

    /**
     * Suivi des modifications d'une évaluation, du plus récent au plus ancien : une entrée par action (création,
     * modification, suppression), avec sa date, son auteur et, pour une modification, la liste des champs changés
     * (libellé, ancienne et nouvelle valeur, codes des listes traduits en libellés). Les traces d'un même
     * enregistrement (même seconde, même auteur) forment une seule entrée, dans l'ordre de l'écran. Pure.
     *
     * Retour PO du 02/12/2026 : la suppression et la restauration y figurent, ainsi que les observations
     * complémentaires ; chaque champ modifié porte l'identifiant de sa trace (idAuditEvent) et « restorable » s'il
     * peut être repris dans le formulaire de modification (« Revenir à cette valeur »). Les libellés et valeurs
     * d'un bilan de déchocage ($kind SHOCK_ROOM) sont ceux de son écran (ShockRoomService).
     *
     * @param AuditEvent[] $events traces de l'évaluation, de la plus récente à la plus ancienne
     * @param array<string, string> $practitionerNames idPractitioner => nom affiché
     * @return list<array{date: string, author: string, action: string, detail: ?string,
     *                    changes: list<array{label: string, old: ?string, new: ?string, field: string,
     *                    idAuditEvent: ?int, restorable: bool}>}>
     */
    public static function presentTrail(
        array $events,
        array $practitionerNames = [],
        string $kind = ClinicalImpression::KIND_STANDARD
    ): array {
        $shockRoom = $kind === ClinicalImpression::KIND_SHOCK_ROOM;
        $entries = [];
        $key = null;
        foreach ($events as $event) {
            $action = match ($event->getField()) {
                self::AUDIT_FIELD_CREATED => self::TRAIL_CREATION,
                self::AUDIT_FIELD_REMOVED => self::TRAIL_REMOVAL,
                self::AUDIT_FIELD_RESTORED => self::TRAIL_RESTORATION,
                self::AUDIT_FIELD_NOTE => self::TRAIL_NOTE,
                default => self::TRAIL_MODIFICATION,
            };
            $date = $event->getRecordedAt()?->format('d/m/Y à H:i:s') ?? '';
            $eventKey = $action . '|' . $date . '|' . $event->getAuthor();
            if ($action !== self::TRAIL_MODIFICATION || $eventKey !== $key) {
                $entries[] = [
                    'date' => $event->getRecordedAt()?->format('d/m/Y à H:i') ?? '',
                    'author' => self::authorName($event->getAuthor()),
                    'action' => $action,
                    'detail' => $action === self::TRAIL_MODIFICATION ? null : $event->getDetail(),
                    'changes' => [],
                ];
            }
            $key = $eventKey;
            if ($action === self::TRAIL_MODIFICATION) {
                $field = $event->getField();
                // Traces lues de la plus récente à la plus ancienne : on remet les champs dans l'ordre d'écriture.
                array_unshift($entries[count($entries) - 1]['changes'], [
                    'label' => $shockRoom ? ShockRoomService::fieldLabel($field) : self::fieldLabel($field),
                    'old' => self::trailText($field, $event->getOldValue(), $practitionerNames, $shockRoom),
                    'new' => self::trailText($field, $event->getNewValue(), $practitionerNames, $shockRoom),
                    'field' => $field,
                    'idAuditEvent' => $event->getIdAuditEvent(),
                    'restorable' => $shockRoom
                        ? isset(ShockRoomService::formFields()[$field])
                        : in_array($field, self::EDITABLE_FIELDS, true)
                            || preg_match('/^observations\[[A-Z_]+\]\[(value|note|interpretation)\]$/', $field) === 1,
                ]);
            }
        }

        return $entries;
    }

    /**
     * Valeur d'une trace pour le suivi des modifications, selon le type d'évaluation, tronquée à l'affichage.
     *
     * @param array<string, string> $practitionerNames
     */
    private static function trailText(string $field, ?string $value, array $practitionerNames, bool $shockRoom): ?string
    {
        $display = $shockRoom
            ? ShockRoomService::trailValue($field, $value)
            : self::trailValue($field, $value, $practitionerNames);
        if ($display === null) {
            return null;
        }

        return mb_strlen($display) > self::TRAIL_VALUE_LENGTH
            ? mb_substr($display, 0, self::TRAIL_VALUE_LENGTH) . '…'
            : $display;
    }

    /**
     * Valeur tracée telle qu'on la lit à l'écran : libellé d'une liste plutôt que son code, date à la française,
     * nom du praticien, DER en kcal/j ; null si vide.
     *
     * @param array<string, string> $practitionerNames
     */
    private static function trailValue(string $field, ?string $value, array $practitionerNames): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return match (true) {
            $field === 'effectiveDateTime'
                => self::parseDateTime($value)?->format('d/m/Y à H:i') ?? $value,
            $field === 'initiallyCompletedBy' => $practitionerNames[$value] ?? $value,
            $field === 'ventilationMode' => ClinicalScales::VENTILATION_MODES[$value] ?? $value,
            $field === 'restingEnergyExpenditure' => $value . ' kcal/j',
            preg_match('/^observations\[([A-Z_]+)\]\[value\]$/', $field, $m) === 1
                => ClinicalScales::OBSERVATION_LISTS[$m[1]][$value] ?? $value,
            default => $value,
        };
    }

    /**
     * Vue-modèle d'une évaluation pour l'historique du dossier : en-tête (type, date, médecin, résumé) et
     * sections en lecture seule (informations générales, un bloc par système renseigné, synthèse). Pure.
     *
     * @param array<string, string> $practitionerNames idPractitioner => « Dr Prénom Nom »
     * @return array<string, mixed>
     */
    public static function present(ClinicalImpression $impression, array $practitionerNames = []): array
    {
        $kind = $impression->getKind();
        $practitioner = $practitionerNames[$impression->getIdPractitioner()] ?? $impression->getIdPractitioner();

        $details = $impression->getDetails();
        $completedBy = $details['initiallyCompletedBy'] ?? null;
        $general = self::lines([
            'Observation' => $impression->getEffectiveDateTime()->format('d/m/Y à H:i'),
            'Saisie' => $impression->getRecordedAt()?->format('d/m/Y à H:i'),
            self::LABELS['initiallyCompletedBy'] => $completedBy === null
                ? null
                : ($practitionerNames[$completedBy] ?? $completedBy),
            'DER' => self::der($impression),
            self::LABELS['researchProtocols'] => $impression->getResearchProtocols(),
            self::LABELS['description'] => $impression->getDescription(),
        ]);

        $sections = [['title' => 'Examen et évaluation', 'lines' => $general]];
        $headline = [];
        $byCategory = [];
        foreach ($impression->getObservations() as $observation) {
            $byCategory[$observation->getCategory()] = $observation;
        }
        $echocardiography = $details['echocardiography'] ?? null;
        $ventilation = $details['ventilationMode'] ?? null;
        // Ordre de l'écran ; l'échocardiographie suit le cardiovasculaire et VS/VC ouvre le respiratoire, même sans
        // fiche de ces systèmes.
        foreach (array_keys(ClinicalObservation::CATEGORIES) as $category) {
            $observation = $byCategory[$category] ?? null;
            $lines = [];
            if ($observation !== null) {
                $value = $observation->getValueCodeableConcept();
                $valueLabel = $value === null ? null : (ClinicalScales::OBSERVATION_LISTS[$category][$value] ?? $value);
                if ($valueLabel !== null) {
                    $headline[] = $valueLabel;
                }
                $lines = self::lines([
                    'Évaluation' => $valueLabel,
                    'Notes' => $observation->getNote(),
                    ClinicalObservation::INTERPRETATIONS[$category] ?? 'Interprétation'
                        => $observation->getInterpretation(),
                ]);
            }
            if ($category === ClinicalObservation::CATEGORY_CARDIOVASCULAR) {
                $lines = array_merge($lines, self::lines([
                    ClinicalImpression::DETAIL_KEYS['echocardiography'] => $echocardiography,
                ]));
            }
            if ($category === ClinicalObservation::CATEGORY_RESPIRATORY) {
                $lines = array_merge(self::lines([
                    self::LABELS['ventilationMode'] => $ventilation === null
                        ? null
                        : (ClinicalScales::VENTILATION_MODES[$ventilation] ?? $ventilation),
                ]), $lines);
            }
            if ($observation !== null || $lines !== []) {
                $sections[] = ['title' => ClinicalObservation::CATEGORIES[$category], 'lines' => $lines];
            }
        }

        $conclusion = self::lines([
            self::LABELS['summary'] => $impression->getSummary(),
            self::LABELS['paraclinicalProposal'] => $impression->getParaclinicalProposal(),
            self::LABELS['therapeuticProposal'] => $impression->getTherapeuticProposal(),
            self::LABELS['mgAnamnesis'] => $details['mgAnamnesis'] ?? null,
            self::LABELS['mgSummary1'] => $details['mgSummary1'] ?? null,
            self::LABELS['mgSummary2'] => $details['mgSummary2'] ?? null,
            // Orientation : saisie par le bilan de déchocage, pas par l'évaluation classique.
            self::LABELS['orientation'] => $impression->getOrientation(),
        ]);
        if ($conclusion !== []) {
            $sections[] = ['title' => 'Conclusion', 'lines' => $conclusion];
        }
        $igs2 = $impression->getShockRoomAssessment()?->getIgs2Score();
        $summaryLine = $impression->getSummary() ?? ($headline === [] ? null : implode(' · ', $headline));
        if ($impression->isShockRoom()) {
            // Bilan de déchocage (UC6) : les blocs de l'écran du service, en lecture seule.
            $sections = ShockRoomService::presentSections($impression);
            $summaryLine = ShockRoomService::headline($impression);
        }

        return [
            'id' => (string) $impression->getIdClinicalImpression(),
            'kind' => $kind,
            'kindLabel' => ClinicalImpression::KINDS[$kind] ?? $kind,
            'title' => $impression->isShockRoom() ? 'Bilan de déchocage' : 'Évaluation médicale par systèmes',
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format('d/m/Y - H:i'),
            'recordedAt' => $impression->getRecordedAt()?->format('d/m/Y à H:i'),
            'practitioner' => $practitioner,
            // Résumé d'une ligne : la synthèse, sinon les valeurs de liste des systèmes renseignés.
            'headline' => $summaryLine,
            'der' => self::der($impression),
            'igs2' => $igs2,
            'sections' => $sections,
            // Observations complémentaires ajoutées après coup (retour PO du 02/12/2026), plus ancienne d'abord.
            'notes' => array_map(
                static fn (ClinicalImpressionNote $note): array => [
                    'date' => $note->getRecordedAt()?->format('d/m/Y à H:i') ?? '',
                    'author' => $practitionerNames[$note->getIdPractitioner()] ?? $note->getIdPractitioner(),
                    'kind' => $note->getKind(),
                    'kindLabel' => ClinicalImpressionNote::KINDS[$note->getKind()] ?? $note->getKind(),
                    'text' => $note->getText(),
                ],
                $impression->getNotes()
            ),
        ];
    }

    /**
     * Construit l'évaluation (non enregistrée) à partir d'une saisie déjà validée : seules les fiches
     * renseignées sont gardées ; les champs vides valent null. La dépense énergétique au repos est la DER de base
     * (Harris et Benedict) multipliée par le niveau d'agression ; null si l'un des deux manque.
     *
     * Modification (UC4, $current) : l'évaluation garde son identifiant et son orientation ; sa DER enregistrée
     * est conservée tant que le niveau d'agression ne change pas (le poids du séjour a pu changer depuis).
     *
     * @param array<string, mixed> $input
     */
    private function buildStandard(
        int $idEpisodeOfCare,
        string $idPractitioner,
        DateTimeImmutable $effective,
        array $input,
        ?float $basalEnergyExpenditure,
        ?ClinicalImpression $current = null
    ): ClinicalImpression {
        $observations = [];
        foreach (self::observationsInput($input) as $category => $values) {
            if ($values['value'] === '' && $values['note'] === '' && $values['interpretation'] === '') {
                continue;
            }
            $observations[] = new ClinicalObservation(
                idClinicalObservation: null,
                idClinicalImpression: '',
                category: $category,
                effectiveDateTime: $effective,
                valueCodeableConcept: self::nullable($values['value']),
                note: self::nullable($values['note']),
                interpretation: self::nullable($values['interpretation'])
            );
        }
        $details = [];
        foreach (array_keys(ClinicalImpression::DETAIL_KEYS) as $key) {
            if (self::text($input, $key) !== '') {
                $details[$key] = self::text($input, $key);
            }
        }
        $factor = self::parseDecimal(self::text($input, 'aggressionFactor'));
        $factor = $factor === null ? null : round($factor, 2);
        $der = $factor === null || $basalEnergyExpenditure === null
            ? null
            : (int) round($basalEnergyExpenditure * $factor);
        $currentFactor = $current?->getAggressionFactor();
        if ($current !== null && $factor === ($currentFactor === null ? null : round($currentFactor, 2))) {
            $der = $current->getRestingEnergyExpenditure();
        }

        return new ClinicalImpression(
            idClinicalImpression: $current?->getIdClinicalImpression(),
            idEpisodeOfCare: $idEpisodeOfCare,
            idPractitioner: $idPractitioner,
            kind: ClinicalImpression::KIND_STANDARD,
            effectiveDateTime: $effective,
            description: self::nullable(self::text($input, 'description')),
            aggressionFactor: $factor,
            restingEnergyExpenditure: $der,
            researchProtocols: self::nullable(self::text($input, 'researchProtocols')),
            summary: self::nullable(self::text($input, 'summary')),
            paraclinicalProposal: self::nullable(self::text($input, 'paraclinicalProposal')),
            therapeuticProposal: self::nullable(self::text($input, 'therapeuticProposal')),
            orientation: $current?->getOrientation(),
            details: $details,
            recordedAt: $current?->getRecordedAt(),
            observations: $observations
        );
    }

    /**
     * Écrit les fiches modifiées (UC4), système par système : création si le système est nouvellement renseigné,
     * retrait logique s'il a été vidé, mise à jour s'il a changé (ou si l'heure de l'évaluation a changé : les
     * fiches suivent l'heure clinique). Chaque écriture porte la fiche attendue (concurrence optimiste).
     *
     * @throws EvaluationRejected 409 si une fiche a changé entre-temps
     */
    private function applyObservationChanges(
        ClinicalImpression $current,
        ClinicalImpression $updated,
        bool $effectiveChanged
    ): void {
        $id = (string) $current->getIdClinicalImpression();
        $before = [];
        foreach ($current->getObservations() as $observation) {
            $before[$observation->getCategory()] = $observation;
        }
        $after = [];
        foreach ($updated->getObservations() as $observation) {
            $after[$observation->getCategory()] = $observation;
        }

        foreach (ClinicalObservation::STANDARD_FORM as $category) {
            $old = $before[$category] ?? null;
            $new = $after[$category] ?? null;
            if ($old === null && $new === null) {
                continue;
            }
            if ($old === null) {
                $this->clinicalImpressionDao->insertObservation($new, $id);
                continue;
            }
            if ($new === null) {
                if (!$this->clinicalImpressionDao->softDeleteObservation($old)) {
                    throw self::conflict();
                }
                continue;
            }
            $same = $old->getValueCodeableConcept() === $new->getValueCodeableConcept()
                && $old->getNote() === $new->getNote()
                && $old->getInterpretation() === $new->getInterpretation();
            if ($same && !$effectiveChanged) {
                continue;
            }
            $replacement = new ClinicalObservation(
                idClinicalObservation: $old->getIdClinicalObservation(),
                idClinicalImpression: $id,
                category: $category,
                effectiveDateTime: $new->getEffectiveDateTime(),
                valueCodeableConcept: $new->getValueCodeableConcept(),
                note: $new->getNote(),
                interpretation: $new->getInterpretation()
            );
            if (!$this->clinicalImpressionDao->updateObservation($replacement, $old)) {
                throw self::conflict();
            }
        }
    }

    /**
     * Champs modifiables normalisés d'une saisie, dans un ordre fixe : textes sans espaces autour, niveau
     * d'agression écrit à la française (« 1.30 » et « 1,3 » sont la même valeur), une fiche par système de
     * l'évaluation classique.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function editableInput(array $input): array
    {
        $result = [];
        foreach (self::EDITABLE_FIELDS as $field) {
            $result[$field] = self::text($input, $field);
        }
        $factor = self::parseDecimal($result['aggressionFactor']);
        if ($factor !== null) {
            $result['aggressionFactor'] = self::frenchNumber(round($factor, 2));
        }
        $result['observations'] = self::observationsInput($input);

        return $result;
    }

    /**
     * Saisie normalisée à plat : nom du champ du formulaire => valeur (« observations[NEUROLOGICAL][value] »).
     *
     * @param array<string, mixed> $editable résultat de editableInput()
     * @return array<string, string>
     */
    private static function flatten(array $editable): array
    {
        $flat = [];
        foreach (self::EDITABLE_FIELDS as $field) {
            $flat[$field] = (string) $editable[$field];
        }
        foreach ($editable['observations'] as $category => $parts) {
            foreach ($parts as $part => $value) {
                $flat["observations[$category][$part]"] = $value;
            }
        }

        return $flat;
    }

    /**
     * Champs dont la valeur diffère : nom du champ => [ancienne valeur, nouvelle valeur], dans l'ordre de l'écran.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: string, 1: string}>
     */
    private static function changes(array $before, array $after): array
    {
        $old = self::flatten($before);
        $changes = [];
        foreach (self::flatten($after) as $field => $value) {
            if (($old[$field] ?? '') !== $value) {
                $changes[$field] = [$old[$field] ?? '', $value];
            }
        }

        return $changes;
    }

    /**
     * Évaluation classique active, sinon refus 404 (inexistante, supprimée, ou bilan de déchocage : UC7 / UC8).
     *
     * @throws EvaluationRejected
     */
    private function activeStandard(string $idClinicalImpression): ClinicalImpression
    {
        $impression = $this->clinicalImpressionDao->findById($idClinicalImpression);
        if ($impression === null || $impression->getKind() !== ClinicalImpression::KIND_STANDARD) {
            throw self::notFound($idClinicalImpression);
        }

        return $impression;
    }

    /**
     * Médecin choisi dans la fenêtre d'authentification factice ('' si aucun) ; refus 403 s'il n'est pas dans
     * la liste des médecins habilités (RG5).
     *
     * @param array<string, mixed> $input
     * @throws EvaluationRejected
     */
    private function authenticatedDoctor(array $input, string $forbiddenMessage): string
    {
        $idPractitioner = self::text($input, 'idPractitioner');
        if ($idPractitioner !== '' && !isset($this->doctors()[$idPractitioner])) {
            throw new EvaluationRejected([self::FORM_ERROR => $forbiddenMessage], EvaluationRejected::FORBIDDEN);
        }

        return $idPractitioner;
    }

    /**
     * Contrôles de la création et de la modification qui s'ajoutent à validate() : évaluation non antérieure à
     * l'admission, praticien initial connu, médecin et mot de passe de l'authentification factice renseignés.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $record PatientRecordService::record()
     * @param array<string, string> $errors erreurs de validate()
     * @return array<string, string>
     */
    private function checkContext(array $input, array $record, array $errors): array
    {
        $effective = self::parseDateTime(self::text($input, 'effectiveDateTime'));
        $admission = DateTimeImmutable::createFromFormat('!d/m/Y H:i', $record['episodeOfCare']['admissionDate']);
        $beforeAdmission = $effective !== null && $admission !== false && $effective < $admission;
        if (!isset($errors['effectiveDateTime']) && $beforeAdmission) {
            $errors['effectiveDateTime'] = sprintf(
                'L\'évaluation ne peut pas précéder l\'admission (%s).',
                $record['episodeOfCare']['admissionDate']
            );
        }
        $completedBy = self::text($input, 'initiallyCompletedBy');
        $unknownAuthor = $completedBy !== '' && !isset($this->practitioners()[$completedBy]);
        if (!isset($errors['initiallyCompletedBy']) && $unknownAuthor) {
            $errors['initiallyCompletedBy'] = 'Praticien inconnu.';
        }
        if (self::text($input, 'idPractitioner') === '') {
            $errors['idPractitioner'] = self::AUTH_ERROR_PRACTITIONER;
        }
        // Pas de trim : le mot de passe est lu tel quel ; seul « vide » est refusé (authentification factice).
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = self::AUTH_ERROR_PASSWORD;
        }

        return $errors;
    }

    /** Auteur des traces AuditEvent : « Dr Prénom Nom (médecin, authentification factice) ». */
    private function authorLabel(string $idPractitioner): string
    {
        return mb_substr(
            ($this->doctors()[$idPractitioner] ?? $idPractitioner) . ' (médecin, authentification factice)',
            0,
            100
        );
    }

    /** Nom affiché d'un auteur de trace, sans la mention « (médecin, authentification factice) ». */
    private static function authorName(string $author): string
    {
        return preg_replace('/ \((?:médecin, )?authentification factice\)$/u', '', $author) ?? $author;
    }

    private static function notFound(string $idClinicalImpression): EvaluationRejected
    {
        return new EvaluationRejected(
            [self::FORM_ERROR => sprintf(
                'Aucune évaluation classique active ne porte l\'identifiant « %s » : elle n\'existe pas ou a été '
                . 'supprimée.',
                $idClinicalImpression
            )],
            EvaluationRejected::NOT_FOUND
        );
    }

    /** Évaluation active de l'un ou l'autre type introuvable (observation complémentaire). */
    private static function notFoundAny(string $idClinicalImpression): EvaluationRejected
    {
        return new EvaluationRejected(
            [self::FORM_ERROR => sprintf(
                'Aucune évaluation active ne porte l\'identifiant « %s » : elle n\'existe pas ou a été '
                . 'supprimée.',
                $idClinicalImpression
            )],
            EvaluationRejected::NOT_FOUND
        );
    }

    /** Restauration d'un bilan de déchocage alors qu'un autre est actif sur le séjour (un seul par séjour). */
    private static function shockRoomTaken(): EvaluationRejected
    {
        return new EvaluationRejected(
            [self::FORM_ERROR => 'Un autre bilan de déchocage est actif sur ce séjour : il ne peut y en avoir '
                . 'qu\'un. Supprimez-le d\'abord si c\'est lui qui est erroné.'],
            EvaluationRejected::CONFLICT
        );
    }

    private static function conflict(): EvaluationRejected
    {
        return new EvaluationRejected([self::FORM_ERROR => self::CONFLICT_MESSAGE], EvaluationRejected::CONFLICT);
    }

    /**
     * Fiches saisies, une par système de l'évaluation classique, valeurs nettoyées ('' si absentes). Les
     * systèmes inconnus envoyés par le client sont ignorés.
     *
     * @param array<string, mixed> $input
     * @return array<string, array{value: string, note: string, interpretation: string}>
     */
    private static function observationsInput(array $input): array
    {
        $posted = is_array($input['observations'] ?? null) ? $input['observations'] : [];
        $observations = [];
        foreach (ClinicalObservation::STANDARD_FORM as $category) {
            $values = is_array($posted[$category] ?? null) ? $posted[$category] : [];
            $observations[$category] = [
                'value' => self::text($values, 'value'),
                'note' => self::text($values, 'note'),
                'interpretation' => self::text($values, 'interpretation'),
            ];
        }

        return $observations;
    }

    /**
     * Au moins un élément clinique : évaluation générale, échocardiographie, une fiche de suivi ou un champ de la
     * conclusion. L'heure, le DER, VS/VC et l'auteur du document seuls ne font pas une évaluation.
     *
     * @param array<string, mixed> $input
     * @param array<string, array{value: string, note: string, interpretation: string}> $observations
     */
    private static function hasContent(array $input, array $observations): bool
    {
        foreach (self::CONTENT_TEXTS as $f) {
            if (self::text($input, $f) !== '') {
                return true;
            }
        }
        foreach ($observations as $values) {
            if (implode('', $values) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * DER de base (kcal/j) à partir des mesures du séjour (PatientRecordService::record()['measures']) ; null si
     * une donnée manque.
     *
     * @param array<string, mixed> $measures
     */
    public static function basalEnergyExpenditure(array $measures): ?float
    {
        return DerivedMeasuresService::basalEnergyExpenditure(
            is_string($measures['sex'] ?? null) ? $measures['sex'] : null,
            is_int($measures['age'] ?? null) ? $measures['age'] : null,
            is_float($measures['weightKg'] ?? null) ? $measures['weightKg'] : null,
            is_float($measures['heightCm'] ?? null) ? $measures['heightCm'] : null
        );
    }

    /** « facteur d'agression 1,3 · 1650 kcal/j » ; null si le DER n'est pas renseigné. */
    private static function der(ClinicalImpression $impression): ?string
    {
        $parts = [];
        if ($impression->getAggressionFactor() !== null) {
            $parts[] = 'facteur d\'agression ' . self::frenchNumber($impression->getAggressionFactor());
        }
        if ($impression->getRestingEnergyExpenditure() !== null) {
            $parts[] = $impression->getRestingEnergyExpenditure() . ' kcal/j';
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Lignes « libellé : valeur » non vides, dans l'ordre donné.
     *
     * @param array<string, ?string> $values
     * @return list<array{label: string, value: string}>
     */
    private static function lines(array $values): array
    {
        $lines = [];
        foreach ($values as $label => $value) {
            if ($value !== null && trim($value) !== '') {
                $lines[] = ['label' => (string) $label, 'value' => $value];
            }
        }

        return $lines;
    }

    /** « 2026-10-14T14:00 » (champ datetime-local) vers une date ; null si invalide. */
    public static function parseDateTime(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::INPUT_DATE_FORMAT, $value);
        if ($date === false || $date->format(self::INPUT_DATE_FORMAT) !== $value || (int) $date->format('Y') < 2000) {
            return null;
        }

        return $date;
    }

    /** Nombre décimal saisi à la française ou non (« 1,3 », « 1.30 ») ; null si ce n'en est pas un. */
    private static function parseDecimal(string $value): ?float
    {
        $normalized = str_replace(',', '.', $value);

        return preg_match('/^-?\d{1,3}(\.\d{1,2})?$/', $normalized) === 1 ? (float) $normalized : null;
    }

    private static function frenchNumber(float $value): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }

    /**
     * Valeur texte d'un champ, sans espaces autour ; '' si absente ou d'un autre type.
     *
     * @param array<mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}

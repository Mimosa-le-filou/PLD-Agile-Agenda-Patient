<?php

declare(strict_types=1);

namespace Aura\Service;

use Aura\Dao\AuditEventDao;
use Aura\Dao\ClinicalImpressionDao;
use Aura\Dao\ReferenceDataDao;
use Aura\Dao\Transaction;
use Aura\Domain\AuditEvent;
use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalScales;
use Aura\Domain\ShockRoomAssessment;
use DateTimeImmutable;
use PDOException;

/**
 * Bilan spécialisé « Déchocage » d'un séjour (US-04) : admission en urgence vitale après une prise en charge
 * SMUR / SAMU. Création (UC2, sprint 4), modification avec concurrence optimiste (UC7) et suppression logique
 * (UC8, sprint 5). La lecture dans l'historique du dossier (UC6) passe par presentSections(), appelée par
 * EvaluationService::present().
 *
 * Un bilan = une évaluation ClinicalImpression de type SHOCK_ROOM (heure d'arrivée, histoire de la maladie,
 * conclusion, orientation) + son ShockRoomAssessment (45 champs du modèle v2), enregistrés ensemble.
 *
 * Règles :
 *  - le séjour doit exister et être en cours (dischargeDate IS NULL), sinon 404 ;
 *  - AUTHENTIFICATION FACTICE comme l'UC1 : médecin de la liste habilitée (RG5), mot de passe exigé mais non
 *    vérifié ; un praticien hors liste est refusé (403). Un externe peut préparer la saisie (matrice des
 *    habilitations : « assisté / sous validation ») : c'est le médecin qui valide qui signe le bilan ;
 *  - un seul bilan de déchocage actif par séjour (colonne générée shockRoomKey, contrainte
 *    uq_clinicalimpression_shockroom) : un second est refusé en 409, avant toute écriture, et la contrainte reste
 *    le dernier rempart si deux médecins valident au même moment ;
 *  - bornes cliniques (422) : Glasgow de 3 à 15 (ClinicalScales::GLASGOW), IGS II de 0 à 163
 *    (ClinicalScales::IGS2), ISS de 0 à 75 (ClinicalScales::ISS), durées, volumes et quantités ≥ 0 ; heure
 *    d'arrivée obligatoire, ni dans le futur ni avant l'admission ; bilan non vide ;
 *  - tout ou rien : évaluation, bilan et trace AuditEvent dans une seule transaction (Transaction::run()) ;
 *  - modification (UC7) : mêmes contrôles que la création ; le formulaire porte l'empreinte (version) des valeurs
 *    affichées. À l'enregistrement, le bilan est relu verrouillé (FOR UPDATE) et son empreinte recalculée : si
 *    elle a changé, un autre praticien l'a modifié entre-temps (409, rien n'est écrit). Les UPDATE de
 *    l'évaluation et du bilan portent en plus la clause « valeurs encore égales à celles lues ». Une trace
 *    AuditEvent par champ modifié (oldValue, newValue) ; le médecin signataire du bilan (RG10) ne change pas ;
 *  - suppression (UC8, RG10) : aucune requête DELETE ; removedAt = maintenant sur l'évaluation, trace
 *    d'annulation dans AuditEvent ; la colonne shockRoomKey libère la place d'un nouveau bilan sur le séjour.
 *
 * validate() est pure (horloge injectée). Les erreurs sont indexées par nom de champ du formulaire
 * (public/js/form.js les affiche sous le champ), EvaluationService::FORM_ERROR pour une erreur hors champ.
 */
class ShockRoomService
{
    /** Clé d'erreur hors champ (affichée près du bouton d'envoi et dans le récapitulatif). */
    public const FORM_ERROR = EvaluationService::FORM_ERROR;

    /** Longueur maximale d'un champ de texte libre (colonne TEXT), comme l'évaluation classique. */
    public const TEXT_MAX_LENGTH = EvaluationService::TEXT_MAX_LENGTH;

    /** Longueur maximale de la description d'une région du bilan lésionnel (JSON lesionDetails). */
    public const LESION_MAX_LENGTH = 500;

    /** Avance tolérée sur l'horloge du serveur pour l'heure d'arrivée (montre du poste un peu en avance). */
    private const FUTURE_TOLERANCE = '+5 minutes';

    /** Pseudo-champ de la trace AuditEvent écrite à la création (même valeur que l'évaluation classique). */
    public const AUDIT_FIELD_CREATED = EvaluationService::AUDIT_FIELD_CREATED;

    /**
     * Orientations proposées (suggestions, saisie libre possible) : celles de la spécification UC2 (« bloc,
     * réanimation, scanner ») ; la colonne orientation est un VARCHAR(200).
     */
    public const ORIENTATIONS = ['Bloc opératoire', 'Réanimation', 'Scanner'];

    public const CONFLICT_MESSAGE = 'Un bilan de déchocage est déjà enregistré pour ce séjour : il ne peut y en '
        . 'avoir qu\'un seul actif. Complétez ou corrigez le bilan existant plutôt que d\'en créer un second.';

    public const EMPTY_MESSAGE = 'Le bilan est vide : renseignez au moins un élément (relève SMUR, examen clinique, '
        . 'bilans, avis ou conclusion) en plus de l\'heure d\'arrivée.';

    /** Pseudo-champ de la trace AuditEvent écrite à la suppression logique (UC8, même valeur que l'UC5). */
    public const AUDIT_FIELD_REMOVED = EvaluationService::AUDIT_FIELD_REMOVED;

    /** Conflit d'édition (UC7, 409) : le bilan a changé depuis l'ouverture du formulaire. */
    public const EDIT_CONFLICT_MESSAGE = 'Ce bilan de déchocage a été modifié par un autre praticien depuis '
        . 'l\'ouverture du formulaire. Rechargez-le pour voir les données à jour, puis refaites vos corrections.';
    public const NO_CHANGE_MESSAGE = 'Aucune modification à enregistrer : les valeurs sont celles du bilan.';
    public const VERSION_MISSING_MESSAGE = 'Version du bilan inconnue : rechargez la page avant de le modifier.';
    public const AUTH_ERROR_FORBIDDEN_CHANGE = 'Seul un médecin habilité peut modifier ou supprimer un bilan de '
        . 'déchocage.';

    /**
     * Champs du formulaire, dans l'ordre de l'écran du service (captures du 24/11/2026) : nom du champ => libellé,
     * type et contraintes. Types : datetime, select, text / textarea (max : longueur), int / decimal (min, max,
     * unité). Le nom est celui de la colonne (ShockRoomAssessment::FIELDS ou ClinicalImpression pour
     * effectiveDateTime, description, summary, orientation) ; le bilan lésionnel est saisi région par région
     * (LESIONS, champs lesions[région]).
     *
     * Bornes : Glasgow, IGS II et ISS sont les bornes officielles des échelles (sources dans ClinicalScales).
     * Les bornes hautes des durées, constantes, volumes et quantités sont des garde-fous contre les fautes de
     * frappe (1440 min = 24 h, PAS 300 mmHg…), à faire valider par le service ; la borne basse 0 est celle de la
     * spécification (« durées / volumes ≥ 0 »).
     */
    public const FIELDS = [
        'effectiveDateTime' => ['label' => 'Date et heure d\'arrivée au déchocage', 'type' => 'datetime'],
        'arrivalGrade' => ['label' => 'Grade à l\'arrivée', 'type' => 'select'],
        'traumaType' => ['label' => 'Type de traumatisme', 'type' => 'text', 'max' => 100],
        'traumaMechanism' => ['label' => 'Mécanisme', 'type' => 'text', 'max' => 200],
        'originService' => ['label' => 'Service de provenance', 'type' => 'text', 'max' => 100],
        'antithromboticTreatment' => ['label' => 'Antithrombotique', 'type' => 'text', 'max' => 200],
        'smurDurationMinutes' => [
            'label' => 'Durée prise en charge SMUR', 'type' => 'int', 'min' => 0, 'max' => 1440, 'unit' => 'min',
        ],
        'initialSystolicBp' => [
            'label' => 'Tension artérielle systolique initiale', 'type' => 'int', 'min' => 0, 'max' => 300,
            'unit' => 'mmHg',
        ],
        'initialRespiratoryRate' => [
            'label' => 'Fréquence respiratoire initiale', 'type' => 'int', 'min' => 0, 'max' => 80,
            'unit' => 'cycles/min',
        ],
        'glasgowScore' => [
            'label' => 'Score de Glasgow', 'type' => 'int',
            'min' => ClinicalScales::GLASGOW['min'], 'max' => ClinicalScales::GLASGOW['max'], 'unit' => '',
        ],
        'hemocue1' => ['label' => 'Hémocue n° 1', 'type' => 'decimal', 'min' => 0, 'max' => 25, 'unit' => 'g/dL'],
        'hemocue2' => ['label' => 'Hémocue n° 2', 'type' => 'decimal', 'min' => 0, 'max' => 25, 'unit' => 'g/dL'],
        'smurTreatments' => ['label' => 'Traitements SMUR', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'crystalloidsVolumeMl' => [
            'label' => 'Quantité cristalloïdes', 'type' => 'int', 'min' => 0, 'max' => 20000, 'unit' => 'mL',
        ],
        'colloidsVolumeMl' => [
            'label' => 'Quantité colloïdes', 'type' => 'int', 'min' => 0, 'max' => 20000, 'unit' => 'mL',
        ],
        'mannitol20VolumeMl' => [
            'label' => 'Quantité mannitol 20 %', 'type' => 'int', 'min' => 0, 'max' => 20000, 'unit' => 'mL',
        ],
        'aminesType' => ['label' => 'Type d\'amines', 'type' => 'text', 'max' => 100],
        'description' => ['label' => 'Histoire de la maladie', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'shockRoomDurationMinutes' => [
            'label' => 'Durée prise en charge déchocage', 'type' => 'int', 'min' => 0, 'max' => 1440, 'unit' => 'min',
        ],
        'seniorIntensivist' => ['label' => 'Réanimateur sénior', 'type' => 'text', 'max' => 100],
        'icuResident' => ['label' => 'Interne réanimation', 'type' => 'text', 'max' => 100],
        'medicalStudent' => ['label' => 'Externe déchocage', 'type' => 'text', 'max' => 100],
        'leftPupil' => ['label' => 'Pupille gauche', 'type' => 'text', 'max' => 100],
        'rightPupil' => ['label' => 'Pupille droite', 'type' => 'text', 'max' => 100],
        'capillaryRefillSeconds' => [
            'label' => 'Temps de recoloration cutanée (TRC)', 'type' => 'decimal', 'min' => 0, 'max' => 20,
            'unit' => 's',
        ],
        'clinicalExamNote' => [
            'label' => 'Examen clinique au déchocage', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH,
        ],
        'efastResult' => ['label' => 'eFAST', 'type' => 'text', 'max' => 200],
        'transcranialDoppler' => ['label' => 'Doppler transcrânien', 'type' => 'text', 'max' => 200],
        'chestXray' => ['label' => 'Radio thorax', 'type' => 'text', 'max' => 200],
        'pelvisXray' => ['label' => 'Radio bassin', 'type' => 'text', 'max' => 200],
        'rbcUnits' => ['label' => 'Quantité CGR', 'type' => 'int', 'min' => 0, 'max' => 100, 'unit' => 'unités'],
        'ffpUnits' => ['label' => 'Quantité de PFC', 'type' => 'int', 'min' => 0, 'max' => 100, 'unit' => 'unités'],
        'otherBloodProducts' => [
            'label' => 'Autres produits sanguins (PPSB et fibrinogène)', 'type' => 'text', 'max' => 200,
        ],
        'cutaneousWounds' => ['label' => 'Plaies cutanées', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'issScore' => [
            'label' => 'Injury Severity Score (ISS)', 'type' => 'int',
            'min' => ClinicalScales::ISS['min'], 'max' => ClinicalScales::ISS['max'], 'unit' => '',
        ],
        'ctScanAssessment' => [
            'label' => 'Bilan scannographique', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH,
        ],
        'otherImaging' => ['label' => 'Imagerie autre', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'rotemResult' => ['label' => 'ROTEM', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'abnormalBiology' => [
            'label' => 'Bilans biologiques anormaux', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH,
        ],
        'visceralConsult' => ['label' => 'Avis viscéral', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'orthopedicConsult' => [
            'label' => 'Avis orthopédique', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH,
        ],
        'neurosurgicalConsult' => [
            'label' => 'Avis neurochirurgical', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH,
        ],
        'vascularConsult' => ['label' => 'Avis vasculaire', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'otherConsults' => ['label' => 'Avis autres', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'summary' => ['label' => 'Conclusion', 'type' => 'textarea', 'max' => self::TEXT_MAX_LENGTH],
        'orientation' => ['label' => 'Orientation post déchocage', 'type' => 'text', 'max' => 200],
        'igs2Score' => [
            'label' => 'Score IGS II', 'type' => 'int',
            'min' => ClinicalScales::IGS2['min'], 'max' => ClinicalScales::IGS2['max'], 'unit' => 'points',
        ],
    ];

    /** Pseudo-champ des sections : la place des régions du bilan lésionnel (champs lesions[région]). */
    public const LESIONS = 'lesions';

    /**
     * Les 4 blocs repliables de la spécification UC2, chacun découpé en groupes repris des titres de l'écran du
     * service : identifiant => [titre, [titre du groupe => champs de FIELDS (ou LESIONS)]].
     */
    public const SECTIONS = [
        'context' => ['title' => 'Contexte et relève SMUR / SAMU', 'groups' => [
            'Observation médicale' => [
                'effectiveDateTime', 'arrivalGrade', 'traumaType', 'traumaMechanism', 'originService',
                'antithromboticTreatment',
            ],
            'Prise en charge SMUR' => [
                'smurDurationMinutes', 'initialSystolicBp', 'initialRespiratoryRate', 'glasgowScore', 'hemocue1',
                'hemocue2', 'smurTreatments', 'crystalloidsVolumeMl', 'colloidsVolumeMl', 'mannitol20VolumeMl',
                'aminesType', 'description',
            ],
        ]],
        'team' => ['title' => 'Équipe et examen clinique au déchocage', 'groups' => [
            'Prise en charge au déchocage' => [
                'shockRoomDurationMinutes', 'seniorIntensivist', 'icuResident', 'medicalStudent', 'leftPupil',
                'rightPupil', 'capillaryRefillSeconds', 'clinicalExamNote', 'efastResult', 'transcranialDoppler',
                'chestXray', 'pelvisXray', 'rbcUnits', 'ffpUnits', 'otherBloodProducts',
            ],
            'Bilan lésionnel complet' => [self::LESIONS, 'cutaneousWounds', 'issScore'],
        ]],
        'workup' => ['title' => 'Bilans paracliniques et avis extérieurs', 'groups' => [
            'Bilan paraclinique' => ['ctScanAssessment', 'otherImaging', 'rotemResult', 'abnormalBiology'],
            'Avis extérieurs' => [
                'visceralConsult', 'orthopedicConsult', 'neurosurgicalConsult', 'vascularConsult', 'otherConsults',
            ],
        ]],
        'conclusion' => ['title' => 'Conclusion et score IGS II', 'groups' => [
            'Conclusion et orientation' => ['summary', 'orientation', 'igs2Score'],
        ]],
    ];

    /** Colonnes de ClinicalImpression saisies par le bilan ; les autres champs vont dans ShockRoomAssessment. */
    private const IMPRESSION_FIELDS = ['effectiveDateTime', 'description', 'summary', 'orientation'];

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
     * Saisie vide du formulaire, dans la forme lue par le contrôleur : tous les champs à '', heure d'arrivée à
     * maintenant, une entrée par région du bilan lésionnel.
     *
     * @return array<string, mixed>
     */
    public function emptyInput(): array
    {
        $input = array_fill_keys(array_keys(self::FIELDS), '');
        $input['effectiveDateTime'] = $this->now->format(EvaluationService::INPUT_DATE_FORMAT);
        $input[self::LESIONS] = array_fill_keys(array_keys(ShockRoomAssessment::LESION_REGIONS), '');

        return $input + ['idPractitioner' => '', 'password' => ''];
    }

    /**
     * Champs du formulaire, dans l'ordre de l'écran, régions du bilan lésionnel comprises : nom du champ =>
     * spécification (FIELDS ; text de LESION_MAX_LENGTH pour une région « lesions[head] »). Pure.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function formFields(): array
    {
        $fields = [];
        foreach (self::SECTIONS as $section) {
            foreach ($section['groups'] as $names) {
                foreach ($names as $name) {
                    if ($name !== self::LESIONS) {
                        $fields[$name] = self::FIELDS[$name];
                        continue;
                    }
                    foreach (ShockRoomAssessment::LESION_REGIONS as $region => $label) {
                        $fields[self::lesionField($region)] = [
                            'label' => $label, 'type' => 'text', 'max' => self::LESION_MAX_LENGTH,
                        ];
                    }
                }
            }
        }

        return $fields;
    }

    /** Nom du champ de formulaire d'une région du bilan lésionnel : « lesions[head] ». */
    public static function lesionField(string $region): string
    {
        return self::LESIONS . '[' . $region . ']';
    }

    /**
     * Contrôle pur d'une saisie (sans l'authentification, vérifiée par create()) : erreurs indexées par nom de
     * champ du formulaire, [] si tout est valide. Champs attendus : ceux de emptyInput() (chaînes, '' = non
     * renseigné).
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function validate(array $input): array
    {
        $errors = [];
        $filled = false;
        foreach (self::formFields() as $name => $spec) {
            $value = self::value($input, $name);
            if ($name !== 'effectiveDateTime' && $value !== '') {
                $filled = true;
            }
            $error = $this->checkField($spec, $value);
            if ($error !== null) {
                $errors[$name] = $error;
            }
        }
        if (!$filled) {
            $errors[self::FORM_ERROR] = self::EMPTY_MESSAGE;
        }

        return $errors;
    }

    /**
     * UC2 : enregistre le bilan de déchocage du séjour (ClinicalImpression SHOCK_ROOM + ShockRoomAssessment) au
     * nom du médecin authentifié (factice) et le trace dans AuditEvent ; renvoie l'identifiant de l'évaluation.
     *
     * @param array<string, mixed> $input saisie (voir validate()) avec idPractitioner et password
     * @throws EvaluationRejected 404 séjour inexistant ou clos, 403 praticien non habilité, 409 bilan de déchocage
     *                            déjà actif sur le séjour, 422 saisie invalide ; rien n'est écrit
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
                [self::FORM_ERROR => 'Ce séjour est clos : on ne peut plus y ajouter de bilan de déchocage.'],
                EvaluationRejected::NOT_FOUND
            );
        }

        $idPractitioner = self::text($input, 'idPractitioner');
        if ($idPractitioner !== '' && !isset($this->doctors()[$idPractitioner])) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => 'Ce praticien n\'est pas habilité à enregistrer un bilan de déchocage.'],
                EvaluationRejected::FORBIDDEN
            );
        }
        if ($this->clinicalImpressionDao->findActiveShockRoomId($idEpisodeOfCare) !== null) {
            throw self::conflict();
        }

        $errors = $this->checkContext($input, $record, $this->validate($input));
        $effective = EvaluationService::parseDateTime(self::text($input, 'effectiveDateTime'));
        if ($errors !== [] || $effective === null) {
            throw new EvaluationRejected($errors);
        }

        $impression = self::build($idEpisodeOfCare, $idPractitioner, $effective, $input);
        $author = mb_substr(
            ($this->doctors()[$idPractitioner] ?? $idPractitioner) . ' (médecin, authentification factice)',
            0,
            100
        );

        try {
            return $this->transaction->run(function () use ($impression, $author): string {
                $id = $this->clinicalImpressionDao->insert($impression);
                $this->auditEventDao->insert(new AuditEvent(
                    idAuditEvent: null,
                    entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                    entityId: $id,
                    field: self::AUDIT_FIELD_CREATED,
                    oldValue: null,
                    newValue: ClinicalImpression::KIND_SHOCK_ROOM,
                    author: $author,
                    detail: mb_substr(sprintf(
                        'Bilan de déchocage du %s, séjour %d%s',
                        $impression->getEffectiveDateTime()->format('d/m/Y H:i'),
                        $impression->getIdEpisodeOfCare(),
                        self::auditSummary($impression)
                    ), 0, 200)
                ));

                return $id;
            });
        } catch (PDOException $e) {
            // Deux médecins valident un bilan au même moment : la contrainte d'unicité refuse le second (1062).
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'shockroom')) {
                throw self::conflict();
            }
            throw $e;
        }
    }

    /**
     * UC7 : modifie un bilan de déchocage actif au nom du médecin authentifié (factice) et trace chaque champ
     * modifié dans AuditEvent (oldValue → newValue). Saisie : celle de create() plus « version », l'empreinte des
     * valeurs affichées dans le formulaire (editForm()).
     *
     * @param array<string, mixed> $input
     * @return array{idEpisodeOfCare: int, changes: int} séjour du bilan et nombre de champs modifiés
     * @throws EvaluationRejected 404 bilan inexistant, supprimé ou évaluation classique ; 403 praticien non
     *                            habilité ; 409 bilan modifié entre-temps ; 422 saisie invalide ou aucune
     *                            modification. Rien n'est écrit.
     */
    public function update(string $idClinicalImpression, array $input): array
    {
        $impression = $this->activeShockRoom($idClinicalImpression);
        $idEpisodeOfCare = $impression->getIdEpisodeOfCare();
        $record = $this->patientRecordService->record($idEpisodeOfCare);
        if ($record === null) {
            throw self::notFound($idClinicalImpression);
        }

        $idPractitioner = $this->authenticatedDoctor($input);
        $errors = $this->checkContext($input, $record, $this->validate($input));
        $version = self::text($input, 'version');
        if ($version === '' && !isset($errors[self::FORM_ERROR])) {
            $errors[self::FORM_ERROR] = self::VERSION_MISSING_MESSAGE;
        }
        $effective = EvaluationService::parseDateTime(self::text($input, 'effectiveDateTime'));
        if ($errors !== [] || $effective === null) {
            throw new EvaluationRejected($errors);
        }

        $wanted = self::normalized($input);
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use (
            $idClinicalImpression,
            $idEpisodeOfCare,
            $input,
            $version,
            $wanted,
            $effective,
            $author
        ): array {
            // Relecture verrouillée : personne ne peut modifier le bilan entre la comparaison et l'écriture.
            $current = $this->clinicalImpressionDao->findForUpdate($idClinicalImpression);
            if ($current === null || !$current->isShockRoom()) {
                throw new EvaluationRejected(
                    [self::FORM_ERROR => 'Ce bilan de déchocage a été supprimé entre-temps : il ne peut plus être '
                        . 'modifié.'],
                    EvaluationRejected::NOT_FOUND
                );
            }
            $currentValues = self::normalized(self::toInput($current));
            if (!hash_equals(self::fingerprint(self::toInput($current)), $version)) {
                throw self::editConflict();
            }
            $changes = [];
            foreach ($wanted as $field => $value) {
                if (($currentValues[$field] ?? '') !== $value) {
                    $changes[$field] = [$currentValues[$field] ?? '', $value];
                }
            }
            if ($changes === []) {
                throw new EvaluationRejected([self::FORM_ERROR => self::NO_CHANGE_MESSAGE]);
            }

            $updated = self::build($idEpisodeOfCare, $current->getIdPractitioner(), $effective, $input, $current);
            $headerChanged = array_intersect(array_keys($changes), self::IMPRESSION_FIELDS) !== [];
            if ($headerChanged && !$this->clinicalImpressionDao->update($updated, $current)) {
                throw self::editConflict();
            }
            $assessmentChanged = array_diff(array_keys($changes), self::IMPRESSION_FIELDS) !== [];
            $before = $current->getShockRoomAssessment();
            $after = $updated->getShockRoomAssessment();
            if (
                $assessmentChanged
                && ($before === null || $after === null
                    || !$this->clinicalImpressionDao->updateShockRoomAssessment($after, $before))
            ) {
                throw self::editConflict();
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
                    detail: mb_substr('Modification du bilan de déchocage : ' . self::fieldLabel($field), 0, 200)
                ));
            }

            return ['idEpisodeOfCare' => $idEpisodeOfCare, 'changes' => count($changes)];
        });
    }

    /**
     * UC8 : suppression logique d'un bilan de déchocage saisi par erreur (RG10). Aucune requête DELETE :
     * removedAt = maintenant sur l'évaluation (son bilan la suit) et trace d'annulation dans AuditEvent (motif
     * facultatif). Le bilan disparaît de l'historique mais reste en base ; la place est libérée (shockRoomKey) :
     * un nouveau bilan peut être saisi sur le séjour.
     *
     * @param array<string, mixed> $input idPractitioner, password (authentification factice), reason (facultatif)
     * @return array{idEpisodeOfCare: int, effectiveDateTime: string}
     * @throws EvaluationRejected 404 bilan inexistant ou déjà supprimé ; 403 praticien non habilité ; 422
     *                            médecin, mot de passe ou motif invalide. Rien n'est écrit.
     */
    public function softDelete(string $idClinicalImpression, array $input): array
    {
        $this->activeShockRoom($idClinicalImpression);
        $idPractitioner = $this->authenticatedDoctor($input);

        $errors = [];
        if ($idPractitioner === '') {
            $errors['idPractitioner'] = 'Choisissez le médecin qui supprime le bilan.';
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = EvaluationService::AUTH_ERROR_PASSWORD;
        }
        $reason = self::text($input, 'reason');
        if (mb_strlen($reason) > EvaluationService::REASON_MAX_LENGTH) {
            $errors['reason'] = sprintf('Motif : %d caractères au plus.', EvaluationService::REASON_MAX_LENGTH);
        }
        if ($errors !== []) {
            throw new EvaluationRejected($errors);
        }
        $author = $this->authorLabel($idPractitioner);

        return $this->transaction->run(function () use ($idClinicalImpression, $reason, $author): array {
            $current = $this->clinicalImpressionDao->findForUpdate($idClinicalImpression);
            if (
                $current === null
                || !$current->isShockRoom()
                || !$this->clinicalImpressionDao->softDelete($idClinicalImpression)
            ) {
                throw self::notFound($idClinicalImpression);
            }
            $effective = $current->getEffectiveDateTime()->format('d/m/Y H:i');
            $this->auditEventDao->insert(new AuditEvent(
                idAuditEvent: null,
                entity: AuditEvent::ENTITY_CLINICAL_IMPRESSION,
                entityId: $idClinicalImpression,
                field: self::AUDIT_FIELD_REMOVED,
                oldValue: ClinicalImpression::KIND_SHOCK_ROOM,
                newValue: null,
                author: $author,
                detail: mb_substr(sprintf(
                    'Suppression logique (RG10) du bilan de déchocage du %s, séjour %d%s',
                    $effective,
                    $current->getIdEpisodeOfCare(),
                    $reason === '' ? '' : ' ; motif : ' . $reason
                ), 0, 200)
            ));

            return ['idEpisodeOfCare' => $current->getIdEpisodeOfCare(), 'effectiveDateTime' => $effective];
        });
    }

    /**
     * Vue-modèle du formulaire de modification (GET /evaluations/shock-room/edit, UC7) : celle de form(),
     * pré-remplie avec les valeurs en base, plus le bilan modifié (auteur, dates, empreinte « version » pour la
     * concurrence optimiste, valeurs initiales « data-old »). null si le bilan n'existe pas, est supprimé ou n'est
     * pas un bilan de déchocage.
     *
     * $restoreEvent (retour PO du 02/12/2026, « revenir à une valeur depuis l'historique ») : identifiant d'une
     * trace de modification de CE bilan ; son ancienne valeur est replacée dans le formulaire (non enregistrée :
     * le médecin vérifie puis valide). form['restored'] décrit la valeur reprise, form['restoreError'] explique un
     * refus (trace inconnue ou d'une autre évaluation).
     *
     * @return array<string, mixed>|null
     */
    public function editForm(string $idClinicalImpression, ?int $restoreEvent = null): ?array
    {
        $impression = $this->clinicalImpressionDao->findById($idClinicalImpression);
        if ($impression === null || !$impression->isShockRoom()) {
            return null;
        }
        $form = $this->form($impression->getIdEpisodeOfCare());
        if ($form === null) {
            return null;
        }
        $values = self::toInput($impression);
        $names = $this->referenceDataDao->doctors();

        $form['values'] = $values + ['idPractitioner' => '', 'password' => ''];
        $form['evaluation'] = [
            'id' => $idClinicalImpression,
            'version' => self::fingerprint($values),
            'initialValues' => self::normalized($values),
            'practitioner' => $names[$impression->getIdPractitioner()] ?? $impression->getIdPractitioner(),
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format('d/m/Y à H:i'),
            'recordedAt' => $impression->getRecordedAt()?->format('d/m/Y à H:i'),
        ];
        if ($restoreEvent !== null) {
            $form = EvaluationService::restoredValue(
                $this->auditEventDao->findById($restoreEvent),
                $idClinicalImpression,
                array_keys(self::formFields()),
                $form['values'],
                [self::class, 'fieldLabel'],
                [self::class, 'trailValue']
            ) + $form;
        }

        return $form;
    }

    /**
     * Empreinte de version d'une saisie (UC7) : SHA-256 des champs du formulaire normalisés (normalized()). Deux
     * états identiques ont la même empreinte ; tout changement d'un champ la modifie. Pure.
     *
     * @param array<string, mixed> $input
     */
    public static function fingerprint(array $input): string
    {
        return hash('sha256', json_encode(self::normalized($input), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Saisie normalisée à plat, dans l'ordre de l'écran : nom du champ du formulaire (« glasgowScore »,
     * « lesions[head] ») => valeur. Textes sans espaces autour, nombres réécrits (« 045 » → « 45 »,
     * « 13.2 » → « 13,2 ») pour qu'une même valeur saisie autrement ne compte pas comme une modification. Pure.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function normalized(array $input): array
    {
        $result = [];
        foreach (self::formFields() as $name => $spec) {
            $value = self::value($input, $name);
            if ($value !== '' && in_array($spec['type'], ['int', 'decimal'], true)) {
                $number = self::parseNumber($spec['type'], $value);
                if ($number !== null) {
                    $value = $spec['type'] === 'int' ? (string) $number : self::frenchNumber((float) $number);
                }
            }
            $result[$name] = $value;
        }

        return $result;
    }

    /** Libellé lisible d'un champ du formulaire (traces et suivi des modifications) ; le nom s'il est inconnu. */
    public static function fieldLabel(string $field): string
    {
        $fields = self::formFields();
        if (str_starts_with($field, self::LESIONS . '[') && isset($fields[$field])) {
            return 'Bilan lésionnel : ' . $fields[$field]['label'];
        }

        return $fields[$field]['label'] ?? $field;
    }

    /**
     * Valeur tracée telle qu'on la lit à l'écran (suivi des modifications) : date à la française, libellé du
     * grade, nombre avec son unité ; null si vide.
     */
    public static function trailValue(string $field, ?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if ($field === 'effectiveDateTime') {
            return EvaluationService::parseDateTime($value)?->format('d/m/Y à H:i') ?? $value;
        }

        return isset(self::formFields()[$field]) ? self::display($field, $value) : $value;
    }

    /**
     * Vue-modèle du formulaire de création (GET /evaluations/shock-room/new) : bandeau (RG2), séjour, rappel du
     * dossier (antécédents, traitement en cours : l'écran du service les montre en tête du bilan), médecins
     * habilités, bilan déjà actif éventuel (identifiant, sinon null), saisie par défaut. null si le séjour
     * n'existe pas.
     *
     * @return array<string, mixed>|null
     */
    public function form(int $idEpisodeOfCare): ?array
    {
        $record = $this->patientRecordService->record($idEpisodeOfCare);
        if ($record === null) {
            return null;
        }
        $history = $record['partValues']['history'] ?? [];

        return [
            'banner' => $record['banner'],
            'episodeOfCare' => $record['episodeOfCare'],
            'idEpisodeOfCare' => $idEpisodeOfCare,
            'isOpen' => $record['episodeOfCare']['ongoing'],
            'existingShockRoom' => $this->clinicalImpressionDao->findActiveShockRoomId($idEpisodeOfCare),
            'reminders' => [
                'ATCD médicaux' => self::nullable((string) ($history['medicalHistory'] ?? '')),
                'ATCD chirurgicaux' => self::nullable((string) ($history['surgicalHistory'] ?? '')),
                'Traitement en cours' => self::nullable((string) ($history['currentTreatment'] ?? '')),
            ],
            'doctors' => $this->doctors(),
            'values' => $this->emptyInput(),
        ];
    }

    /**
     * Lecture seule d'un bilan dans l'historique du dossier (UC6) : un bloc par groupe de l'écran du service
     * (observation médicale, prise en charge SMUR, au déchocage, bilan lésionnel, bilan paraclinique, avis
     * extérieurs, conclusion), lignes « libellé : valeur » non vides, unités et libellés des listes. Pure.
     *
     * @return list<array{title: string, lines: list<array{label: string, value: string}>}>
     */
    public static function presentSections(ClinicalImpression $impression): array
    {
        $values = self::toInput($impression);
        $fields = self::formFields();
        $sections = [];
        foreach (self::SECTIONS as $section) {
            foreach ($section['groups'] as $title => $names) {
                $lines = [];
                if ($title === 'Observation médicale') {
                    $lines[] = [
                        'label' => 'Arrivée au déchocage',
                        'value' => $impression->getEffectiveDateTime()->format('d/m/Y à H:i'),
                    ];
                    $recordedAt = $impression->getRecordedAt();
                    if ($recordedAt !== null) {
                        $lines[] = ['label' => 'Saisie', 'value' => $recordedAt->format('d/m/Y à H:i')];
                    }
                }
                foreach ($names as $name) {
                    $names = $name === self::LESIONS
                        ? array_map([self::class, 'lesionField'], array_keys(ShockRoomAssessment::LESION_REGIONS))
                        : [$name];
                    foreach ($names as $field) {
                        if ($field === 'effectiveDateTime') {
                            continue;
                        }
                        $display = self::display($field, self::value($values, $field));
                        if ($display !== null) {
                            $lines[] = ['label' => $fields[$field]['label'], 'value' => $display];
                        }
                    }
                }
                if ($lines !== []) {
                    $sections[] = ['title' => $title, 'lines' => $lines];
                }
            }
        }

        return $sections;
    }

    /**
     * Résumé d'une ligne d'un bilan pour l'historique : la conclusion si elle est saisie, sinon grade, Glasgow et
     * orientation. null si rien de cela n'est renseigné. Pure.
     */
    public static function headline(ClinicalImpression $impression): ?string
    {
        if ($impression->getSummary() !== null) {
            return $impression->getSummary();
        }
        $assessment = $impression->getShockRoomAssessment();
        $grade = $assessment?->getArrivalGrade();
        $parts = array_filter([
            $grade === null ? null : (ClinicalScales::ARRIVAL_GRADES[$grade] ?? $grade),
            $assessment?->getGlasgowScore() === null ? null : 'Glasgow ' . $assessment->getGlasgowScore(),
            $impression->getOrientation() === null ? null : 'Orientation : ' . $impression->getOrientation(),
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Saisie du formulaire (forme de emptyInput(), sans l'authentification) qui reproduit un bilan enregistré :
     * base de la lecture seule, du pré-remplissage de la modification (UC7) et de son empreinte. Pure.
     *
     * @return array<string, mixed>
     */
    public static function toInput(ClinicalImpression $impression): array
    {
        $assessment = $impression->getShockRoomAssessment();
        $input = [
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format(EvaluationService::INPUT_DATE_FORMAT),
            'description' => $impression->getDescription() ?? '',
            'summary' => $impression->getSummary() ?? '',
            'orientation' => $impression->getOrientation() ?? '',
        ];
        foreach (array_keys(self::FIELDS) as $field) {
            if (in_array($field, self::IMPRESSION_FIELDS, true)) {
                continue;
            }
            $value = $assessment?->{'get' . ucfirst($field)}();
            $input[$field] = match (true) {
                $value === null => '',
                is_float($value) => self::frenchNumber($value),
                default => (string) $value,
            };
        }
        $lesions = $assessment?->getLesionDetails() ?? [];
        $input[self::LESIONS] = [];
        foreach (array_keys(ShockRoomAssessment::LESION_REGIONS) as $region) {
            $input[self::LESIONS][$region] = is_string($lesions[$region] ?? null) ? $lesions[$region] : '';
        }

        return $input;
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
     * Erreur d'un champ, ou null s'il est valide ('' = non renseigné, toujours valide sauf l'heure d'arrivée).
     *
     * @param array<string, mixed> $spec entrée de formFields()
     */
    private function checkField(array $spec, string $value): ?string
    {
        if ($spec['type'] === 'datetime') {
            $date = EvaluationService::parseDateTime($value);

            return match (true) {
                $value === '' => 'La date et l\'heure d\'arrivée au déchocage sont obligatoires.',
                $date === null => 'Date et heure invalides (format attendu : JJ/MM/AAAA HH:MM).',
                $date > $this->now->modify(self::FUTURE_TOLERANCE)
                    => 'L\'arrivée au déchocage ne peut pas être datée dans le futur.',
                default => null,
            };
        }
        if ($value === '') {
            return null;
        }

        return match ($spec['type']) {
            'select' => isset(ClinicalScales::ARRIVAL_GRADES[$value]) ? null : 'Valeur hors de la liste.',
            'int', 'decimal' => self::checkNumber($spec, $value),
            default => mb_strlen($value) > $spec['max']
                ? sprintf('%d caractères au plus.', $spec['max'])
                : null,
        };
    }

    /**
     * Nombre entier (int) ou décimal à un chiffre après la virgule (decimal, virgule ou point), dans ses bornes.
     *
     * @param array<string, mixed> $spec
     */
    private static function checkNumber(array $spec, string $value): ?string
    {
        $number = self::parseNumber($spec['type'], $value);
        if ($number === null) {
            $negative = preg_match('/^-\s*\d/', $value) === 1;

            return match (true) {
                $negative => 'La valeur ne peut pas être négative.',
                $spec['type'] === 'int' => 'Saisissez un nombre entier.',
                default => 'Saisissez un nombre, par exemple 11,5.',
            };
        }
        if ($number < $spec['min'] || $number > $spec['max']) {
            return sprintf(
                'La valeur doit être comprise entre %s et %s%s.',
                self::frenchNumber((float) $spec['min']),
                self::frenchNumber((float) $spec['max']),
                $spec['unit'] === '' ? '' : ' ' . $spec['unit']
            );
        }

        return null;
    }

    /** Entier positif ou décimal positif (un chiffre après la virgule) ; null si la saisie n'en est pas un. */
    private static function parseNumber(string $type, string $value): int|float|null
    {
        if ($type === 'int') {
            return preg_match('/^\d{1,6}$/', $value) === 1 ? (int) $value : null;
        }
        $normalized = str_replace(',', '.', $value);

        return preg_match('/^\d{1,4}(\.\d)?$/', $normalized) === 1 ? (float) $normalized : null;
    }

    /**
     * Contrôles qui s'ajoutent à validate() : arrivée non antérieure à l'admission, médecin et mot de passe de
     * l'authentification factice renseignés.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $record PatientRecordService::record()
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private function checkContext(array $input, array $record, array $errors): array
    {
        $effective = EvaluationService::parseDateTime(self::text($input, 'effectiveDateTime'));
        $admission = DateTimeImmutable::createFromFormat('!d/m/Y H:i', $record['episodeOfCare']['admissionDate']);
        $beforeAdmission = $effective !== null && $admission !== false && $effective < $admission;
        if (!isset($errors['effectiveDateTime']) && $beforeAdmission) {
            $errors['effectiveDateTime'] = sprintf(
                'L\'arrivée au déchocage ne peut pas précéder l\'admission (%s).',
                $record['episodeOfCare']['admissionDate']
            );
        }
        if (self::text($input, 'idPractitioner') === '') {
            $errors['idPractitioner'] = 'Choisissez le médecin qui enregistre le bilan.';
        }
        if (trim(is_string($input['password'] ?? null) ? $input['password'] : '') === '') {
            $errors['password'] = EvaluationService::AUTH_ERROR_PASSWORD;
        }

        return $errors;
    }

    /**
     * Bilan (non enregistré) à partir d'une saisie validée : champs vides à null, nombres convertis, régions du
     * bilan lésionnel renseignées seulement. Modification (UC7, $current) : l'évaluation et son bilan gardent
     * leurs identifiants et l'heure de saisie.
     *
     * @param array<string, mixed> $input
     */
    private static function build(
        int $idEpisodeOfCare,
        string $idPractitioner,
        DateTimeImmutable $effective,
        array $input,
        ?ClinicalImpression $current = null
    ): ClinicalImpression {
        $arguments = [];
        foreach (ShockRoomAssessment::FIELDS as $field => $type) {
            if ($type === 'array') {
                continue;
            }
            $value = self::text($input, $field);
            $arguments[$field] = match (true) {
                $value === '' => null,
                $type === 'int' => (int) $value,
                $type === 'float' => (float) str_replace(',', '.', $value),
                default => $value,
            };
        }
        $lesions = [];
        foreach (array_keys(ShockRoomAssessment::LESION_REGIONS) as $region) {
            $value = self::value($input, self::lesionField($region));
            if ($value !== '') {
                $lesions[$region] = $value;
            }
        }
        $arguments['lesionDetails'] = $lesions;

        $currentAssessment = $current?->getShockRoomAssessment();

        return new ClinicalImpression(
            idClinicalImpression: $current?->getIdClinicalImpression(),
            idEpisodeOfCare: $idEpisodeOfCare,
            idPractitioner: $idPractitioner,
            kind: ClinicalImpression::KIND_SHOCK_ROOM,
            effectiveDateTime: $effective,
            description: self::nullable(self::text($input, 'description')),
            summary: self::nullable(self::text($input, 'summary')),
            orientation: self::nullable(self::text($input, 'orientation')),
            recordedAt: $current?->getRecordedAt(),
            shockRoomAssessment: new ShockRoomAssessment(
                $currentAssessment?->getIdShockRoomAssessment(),
                $currentAssessment?->getIdClinicalImpression() ?? '',
                ...$arguments
            )
        );
    }

    /**
     * Bilan de déchocage actif, sinon refus 404 (inexistant, supprimé, ou évaluation classique : UC4 / UC5).
     *
     * @throws EvaluationRejected
     */
    private function activeShockRoom(string $idClinicalImpression): ClinicalImpression
    {
        $impression = $this->clinicalImpressionDao->findById($idClinicalImpression);
        if ($impression === null || !$impression->isShockRoom()) {
            throw self::notFound($idClinicalImpression);
        }

        return $impression;
    }

    /**
     * Médecin choisi dans la fenêtre d'authentification factice ('' si aucun) ; refus 403 s'il n'est pas dans la
     * liste des médecins habilités (RG5).
     *
     * @param array<string, mixed> $input
     * @throws EvaluationRejected
     */
    private function authenticatedDoctor(array $input): string
    {
        $idPractitioner = self::text($input, 'idPractitioner');
        if ($idPractitioner !== '' && !isset($this->doctors()[$idPractitioner])) {
            throw new EvaluationRejected(
                [self::FORM_ERROR => self::AUTH_ERROR_FORBIDDEN_CHANGE],
                EvaluationRejected::FORBIDDEN
            );
        }

        return $idPractitioner;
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

    private static function notFound(string $idClinicalImpression): EvaluationRejected
    {
        return new EvaluationRejected(
            [self::FORM_ERROR => sprintf(
                'Aucun bilan de déchocage actif ne porte l\'identifiant « %s » : il n\'existe pas ou a été '
                . 'supprimé.',
                $idClinicalImpression
            )],
            EvaluationRejected::NOT_FOUND
        );
    }

    private static function editConflict(): EvaluationRejected
    {
        return new EvaluationRejected([self::FORM_ERROR => self::EDIT_CONFLICT_MESSAGE], EvaluationRejected::CONFLICT);
    }

    /** « : grade B, Glasgow 15, IGS II 32, orientation Bloc opératoire » ; '' si rien de cela n'est saisi. */
    private static function auditSummary(ClinicalImpression $impression): string
    {
        $a = $impression->getShockRoomAssessment();
        $parts = array_filter([
            $a?->getArrivalGrade() === null ? null : 'grade ' . $a->getArrivalGrade(),
            $a?->getGlasgowScore() === null ? null : 'Glasgow ' . $a->getGlasgowScore(),
            $a?->getIgs2Score() === null ? null : 'IGS II ' . $a->getIgs2Score(),
            $impression->getOrientation() === null ? null : 'orientation ' . $impression->getOrientation(),
        ]);

        return $parts === [] ? '' : ' : ' . implode(', ', $parts);
    }

    /** Valeur lisible d'un champ dans la lecture seule : libellé du grade, nombre et unité ; null si vide. */
    private static function display(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $spec = self::formFields()[$field];

        return match ($spec['type']) {
            'select' => ClinicalScales::ARRIVAL_GRADES[$value] ?? $value,
            'int', 'decimal' => $spec['unit'] === '' ? $value : $value . ' ' . $spec['unit'],
            default => $value,
        };
    }

    private static function conflict(): EvaluationRejected
    {
        return new EvaluationRejected([self::FORM_ERROR => self::CONFLICT_MESSAGE], EvaluationRejected::CONFLICT);
    }

    /**
     * Valeur d'un champ de formulaire, sans espaces autour : « glasgowScore » ou région « lesions[head] » ; ''
     * si absente ou d'un autre type.
     *
     * @param array<string, mixed> $input
     */
    private static function value(array $input, string $name): string
    {
        if (preg_match('/^' . self::LESIONS . '\[([A-Za-z]+)\]$/', $name, $m) === 1) {
            $lesions = is_array($input[self::LESIONS] ?? null) ? $input[self::LESIONS] : [];

            return self::text($lesions, $m[1]);
        }

        return self::text($input, $name);
    }

    /** @param array<mixed> $input */
    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private static function frenchNumber(float $value): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }
}

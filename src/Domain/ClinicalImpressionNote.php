<?php

declare(strict_types=1);

namespace Aura\Domain;

use DateTimeImmutable;

/**
 * Observation complémentaire d'une évaluation (HL7 FHIR ClinicalImpression.note, Annotation ; table
 * ClinicalImpressionNote), ajoutée APRÈS l'évaluation par un médecin (retour PO du 02/12/2026) : retour des
 * analyses (« ce qu'il en est »), réaction au traitement, ou autre point de suivi. L'évaluation elle-même n'est
 * pas modifiée : la note s'y ajoute, datée et signée. Facultative : une évaluation peut n'en avoir aucune.
 *
 * Immuable. Accesseurs get*() : un par colonne, sans validation (elle appartient au service).
 */
final class ClinicalImpressionNote
{
    /** Retour d'analyses (biologie, imagerie, anatomopathologie…). */
    public const KIND_ANALYSIS_RESULT = 'ANALYSIS_RESULT';
    /** Réaction du patient au traitement mis en place. */
    public const KIND_TREATMENT_RESPONSE = 'TREATMENT_RESPONSE';
    /** Autre point d'observation. */
    public const KIND_OTHER = 'OTHER';

    /** kind (CHECK chk_clinicalimpressionnote_kind) => libellé affiché. */
    public const KINDS = [
        self::KIND_ANALYSIS_RESULT => 'Retour d\'analyses',
        self::KIND_TREATMENT_RESPONSE => 'Réaction au traitement',
        self::KIND_OTHER => 'Autre observation',
    ];

    public function __construct(
        private ?string $idClinicalImpressionNote,
        private string $idClinicalImpression,
        private string $idPractitioner,
        private string $kind,
        private string $text,
        private ?DateTimeImmutable $recordedAt = null,
        private ?DateTimeImmutable $removedAt = null
    ) {
    }

    /** Null tant que l'observation n'est pas enregistrée. */
    public function getIdClinicalImpressionNote(): ?string
    {
        return $this->idClinicalImpressionNote;
    }

    /** Évaluation complétée. */
    public function getIdClinicalImpression(): string
    {
        return $this->idClinicalImpression;
    }

    /** Médecin qui a ajouté l'observation (authentification factice, RG10). */
    public function getIdPractitioner(): string
    {
        return $this->idPractitioner;
    }

    /** Une des clés de KINDS. */
    public function getKind(): string
    {
        return $this->kind;
    }

    public function getText(): string
    {
        return $this->text;
    }

    /** Heure d'ajout, fixée par la base ; null tant que l'observation n'est pas enregistrée. */
    public function getRecordedAt(): ?DateTimeImmutable
    {
        return $this->recordedAt;
    }

    /** Suppression logique : null tant que l'observation est active. */
    public function getRemovedAt(): ?DateTimeImmutable
    {
        return $this->removedAt;
    }
}

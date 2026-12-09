-- Migration (2026-12-07, sprint 5, retour PO du 02/12/2026) : observations complémentaires des évaluations
-- médicales (HL7 FHIR ClinicalImpression.note). Un médecin ajoute après coup, sans modifier l'évaluation, un point
-- d'observation daté et signé : retour d'analyses, réaction au traitement, autre. Facultatif.
-- À jouer APRÈS 2026-11-25-evaluations-modele-v2.sql. Une installation neuve charge database/schema.sql (qui
-- contient déjà cette table). Rejouable : CREATE TABLE IF NOT EXISTS. Aucune donnée modifiée.
--   mariadb -u aura -p aura < database/migrations/2026-12-07-observations-complementaires.sql

CREATE TABLE IF NOT EXISTS ClinicalImpressionNote( -- Observation complémentaire
    idClinicalImpressionNote VARCHAR(20) PRIMARY KEY,
    idClinicalImpression VARCHAR(20) NOT NULL,
    idPractitioner VARCHAR(20) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    text TEXT NOT NULL,
    recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    removedAt DATETIME NULL,

    CONSTRAINT chk_clinicalimpressionnote_kind CHECK (
        BINARY kind IN ('ANALYSIS_RESULT', 'TREATMENT_RESPONSE', 'OTHER')
    ),
    INDEX idx_clinicalimpressionnote_impression (idClinicalImpression, recordedAt),
    CONSTRAINT fk_clinicalimpression_note FOREIGN KEY (idClinicalImpression)
        REFERENCES ClinicalImpression(idClinicalImpression),
    CONSTRAINT fk_practitioner_clinicalimpressionnote FOREIGN KEY (idPractitioner)
        REFERENCES Practitioner(idPractitioner)
);

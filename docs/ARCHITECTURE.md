# Architecture d'AURA

Application PHP 8.4 sans framework, MariaDB 11.8, servie telle quelle (aucun build). Ce document décrit les
modules, le trajet d'une requête, le modèle de données réel et les décisions de conception retrouvées dans le dépôt.

## Modules

| Dossier | Rôle | Règle |
| --- | --- | --- |
| `public/index.php` | Point d'entrée : déclare les routes et construit chaque contrôleur avec ses dépendances (injection manuelle par closures). | La connexion PDO (`Database::get()`) n'est ouverte que dans la closure de la route qui en a besoin. |
| `src/Core` | `Router` (routes exactes GET / POST), `Database` (PDO unique, paresseux, config sans secret dans la trace), `View` (rendu des gabarits, `e()` pour échapper), `Csrf` (jeton de session des écritures), `DateInput` (dates JJ/MM/AAAA), `ConfigurationException`. | Aucune logique métier. |
| `src/Controller` | Lit `$_GET` / `$_POST` / le corps JSON, mappe les champs de formulaire vers les clés du domaine, appelle un service, répond en HTML (`View::page`) ou JSON. | Ne valide pas. Détecte l'AJAX par `Accept: application/json` ou `X-Requested-With`. |
| `src/Service` | Règles métier. `validate()` est pure (sans PDO ni HTTP, date injectée) ; les écritures passent par `Transaction::run()`. | Un service par cas d'usage ; les méthodes `present*()` préparent des vue-modèles testables sans base. |
| `src/Dao` | Seul endroit où apparaissent les colonnes SQL (camelCase anglais HL7). Requêtes préparées, ids `VARCHAR(20)` calculés par `MAX(CAST(id AS UNSIGNED)) + 1 … FOR UPDATE`. | Traduction colonnes ↔ entités ; listes blanches de colonnes pour les mises à jour partielles. |
| `src/Domain` | Entités immuables (getters), constantes métier (`ClinicalScales`, `RecordFields`, statuts). | Pas d'accès aux données. |
| `src/View` | `layouts/main.php`, `components/` (form, field, patient_banner, breadcrumb, status_badge, empty_state, icon, agenda_table, care_line, care_buttons, validation_dialog…), `pages/`. Chaque gabarit déclare ses variables en `@var` dans son en-tête. | Tout est échappé par `View::e()` ; pas de fonction nommée dans une vue. |
| `public/css/style.css`, `public/js/*.js`, `public/fonts/` | Un seul fichier CSS (blocs ajoutés en fin de fichier), scripts vanilla par fonctionnalité, police vendorisée. | Aucun CDN. |
| `database/` | `schema.sql` (structure complète, rejouée sur base vide par le CI), `test.sql` (données de démo fictives), `demo-today.sql` (recale la démo sur le jour courant), `migrations/` (mises à jour rejouables d'une base existante, dans l'ordre des noms). | Le schéma est géré par le responsable BDD. |
| `bin/generate-agenda.php` | Génération quotidienne de l'agenda (cron), voir le README. | Même configuration que le site. |

## Trajet d'une requête

1. `public/index.php` lit le chemin ; un fichier statique existant est servi directement (serveur PHP intégré).
2. Le `Router` trouve la closure de la route (méthode + chemin exact) ou rend la page 404.
3. La closure ouvre le PDO si nécessaire et construit le contrôleur avec ses services et DAO.
4. Le contrôleur mappe la requête vers les clés du domaine et appelle le service.
5. Le service valide (pur), puis écrit dans une transaction via les DAO.
6. Le contrôleur répond : page HTML (`View::page`, layout + bandeau + contenu), redirection 303 après un POST réussi
   (POST → redirect → GET), ou JSON (`{ok, errors}` en 422, `{ok, redirect}` ou données en 200).
7. `ConfigurationException` (config absente, base injoignable) est rattrapée dans `index.php` : message en texte brut, sans identifiant.

## Pages et endpoints

Liste complète des routes de `public/index.php`. Les identifiants passent en query string ou dans le corps du
POST (pas de paramètre dans le chemin). « CSRF » : jeton de session obligatoire (en-tête `X-CSRF-Token` ou champ
`csrf`), 403 sinon. « Auth. factice » : praticien choisi dans une liste et mot de passe non vérifié, en attendant
l'authentification des praticiens.

| Méthode et chemin | Rôle |
| --- | --- |
| `GET /` | Formulaire d'admission (recherche d'un patient existant, identité, motif, service, médecin référent, allergies, sections repliables). Affichable sans base. |
| `POST /patients/create` | Admission : validation, création ou rattachement du patient, ouverture du séjour, allergies, traces ; JSON ou HTML, CSRF. |
| `GET /patients?q=` | Liste des patients : séjour en cours, sinon dernier dossier, historique des séjours dépliable, décès signalé ; recherche facultative. |
| `GET /patients/modifier?id=`, `POST /patients/modifier?id=` | Modification de l'identité d'un patient (CSRF). |
| `GET /patients/supprimer?id=`, `POST /patients/supprimer?id=` | Confirmation puis suppression logique d'un patient (CSRF) ; 409 si refusée (séjour en cours ou soin réalisé). |
| `GET /patients/recherche-ipp?ipp=` | Identité d'un patient par IPP (JSON, conservé). |
| `GET /patients/recherche?q=` | Recherche par IPP ou mots du nom / prénom (JSON, identité seulement, 20 max). |
| `GET /patients/fiche?id=` | Fiche complète d'un patient pour pré-remplir l'admission (JSON, à la sélection d'un résultat). |
| `GET /sejour?id=` | Dossier du séjour : bandeau, allergies, dossier complet éditable, évaluations médicales (« Évaluations et suivi », lecture seule, `&evaluation=` après un enregistrement), prescriptions validées, séjours du patient, historique. |
| `POST /sejour/allergies/ajouter`, `POST /sejour/allergies/retirer` | Allergies du patient depuis le dossier (CSRF). Le retrait est physique (dette connue). |
| `POST /sejour/champ/modifier` | Modification d'un champ du dossier (édition en ligne) : JSON, CSRF, auth. factice d'un médecin, concurrence optimiste, trace AuditEvent au nom du médecin. Le décès est refusé ici ; le groupe sanguin n'a pas de crayon dans le dossier (il passe par la partie). |
| `POST /sejour/partie/modifier` | Modification d'une partie entière du dossier (identité, séjour, sections), JSON, CSRF, auth. factice d'un médecin, tout ou rien, tracée. Seule voie pour modifier le groupe sanguin. |
| `POST /sejour/cloturer` | Fin du séjour (date et heure de sortie), JSON, CSRF, auth. factice d'un médecin, tracée. |
| `POST /sejour/deces` | Déclaration du décès (date et heure) : le patient est marqué décédé, le séjour en cours se termine à cette heure et ses soins encore prévus sont annulés. JSON, CSRF, auth. factice d'un médecin, tracée. |
| `GET /evaluations/new?idEpisodeOfCare=` | Nouvelle évaluation médicale classique par systèmes (UC1) : bandeau collant (RG2), sections repliables avec compteur, accès aux sections ; 404 si le séjour est inexistant ou clos. |
| `POST /evaluations/create?idEpisodeOfCare=` | Enregistrement de l'évaluation et de ses fiches de suivi (AJAX via `form.js` après la fenêtre d'auth. factice d'un médecin, `evaluation-form.js`) : CSRF (403), praticien non habilité (403), séjour inexistant ou clos (404), erreurs par champ en JSON (422), sinon `{ok, redirect}` vers le dossier ; tracé dans AuditEvent. |
| `GET /evaluations/edit?id=` | Modification d'une évaluation classique (UC4) : même formulaire, pré-rempli, avec l'empreinte de version (`version`) et les valeurs initiales (`data-old`) ; 400 identifiant invalide, 404 inexistante ou supprimée. |
| `POST /evaluations/update?id=` | Enregistrement de la modification (AJAX via `form.js`) : CSRF ou praticien non habilité (403), inexistante (404), évaluation modifiée entre-temps (409 `{conflict: true}`, rien n'est écrit), saisie invalide ou aucune modification (422) ; une trace AuditEvent par champ modifié (oldValue → newValue). |
| `POST /evaluations/delete` | Suppression logique d'une évaluation classique (UC5, `evaluation-delete.js`, champ `id`) : `removedAt` sur l'évaluation et ses fiches, aucun DELETE SQL, trace d'annulation dans AuditEvent ; 403 (CSRF, non médecin), 404 (inexistante ou déjà supprimée), 422 (médecin ou mot de passe manquant) ; JSON `{ok, id, message}` ou 303 vers le dossier. |
| `GET /evaluations/shock-room/new?idEpisodeOfCare=` | Nouveau bilan de déchocage (UC2, sprint 4) : bandeau collant (RG2), 4 blocs repliables (contexte et relève SMUR / SAMU, équipe et examen clinique, bilans paracliniques et avis extérieurs, conclusion et IGS II) aux libellés de l'écran du service ; 400 identifiant invalide, 404 séjour inexistant ou clos, 409 si un bilan de déchocage est déjà actif sur le séjour (lien vers ce bilan). |
| `POST /evaluations/shock-room/create?idEpisodeOfCare=` | Enregistrement conjoint `ClinicalImpression` (`SHOCK_ROOM`) + `ShockRoomAssessment` (AJAX via `form.js` après la fenêtre d'auth. factice d'un médecin) : CSRF ou praticien non habilité (403), séjour inexistant ou clos (404), bilan déjà actif (409 `{conflict, existing}`), bornes cliniques (Glasgow 3 à 15, IGS II 0 à 163, ISS 0 à 75, durées et volumes ≥ 0) et champs invalides (422) ; sinon `{ok, redirect}` vers le dossier, bilan déplié ; tracé dans AuditEvent. |
| `GET /evaluations/shock-room/edit?id=` | Modification d'un bilan de déchocage (UC7, sprint 5) : même formulaire, pré-rempli, empreinte `version` et valeurs initiales `data-old` ; `&restore=<idAuditEvent>` replace l'ancienne valeur d'une trace (« Revenir à cette valeur », retour PO) ; 400 identifiant invalide, 404 inexistant, supprimé ou évaluation classique. |
| `POST /evaluations/shock-room/update?id=` | Enregistrement de la modification (AJAX via `form.js`) : CSRF ou praticien non habilité (403), inexistant (404), bilan modifié entre-temps (409 `{conflict: true}`, rien n'est écrit), bornes cliniques, saisie invalide ou aucune modification (422) ; mise à jour de `ClinicalImpression` et/ou `ShockRoomAssessment` avec clause optimiste ; une trace AuditEvent par champ modifié ; médecin signataire inchangé (RG10). |
| `POST /evaluations/shock-room/delete` | Suppression logique d'un bilan (UC8, `evaluation-delete.js`, champ `id`) : `removedAt` sur l'évaluation, aucun DELETE SQL, `shockRoomKey` libéré (un nouveau bilan peut être saisi), trace d'annulation ; 403 / 404 / 422 ; JSON `{ok, id, idEpisodeOfCare, message}` ou 303. |
| `POST /evaluations/restore` | Restauration d'une évaluation (classique ou bilan) supprimée par erreur (retour PO du 02/12/2026, champ `id`) : `removedAt = NULL` sur l'évaluation et les fiches retirées avec elle, trace `restauration` ; 403 / 404 (inexistante ou active) / 409 (un autre bilan de déchocage est actif) / 422. |
| `POST /evaluations/notes/create` | Observation complémentaire d'une évaluation active (retour PO : retour d'analyses, réaction au traitement ; champs `id`, `kind`, `text`) : table `ClinicalImpressionNote`, trace `observation-complementaire` ; 403 / 404 / 422. |
| `POST /diagnoses/create?idEpisodeOfCare=` | Diagnostic du séjour (US-07) : pathologie du référentiel, statut initial provisoire ou confirmé, note, évaluation d'origine facultative ; séjour inexistant ou clos (404), CSRF ou non médecin (403), pathologie déjà diagnostiquée (409), saisie invalide (422) ; trace `creation`. |
| `POST /diagnoses/status` | Changement de statut d'un diagnostic (champ `id`) parmi les transitions admises (`EpisodeDiagnosis::TRANSITIONS`, 422 sinon) ; trace `status` (ancien → nouveau). |
| `POST /diagnoses/delete` | Retrait d'un diagnostic (suppression logique RG10, motif facultatif) ; la pathologie peut être diagnostiquée de nouveau ; trace `suppression`. |
| `GET /diagnoses/suggested-protocols?idEpisodeOfCare=` | Protocoles (`PlanDefinition` actifs) des pathologies dont le diagnostic est provisoire ou confirmé (JSON) ; aussi proposés dans l'écran B3 (encart « Protocoles de soins suggérés »). |
| `GET /care-plans?idEpisodeOfCare=` | Prescriptions du séjour (statut de validation RG5, période, note, allergène signalé). |
| `GET /care-plans/new?idEpisodeOfCare=`, `POST /care-plans/create?idEpisodeOfCare=` | Nouvelle prescription (écran B3) ; l'enregistrement (CSRF, auth. factice du prescripteur) planifie aussi ses soins. |
| `POST /care-plans/validate?idEpisodeOfCare=` | Validation d'une ordonnance par un médecin habilité (RG5, CSRF, auth. factice). |
| `POST /care-plans/stop?idEpisodeOfCare=` | Arrêt d'une ligne par un médecin (CSRF, auth. factice) ; ses soins encore prévus sont annulés. |
| `GET /care-plans/protocol-lines?idPlanDefinition=&startDate=` | Lignes d'un protocole datées à partir d'une date de début, pour pré-remplir l'ordonnance (JSON). |
| `GET /agenda-patient?id=` ou `?numSejour=`, `&date=`, `&vue=semaine` | Agenda du séjour, jour (retards épinglés, rotations) ou semaine (lundi à dimanche). |
| `POST /agenda-patient/soin` | Action sur un soin : réalisé, non effectué (motif obligatoire) ou note. JSON ou formulaire, CSRF, auth. factice du soignant ; validation possible jusqu'à la fin de la rotation en cours, une seule fois. |
| `GET /agenda-service?idHealthcareService=&date=&vue=&sejour=` | Agenda du service : « Lits » (`vue=lits`, par défaut ; `sejour=` choisit le patient du panneau de détail) ou « Liste de travail » (`vue=liste`). |
| `GET /equipes?idHealthcareService=&date=&rotation=` | Équipes de la rotation (matin, après-midi ou nuit) et formulaire de composition. |
| `POST /equipes/creer`, `POST /equipes/retirer` | Composer une équipe ou la retirer (suppression logique), CSRF, retour à la rotation. |
| `GET /mon-planning?idPractitioner=&date=&rotation=` | Soins des patients des équipes d'un soignant pendant la rotation, avec les mêmes actions que l'agenda. |

Toute autre adresse : page 404 (`View::error()`).

## Modèle de données

Diagramme tiré de `database/schema.sql` (branche `main` du 2026-11-04, plus les tables des évaluations patient du
sprint 1, migration `2026-11-18-evaluations-patient.sql`, et les observations complémentaires du sprint 5,
migration `2026-12-07-observations-complementaires.sql`) : 25 tables, 39 clés étrangères.

```mermaid
classDiagram
direction LR

class Patient {
	*idPatient VARCHAR[20]
	ipp INT UNIQUE CHECK [ipp BETWEEN 100000 AND 999999999]
	firstName VARCHAR[50]
	lastName VARCHAR[50] NOT NULL
	phoneNumber VARCHAR[10]
	email VARCHAR[50]
	sex VARCHAR[1]
	birthDate DATE
	deceased BOOLEAN
	generalPractitioner VARCHAR[100]
	address VARCHAR[100]
	bloodType VARCHAR[3]
	birthLastName VARCHAR[50]
	birthFirstName VARCHAR[50]
	insNumber VARCHAR[20]
	trustedPersonName VARCHAR[100]
	trustedPersonPhone VARCHAR[20]
	trustedPersonEmail VARCHAR[100]
	dmpIdentifier VARCHAR[100]
	advanceDirectives TEXT
	allergyNote TEXT
	medicalHistory TEXT
	surgicalHistory TEXT
	obstetricHistory TEXT
	transfusionHistory TEXT
	vaccinationHistory TEXT
	anestheticHistory TEXT
	toxicHistory TEXT
	familySocialHistory TEXT
	lifestyle TEXT
	foreignTravel TEXT
	comorbidities TEXT
	currentTreatment TEXT
	removedAt DATETIME NULL
	INDEX idx_patient_lastname [lastName]
	INDEX idx_patient_firstname [firstName]
	INDEX idx_patient_birthlastname [birthLastName]
}
class HealthcareService {
	*idHealthcareService VARCHAR[20]
	serviceName VARCHAR[50]
}
class ActivityDefinition {
	*idActivityDefinition VARCHAR[20]
	name VARCHAR[100]
	description VARCHAR[200]
}
class PractitionerRole {
	*idPractitionerRole VARCHAR[20]
	title VARCHAR[50]
	canValidate BOOLEAN NOT NULL DEFAULT FALSE
}
class Substance {
	*idSubstance VARCHAR[20]
	name VARCHAR[100] NOT NULL UNIQUE
}
class Medication {
	*idMedication VARCHAR[20]
	inn VARCHAR[100]
	form VARCHAR[100]
	#idSubstance VARCHAR[20]
	UNIQUE [inn form]
}
class AllergyIntolerance {
	*idAllergy VARCHAR[20]
	#idPatient VARCHAR[20] NOT NULL
	#idSubstance VARCHAR[20] NOT NULL
	manifestation VARCHAR[100]
	criticality VARCHAR[100]
	recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	UNIQUE [idPatient idSubstance]
}
class Practitioner {
	*idPractitioner VARCHAR[20]
	#idPractitionerRole VARCHAR[20]
	firstName VARCHAR[50]
	lastName VARCHAR[50]
	phoneNumber VARCHAR[10]
	email VARCHAR[50]
}
class EpisodeOfCare {
	*idEpisodeOfCare VARCHAR[20]
	#idPatient VARCHAR[20]
	#idHealthcareService VARCHAR[20]
	episodeNumber VARCHAR[20] NOT NULL UNIQUE
	admissionDate DATETIME NOT NULL
	dischargeDate DATETIME
	bedNumber VARCHAR[20]
	boxNumber VARCHAR[20]
	admissionReason VARCHAR[1000]
	weight DECIMAL[52]
	height DECIMAL[52]
	precautions VARCHAR[500]
	specialStatus VARCHAR[100]
	whitePlan TEXT
	diseaseHistory1 TEXT
	diseaseHistory2 TEXT
	diseaseHistory3 TEXT
	diseaseHistory4 TEXT
	diseaseHistory5 TEXT
	asaScore VARCHAR[5]
	nyhaClass VARCHAR[5]
	mcCabeScore VARCHAR[5]
	knausScore VARCHAR[5]
	girScore VARCHAR[5]
	intermacsProfile VARCHAR[5]
	intubationCriteria TEXT
	surgeryDate DATE
	materialLeftInPlace TEXT
	removableProstheses VARCHAR[200]
	completedBy VARCHAR[100]
	#idReferringPractitioner VARCHAR[20]
}
class Pathology {
	*idPathology VARCHAR[20]
	label VARCHAR[100] NOT NULL UNIQUE
}
class PlanDefinition {
	*idPlanDefinition VARCHAR[20]
	title VARCHAR[100] NOT NULL
	#idPathology VARCHAR[20]
	active BOOLEAN NOT NULL DEFAULT TRUE
}
class PlanDefinitionAction {
	*idPlanDefinitionAction VARCHAR[20]
	#idPlanDefinition VARCHAR[20] NOT NULL
	kind VARCHAR[20] NOT NULL
	#idActivityDefinition VARCHAR[20] NOT NULL
	#idMedication VARCHAR[20]
	dose VARCHAR[50]
	route VARCHAR[50]
	important VARCHAR[200]
	nurseInstructions VARCHAR[200]
	maxDose VARCHAR[50]
	dilutionVolume VARCHAR[50]
	solvent VARCHAR[200]
	administrationDuration VARCHAR[50]
	antibioticReason VARCHAR[200]
	germ VARCHAR[200]
	renalAdjustment VARCHAR[200]
	adjustmentCriterion VARCHAR[200]
	offGhsReason VARCHAR[200]
	startOffsetHours SMALLINT NOT NULL DEFAULT 0
	durationHours SMALLINT
	frequencyHours SMALLINT
	timeConstraint VARCHAR[200]
	CHECK [BINARY kind IN [MEDICATION CARE]]
	CHECK [ [kind = MEDICATION AND idMedication IS NOT NULL AND dose IS NOT NULL AND route IS NOT NULL] OR [kind = CARE AND idMedication IS NULL AND dose IS NULL AND route IS NULL] ]
	CHECK [startOffsetHours >= 0]
	CHECK [frequencyHours IS NULL OR frequencyHours > 0]
	CHECK [ durationHours IS NULL OR [durationHours > 0 AND frequencyHours IS NOT NULL] ]
}
class ClinicalImpression {
	*idClinicalImpression VARCHAR[20]
	#idEpisodeOfCare VARCHAR[20] NOT NULL
	#idPractitioner VARCHAR[20] NOT NULL
	kind VARCHAR[20] NOT NULL DEFAULT STANDARD
	effectiveDateTime DATETIME NOT NULL
	description TEXT
	aggressionFactor DECIMAL[42]
	restingEnergyExpenditure SMALLINT
	researchProtocols VARCHAR[255]
	summary TEXT
	paraclinicalProposal TEXT
	therapeuticProposal TEXT
	orientation VARCHAR[200]
	details JSON
	recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	removedAt DATETIME NULL
	shockRoomKey TINYINT GÉNÉRÉE [IF[kind = SHOCK_ROOM AND removedAt IS NULL 1 NULL]]
	UNIQUE [idEpisodeOfCare shockRoomKey]
	CHECK [BINARY kind IN [STANDARD SHOCK_ROOM]]
	CHECK [[aggressionFactor IS NULL OR aggressionFactor > 0] AND [restingEnergyExpenditure IS NULL OR restingEnergyExpenditure > 0]]
	INDEX idx_clinicalimpression_episode [idEpisodeOfCare effectiveDateTime]
}
class ClinicalObservation {
	*idClinicalObservation VARCHAR[20]
	#idClinicalImpression VARCHAR[20] NOT NULL
	category VARCHAR[30] NOT NULL
	valueCodeableConcept VARCHAR[200]
	note TEXT
	interpretation TEXT
	effectiveDateTime DATETIME NOT NULL
	removedAt DATETIME NULL
	activeKey TINYINT GÉNÉRÉE [IF[removedAt IS NULL 1 NULL]]
	CHECK [BINARY category IN [SEDATION NEUROLOGICAL CARDIOVASCULAR HEMODYNAMIC RESPIRATORY ABDOMINAL URORENAL CUTANEOUS OSTEOARTICULAR METABOLIC INFECTIOUS BMR_SCREENING ABNORMAL_BIOLOGY]]
	UNIQUE [idClinicalImpression category activeKey]
}
class ShockRoomAssessment {
	*idShockRoomAssessment VARCHAR[20]
	#idClinicalImpression VARCHAR[20] NOT NULL UNIQUE
	arrivalGrade VARCHAR[50]
	traumaType VARCHAR[100]
	traumaMechanism VARCHAR[200]
	originService VARCHAR[100]
	antithromboticTreatment VARCHAR[200]
	smurDurationMinutes SMALLINT
	initialSystolicBp SMALLINT
	initialRespiratoryRate SMALLINT
	glasgowScore TINYINT
	hemocue1 DECIMAL[41]
	hemocue2 DECIMAL[41]
	smurTreatments TEXT
	crystalloidsVolumeMl SMALLINT
	colloidsVolumeMl SMALLINT
	mannitol20VolumeMl SMALLINT
	aminesType VARCHAR[100]
	shockRoomDurationMinutes SMALLINT
	seniorIntensivist VARCHAR[100]
	icuResident VARCHAR[100]
	medicalStudent VARCHAR[100]
	leftPupil VARCHAR[100]
	rightPupil VARCHAR[100]
	capillaryRefillSeconds DECIMAL[31]
	clinicalExamNote TEXT
	efastResult VARCHAR[200]
	transcranialDoppler VARCHAR[200]
	chestXray VARCHAR[200]
	pelvisXray VARCHAR[200]
	rbcUnits SMALLINT
	ffpUnits SMALLINT
	otherBloodProducts VARCHAR[200]
	ctScanAssessment TEXT
	otherImaging TEXT
	rotemResult TEXT
	abnormalBiology TEXT
	cutaneousWounds TEXT
	issScore SMALLINT
	visceralConsult TEXT
	orthopedicConsult TEXT
	neurosurgicalConsult TEXT
	vascularConsult TEXT
	otherConsults TEXT
	lesionDetails JSON
	igs2Score TINYINT UNSIGNED
	CHECK [glasgowScore IS NULL OR glasgowScore BETWEEN 3 AND 15]
	CHECK [igs2Score IS NULL OR igs2Score >= 0]
	CHECK [issScore IS NULL OR issScore BETWEEN 0 AND 75]
	CHECK [durées SMUR et déchocage, cristalloïdes >= 0]
}
class ClinicalImpressionNote {
	*idClinicalImpressionNote VARCHAR[20]
	#idClinicalImpression VARCHAR[20] NOT NULL
	#idPractitioner VARCHAR[20] NOT NULL
	kind VARCHAR[20] NOT NULL
	text TEXT NOT NULL
	recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	removedAt DATETIME NULL
	CHECK [kind IN ANALYSIS_RESULT, TREATMENT_RESPONSE, OTHER]
}
class EpisodeDiagnosis {
	*idEpisodeDiagnosis VARCHAR[20]
	#idEpisodeOfCare VARCHAR[20] NOT NULL
	#idClinicalImpression VARCHAR[20]
	#idPathology VARCHAR[20] NOT NULL
	clinicalStatus VARCHAR[20] NOT NULL DEFAULT ACTIVE
	verificationStatus VARCHAR[20] NOT NULL DEFAULT PROVISIONAL
	note TEXT
	recordedDate DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	removedAt DATETIME NULL
	activeKey TINYINT GÉNÉRÉE [IF[removedAt IS NULL 1 NULL]]
	CHECK [BINARY clinicalStatus IN [ACTIVE RESOLVED]]
	CHECK [BINARY verificationStatus IN [PROVISIONAL CONFIRMED REFUTED]]
	UNIQUE [idEpisodeOfCare idPathology activeKey]
}
class CarePlan {
	*idCarePlan VARCHAR[20]
	#idEpisodeOfCare VARCHAR[20] NOT NULL
	#idPrescriber VARCHAR[20] NOT NULL
	mode VARCHAR[20] NOT NULL
	recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	#idValidator VARCHAR[20]
	validatedAt DATETIME
	#idPlanDefinition VARCHAR[20]
	note TEXT
	#idClinicalImpression VARCHAR[20]
	CHECK [BINARY mode IN [MEDICAL PARAMEDICAL EMERGENCY]]
	CHECK [[idValidator IS NULL] = [validatedAt IS NULL]]
}
class ServiceRequest {
	*idServiceRequest VARCHAR[20]
	#idCarePlan VARCHAR[20] NOT NULL
	#idActivityDefinition VARCHAR[20] NOT NULL
	startDate DATETIME NOT NULL
	endDate DATETIME
	frequencyHours SMALLINT
	timeConstraint VARCHAR[200]
	#idStoppedBy VARCHAR[20]
	stoppedAt DATETIME
	CHECK [frequencyHours IS NULL OR frequencyHours > 0]
	CHECK [endDate IS NULL OR endDate >= startDate]
	CHECK [[idStoppedBy IS NULL] = [stoppedAt IS NULL]]
}
class MedicationRequest {
	*idMedicationRequest VARCHAR[20]
	#idCarePlan VARCHAR[20] NOT NULL
	#idActivityDefinition VARCHAR[20] NOT NULL
	#idMedication VARCHAR[20] NOT NULL
	dose VARCHAR[50] NOT NULL
	route VARCHAR[50] NOT NULL
	important VARCHAR[200]
	nurseInstructions VARCHAR[200]
	maxDose VARCHAR[50]
	dilutionVolume VARCHAR[50]
	solvent VARCHAR[200]
	administrationDuration VARCHAR[50]
	antibioticReason VARCHAR[200]
	germ VARCHAR[200]
	renalAdjustment VARCHAR[200]
	adjustmentCriterion VARCHAR[200]
	offGhsReason VARCHAR[200]
	startDate DATETIME NOT NULL
	endDate DATETIME
	frequencyHours SMALLINT
	timeConstraint VARCHAR[200]
	#idStoppedBy VARCHAR[20]
	stoppedAt DATETIME
	CHECK [frequencyHours IS NULL OR frequencyHours > 0]
	CHECK [endDate IS NULL OR endDate >= startDate]
	CHECK [[idStoppedBy IS NULL] = [stoppedAt IS NULL]]
}
class Appointment {
	*idAppointment VARCHAR[20]
	#idServiceRequest VARCHAR[20]
	#idMedicationRequest VARCHAR[20]
	plannedTime DATETIME NOT NULL
	status VARCHAR[20]
	timeOfCompletion DATETIME
	timeRecorded DATETIME
	comment VARCHAR[100]
	CHECK [[idServiceRequest IS NULL] différent de [idMedicationRequest IS NULL]]
	UNIQUE [idServiceRequest plannedTime]
	UNIQUE [idMedicationRequest plannedTime]
}
class AuditEvent {
	*idAuditEvent INT UNSIGNED AUTO_INCREMENT
	entity VARCHAR[20] NOT NULL
	entityId VARCHAR[20] NOT NULL
	field VARCHAR[50] NOT NULL
	oldValue TEXT NULL
	newValue TEXT NULL
	author VARCHAR[100] NOT NULL
	detail VARCHAR[200] NULL
	recordedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	INDEX idx_auditevent_entity [entity entityId recordedAt]
}
class CareTeam {
	*idCareTeam INT UNSIGNED AUTO_INCREMENT
	#idHealthcareService VARCHAR[20] NOT NULL
	shiftDate DATE NOT NULL
	shift VARCHAR[10] NOT NULL
	name VARCHAR[30] NOT NULL
	removedAt DATETIME
	activeKey TINYINT GÉNÉRÉE [IF[removedAt IS NULL 1 NULL]]
	CHECK [BINARY shift IN [MATIN APRES_MIDI NUIT]]
	UNIQUE [idHealthcareService shiftDate shift name activeKey]
}
class CareTeamMember {
	*#idCareTeam INT UNSIGNED NOT NULL
	*#idPractitioner VARCHAR[20] NOT NULL
}
class CareTeamPatient {
	*#idCareTeam INT UNSIGNED NOT NULL
	*#idEpisodeOfCare VARCHAR[20] NOT NULL
}

Medication --> Substance
AllergyIntolerance --> Patient
AllergyIntolerance --> Substance
Practitioner --> PractitionerRole
EpisodeOfCare --> Patient
EpisodeOfCare --> HealthcareService
EpisodeOfCare --> Practitioner
PlanDefinition --> Pathology
PlanDefinitionAction --> PlanDefinition
PlanDefinitionAction --> ActivityDefinition
PlanDefinitionAction --> Medication
CarePlan --> EpisodeOfCare
CarePlan --> Practitioner
CarePlan --> Practitioner
CarePlan --> PlanDefinition
CarePlan --> ClinicalImpression
ClinicalImpression --> EpisodeOfCare
ClinicalImpression --> Practitioner
ClinicalObservation --> ClinicalImpression
ShockRoomAssessment --> ClinicalImpression
ClinicalImpressionNote --> ClinicalImpression
ClinicalImpressionNote --> Practitioner
EpisodeDiagnosis --> EpisodeOfCare
EpisodeDiagnosis --> ClinicalImpression
EpisodeDiagnosis --> Pathology
ServiceRequest --> CarePlan
ServiceRequest --> ActivityDefinition
ServiceRequest --> Practitioner
MedicationRequest --> CarePlan
MedicationRequest --> ActivityDefinition
MedicationRequest --> Medication
MedicationRequest --> Practitioner
Appointment --> ServiceRequest
Appointment --> MedicationRequest
CareTeam --> HealthcareService
CareTeamMember --> CareTeam
CareTeamMember --> Practitioner
CareTeamPatient --> CareTeam
CareTeamPatient --> EpisodeOfCare
```

Lecture : `EpisodeOfCare` = séjour (numéro `AAAA-NNNNNN` généré), `CarePlan` = ordonnance, `ServiceRequest` /
`MedicationRequest` = lignes de prescription (soin / médicament), `Appointment` = soin planifié (rendez-vous de soin),
`AllergyIntolerance` = allergie d'un patient à une `Substance` du référentiel, `Medication.idSubstance` = principe
actif d'un médicament (alerte allergie), `PlanDefinition` = protocole (groupe de prescriptions modèle) et
`PlanDefinitionAction` ses lignes, `Pathology` = référentiel des pathologies d'un protocole, `CareTeam` = équipe
d'une rotation avec ses soignants (`CareTeamMember`) et ses patients (`CareTeamPatient`), `AuditEvent` = journal des
modifications. Évaluations patient (sprint 1, modèle v2 du sprint 2) : `ClinicalImpression` = évaluation médicale
d'un séjour par un médecin (classique `STANDARD` ou déchocage `SHOCK_ROOM`, un seul bilan de déchocage actif par
séjour grâce à `shockRoomKey`), `ClinicalImpressionNote` = observation complémentaire ajoutée après coup à une
évaluation (retour d'analyses, réaction au traitement ; sprint 5), `ClinicalObservation` = fiche de suivi d'un système (les sept de l'évaluation
classique : sédation, neurologique, cardiovasculaire, hémodynamique, respiratoire, abdominal, uro-rénal, puis les
volets complémentaires cutané, ostéo-articulaire, métabolique, infectieux, dépistage BMR, biologie anormale),
`ShockRoomAssessment` = bilan de déchocage (au plus un par évaluation), `EpisodeDiagnosis` = diagnostic du séjour
(une pathologie du référentiel `Pathology`, statuts clinique et de vérification comme HL7 Condition),
`CarePlan.idClinicalImpression` = évaluation dont découle une ordonnance. `details` et `lesionDetails` sont des
colonnes JSON (MariaDB : `LONGTEXT` avec `CHECK (json_valid(…))`).

Notation :

- Une classe par table, ses colonnes avec leur type SQL (crochets au lieu de parenthèses : `VARCHAR[20]`) et leurs
  contraintes, puis les contraintes de la table (`CHECK`, `UNIQUE`, `INDEX`).
- `*` marque la clé primaire, `#` une clé étrangère, `*#` une colonne qui est les deux (`CareTeamMember`,
  `CareTeamPatient` : clé primaire composée de leurs deux clés étrangères). Pas d'espace après `*` : Mermaid lirait
  sinon une liste Markdown et n'afficherait pas la colonne.
- Une flèche `A --> B` = une clé étrangère de la table A vers la table B. Deux flèches identiques = deux clés
  étrangères vers la même table (`CarePlan` : prescripteur et validateur).
- `AuditEvent` n'a aucune clé étrangère, par choix : `entity` et `entityId` désignent la ligne tracée (`Patient`,
  `EpisodeOfCare`, `Appointment`, `CarePlan`, `ClinicalImpression` ou `EpisodeDiagnosis`). Elle n'est donc reliée à
  aucune table.
- `removedAt` marque la suppression logique (`Patient`, `CareTeam`, `ClinicalImpression`, `ClinicalObservation`,
  `EpisodeDiagnosis`). `activeKey` est une colonne générée qui vaut 1 pour une ligne active et NULL sinon : le nom
  d'équipe (`CareTeam`), le système d'une fiche dans son évaluation (`ClinicalObservation`) et la pathologie d'un
  diagnostic dans son séjour (`EpisodeDiagnosis`) ne sont uniques que parmi les lignes actives. `shockRoomKey`
  suit le même principe pour le bilan de déchocage actif d'un séjour (`ClinicalImpression`).
- `ShockRoomAssessment` n'a pas de `removedAt` : il suit son évaluation. Le type `SHOCK_ROOM` de l'évaluation est
  vérifié à l'écriture par `ShockRoomAssessmentDao::insert()` (condition dans l'`INSERT … SELECT`).
- `idAuditEvent` et `idCareTeam` sont des `INT UNSIGNED AUTO_INCREMENT` ; les autres identifiants sont des
  `VARCHAR(20)` calculés par l'application.

Régénérer le diagramme : reprendre chaque `CREATE TABLE` de `schema.sql` (colonnes, `PRIMARY KEY`, `UNIQUE`,
`CHECK`) et ajouter une flèche par `FOREIGN KEY`.

## Diagramme de classes

Six blocs, du domaine aux contrôleurs, pour rester lisibles. Légende commune :

- Flèche pleine : dépendance reçue par le constructeur, ou association par identifiant entre entités (multiplicités
  indiquées).
- Flèche pointillée : utilisation (appels statiques, entités construites par un DAO, trace d'audit).
- Losange plein : composition (objets contenus ou créés par la classe).
- `$` (souligné au rendu) : constante ou méthode statique. Les getters sont omis.
- Une classe vide est détaillée dans un autre bloc.
- `Transaction` n'est pas reliée pour alléger : `AdmissionService`, `PatientDeletionService`, `RecordEditService`,
  `RecordSectionService`, `CarePlanService`, `AppointmentService`, `CareTeamService` et `AgendaGenerationService` la
  reçoivent et écrivent par `Transaction::run()`.

### Domaine

Tiré de `src/Domain/` (branche `main` du 2026-11-04, plus les entités des évaluations patient du sprint 1) : entités
immuables, constantes métier et catalogues.

```mermaid
classDiagram
    direction LR
    class Patient {
        -?int idPatient
        -?string ipp
        -string lastName
        -string firstName
        -?DateTimeInterface birthDate
        -?string sex
        -?string phone
        -?string email
        -array details
        +getDetail(field) ?string
    }
    class EpisodeOfCare {
        -?int idEpisodeOfCare
        -int idPatient
        -string episodeNumber
        -DateTimeInterface admissionDate
        -?DateTimeInterface dischargeDate
        -?string bedNumber
        -?string boxNumber
        -?string idService
        -?float weight
        -?float height
        -?string precautions
        -array details
        -?string idReferringPractitioner
        -?string referringPractitionerName
        +getDetail(field) ?string
        +isOngoing() bool
    }
    class AllergyIntolerance {
        +CRITICALITIES = Faible, Élevée$
        -?int idAllergyIntolerance
        -int idPatient
        -string idSubstance
        -string substance
        -?string criticality
        -?DateTimeImmutable recordedAt
        +criticalityLevel(criticality)$ string
    }
    class Substance {
        -string idSubstance
        -string description
    }
    class Medication {
        -?string idMedication
        -?string inn
        -?string form
    }
    class ActivityDefinition {
        -string idActivityDefinition
        -?string name
        -?string description
    }
    class Practitioner {
        -string idPractitioner
        -string lastName
        -string firstName
        -?string role
        -bool canValidate
        +getFullName() string
        +getDoctorName() string
        +canValidate() bool
    }
    class Pathology {
        -string idPathology
        -string label
    }
    class ClinicalImpression {
        +KIND_STANDARD = STANDARD$
        +KIND_SHOCK_ROOM = SHOCK_ROOM$
        +KINDS$
        +DETAIL_KEYS$
        -?string idClinicalImpression
        -int idEpisodeOfCare
        -string idPractitioner
        -string kind
        -DateTimeImmutable effectiveDateTime
        -?string description
        -?float aggressionFactor
        -?int restingEnergyExpenditure
        -?string researchProtocols
        -?string summary
        -?string paraclinicalProposal
        -?string therapeuticProposal
        -?string orientation
        -array details
        -?DateTimeImmutable recordedAt
        -?DateTimeImmutable removedAt
        -ClinicalObservation[] observations
        -?ShockRoomAssessment shockRoomAssessment
        -ClinicalImpressionNote[] notes
        +getNotes() array
        +isShockRoom() bool
        +isRemoved() bool
    }
    class ClinicalImpressionNote {
        +KIND_ANALYSIS_RESULT = ANALYSIS_RESULT$
        +KIND_TREATMENT_RESPONSE = TREATMENT_RESPONSE$
        +KIND_OTHER = OTHER$
        +KINDS$
        -?string idClinicalImpressionNote
        -string idClinicalImpression
        -string idPractitioner
        -string kind
        -string text
        -?DateTimeImmutable recordedAt
        -?DateTimeImmutable removedAt
    }
    class ClinicalObservation {
        +CATEGORY_SEDATION … CATEGORY_URORENAL$
        +CATEGORY_CUTANEOUS … CATEGORY_ABNORMAL_BIOLOGY$
        +CATEGORIES$
        +STANDARD_FORM$
        +INTERPRETATIONS$
        -?string idClinicalObservation
        -string idClinicalImpression
        -string category
        -DateTimeImmutable effectiveDateTime
        -?string valueCodeableConcept
        -?string note
        -?string interpretation
        -?DateTimeImmutable removedAt
    }
    class ShockRoomAssessment {
        +FIELDS$
        -?string idShockRoomAssessment
        -string idClinicalImpression
        -?string arrivalGrade, traumaType, traumaMechanism, originService, antithromboticTreatment
        -?int smurDurationMinutes, initialSystolicBp, initialRespiratoryRate, glasgowScore
        -?float hemocue1, hemocue2
        -?string smurTreatments, aminesType
        -?int crystalloidsVolumeMl, colloidsVolumeMl, mannitol20VolumeMl, shockRoomDurationMinutes
        -?string seniorIntensivist, icuResident, medicalStudent, leftPupil, rightPupil
        -?float capillaryRefillSeconds
        -?string clinicalExamNote, efastResult, transcranialDoppler, chestXray, pelvisXray
        -?int rbcUnits, ffpUnits
        -?string otherBloodProducts, ctScanAssessment, otherImaging, rotemResult, abnormalBiology, cutaneousWounds
        -?int issScore
        -?string visceralConsult, orthopedicConsult, neurosurgicalConsult, vascularConsult, otherConsults
        -array lesionDetails
        -?int igs2Score
    }
    class EpisodeDiagnosis {
        +CLINICAL_ACTIVE = ACTIVE$
        +CLINICAL_RESOLVED = RESOLVED$
        +CLINICAL_STATUSES$
        +VERIFICATION_PROVISIONAL = PROVISIONAL$
        +VERIFICATION_CONFIRMED = CONFIRMED$
        +VERIFICATION_REFUTED = REFUTED$
        +VERIFICATION_STATUSES$
        +STATUS_PROVISIONAL, STATUS_CONFIRMED, STATUS_RESOLVED, STATUS_REFUTED$
        +STATUSES$
        +TRANSITIONS$
        +GUIDING_STATUSES$
        +columnsFor(status)$ array
        -?string idEpisodeDiagnosis
        -int idEpisodeOfCare
        -string idPathology
        -DateTimeImmutable recordedDate
        -string clinicalStatus
        -string verificationStatus
        -?string idClinicalImpression
        -?string note
        -?DateTimeImmutable removedAt
        +getStatus() string
        +isActive() bool
    }
    class CarePlan {
        +MODES = MEDICAL, PARAMEDICAL, EMERGENCY$
        +STATUS_NOT_VALIDATED = NOT_VALIDATED$
        +STATUS_VALIDATED = VALIDATED$
        +STATUS_STOPPED = STOPPED$
        -?int idCarePlan
        -int idEpisodeOfCare
        -string idPrescriber
        -string mode
        -RequestLine[] lines
        -?DateTimeImmutable recordedAt
        -?string idValidator
        -?DateTimeImmutable validatedAt
        -?string idPlanDefinition
        -?string note
        -?string idClinicalImpression
        +isValidated() bool
        +statusOf(line) string
    }
    class RequestLine {
        <<abstract>>
        +PLANNING_HORIZON_DAYS = 7$
        -?int id
        -?int idCarePlan
        -string idActivityDefinition
        -DateTimeImmutable startDate
        -?DateTimeImmutable endDate
        -?int frequencyHours
        -?string timeConstraint
        -?string idStoppedBy
        -?DateTimeImmutable stoppedAt
        +plannedTimes() array
        +plannedTimesBetween(from, until) array
        +isRecurring() bool
        +isStopped() bool
    }
    class ServiceRequest {
        +getIdServiceRequest() ?int
    }
    class MedicationRequest {
        -string idMedication
        -string dose
        -string route
        -?string important, nurseInstructions et 9 autres champs B3
        +getIdMedicationRequest() ?int
    }
    class Appointment {
        +STATUS_PLANNED = PLANIFIE$
        +STATUS_DONE = REALISE$
        +STATUS_NOT_DONE = NON_FAIT$
        -string idAppointment
        -?string idServiceRequest
        -?string idMedicationRequest
        -?DateTimeImmutable plannedTime
        -?string status
        -?DateTimeImmutable timeOfCompletion
        -?DateTimeImmutable timeRecorded
        -?string comment
    }
    class PlanDefinition {
        -string idPlanDefinition
        -string title
        -?string idPathology
        -?string pathology
        -bool active
        -PlanDefinitionAction[] actions
        +isActive() bool
    }
    class PlanDefinitionAction {
        +KIND_MEDICATION = MEDICATION$
        +KIND_CARE = CARE$
        -string idPlanDefinitionAction
        -string idPlanDefinition
        -string kind
        -string idActivityDefinition
        -int startOffsetHours
        -?int durationHours
        -?int frequencyHours
        -?string timeConstraint
        -?string idMedication
        -?string dose
        -?string route
        -?string important, nurseInstructions et 9 autres champs B3
        +isMedication() bool
    }
    class CareTeam {
        +SHIFT_MORNING = MATIN$
        +SHIFT_AFTERNOON = APRES_MIDI$
        +SHIFT_NIGHT = NUIT$
        +SHIFTS = 6 h à 14 h, 14 h à 22 h, 22 h à 6 h$
        +SHIFT_HOURS = 8$
        -?int idCareTeam
        -string idHealthcareService
        -DateTimeImmutable shiftDate
        -string shift
        -string name
        -array members
        -array episodeIds
    }
    class AuditEvent {
        +ENTITY_PATIENT = Patient$
        +ENTITY_EPISODE = EpisodeOfCare$
        +ENTITY_APPOINTMENT = Appointment$
        +ENTITY_CARE_PLAN = CarePlan$
        +ENTITY_CLINICAL_IMPRESSION = ClinicalImpression$
        +ENTITY_EPISODE_DIAGNOSIS = EpisodeDiagnosis$
        +AUTHOR_UNKNOWN = non identifié$
        -?int idAuditEvent
        -string entity
        -int|string entityId
        -string field
        -?string oldValue
        -?string newValue
        -string author
        -?string detail
        -?DateTimeImmutable recordedAt
    }
    class RecordFields {
        <<catalogue>>
        +SECTIONS$
        +PATIENT$
        +EPISODE$
        +BLOOD_TYPES$
        +DECEASED_OPTIONS$
        +TEXT_MAX = 10000$
    }
    class ClinicalScales {
        <<catalogue>>
        +ASA$
        +NYHA$
        +MCCABE$
        +KNAUS$
        +GIR$
        +INTERMACS$
        +GLASGOW$
        +GLASGOW_COMPONENTS$
        +IGS2$
        +ISS$
        +ARRIVAL_GRADES$
        +OBSERVATION_LISTS$
    }

    EpisodeOfCare "0..*" --> "1" Patient : idPatient
    EpisodeOfCare "0..*" --> "0..1" Practitioner : idReferringPractitioner
    AllergyIntolerance "0..*" --> "1" Patient : idPatient
    AllergyIntolerance "0..*" --> "1" Substance : idSubstance
    CarePlan "0..*" --> "1" EpisodeOfCare : idEpisodeOfCare
    CarePlan "0..*" --> "1" Practitioner : idPrescriber
    CarePlan "0..*" --> "0..1" Practitioner : idValidator
    CarePlan "0..*" --> "0..1" PlanDefinition : idPlanDefinition
    CarePlan "0..*" --> "0..1" ClinicalImpression : idClinicalImpression
    ClinicalImpression "0..*" --> "1" EpisodeOfCare : idEpisodeOfCare
    ClinicalImpression "0..*" --> "1" Practitioner : idPractitioner
    ClinicalImpression "1" *-- "0..*" ClinicalObservation : observations
    ClinicalImpression "1" *-- "0..1" ShockRoomAssessment : shockRoomAssessment
    ClinicalImpression "1" *-- "0..*" ClinicalImpressionNote : notes
    EpisodeDiagnosis "0..*" --> "1" EpisodeOfCare : idEpisodeOfCare
    EpisodeDiagnosis "0..*" --> "0..1" ClinicalImpression : idClinicalImpression
    EpisodeDiagnosis "0..*" --> "1" Pathology : idPathology
    PlanDefinition "0..*" --> "0..1" Pathology : idPathology
    CarePlan "1" *-- "0..*" RequestLine : lines
    RequestLine <|-- ServiceRequest
    RequestLine <|-- MedicationRequest
    RequestLine "0..*" --> "1" ActivityDefinition : idActivityDefinition
    RequestLine "0..*" --> "0..1" Practitioner : idStoppedBy
    MedicationRequest "0..*" --> "1" Medication : idMedication
    Appointment "0..*" --> "1" RequestLine : idServiceRequest ou idMedicationRequest
    PlanDefinition "1" *-- "0..*" PlanDefinitionAction : actions
    PlanDefinitionAction "0..*" --> "1" ActivityDefinition : idActivityDefinition
    PlanDefinitionAction "0..*" --> "0..1" Medication : idMedication
    CareTeam "0..*" --> "0..*" Practitioner : members
    CareTeam "0..*" --> "0..*" EpisodeOfCare : episodeIds
    AuditEvent ..> Patient : trace
    AuditEvent ..> EpisodeOfCare : trace
    AuditEvent ..> Appointment : trace
    AuditEvent ..> CarePlan : trace
    AuditEvent ..> ClinicalImpression : trace
    AuditEvent ..> EpisodeDiagnosis : trace
    ClinicalObservation ..> ClinicalScales : listes
    ShockRoomAssessment ..> ClinicalScales : échelles
    Patient ..> RecordFields : details
    EpisodeOfCare ..> RecordFields : details
    EpisodeOfCare ..> ClinicalScales : scores
```

Les entités se référencent par identifiant, sauf `CarePlan.lines`, `PlanDefinition.actions`,
`ClinicalImpression.observations` et `ClinicalImpression.shockRoomAssessment` qui contiennent les objets. Les champs
de `ShockRoomAssessment` sont regroupés par type pour la lisibilité (liste complète : `ShockRoomAssessment::FIELDS`). `Medication` ne porte pas `idSubstance` : le lien médicament allergène est lu par
`ReferenceDataDao::medicationSubstances()`. Le statut `ANNULE` d'un soin n'a pas de constante dans `Appointment` :
il est écrit en SQL par `AppointmentDao` et `CarePlanDao`.

### DAO et entités

Tiré de `src/Dao/` (branche `main` du 2026-11-04) : seuls endroits où apparaissent les colonnes SQL.

```mermaid
classDiagram
    direction LR
    class PatientDao {
        +findById(id) ?Patient
        +findByIpp(ipp) ?Patient
        +searchByWords(words, limit) array
        +nextIpp() int
        +insert(patient) int
        +update(patient) void
        +updateDetailIfUnchanged(id, column, new, expected) bool
        +markRemoved(idPatient) bool
    }
    class EpisodeOfCareDao {
        +findById(id) ?EpisodeOfCare
        +findByNumber(number) ?EpisodeOfCare
        +findByPatient(idPatient) array
        +findOngoing() array
        +findByHealthcareService(idService) array
        +insert(episode) EpisodeOfCare
        +updateDischarge(idEpisodeOfCare, dischargeDate) bool
        +updateDetailIfUnchanged(id, column, new, expected) bool
    }
    class AllergyIntoleranceDao {
        +findByPatient(idPatient) array
        +insert(allergy) int
        +updateCriticality(idAllergy, idPatient, criticality) bool
        +delete(idAllergy, idPatient) bool
    }
    class SubstanceDao {
        +findAll() array
        +findById(idSubstance) ?Substance
    }
    class AuditEventDao {
        +insert(event) int
        +findForRecord(idPatient, idEpisode, limit) array
        +findByEntity(entity, entityId) array
        +findByEntities(entity, entityIds) array
    }
    class CarePlanDao {
        +findByEpisodeOfCare(idEpisodeOfCare) array
        +insert(carePlan) int
        +markValidated(idCarePlan, idValidator) bool
        +markStopped(isMedication, idLine, idStoppedBy, now) bool
        +findActiveLinesOfOngoingEpisodes(from) array
        +addAppointments(line, plannedTimes) int
    }
    class PlanDefinitionDao {
        +findActive() array
        +findById(idPlanDefinition) ?PlanDefinition
    }
    class AppointmentDao {
        +findByRequest(idRequest, isMedication) array
        +countByPatientAndStatus(idPatient, status) int
        +findWithEpisode(idAppointment) ?array
        +close(idAppointment, status, timeOfCompletion, timeRecorded, comment) bool
        +cancelPlannedForEpisode(idEpisodeOfCare, after, reason) int
        +updateComment(idAppointment, comment) void
    }
    class CareTeamDao {
        +findForShift(idHealthcareService, date, shift) array
        +findForPractitioner(idPractitioner, date, shift) array
        +insert(team) int
        +remove(idCareTeam, removedAt) bool
    }
    class ReferenceDataDao {
        +medications() array
        +medicationSubstances() array
        +healthcareServices() array
        +activityDefinitions() array
        +practitioners() array
        +doctors() array
        +practitioner(idPractitioner) ?Practitioner
    }
    class ActivityDefinitionDao {
        +findById(id) ?ActivityDefinition
    }
    class MedicationDao {
        +findById(id) ?Medication
    }
    class ClinicalImpressionDao {
        +findById(idClinicalImpression) ?ClinicalImpression
        +findForUpdate(idClinicalImpression) ?ClinicalImpression
        +findActiveByEpisodeOfCare(idEpisodeOfCare) array
        +findActiveShockRoomId(idEpisodeOfCare) ?string
        +insert(impression) string
        +update(impression, expected) bool
        +softDelete(idClinicalImpression) bool
        +insertObservation(observation, idClinicalImpression) string
        +updateObservation(observation, expected) bool
        +softDeleteObservation(expected) bool
    }
    class ClinicalObservationDao {
        +findById(idClinicalObservation) ?ClinicalObservation
        +findByClinicalImpression(idClinicalImpression) array
        +findByClinicalImpressions(idClinicalImpressions) array
        +insert(observation, idClinicalImpression) string
        +update(observation, expected) bool
        +softDelete(idClinicalObservation, expected) bool
        +softDeleteByClinicalImpression(idClinicalImpression) int
    }
    class ShockRoomAssessmentDao {
        +findByClinicalImpression(idClinicalImpression) ?ShockRoomAssessment
        +findByClinicalImpressions(idClinicalImpressions) array
        +insert(assessment, idClinicalImpression) string
        +update(assessment, expected) bool
    }
    class ClinicalImpressionNoteDao {
        +findByClinicalImpressions(idClinicalImpressions) array
        +insert(note) string
    }
    class EpisodeDiagnosisDao {
        +findById(idEpisodeDiagnosis) ?EpisodeDiagnosis
        +findForUpdate(idEpisodeDiagnosis) ?EpisodeDiagnosis
        +findByEpisodeOfCare(idEpisodeOfCare) array
        +findRemovedByEpisodeOfCare(idEpisodeOfCare) array
        +findByClinicalImpression(idClinicalImpression) array
        +insert(diagnosis) string
        +updateStatus(idEpisodeDiagnosis, clinicalStatus, verificationStatus, note) bool
        +softDelete(idEpisodeDiagnosis) bool
    }
    class PathologyDao {
        +findAll() array
        +findById(idPathology) ?Pathology
    }
    class Transaction {
        +run(treatment) mixed
    }

    PatientDao ..> Patient
    PatientDao ..> RecordFields
    EpisodeOfCareDao ..> EpisodeOfCare
    EpisodeOfCareDao ..> RecordFields
    AllergyIntoleranceDao ..> AllergyIntolerance
    SubstanceDao ..> Substance
    AuditEventDao ..> AuditEvent
    CarePlanDao ..> CarePlan
    CarePlanDao ..> ServiceRequest
    CarePlanDao ..> MedicationRequest
    PlanDefinitionDao ..> PlanDefinition
    PlanDefinitionDao ..> PlanDefinitionAction
    AppointmentDao ..> Appointment
    CareTeamDao ..> CareTeam
    ReferenceDataDao ..> Practitioner
    ActivityDefinitionDao ..> ActivityDefinition
    MedicationDao ..> Medication
    ClinicalImpressionDao *-- ClinicalObservationDao
    ClinicalImpressionDao *-- ShockRoomAssessmentDao
    ClinicalImpressionDao *-- ClinicalImpressionNoteDao
    ClinicalImpressionNoteDao ..> ClinicalImpressionNote
    PathologyDao ..> Pathology
    ClinicalImpressionDao ..> ClinicalImpression
    ClinicalObservationDao ..> ClinicalObservation
    ShockRoomAssessmentDao ..> ShockRoomAssessment
    EpisodeDiagnosisDao ..> EpisodeDiagnosis
```

Évaluations patient (sprint 1, modèle v2 au sprint 2) : `ClinicalImpressionDao` crée lui-même ses deux DAO de fiches
et de bilan (même PDO) et enregistre l'évaluation, ses fiches et son bilan dans une seule transaction ; il écrit et
relit la colonne JSON `details`. `ShockRoomAssessmentDao` construit ses requêtes à partir de
`ShockRoomAssessment::FIELDS` (nom de colonne => type), seule liste des 45 champs du bilan. Les quatre DAO calculent
leurs ids `VARCHAR(20)` par `MAX(CAST(id AS UNSIGNED)) + 1 … FOR UPDATE` et ne lisent que les lignes actives
(`removedAt IS NULL`, celui de l'évaluation pour un bilan). Au sprint 2, `EvaluationService` les utilise pour l'UC1
(création d'une évaluation classique) et l'historique du dossier.

UC3 à UC5 (sprint 2, US-03 / US-05 / US-06) : `findActiveByEpisodeOfCare()` lit l'historique trié par
`effectiveDateTime DESC` et charge les fiches de toutes les évaluations en une requête
(`ClinicalObservationDao::findByClinicalImpressions()`). Concurrence optimiste : `update(nouvelle, attendue)` ajoute
à l'UPDATE la clause « colonnes modifiables encore égales à celles lues » (`<=>`, `JSON_EQUALS` pour `details`) et
renvoie false si la ligne a changé ; `findForUpdate()` relit l'évaluation verrouillée (`FOR UPDATE`) dans la
transaction de modification ou de suppression. L'évaluation est la racine de l'agrégat : le service passe par
`ClinicalImpressionDao` pour ses fiches (`insertObservation`, `updateObservation`, `softDeleteObservation`).
`softDelete()` met `removedAt` sur l'évaluation et ses fiches : aucune requête DELETE (RG10).

### Services de l'admission et des patients

Tiré de `src/Service/` (branche `main` du 2026-11-04) : admission, liste, recherche, modification et suppression
d'un patient.

```mermaid
classDiagram
    direction LR
    class AdmissionService {
        +ALLOWED_SEXES = M, F$
        +IPP_PATTERN = 6 à 9 chiffres$
        +NAME_MAX_LENGTH = 50$
        +MEASURE_MAX = 999.99$
        +validate(data, referenceDataSets) array
        +validatePatientIdentity(data) array
        +validateIpp(ipp)$ ?string
        +admit(data, referenceDataSets) EpisodeOfCare
    }
    class FieldValidationService {
        +validate(specs, values) array
        +normalize(specs, values) array
    }
    class EpisodeOfCareService {
        +getEpisodeOfCare(idEpisodeOfCare) EpisodeOfCare
        +getEpisodeOfCareByNumber(episodeNumber) EpisodeOfCare
        +openEpisodeOfCare(idPatient, ...) EpisodeOfCare
        +changeLocation(idEpisodeOfCare, bedNumber, boxNumber) EpisodeOfCare
        +closeEpisodeOfCare(idEpisodeOfCare, dischargeDate) EpisodeOfCare
    }
    class PatientListService {
        +listAll(search) array
        +cleanSearch(search)$ ?string
    }
    class PatientSearchService {
        +MIN_LENGTH = 2$
        +LIMIT = 20$
        +search(query) array
        +record(idPatient) ?array
        +isIpp(query)$ bool
        +hasHomonyms(results)$ bool
    }
    class IppSearchService {
        +search(ipp) ?array
    }
    class PatientUpdateService {
        +find(idPatient) ?Patient
        +edit(idPatient, data) array
    }
    class PatientDeletionService {
        +refusalReason(hasOngoingEpisode, completedCareCount)$ ?string
        +prepare(idPatient) ?array
        +delete(idPatient) ?string
    }

    AdmissionService --> PatientDao
    AdmissionService --> EpisodeOfCareService
    AdmissionService --> AllergyIntoleranceDao
    AdmissionService --> AuditEventDao
    AdmissionService --> RecordEditService
    AdmissionService *-- FieldValidationService
    EpisodeOfCareService --> EpisodeOfCareDao
    PatientListService --> PatientDao
    PatientListService --> EpisodeOfCareDao
    PatientListService --> ReferenceDataDao
    PatientListService ..> EpisodeHistoryService
    PatientSearchService --> PatientDao
    PatientSearchService --> AllergyIntoleranceDao
    IppSearchService --> PatientDao
    IppSearchService --> AllergyIntoleranceDao
    PatientUpdateService --> PatientDao
    PatientUpdateService --> AdmissionService
    PatientDeletionService --> PatientDao
    PatientDeletionService --> EpisodeOfCareDao
    PatientDeletionService --> AppointmentDao
    PatientDeletionService --> AuditEventDao
```

### Services du dossier de séjour

Tiré de `src/Service/` (branche `main` du 2026-11-04) : dossier, édition en ligne, parties du dossier, fin de séjour,
décès et allergies.

```mermaid
classDiagram
    direction LR
    class PatientRecordService {
        +record(idEpisodeOfCare) ?array
        +presentBanner(...)$ array
        +presentAllergies(allergies)$ array
        +allergens(allergies)$ array
        +isDeceased(patient)$ bool
        +age(birth, today)$ ?int
    }
    class EpisodeHistoryService {
        +ongoing(episodes)$ ?EpisodeOfCare
        +recordEpisode(episodes)$ ?EpisodeOfCare
        +present(episodes, services, displayedId)$ array
    }
    class DerivedMeasuresService {
        +bmi(weightKg, heightCm)$ ?float
        +bodySurfaceArea(weightKg, heightCm)$ ?float
        +predictedBodyWeight(sex, heightCm)$ ?float
        +tidalVolumeRange(predictedBodyWeightKg)$ ?array
    }
    class RecordEditService {
        +STATUS_SAVED, UNCHANGED, NOT_FOUND, FORBIDDEN_FIELD, INVALID, CONFLICT$
        +editableFields(entity) array
        +update(entity, id, field, newValue, oldValue, author, ...) array
        +history(idPatient, idEpisode, limit) array
    }
    class RecordSectionService {
        +STATUS_SAVED, INVALID, CONFLICT, NOT_FOUND, AUTH$
        +partFields(part, services, doctors)$ array
        +updatePart(idEpisodeOfCare, part, values, oldValues, idValidator, password) array
        +endStay(idEpisodeOfCare, date, time, idValidator, password) array
        +declareDeath(idEpisodeOfCare, date, time, oldDeceased, idValidator, password) array
    }
    class AllergyIntoleranceService {
        +add(idEpisodeOfCare, idSubstance, criticality) int
        +remove(idEpisodeOfCare, idAllergy) void
    }
    class EvaluationService {
        +FORM_ERROR, AGGRESSION_FACTOR, RESTING_ENERGY_EXPENDITURE, AUDIT_FIELD_CREATED$
        +emptyInput() array
        +validate(input) array
        +createStandard(idEpisodeOfCare, input) string
        +doctors() array
        +form(idEpisodeOfCare) ?array
        +history(idEpisodeOfCare) array
        +getHistoryByEpisode(idEpisodeOfCare) array
        +editForm(idClinicalImpression) ?array
        +updateStandard(idClinicalImpression, input) array
        +softDelete(idClinicalImpression, input) array
        +toInput(impression)$ array
        +fingerprint(input)$ string
        +fieldLabel(field)$ string
        +presentTrail(events, practitionerNames)$ array
        +present(impression, practitionerNames)$ array
    }
    class ShockRoomService {
        +FIELDS, SECTIONS, ORIENTATIONS, CONFLICT_MESSAGE$
        +emptyInput() array
        +formFields()$ array
        +validate(input) array
        +create(idEpisodeOfCare, input) string
        +form(idEpisodeOfCare) ?array
        +doctors() array
        +toInput(impression)$ array
        +presentSections(impression)$ array
        +headline(impression)$ ?string
        +update(idClinicalImpression, input) array
        +softDelete(idClinicalImpression, input) array
        +editForm(idClinicalImpression, restoreEvent) ?array
        +normalized(input)$ array
        +fingerprint(input)$ string
        +fieldLabel(field)$ string
        +trailValue(field, value)$ ?string
    }
    class DiagnosisService {
        +create(idEpisodeOfCare, input) string
        +changeStatus(idEpisodeDiagnosis, input) array
        +softDelete(idEpisodeDiagnosis, input) array
        +getSuggestedPlanDefinitions(idEpisodeOfCare) array
        +forEpisode(idEpisodeOfCare, evaluationLabels) array
    }

    PatientRecordService --> EpisodeOfCareDao
    PatientRecordService --> PatientDao
    PatientRecordService --> AllergyIntoleranceDao
    PatientRecordService --> SubstanceDao
    PatientRecordService --> ReferenceDataDao
    PatientRecordService ..> EpisodeHistoryService
    PatientRecordService ..> DerivedMeasuresService
    RecordEditService --> PatientDao
    RecordEditService --> EpisodeOfCareDao
    RecordEditService --> AuditEventDao
    RecordEditService --> ReferenceDataDao
    RecordEditService *-- FieldValidationService
    RecordSectionService --> PatientDao
    RecordSectionService --> EpisodeOfCareDao
    RecordSectionService --> EpisodeOfCareService
    RecordSectionService --> RecordEditService
    RecordSectionService --> AuditEventDao
    RecordSectionService --> ReferenceDataDao
    RecordSectionService --> AdmissionService
    RecordSectionService --> AppointmentDao
    AllergyIntoleranceService --> EpisodeOfCareDao
    AllergyIntoleranceService --> AllergyIntoleranceDao
    AllergyIntoleranceService --> SubstanceDao
    AllergyIntoleranceService --> PatientDao
    EvaluationService --> ClinicalImpressionDao
    EvaluationService --> AuditEventDao
    EvaluationService --> Transaction
    EvaluationService --> PatientRecordService
    EvaluationService --> ReferenceDataDao
    EvaluationService ..> EvaluationRejected : lève
    EvaluationService ..> ShockRoomService : présente un bilan (UC6)
    ShockRoomService --> ClinicalImpressionDao
    ShockRoomService --> AuditEventDao
    ShockRoomService --> Transaction
    ShockRoomService --> PatientRecordService
    ShockRoomService --> ReferenceDataDao
    ShockRoomService ..> EvaluationRejected : lève
    DiagnosisService --> EpisodeDiagnosisDao
    DiagnosisService --> PathologyDao
    DiagnosisService --> PlanDefinitionDao
    DiagnosisService --> ClinicalImpressionDao
    DiagnosisService --> AuditEventDao
    DiagnosisService --> Transaction
    DiagnosisService --> PatientRecordService
    DiagnosisService --> ReferenceDataDao
    DiagnosisService ..> EvaluationRejected : lève
```

`EvaluationService` (sprint 2, UC1) : `validate()` est pure (horloge injectée) et renvoie les erreurs indexées par nom
de champ du formulaire (`observations[NEUROLOGICAL][value]`…), que `form.js` affiche sous le champ. `createStandard()`
vérifie le séjour (inexistant ou clos : 404), le médecin (hors liste des praticiens habilités RG5 : 403), la saisie et
l'authentification factice (422), puis écrit l'évaluation, ses fiches renseignées et la trace `AuditEvent` (champ
`creation`, auteur « Dr … (médecin, authentification factice) ») dans une seule transaction. Les refus sont des
`EvaluationRejected` qui portent les erreurs et le code HTTP.

Modification (UC4) : `editForm()` pré-remplit le formulaire (`toInput()`) et y joint l'empreinte `version`
(SHA-256 des champs modifiables normalisés, `fingerprint()`). `updateStandard()` contrôle droits et saisie comme la
création, puis, dans une transaction : relit l'évaluation verrouillée, compare son empreinte à celle du formulaire
(différente : 409, rien n'est écrit), calcule les champs modifiés (aucun : 422), met à jour l'en-tête avec la clause
optimiste, crée, met à jour ou retire les fiches système par système, recalcule la DER si le niveau d'agression
change, et écrit une trace `AuditEvent` par champ modifié (`field` = nom du champ du formulaire, `oldValue`,
`newValue`, `detail` = libellé). Suppression (UC5) : `softDelete()` exige un médecin habilité (403) et son mot de
passe (422), retire l'évaluation et ses fiches (`removedAt`) et trace l'annulation (champ `suppression`, motif
facultatif dans `detail`). `history()` joint à chaque évaluation son **suivi des modifications** (retour PO du
30/11/2026) : toutes ses traces lues en une requête (`AuditEventDao::findByEntities()`), mises en forme par
`presentTrail()` (une entrée par création, enregistrement ou suppression, avec date, auteur et, champ par champ,
ancienne et nouvelle valeur, codes des listes traduits en libellés), affichées par `components/evaluation_trail.php`.

`ShockRoomService` (sprint 4, UC2 : création du bilan de déchocage) : `FIELDS` décrit les 44 champs saisis (libellé
de l'écran du service, type, longueur ou bornes, unité) et `SECTIONS` les 4 blocs de la spécification découpés en
groupes de l'écran ; le formulaire, la validation et la lecture seule en découlent. `validate()` est pure (bornes
officielles de `ClinicalScales` pour Glasgow, IGS II et ISS, ≥ 0 pour les durées, volumes et quantités, longueurs
des colonnes, heure d'arrivée obligatoire, bilan non vide). `create()` contrôle le séjour (404), le médecin (403),
l'unicité du bilan actif (`ClinicalImpressionDao::findActiveShockRoomId()`, 409), la saisie et l'authentification
factice (422), puis écrit l'évaluation `SHOCK_ROOM`, son `ShockRoomAssessment` et la trace `AuditEvent` (champ
`creation`) dans une transaction ; une violation de `uq_clinicalimpression_shockroom` (deux validations
simultanées) est aussi rendue en 409. Le bilan lésionnel est saisi région par région (`lesions[…]`,
`ShockRoomAssessment::LESION_REGIONS`) et stocké dans le JSON `lesionDetails`. `presentSections()` et `headline()`
servent à `EvaluationService::present()` pour afficher le bilan dans l'historique (UC6).

Sprint 5 (UC7, UC8) : `editForm()` pré-remplit le formulaire (`toInput()`) avec l'empreinte `version`
(`fingerprint()` : SHA-256 de `normalized()`, qui réécrit les nombres pour que « 13.2 » et « 13,2 » soient la même
valeur). `update()` contrôle droits et saisie comme la création, puis, dans une transaction : relecture verrouillée,
comparaison des empreintes (409), champs modifiés (aucun : 422), `ClinicalImpressionDao::update()` si un champ de
l'évaluation a changé et `updateShockRoomAssessment()` si un champ du bilan a changé, chacun avec la clause
optimiste (`<=>`, `JSON_EQUALS` pour `lesionDetails`), puis une trace par champ (`field` = nom du champ du
formulaire, ex. `lesions[head]`). `softDelete()` retire l'évaluation (`removedAt`, le bilan la suit) : la colonne
générée `shockRoomKey` passe à NULL et libère la place d'un nouveau bilan.

Retours PO du 02/12/2026 (`EvaluationService`) : `removedHistory()` (évaluations supprimées, contenu au moment de la
suppression : fiches retirées avec elles par `ClinicalObservationDao::findRemovedWithImpressions()`), `restore()`
(`ClinicalImpressionDao::restore()` rétablit l'évaluation et les fiches retirées avec elle ; 409 si un autre bilan de
déchocage est actif), `addNote()` (observation complémentaire, table `ClinicalImpressionNote`, HL7
`ClinicalImpression.note`), `restoredValue()` (« Revenir à cette valeur » : l'ancienne valeur d'une trace est replacée
dans le formulaire de modification, rien n'est écrit). `presentTrail()` reconnaît la suppression, la restauration et
les observations, et utilise les libellés du bilan pour un `SHOCK_ROOM`.

`DiagnosisService` (US-07) : diagnostics du séjour (`EpisodeDiagnosis`). Le statut affiché (PROVISIONAL, CONFIRMED,
RESOLVED, REFUTED) est déduit des deux colonnes du modèle v2 (`clinicalStatus`, `verificationStatus`,
`EpisodeDiagnosis::getStatus()` / `columnsFor()`) : aucune colonne ajoutée. Changements admis :
`EpisodeDiagnosis::TRANSITIONS`. Doublon actif sur une pathologie : 409 (contrôle puis contrainte
`uq_episodediagnosis_pathology`). `getSuggestedPlanDefinitions()` : protocoles actifs des pathologies provisoires ou
confirmées (`PlanDefinitionDao::findActiveByPathologies()`), injectés par `CarePlanController` dans l'écran B3.

### Services des prescriptions, de l'agenda et des équipes

Tiré de `src/Service/` (branche `main` du 2026-11-04) : ordonnances, protocoles, agenda, actions sur un soin et
équipes de rotation. `AgendaGenerationService` est appelé par `bin/generate-agenda.php`, pas par un contrôleur.

```mermaid
classDiagram
    direction LR
    class CarePlanService {
        +MAX_LINES = 50$
        +NOTE_MAX_LENGTH = 1000$
        +MAX_LINE_DAYS = 365$
        +MEDICATION_ACTIVITY = Administration médicamenteuse$
        +listing(idEpisodeOfCare) ?array
        +validatedLines(idEpisodeOfCare, allergens) array
        +checkInput(input) array
        +prescribe(idEpisodeOfCare, input) int
        +allergyConflicts(lines, medicationAllergens, medications)$ array
        +checkAllergies(conflicts, override)$ array
        +checkValidatorAuth(idValidator, password, doctors)$ ?string
        +validateCarePlan(idEpisodeOfCare, idCarePlan, idValidator, password) void
        +stopLine(idEpisodeOfCare, isMedication, idLine, idStoppedBy, password) void
    }
    class PlanDefinitionService {
        +activePlans() array
        +linesToPrefill(idPlanDefinition, appliedAt) array
    }
    class AgendaService {
        +shiftEnd(now)$ DateTimeImmutable
        +getAgenda(idEpisodeOfCare) array
        +getAgendaService(idHealthcareService) array
        +presentDay(carePlans, day, now, carryOverdue)$ array
        +presentWeek(carePlans, day, now)$ array
        +presentShift(episodes, start, end, now)$ array
        +presentBoard(service, now, selected)$ array
    }
    class AgendaGenerationService {
        +HORIZON_DAYS = 7$
        +expectedTimes(line, from, until)$ array
        +missingTimes(expected, existing)$ array
        +generate(now, days) array
    }
    class AppointmentService {
        +ACTIONS = done, not_done, note$
        +EARLIEST_COMPLETION_HOURS = 8$
        +COMMENT_MAX = 100$
        +canPerform(role, isMedication)$ bool
        +validate(input, performers, now)$ array
        +apply(idEpisodeOfCare, idAppointment, input, now) array
    }
    class CareTeamService {
        +NAME_MAX = 30$
        +currentShift(now)$ array
        +window(date, shift)$ array
        +validate(input, practitioners, episodes, teams)$ array
        +create(idHealthcareService, date, shift, input, ...) array
        +remove(idCareTeam, now) bool
    }

    CarePlanService --> CarePlanDao
    CarePlanService --> ReferenceDataDao
    CarePlanService --> PatientRecordService
    CarePlanService --> AuditEventDao
    PlanDefinitionService --> PlanDefinitionDao
    AgendaService --> CarePlanDao
    AgendaService --> AppointmentDao
    AgendaService --> ActivityDefinitionDao
    AgendaService --> EpisodeOfCareDao
    AgendaService --> MedicationDao
    AgendaService --> PatientDao
    AgendaService --> AuditEventDao
    AgendaService --> AllergyIntoleranceDao
    AgendaGenerationService --> CarePlanDao
    AgendaGenerationService --> AppointmentDao
    AppointmentService --> AppointmentDao
    AppointmentService --> AuditEventDao
    CareTeamService --> CareTeamDao
```

### Contrôleurs

Tiré de `src/Controller/` et du câblage de `public/index.php` (branche `main` du 2026-11-04). Chaque méthode publique
sert une route (voir « Pages et endpoints »).

```mermaid
classDiagram
    direction LR
    class PatientController {
        +showAdmissionForm() void
        +create() void
        +list() void
        +search() void
        +record() void
        +searchByIpp() void
        +edit() void
        +update() void
        +confirmDeletion() void
        +delete() void
    }
    class EpisodeOfCareController {
        +show() void
        +addAllergy() void
        +removeAllergy() void
        +getAgenda() void
    }
    class RecordController {
        +update() void
        +updatePart() void
        +endStay() void
        +declareDeath() void
    }
    class CarePlanController {
        +list() void
        +newForm() void
        +create() void
        +validate() void
        +stop() void
        +protocolLines() void
    }
    class CareController {
        +act() void
    }
    class ServiceController {
        +getAgenda() void
    }
    class TeamController {
        +teams() void
        +create() void
        +remove() void
        +planning() void
    }
    class EvaluationController {
        +newForm() void
        +create() void
        +editForm() void
        +update() void
        +delete() void
        +restore() void
        +addNote() void
        +readInput(post)$ array
    }
    class ShockRoomController {
        +newForm() void
        +create() void
        +editForm() void
        +update() void
        +delete() void
        +readInput(post)$ array
    }
    class DiagnosisController {
        +create() void
        +status() void
        +delete() void
        +suggestedProtocols() void
    }

    PatientController --> AdmissionService
    PatientController --> PatientListService
    PatientController --> PatientUpdateService
    PatientController --> IppSearchService
    PatientController --> PatientSearchService
    PatientController --> PatientDeletionService
    EpisodeOfCareController --> PatientRecordService
    EpisodeOfCareController --> CarePlanService
    EpisodeOfCareController --> AgendaService
    EpisodeOfCareController --> EpisodeOfCareService
    EpisodeOfCareController --> AllergyIntoleranceService
    EpisodeOfCareController --> RecordEditService
    EpisodeOfCareController --> AppointmentService
    EpisodeOfCareController --> EvaluationService
    EvaluationController --> EvaluationService
    ShockRoomController --> ShockRoomService
    DiagnosisController --> DiagnosisService
    EpisodeOfCareController --> DiagnosisService
    CarePlanController --> DiagnosisService
    RecordController --> RecordEditService
    RecordController --> RecordSectionService
    CarePlanController --> CarePlanService
    CarePlanController --> PlanDefinitionService
    CareController --> AppointmentService
    ServiceController --> AgendaService
    ServiceController --> AppointmentService
    TeamController --> CareTeamService
    TeamController --> CareTeamDao
    TeamController --> AgendaService
    TeamController --> AppointmentService
```

## Décisions de conception retrouvées dans le dépôt

- **Identité et IPP** : nom et prénom obligatoires, IPP facultatif (RG1, patient admis en urgence). L'existence d'un
  patient est vérifiée dans la base locale d'AURA (par IPP, puis par nom / prénom, sélection explicite d'un résultat) ;
  **OpenEMR n'est pas connecté** (hors périmètre), le SI est autonome.
- **Numéro de séjour** `AAAA-NNNNNN` généré uniquement par `EpisodeOfCareDao::insert()` dans une transaction verrouillée,
  jamais saisi.
- **Nommage** : SQL camelCase anglais HL7 (diagramme de classes du dossier de cadrage) ; tout le code en anglais
  HL7 (décision du 2026-11-03, qui remplace celle du 2026-10-21) ; messages, URL, commentaires, commits en français.
- **Soin planifié = rendez-vous de soin** (`Appointment`), généré à l'enregistrement d'une prescription ;
  le retard est un calcul d'affichage (`AgendaService::presentDay()`), pas une donnée. Chaque jour,
  `bin/generate-agenda.php` prolonge l'agenda jusqu'à J + 7 sans doublon (RG9).
- **Trois rotations, une seule référence** (décision du 2026-11-04) : matin 6 h à 14 h, après-midi 14 h à 22 h,
  nuit 22 h à 6 h (`CareTeam::SHIFTS`). Elles bornent l'agenda (sections), la validation anticipée d'un soin
  (jusqu'à la fin de la rotation en cours, `AgendaService::shiftEnd()`), les équipes et « Mon planning »
  (`CareTeamService`). Bornes à confirmer avec le service.
- **Validation médicale** (RG5) : une ordonnance est validée dans son ensemble par un praticien dont le rôle a
  `canValidate` ; seules les lignes validées et non arrêtées apparaissent au dossier et à l'agenda.
- **Suppression** : logique en principe (`removedAt`, voir README, « Conventions ») : `Patient`, `CareTeam`,
  `ClinicalImpression`, `ClinicalObservation`, `EpisodeDiagnosis` (le bilan de déchocage suit son évaluation).
  `AllergyIntolerance` n'a pas de `removedAt` : le retrait d'une allergie est physique (dette tracée, décision du
  2026-10-21). Les lignes de prescription s'arrêtent (`stoppedAt`) et les soins s'annulent (`ANNULE`) : rien
  n'est supprimé.
- **Pas d'authentification réelle des praticiens** : l'édition en ligne d'un champ, la modification d'une partie, la
  fin de séjour, le décès, l'enregistrement (prescripteur médecin), la validation et l'arrêt d'une prescription, et
  les actions sur un soin passent par une **authentification factice** (praticien choisi dans une liste + mot de passe
  non vérifié) ; la trace porte le nom du praticien. L'admission trace « non identifié » ; la modification de
  l'identité par `/patients/modifier` n'écrit aucune trace (les modifications faites depuis le dossier du séjour sont
  tracées). Le groupe sanguin et le décès sont réservés au médecin : pas de crayon d'édition en ligne pour eux, le
  décès est refusé par `POST /sejour/champ/modifier` ; à l'admission d'un patient connu, un groupe sanguin déjà
  renseigné ne change pas. Jeton CSRF sur toutes les écritures (POST).
- **Heure** : l'application fixe son fuseau à Europe/Paris (`public/index.php`), quel que soit `date.timezone`.
- **Formulaires** : validation côté serveur d'abord (`AdmissionService::validate()`, `FieldValidationService`),
  l'HTML (`required`, `min`…) n'est qu'un confort ; envoi AJAX par `form.js` avec repli sans JavaScript.
- **Champs complémentaires** : catalogue déclaratif `RecordFields` (champ = colonne = clé de domaine), liste blanche
  pour l'admission et l'édition en ligne ; échelles cliniques sourcées (`ClinicalScales`), formules sourcées
  (`DerivedMeasuresService`).
- **Évaluations patient** (sprint 1, 2026-11-18) : une évaluation (`ClinicalImpression`, HL7 FHIR ClinicalImpression)
  regroupe les fiches de suivi par système (`ClinicalObservation`, FHIR Observation) et, après SMUR / SAMU, un bilan
  de déchocage (`ShockRoomAssessment`) ; les diagnostics du séjour (`EpisodeDiagnosis`, FHIR Encounter.diagnosis)
  pointent le référentiel `Pathology`, qui mène aux protocoles. Les données générales d'examen (poids, taille, IMC)
  restent sur le séjour. Listes et scores sourcés dans `ClinicalScales` ; les listes sans échelle de référence
  (rythme ECG, support ventilatoire, examen abdominal) sont à faire valider par le service.
- **Évaluations, modèle v2 et UC1** (sprint 2, 2026-11-25) : colonnes renommées selon HL7 FHIR (`effectiveDateTime`,
  `description`, `summary`, `valueCodeableConcept`, `note`, `interpretation`, `clinicalStatus` /
  `verificationStatus`), un seul bilan de déchocage actif par séjour (`shockRoomKey`, comme `activeKey`), compléments
  JSON (`details`, `lesionDetails`). Le contrôle d'une fiche « non vide » et les bornes cliniques (facteur
  d'agression 1 à 3, IGS II ≤ 163) passent de la base au service, qui les renvoie champ par champ (422). L'écran
  cardiovasculaire a deux interprétations : l'ECG va dans la fiche, l'échocardiographie dans `details`. Création
  d'une évaluation classique depuis le dossier (bouton « Nouvelle évaluation »), validée par l'authentification
  factice d'un médecin dans une fenêtre modale, tracée dans `AuditEvent`. Migration
  `2026-11-25-evaluations-modele-v2.sql` pour une base qui avait la version du sprint 1.
- **Champs de l'évaluation classique selon l'écran du service** (mail du 24/11/2026) : « Examen et évaluation »
  (document initialement complété par, mesures et données générales calculées, DER, précautions, protocoles de
  recherche, évaluation générale), sept systèmes (VS/VC séparé de l'évaluation pulmonaire, sédation « Non » ou
  RASS), « Autres informations » (cutanéo-muqueuse, ostéo-articulaire, état métabolique, état infectieux,
  dépistage BMR, marqueurs biologiques anormaux : notes seulement) et « Conclusion » (synthèse clinique à
  l'admission, propositions, MG - Anamnèse, MG - Synthèse 1 et 2 ; plus d'orientation, réservée au déchocage).
  Les champs sans colonne propre vont dans `details` (`ClinicalImpression::DETAIL_KEYS`). La DER n'est plus saisie :
  `DerivedMeasuresService::basalEnergyExpenditure()` (Harris et Benedict révisée) × niveau d'agression. Les
  messages des contrôles natifs du navigateur sont traduits en français sur toutes les pages
  (`public/js/validation-fr.js`).
- **Modification et suppression d'une évaluation** (sprint 2, US-05 / US-06, 2026-11-30) : concurrence optimiste
  sans colonne de version ajoutée au modèle v2 : l'empreinte des valeurs affichées (SHA-256, champ caché `version`)
  est comparée, à l'enregistrement, à celle de l'évaluation relue verrouillée (`FOR UPDATE`) ; les UPDATE portent en
  plus la clause « valeurs encore égales à celles lues ». Conflit : 409, rien n'est écrit, le médecin recharge. Une
  trace `AuditEvent` par champ modifié. Un système vidé retire sa fiche (`removedAt`). La DER enregistrée est gardée
  tant que le niveau d'agression ne change pas. Suppression logique seulement (RG10), avec motif facultatif ; les
  deux actions restent possibles sur un séjour clos (résultats tardifs) et sont réservées aux médecins habilités.
  Sans connexion des praticiens, les boutons sont visibles de tous mais l'action exige un médecin (403 sinon).
- **Suivi des modifications et champs obligatoires** (retour PO du 30/11/2026) : chaque évaluation du dossier montre
  qui l'a créée et modifiée, quand, et l'ancienne et la nouvelle valeur de chaque champ (lecture seule, à partir
  des traces `AuditEvent` déjà écrites). Dans les formulaires d'évaluation, les champs obligatoires sont mis en
  évidence (badge « Obligatoire », liseré rouge tant qu'ils sont vides, badge sur le titre de la section, règles
  rappelées en tête) ; `components/field.php` ajoute la classe `form-row--required` aux champs obligatoires.
- **Bilan de déchocage, création** (sprint 4, US-03, 2026-12-02) : nouveau service `ShockRoomService`, contrôleur
  `ShockRoomController` et page `pages/evaluation/shock-room-form.php`, sur le modèle de l'évaluation classique
  (même fenêtre d'authentification factice, mêmes scripts). Champs et libellés de l'écran du service (captures du
  24/11/2026), rangés dans les 4 blocs de la spécification UC2. Un seul bilan actif par séjour : bouton « Bilan de
  déchocage » remplacé par un lien vers le bilan existant, 409 sinon. Aucune modification de schéma : le modèle v2
  avait déjà toutes les colonnes. « Histoire de la maladie » va dans `ClinicalImpression.description`,
  « Conclusion » dans `summary`, « Orientation post déchocage » dans `orientation`. Les antécédents et le traitement
  en cours sont rappelés en lecture seule depuis le dossier.
- **Bilan de déchocage, modification et suppression** (sprint 5, US-04, 2026-12-07) : mêmes mécanismes que l'UC4 /
  l'UC5 (empreinte de version, clause optimiste, une trace par champ, suppression logique). Aucune colonne de
  version ajoutée. Le médecin signataire ne change pas ; le médecin qui modifie signe les traces.
- **Retours PO du 02/12/2026** : une suppression reste visible (journal « Évaluations supprimées », diagnostics
  retirés) et peut être annulée (restauration, tracée) ; « Revenir à cette valeur » depuis le suivi ouvre le
  formulaire avec l'ancienne valeur, sans rien écrire. Observations complémentaires : nouvelle table
  `ClinicalImpressionNote` (migration `2026-12-07-observations-complementaires.sql`) plutôt qu'une modification de
  l'évaluation, pour garder intact ce qui a été conclu à l'instant de l'examen.
- **Diagnostics du séjour** (sprint 5, US-07) : les quatre statuts du backlog sont une vue des deux colonnes FHIR du
  modèle v2 (pas de nouvelle colonne). Un diagnostic se pose depuis le bloc du dossier ou depuis une évaluation
  (`idClinicalImpression`) ; il est rappelé dans la conclusion de cette évaluation. Les protocoles suggérés sont
  proposés dans l'écran B3 (« Appliquer » choisit le protocole dans les listes, rien n'est ajouté avant « OK »).
- **Schéma** : toute modification se fait dans `schema.sql` (base recréée) ; les fichiers `migrations/` mettent à
  jour une base existante, dans l'ordre de leurs noms, et se rejouent sans erreur.

## Glossaire

Les acronymes et les termes techniques ou métier employés dans ce document.

| Terme | Signification |
| --- | --- |
| AAAA-NNNNNN | Format du numéro de séjour : année d'admission sur quatre chiffres, un tiret, puis un compteur sur six chiffres qui repart à 000001 chaque année (exemple : 2026-000108). Généré par l'application, jamais saisi. |
| Accesseur (getter) | Méthode qui renvoie une valeur d'un objet sans la modifier (`getLastName()`). |
| Admission | Entrée d'un patient dans le service : création ou reprise du patient, ouverture d'un séjour, saisie des allergies. C'est la page d'accueil d'AURA (`/`). |
| AJAX | Envoi d'une requête par JavaScript sans recharger la page. Ici `form.js` envoie le formulaire et reçoit une réponse JSON (erreurs ou adresse de redirection). |
| Allergène | Substance à laquelle un patient est allergique. Dans AURA, les allergènes sont choisis dans un référentiel (table `Substance`). |
| ALTER (SQL) | Instruction SQL qui modifie une table existante (ajout d'une colonne, d'un index, d'une contrainte). Les migrations ajoutent surtout ; certaines suppriment puis recréent une contrainte. |
| ASA | Classification de l'état de santé d'un patient avant une anesthésie, de I (bonne santé) à VI, publiée par l'American Society of Anesthesiologists. Valeurs et source dans `ClinicalScales`. |
| Authentification factice | Fenêtre qui demande de choisir un praticien dans une liste et de saisir un mot de passe, mais qui ne vérifie pas ce mot de passe. Elle remplace provisoirement une vraie authentification ; le nom choisi est enregistré dans la trace. |
| AUTO_INCREMENT | Numérotation automatique d'une clé par la base. Seules `AuditEvent` et `CareTeam` l'utilisent ; les autres identifiants sont calculés par l'application (`MAX + 1` dans une transaction verrouillée). |
| AVPU | Échelle rapide de l'état de conscience : A éveillé (*alert*), V répond à la voix, P répond à la douleur, U aucune réponse. Liste de la fiche neurologique (`ClinicalScales::OBSERVATION_LISTS`). |
| B3 (écran B3) | Numéro, dans le cahier des charges, de l'écran de saisie des prescriptions (`/care-plans/new`). |
| Bandeau patient | Zone fixée en haut de chaque écran de séjour : identité du patient, séjour, poids, taille et allergies (règle RG2). |
| BDD | Base de données. Le « responsable BDD » est le membre de l'équipe qui décide des changements de `database/schema.sql`. |
| Bilan de déchocage | Fiche remplie pour un patient admis après une intervention du SMUR ou du SAMU (table `ShockRoomAssessment`) : grade à l'arrivée, prise en charge SMUR, examen clinique au déchocage, imagerie, produits sanguins, avis extérieurs, scores ISS et IGS II. Au plus un par évaluation de type `SHOCK_ROOM`, et un seul bilan actif par séjour (`shockRoomKey`). |
| camelCase | Écriture des noms composés en collant les mots, le premier en minuscule et les suivants avec une majuscule (`lastName`, `admissionDate`). Utilisée pour les colonnes SQL et les variables. |
| CDN | Content Delivery Network : serveur externe qui fournit des fichiers communs (polices, bibliothèques). AURA n'en utilise aucun : tout est dans le dépôt, car la VM n'a pas accès à internet. |
| CI | Intégration continue : vérifications lancées automatiquement par GitHub Actions à chaque push sur `main` et à chaque pull request (syntaxe, style, schéma, tests). Fichier `.github/workflows/ci.yml`. |
| Clé étrangère (FK) | Colonne qui désigne une ligne d'une autre table (par exemple `EpisodeOfCare.idPatient`). La base refuse une valeur qui ne correspond à aucune ligne, et refuse d'effacer une ligne encore désignée. |
| Clé primaire (PK) | Colonne (ou groupe de colonnes) qui identifie de façon unique chaque ligne d'une table. |
| Clé unique (UK) | Contrainte qui interdit deux lignes avec la même valeur dans une colonne ou un groupe de colonnes (par exemple le numéro de séjour). |
| Closure | Fonction anonyme PHP. Dans `public/index.php`, chaque route reçoit une closure qui construit le contrôleur et ses dépendances au moment où la route est appelée. |
| Colonne générée (`activeKey`) | Colonne calculée par la base à partir d'une autre colonne. Ici `activeKey` vaut 1 tant que `removedAt` est vide et NULL sinon : une contrainte d'unicité qui l'inclut ne porte que sur les lignes actives. |
| Concurrence optimiste | Protection contre deux modifications simultanées : le navigateur renvoie l'ancienne valeur, et le serveur refuse l'écriture (conflit) si la valeur en base a changé entre-temps. |
| Contrainte d'unicité (UNIQUE) | Contrainte SQL qui interdit deux lignes avec la même valeur dans une colonne ou un groupe de colonnes. Exemple : `EpisodeOfCare.episodeNumber`, le numéro de séjour. |
| Contrôleur | Classe de `src/Controller/` qui lit la requête, traduit les champs, appelle un service et répond en HTML ou en JSON. Elle ne contient pas de règle métier. |
| cron | Planificateur de tâches de Linux. Sur la VM, il lance chaque jour `bin/generate-agenda.php` (ligne ajoutée par `crontab -e`). |
| CSRF | Cross-Site Request Forgery : attaque qui fait envoyer une requête par le navigateur d'un utilisateur à son insu. Parade : un jeton de session secret, exigé sur chaque POST (`Csrf::check()`). |
| CSS | Langage de mise en forme des pages web. AURA a un seul fichier : `public/css/style.css`. |
| DAO | Data Access Object : classe de `src/Dao/` qui lit et écrit une table. C'est le seul endroit où apparaissent les noms de colonnes SQL. |
| DCI | Dénomination commune internationale : nom générique du principe actif d'un médicament (paracétamol plutôt qu'un nom de marque). Colonne `Medication.inn`. |
| Déchocage | Salle d'accueil des urgences vitales (polytraumatisé, choc) où le patient est stabilisé à son arrivée. Une évaluation de type déchocage (`ClinicalImpression::KIND_SHOCK_ROOM`) porte un bilan de déchocage. |
| Déclaration du décès | Action réservée à un médecin (authentification factice) : le patient est marqué décédé, le séjour en cours se termine à l'heure du décès et ses soins encore prévus sont annulés (`POST /sejour/deces`). |
| DER | Dépense énergétique au repos : besoin calorique quotidien du patient (kcal/j), corrigé par un niveau d'agression (facteur correctif, 1 = aucune agression). Calculée, jamais saisie : DER de base de Harris et Benedict révisée (Roza et Shizgal, 1984 ; sexe, âge, poids, taille du séjour) × niveau d'agression. Champs `restingEnergyExpenditure` et `aggressionFactor` de l'évaluation. |
| Diagnostic du séjour | Pathologie du référentiel pendant un séjour (table `EpisodeDiagnosis`, HL7 FHIR Encounter.diagnosis / Condition), éventuellement posée lors d'une évaluation. Deux statuts : clinique (`ACTIVE` en cours, `RESOLVED` résolue) et de vérification (`PROVISIONAL` suspecté, `CONFIRMED` confirmé, `REFUTED` écarté). Une pathologie n'a qu'un diagnostic actif par séjour. Statut affiché (sprint 5) : Provisoire, Confirmé, Résolu ou Écarté, déduit des deux colonnes (`EpisodeDiagnosis::getStatus()`). |
| Journal des évaluations supprimées | Liste repliée en bas de la section « Évaluations et suivi » : évaluations supprimées logiquement, en lecture seule, avec leur suivi, et le bouton « Restaurer… ». |
| Observation complémentaire | Note datée et signée ajoutée après coup à une évaluation par un médecin (retour d'analyses, réaction au traitement), sans modifier l'évaluation (table `ClinicalImpressionNote`, HL7 `ClinicalImpression.note`). |
| Protocole suggéré | Protocole (`PlanDefinition` actif) d'une pathologie dont le diagnostic du séjour est provisoire ou confirmé, proposé dans le dossier et dans l'écran B3. |
| Restauration | Annulation d'une suppression logique faite par erreur : l'évaluation et les fiches retirées avec elle redeviennent actives ; tracée dans `AuditEvent` (champ `restauration`). |
| Revenir à cette valeur | Lien du suivi des modifications qui ouvre le formulaire de modification avec l'ancienne valeur d'un champ replacée ; rien n'est écrit avant la validation du médecin. |
| Diagramme de classes | Schéma des classes du code, de leurs méthodes publiques et de leurs dépendances. |
| Diagramme entité-association (ER) | Schéma des tables, de leurs colonnes et des clés qui les relient. |
| DMP | Dossier médical partagé : dossier de santé national d'un patient en France. AURA ne stocke que son identifiant, saisi à la main. |
| Édition en ligne | Modification d'un seul champ du dossier directement dans la page (crayon, puis « Confirmer »). Elle passe par l'authentification factice d'un médecin et est tracée. |
| eFAST | *Extended Focused Assessment with Sonography for Trauma* : échographie rapide du traumatisé au déchocage (épanchements, pneumothorax). Champ `efastResult` du bilan de déchocage. |
| Entité immuable | Objet de `src/Domain/` qui représente une ligne de données (patient, séjour…). Ses valeurs sont fixées à la création et lues par des accesseurs (`get…()`). |
| Équipe de rotation | Groupe de soignants composé pour une rotation donnée, avec les patients dont il a la charge. Un patient n'appartient qu'à une équipe par rotation. |
| Évaluation médicale | Examen d'un patient par un médecin pendant son séjour (table `ClinicalImpression`, ressource HL7 FHIR ClinicalImpression) : évaluation générale (`description`), fiches de suivi par système et autres informations, DER, conclusion (synthèse clinique à l'admission `summary`, propositions, MG - Anamnèse et synthèses) ; orientation pour le déchocage. Classique (`STANDARD`, créée depuis le dossier : bouton « Nouvelle évaluation ») ou déchocage (`SHOCK_ROOM`). |
| Fiche de suivi | Élément d'une évaluation médicale pour un système (sédation, neurologique, cardiovasculaire, hémodynamique, respiratoire, abdominal, uro-rénal, puis les « autres informations » en texte libre : cutanéo-muqueuse, ostéo-articulaire, état métabolique, état infectieux, dépistage BMR, marqueurs biologiques anormaux) : une valeur de liste normalisée (`valueCodeableConcept`), une note et, selon le système, l'interprétation d'un examen (ECG, Rx thoracique ; l'échocardiographie est dans `details` de l'évaluation). Table `ClinicalObservation` (ressource HL7 FHIR Observation). |
| Fuseau horaire | Zone d'heure légale. AURA fixe Europe/Paris, quel que soit le réglage de PHP. |
| Gabarit | Fichier PHP de `src/View/` qui produit le HTML d'une page ou d'un composant à partir des variables qu'il reçoit. |
| GET, POST | Méthodes HTTP. GET lit une page sans rien modifier ; POST envoie des données à enregistrer. |
| GHS | Groupe homogène de séjours : catégorie de tarification d'un séjour hospitalier en France. Un médicament « hors GHS » est facturé en plus de ce tarif ; la colonne `offGhsReason` garde le motif. |
| GIR | Groupe iso-ressources de la grille AGGIR : niveau de dépendance d'une personne, de GIR 1 (dépendance la plus forte) à GIR 6 (autonome). |
| Glasgow (score de) | Score de conscience de 3 (coma profond) à 15 (normal), somme des réponses oculaire (1 à 4), verbale (1 à 5) et motrice (1 à 6). Bornes contrôlées par la base (`chk_shockroom_glasgow`). |
| Hémocue | Mesure de l'hémoglobine sur une goutte de sang capillaire, en g/dL, faite au lit du patient ou par le SMUR. Deux mesures dans le bilan de déchocage. |
| HL7 | Health Level Seven : famille de normes d'échange de données de santé. AURA reprend les noms anglais des ressources de sa norme FHIR (`Patient`, `EpisodeOfCare`, `CarePlan`, `Appointment`…) pour ses tables et classes. |
| Horizon de planification | Nombre de jours à l'avance pour lesquels les soins planifiés sont créés : 7 jours, à l'enregistrement d'une ordonnance puis chaque nuit par `bin/generate-agenda.php`. |
| HTML | Langage des pages web. Les vues PHP de `src/View/` produisent du HTML. |
| HTTP | Protocole d'échange entre le navigateur et le serveur web. Un code de réponse dit le résultat : 200 réussi, 303 redirection, 400 requête invalide, 403 refusé, 404 introuvable, 409 conflit, 422 saisie invalide. |
| IGS II | Indice de gravité simplifié (SAPS II en anglais) : score de gravité d'un patient de réanimation, de 0 à 163 points, calculé sur les 24 premières heures. Champ `igs2Score` du bilan de déchocage. |
| ISS | Injury Severity Score : gravité lésionnelle d'un traumatisé, somme des carrés des trois lésions les plus graves (échelle AIS), de 0 à 75. Champ `issScore` du bilan de déchocage (`chk_shockroom_iss`). |
| Injection de dépendances | Une classe reçoit à sa construction les objets dont elle a besoin (DAO, services) au lieu de les créer elle-même. Dans AURA, ce câblage est fait à la main dans `public/index.php`. |
| INS | Identité nationale de santé : identifiant national d'un patient en France. AURA stocke le « matricule INS » saisi, sans le vérifier. |
| INTERMACS | Classification de l'insuffisance cardiaque avancée en sept profils, du profil 1 (choc cardiogénique critique) au profil 7. |
| IPP | Identifiant permanent du patient dans l'établissement. Dans AURA : 6 à 9 chiffres, facultatif à la saisie (patient admis en urgence), attribué automatiquement s'il manque ; celui d'un patient supprimé reste réservé. |
| Jeton CSRF | Valeur secrète liée à la session du navigateur, envoyée avec chaque POST (champ `csrf` ou en-tête `X-CSRF-Token`). Sans jeton valide, le serveur refuse l'écriture (403). |
| JJ/MM/AAAA | Format de saisie des dates (jour, mois, année), converti par le serveur (`DateInput`). |
| JSON | Format texte d'échange de données (`{"ok": true}`), utilisé par les réponses aux requêtes envoyées en JavaScript. |
| KDIGO | *Kidney Disease: Improving Global Outcomes* : recommandations internationales qui classent l'insuffisance rénale aiguë en stades 1 à 3. Liste de la fiche uro-rénale. |
| Knaus | Échelle de l'état de santé antérieur d'un patient admis en réanimation (activité et suivi médical des six mois précédents), classes A à D. |
| Ligne arrêtée | Ligne de prescription stoppée par un médecin (`stoppedAt`) : ses soins encore prévus sont annulés, rien n'est effacé. |
| Ligne de prescription | Élément d'une ordonnance : un médicament (`MedicationRequest`) ou un soin (`ServiceRequest`), avec ses dates et sa fréquence. |
| Liste blanche | Liste fermée des champs autorisés. Un champ qui n'y figure pas est refusé, quel que soit ce qu'envoie le navigateur. |
| Liste de travail | Onglet de l'agenda du service : les soins de tout le service regroupés par urgence (en retard, doses de lignes arrêtées à tracer, maintenant, plus tard, réalisés). |
| Lit, box | Emplacement du patient dans le service. Le séjour garde un numéro de lit et un numéro de box (chambre ou espace individuel). |
| Mac Cabe | Échelle du pronostic de la maladie sous-jacente d'un patient de réanimation : 0 (pas de maladie mortelle), 1 (mortelle à 5 ans), 2 (mortelle à 1 an). |
| MariaDB | Système de base de données SQL (version 11.8), compatible avec MySQL. |
| `MAX(CAST(id AS UNSIGNED)) + 1` | Calcul du prochain identifiant d'une table sans numérotation automatique : le plus grand identifiant existant, lu comme un nombre, plus un. Fait dans une transaction, avec un verrou `FOR UPDATE`. |
| Médecin référent | Médecin désigné responsable du patient pendant son séjour, choisi à l'admission. |
| Mermaid | Langage texte de diagrammes, affiché en image par GitHub. Les diagrammes de ce document sont écrits en Mermaid. |
| Méthode pure | Méthode qui ne lit ni la base ni la requête et dont le résultat ne dépend que de ses paramètres (date courante comprise) : elle se teste sans base. |
| Migration | Script SQL de `database/migrations/` qui met à jour une base existante après un changement de `schema.sql` (colonnes, index, contraintes), sans effacer les données. Les fichiers se jouent dans l'ordre de leurs noms et chacun se rejoue sans erreur. |
| Mon planning | Écran d'un soignant : les soins des patients de ses équipes pendant une rotation, avec les mêmes actions que l'agenda. |
| NULL | Absence de valeur dans une colonne SQL. Par exemple `removedAt` vaut NULL tant que la ligne n'est pas supprimée, `dischargeDate` tant que le séjour est en cours. |
| NYHA | Classification de la New York Heart Association : gêne causée par une insuffisance cardiaque, de la classe I (aucune limitation) à IV (symptômes au repos). |
| OpenEMR | Logiciel libre de dossier patient. AURA n'y est pas connecté : c'est hors périmètre. |
| Ordonnance | Ensemble de lignes de prescription enregistrées ensemble pour un séjour (table `CarePlan`). Elle est validée en bloc par un médecin. |
| Panneau du lit | Zone à côté du tableau des lits de l'agenda du service, qui détaille le patient choisi (`?sejour=`) : allergies, référent, soins de la rotation avec leurs actions. |
| Pathologie | Entrée du référentiel des maladies (table `Pathology`) : ce que retient un diagnostic de séjour et ce à quoi s'applique un protocole. |
| PDO | PHP Data Objects : interface de PHP pour parler à une base de données. AURA ouvre une seule connexion PDO (`Database::get()`), seulement quand une page en a besoin. |
| PHP | Langage du serveur (version 8.4). AURA n'utilise aucun framework. |
| Plan blanc | Plan de crise d'un hôpital français face à un afflux massif de victimes. Le champ `whitePlan` n'est rempli que dans ce cas. |
| Praticien, prescripteur | Membre du personnel enregistré dans `Practitioner` (médecin, infirmier, aide-soignant…), avec un rôle. Le prescripteur est le praticien qui crée une ordonnance ; seul un rôle avec `canValidate` peut la valider. |
| Prescription | Décision d'un prescripteur de donner un médicament ou de faire un soin à un patient, avec une date de début, une fréquence éventuelle et une date de fin facultative. Chaque ligne de prescription génère des soins planifiés. |
| Protocole | Modèle d'ordonnance (table `PlanDefinition`) : un groupe de lignes de prescription types, choisi pour pré-remplir une nouvelle ordonnance. |
| Query string | Partie d'une adresse après le `?`, qui porte des paramètres (`/sejour?id=1`). AURA y passe tous les identifiants. |
| RASS | *Richmond Agitation-Sedation Scale* : échelle d'agitation et de sédation de +4 (combatif) à -5 (non réveillable). Liste de la fiche de sédation. |
| Rattachement | Ouverture d'un séjour sur un patient déjà présent dans la base, choisi par l'utilisateur, au lieu de créer un nouveau patient. Il est tracé. |
| Redirection après POST | Après une écriture réussie, le serveur répond par une redirection (303) vers une page GET. Recharger la page n'envoie donc pas une seconde fois les données. |
| Référentiel | Liste de valeurs de référence communes (services, médicaments, substances, types de soin, praticiens), chargée par `database/test.sql`. |
| Requête préparée | Requête SQL envoyée à la base séparément de ses valeurs. Une valeur saisie ne peut donc jamais être exécutée comme du SQL (protection contre l'injection SQL). |
| RG (RG1 à RG10) | Règle de gestion : règle métier numérotée du dossier de cadrage. Leur énoncé et le code qui les applique sont dans `docs/REPRISE.md`, leurs tests dans `docs/TESTS.md`. |
| Rotation | Période de travail d'une équipe soignante. AURA en a trois par jour : matin de 6 h à 14 h, après-midi de 14 h à 22 h, nuit de 22 h à 6 h (`CareTeam::SHIFTS`, bornes à confirmer avec le service). Paramètre d'URL `rotation`. |
| Schéma | Structure de la base (tables, colonnes, contraintes), entièrement décrite par `database/schema.sql`. |
| Séjour | Passage d'un patient dans le service, de l'admission à la sortie ou au décès (table `EpisodeOfCare`). Un patient n'a qu'un séjour en cours à la fois ; chaque séjour a un numéro unique. |
| Service (classe) | Classe de `src/Service/` qui porte les règles métier. Sa validation est pure (sans base ni requête), ses écritures passent par une transaction. À distinguer du service hospitalier (réanimation). |
| SI | Système d'information. AURA est un « SI miroir » : il reproduit, pour le projet, les fonctions du système d'information d'un service de réanimation. |
| SMUR, SAMU | Service mobile d'urgence et de réanimation (équipe médicale qui intervient hors de l'hôpital) et service d'aide médicale urgente (régulation du 15). Un patient qu'ils amènent passe par le déchocage. |
| Soin en retard | Soin planifié non validé dont l'heure prévue est passée (règle RG8). Le retard est calculé à l'affichage, jamais enregistré, et ces soins sont épinglés en tête de l'agenda. |
| Soin planifié | Occurrence datée d'une ligne de prescription : une administration ou un acte à faire à une heure donnée (table `Appointment`). Statuts : prévu, réalisé, non effectué, annulé. |
| SQL | Langage des bases de données relationnelles (création de tables, lectures, écritures). |
| Substance | Entrée du référentiel des allergènes et principes actifs (table `Substance`), reliée aux allergies des patients et aux médicaments. |
| Suppression logique | La ligne n'est pas effacée : une date est écrite dans `removedAt` et les DAO l'ignorent ensuite. L'historique reste en base (traçabilité). |
| Traçabilité, trace | Enregistrement de qui a fait quoi et quand (table `AuditEvent` et colonnes d'horodatage), exigé par la règle RG10. |
| Transaction | Groupe d'écritures en base qui réussissent toutes ou sont toutes annulées. Dans AURA : `Transaction::run()`. |
| TRENAU (grade) | Grade de gravité d'un traumatisé à son arrivée, défini par le réseau de traumatologie TRENAU : A (détresse vitale non stabilisée), B (détresse stabilisée ou lésion grave), C (cinétique violente sans détresse). Champ `arrivalGrade` du bilan de déchocage. |
| URL | Adresse d'une page web (`http://localhost:8000/sejour?id=1`). |
| Validation d'un soin | Déclaration qu'un soin planifié a été réalisé ou non effectué, avec le soignant, l'heure de réalisation et l'heure de saisie (règle RG7). Possible une seule fois, au plus tard jusqu'à la fin de la rotation en cours. |
| Validation d'une ordonnance | Acceptation d'une ordonnance par un médecin habilité (rôle avec `canValidate`, règle RG5). Une ordonnance faite par un prescripteur sans ce droit (urgence, paramédicale) reste « non validée » jusque-là ; celle d'un médecin habilité est validée d'office. |
| VARCHAR, INT, DATETIME, TEXT | Types de colonnes SQL : texte de longueur limitée, nombre entier, date et heure, texte long. |
| Verrou (`FOR UPDATE`) | Clause SQL qui verrouille les lignes lues jusqu'à la fin de la transaction. Deux admissions simultanées ne peuvent donc pas calculer le même numéro. |
| VS/VC | Mode ventilatoire de l'évaluation respiratoire : ventilation spontanée (VS) ou contrôlée (VC). `ClinicalScales::VENTILATION_MODES`, stocké dans `details` de l'évaluation. |
| Vue-modèle | Tableau de données préparé par un service pour une vue (méthodes `present…()`), déjà trié et mis en forme, testable sans base. |

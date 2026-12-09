# Compte rendu global : gestion des évaluations patient

Période : du 23/11/2026 au 07/12/2026. Branche : `evaluation`.

Ce document fait la synthèse des cinq itérations réalisées par le groupe sur le module « Évaluations patient »
d'AURA. Le détail de chaque itération se trouve dans les comptes rendus d'origine :

| Itération | Date | Compte rendu | Contenu |
| --- | --- | --- | --- |
| Sprint 1 | 23/11/2026 | `prompt1/compte-rendu-sprint1.md` | Modèle de données, domaine, DAO, tests (US-01) |
| Sprint 2 | 25/11/2026 | `prompt2/compte-rendu-sprint2.md` | Modèle v2, créer une évaluation classique (UC1, US-02) |
| Sprint 2 (suite) | 30/11/2026 | `prompt3/compte-rendu-sprint2-uc3-uc4-uc5.md` | Consulter, modifier, supprimer une évaluation (UC3, UC4, UC5) |
| Sprint 4 | 02/12/2026 | `prompt4/compte-rendu-sprint4-dechocage.md` | Créer un bilan de déchocage (UC2, UC6) |
| Sprint 5 | 07/12/2026 | `prompt5/compte-rendu-sprint5-dechocage-diagnostics.md` | Modifier et supprimer un bilan (UC7, UC8), diagnostics du séjour (US-07) |

## 1. En résumé

Au départ, AURA ne savait rien des évaluations médicales. À la fin du sprint 5, un médecin peut, depuis le dossier
d'un séjour :

- **créer, consulter, modifier, supprimer et restaurer** une évaluation médicale classique ;
- faire de même pour un **bilan de déchocage** (un seul bilan actif par séjour) ;
- voir **qui a fait quoi et quand** sur chaque évaluation (suivi des modifications champ par champ) et **revenir à
  une valeur antérieure** ;
- ajouter des **observations complémentaires** a posteriori (retour d'analyses, réaction au traitement) ;
- **poser des diagnostics** reliés à une pathologie, suivre leur statut, et recevoir des **protocoles de soins
  suggérés** jusque dans l'écran de prescription.

Toutes les écritures sont transactionnelles, tracées dans `AuditEvent`, réservées aux médecins habilités (RG5,
authentification factice) et protégées par CSRF. Aucune donnée n'est effacée physiquement (suppression logique,
RG10). Les accès concurrents sont gérés par concurrence optimiste (409).

## 2. Ce que voit l'utilisateur

### Dossier du séjour, section « Évaluations et suivi »

- Boutons **« + Nouvelle évaluation »** et **« + Bilan de déchocage »** (séjour en cours seulement). Si un bilan
  est déjà actif, le second bouton devient un lien vers ce bilan.
- Chronologie des évaluations, de la plus récente à la plus ancienne : badge du type (Classique / Déchocage), date,
  médecin, DER ou IGS II, résumé, badges « Modifiée n fois », « n observations complémentaires » et diagnostics
  retenus.
- Chaque carte se déplie en lecture seule, avec :
  - le contenu de l'évaluation, bloc par bloc, avec les unités et les libellés des échelles ;
  - les **observations complémentaires** ;
  - les **diagnostics retenus à l'issue de l'évaluation** ;
  - le **suivi des modifications** : création, modifications (tableau Champ / Avant / Après), suppression,
    restauration, avec un lien « Revenir à cette valeur » ;
  - les boutons **Modifier**, **Supprimer…**, **Ajouter une observation**, **Poser un diagnostic**.
- Journal replié **« Évaluations supprimées (n) »** : contenu au moment de la suppression, auteur, date, motif,
  bouton **Restaurer…**.
- État vide explicite, avec les raccourcis vers les deux formulaires de création.

### Formulaires d'évaluation classique et de bilan de déchocage

- Bandeau patient collant (RG2), fil d'Ariane, menu du dossier, colonne « Accès aux sections ».
- Évaluation classique : 9 sections repliables qui suivent l'écran du service reçu par mail (examen et évaluation,
  6 systèmes, autres informations, conclusion). Données générales calculées (IMC, surface corporelle, poids
  théorique, Vt théorique) et **DER calculée** (Harris et Benedict révisée × niveau d'agression).
- Bilan de déchocage : les 4 blocs de la spécification UC2, découpés selon les 7 groupes de l'écran du service
  (observation médicale, SMUR, déchocage, bilan lésionnel, bilan paraclinique, avis extérieurs, conclusion et
  IGS II), soit 44 champs. Rappel en lecture seule des antécédents et du traitement du dossier.
- Encadré « Avant d'enregistrer », champs obligatoires mis en évidence (badge, liseré rouge puis vert),
  récapitulatif des erreurs 422 avec un lien vers chaque champ fautif. La saisie n'est jamais perdue.
- Validation par une fenêtre d'authentification factice (médecin + mot de passe), envoi en AJAX.
- Mode modification : formulaire pré-rempli, champs modifiés repérés et comptés, blocage si rien n'a changé,
  bandeau « Conflit de modification » avec rechargement en cas de 409.
- Messages de validation du navigateur traduits en français sur toute l'application (`validation-fr.js`).

### Bloc « Diagnostics du séjour »

- Diagnostics actifs avec badge **Provisoire / Confirmé / Résolu / Écarté**, évaluation d'origine, note et suivi.
- Changement de statut (seules les transitions admises sont proposées), retrait avec motif, journal des
  diagnostics retirés.
- Encart **« Protocoles de soins suggérés »**, repris dans l'écran B3 « Nouvelles prescriptions » avec un bouton
  « Appliquer » qui pré-sélectionne le protocole.

## 3. Avancement par user story et cas d'utilisation

| User story | Cas d'utilisation | Sprint | État |
| --- | --- | --- | --- |
| US-01 Modèle des évaluations | - | 1, revu au 2 | Fait |
| US-02 Créer une évaluation classique | UC1 | 2 | Fait |
| US-03 Consulter l'historique | UC3, UC6 | 2 suite, 4 | Fait |
| US-05 Modifier une évaluation | UC4 | 2 suite | Fait |
| US-06 Supprimer logiquement une évaluation | UC5 | 2 suite | Fait |
| US-03 / US-04 Bilan de déchocage (CRUD) | UC2, UC7, UC8 | 4, 5 | Fait |
| US-07 Diagnostics du séjour et protocoles suggérés | - | 5 | Fait |
| Retours PO du 30/11 et du 02/12 | - | 2 suite, 5 | Faits (voir section 6) |

## 4. Évolution technique

### Base de données

- **5 nouvelles tables** : `ClinicalImpression` (évaluation), `ClinicalObservation` (fiche par système),
  `ShockRoomAssessment` (bilan de déchocage, 45 champs), `EpisodeDiagnosis` (diagnostic du séjour, deux statuts HL7
  FHIR) et `ClinicalImpressionNote` (observations complémentaires, sprint 5). Plus le lien
  `CarePlan.idClinicalImpression`. Le schéma passe de 20 à 25 tables.
- Contraintes en base : `CHECK` sur les types, systèmes, statuts et bornes cliniques (Glasgow 3-15, ISS 0-75, IGS II),
  une seule fiche active par système (`activeKey`), **un seul bilan de déchocage actif par séjour**
  (`shockRoomKey` + `UNIQUE`), colonnes JSON pour les champs sans colonne propre.
- **Migrations rejouables et sans perte** : `2026-11-18-evaluations-patient.sql`,
  `2026-11-25-evaluations-modele-v2.sql` (conversion du modèle du sprint 1 vers le modèle v2, données conservées),
  `2026-12-07-observations-complementaires.sql`.

### Code PHP

| Couche | Ajouts principaux |
| --- | --- |
| Domaine | `ClinicalImpression`, `ClinicalObservation`, `ShockRoomAssessment`, `EpisodeDiagnosis` (statuts affichés et transitions), `Pathology`, `ClinicalImpressionNote` ; `ClinicalScales` enrichi (Glasgow, IGS II, ISS, grades TRENAU, RASS, AVPU, KDIGO…), chaque échelle avec sa source |
| DAO | `ClinicalImpressionDao`, `ClinicalObservationDao`, `ShockRoomAssessmentDao`, `EpisodeDiagnosisDao`, `ClinicalImpressionNoteDao`, `PathologyDao` ; chargements groupés (pas de requête par évaluation), clause de concurrence optimiste, suppression logique et restauration |
| Services | `EvaluationService`, `ShockRoomService`, `DiagnosisService` : validation pure, codes 404 / 403 / 409 / 422 via `EvaluationRejected`, une seule transaction par action, une trace `AuditEvent` par champ modifié ; DER de base ajoutée à `DerivedMeasuresService` |
| Contrôleurs et routes | `EvaluationController`, `ShockRoomController`, `DiagnosisController` ; routes `/evaluations/*`, `/evaluations/shock-room/*`, `/diagnoses/*` ; suggestions injectées dans `EpisodeOfCareController` et `CarePlanController` |
| Vues et JS | Formulaires `evaluation/form.php` et `shock-room-form.php`, composants d'historique, de suivi et de diagnostics ; `evaluation-form.js`, `evaluation-delete.js`, `dialog-form.js`, `validation-fr.js` ; tout fonctionne aussi sans JavaScript (POST classique, 303) |

### Principes retenus

- **Concurrence optimiste sans colonne de version** : empreinte SHA-256 des valeurs lues et clause « valeurs
  inchangées » dans l'UPDATE. Aucun changement de schéma n'a été nécessaire.
- **Pas de seconde source de vérité** : poids, taille, antécédents et traitement restent sur le séjour et ne sont que
  rappelés dans les formulaires.
- **« Revenir à cette valeur » n'écrit rien** : il pré-remplit le formulaire, et le retour en arrière reste une
  modification ordinaire, contrôlée et tracée.
- **Statuts de diagnostic** déduits des deux colonnes FHIR existantes, sans colonne ajoutée.

## 5. Qualité et tests

| Fin de | Tests PHPUnit | Assertions |
| --- | --- | --- |
| Avant le module | 245 | - |
| Sprint 1 | 278 | 3 386 |
| Sprint 2 | 300 | 3 544 |
| Sprint 2 (suite) | 323 | 3 731 |
| Sprint 4 | 357 | 3 887 |
| Sprint 5 | **402** | **4 224** |

À chaque itération :

- tests DAO (contraintes du schéma, clause optimiste), de service sans base (validation, bornes, refus sans
  écriture, traces exactes) et HTTP (codes 400 / 403 / 404 / 409 / 422, CSRF, parcours sans JavaScript) ;
- contrôle statique : aucun `DELETE FROM` dans le code des évaluations ;
- `schema.sql` et migrations chargés sur une base vide puis rejoués, PSR-12 sans nouvel avertissement, `php -l` et
  `node --check` sans erreur ;
- parcours réel dans Firefox (headless) pour vérifier l'interface : il a permis de corriger plusieurs défauts
  (récapitulatif 422 affiché pendant un 409, aperçu de DER hors bornes, libellé répété dans le récapitulatif).

La documentation a été tenue à jour à chaque sprint : `ARCHITECTURE.md` (modèle, diagrammes, routes, décisions,
glossaire), `TESTS.md`, `REPRISE.md`, `UI-GUIDE.md` et `README.md`.

## 6. Prise en compte des retours du PO

| Date | Demande | Réponse |
| --- | --- | --- |
| 24/11 (mail) | Champs de l'écran du service | Formulaire classique aligné champ par champ, DER calculée, « Autres informations » ajoutées |
| 25/11 | Messages d'erreur en anglais | Messages natifs du navigateur traduits sur toute l'application |
| 30/11 | Faire ressortir ce qui est obligatoire, messages plus clairs | Encadré, badges, liserés, récapitulatif « section › champ : message » |
| 30/11 | Garder une trace des modifications | Panneau « Suivi des modifications » avec Avant / Après |
| 02/12 | Voir ce qui a été supprimé ou modifié, pouvoir corriger | Journal des évaluations supprimées, restauration, « Revenir à cette valeur » |
| 02/12 | Noter la suppression dans le suivi | Entrées Suppression et Restauration dans le suivi |
| 02/12 | Diagnostic relié à une pathologie, guidant la prescription | US-07 : diagnostics et protocoles suggérés |
| 02/12 | Conclusion dans le bilan | Bloc « Diagnostics retenus à l'issue de l'évaluation » (interprétation à valider) |
| 02/12 | Observations a posteriori | Observations complémentaires, datées, signées, tracées |

## 7. Points à faire valider

- **Par le service** : formule de la DER et bornes du niveau d'agression (1 à 3) ; listes cliniques sans échelle de
  référence (rythme ECG, VS/VC, examen abdominal, évaluation pulmonaire) ; garde-fous de saisie du déchocage (durées,
  PAS, FR, Hémocue, volumes…) ; transitions entre statuts de diagnostic.
- **Par le PO** : interprétation de « Conclusion dans notre bilan » ; modification, suppression et restauration
  autorisées sur un séjour clos ; « Histoire de la maladie 2 » non reprise dans le bilan ; restauration d'une
  évaluation supprimée (non prévue par la spécification).
- **Par le responsable BDD** : concurrence optimiste par empreinte plutôt que colonne `version` ; nouvelle table
  `ClinicalImpressionNote` ; IGS II en `TINYINT UNSIGNED` (le `TINYINT` du modèle s'arrête à 127).
- **Droits** : sans vraie connexion des praticiens, les boutons sont visibles de tous avec la mention « Réservé aux
  médecins » ; c'est l'action qui renvoie 403 à un non-médecin.

## 8. À signaler

- **Sécurité** : l'archive `prompt2/transfer_….zip` contient une capture montrant en clair un identifiant et un mot
  de passe d'un outil de l'hôpital. Elle est dans l'historique git : il faut la retirer de l'historique et faire
  changer ce mot de passe.
- **Déploiement** : une base existante (et la VM de démo) doit recevoir les trois migrations, dont
  `2026-12-07-observations-complementaires.sql`, sans quoi le dossier du séjour échoue.
- **Tests HTTP** : recharger `schema.sql` et `test.sql` avant de lancer la suite si des données de démonstration ont
  été saisies à la main sur le séjour 1.
- **Pistes pour la suite** : vraie connexion des praticiens (masquer les actions selon le rôle), retrait d'une
  observation complémentaire (la table le prévoit déjà), listes cliniques validées par le service.

# Compte rendu : sprint 5, fin du CRUD du déchocage (US-04 : UC7, UC8), diagnostics du séjour (US-07) et retours PO du 02/12/2026

Date : 07/12/2026. Branche : `evaluation`. Rien n'a été commité : toutes les modifications sont dans la copie de
travail, prêtes à relire.

## 1. Ce qui a servi de base

- `prompt5/prompt.txt` : la consigne. Finir les fonctions CRUD de l'US-04 et l'US-07 (capture du dossier), en
  s'appuyant sur tout le projet et les dossiers `prompt1` à `prompt4`, intégrer les retours du PO
  (`prompt5/retourPO.txt`) et écrire ce compte rendu.
- `prompt5/screenshot_20261207_082757-region.png` : les tâches T4.1 à T4.5 (US-04, bilan de déchocage, UC2, UC6,
  UC7, UC8) et T7.1 à T7.5 (US-07, diagnostics du séjour et protocoles suggérés).
- `prompt5/retourPO.txt` (02/12/2026) : cinq remarques, traitées en section 4.
- `prompt2/spec_CU.pdf` : fiches UC4 & UC7 (modification, concurrence optimiste, une trace par champ) et UC5 & UC8
  (suppression logique RG10, `activeKey` / `shockRoomKey` libéré), matrice des habilitations (UC7 / UC8 : médecin
  seulement), matrice de traçabilité (routes `/evaluations/shock-room/edit`, `/update`, `/delete`, tests
  `ShockRoomUpdateTest`, `ShockRoomSoftDeleteTest`).
- Les comptes rendus des sprints précédents et tout le code. Le sprint 4 avait laissé UC7 et UC8 « pour le prochain
  sprint » : `ShockRoomService::toInput()` prêt pour le pré-remplissage, mais pas de clause optimiste sur
  `ShockRoomAssessmentDao::update()`, pas de routes ni d'écran.

**Ce qui existait déjà pour l'US-07** : la table `EpisodeDiagnosis` (deux statuts FHIR, `activeKey`), le DAO
`EpisodeDiagnosisDao` (lecture, insertion, `updateStatus`, retrait), le domaine `EpisodeDiagnosis`, `Pathology` et
`PlanDefinitionDao`. Aucun service, contrôleur ni écran.

## 2. Ce qui est livré, vu de l'utilisateur

Dans le dossier du séjour, section « Évaluations et suivi » :

- un **bilan de déchocage** se modifie et se supprime comme une évaluation classique : boutons **Modifier** et
  **Supprimer…** (la mention « arriveront dans une prochaine version » a disparu) ;
- sous chaque évaluation (classique ou bilan) :
  - **« Ajouter une observation »** : retour d'analyses, réaction au traitement ou autre, daté et signé, sans
    modifier l'évaluation ; les observations s'affichent dans un bloc « Observations complémentaires » et un badge
    « n observations complémentaires » apparaît dans l'en-tête de la carte ;
  - **« Poser un diagnostic »** à l'issue de l'évaluation ; les diagnostics retenus sont rappelés dans un bloc
    « Diagnostics retenus à l'issue de l'évaluation » et en badges dans l'en-tête ;
  - le **suivi des modifications** montre maintenant aussi la suppression, la restauration et les observations ;
    chaque champ modifié a un lien **« Revenir à cette valeur »** ;
- en bas de la section, **« Évaluations supprimées (n) »** (replié) : chaque évaluation supprimée, en lecture seule,
  avec « Supprimée le … par Dr … », le motif, son contenu au moment de la suppression, son suivi, et un bouton
  **Restaurer…**.

Nouveau bloc **« Diagnostics du séjour »** (entrée du menu du dossier) :

- diagnostics actifs : pathologie, badge **Provisoire / Confirmé / Résolu / Écarté**, date, évaluation d'origine
  (lien vers la carte), note, suivi du diagnostic ;
- **Changer le statut** (seuls les changements admis sont proposés) et **Retirer…**, dans une fenêtre avec
  l'authentification factice ;
- **Poser un diagnostic** (pathologie du référentiel, statut provisoire ou confirmé, note) ;
- encart **« Protocoles de soins suggérés »** et lien « Prescrire à partir d'un protocole suggéré » ;
- **« Diagnostics retirés (n) »** replié, avec le suivi de chacun.

Formulaire **« Modifier le bilan de déchocage »** : même écran que la création, pré-rempli, avec le bandeau
d'explication, les champs modifiés repérés par la barre orange, « n champs modifiés » dans la fenêtre de validation,
le bandeau **« Conflit de modification »** + « Recharger les données à jour » en cas de 409, et, quand on vient du
suivi, le bandeau « la valeur d'avant la modification du … est replacée dans le formulaire ; rien n'est enregistré
avant votre validation » (champ ouvert, mis en évidence et sélectionné).

Écran B3 **« Nouvelles prescriptions »** : encart **« Protocoles de soins suggérés »** (d'après les diagnostics
provisoires ou confirmés du séjour) ; **« Appliquer »** choisit le protocole dans les listes et ouvre sa fiche
« Début du protocole », exactement comme une sélection à la main ; rien n'est ajouté à l'ordonnance avant « OK ».

## 3. Réalisé, tâche par tâche

### US-04 : bilan de déchocage, fin du CRUD (UC7, UC8)

| Tâche | Réalisé |
| --- | --- |
| T4.1 DAO | `ShockRoomAssessmentDao::update($bilan, $attendu)` : **clause de concurrence optimiste** (`<=>` colonne par colonne, `JSON_EQUALS` pour `lesionDetails`) ; une réécriture identique n'est pas un conflit. `ClinicalImpressionDao::updateShockRoomAssessment()` (l'évaluation reste la racine de l'agrégat). La suppression réutilise `ClinicalImpressionDao::softDelete()` : `removedAt = NOW()`, la colonne générée `shockRoomKey` passe à NULL et libère `uq_clinicalimpression_shockroom`. Ajouts pour les retours PO : `findRemovedByEpisodeOfCare()`, `findRemovedForUpdate()`, `restore()`, `insertNote()`, `ClinicalObservationDao::findRemovedWithImpressions()` / `restoreWithImpression()`, `ShockRoomAssessmentDao::findByClinicalImpressions(…, includeRemoved)`. |
| T4.2 Service | `ShockRoomService::update()` : 404 (inexistant, supprimé, ou évaluation classique), 403 (non médecin), 422 (mêmes bornes que la création : Glasgow [3, 15], IGS II ≥ 0, durées / volumes ≥ 0 ; heure d'arrivée ; version absente ; aucune modification), puis dans **une `Transaction::run()`** : relecture verrouillée, comparaison des empreintes (**409**), UPDATE de l'évaluation et/ou du bilan avec clause optimiste (409 aussi si elle échoue), **une trace AuditEvent UPDATE par champ** (`oldValue` → `newValue`, `field` = nom du champ du formulaire, ex. `lesions[head]`). Le médecin signataire du bilan ne change pas (RG10). `softDelete()` : trace **DELETE** (`suppression`, motif facultatif). `normalized()` / `fingerprint()` : « 13.2 », « 13,2 » et « 045 » / « 45 » ne comptent pas comme des modifications. `editForm()` (pré-remplissage, version, `data-old`, valeur reprise). |
| T4.3 Routes et contrôleur | `GET /evaluations/shock-room/edit`, `POST /evaluations/shock-room/update`, `POST /evaluations/shock-room/delete` dans `public/index.php` ; `ShockRoomController::editForm()`, `update()`, `delete()` : 400, 404, `Csrf::check()` (403), extraction `$_POST` en liste blanche (`version` ajoutée), JSON 422 / 409 `{conflict}` / 200 `{ok, redirect}` ; sans JavaScript, formulaire réaffiché (422, 409, version envoyée conservée) ou 303. |
| T4.4 Vues et AJAX | `shock-room-form.php` en mode modification (titre, sous-titre, bandeau d'explication, `data-old`, `version`, bandeau 409 « Recharger », bouton « Valider les modifications ») ; `evaluation_history.php` : Modifier / Supprimer sur les bilans (adresses selon le type) ; `evaluation-form.js` : nombres comparés par leur valeur, champs repris marqués dès l'ouverture ; `evaluation-delete.js` : après la suppression, la carte disparaît puis le dossier est rechargé (journal des suppressions à jour, bouton « Bilan de déchocage » de nouveau disponible). |
| T4.5 Tests | `ShockRoomUpdateTest` (HTTP 409 + AuditEvent exact, signataire, refus, revenir à une valeur), `ShockRoomSoftDeleteTest` (`shockRoomKey` libéré et nouveau bilan créé, lignes conservées, zéro `DELETE FROM`, restauration 409 puis 200), `ShockRoomServiceTest` (+5 : empreinte, mise à jour, conflit sans écriture, refus, suppression tracée), `EvaluationDaoTest` (+1 : clause optimiste du bilan). |

### US-07 : diagnostics du séjour et protocoles suggérés

| Tâche | Réalisé |
| --- | --- |
| T7.1 DAO | `EpisodeDiagnosisDao` : `findForUpdate()`, `findRemovedByEpisodeOfCare()`, `markRemoved()` renommé `softDelete()` (même convention que les évaluations). Nouveau `PathologyDao` (`findAll()`, `findById()`) : `pathologies()` y a été déplacée. `PlanDefinitionDao::findActiveByPathologies()` : protocoles actifs des pathologies du séjour. |
| T7.2 Service | Nouveau `DiagnosisService` : `create()` (séjour en cours, 404 sinon ; pathologie du référentiel ; évaluation d'origine du même séjour, 422 sinon ; **doublon actif 409**, avant écriture puis sur l'erreur 1062 de la contrainte), `changeStatus()` (transitions de `EpisodeDiagnosis::TRANSITIONS`, 422 sinon ; trace `status` ancien → nouveau), `softDelete()` (RG10, trace `suppression` avec motif), **`getSuggestedPlanDefinitions(string $episodeId)`**, `forEpisode()` (vue-modèle du bloc). Trace dans `AuditEventDao` sous `ENTITY_EPISODE_DIAGNOSIS`. |
| T7.3 Routes et contrôleur | `POST /diagnoses/create`, `POST /diagnoses/status`, `POST /diagnoses/delete`, `GET /diagnoses/suggested-protocols` ; `DiagnosisController` (`Csrf::check()`, médecin habilité 403, JSON 422 / 409 / 404 / 200). Suggestions **injectées dans `CarePlanController`** (création d'ordonnance) et dans `EpisodeOfCareController` (dossier). |
| T7.4 Vues et AJAX | `components/diagnoses.php` (bloc « Diagnostics du séjour » : sélection de la pathologie, badges de statut, changement rapide, retrait avec fenêtre d'auth. factice + CSRF), `diagnosis_create_form.php`, `diagnosis_trail.php` ; encart « Protocoles de soins suggérés » dans `pages/careplan/form.php` et `care-plan.js` (« Appliquer ») ; nouveau `public/js/dialog-form.js` (petits formulaires présentés dans une fenêtre, envoi par `form.js`). |
| T7.5 Tests et CI | `DiagnosisServiceTest` (19 tests sans base : statuts, transitions, traces, refus sans écriture, suggestions), `DiagnosisHttpTest` (5 tests : cycle des statuts, AuditEvent, suggestions dans le dossier, en JSON et dans B3, CSRF / 403 / 404 / 409 / 422, retrait visible). PSR-12, `schema.sql` / migrations et PHPUnit au vert (section 6). `ARCHITECTURE.md` mis à jour. |

**Statuts** : le backlog parle de PROVISIONAL / CONFIRMED / RESOLVED / REFUTED, le modèle v2 a deux colonnes FHIR
(`clinicalStatus` ACTIVE / RESOLVED, `verificationStatus` PROVISIONAL / CONFIRMED / REFUTED). Je n'ai **pas ajouté
de colonne** : le statut affiché est déduit des deux (`EpisodeDiagnosis::getStatus()` et `columnsFor()`).

| Statut affiché | clinicalStatus | verificationStatus | Peut passer à |
| --- | --- | --- | --- |
| Provisoire | ACTIVE | PROVISIONAL | Confirmé, Écarté |
| Confirmé | ACTIVE | CONFIRMED | Résolu, Écarté, Provisoire (correction) |
| Résolu | RESOLVED | CONFIRMED | Confirmé (récidive) |
| Écarté | (inchangé) | REFUTED | Provisoire (réévoqué) |

Les protocoles ne sont suggérés que pour un diagnostic **provisoire ou confirmé** : une pathologie résolue ou un
diagnostic écarté ne guide plus la prescription.

## 4. Retours du PO du 02/12/2026

| Remarque | Ce qui a été fait |
| --- | --- |
| « Mettre quelque part que ça a été supprimé, modifié etc. pour que le médecin puisse voir ce qui a été fait / modifié, et si erreur il puisse remodifier à partir de l'historique » | Les **évaluations supprimées** restent visibles en bas de la section (journal replié, lecture seule, contenu au moment de la suppression, qui et quand, motif) et peuvent être **restaurées** (`POST /evaluations/restore`, médecin authentifié, tracé). Chaque champ modifié du suivi a un lien **« Revenir à cette valeur »** qui ouvre le formulaire de modification avec l'ancienne valeur replacée ; le médecin vérifie puis valide, la modification est tracée comme les autres. |
| « Que s'il y a une suppression ce soit noté dans le suivi de modification » | Le suivi d'une évaluation affiche maintenant les entrées **Suppression** (auteur, date, motif) et **Restauration** ; il reste consultable dans le journal des évaluations supprimées. Même chose pour les diagnostics (suivi du diagnostic, « Diagnostics retirés »). |
| « Diagnostic après une évaluation : relié à une pathologie pour guider le diagnostic, pour guider aussi la prescription » | US-07 : « Poser un diagnostic » depuis chaque évaluation (`idClinicalImpression` renseigné), pathologie du référentiel, protocoles suggérés dans le dossier et dans l'écran de prescription. |
| « Conclusion dans notre bilan » | Interprété comme : la conclusion de l'évaluation doit montrer ce qui en est ressorti. Chaque évaluation (classique ou bilan) a un bloc **« Diagnostics retenus à l'issue de … »** sous ses sections, après sa conclusion / synthèse (le bilan de déchocage avait déjà son bloc « Conclusion et orientation »). **À valider** (point 5 de la section 5). |
| « Ajouter observation a posteriori : points d'observation supplémentaires, ex. le médecin ajoute après retour d'analyses pour dire ce qu'il en est, aussi pour la réaction au traitement ; le médecin peut ajouter ou non ces observations » | **Observations complémentaires** : bouton « Ajouter une observation » sur chaque évaluation active ; type (retour d'analyses, réaction au traitement, autre), texte, médecin et mot de passe ; datée, signée, tracée, **sans modifier l'évaluation**. Facultatives. Nouvelle table `ClinicalImpressionNote` (HL7 FHIR `ClinicalImpression.note`). |

## 5. Choix de conception et points à faire valider

1. **Nouvelle table `ClinicalImpressionNote`** (seul changement de schéma du sprint, migration rejouable
   `database/migrations/2026-12-07-observations-complementaires.sql`, `schema.sql` à jour). Alternative écartée :
   réutiliser `ClinicalObservation`, limitée à une fiche active par système et par évaluation. **À valider par le
   responsable BDD.** La table a un `removedAt`, mais aucun écran ne retire encore une observation.
2. **Statuts des diagnostics** : vue des deux colonnes FHIR, sans colonne ajoutée ; transitions du tableau de la
   section 3. **À valider par le service** (faut-il, par exemple, autoriser « Provisoire → Résolu » ?).
3. **Restaurer une évaluation supprimée** : ce n'est pas dans la spécification, c'est ma lecture de « si erreur il
   puisse revenir en arrière ». Seules les fiches retirées **avec** l'évaluation reviennent (celles vidées plus tôt
   par une modification restent retirées). Un bilan ne se restaure pas si un autre bilan est actif (409).
4. **« Revenir à cette valeur »** ne fait **aucune écriture** : il pré-remplit le formulaire. Revenir en arrière
   reste ainsi une modification ordinaire (conflit 409, trace par champ, médecin authentifié). La DER, recalculée,
   ne se reprend pas.
5. **« Conclusion dans notre bilan »** : interprétation ci-dessus. Si le PO pensait à un champ « Conclusion »
   supplémentaire dans l'évaluation classique (elle a déjà « Synthèse clinique à l'admission » dans sa section
   « Conclusion »), c'est à préciser.
6. **Séjour clos** : comme pour l'UC4 / UC5, la modification, la suppression et la restauration d'un bilan restent
   possibles ; une observation complémentaire aussi (un résultat peut arriver après la sortie). Poser un diagnostic,
   en revanche, exige un séjour en cours (« rattachement à un séjour actif », T7.2) ; changer son statut ou le
   retirer reste possible. **À valider.**
7. **Doublon de diagnostic : 409** (pas 422), comme le second bilan de déchocage. Pour un diagnostic infirmé, la
   fenêtre de retrait invite à préférer le statut « Écarté ».
8. **Rechargement après un enregistrement** : `form.js` recharge la page quand la redirection mène à la même adresse
   (ex. deux changements de statut d'affilée), sinon seule l'ancre changeait. Après une suppression,
   `evaluation-delete.js` retire la carte puis recharge le dossier (journal à jour).
9. **Renommages** : `EpisodeDiagnosisDao::markRemoved()` → `softDelete()`, `EpisodeDiagnosisDao::pathologies()` →
   `PathologyDao::findAll()` (le backlog cite `PathologyDao.php`). Seul appelant : `EvaluationDaoTest`, mis à jour.
10. **Tests existants adaptés au nouveau comportement voulu** : `EvaluationHistoryHttpTest`,
    `EvaluationSoftDeleteTest`, `ShockRoomHistoryHttpTest` vérifiaient qu'une évaluation supprimée n'apparaît plus
    du tout dans la page, et qu'un bilan n'a ni Modifier ni Supprimer. Ils vérifient maintenant qu'elle n'est plus
    dans l'historique mais dans le journal, et que le bilan a ses boutons UC7 / UC8. `EvaluationServiceTest` : les
    lignes du suivi portent `field`, `idAuditEvent`, `restorable`.

## 6. Vérifications effectuées

Comme aux sprints précédents, je n'ai pas utilisé votre base locale : instance MariaDB jetable (port 33099, dossier
scratch de la session), chargée avec `schema.sql` et `test.sql`.

| Vérification | Résultat |
| --- | --- |
| PHPUnit, tout (`aura` et `http`) sur la base de test | **OK (402 tests, 4 224 assertions)**, contre 357 avant ; les deux suites lancées séparément aussi (347 et 55) |
| PHPUnit sans base | OK, 170 tests ignorés comme prévu |
| `php -l`, `node --check` | aucune erreur |
| `phpcs` (PSR-12) | aucune erreur ; aucun avertissement dans les fichiers créés ; total du dépôt inchangé (26 avertissements, tous antérieurs, dont 4 dans `record.php`) |
| `schema.sql` sur base vide, migration rejouée sur une base à jour | OK |
| Parcours réel dans Firefox (headless, WebDriver BiDi), 14 contrôles | création d'un bilan ; modification (champ repéré, « 1 champ modifié », message de retour) ; « Revenir à cette valeur » (valeur replacée, champ mis en évidence) ; 409 après une modification concurrente (bandeau, lien de rechargement) ; observation complémentaire ; diagnostic posé depuis le bilan et rappelé dans sa conclusion ; statuts provisoire → confirmé → résolu → confirmé (dont rechargement sur la même adresse) ; « Appliquer » un protocole suggéré dans B3 ; suppression du bilan (journal, bouton de création de nouveau disponible) ; restauration (de retour dans l'historique, « Restauration » dans le suivi) ; journal du serveur PHP sans avertissement |

Le premier passage du parcours a montré une erreur, dans **mon script de test** et non dans l'application
(déclaration en double d'une variable). Corrigée, les 14 contrôles passent.

## 7. Fichiers

Créés :

- `src/Domain/ClinicalImpressionNote.php`, `src/Dao/ClinicalImpressionNoteDao.php`, `src/Dao/PathologyDao.php`
- `src/Service/DiagnosisService.php`, `src/Controller/DiagnosisController.php`
- `src/View/components/diagnoses.php`, `diagnosis_create_form.php`, `diagnosis_trail.php`, `doctor_auth.php`,
  `restored_value.php`
- `public/js/dialog-form.js`
- `database/migrations/2026-12-07-observations-complementaires.sql`
- `tests/Http/ShockRoomUpdateTest.php`, `ShockRoomSoftDeleteTest.php`, `EvaluationFollowUpHttpTest.php`,
  `DiagnosisHttpTest.php`, `tests/Service/DiagnosisServiceTest.php`
- `prompt5/compte-rendu-sprint5-dechocage-diagnostics.md` (ce fichier)

Modifiés :

- `database/schema.sql` (table `ClinicalImpressionNote`)
- `src/Domain/ClinicalImpression.php` (`notes`), `src/Domain/EpisodeDiagnosis.php` (statuts affichés, transitions)
- `src/Dao/ClinicalImpressionDao.php`, `ClinicalObservationDao.php`, `ShockRoomAssessmentDao.php`,
  `EpisodeDiagnosisDao.php`, `PlanDefinitionDao.php`, `AuditEventDao.php` (`findById()`)
- `src/Service/ShockRoomService.php`, `src/Service/EvaluationService.php`
- `src/Controller/ShockRoomController.php`, `EvaluationController.php`, `EpisodeOfCareController.php`,
  `CarePlanController.php`, `public/index.php`
- `src/View/components/evaluation_history.php`, `evaluation_trail.php`, `src/View/pages/episode/record.php`,
  `pages/evaluation/form.php`, `pages/evaluation/shock-room-form.php`, `pages/careplan/form.php`
- `public/js/form.js`, `evaluation-form.js`, `evaluation-delete.js`, `care-plan.js`, `public/css/style.css`
- `tests/Dao/EvaluationDaoTest.php`, `tests/Http/EvaluationFixtures.php`, `EvaluationHistoryHttpTest.php`,
  `EvaluationSoftDeleteTest.php`, `ShockRoomHistoryHttpTest.php`, `tests/Service/EvaluationServiceTest.php`,
  `ShockRoomServiceTest.php`
- `docs/ARCHITECTURE.md` (routes, modèle de données : 25 tables, diagrammes du domaine, des DAO, des services et
  des contrôleurs, décisions, glossaire), `docs/TESTS.md` (décompte 402, quatre lignes de garanties),
  `docs/REPRISE.md` (où trouver chaque fonctionnalité, hypothèses non validées, dette, glossaire),
  `docs/UI-GUIDE.md` (composants des évaluations et des diagnostics, couleurs des statuts de diagnostic,
  glossaire), `README.md` (routes, scénarios de démo 12 et 13, dépannage de la migration)

## 8. À signaler

- **Base à appliquer** : une base existante doit recevoir la migration
  `2026-12-07-observations-complementaires.sql` (sinon le dossier du séjour échoue en lisant les observations
  complémentaires). La VM de démo aussi.
- **Capture du backlog** : quelques incohérences de libellé, sans effet sur le travail — le sous-total de l'US-04 est
  noté « Sous-total US-03 », celui de l'US-07 « Sous-total US-05 », et l'objectif écrit sous l'US-07 est celui de
  l'US-05 (modification d'une évaluation). J'ai suivi les tâches T7.1 à T7.5, qui décrivent bien les diagnostics.
- **Tests HTTP et données restantes** : les tests nettoient ce qu'ils créent, mais une base de test où le séjour 1
  garde un bilan de déchocage actif ou un diagnostic (par exemple après une démonstration à la main) fait échouer
  plusieurs tests. Recharger `schema.sql` et `test.sql` avant de lancer la suite.
- Rappel des sprints précédents, toujours valable : l'archive `prompt2/transfer_….zip` contient une capture avec un
  identifiant et un mot de passe en clair ; il vaudrait mieux la retirer de l'historique git et faire changer le mot
  de passe. `prompt5/` n'est pas suivi par git ; je n'ai rien commité.

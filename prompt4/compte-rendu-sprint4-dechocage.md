# Compte rendu : sprint 4, bilan spécialisé « Déchocage » (création, UC2)

Date : 02/12/2026. Branche : `evaluation`. Rien n'a été commité : toutes les modifications sont dans la copie de
travail, prêtes à relire.

## 1. Ce qui a servi de base

- `prompt4/prompt.txt` : la consigne. Implémenter le sprint 4 (bilans de déchocage), **création seulement** ; la
  modification et la suppression sont pour un prochain sprint.
- `prompt4/screenshot_…png` : la user story US-03 « Bilan spécialisé Déchocage et intégration CRUD » (16 pts) et ses
  tâches T4.1 à T4.5.
- `prompt2/spec_CU.pdf` : la fiche UC2 (scénario nominal en 4 blocs repliables, erreurs E1 409/422, E2 422, E3 403,
  postconditions), la fiche UC3 & UC6 (lecture dans l'historique, état vide avec raccourcis vers UC1 **et** UC2), la
  matrice des habilitations (externe : « assisté / sous validation ») et la matrice de traçabilité (routes
  `/evaluations/shock-room/new` et `/create`, tests `ShockRoomServiceTest` et `ShockRoomHttpTest`).
- `prompt2/transfer_….zip` : les **cinq captures de l'écran de déchocage du service** (24/11/2026), mises de côté aux
  sprints précédents. Elles ont fait foi pour les libellés et l'ordre des champs : observation médicale, prise en
  charge SMUR, prise en charge au déchocage, bilan paraclinique, bilan lésionnel complet, avis extérieurs,
  conclusion et orientation.
- `prompt2/screenshot_20261125_091426-region.png` : la maquette du dossier, avec le bouton « + Observation
  déchocage » à côté de « + Nouvelle évaluation ».
- Les comptes rendus des sprints 1, 2 et 2 suite (`prompt1/`, `prompt2/`, `prompt3/`) et tout le code existant.

**Ce qui existait déjà** : le modèle v2 (sprint 1) avait toutes les colonnes du bilan (`ShockRoomAssessment`, 45
champs), la colonne générée `shockRoomKey` et la contrainte `uq_clinicalimpression_shockroom` ; le DAO savait déjà
insérer une évaluation `SHOCK_ROOM` avec son bilan dans une transaction ; `ClinicalImpressionDao::softDelete()`
existait (UC5). **Aucune modification de schéma ni migration** n'a donc été nécessaire.

## 2. Ce qui est livré, vu de l'utilisateur

Dans le dossier du séjour, section « Évaluations et suivi » :

- à côté de « + Nouvelle évaluation », un bouton **« + Bilan de déchocage »** (séjour en cours seulement). Si un
  bilan est déjà actif sur le séjour, il est remplacé par le lien **« Bilan de déchocage saisi »** qui mène au
  bilan existant (un seul par séjour) ;
- l'état vide propose les deux raccourcis : « Nouvelle évaluation classique » et « Nouveau bilan de déchocage »
  (spec UC3/UC6, E2) ;
- un bilan enregistré apparaît dans la chronologie avec le badge **« Déchocage »**, la date d'arrivée, le médecin,
  **IGS II** et un résumé (la conclusion, sinon grade · Glasgow · orientation). Déplié, il montre **en lecture
  seule** les blocs de l'écran du service (observation médicale, prise en charge SMUR, au déchocage, bilan
  lésionnel complet, bilan paraclinique, avis extérieurs, conclusion et orientation), avec les unités (« 45 min »,
  « 13,2 g/dL », « 32 points ») et le libellé du grade TRENAU. Pas de bouton Modifier ni Supprimer : une mention
  indique qu'ils arriveront dans une prochaine version ;
- après l'enregistrement : retour au dossier, bilan déplié, message « Bilan de déchocage enregistré le … par Dr … ».

Le formulaire « Nouveau bilan de déchocage » :

- bandeau patient collant (RG2), fil d'Ariane, menu du dossier, colonne « Accès aux sections » ;
- encadré **« Avant d'enregistrer »** (retour PO du sprint précédent) : champs obligatoires, « au moins un élément du
  bilan », bornes cliniques, « un seul bilan actif par séjour ; un externe peut préparer la saisie, un médecin
  valide » ;
- **4 blocs repliables** de la spécification, chacun découpé en groupes aux titres de l'écran du service, avec le
  compteur « n sur m renseignés » :

  | Bloc | Groupes et champs |
  | --- | --- |
  | 01 Contexte et relève SMUR / SAMU | *Observation médicale* : rappel en lecture seule des ATCD médicaux, ATCD chirurgicaux et du traitement en cours (repris du dossier), allergies (« voir le bandeau ») ; date et heure d'arrivée au déchocage\*, grade à l'arrivée (A/B/C TRENAU), type de traumatisme, mécanisme, service de provenance, antithrombotique. *Prise en charge SMUR* : durée, PAS et FR initiales, score de Glasgow, Hémocue n° 1 et 2, traitements SMUR, cristalloïdes, colloïdes, mannitol 20 %, type d'amines, histoire de la maladie |
  | 02 Équipe et examen clinique au déchocage | *Prise en charge au déchocage* : durée, réanimateur sénior, interne, externe, pupilles gauche et droite, TRC, examen clinique, eFAST, Doppler transcrânien, radio thorax et bassin, CGR, PFC, autres produits sanguins. *Bilan lésionnel complet* : traumatisme crânien, maxillo-facial, thoracique, membres supérieurs et inférieurs droit et gauche, abdominal, bassin, rachis ; plaies cutanées ; ISS |
  | 03 Bilans paracliniques et avis extérieurs | *Bilan paraclinique* : scanner, imagerie autre, ROTEM, bilans biologiques anormaux. *Avis extérieurs* : viscéral, orthopédique, neurochirurgical, vasculaire, autres |
  | 04 Conclusion et score IGS II | conclusion, orientation post déchocage (suggestions : bloc opératoire, réanimation, scanner ; saisie libre possible), score IGS II |

- **« Valider le bilan »** ouvre la même fenêtre d'authentification factice que l'UC1 (médecin + mot de passe) ;
  « Confirmer et enregistrer » envoie en AJAX avec le jeton CSRF ;
- erreur 422 : messages sous les champs et récapitulatif en tête (« Le bilan de déchocage n'a pas été enregistré :
  2 points à corriger », puis « 01 Contexte et relève SMUR / SAMU › Score de Glasgow : La valeur doit être comprise
  entre 3 et 15. »), avec un lien qui ouvre le bloc et place le curseur. La saisie n'est jamais perdue ;
- 409 (un autre médecin a enregistré un bilan pendant la saisie) : bandeau « Bilan déjà enregistré » avec le lien
  vers le bilan existant. Ouvrir le formulaire alors qu'un bilan existe donne directement une page 409 avec ce lien.

## 3. Réalisé, tâche par tâche

### T4.1 : accès aux données (`src/Dao/`)

- `ClinicalImpressionDao::findActiveShockRoomId($idEpisodeOfCare)` : identifiant du bilan actif du séjour
  (`shockRoomKey = 1`), précondition de l'UC2.
- `ShockRoomAssessmentDao::findByClinicalImpressions($ids)` : bilans de toutes les évaluations de l'historique **en
  une seule requête** ; `findActiveByEpisodeOfCare()` l'utilise au lieu d'une requête par bilan (lecture par
  séjour).
- L'insertion conjointe `ClinicalImpression (kind = 'SHOCK_ROOM')` + `ShockRoomAssessment` existait déjà
  (`ClinicalImpressionDao::insert()`, `INSERT … SELECT` qui vérifie le type) ; elle est utilisée telle quelle.
- `ShockRoomAssessment::LESION_REGIONS` : les 10 régions du bilan lésionnel de l'écran, clés du JSON
  `lesionDetails` (`{"abdominal": "Pneumopéritoine ; …"}`).
- **Hors périmètre (prochain sprint)** : l'UPDATE avec clause de concurrence optimiste du bilan (UC7). Le
  `softDelete()` qui libère `shockRoomKey` existe déjà (UC5) et le test DAO vérifie que la place est libérée.

### T4.2 : service métier `src/Service/ShockRoomService.php`

- `FIELDS` décrit les 44 champs saisis (libellé de l'écran, type, longueur ou bornes, unité) et `SECTIONS` les 4
  blocs et leurs groupes. Le formulaire, la validation et la lecture seule en découlent : un champ ajouté au bon
  endroit apparaît partout.
- `validate()` est **pure** (horloge injectée) : heure d'arrivée obligatoire, valide, pas dans le futur (5 min de
  tolérance) ; grade dans `ClinicalScales::ARRIVAL_GRADES` ; **Glasgow ∈ [3, 15]**, **IGS II ∈ [0, 163]**, **ISS ∈
  [0, 75]** (bornes de `ClinicalScales`) ; **durées, volumes, quantités, Hémocue et TRC ≥ 0** ; entiers ou décimaux
  (virgule ou point) ; longueurs des colonnes ; bilan non vide. Une erreur par champ (422).
- `create()` :
  1. séjour inexistant ou clos (`dischargeDate` renseignée) : **404** ;
  2. praticien hors de la liste des médecins habilités (RG5) : **403** ;
  3. bilan déjà actif sur le séjour : **409**, avant toute écriture ;
  4. saisie invalide, arrivée antérieure à l'admission, médecin ou mot de passe manquant : **422** ;
  5. sinon, dans **une seule `Transaction::run()`** : évaluation `SHOCK_ROOM` (heure d'arrivée, histoire de la
     maladie dans `description`, conclusion dans `summary`, orientation), son `ShockRoomAssessment`, et la trace
     `AuditEvent` (champ `creation`, nouvelle valeur `SHOCK_ROOM`, auteur « Dr … (médecin, authentification
     factice) », détail « Bilan de déchocage du …, séjour n : grade B, Glasgow 15, IGS II 32, orientation … »).
     Si deux médecins valident au même moment, la contrainte `uq_clinicalimpression_shockroom` refuse le second :
     l'erreur 1062 est rendue en **409**.
- `form()` : vue-modèle du formulaire (bandeau, rappels du dossier, médecins, bilan déjà actif).
- `presentSections()` et `headline()` : lecture seule pour l'historique (UC6), appelées par
  `EvaluationService::present()` pour une évaluation `SHOCK_ROOM`.
- **Hors périmètre** : traces UPDATE (oldValue/newValue) et DELETE, qui accompagnent UC7 et UC8.

### T4.3 : routage et contrôleur

- `public/index.php` : closure `$shockRoomService`, routes `GET /evaluations/shock-room/new` et
  `POST /evaluations/shock-room/create`. Les routes `/edit`, `/update` et `/delete` du backlog ne sont **pas**
  déclarées (prochain sprint) : elles mèneraient à des écrans inexistants.
- `src/Controller/ShockRoomController.php` : 400 (identifiant invalide), 404 (séjour), `Csrf::check()` (403),
  extraction de `$_POST` en liste blanche (`readInput()`), réponses JSON 422, 409 (`{conflict: true, existing:
  url du bilan}`), 403, 404, 200 (`{ok, redirect}`) ; sans JavaScript : formulaire réaffiché en 422 (mot de passe
  jamais réaffiché), page 409 avec lien, ou 303.
- `View::error()` accepte un lien facultatif (« Voir le bilan de déchocage existant ») affiché par
  `pages/error.php`.

### T4.4 : vues et AJAX

- `src/View/pages/evaluation/shock-room-form.php` (nouveau), sur le modèle de `form.php` : mêmes composants, mêmes
  classes CSS (aucun ajout dans `style.css`), champs numériques avec `min`/`max` (contrôles natifs, traduits en
  français par `validation-fr.js`) et aide « En min, de 0 à 1440. ».
- `src/View/components/evaluation_history.php` : bouton « Bilan de déchocage » / lien vers le bilan existant,
  raccourcis de l'état vide, message après l'enregistrement, mention sur la carte d'un bilan. Le backlog cite
  `src/View/episode/record.php` : la section est dans ce composant, inclus par `pages/episode/record.php`.
- `public/js/evaluation-form.js` : le récapitulatif parle du « bilan de déchocage » (`data-subject`), et le bandeau
  409 reçoit le lien vers le bilan existant. Aucun autre changement ; le formulaire classique est inchangé.
- Mise en évidence des champs obligatoires (retour PO) reprise : astérisque, badge « Obligatoire », liseré, badge
  « Contient un champ obligatoire » sur le bloc 01.

### T4.5 : tests

| Fichier | Contenu |
| --- | --- |
| `tests/Service/ShockRoomServiceTest.php` (28 tests, sans base) | bornes Glasgow 2/3/15/16 et décimal, IGS II −1/0/163/164, ISS 75/76, durées et volumes négatifs, Hémocue à la virgule ou au point, TRC ; message « ne peut pas être négative » ; heure obligatoire et non future, grade hors liste, longueurs, bilan vide ; 404 / 403 / 422 sans aucune écriture (avec arrivée avant l'admission) ; **409** si un bilan est actif, et sur l'erreur 1062 de la contrainte ; création complète (type, médecin, champs convertis, régions renseignées seulement, trace AuditEvent, mot de passe jamais tracé) ; lecture seule par blocs, unités et résumé, identique dans `EvaluationService::present()` |
| `tests/Dao/EvaluationDaoTest.php` (+1) | `findActiveShockRoomId()`, chargement groupé du bilan dans l'historique, libération de la place après suppression logique |
| `tests/Http/ShockRoomHttpTest.php` (3 tests) | bouton du dossier, formulaire (4 blocs, bornes `min`/`max`, régions, champ obligatoire, authentification) ; 404 / 400 ; POST : 403 sans CSRF, 403 soignant, 404 séjour clos, 422 avec erreurs par champ **sans écriture** ; 200, insertion conjointe vérifiée en base, trace, dossier ; **second bilan : 409** (`conflict`, lien `existing`), formulaire en 409 ; après suppression logique, le formulaire s'ouvre de nouveau ; sans JavaScript : 422 réaffiché avec la saisie, sans le mot de passe |
| `tests/Http/ShockRoomHistoryHttpTest.php` (2 tests) | UC6 : tri avec les évaluations classiques, badge, IGS II, blocs, libellé du grade, unités, région lésionnelle, orientation ; pas de Modifier ni Supprimer sur le bilan ; bilan supprimé masqué ; état vide avec les deux raccourcis |

`tests/Http/EvaluationFixtures.php` : nouveau `createShockRoom()`, et le nettoyage efface aussi les
`ShockRoomAssessment` de test.

**Hors périmètre** : `ShockRoomUpdateTest` (409 + AuditEvent) et `ShockRoomSoftDeleteTest` accompagneront UC7 et
UC8. La libération de `shockRoomKey` après suppression logique est déjà vérifiée par le test DAO et par
`ShockRoomHttpTest`.

### Documentation

`docs/ARCHITECTURE.md` (routes, diagrammes des DAO, des services et des contrôleurs, paragraphe
`ShockRoomService`, décision de conception), `docs/TESTS.md` (décompte 357, deux lignes de garanties UC2 et UC6),
`README.md`, `docs/REPRISE.md`.

## 4. Choix de conception et points à faire valider

1. **4 blocs de la spec, libellés de l'écran du service** : la spécification UC2 demande 4 blocs ; l'écran du
   service en a 7. J'ai gardé les 4 blocs et repris les 7 titres comme sous-titres. Quelques champs changent de
   place par rapport à la répartition textuelle de la spec (ex. « bilan lésionnel » en bloc 02 comme dans la spec,
   mais ROTEM en bloc 03 comme dans l'écran).
2. **Bornes hautes de saisie** : Glasgow, IGS II et ISS ont leurs bornes officielles. Pour les autres nombres, la
   spec ne donne que « ≥ 0 ». J'ai ajouté des garde-fous contre les fautes de frappe : durées ≤ 1440 min, PAS ≤ 300
   mmHg, FR ≤ 80, Hémocue ≤ 25 g/dL, volumes ≤ 20 000 mL, TRC ≤ 20 s, CGR et PFC ≤ 100. **À valider par le
   service** (une seule constante à changer : `ShockRoomService::FIELDS`).
3. **Ordre des contrôles** : 404, puis 403, puis 409, puis 422. Un second bilan est refusé avant la vérification de
   la saisie : inutile de faire corriger un formulaire qui ne pourra pas être enregistré.
4. **ATCD, allergies, traitement en cours** : l'écran du service les montre en tête du bilan. Ce sont des données du
   dossier (section « Antécédents », bandeau) : elles sont **rappelées en lecture seule**, comme le poids et la
   taille dans l'évaluation classique, pour éviter une seconde source de vérité. **À valider.**
5. **« Histoire de la maladie 2 »** (écran du service) n'a pas de colonne dans le modèle v2 et le dossier a déjà ses
   « Histoire de la maladie 1 à 5 ». Seule la première est saisie dans le bilan (`description`). **À valider.**
6. **Équipe (sénior, interne, externe)** : texte libre, comme sur l'écran (des noms), et comme dans le modèle
   (`VARCHAR(100)`). Un choix dans la liste des praticiens serait possible si le service le souhaite.
7. **Orientation** : texte libre avec suggestions (bloc opératoire, réanimation, scanner, celles de la spec).
8. **Externe** : la matrice indique « assisté / sous validation ». Sans connexion des praticiens, l'externe peut
   remplir le formulaire, mais seul un médecin habilité peut valider (403 sinon) ; c'est lui qui signe le bilan
   (`idPractitioner`, RG10) et la trace.
9. **Sans fiche de suivi** : la spec mentionne « ClinicalObservation (optionnel) » pour l'UC2 ; l'écran du service
   n'en contient pas. Le bilan n'en crée donc pas.

## 5. Vérifications effectuées

Comme aux sprints précédents, je n'ai pas utilisé votre base locale. J'ai travaillé sur une instance MariaDB
jetable (port 33099, dossier scratch de la session), chargée avec `schema.sql` et `test.sql`, arrêtée à la fin.

| Vérification | Résultat |
| --- | --- |
| PHPUnit, tout (`aura` et `http`) sur la base de test | **OK (357 tests, 3 887 assertions)**, contre 323 avant |
| PHPUnit sans base | OK, 149 tests ignorés comme prévu |
| `php -l`, `node --check` | aucune erreur |
| `phpcs` (PSR-12) | aucun avertissement dans les fichiers créés ou modifiés ; total du dépôt inchangé (26 avertissements, tous antérieurs) |
| Parcours réel dans Firefox (headless, piloté par WebDriver BiDi) | formulaire et rappels du dossier ; fenêtre de validation ; Glasgow 16 et IGS II −2 forcés : refus 422, récapitulatif avec liens vers les blocs ; correction, enregistrement, retour au dossier sur le bilan déplié ; second bilan : page 409 avec le lien |

Le parcours dans le navigateur a montré un défaut, corrigé depuis : le nom du champ était répété dans le
récapitulatif (« Score de Glasgow : Score de Glasgow : … »).

## 6. Fichiers

Créés :

- `src/Service/ShockRoomService.php`
- `src/Controller/ShockRoomController.php`
- `src/View/pages/evaluation/shock-room-form.php`
- `tests/Service/ShockRoomServiceTest.php`, `tests/Http/ShockRoomHttpTest.php`,
  `tests/Http/ShockRoomHistoryHttpTest.php`
- `prompt4/compte-rendu-sprint4-dechocage.md` (ce fichier)

Modifiés :

- `src/Dao/ClinicalImpressionDao.php`, `src/Dao/ShockRoomAssessmentDao.php`
- `src/Domain/ShockRoomAssessment.php` (`LESION_REGIONS`)
- `src/Service/EvaluationService.php` (`present()` délègue la lecture d'un bilan)
- `src/Core/View.php`, `src/View/pages/error.php` (lien facultatif sur la page d'erreur)
- `src/View/components/evaluation_history.php`
- `public/index.php`, `public/js/evaluation-form.js`
- `tests/Dao/EvaluationDaoTest.php`, `tests/Http/EvaluationFixtures.php`
- `docs/ARCHITECTURE.md`, `docs/TESTS.md`, `docs/REPRISE.md`, `README.md`

## 7. À signaler

- **Archive `prompt2/transfer_….zip`** : l'une des captures du déchocage affiche en clair un identifiant et un mot
  de passe d'accès à un outil de l'hôpital (sous le bilan paraclinique). Je ne l'ai reproduit nulle part. L'archive
  est versionnée depuis le commit « End of sprint 1 » (alors dans `prompt_tache2/`) : il faudrait la retirer de l'historique et
  signaler le mot de passe pour qu'il soit changé.
- `prompt4/` n'est pas suivi par git ; je n'ai rien commité.
- Pour la suite (UC7, UC8) : `ShockRoomService::toInput()` est prête pour le pré-remplissage et l'empreinte de
  version ; il restera la clause optimiste de `ShockRoomAssessmentDao::update()`, les traces par champ, les routes
  `/evaluations/shock-room/edit`, `/update`, `/delete` et les tests `ShockRoomUpdateTest` et
  `ShockRoomSoftDeleteTest`.

# Compte rendu : sprint 2 (suite), consulter, modifier et supprimer une évaluation (UC3, UC4, UC5)

Date : 30/11/2026. Branche : `evaluation`. Rien n'a été commité : toutes les modifications sont dans la copie de
travail, prêtes à relire.

Ce compte rendu intègre le **retour du PO** du 30/11/2026 (section 6) : suivi des modifications de chaque
évaluation (qui a modifié, quoi, quand) et mise en évidence des champs obligatoires.

## 1. Ce qui a servi de base

- `prompt3/prompt.txt` : la consigne. Implémenter le backlog du sprint 2 (UC3, UC4, UC5) en lisant les captures,
  avec le contexte des dossiers `prompt1` et `prompt2`, puis écrire ce compte rendu.
- `prompt3/screenshot_20261130_092209-region.png` : le catalogue du sprint 2. Il contient trois user stories :
  - US-03 (UC3, 10 pts) : consulter l'historique ;
  - US-05 (UC4, 10 pts) : modifier une évaluation, avec contrôle 409 ;
  - US-06 (UC5, 6 pts) : supprimer logiquement une évaluation.
- `prompt3/screenshot_20261130_093250-region.png` : les tâches techniques T3.1 à T3.5, T5.1 à T5.5 et T6.1 à T6.4.
- `prompt2/spec_CU.pdf` : les fiches détaillées. UC3 et UC6 (lecture), UC4 et UC7 (modification, concurrence
  optimiste), UC5 et UC8 (suppression logique, RG10). La matrice de traçabilité donne les routes et les noms des
  tests.
- `prompt1/compte-rendu-sprint1.md` et `prompt2/compte-rendu-sprint2.md` : ce qui existait déjà.
  - Modèle v2.
  - UC1 : création, authentification factice, `form.js`.
  - Section « Évaluations et suivi » du dossier.
  - Messages en français.

**Remarque sur l'existant** : la lecture (UC3) était bien en place, comme vous le pensiez. Un clic déplie
l'évaluation. Les tâches T3.x ont donc surtout servi à compléter et à fiabiliser cette lecture (section 3).

## 2. Ce qui est livré, vu de l'utilisateur

Dans le dossier du séjour, section « Évaluations et suivi » :

- chaque évaluation dépliée a un panneau **« Suivi des modifications »** (retour PO, section 6) : qui l'a créée,
  qui l'a modifiée et quand, et pour chaque champ modifié l'ancienne et la nouvelle valeur ;
- chaque évaluation classique dépliée affiche, sous son contenu en lecture seule :
  - la mention « Réservé aux médecins » ;
  - un bouton **Modifier** ;
  - un bouton **Supprimer…** ;
- une évaluation déjà modifiée porte un badge « Modifiée » (« Modifiée 3 fois » s'il y en a eu plusieurs) et la
  ligne « dernière modification le … par Dr … » ;
- **Supprimer…** ouvre une fenêtre de confirmation qui contient :
  - un rappel de l'évaluation ;
  - un avertissement RG10 ;
  - le choix du médecin et son mot de passe (authentification factice) ;
  - un motif facultatif.

  Après la confirmation, la carte disparaît tout de suite. Le compteur et le message de confirmation sont mis à
  jour. Si c'était la dernière évaluation, l'état vide s'affiche ;
- **Modifier** ouvre le même formulaire que la création, pré-rempli. Il comprend :
  - un bandeau d'explication ;
  - les champs modifiés repérés par une barre orange ;
  - le nombre de champs modifiés, rappelé dans la fenêtre de validation.

  Si rien n'a changé, la fenêtre ne s'ouvre pas. Après l'enregistrement, l'application revient au dossier, sur
  l'évaluation dépliée, avec le message « modifiée : n champs mis à jour et tracés » ;
- **conflit** : si un autre praticien a modifié l'évaluation pendant la saisie, un bandeau rouge « Conflit de
  modification » s'affiche, avec le bouton « Recharger les données à jour ». Rien n'est écrit et la saisie reste
  à l'écran.

## 3. US-03 : consulter l'historique (UC3)

| Tâche | Réalisé |
| --- | --- |
| T3.1 DAO | `ClinicalImpressionDao::findActiveByEpisodeOfCare()` (filtre `removedAt IS NULL`, tri `effectiveDateTime DESC`) remplace `findByEpisodeOfCare()`. Les fiches sont chargées **en une seule requête** pour tout l'historique (`ClinicalObservationDao::findByClinicalImpressions()`), au lieu d'une requête par évaluation. |
| T3.2 Service | `EvaluationService::getHistoryByEpisode()` renvoie 404 (`EvaluationRejected`) si le séjour n'existe pas. `history()` ajoute à chaque évaluation `editable` (évaluation classique), son suivi des modifications (`trail`, section 6) et la dernière modification (`modified`). |
| T3.3 Contrôleur | `EpisodeOfCareController` vérifie le séjour (404) puis charge l'historique. Il fournit en plus les médecins habilités (fenêtre de suppression) et les messages de retour (`?modifications=`, `?evaluationRemoved=`). Droits d'affichage : voir le point 7.1. |
| T3.4 Vues | Historique (`components/evaluation_history.php`) : boutons Modifier et Supprimer, badge « Modifiée », suivi des modifications, état vide avec un raccourci « Nouvelle évaluation classique », ou le message « séjour clos ». Formulaire (`pages/evaluation/form.php`), suite aux retours du PO : champs obligatoires mis en évidence (section 6) et **récapitulatif des erreurs 422** (un lien par champ qui ouvre sa section). La DER en aperçu affiche « hors bornes » au lieu d'un chiffre absurde. |
| T3.5 Tests | `tests/Http/EvaluationHistoryHttpTest.php` (tri antéchronologique, masquage strict des évaluations supprimées, compteur, état vide, séjour clos, 404, soignant en lecture seule avec modification et suppression refusées en 403). `EvaluationDaoTest` complété (tri, chargement groupé). |

## 4. US-05 : modifier une évaluation (UC4)

### T5.1 : base et DAO

- **Schéma** : j'ai vérifié `schema.sql` et les migrations. Le modèle v2 n'a pas de colonne `updatedAt` ni de
  colonne de version. Je n'en ai **pas ajouté** : la concurrence optimiste repose sur les **valeurs initiales**,
  l'option « data-old » du backlog. Aucune migration n'est donc nécessaire.
- `ClinicalImpressionDao::update($nouvelle, $attendue)` ajoute à l'UPDATE la **clause optimiste**. Les colonnes
  modifiables doivent encore être égales à celles lues : opérateur `<=>`, et `JSON_EQUALS` pour `details`. Sinon
  la méthode renvoie `false` et rien n'est écrit. Même principe pour `ClinicalObservationDao::update()` et
  `softDelete()` d'une fiche.
- `findForUpdate()` relit l'évaluation verrouillée (`SELECT … FOR UPDATE`).
- L'évaluation est la racine de l'agrégat. Le service passe par `ClinicalImpressionDao` pour les fiches
  (`insertObservation`, `updateObservation`, `softDeleteObservation`), ce qui évite de changer le constructeur
  du service.
- Journalisation : `AuditEventDao::insert()` existant, une ligne par champ.

### T5.2 : service `EvaluationService::updateStandard()`

1. L'évaluation doit être classique et active, sinon 404. Le praticien doit être habilité (RG5), sinon 403.
2. La saisie est contrôlée par le même `validate()` que la création (ClinicalScales, DER ≥ 0 / niveau d'agression
   de 1 à 3, date obligatoire, pas avant l'admission), complété par l'authentification. En cas d'erreur : 422.
3. Dans **une seule** `Transaction::run()` :
   - relecture verrouillée ;
   - comparaison de l'**empreinte** du formulaire (`version` = SHA-256 des champs modifiables normalisés) avec
     celle de l'état en base. Si elles diffèrent : **409**, rien n'est écrit ;
   - liste des champs modifiés. S'il n'y en a aucun : 422 « Aucune modification » ;
   - UPDATE de l'en-tête avec la clause optimiste. Les fiches sont traitées système par système : création, mise à
     jour ou **retrait logique si le système a été vidé** ;
   - **une trace AuditEvent par champ modifié** :

     | Colonne | Contenu |
     | --- | --- |
     | `field` | nom du champ du formulaire, par exemple `observations[NEUROLOGICAL][value]` |
     | `oldValue`, `newValue` | ancienne et nouvelle valeur |
     | `author` | « Dr … (médecin, authentification factice) » |
     | `detail` | libellé lisible, par exemple « Modification : Neurologique (liste) » |
4. **DER** : elle est recalculée seulement si le niveau d'agression change, et sa variation est tracée. Sinon, la
   valeur enregistrée est conservée, même si le poids du séjour a changé depuis.
5. Ce qui ne change pas : l'auteur de l'évaluation (`idPractitioner`, RG10) et son orientation. Le médecin qui
   modifie est l'auteur des traces.

### T5.3 : routes et contrôleur

`GET /evaluations/edit?id=` et `POST /evaluations/update?id=` dans `public/index.php`, avec
`EvaluationController::editForm()` et `update()`. Les réponses possibles :

- 400 : identifiant invalide ;
- 404 : évaluation absente ;
- 403 : `Csrf::check()` échoué, ou praticien non habilité ;
- 422 : JSON avec une erreur par champ ;
- 409 : JSON `{conflict: true}` ;
- 200 : `{ok, redirect}` ;
- sans JavaScript : formulaire réaffiché en 422 ou en 409. La **version envoyée** est conservée pour ne pas masquer
  le conflit, et le formulaire propose le lien de rechargement. Le succès renvoie une redirection 303.

### T5.4 : vue et AJAX

- `form.php` gère un mode « modification » :
  - titre « Modifier l'évaluation médicale », sous-titre (date, auteur, date de saisie) et fil d'Ariane ;
  - champ caché `version` et attribut `data-old` (valeurs initiales) ;
  - bandeau de conflit et récapitulatif des erreurs ;
  - bouton « Valider les modifications ».

  Le bandeau patient (RG2) et les champs obligatoires restent ceux de l'UC1.
- `form.js` transmet maintenant le code HTTP et la réponse dans l'événement `aura:form-errors`. Ce changement est
  compatible avec `form-sections.js`.
- `evaluation-form.js` :
  - champs modifiés mis en évidence et comptés ;
  - blocage si rien n'a changé ;
  - alerte 409 avec le lien de rechargement ;
  - récapitulatif 422 ;
  - DER enregistrée affichée tant que le facteur n'a pas changé.

  La saisie n'est jamais perdue.

### T5.5 : tests

- `tests/Http/EvaluationUpdateTest.php` :
  - formulaire pré-rempli (valeurs, liste sélectionnée, version, `data-old`, astérisques) ;
  - modification nominale avec **vérification exacte des traces** (champ, ancienne et nouvelle valeur, auteur),
    une fiche vidée retirée et une fiche ajoutée ;
  - **409** quand deux médecins ont ouvert le formulaire en même temps : rien n'est écrasé, aucune trace en plus,
    et sans JavaScript la page est réaffichée en 409 ;
  - 422 (saisie invalide, aucune modification), 403 (CSRF, soignant) et 404.
- Tests unitaires dans `EvaluationServiceTest` : `toInput()` et `fingerprint()`, libellés, modification complète
  avec traces et DER recalculée (1 859 kcal/j pour un facteur 1,5), conflit sans aucune écriture, refus.
- `EvaluationDaoTest` : clause optimiste sur l'en-tête et sur les fiches. Une réécriture identique n'est pas un
  conflit.

## 5. US-06 : supprimer logiquement une évaluation (UC5)

| Tâche | Réalisé |
| --- | --- |
| T6.1 DAO et service | `ClinicalImpressionDao::softDelete()` (renommé depuis `markRemoved()`) : `UPDATE … SET removedAt = CURRENT_TIMESTAMP` sur l'évaluation **et ses fiches** (`ClinicalObservationDao::softDeleteByClinicalImpression()`), dans une transaction, **sans aucun DELETE SQL**. `EvaluationService::softDelete()` : 404 si l'évaluation est inexistante ou déjà supprimée, 403 pour un non-médecin, 422 si le médecin ou le mot de passe manque. Relecture verrouillée, puis trace d'annulation dans AuditEvent : champ `suppression`, détail « Suppression logique (RG10) de l'évaluation classique du …, n fiches ; motif : … ». |
| T6.2 Route et contrôleur | `POST /evaluations/delete` (champ `id`) avec `EvaluationController::delete()` : `Csrf::check()` (403), appel du service, JSON `{ok, id, message}`. Sans JavaScript : 303 vers le dossier avec le message. |
| T6.3 Vue et AJAX | Bouton « Supprimer… » sur chaque évaluation classique. Nouveau `public/js/evaluation-delete.js` : fenêtre modale de confirmation, authentification factice, POST AJAX avec le jeton CSRF, **retrait immédiat de la carte**. Une évaluation déjà supprimée par un autre praticien (404) est aussi retirée. Sans JavaScript, le formulaire se déplie sous la carte. Nouvelle icône `trash`. |
| T6.4 Tests et documentation | `tests/Http/EvaluationSoftDeleteTest.php` : `removedAt` sur l'évaluation et ses 2 fiches, lignes conservées, trace exacte avec le motif, disparition de l'historique, 404 à la seconde suppression et à la modification, refus 403 / 404 / 422 sans aucune écriture, retour sans JavaScript (303 et message), et **contrôle statique : aucun `DELETE FROM`** dans les DAO, le service et le contrôleur des évaluations. `EvaluationDaoTest` : la suppression s'étend aux fiches. Documentation mise à jour (section 8). |

Commandes PSR-12, schéma, migrations et PHPUnit : voir la section 9. Je n'ai pas ouvert de Pull Request ni fait de
commit : ce n'était pas demandé.

## 6. Retour du PO du 30/11/2026

Le retour :

> faire ressortir ce qui est obligatoire, et message d'erreur plus clair
> fonction CRUD
> modification : est-ce qu'on laisse une trace de ce qui a été fait ? → oui

Les lignes « mieux évaluation au niveau du dossier » et « dossier complet ? » ont été laissées de côté, comme
demandé.

### 6.1 Suivi des modifications : qui a modifié une évaluation, et quoi

Les traces existaient déjà en base (une ligne `AuditEvent` par champ modifié, section 4). Elles sont maintenant
**visibles** dans le dossier, sous chaque évaluation, dans un panneau repliable « Suivi des modifications (n
actions) » :

| Action | Ce qui est affiché |
| --- | --- |
| Création | date, médecin qui a validé, détail (systèmes saisis) |
| Modification | date, médecin qui a modifié, nombre de champs, puis un tableau **Champ / Avant / Après** |
| Suppression | prévue dans l'affichage (date, médecin, motif) ; une évaluation supprimée n'apparaît plus dans l'historique |

Détails :

- les traces d'un même enregistrement (même seconde, même médecin) forment **une seule entrée**, avec les champs
  dans l'ordre de l'écran ;
- les valeurs sont lisibles : libellé d'une liste plutôt que son code (« A : éveillé (alert) » → « V : répond à la
  voix »), date à la française, nom du praticien, DER en kcal/j, « vide » pour une valeur absente. L'ancienne
  valeur est barrée en rouge, la nouvelle en vert. Un texte très long est tronqué à l'affichage (300 caractères),
  la trace complète reste en base ;
- entrées de la plus récente à la plus ancienne ; le panneau s'ouvre de lui-même sur l'évaluation qui vient d'être
  modifiée ;
- lecture seule, visible de tous les praticiens (le soignant voit qui a changé quoi) ;
- sur téléphone, le tableau passe en lignes empilées (« Avant : … », « Après : … »).

Code :

- `AuditEventDao::findByEntities()` lit les traces de **toutes** les évaluations du séjour en une seule requête. Elle
  remplace `lastChanges()`, ajoutée plus tôt dans ce sprint et devenue inutile ;
- `EvaluationService::presentTrail()` (pure) met les traces en forme ; `history()` les joint à chaque évaluation ;
- nouveau composant `src/View/components/evaluation_trail.php`, inclus par `evaluation_history.php`.

### 6.2 Faire ressortir ce qui est obligatoire, messages d'erreur plus clairs

Dans le formulaire de création et de modification :

- un encadré **« Avant d'enregistrer »** en tête rappelle les deux règles : champs obligatoires (date et heure de
  l'évaluation, puis médecin et mot de passe dans la fenêtre de validation) et « au moins un élément clinique » ;
- chaque champ obligatoire porte, en plus de l'astérisque rouge, un badge **« Obligatoire »** et un **liseré rouge**
  sur fond teinté tant qu'il est vide ; le liseré passe au vert une fois le champ rempli ;
- le titre de la section 01 porte le badge **« Contient un champ obligatoire »**, visible même section repliée ;
- même mise en évidence dans la fenêtre de validation et dans la fenêtre de suppression (médecin, mot de passe) ;
- récapitulatif des erreurs 422, en tête du formulaire, plus explicite : « L'évaluation n'a pas été enregistrée :
  n points à corriger », puis l'erreur générale (par exemple « évaluation vide ») et, pour chaque champ,
  **« section › champ : message »** (ex. « 01 Examen et évaluation › Date et heure de l'évaluation : La date et
  l'heure de l'évaluation sont obligatoires. »), avec un lien qui ouvre la section et place le curseur dans le
  champ.

Code : `components/field.php` ajoute la classe `form-row--required` aux champs obligatoires (sans effet visuel
ailleurs que dans les formulaires d'évaluation) ; `pages/evaluation/form.php` (encadré, badge de section,
`data-section-title`) ; `public/js/evaluation-form.js` (récapitulatif) ; `public/css/style.css`.

### 6.3 Tests

- `EvaluationServiceTest` : `presentTrail()` regroupe un enregistrement en une entrée, ordonne les champs, nomme
  l'auteur sans la mention « authentification factice », traduit les codes en libellés et la DER en kcal/j.
- `EvaluationUpdateTest` : la date est mise en évidence (`form-row--required`), badge de section et encadré
  présents ; après une modification, le dossier montre « Modification le … par Dr Karim Benali · 5 champs » et la
  ligne « Neurologique (liste) : A : éveillé (alert) → V : répond à la voix ».
- Vérifié aussi dans Firefox : encadré, badges et liserés du formulaire, panneau de suivi après une modification.

## 7. Choix de conception et points à faire valider

1. **Droits d'affichage (T3.3)** : l'application n'a pas encore de connexion des praticiens. Les boutons Modifier et
   Supprimer sont donc visibles de tous, avec la mention « Réservé aux médecins ». C'est l'action qui exige un
   médecin de la liste habilitée (RG5, authentification factice) et renvoie 403 sinon. Les soignants et les
   externes consultent en lecture seule. Quand une vraie connexion existera, il suffira de masquer les boutons
   selon le rôle.
2. **Concurrence optimiste sans colonne de version** : le modèle v2 n'en prévoit pas. L'empreinte des valeurs lues
   et la clause « valeurs inchangées » remplissent ce rôle sans modifier le schéma. Une colonne `version INT`
   serait plus simple à lire en SQL. **À valider par le responsable BDD** si vous préférez cette option.
3. **Séjour clos** : la modification et la suppression restent possibles, car la spécification n'exige qu'une
   évaluation active, et un compte-rendu de scanner peut arriver après la sortie. La création, elle, reste
   réservée à un séjour en cours (UC1). **À valider.**
4. **Système vidé lors d'une modification** : sa fiche est retirée logiquement (`removedAt`) et non vidée. La
   colonne `activeKey` permet de la ressaisir plus tard.
5. **Heure de l'évaluation modifiée** : les fiches suivent la nouvelle heure clinique. Seule la modification de la
   date est tracée, une seule fois, sur l'évaluation.
6. **Motif de suppression** : il est facultatif (la spécification ne le demande pas). Il est utile pour l'audit, par
   exemple « saisie dans le mauvais dossier ».
7. **Périmètre** : la modification et la suppression ne concernent que l'évaluation **classique**. Le bilan de
   déchocage aura ses propres écrans (UC7, UC8). Les routes refusent un bilan en 404.
8. **Renommages** :
   - `findByEpisodeOfCare` devient `findActiveByEpisodeOfCare` ;
   - `markRemoved` devient `softDelete` dans les deux DAO d'évaluation ;
   - les noms viennent du backlog. Aucun autre appelant que les tests, qui ont été mis à jour.

## 8. Fichiers

Créés :

- `public/js/evaluation-delete.js`
- `src/View/components/evaluation_trail.php` (suivi des modifications, retour PO)
- `tests/Http/EvaluationHistoryHttpTest.php`, `tests/Http/EvaluationUpdateTest.php`,
  `tests/Http/EvaluationSoftDeleteTest.php`, `tests/Http/EvaluationFixtures.php` (trait de données de test)
- `prompt3/compte-rendu-sprint2-uc3-uc4-uc5.md` (ce fichier)

Modifiés :

- `src/Dao/ClinicalImpressionDao.php`, `src/Dao/ClinicalObservationDao.php`, `src/Dao/AuditEventDao.php`,
  `src/Dao/ShockRoomAssessmentDao.php` (commentaire)
- `src/Service/EvaluationService.php`, `src/Service/EvaluationRejected.php` (code 409)
- `src/Controller/EvaluationController.php`, `src/Controller/EpisodeOfCareController.php`, `public/index.php`
- `src/View/components/evaluation_history.php`, `src/View/pages/evaluation/form.php`,
  `src/View/pages/episode/record.php`, `src/View/components/icon.php`, `src/View/components/field.php` (classe
  `form-row--required`)
- `public/js/evaluation-form.js`, `public/js/form.js`, `public/css/style.css`
- `tests/Dao/EvaluationDaoTest.php`, `tests/Service/EvaluationServiceTest.php`
- `docs/ARCHITECTURE.md` (routes, diagrammes des DAO, des services et des contrôleurs, nouvelle décision de
  conception), `docs/TESTS.md` (décompte, trois lignes de garanties), `README.md`, `docs/REPRISE.md`

## 9. Vérifications effectuées

Comme aux sprints précédents, je n'ai pas utilisé votre base locale. J'ai travaillé sur une instance MariaDB jetable
(port 33099, dossier scratch de la session), arrêtée à la fin.

| Vérification | Résultat |
| --- | --- |
| PHPUnit, tout (`aura` et `http`) sur la base de test | **OK (323 tests, 3 731 assertions)**, contre 300 avant |
| PHPUnit sans base | OK, 143 tests ignorés comme prévu |
| `php -l`, `node --check` sur les fichiers modifiés | aucune erreur |
| `composer cs` (PSR-12) | aucun avertissement dans les fichiers créés ou modifiés (le total du dépôt est le même qu'avant) |
| Parcours réel dans Firefox (headless, piloté par WebDriver BiDi) | suppression : fenêtre, envoi, carte retirée, compteur et message mis à jour, trace en base ; modification : DER enregistrée affichée, blocage sans changement, champs modifiés repérés, récapitulatif 422, bandeau 409 après une modification concurrente, enregistrement puis message « 2 champs mis à jour et tracés », badge « Modifiée » |

Les essais dans le navigateur ont fait apparaître deux défauts, corrigés depuis :

- le récapitulatif 422 restait affiché lors d'un conflit 409 ;
- l'aperçu de la DER affichait un nombre pour un facteur hors bornes.

## 10. À signaler

- **Dossiers de prompts** : `prompts/` et `prompt_tache2/` apparaissent supprimés dans git, et `prompt1/`,
  `prompt2/` et `prompt3/` ne sont pas suivis. Cela ressemble à un renommage de votre part. Je n'y ai pas touché.
  Pensez-y avant le commit. L'archive `transfer_….zip`, qui contient un mot de passe en clair, est toujours dans
  `prompt2/` ; il vaut mieux ne pas la versionner.
- Le dernier commit (« End of sprint 1 ») contient déjà le code de l'UC1 du sprint 2.
- Hors périmètre, pour la suite : UC2, UC6 complet, UC7 et UC8 (bilan de déchocage). La clause optimiste et la
  suppression logique sont prêtes à être réutilisées pour UC7 et UC8.

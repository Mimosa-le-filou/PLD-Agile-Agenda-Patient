<?php

declare(strict_types=1);

namespace Aura\Controller;

use Aura\Core\Csrf;
use Aura\Core\View;
use Aura\Domain\ClinicalObservation;
use Aura\Service\EvaluationRejected;
use Aura\Service\EvaluationService;

/**
 * Évaluations médicales classiques d'un séjour :
 *  - GET /evaluations/new?idEpisodeOfCare=… : formulaire par systèmes, bandeau patient collant (RG2) (UC1) ;
 *  - POST /evaluations/create?idEpisodeOfCare=… : enregistrement, envoyé en AJAX par form.js après la
 *    fenêtre d'authentification factice du médecin (evaluation-form.js) (UC1) ;
 *  - GET /evaluations/edit?id=… : même formulaire, pré-rempli, avec l'empreinte de version (UC4) ;
 *  - POST /evaluations/update?id=… : modification ; 409 si l'évaluation a changé depuis l'ouverture (UC4) ;
 *  - POST /evaluations/delete (champ id) : suppression logique depuis le dossier, sans DELETE SQL (UC5) ;
 *  - POST /evaluations/restore (champ id) : restauration d'une évaluation supprimée par erreur (retour PO) ;
 *  - POST /evaluations/notes/create (champ id) : observation complémentaire ajoutée après coup (retour PO).
 *
 * &restore=<trace> sur GET /evaluations/edit reprend l'ancienne valeur d'une modification (retour PO).
 *
 * Même fonctionnement que les prescriptions (CarePlanController) : jeton CSRF obligatoire (403 sinon),
 * validation serveur avant toute écriture, réponses JSON pour form.js — 422 {ok: false, errors: {champ:
 * message}} sans perdre la saisie, 200 {ok: true, redirect} après succès ; sans JavaScript, formulaire
 * réaffiché en 422 ou redirection 303 (POST → redirect → GET). Séjour inexistant ou clos : 404 (E1) ;
 * praticien non habilité : 403 (E2).
 */
final class EvaluationController
{
    private const FORM_VIEW = 'evaluation/form';
    /** form.js : envoi AJAX ; form-sections.js : sections repliables et compteurs ; evaluation-form.js : fenêtre
     *  d'authentification factice et accès aux sections. */
    private const FORM_SCRIPTS = ['/js/form.js', '/js/form-sections.js', '/js/evaluation-form.js'];

    /**
     * Champs de l'en-tête lus dans le POST (texte), en plus des fiches observations[…]. La dépense énergétique au
     * repos n'en fait pas partie : elle est calculée par EvaluationService.
     */
    private const HEADER_FIELDS = [
        'effectiveDateTime',
        'initiallyCompletedBy',
        'aggressionFactor',
        'researchProtocols',
        'description',
        'echocardiography',
        'ventilationMode',
        'summary',
        'paraclinicalProposal',
        'therapeuticProposal',
        'mgAnamnesis',
        'mgSummary1',
        'mgSummary2',
        'idPractitioner',
        // Modification (UC4) : empreinte des valeurs affichées (concurrence optimiste).
        'version',
    ];

    public function __construct(private EvaluationService $evaluationService)
    {
    }

    /** GET /evaluations/new?idEpisodeOfCare=… : formulaire vide (heure de l'évaluation : maintenant). */
    public function newForm(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null) {
            return;
        }

        $form = $this->evaluationService->form($idEpisodeOfCare);
        if ($form === null || !$form['isOpen']) {
            View::error(404, $form === null
                ? sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare)
                : 'Ce séjour est clos : on ne peut plus y ajouter d\'évaluation.');
            return;
        }

        $this->showForm($form, [], '');
    }

    /**
     * POST /evaluations/create?idEpisodeOfCare=… : champs de l'en-tête, observations[CATEGORIE][value|note|
     * interpretation], idPractitioner et password (authentification FACTICE), csrf. Succès : retour au dossier
     * du séjour, section « Évaluations et suivi », avec le message d'enregistrement.
     */
    public function create(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null || !$this->checkCsrf()) {
            return;
        }

        $input = self::readInput($_POST);
        try {
            $id = $this->evaluationService->createStandard($idEpisodeOfCare, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithErrors($idEpisodeOfCare, $e, $input);
            return;
        }

        $this->redirect(sprintf('/sejour?id=%d&evaluation=%s#titre-evaluations', $idEpisodeOfCare, $id));
    }

    /** GET /evaluations/edit?id=… : formulaire pré-rempli (UC4). 400 identifiant invalide, 404 inexistante. */
    public function editForm(): void
    {
        $id = self::requestedEvaluation($_GET['id'] ?? null);
        if ($id === null) {
            View::error(400, 'Identifiant d\'évaluation manquant ou invalide.');
            return;
        }
        $restore = self::requestedEvaluation($_GET['restore'] ?? null);
        $form = $this->evaluationService->editForm($id, $restore === null ? null : (int) $restore);
        if ($form === null) {
            View::error(404, sprintf(
                'Aucune évaluation classique active ne porte l\'identifiant « %s » : elle n\'existe pas ou a été '
                . 'supprimée.',
                $id
            ));
            return;
        }

        $this->showForm($form, [], '');
    }

    /**
     * POST /evaluations/update?id=… : mêmes champs que create(), plus « version ». Succès : retour au dossier,
     * évaluation dépliée, avec le nombre de champs modifiés. Refus : 403, 404, 409 (conflit, {conflict: true}),
     * 422.
     */
    public function update(): void
    {
        $id = self::requestedEvaluation($_GET['id'] ?? null);
        if ($id === null) {
            View::error(400, 'Identifiant d\'évaluation manquant ou invalide.');
            return;
        }
        if (!$this->checkCsrf()) {
            return;
        }

        $input = self::readInput($_POST);
        try {
            $result = $this->evaluationService->updateStandard($id, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithEditErrors($id, $e, $input);
            return;
        }

        $this->redirect(sprintf(
            '/sejour?id=%d&evaluation=%s&modifications=%d#evaluation-%s',
            $result['idEpisodeOfCare'],
            $id,
            $result['changes'],
            $id
        ));
    }

    /**
     * POST /evaluations/delete : id, idPractitioner et password (authentification factice), reason (facultatif),
     * csrf. Suppression logique (UC5) : JSON {ok: true, id, idEpisodeOfCare, message} pour
     * evaluation-delete.js, qui retire la carte de l'historique ; sans JavaScript, redirection 303 vers le
     * dossier avec le message. Refus : 403 jeton ou praticien, 404 évaluation inexistante ou déjà supprimée,
     * 422 médecin ou mot de passe manquant.
     */
    public function delete(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::requestedEvaluation($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithDeleteError(new EvaluationRejected(
                [EvaluationService::FORM_ERROR => 'Identifiant d\'évaluation manquant ou invalide.'],
                EvaluationRejected::NOT_FOUND
            ));
            return;
        }

        $input = [
            'idPractitioner' => self::text($_POST['idPractitioner'] ?? null),
            'password' => is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
            'reason' => self::text($_POST['reason'] ?? null),
        ];
        try {
            $result = $this->evaluationService->softDelete($id, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithDeleteError($e);
            return;
        }

        $message = sprintf(
            'Évaluation du %s supprimée de l\'historique. Elle reste conservée et tracée (RG10).',
            $result['effectiveDateTime']
        );
        if ($this->expectsJson()) {
            $this->respondJson(200, [
                'ok' => true,
                'id' => $id,
                'idEpisodeOfCare' => $result['idEpisodeOfCare'],
                'message' => $message,
            ]);
            return;
        }
        $destination = sprintf(
            '/sejour?id=%d&evaluationRemoved=%s#titre-evaluations',
            $result['idEpisodeOfCare'],
            $id
        );
        header('Location: ' . $destination, true, 303);
    }

    /**
     * POST /evaluations/restore : id, idPractitioner et password (authentification factice), csrf. Restaure une
     * évaluation (classique ou bilan de déchocage) supprimée par erreur (retour PO du 02/12/2026). Succès : retour
     * au dossier sur l'évaluation restaurée (JSON {ok, redirect} pour form.js, 303 sinon). Refus : 403, 404, 409
     * (un autre bilan de déchocage est actif), 422.
     */
    public function restore(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::requestedEvaluation($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithDeleteError(new EvaluationRejected(
                [EvaluationService::FORM_ERROR => 'Identifiant d\'évaluation manquant ou invalide.'],
                EvaluationRejected::NOT_FOUND
            ));
            return;
        }
        try {
            $result = $this->evaluationService->restore($id, [
                'idPractitioner' => self::text($_POST['idPractitioner'] ?? null),
                'password' => is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
            ]);
        } catch (EvaluationRejected $e) {
            $this->respondWithDeleteError($e);
            return;
        }

        $this->redirect(sprintf(
            '/sejour?id=%d&evaluation=%s&restored=1#evaluation-%s',
            $result['idEpisodeOfCare'],
            $id,
            $id
        ));
    }

    /**
     * POST /evaluations/notes/create : id (évaluation), kind, text, idPractitioner et password (authentification
     * factice), csrf. Observation complémentaire ajoutée après coup (retour d'analyses, réaction au traitement ;
     * retour PO du 02/12/2026). Succès : retour au dossier sur l'évaluation. Refus : 403, 404, 422.
     */
    public function addNote(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::requestedEvaluation($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithDeleteError(new EvaluationRejected(
                [EvaluationService::FORM_ERROR => 'Identifiant d\'évaluation manquant ou invalide.'],
                EvaluationRejected::NOT_FOUND
            ));
            return;
        }
        try {
            $result = $this->evaluationService->addNote($id, [
                'kind' => self::text($_POST['kind'] ?? null),
                'text' => self::text($_POST['text'] ?? null),
                'idPractitioner' => self::text($_POST['idPractitioner'] ?? null),
                'password' => is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
            ]);
        } catch (EvaluationRejected $e) {
            $this->respondWithDeleteError($e);
            return;
        }

        $this->redirect(sprintf(
            '/sejour?id=%d&evaluation=%s&note=%s#evaluation-%s',
            $result['idEpisodeOfCare'],
            $id,
            $result['id'],
            $id
        ));
    }

    /**
     * Saisie envoyée par le formulaire : seuls les champs attendus sont gardés, une valeur non textuelle compte
     * comme vide. Le mot de passe est lu tel quel (jamais réaffiché ni tracé).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function readInput(array $post): array
    {
        $input = [];
        foreach (self::HEADER_FIELDS as $field) {
            $input[$field] = self::text($post[$field] ?? null);
        }
        $posted = is_array($post['observations'] ?? null) ? $post['observations'] : [];
        $input['observations'] = [];
        foreach (ClinicalObservation::STANDARD_FORM as $category) {
            $values = is_array($posted[$category] ?? null) ? $posted[$category] : [];
            $input['observations'][$category] = [
                'value' => self::text($values['value'] ?? null),
                'note' => self::text($values['note'] ?? null),
                'interpretation' => self::text($values['interpretation'] ?? null),
            ];
        }
        $input['password'] = is_string($post['password'] ?? null) ? $post['password'] : '';

        return $input;
    }

    /**
     * Séjour demandé dans l'URL (?idEpisodeOfCare=…). Affiche l'erreur 400 et renvoie null s'il manque ou n'est
     * pas un entier positif.
     */
    private function requestedEpisodeOfCare(): ?int
    {
        $value = $_GET['idEpisodeOfCare'] ?? null;
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/', $value) !== 1) {
            View::error(400, 'Identifiant de séjour manquant ou invalide.');
            return null;
        }

        return (int) $value;
    }

    /** Identifiant d'évaluation (VARCHAR(20) numérique) ; null s'il manque ou est mal formé. */
    private static function requestedEvaluation(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,19}$/', $value) === 1 ? $value : null;
    }

    /**
     * Refus d'une modification : JSON pour form.js (409 avec conflict: true). Sans JavaScript : formulaire
     * réaffiché avec la saisie et le message (422 ou 409, en gardant la version envoyée pour ne pas masquer le
     * conflit), ou page d'erreur (403, 404).
     *
     * @param array<string, mixed> $input
     */
    private function respondWithEditErrors(string $id, EvaluationRejected $e, array $input): void
    {
        $conflict = $e->status === EvaluationRejected::CONFLICT;
        if ($this->expectsJson()) {
            $this->respondJson($e->status, ['ok' => false, 'conflict' => $conflict, 'errors' => $e->errors]);
            return;
        }
        $redisplay = $e->status === EvaluationRejected::INVALID || $conflict;
        $form = $redisplay ? $this->evaluationService->editForm($id) : null;
        if ($form === null) {
            View::error($e->status, $e->getMessage());
            return;
        }

        http_response_code($e->status);
        $input['password'] = '';
        $form['values'] = $input;
        $form['evaluation']['version'] = (string) ($input['version'] ?? '');
        $errors = $e->errors;
        $formError = $errors[EvaluationService::FORM_ERROR] ?? '';
        unset($errors[EvaluationService::FORM_ERROR]);
        $this->showForm($form + ['conflict' => $conflict], $errors, $formError);
    }

    /** Refus d'une suppression : JSON pour evaluation-delete.js ; sans JavaScript, page d'erreur. */
    private function respondWithDeleteError(EvaluationRejected $e): void
    {
        if ($this->expectsJson()) {
            $this->respondJson($e->status, ['ok' => false, 'errors' => $e->errors]);
            return;
        }
        View::error($e->status, $e->getMessage());
    }

    /** Jeton CSRF du formulaire (champ « csrf ») ; sinon 403 (JSON pour form.js) et false. */
    private function checkCsrf(): bool
    {
        if (Csrf::check(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null)) {
            return true;
        }
        $message = 'Session expirée : rechargez la page puis réessayez.';
        if ($this->expectsJson()) {
            $this->respondJson(403, ['ok' => false, 'errors' => [EvaluationService::FORM_ERROR => $message]]);
        } else {
            View::error(403, $message);
        }

        return false;
    }

    /**
     * Refus : JSON pour form.js (code du refus, erreurs par champ). Sans JavaScript : formulaire réaffiché en 422
     * avec la saisie et les messages, ou page d'erreur (403, 404).
     *
     * @param array<string, mixed> $input
     */
    private function respondWithErrors(int $idEpisodeOfCare, EvaluationRejected $e, array $input): void
    {
        if ($this->expectsJson()) {
            $this->respondJson($e->status, ['ok' => false, 'errors' => $e->errors]);
            return;
        }
        $form = $e->status === EvaluationRejected::INVALID ? $this->evaluationService->form($idEpisodeOfCare) : null;
        if ($form === null) {
            View::error($e->status, $e->getMessage());
            return;
        }

        http_response_code(422);
        $input['password'] = '';
        $form['values'] = $input;
        $errors = $e->errors;
        $formError = $errors[EvaluationService::FORM_ERROR] ?? '';
        unset($errors[EvaluationService::FORM_ERROR]);
        $this->showForm($form, $errors, $formError);
    }

    /**
     * @param array<string, mixed> $form vue-modèle de EvaluationService::form()
     * @param array<string, string> $errors
     */
    private function showForm(array $form, array $errors, string $formError): void
    {
        View::page(
            self::FORM_VIEW,
            $form + ['errors' => $errors, 'formError' => $formError, 'csrfToken' => Csrf::token()],
            sprintf(
                'AURA - %s - %s %s, séjour %s',
                ($form['evaluation'] ?? null) === null ? 'Nouvelle évaluation' : 'Modifier l\'évaluation',
                $form['banner']['lastName'],
                $form['banner']['firstName'],
                $form['banner']['episodeNumber']
            ),
            self::FORM_SCRIPTS
        );
    }

    /** Après un enregistrement : form.js suit « redirect » ; sans JavaScript, redirection 303. */
    private function redirect(string $destination): void
    {
        if ($this->expectsJson()) {
            $this->respondJson(200, ['ok' => true, 'redirect' => $destination]);
            return;
        }
        header('Location: ' . $destination, true, 303);
    }

    /** Valeur texte d'un champ, sans espaces autour ; chaîne vide si absente ou d'un autre type. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Requête AJAX (form.js) : en-tête Accept: application/json ou X-Requested-With. */
    private function expectsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';

        return str_contains($accept, 'application/json')
            || strcasecmp($requestedWith, 'XMLHttpRequest') === 0;
    }

    /** @param array<string, mixed> $body */
    private function respondJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
    }
}

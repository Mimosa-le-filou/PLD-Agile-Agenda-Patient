<?php

declare(strict_types=1);

namespace Aura\Controller;

use Aura\Core\Csrf;
use Aura\Core\View;
use Aura\Domain\ShockRoomAssessment;
use Aura\Service\EvaluationRejected;
use Aura\Service\ShockRoomService;

/**
 * Bilan spécialisé « Déchocage » d'un séjour (US-04) :
 *  - GET /evaluations/shock-room/new?idEpisodeOfCare=… : formulaire en 4 blocs repliables, bandeau patient
 *    collant (RG2). 400 identifiant invalide, 404 séjour inexistant ou clos, 409 bilan déjà actif sur le séjour
 *    (page qui mène au bilan existant) (UC2) ;
 *  - POST /evaluations/shock-room/create?idEpisodeOfCare=… : enregistrement, envoyé en AJAX par form.js après
 *    la fenêtre d'authentification factice du médecin (evaluation-form.js) (UC2) ;
 *  - GET /evaluations/shock-room/edit?id=… : même formulaire, pré-rempli, avec l'empreinte de version ;
 *    &restore=… reprend l'ancienne valeur d'une trace (« revenir à cette valeur », retour PO) (UC7) ;
 *  - POST /evaluations/shock-room/update?id=… : modification ; 409 si le bilan a changé depuis l'ouverture (UC7) ;
 *  - POST /evaluations/shock-room/delete (champ id) : suppression logique depuis le dossier, sans DELETE SQL ;
 *    libère la place d'un nouveau bilan (UC8).
 *
 * Même fonctionnement que l'évaluation classique (EvaluationController) : jeton CSRF obligatoire (403 sinon),
 * extraction de $_POST en liste blanche, réponses JSON pour form.js — 422 {ok: false, errors} sans perdre la
 * saisie, 409 {ok: false, conflict: true, errors} (bilan déjà actif à la création, modification concurrente à
 * la modification), 403 / 404, 200 {ok: true, redirect} après succès ; sans JavaScript, formulaire réaffiché
 * (422, 409) ou redirection 303.
 */
final class ShockRoomController
{
    private const FORM_VIEW = 'evaluation/shock-room-form';
    /** Mêmes scripts que l'évaluation classique : envoi AJAX, sections repliables, fenêtre de validation. */
    private const FORM_SCRIPTS = ['/js/form.js', '/js/form-sections.js', '/js/evaluation-form.js'];

    public function __construct(private ShockRoomService $shockRoomService)
    {
    }

    /** GET /evaluations/shock-room/new?idEpisodeOfCare=… : formulaire vide (heure d'arrivée : maintenant). */
    public function newForm(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null) {
            return;
        }

        $form = $this->shockRoomService->form($idEpisodeOfCare);
        if ($form === null || !$form['isOpen']) {
            View::error(404, $form === null
                ? sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare)
                : 'Ce séjour est clos : on ne peut plus y ajouter de bilan de déchocage.');
            return;
        }
        if ($form['existingShockRoom'] !== null) {
            View::error(409, ShockRoomService::CONFLICT_MESSAGE, [
                'href' => self::existingUrl($idEpisodeOfCare, $form['existingShockRoom']),
                'label' => 'Voir le bilan de déchocage existant',
            ]);
            return;
        }

        $this->showForm($form, [], '');
    }

    /**
     * POST /evaluations/shock-room/create?idEpisodeOfCare=… : champs de ShockRoomService::FIELDS, régions
     * lesions[…], idPractitioner et password (authentification FACTICE), csrf. Succès : retour au dossier du
     * séjour, section « Évaluations et suivi », bilan déplié, avec le message d'enregistrement.
     */
    public function create(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null || !$this->checkCsrf()) {
            return;
        }

        $input = self::readInput($_POST);
        try {
            $id = $this->shockRoomService->create($idEpisodeOfCare, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithErrors($idEpisodeOfCare, $e, $input);
            return;
        }

        $destination = sprintf('/sejour?id=%d&evaluation=%s#evaluation-%s', $idEpisodeOfCare, $id, $id);
        if ($this->expectsJson()) {
            $this->respondJson(200, ['ok' => true, 'redirect' => $destination]);
            return;
        }
        header('Location: ' . $destination, true, 303);
    }

    /**
     * GET /evaluations/shock-room/edit?id=… : formulaire pré-rempli (UC7). &restore=<trace> replace l'ancienne
     * valeur d'une modification tracée (retour PO). 400 identifiant invalide, 404 bilan inexistant ou supprimé.
     */
    public function editForm(): void
    {
        $id = self::requestedEvaluation($_GET['id'] ?? null);
        if ($id === null) {
            View::error(400, 'Identifiant de bilan manquant ou invalide.');
            return;
        }
        $restore = self::requestedEvaluation($_GET['restore'] ?? null);
        $form = $this->shockRoomService->editForm($id, $restore === null ? null : (int) $restore);
        if ($form === null) {
            View::error(404, sprintf(
                'Aucun bilan de déchocage actif ne porte l\'identifiant « %s » : il n\'existe pas ou a été '
                . 'supprimé.',
                $id
            ));
            return;
        }

        $this->showForm($form, [], '');
    }

    /**
     * POST /evaluations/shock-room/update?id=… : mêmes champs que create(), plus « version ». Succès : retour au
     * dossier, bilan déplié, avec le nombre de champs modifiés. Refus : 403, 404, 409 (conflit, {conflict:
     * true}), 422.
     */
    public function update(): void
    {
        $id = self::requestedEvaluation($_GET['id'] ?? null);
        if ($id === null) {
            View::error(400, 'Identifiant de bilan manquant ou invalide.');
            return;
        }
        if (!$this->checkCsrf()) {
            return;
        }

        $input = self::readInput($_POST);
        try {
            $result = $this->shockRoomService->update($id, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithEditErrors($id, $e, $input);
            return;
        }

        $destination = sprintf(
            '/sejour?id=%d&evaluation=%s&modifications=%d#evaluation-%s',
            $result['idEpisodeOfCare'],
            $id,
            $result['changes'],
            $id
        );
        if ($this->expectsJson()) {
            $this->respondJson(200, ['ok' => true, 'redirect' => $destination]);
            return;
        }
        header('Location: ' . $destination, true, 303);
    }

    /**
     * POST /evaluations/shock-room/delete : id, idPractitioner et password (authentification factice), reason
     * (facultatif), csrf. Suppression logique (UC8) : JSON {ok: true, id, idEpisodeOfCare, message} pour
     * evaluation-delete.js, qui retire la carte de l'historique ; sans JavaScript, redirection 303 vers le
     * dossier. Refus : 403 jeton ou praticien, 404 bilan inexistant ou déjà supprimé, 422 médecin ou mot de passe
     * manquant.
     */
    public function delete(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::requestedEvaluation($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithDeleteError(new EvaluationRejected(
                [ShockRoomService::FORM_ERROR => 'Identifiant de bilan manquant ou invalide.'],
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
            $result = $this->shockRoomService->softDelete($id, $input);
        } catch (EvaluationRejected $e) {
            $this->respondWithDeleteError($e);
            return;
        }

        $message = sprintf(
            'Bilan de déchocage du %s supprimé de l\'historique. Il reste conservé et tracé (RG10) ; un nouveau '
            . 'bilan peut être saisi.',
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
        header('Location: ' . sprintf(
            '/sejour?id=%d&evaluationRemoved=%s#titre-evaluations',
            $result['idEpisodeOfCare'],
            $id
        ), true, 303);
    }

    /**
     * Saisie envoyée par le formulaire : seuls les champs attendus sont gardés (ShockRoomService::FIELDS, une
     * entrée par région du bilan lésionnel, idPractitioner, version), une valeur non textuelle compte comme vide.
     * Le mot de passe est lu tel quel (jamais réaffiché ni tracé).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function readInput(array $post): array
    {
        $input = [];
        foreach ([...array_keys(ShockRoomService::FIELDS), 'idPractitioner', 'version'] as $field) {
            $input[$field] = self::text($post[$field] ?? null);
        }
        $posted = is_array($post[ShockRoomService::LESIONS] ?? null) ? $post[ShockRoomService::LESIONS] : [];
        $input[ShockRoomService::LESIONS] = [];
        foreach (array_keys(ShockRoomAssessment::LESION_REGIONS) as $region) {
            $input[ShockRoomService::LESIONS][$region] = self::text($posted[$region] ?? null);
        }
        $input['password'] = is_string($post['password'] ?? null) ? $post['password'] : '';

        return $input;
    }

    /** Dossier du séjour, sur le bilan de déchocage déplié. */
    private static function existingUrl(int $idEpisodeOfCare, string $id): string
    {
        return sprintf('/sejour?id=%d&evaluation=%s#evaluation-%s', $idEpisodeOfCare, $id, $id);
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
        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1 ? $value : null;
    }

    /**
     * Refus d'une modification (UC7) : JSON pour form.js (409 avec conflict: true). Sans JavaScript : formulaire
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
        $form = $redisplay ? $this->shockRoomService->editForm($id) : null;
        if ($form === null) {
            View::error($e->status, $e->getMessage());
            return;
        }

        http_response_code($e->status);
        $input['password'] = '';
        $form['values'] = $input;
        $form['evaluation']['version'] = (string) ($input['version'] ?? '');
        $errors = $e->errors;
        $formError = $errors[ShockRoomService::FORM_ERROR] ?? '';
        unset($errors[ShockRoomService::FORM_ERROR]);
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
            $this->respondJson(403, ['ok' => false, 'errors' => [ShockRoomService::FORM_ERROR => $message]]);
        } else {
            View::error(403, $message);
        }

        return false;
    }

    /**
     * Refus : JSON pour form.js (code du refus, erreurs par champ, conflict pour un 409). Sans JavaScript :
     * formulaire réaffiché en 422 avec la saisie et les messages, page 409 qui mène au bilan existant, ou page
     * d'erreur (403, 404).
     *
     * @param array<string, mixed> $input
     */
    private function respondWithErrors(int $idEpisodeOfCare, EvaluationRejected $e, array $input): void
    {
        $conflict = $e->status === EvaluationRejected::CONFLICT;
        if ($this->expectsJson()) {
            $body = ['ok' => false, 'errors' => $e->errors];
            if ($conflict) {
                $existing = $this->shockRoomService->form($idEpisodeOfCare)['existingShockRoom'] ?? null;
                $body += [
                    'conflict' => true,
                    'existing' => $existing === null ? null : self::existingUrl($idEpisodeOfCare, $existing),
                ];
            }
            $this->respondJson($e->status, $body);
            return;
        }
        $form = in_array($e->status, [EvaluationRejected::INVALID, EvaluationRejected::CONFLICT], true)
            ? $this->shockRoomService->form($idEpisodeOfCare)
            : null;
        if ($form === null) {
            View::error($e->status, $e->getMessage());
            return;
        }
        if ($conflict) {
            $existing = $form['existingShockRoom'];
            View::error(409, $e->getMessage(), $existing === null ? null : [
                'href' => self::existingUrl($idEpisodeOfCare, $existing),
                'label' => 'Voir le bilan de déchocage existant',
            ]);
            return;
        }

        http_response_code(422);
        $input['password'] = '';
        $form['values'] = $input;
        $errors = $e->errors;
        $formError = $errors[ShockRoomService::FORM_ERROR] ?? '';
        unset($errors[ShockRoomService::FORM_ERROR]);
        $this->showForm($form, $errors, $formError);
    }

    /**
     * @param array<string, mixed> $form vue-modèle de ShockRoomService::form()
     * @param array<string, string> $errors
     */
    private function showForm(array $form, array $errors, string $formError): void
    {
        View::page(
            self::FORM_VIEW,
            $form + ['errors' => $errors, 'formError' => $formError, 'csrfToken' => Csrf::token()],
            sprintf(
                'AURA - %s - %s %s, séjour %s',
                ($form['evaluation'] ?? null) === null
                    ? 'Nouveau bilan de déchocage'
                    : 'Modifier le bilan de déchocage',
                $form['banner']['lastName'],
                $form['banner']['firstName'],
                $form['banner']['episodeNumber']
            ),
            self::FORM_SCRIPTS
        );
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

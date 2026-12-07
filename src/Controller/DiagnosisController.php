<?php

declare(strict_types=1);

namespace Aura\Controller;

use Aura\Core\Csrf;
use Aura\Core\View;
use Aura\Service\DiagnosisService;
use Aura\Service\EvaluationRejected;

/**
 * Diagnostics du séjour (US-07), depuis le bloc « Diagnostics du séjour » du dossier :
 *  - POST /diagnoses/create?idEpisodeOfCare=… : pose un diagnostic (pathologie, statut initial, note, évaluation
 *    d'origine facultative) ;
 *  - POST /diagnoses/status : change le statut d'un diagnostic (champ id) ;
 *  - POST /diagnoses/delete : retire un diagnostic (suppression logique, champ id, motif facultatif) ;
 *  - GET /diagnoses/suggested-protocols?idEpisodeOfCare=… : protocoles de soins suggérés par les diagnostics actifs
 *    (JSON, lecture seule, pour le module de prescription).
 *
 * Même fonctionnement que les évaluations : jeton CSRF obligatoire sur les POST (403 sinon), authentification
 * factice d'un médecin habilité (403 sinon), extraction de $_POST en liste blanche ; réponses JSON pour form.js —
 * 422 {ok: false, errors}, 409 doublon, 404, 200 {ok: true, redirect} vers le dossier ; sans JavaScript, page
 * d'erreur ou redirection 303.
 */
final class DiagnosisController
{
    public function __construct(private DiagnosisService $diagnosisService)
    {
    }

    /** POST /diagnoses/create?idEpisodeOfCare=… : idPathology, status, note, idClinicalImpression, auth, csrf. */
    public function create(): void
    {
        $idEpisodeOfCare = self::id($_GET['idEpisodeOfCare'] ?? null);
        if ($idEpisodeOfCare === null) {
            $this->respondWithError(new EvaluationRejected(
                [DiagnosisService::FORM_ERROR => 'Identifiant de séjour manquant ou invalide.'],
                400
            ));
            return;
        }
        if (!$this->checkCsrf()) {
            return;
        }
        try {
            $id = $this->diagnosisService->create((int) $idEpisodeOfCare, self::readInput(
                ['idPathology', 'status', 'note', 'idClinicalImpression', 'idPractitioner']
            ));
        } catch (EvaluationRejected $e) {
            $this->respondWithError($e);
            return;
        }

        $this->redirect(sprintf('/sejour?id=%s&diagnostic=%s#diagnostic-%s', $idEpisodeOfCare, $id, $id));
    }

    /** POST /diagnoses/status : id, status, idPractitioner, password, csrf. */
    public function status(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::id($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithError(self::missing());
            return;
        }
        try {
            $result = $this->diagnosisService->changeStatus($id, self::readInput(['status', 'idPractitioner']));
        } catch (EvaluationRejected $e) {
            $this->respondWithError($e);
            return;
        }

        $this->redirect(sprintf(
            '/sejour?id=%d&diagnostic=%s&statut=%s#diagnostic-%s',
            $result['idEpisodeOfCare'],
            $id,
            $result['status'],
            $id
        ));
    }

    /** POST /diagnoses/delete : id, idPractitioner, password, reason (facultatif), csrf. */
    public function delete(): void
    {
        if (!$this->checkCsrf()) {
            return;
        }
        $id = self::id($_POST['id'] ?? null);
        if ($id === null) {
            $this->respondWithError(self::missing());
            return;
        }
        try {
            $result = $this->diagnosisService->softDelete($id, self::readInput(['idPractitioner', 'reason']));
        } catch (EvaluationRejected $e) {
            $this->respondWithError($e);
            return;
        }

        $this->redirect(sprintf(
            '/sejour?id=%d&diagnosticRetire=%s#titre-diagnostics',
            $result['idEpisodeOfCare'],
            $id
        ));
    }

    /**
     * GET /diagnoses/suggested-protocols?idEpisodeOfCare=… : {ok: true, protocols: [{idPlanDefinition, title,
     * pathology, status, statusLabel}]} ; 400 identifiant invalide.
     */
    public function suggestedProtocols(): void
    {
        $idEpisodeOfCare = self::id($_GET['idEpisodeOfCare'] ?? null);
        if ($idEpisodeOfCare === null) {
            $this->respondJson(400, ['ok' => false, 'errors' => [
                DiagnosisService::FORM_ERROR => 'Identifiant de séjour manquant ou invalide.',
            ]]);
            return;
        }

        $this->respondJson(200, [
            'ok' => true,
            'protocols' => $this->diagnosisService->getSuggestedPlanDefinitions($idEpisodeOfCare),
        ]);
    }

    /**
     * Champs texte attendus du POST (sans espaces autour, '' si absents ou d'un autre type) et mot de passe tel
     * quel (jamais réaffiché ni tracé).
     *
     * @param list<string> $fields
     * @return array<string, string>
     */
    private static function readInput(array $fields): array
    {
        $input = [];
        foreach ($fields as $field) {
            $input[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
        }
        $input['password'] = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        return $input;
    }

    /** Identifiant numérique (VARCHAR(20)) ; null s'il manque ou est mal formé. */
    private static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1 ? $value : null;
    }

    private static function missing(): EvaluationRejected
    {
        return new EvaluationRejected(
            [DiagnosisService::FORM_ERROR => 'Identifiant de diagnostic manquant ou invalide.'],
            EvaluationRejected::NOT_FOUND
        );
    }

    /** Jeton CSRF (champ « csrf ») ; sinon 403 et false. */
    private function checkCsrf(): bool
    {
        if (Csrf::check(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null)) {
            return true;
        }
        $this->respondWithError(new EvaluationRejected(
            [DiagnosisService::FORM_ERROR => 'Session expirée : rechargez la page puis réessayez.'],
            EvaluationRejected::FORBIDDEN
        ));

        return false;
    }

    /** Refus : JSON pour form.js (code et erreurs par champ) ; sans JavaScript, page d'erreur. */
    private function respondWithError(EvaluationRejected $e): void
    {
        if ($this->expectsJson()) {
            $this->respondJson($e->status, [
                'ok' => false,
                'conflict' => $e->status === EvaluationRejected::CONFLICT,
                'errors' => $e->errors,
            ]);
            return;
        }
        View::error($e->status, $e->getMessage());
    }

    /** Après une écriture : form.js suit « redirect » ; sans JavaScript, redirection 303. */
    private function redirect(string $destination): void
    {
        if ($this->expectsJson()) {
            $this->respondJson(200, ['ok' => true, 'redirect' => $destination]);
            return;
        }
        header('Location: ' . $destination, true, 303);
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

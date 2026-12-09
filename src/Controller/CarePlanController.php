<?php

declare(strict_types=1);

namespace Aura\Controller;

use Aura\Core\Csrf;
use Aura\Core\View;
use Aura\Service\CarePlanService;
use Aura\Service\DiagnosisService;
use Aura\Service\PlanDefinitionService;
use Aura\Service\PrescriptionRejected;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Prescriptions d'un séjour : liste, écran B3 « Nouvelles prescriptions » (saisie d'une
 * ordonnance) et validation d'une ordonnance par un médecin (RG5).
 *
 * Même fonctionnement que l'admission (PatientController) : validation serveur avant toute
 * écriture, réponse JSON pour form.js (AJAX) ; après un enregistrement, retour sur l'écran B3
 * avec un message (POST → redirect → GET).
 *
 * Les trois POST (enregistrer, valider, arrêter une ligne) exigent le jeton CSRF de la session (champ
 * « csrf », 403 sinon) : sans lui, une page tierce pourrait faire prescrire, valider ou arrêter à l'insu
 * du soignant. Ils demandent aussi l'authentification (FACTICE) du médecin : prescripteur à
 * l'enregistrement, validateur, médecin qui arrête la ligne.
 */
final class CarePlanController
{
    /** Clé d'erreur hors champ (ordonnance refusée) : affichée en tête du formulaire. */
    public const FORM_ERROR = 'form';

    private const LIST_VIEW = 'careplan/list';
    private const FORM_VIEW = 'careplan/form';
    /** form.js envoie les formulaires (AJAX) ; care-plan.js anime les listes et le panier de B3. */
    private const FORM_SCRIPTS = ['/js/form.js', '/js/care-plan.js'];

    /**
     * $diagnosisService (US-07) : protocoles de soins suggérés par les diagnostics actifs du séjour, proposés en
     * tête de l'écran B3 ; sans lui, l'encart n'est pas affiché.
     */
    public function __construct(
        private CarePlanService $carePlanService,
        private PlanDefinitionService $planDefinitionService,
        private ?DiagnosisService $diagnosisService = null
    ) {
    }

    /** GET /care-plans?idEpisodeOfCare=… : prescriptions du séjour, bandeau en tête (RG2). */
    public function list(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null) {
            return;
        }

        $page = $this->carePlanService->listing($idEpisodeOfCare);
        if ($page === null) {
            View::error(404, sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare));
            return;
        }

        View::page(self::LIST_VIEW, $page, $this->title('Prescriptions', $page));
    }

    /**
     * GET /care-plans/new?idEpisodeOfCare=… : écran B3. Après un enregistrement ou une validation,
     * l'URL porte aussi &saved=… ou &validated=… (numéro de l'ordonnance, pour le message).
     */
    public function newForm(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null) {
            return;
        }

        $form = $this->carePlanService->form(
            $idEpisodeOfCare,
            self::positiveInt($_GET['saved'] ?? null),
            self::positiveInt($_GET['validated'] ?? null)
        );
        if ($form === null) {
            View::error(404, sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare));
            return;
        }
        if (!$form['isOpen']) {
            View::error(400, 'Ce séjour est clos : on ne peut plus y ajouter de prescription.');
            return;
        }

        $this->showForm($form, '');
    }

    /**
     * POST /care-plans/create?idEpisodeOfCare=… : enregistre l'ordonnance et toutes ses lignes, et planifie
     * leurs soins. Refus : 422 avec les erreurs par champ, rien n'est écrit.
     */
    public function create(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null || !$this->checkCsrf()) {
            return;
        }

        $input = self::readInput($_POST);
        $errors = $this->carePlanService->checkInput($input);
        if ($errors !== []) {
            $this->respondWithErrors($idEpisodeOfCare, $errors);
            return;
        }

        try {
            $idCarePlan = $this->carePlanService->prescribe($idEpisodeOfCare, $input);
        } catch (PrescriptionRejected $e) {
            // Refus rattaché à un champ (allergie non confirmée…) : rien n'a été écrit.
            $this->respondWithErrors($idEpisodeOfCare, $e->errors);
            return;
        } catch (InvalidArgumentException $e) {
            // Refus métier (séjour clos, droits RG5…) : rien n'a été écrit.
            $this->respondWithErrors($idEpisodeOfCare, [self::FORM_ERROR => $e->getMessage()]);
            return;
        }

        $this->redirect(sprintf('/care-plans/new?idEpisodeOfCare=%d&saved=%d', $idEpisodeOfCare, $idCarePlan));
    }

    /**
     * POST /care-plans/validate?idEpisodeOfCare=… : un médecin valide une ordonnance (RG5).
     * Champs : idCarePlan, idValidator, password (authentification FACTICE), csrf.
     */
    public function validate(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null || !$this->checkCsrf()) {
            return;
        }

        $idCarePlan = self::positiveInt($_POST['idCarePlan'] ?? null);
        if ($idCarePlan === null) {
            $this->respondWithErrors($idEpisodeOfCare, [self::FORM_ERROR => 'Ordonnance manquante ou invalide.']);
            return;
        }

        try {
            $this->carePlanService->validateCarePlan(
                $idEpisodeOfCare,
                $idCarePlan,
                self::text($_POST['idValidator'] ?? null),
                // Pas de trim : le mot de passe est lu tel quel (seul « vide » est refusé).
                is_string($_POST['password'] ?? null) ? $_POST['password'] : ''
            );
        } catch (InvalidArgumentException $e) {
            $this->respondWithErrors($idEpisodeOfCare, [self::FORM_ERROR => $e->getMessage()]);
            return;
        }

        $this->redirect(sprintf(
            '/care-plans/new?idEpisodeOfCare=%d&validated=%d',
            $idEpisodeOfCare,
            $idCarePlan
        ));
    }

    /**
     * POST /care-plans/stop?idEpisodeOfCare=… : un médecin arrête une ligne depuis le dossier du
     * séjour, puis retour au dossier. Champs : idLine, isMedication (1 ou 0), idStoppedBy,
     * password (authentification FACTICE), csrf. Les soins encore prévus après l'arrêt sont annulés.
     * Refus : 422 (JSON {ok:false, errors: {form: message}} pour form.js, sinon page d'erreur).
     */
    public function stop(): void
    {
        $idEpisodeOfCare = $this->requestedEpisodeOfCare();
        if ($idEpisodeOfCare === null || !$this->checkCsrf()) {
            return;
        }

        $idLine = self::positiveInt($_POST['idLine'] ?? null);
        $kind = self::text($_POST['isMedication'] ?? null);
        try {
            if ($idLine === null || !in_array($kind, ['0', '1'], true)) {
                throw new InvalidArgumentException('Prescription manquante ou invalide.');
            }
            $this->carePlanService->stopLine(
                $idEpisodeOfCare,
                $kind === '1',
                $idLine,
                self::text($_POST['idStoppedBy'] ?? null),
                is_string($_POST['password'] ?? null) ? $_POST['password'] : ''
            );
        } catch (InvalidArgumentException $e) {
            // Erreur affichée dans le formulaire du dossier par form.js ; sans JavaScript, page d'erreur.
            if ($this->expectsJson()) {
                $this->respondJson(422, ['ok' => false, 'errors' => [self::FORM_ERROR => $e->getMessage()]]);
            } else {
                View::error(422, $e->getMessage());
            }
            return;
        }

        $this->redirect('/sejour?id=' . $idEpisodeOfCare);
    }

    /**
     * GET /care-plans/protocol-lines?idPlanDefinition=…&startDate=2026-10-20T08:00 : lignes d'un
     * protocole appliqué à cette date, en JSON, que care-plan.js ajoute au panier de l'écran B3.
     * Rien n'est enregistré : l'ordonnance passe ensuite par create(), comme une saisie à la main.
     */
    public function protocolLines(): void
    {
        $startText = self::text($_GET['startDate'] ?? null);
        $start = DateTimeImmutable::createFromFormat('!' . CarePlanService::INPUT_DATE_FORMAT, $startText);
        $idPlanDefinition = self::text($_GET['idPlanDefinition'] ?? null);

        try {
            if ($start === false || $start->format(CarePlanService::INPUT_DATE_FORMAT) !== $startText) {
                throw new InvalidArgumentException('La date de début est invalide.');
            }
            $lines = $this->planDefinitionService->linesToPrefill($idPlanDefinition, $start);
        } catch (InvalidArgumentException $e) {
            $this->respondJson(422, ['ok' => false, 'errors' => [self::FORM_ERROR => $e->getMessage()]]);
            return;
        }

        $this->respondJson(200, ['ok' => true, 'lines' => $lines]);
    }

    /**
     * Séjour demandé dans l'URL (?idEpisodeOfCare=…). Affiche l'erreur 400 et renvoie null
     * s'il manque ou n'est pas un entier positif.
     */
    private function requestedEpisodeOfCare(): ?int
    {
        $id = self::positiveInt($_GET['idEpisodeOfCare'] ?? null);
        if ($id === null) {
            View::error(400, 'Identifiant de séjour manquant ou invalide.');
        }

        return $id;
    }

    /**
     * Jeton CSRF du formulaire (champ « csrf ») ; sinon 403 (JSON pour form.js) et false.
     */
    private function checkCsrf(): bool
    {
        if (Csrf::check(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null)) {
            return true;
        }
        $message = 'Session expirée : rechargez la page puis réessayez.';
        if ($this->expectsJson()) {
            $this->respondJson(403, ['ok' => false, 'errors' => [self::FORM_ERROR => $message]]);
        } else {
            View::error(403, $message);
        }

        return false;
    }

    /** @param array<string, mixed> $form données de CarePlanService::form() */
    private function showForm(array $form, string $formError): void
    {
        View::page(
            self::FORM_VIEW,
            $form + [
                'formError' => $formError,
                'planDefinitions' => $this->planDefinitionService->activePlans(),
                // Encart « Protocoles de soins suggérés » (diagnostics provisoires ou confirmés du séjour).
                'suggestedProtocols' => $this->diagnosisService?->getSuggestedPlanDefinitions(
                    (string) ($form['idEpisodeOfCare'] ?? '')
                ),
                'csrfToken' => Csrf::token(),
            ],
            $this->title('Nouvelles prescriptions', $form),
            self::FORM_SCRIPTS
        );
    }

    /**
     * AJAX : erreurs en JSON pour form.js. Sinon (JavaScript désactivé) : écran B3 réaffiché
     * avec les messages en tête.
     *
     * @param array<string, string> $errors
     */
    private function respondWithErrors(int $idEpisodeOfCare, array $errors): void
    {
        if ($this->expectsJson()) {
            // Clé « errors » : c'est celle que lit public/js/form.js (partagé avec l'admission).
            $this->respondJson(422, ['ok' => false, 'errors' => $errors]);
            return;
        }

        $form = $this->carePlanService->form($idEpisodeOfCare);
        if ($form === null) {
            View::error(404, sprintf('Aucun séjour ne porte l\'identifiant « %d ».', $idEpisodeOfCare));
            return;
        }
        http_response_code(422);
        $this->showForm($form, implode(' ', $errors));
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

    /** @param array<string, mixed> $page données contenant le bandeau */
    private function title(string $subject, array $page): string
    {
        return sprintf(
            'AURA - %s - %s %s, séjour %s',
            $subject,
            $page['banner']['lastName'],
            $page['banner']['firstName'],
            $page['banner']['episodeNumber']
        );
    }

    /**
     * Ordonnance envoyée par l'écran B3 : mode, prescripteur, note, confirmation d'allergie et lignes
     * (lines[n][…], dans l'ordre du panier). Seuls les champs attendus sont gardés ; une valeur non
     * textuelle compte comme vide.
     *
     * @param array<string, mixed> $post
     * @return array{mode: string, idPrescriber: string, prescriberPassword: string, note: string,
     *               allergyOverride: string, lines: list<array<string, string>>}
     */
    private static function readInput(array $post): array
    {
        $lines = [];
        $postedLines = $post['lines'] ?? [];
        foreach (is_array($postedLines) ? $postedLines : [] as $postedLine) {
            $line = [];
            foreach (CarePlanService::LINE_FIELDS as $field) {
                $line[$field] = self::text(is_array($postedLine) ? ($postedLine[$field] ?? null) : null);
            }
            $lines[] = $line;
        }

        return [
            'mode' => self::text($post['mode'] ?? null),
            'idPrescriber' => self::text($post['idPrescriber'] ?? null),
            // Authentification FACTICE du médecin prescripteur (non vérifiée, jamais tracée ni réaffichée).
            'prescriberPassword' => is_string($post['prescriberPassword'] ?? null) ? $post['prescriberPassword'] : '',
            'note' => self::text($post['note'] ?? null),
            CarePlanService::ALLERGY_OVERRIDE => self::text($post[CarePlanService::ALLERGY_OVERRIDE] ?? null),
            'lines' => $lines,
        ];
    }

    /** Entier positif écrit en chiffres (« 12 »), sinon null. */
    private static function positiveInt(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1 ? (int) $value : null;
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

<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\ClinicalImpression;
use Aura\Domain\ClinicalImpressionNote;
use Aura\Domain\ClinicalObservation;
use Aura\Domain\ShockRoomAssessment;
use DateTimeImmutable;
use LogicException;
use PDO;

/**
 * Accès aux évaluations médicales d'un séjour (table ClinicalImpression, ressource HL7 ClinicalImpression). Une
 * évaluation est lue avec ses fiches de suivi actives (ClinicalObservationDao) et, pour une fiche de déchocage,
 * son bilan (ShockRoomAssessmentDao) ; elle est enregistrée avec eux dans une seule transaction.
 *
 * Seules les évaluations actives (removedAt IS NULL) sont lues ; retirer une évaluation (softDelete()) garde sa
 * ligne, ses fiches et son bilan (RG10) : aucune requête DELETE. La modification (update()) accepte l'état attendu
 * pour la concurrence optimiste (UC4).
 *
 * Ids VARCHAR(20) sans AUTO_INCREMENT, calculés par nextId() (MAX + 1, FOR UPDATE) dans la transaction d'écriture.
 */
class ClinicalImpressionDao
{
    private const SQL_DATE_FORMAT = 'Y-m-d H:i:s';

    private const COLUMNS = 'idClinicalImpression, idEpisodeOfCare, idPractitioner, kind, effectiveDateTime,
        description, aggressionFactor, restingEnergyExpenditure, researchProtocols, summary, paraclinicalProposal,
        therapeuticProposal, orientation, details, recordedAt, removedAt';

    private ClinicalObservationDao $observations;

    private ShockRoomAssessmentDao $shockRoomAssessments;

    private ClinicalImpressionNoteDao $notes;

    public function __construct(private PDO $pdo)
    {
        $this->observations = new ClinicalObservationDao($pdo);
        $this->shockRoomAssessments = new ShockRoomAssessmentDao($pdo);
        $this->notes = new ClinicalImpressionNoteDao($pdo);
    }

    /** Évaluation active avec ses fiches et son bilan, ou null si elle n'existe pas ou a été retirée. */
    public function findById(string $idClinicalImpression): ?ClinicalImpression
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpression
             WHERE idClinicalImpression = :id AND removedAt IS NULL'
        );
        $stmt->execute(['id' => $idClinicalImpression]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Évaluation active verrouillée jusqu'à la fin de la transaction en cours (SELECT … FOR UPDATE), avec ses
     * fiches : lecture de référence de la concurrence optimiste (UC4) et de la suppression logique (UC5). null si
     * elle n'existe pas ou a été retirée. À appeler dans une transaction (Transaction::run()).
     */
    public function findForUpdate(string $idClinicalImpression): ?ClinicalImpression
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpression
             WHERE idClinicalImpression = :id AND removedAt IS NULL
             FOR UPDATE'
        );
        $stmt->execute(['id' => $idClinicalImpression]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Historique d'un séjour (UC3) : évaluations actives (removedAt IS NULL), de la plus récente à la plus
     * ancienne (effectiveDateTime DESC), avec leurs fiches actives chargées en une seule requête
     * (ClinicalObservationDao::findByClinicalImpressions()) et leur bilan. Les évaluations des autres séjours du
     * patient sont exclues.
     *
     * @return ClinicalImpression[]
     */
    public function findActiveByEpisodeOfCare(int|string $idEpisodeOfCare): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpression
             WHERE idEpisodeOfCare = :idEpisodeOfCare AND removedAt IS NULL
             ORDER BY effectiveDateTime DESC, CAST(idClinicalImpression AS UNSIGNED) DESC'
        );
        $stmt->execute(['idEpisodeOfCare' => (string) $idEpisodeOfCare]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_map(static fn (array $r): string => (string) $r['idClinicalImpression'], $rows);
        $observations = $this->observations->findByClinicalImpressions($ids);
        // Bilans de déchocage (UC6) et observations complémentaires chargés eux aussi en une seule requête.
        $assessments = $this->shockRoomAssessments->findByClinicalImpressions($ids);
        $notes = $this->notes->findByClinicalImpressions($ids);

        return array_map(
            fn (array $r) => $this->map(
                $r,
                $observations[(string) $r['idClinicalImpression']] ?? [],
                $assessments,
                $notes[(string) $r['idClinicalImpression']] ?? []
            ),
            $rows
        );
    }

    /**
     * Évaluations supprimées logiquement d'un séjour (journal des suppressions, retour PO du 02/12/2026), de la
     * plus récemment supprimée à la plus ancienne, avec leur contenu au moment de la suppression : fiches retirées
     * avec elles (ClinicalObservationDao::findRemovedWithImpressions()) et bilan de déchocage. Lecture seule.
     *
     * @return ClinicalImpression[]
     */
    public function findRemovedByEpisodeOfCare(int|string $idEpisodeOfCare): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpression
             WHERE idEpisodeOfCare = :idEpisodeOfCare AND removedAt IS NOT NULL
             ORDER BY removedAt DESC, CAST(idClinicalImpression AS UNSIGNED) DESC'
        );
        $stmt->execute(['idEpisodeOfCare' => (string) $idEpisodeOfCare]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_map(static fn (array $r): string => (string) $r['idClinicalImpression'], $rows);
        $observations = $this->observations->findRemovedWithImpressions($ids);
        $assessments = $this->shockRoomAssessments->findByClinicalImpressions($ids, true);
        $notes = $this->notes->findByClinicalImpressions($ids);

        return array_map(
            fn (array $r) => $this->map(
                $r,
                $observations[(string) $r['idClinicalImpression']] ?? [],
                $assessments,
                $notes[(string) $r['idClinicalImpression']] ?? []
            ),
            $rows
        );
    }

    /**
     * Évaluation supprimée logiquement, verrouillée jusqu'à la fin de la transaction (SELECT … FOR UPDATE) :
     * lecture de référence de la restauration. null si elle n'existe pas ou est active. À appeler dans une
     * transaction.
     */
    public function findRemovedForUpdate(string $idClinicalImpression): ?ClinicalImpression
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpression
             WHERE idClinicalImpression = :id AND removedAt IS NOT NULL
             FOR UPDATE'
        );
        $stmt->execute(['id' => $idClinicalImpression]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $observations = $this->observations->findRemovedWithImpressions([$idClinicalImpression]);

        return $this->map(
            $row,
            $observations[$idClinicalImpression] ?? [],
            $this->shockRoomAssessments->findByClinicalImpressions([$idClinicalImpression], true)
        );
    }

    /**
     * Identifiant du bilan de déchocage actif du séjour (évaluation SHOCK_ROOM non retirée), ou null s'il n'y en a
     * pas : précondition de l'UC2 (au plus un bilan actif par séjour, contrainte uq_clinicalimpression_shockroom
     * sur la colonne générée shockRoomKey). Un bilan retiré (removedAt) libère la place.
     */
    public function findActiveShockRoomId(int|string $idEpisodeOfCare): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT idClinicalImpression FROM ClinicalImpression
             WHERE idEpisodeOfCare = :idEpisodeOfCare AND shockRoomKey = 1'
        );
        $stmt->execute(['idEpisodeOfCare' => (string) $idEpisodeOfCare]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    /**
     * Enregistre une évaluation avec ses fiches et son bilan de déchocage, et renvoie son identifiant. Tout est
     * écrit dans une transaction : si une fiche ou le bilan est refusé, rien n'est enregistré. L'heure de saisie
     * (recordedAt, RG10) est remplie par la base.
     *
     * @throws LogicException bilan de déchocage joint à une évaluation classique (STANDARD)
     * @throws \PDOException contrainte refusée (type inconnu, séjour ou praticien absent, fiche en double, second
     *                       bilan de déchocage actif sur le séjour…)
     */
    public function insert(ClinicalImpression $impression): string
    {
        if ($impression->getShockRoomAssessment() !== null && !$impression->isShockRoom()) {
            throw new LogicException('Un bilan de déchocage ne s\'enregistre qu\'avec une évaluation SHOCK_ROOM.');
        }

        return (new Transaction($this->pdo))->run(function () use ($impression): string {
            $id = (string) $this->nextId();
            $this->pdo->prepare(
                'INSERT INTO ClinicalImpression (idClinicalImpression, idEpisodeOfCare, idPractitioner, kind,
                                                 effectiveDateTime, description, aggressionFactor,
                                                 restingEnergyExpenditure, researchProtocols, summary,
                                                 paraclinicalProposal, therapeuticProposal, orientation, details)
                 VALUES (:id, :idEpisodeOfCare, :idPractitioner, :kind, :effectiveDateTime, :description,
                         :aggressionFactor, :restingEnergyExpenditure, :researchProtocols, :summary,
                         :paraclinicalProposal, :therapeuticProposal, :orientation, :details)'
            )->execute([
                'id' => $id,
                'idEpisodeOfCare' => (string) $impression->getIdEpisodeOfCare(),
                'idPractitioner' => $impression->getIdPractitioner(),
                'kind' => $impression->getKind(),
            ] + $this->editableValues($impression));

            foreach ($impression->getObservations() as $observation) {
                $this->observations->insert($observation, $id);
            }
            $assessment = $impression->getShockRoomAssessment();
            if ($assessment !== null) {
                $this->shockRoomAssessments->insert($assessment, $id);
            }

            return $id;
        });
    }

    /**
     * Met à jour l'en-tête d'une évaluation active : heure clinique, évaluation générale, DER, protocoles,
     * synthèse, propositions, orientation et compléments (details). Le séjour, le médecin et le type ne changent
     * pas ; les fiches et le bilan ont leurs propres méthodes (ClinicalObservationDao, ShockRoomAssessmentDao).
     * Renvoie false si l'évaluation n'existe pas ou a été retirée.
     *
     * Concurrence optimiste (UC4) : avec $expected (l'évaluation telle qu'affichée au médecin), l'UPDATE porte la
     * clause « colonnes modifiables encore égales à celles de $expected » ; si un autre praticien a modifié
     * l'en-tête entre-temps, rien n'est écrit et la méthode renvoie false.
     *
     * @throws LogicException si l'évaluation n'a pas d'identifiant
     */
    public function update(ClinicalImpression $impression, ?ClinicalImpression $expected = null): bool
    {
        $id = $impression->getIdClinicalImpression();
        if ($id === null) {
            throw new LogicException('ClinicalImpressionDao::update() requiert une évaluation enregistrée.');
        }

        $guard = $expected === null ? [] : $this->editableValues($expected);
        $stmt = $this->pdo->prepare(
            'UPDATE ClinicalImpression
             SET effectiveDateTime = :effectiveDateTime, description = :description,
                 aggressionFactor = :aggressionFactor, restingEnergyExpenditure = :restingEnergyExpenditure,
                 researchProtocols = :researchProtocols, summary = :summary,
                 paraclinicalProposal = :paraclinicalProposal, therapeuticProposal = :therapeuticProposal,
                 orientation = :orientation, details = :details
             WHERE idClinicalImpression = :id AND removedAt IS NULL' . self::sameValuesClause('old_', $guard)
        );
        $values = $this->editableValues($impression);
        $stmt->execute($values + ['id' => $id] + self::prefixed('old_', $guard));

        // MariaDB ne compte pas une ligne réécrite à l'identique : on vérifie alors qu'elle porte déjà les
        // nouvelles valeurs (sinon elle a été retirée ou modifiée entre-temps).
        return $stmt->rowCount() === 1 || $this->hasValues($id, $values);
    }

    /**
     * Suppression logique (UC5, RG10) : removedAt = maintenant (horloge de la base) sur l'évaluation et sur ses
     * fiches actives, dans une transaction ; aucune requête DELETE. L'évaluation, ses fiches et son bilan
     * disparaissent des lectures mais restent en base ; pour un bilan de déchocage, la colonne générée
     * shockRoomKey libère la place (un nouveau bilan peut être saisi). Renvoie false si l'évaluation n'existe
     * pas ou est déjà retirée (rien n'est écrit).
     */
    public function softDelete(string $idClinicalImpression): bool
    {
        return (new Transaction($this->pdo))->run(function () use ($idClinicalImpression): bool {
            $stmt = $this->pdo->prepare(
                'UPDATE ClinicalImpression SET removedAt = CURRENT_TIMESTAMP
                 WHERE idClinicalImpression = :id AND removedAt IS NULL'
            );
            $stmt->execute(['id' => $idClinicalImpression]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $this->observations->softDeleteByClinicalImpression($idClinicalImpression);

            return true;
        });
    }

    /**
     * Restaure une évaluation supprimée par erreur (retour PO du 02/12/2026 : « si erreur, pouvoir revenir en
     * arrière ») : removedAt = NULL sur l'évaluation et sur les fiches retirées avec elle, dans une transaction.
     * Les fiches retirées plus tôt (UC4) restent retirées. Renvoie false si l'évaluation n'existe pas ou est déjà
     * active (rien n'est écrit).
     *
     * @throws \PDOException 1062 si l'évaluation est un bilan de déchocage et qu'un autre bilan est actif sur le
     *                       séjour (uq_clinicalimpression_shockroom) : rien n'est écrit
     */
    public function restore(string $idClinicalImpression): bool
    {
        return (new Transaction($this->pdo))->run(function () use ($idClinicalImpression): bool {
            // Les fiches d'abord : leur repère est le removedAt de l'évaluation.
            $this->observations->restoreWithImpression($idClinicalImpression);
            $stmt = $this->pdo->prepare(
                'UPDATE ClinicalImpression SET removedAt = NULL
                 WHERE idClinicalImpression = :id AND removedAt IS NOT NULL'
            );
            $stmt->execute(['id' => $idClinicalImpression]);

            return $stmt->rowCount() === 1;
        });
    }

    /**
     * Modifie le bilan de déchocage d'une évaluation active avec concurrence optimiste (UC7,
     * ShockRoomAssessmentDao::update()) : false s'il a été retiré ou modifié depuis $expected.
     */
    public function updateShockRoomAssessment(ShockRoomAssessment $assessment, ShockRoomAssessment $expected): bool
    {
        return $this->shockRoomAssessments->update($assessment, $expected);
    }

    /**
     * Ajoute une observation complémentaire à une évaluation (ClinicalImpressionNoteDao::insert()) et renvoie son
     * identifiant. L'évaluation est la racine de l'agrégat.
     */
    public function insertNote(ClinicalImpressionNote $note): string
    {
        return $this->notes->insert($note);
    }

    /**
     * Ajoute une fiche à une évaluation existante (UC4 : système renseigné lors d'une modification). L'évaluation
     * est la racine de l'agrégat : le service passe par elle pour ses fiches (ClinicalObservationDao::insert()).
     */
    public function insertObservation(ClinicalObservation $observation, string $idClinicalImpression): string
    {
        return $this->observations->insert($observation, $idClinicalImpression);
    }

    /**
     * Modifie une fiche avec concurrence optimiste (ClinicalObservationDao::update()) : false si elle a été
     * retirée ou modifiée depuis $expected.
     */
    public function updateObservation(ClinicalObservation $observation, ClinicalObservation $expected): bool
    {
        return $this->observations->update($observation, $expected);
    }

    /**
     * Retire une fiche vidée lors d'une modification (ClinicalObservationDao::softDelete()) : false si elle a
     * été retirée ou modifiée depuis $expected.
     */
    public function softDeleteObservation(ClinicalObservation $expected): bool
    {
        $id = $expected->getIdClinicalObservation();

        return $id !== null && $this->observations->softDelete($id, $expected);
    }

    /**
     * Colonnes modifiables après la saisie (communes à insert() et update()).
     *
     * @return array<string, scalar|null>
     */
    private function editableValues(ClinicalImpression $impression): array
    {
        return [
            'effectiveDateTime' => $impression->getEffectiveDateTime()->format(self::SQL_DATE_FORMAT),
            'description' => $impression->getDescription(),
            'aggressionFactor' => $impression->getAggressionFactor(),
            'restingEnergyExpenditure' => $impression->getRestingEnergyExpenditure(),
            'researchProtocols' => $impression->getResearchProtocols(),
            'summary' => $impression->getSummary(),
            'paraclinicalProposal' => $impression->getParaclinicalProposal(),
            'therapeuticProposal' => $impression->getTherapeuticProposal(),
            'orientation' => $impression->getOrientation(),
            // Colonne JSON : NULL plutôt qu'un objet vide.
            'details' => $impression->getDetails() === []
                ? null
                : json_encode($impression->getDetails(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * L'évaluation active porte-t-elle exactement ces valeurs (colonnes de editableValues()) ?
     *
     * @param array<string, scalar|null> $values
     */
    private function hasValues(string $idClinicalImpression, array $values): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ClinicalImpression WHERE idClinicalImpression = :id AND removedAt IS NULL'
            . self::sameValuesClause('v_', $values)
        );
        $stmt->execute(['id' => $idClinicalImpression] + self::prefixed('v_', $values));

        return $stmt->fetchColumn() !== false;
    }

    /**
     * « AND colonne <=> :prefixe_colonne … » pour chaque colonne de $values (comparaison sûre vis-à-vis de NULL).
     * details est une colonne JSON : comparée par JSON_EQUALS (même document, quelle que soit sa mise en forme).
     * Les noms de colonnes viennent de editableValues(), jamais de la requête.
     *
     * @param array<string, scalar|null> $values colonnes => valeurs (non préfixées)
     */
    private static function sameValuesClause(string $prefix, array $values): string
    {
        $clause = '';
        foreach ($values as $column => $value) {
            if ($column === 'details') {
                $clause .= $value === null
                    ? sprintf(' AND (details IS NULL AND :%sdetails IS NULL)', $prefix)
                    : sprintf(' AND JSON_EQUALS(details, :%sdetails) = 1', $prefix);
                continue;
            }
            $clause .= sprintf(' AND %s <=> :%s%s', $column, $prefix, $column);
        }

        return $clause;
    }

    /**
     * @param array<string, scalar|null> $values
     * @return array<string, scalar|null>
     */
    private static function prefixed(string $prefix, array $values): array
    {
        $result = [];
        foreach ($values as $column => $value) {
            $result[$prefix . $column] = $value;
        }

        return $result;
    }

    /**
     * Plus grand identifiant + 1, table verrouillée (FOR UPDATE) jusqu'à la fin de la transaction.
     */
    private function nextId(): int
    {
        return (int) $this->pdo
            ->query('SELECT COALESCE(MAX(CAST(idClinicalImpression AS UNSIGNED)), 0) + 1
                     FROM ClinicalImpression FOR UPDATE')
            ->fetchColumn();
    }

    /**
     * Colonne JSON details vers tableau : seules les clés connues (ClinicalImpression::DETAIL_KEYS) à valeur texte
     * sont gardées ; NULL ou JSON inattendu donnent [].
     *
     * @return array<string, string>
     */
    private static function decodeDetails(?string $json): array
    {
        $decoded = $json === null ? null : json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_filter(
            array_intersect_key($decoded, ClinicalImpression::DETAIL_KEYS),
            static fn (mixed $value): bool => is_string($value)
        );
    }

    /**
     * @param array<string, ?string> $r ligne aux colonnes de COLUMNS
     * @param ClinicalObservation[]|null $observations fiches déjà chargées (historique) ; null : lues ici
     * @param array<string, ShockRoomAssessment>|null $assessments bilans déjà chargés (historique),
     *        par évaluation ; null : lu ici
     * @param ClinicalImpressionNote[]|null $notes observations complémentaires déjà chargées ; null : lues ici
     */
    private function map(
        array $r,
        ?array $observations = null,
        ?array $assessments = null,
        ?array $notes = null
    ): ClinicalImpression {
        $id = (string) $r['idClinicalImpression'];

        return new ClinicalImpression(
            idClinicalImpression: $id,
            idEpisodeOfCare: (int) $r['idEpisodeOfCare'],
            idPractitioner: (string) $r['idPractitioner'],
            kind: (string) $r['kind'],
            effectiveDateTime: new DateTimeImmutable((string) $r['effectiveDateTime']),
            description: $r['description'],
            aggressionFactor: $r['aggressionFactor'] !== null ? (float) $r['aggressionFactor'] : null,
            restingEnergyExpenditure: $r['restingEnergyExpenditure'] !== null
                ? (int) $r['restingEnergyExpenditure']
                : null,
            researchProtocols: $r['researchProtocols'],
            summary: $r['summary'],
            paraclinicalProposal: $r['paraclinicalProposal'],
            therapeuticProposal: $r['therapeuticProposal'],
            orientation: $r['orientation'],
            details: self::decodeDetails($r['details']),
            recordedAt: new DateTimeImmutable((string) $r['recordedAt']),
            removedAt: $r['removedAt'] !== null ? new DateTimeImmutable($r['removedAt']) : null,
            observations: $observations ?? $this->observations->findByClinicalImpression($id),
            shockRoomAssessment: match (true) {
                $r['kind'] !== ClinicalImpression::KIND_SHOCK_ROOM => null,
                $assessments !== null => $assessments[$id] ?? null,
                default => $this->shockRoomAssessments->findByClinicalImpression($id),
            },
            notes: $notes ?? ($this->notes->findByClinicalImpressions([$id])[$id] ?? [])
        );
    }
}

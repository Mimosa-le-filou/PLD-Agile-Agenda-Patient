<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\ShockRoomAssessment;
use LogicException;
use PDO;

/**
 * Accès aux bilans de déchocage (table ShockRoomAssessment, figure 3 du cahier des charges, modèle v2) : au plus
 * un par
 * évaluation de type ClinicalImpression::KIND_SHOCK_ROOM (contrainte uq_shockroom_impression). Pas de suppression
 * propre : le bilan suit son évaluation (ClinicalImpressionDao::softDelete()), et n'est lu que si celle-ci est
 * active.
 *
 * Ids VARCHAR(20) sans AUTO_INCREMENT, calculés par nextId() (MAX + 1, FOR UPDATE) dans la transaction d'écriture.
 */
class ShockRoomAssessmentDao
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Bilan d'une évaluation active, ou null (évaluation classique, retirée, ou bilan pas encore saisi). */
    public function findByClinicalImpression(string $idClinicalImpression): ?ShockRoomAssessment
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::columns() . ' FROM ShockRoomAssessment
             WHERE idClinicalImpression = :id
               AND idClinicalImpression IN (
                   SELECT idClinicalImpression FROM ClinicalImpression WHERE removedAt IS NULL
               )'
        );
        $stmt->execute(['id' => $idClinicalImpression]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Bilans de plusieurs évaluations actives en une seule requête (historique du séjour, UC3 / UC6) :
     * idClinicalImpression => bilan. Les évaluations sans bilan, classiques ou retirées sont absentes du résultat.
     *
     * Avec $includeRemoved, les bilans des évaluations supprimées logiquement sont lus aussi (journal des
     * évaluations supprimées, retour PO du 02/12/2026) : le bilan n'a pas de removedAt, il suit son évaluation.
     *
     * @param list<string> $idClinicalImpressions
     * @return array<string, ShockRoomAssessment>
     */
    public function findByClinicalImpressions(array $idClinicalImpressions, bool $includeRemoved = false): array
    {
        if ($idClinicalImpressions === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($idClinicalImpressions), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::columns() . ' FROM ShockRoomAssessment
             WHERE idClinicalImpression IN (' . $placeholders . ')'
            . ($includeRemoved ? '' : '
               AND idClinicalImpression IN (
                   SELECT idClinicalImpression FROM ClinicalImpression WHERE removedAt IS NULL
               )')
        );
        $stmt->execute(array_values(array_map('strval', $idClinicalImpressions)));
        $assessments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assessments[(string) $row['idClinicalImpression']] = $this->map($row);
        }

        return $assessments;
    }

    /**
     * Enregistre le bilan et renvoie son identifiant. $idClinicalImpression remplace celui du bilan : c'est ainsi
     * que ClinicalImpressionDao::insert() rattache un bilan construit avant l'évaluation.
     *
     * L'évaluation doit exister, être active et de type SHOCK_ROOM : la condition est dans l'INSERT … SELECT
     * lui-même, si bien qu'aucune ligne n'est écrite sinon.
     *
     * @throws LogicException évaluation non désignée, absente, retirée ou classique (STANDARD)
     * @throws \PDOException contrainte refusée (bilan déjà saisi, Glasgow ou IGS II hors bornes) : rien n'est écrit
     */
    public function insert(ShockRoomAssessment $a, ?string $idClinicalImpression = null): string
    {
        $idImpression = $idClinicalImpression ?? $a->getIdClinicalImpression();
        if ($idImpression === '') {
            throw new LogicException('ShockRoomAssessmentDao::insert() requiert l\'identifiant de l\'évaluation.');
        }

        return (new Transaction($this->pdo))->run(function () use ($a, $idImpression): string {
            $id = (string) $this->nextId();
            $fields = array_keys(ShockRoomAssessment::FIELDS);
            $stmt = $this->pdo->prepare(
                'INSERT INTO ShockRoomAssessment (idShockRoomAssessment, idClinicalImpression, '
                . implode(', ', $fields) . ')
                 SELECT :id, c.idClinicalImpression, :' . implode(', :', $fields) . '
                 FROM ClinicalImpression c
                 WHERE c.idClinicalImpression = :idClinicalImpression
                   AND c.kind = \'SHOCK_ROOM\' AND c.removedAt IS NULL'
            );
            $stmt->execute(['id' => $id, 'idClinicalImpression' => $idImpression] + $this->values($a));
            if ($stmt->rowCount() !== 1) {
                throw new LogicException(
                    "Bilan de déchocage refusé : l'évaluation $idImpression est absente, retirée ou n'est pas "
                    . 'une fiche de déchocage.'
                );
            }

            return $id;
        });
    }

    /**
     * Met à jour tous les champs cliniques d'un bilan dont l'évaluation est active. Renvoie false si le bilan
     * n'existe pas ou si son évaluation a été retirée.
     *
     * Concurrence optimiste (UC7) : avec $expected (le bilan tel qu'affiché au médecin), l'UPDATE porte la clause
     * « champs cliniques encore égaux à ceux de $expected » (<=> pour NULL, JSON_EQUALS pour le bilan lésionnel) ;
     * si un autre praticien a modifié le bilan entre-temps, rien n'est écrit et la méthode renvoie false.
     *
     * @throws LogicException si le bilan n'a pas d'identifiant
     */
    public function update(ShockRoomAssessment $a, ?ShockRoomAssessment $expected = null): bool
    {
        $id = $a->getIdShockRoomAssessment();
        if ($id === null) {
            throw new LogicException('ShockRoomAssessmentDao::update() requiert un bilan enregistré (id non nul).');
        }

        $assignments = array_map(
            static fn (string $field): string => "$field = :$field",
            array_keys(ShockRoomAssessment::FIELDS)
        );
        $guard = $expected === null ? [] : $this->values($expected);
        $stmt = $this->pdo->prepare(
            'UPDATE ShockRoomAssessment SET ' . implode(', ', $assignments) . '
             WHERE idShockRoomAssessment = :id
               AND idClinicalImpression IN (
                   SELECT idClinicalImpression FROM ClinicalImpression WHERE removedAt IS NULL
               )' . self::sameValuesClause('old_', $guard)
        );
        $values = $this->values($a);
        $stmt->execute(['id' => $id] + $values + self::prefixed('old_', $guard));

        // MariaDB ne compte pas une ligne réécrite à l'identique : on vérifie alors qu'elle porte déjà les
        // nouvelles valeurs (sinon le bilan a été retiré ou modifié entre-temps).
        return $stmt->rowCount() === 1 || $this->hasValues($id, $values);
    }

    /**
     * Le bilan existe, son évaluation est active et il porte exactement ces valeurs.
     *
     * @param array<string, scalar|null> $values colonnes de values()
     */
    private function hasValues(string $idShockRoomAssessment, array $values): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ShockRoomAssessment
             WHERE idShockRoomAssessment = :id
               AND idClinicalImpression IN (
                   SELECT idClinicalImpression FROM ClinicalImpression WHERE removedAt IS NULL
               )' . self::sameValuesClause('v_', $values)
        );
        $stmt->execute(['id' => $idShockRoomAssessment] + self::prefixed('v_', $values));

        return $stmt->fetchColumn() !== false;
    }

    /**
     * « AND colonne <=> :prefixe_colonne … » pour chaque colonne de $values (comparaison sûre vis-à-vis de
     * NULL) ; le bilan lésionnel (JSON) est comparé par JSON_EQUALS. Les noms viennent de
     * ShockRoomAssessment::FIELDS, jamais de la requête.
     *
     * @param array<string, scalar|null> $values colonnes => valeurs (non préfixées)
     */
    private static function sameValuesClause(string $prefix, array $values): string
    {
        $clause = '';
        foreach ($values as $column => $value) {
            if (ShockRoomAssessment::FIELDS[$column] === 'array') {
                $clause .= $value === null
                    ? sprintf(' AND %s IS NULL', $column)
                    : sprintf(' AND JSON_EQUALS(%s, :%s%s) = 1', $column, $prefix, $column);
                continue;
            }
            $clause .= sprintf(' AND %s <=> :%s%s', $column, $prefix, $column);
        }

        return $clause;
    }

    /**
     * Paramètres préfixés ; une colonne JSON vide (NULL) n'a pas de paramètre (« IS NULL » dans la clause).
     *
     * @param array<string, scalar|null> $values
     * @return array<string, scalar|null>
     */
    private static function prefixed(string $prefix, array $values): array
    {
        $result = [];
        foreach ($values as $column => $value) {
            if (ShockRoomAssessment::FIELDS[$column] === 'array' && $value === null) {
                continue;
            }
            $result[$prefix . $column] = $value;
        }

        return $result;
    }

    /**
     * Valeurs des champs cliniques, une par colonne de ShockRoomAssessment::FIELDS (accesseur get…() du même
     * nom) ; le bilan lésionnel (array) est écrit en JSON, NULL s'il est vide.
     *
     * @return array<string, scalar|null>
     */
    private function values(ShockRoomAssessment $a): array
    {
        $values = [];
        foreach (ShockRoomAssessment::FIELDS as $field => $type) {
            $value = $a->{'get' . ucfirst($field)}();
            if ($type === 'array') {
                $value = $value === [] ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $values[$field] = $value;
        }

        return $values;
    }

    /** Colonnes lues : identifiants puis champs cliniques (noms tirés d'une constante, jamais de la requête). */
    private static function columns(): string
    {
        return 'idShockRoomAssessment, idClinicalImpression, ' . implode(', ', array_keys(ShockRoomAssessment::FIELDS));
    }

    /**
     * Plus grand identifiant + 1, table verrouillée (FOR UPDATE) jusqu'à la fin de la transaction.
     */
    private function nextId(): int
    {
        return (int) $this->pdo
            ->query('SELECT COALESCE(MAX(CAST(idShockRoomAssessment AS UNSIGNED)), 0) + 1
                     FROM ShockRoomAssessment FOR UPDATE')
            ->fetchColumn();
    }

    /** @param array<string, ?string> $r ligne aux colonnes de columns() */
    private function map(array $r): ShockRoomAssessment
    {
        $arguments = [];
        foreach (ShockRoomAssessment::FIELDS as $field => $type) {
            $value = $r[$field];
            $arguments[$field] = match (true) {
                $type === 'array' => is_array($decoded = json_decode((string) $value, true)) ? $decoded : [],
                $value === null => null,
                $type === 'int' => (int) $value,
                $type === 'float' => (float) $value,
                default => $value,
            };
        }

        return new ShockRoomAssessment(
            (string) $r['idShockRoomAssessment'],
            (string) $r['idClinicalImpression'],
            ...$arguments
        );
    }
}

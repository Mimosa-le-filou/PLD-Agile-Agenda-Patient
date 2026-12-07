<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\ClinicalObservation;
use DateTimeImmutable;
use LogicException;
use PDO;

/**
 * Accès aux fiches de suivi d'une évaluation (table ClinicalObservation, ressource HL7 Observation) : une fiche
 * par système physiologique (sédation, neurologique, cardiovasculaire…). Classes et colonnes portent les mêmes
 * noms : rien n'est traduit ici.
 *
 * Seules les fiches actives (removedAt IS NULL) sont lues ; retirer une fiche (softDelete()) garde sa ligne
 * (RG10) et libère la place de son système (colonne générée activeKey de uq_clinicalobservation_category). Aucune
 * requête DELETE. Modification et retrait acceptent la fiche attendue (concurrence optimiste, UC4).
 *
 * Ids VARCHAR(20) sans AUTO_INCREMENT, calculés par nextId() (MAX + 1, FOR UPDATE) dans la transaction d'écriture.
 */
class ClinicalObservationDao
{
    private const SQL_DATE_FORMAT = 'Y-m-d H:i:s';

    private const COLUMNS = 'idClinicalObservation, idClinicalImpression, category, valueCodeableConcept, note,
        interpretation, effectiveDateTime, removedAt';

    public function __construct(private PDO $pdo)
    {
    }

    /** Fiche active, ou null si elle n'existe pas ou a été retirée. */
    public function findById(string $idClinicalObservation): ?ClinicalObservation
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalObservation
             WHERE idClinicalObservation = :id AND removedAt IS NULL'
        );
        $stmt->execute(['id' => $idClinicalObservation]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Fiches actives d'une évaluation, dans l'ordre des systèmes de l'écran.
     *
     * @return ClinicalObservation[]
     */
    public function findByClinicalImpression(string $idClinicalImpression): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalObservation
             WHERE idClinicalImpression = :id AND removedAt IS NULL
             ORDER BY ' . self::categoryOrder() . ', CAST(idClinicalObservation AS UNSIGNED)'
        );
        $stmt->execute(['id' => $idClinicalImpression]);

        return array_map(fn(array $r) => $this->map($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Fiches actives de plusieurs évaluations en une seule requête (historique du dossier, UC3), groupées par
     * évaluation et dans l'ordre des systèmes de l'écran. Une évaluation sans fiche a une liste vide.
     *
     * @param list<string> $idClinicalImpressions
     * @return array<string, ClinicalObservation[]> idClinicalImpression => fiches
     */
    public function findByClinicalImpressions(array $idClinicalImpressions): array
    {
        $grouped = array_fill_keys(array_map('strval', $idClinicalImpressions), []);
        if ($grouped === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($grouped), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalObservation
             WHERE idClinicalImpression IN (' . $placeholders . ') AND removedAt IS NULL
             ORDER BY ' . self::categoryOrder() . ', CAST(idClinicalObservation AS UNSIGNED)'
        );
        $stmt->execute(array_keys($grouped));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $grouped[(string) $r['idClinicalImpression']][] = $this->map($r);
        }

        return $grouped;
    }

    /**
     * Fiches retirées AVEC leur évaluation (removedAt de la fiche au moins égal à celui de l'évaluation), pour
     * des évaluations supprimées logiquement : contenu de l'évaluation au moment de sa suppression (journal des
     * évaluations supprimées, retour PO du 02/12/2026). Les fiches retirées plus tôt, lors d'une modification
     * (UC4), n'en font pas partie. Groupées par évaluation, dans l'ordre des systèmes de l'écran.
     *
     * @param list<string> $idClinicalImpressions
     * @return array<string, ClinicalObservation[]> idClinicalImpression => fiches
     */
    public function findRemovedWithImpressions(array $idClinicalImpressions): array
    {
        $grouped = array_fill_keys(array_map('strval', $idClinicalImpressions), []);
        if ($grouped === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($grouped), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT o.idClinicalObservation, o.idClinicalImpression, o.category, o.valueCodeableConcept, o.note,
                    o.interpretation, o.effectiveDateTime, o.removedAt
             FROM ClinicalObservation o
             JOIN ClinicalImpression c ON c.idClinicalImpression = o.idClinicalImpression
             WHERE o.idClinicalImpression IN (' . $placeholders . ')
               AND c.removedAt IS NOT NULL AND o.removedAt >= c.removedAt
             ORDER BY ' . self::categoryOrder('o.') . ', CAST(o.idClinicalObservation AS UNSIGNED)'
        );
        $stmt->execute(array_keys($grouped));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $grouped[(string) $r['idClinicalImpression']][] = $this->map($r);
        }

        return $grouped;
    }

    /**
     * Rétablit les fiches retirées avec leur évaluation supprimée (restauration, retour PO du 02/12/2026) : à
     * appeler AVANT de rétablir l'évaluation, dont le removedAt sert de repère. Les fiches retirées plus tôt (UC4)
     * restent retirées. Renvoie le nombre de fiches rétablies.
     */
    public function restoreWithImpression(string $idClinicalImpression): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ClinicalObservation o
             JOIN ClinicalImpression c ON c.idClinicalImpression = o.idClinicalImpression
             SET o.removedAt = NULL
             WHERE o.idClinicalImpression = :id AND c.removedAt IS NOT NULL AND o.removedAt >= c.removedAt'
        );
        $stmt->execute(['id' => $idClinicalImpression]);

        return $stmt->rowCount();
    }

    /**
     * Enregistre une fiche et renvoie son identifiant. $idClinicalImpression remplace celui de la fiche : c'est
     * ainsi que ClinicalImpressionDao::insert() rattache les fiches construites avant l'évaluation.
     *
     * @throws LogicException si aucune évaluation n'est désignée
     * @throws \PDOException contrainte refusée (système inconnu, système déjà renseigné, évaluation
     *                       absente) : rien n'est enregistré
     */
    public function insert(ClinicalObservation $observation, ?string $idClinicalImpression = null): string
    {
        $idImpression = $idClinicalImpression ?? $observation->getIdClinicalImpression();
        if ($idImpression === '') {
            throw new LogicException('ClinicalObservationDao::insert() requiert l\'identifiant de l\'évaluation.');
        }

        return (new Transaction($this->pdo))->run(function () use ($observation, $idImpression): string {
            $id = (string) $this->nextId();
            $this->pdo->prepare(
                'INSERT INTO ClinicalObservation (idClinicalObservation, idClinicalImpression, category,
                                                  valueCodeableConcept, note, interpretation,
                                                  effectiveDateTime)
                 VALUES (:id, :idClinicalImpression, :category, :valueCodeableConcept, :note, :interpretation,
                         :effectiveDateTime)'
            )->execute([
                'id' => $id,
                'idClinicalImpression' => $idImpression,
                'category' => $observation->getCategory(),
                'valueCodeableConcept' => $observation->getValueCodeableConcept(),
                'note' => $observation->getNote(),
                'interpretation' => $observation->getInterpretation(),
                'effectiveDateTime' => $observation->getEffectiveDateTime()->format(self::SQL_DATE_FORMAT),
            ]);

            return $id;
        });
    }

    /**
     * Met à jour le contenu d'une fiche active (liste, note, interprétation, heure de l'observation). Le système et
     * l'évaluation ne changent pas. Renvoie false si la fiche n'existe pas ou a été retirée.
     *
     * Concurrence optimiste (UC4) : avec $expected (la fiche telle qu'affichée au médecin), la requête n'écrit
     * que si la liste, la note et l'interprétation en base sont encore celles de $expected ; sinon elle renvoie
     * false, rien n'est écrit (un autre praticien a modifié la fiche entre-temps).
     *
     * @throws LogicException si la fiche n'a pas d'identifiant
     */
    public function update(ClinicalObservation $observation, ?ClinicalObservation $expected = null): bool
    {
        $id = $observation->getIdClinicalObservation();
        if ($id === null) {
            throw new LogicException('ClinicalObservationDao::update() requiert une fiche enregistrée (id non nul).');
        }

        $guard = $expected === null ? [] : self::prefixed('old_', self::contentValues($expected));
        $stmt = $this->pdo->prepare(
            'UPDATE ClinicalObservation
             SET valueCodeableConcept = :valueCodeableConcept, note = :note, interpretation = :interpretation,
                 effectiveDateTime = :effectiveDateTime
             WHERE idClinicalObservation = :id AND removedAt IS NULL' . self::guardClause('old_', $guard)
        );
        $values = self::contentValues($observation) + [
            'effectiveDateTime' => $observation->getEffectiveDateTime()->format(self::SQL_DATE_FORMAT),
        ];
        $stmt->execute($values + ['id' => $id] + $guard);

        // MariaDB ne compte pas une ligne réécrite à l'identique : on vérifie alors qu'elle porte déjà les
        // nouvelles valeurs (sinon la fiche a disparu ou a changé entre-temps).
        return $stmt->rowCount() === 1 || $this->hasValues($id, $values);
    }

    /**
     * Retire une fiche (suppression logique RG10, horloge de la base comme Patient.removedAt : aucun DELETE).
     * Renvoie false si elle n'existe pas ou est déjà retirée : la condition est dans la requête, deux retraits
     * simultanés n'en font qu'un. Avec $expected (UC4), la fiche n'est retirée que si son contenu est encore celui
     * de $expected (concurrence optimiste).
     */
    public function softDelete(string $idClinicalObservation, ?ClinicalObservation $expected = null): bool
    {
        $guard = $expected === null ? [] : self::prefixed('old_', self::contentValues($expected));
        $stmt = $this->pdo->prepare(
            'UPDATE ClinicalObservation SET removedAt = CURRENT_TIMESTAMP
             WHERE idClinicalObservation = :id AND removedAt IS NULL' . self::guardClause('old_', $guard)
        );
        $stmt->execute(['id' => $idClinicalObservation] + $guard);

        return $stmt->rowCount() === 1;
    }

    /**
     * Retire toutes les fiches actives d'une évaluation (UC5 : elles suivent leur évaluation). Renvoie le nombre
     * de fiches retirées.
     */
    public function softDeleteByClinicalImpression(string $idClinicalImpression): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ClinicalObservation SET removedAt = CURRENT_TIMESTAMP
             WHERE idClinicalImpression = :id AND removedAt IS NULL'
        );
        $stmt->execute(['id' => $idClinicalImpression]);

        return $stmt->rowCount();
    }

    /**
     * Contenu saisi d'une fiche (colonnes comparées par la concurrence optimiste).
     *
     * @return array{valueCodeableConcept: ?string, note: ?string, interpretation: ?string}
     */
    private static function contentValues(ClinicalObservation $observation): array
    {
        return [
            'valueCodeableConcept' => $observation->getValueCodeableConcept(),
            'note' => $observation->getNote(),
            'interpretation' => $observation->getInterpretation(),
        ];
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
     * « AND colonne <=> :old_colonne … » : comparaison sûre vis-à-vis de NULL. Les noms de colonnes viennent
     * de contentValues(), jamais de la requête.
     *
     * @param array<string, scalar|null> $guard paramètres préfixés
     */
    private static function guardClause(string $prefix, array $guard): string
    {
        $clause = '';
        foreach (array_keys($guard) as $param) {
            $clause .= sprintf(' AND %s <=> :%s', substr($param, strlen($prefix)), $param);
        }

        return $clause;
    }

    /**
     * La fiche active porte-t-elle exactement ces valeurs ?
     *
     * @param array<string, scalar|null> $values colonnes => valeurs
     */
    private function hasValues(string $idClinicalObservation, array $values): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ClinicalObservation WHERE idClinicalObservation = :id AND removedAt IS NULL'
            . self::guardClause('v_', self::prefixed('v_', $values))
        );
        $stmt->execute(['id' => $idClinicalObservation] + self::prefixed('v_', $values));

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Plus grand identifiant + 1, table verrouillée (FOR UPDATE) jusqu'à la fin de la transaction.
     */
    private function nextId(): int
    {
        return (int) $this->pdo
            ->query('SELECT COALESCE(MAX(CAST(idClinicalObservation AS UNSIGNED)), 0) + 1
                     FROM ClinicalObservation FOR UPDATE')
            ->fetchColumn();
    }

    /**
     * Ordre d'affichage des systèmes, celui de l'écran (ClinicalObservation::CATEGORIES) : FIELD(category, …).
     * Les codes viennent d'une constante, jamais de la requête.
     */
    private static function categoryOrder(string $alias = ''): string
    {
        return 'FIELD(' . $alias . "category, '" . implode("', '", array_keys(ClinicalObservation::CATEGORIES))
            . "')";
    }

    /** @param array<string, ?string> $r ligne aux colonnes de COLUMNS */
    private function map(array $r): ClinicalObservation
    {
        return new ClinicalObservation(
            idClinicalObservation: (string) $r['idClinicalObservation'],
            idClinicalImpression: (string) $r['idClinicalImpression'],
            category: (string) $r['category'],
            effectiveDateTime: new DateTimeImmutable((string) $r['effectiveDateTime']),
            valueCodeableConcept: $r['valueCodeableConcept'],
            note: $r['note'],
            interpretation: $r['interpretation'],
            removedAt: self::date($r['removedAt'])
        );
    }

    private static function date(?string $value): ?DateTimeImmutable
    {
        return $value === null ? null : new DateTimeImmutable($value);
    }
}

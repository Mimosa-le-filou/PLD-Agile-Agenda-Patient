<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\ClinicalImpressionNote;
use DateTimeImmutable;
use LogicException;
use PDO;

/**
 * Accès aux observations complémentaires des évaluations (table ClinicalImpressionNote, HL7 ClinicalImpression.note,
 * retour PO du 02/12/2026) : notes datées et signées ajoutées après coup (retour d'analyses, réaction au
 * traitement). Lues avec leur évaluation (ClinicalImpressionDao), de la plus ancienne à la plus récente ; seules
 * les notes actives (removedAt IS NULL) sont lues. Aucune requête DELETE.
 *
 * Ids VARCHAR(20) sans AUTO_INCREMENT, calculés par nextId() (MAX + 1, FOR UPDATE) dans la transaction d'écriture.
 */
class ClinicalImpressionNoteDao
{
    private const COLUMNS = 'idClinicalImpressionNote, idClinicalImpression, idPractitioner, kind, text, recordedAt,
        removedAt';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Notes actives de plusieurs évaluations en une seule requête (historique du dossier), groupées par évaluation,
     * de la plus ancienne à la plus récente. Une évaluation sans note a une liste vide.
     *
     * @param list<string> $idClinicalImpressions
     * @return array<string, ClinicalImpressionNote[]> idClinicalImpression => notes
     */
    public function findByClinicalImpressions(array $idClinicalImpressions): array
    {
        $grouped = array_fill_keys(array_map('strval', $idClinicalImpressions), []);
        if ($grouped === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($grouped), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ClinicalImpressionNote
             WHERE idClinicalImpression IN (' . $placeholders . ') AND removedAt IS NULL
             ORDER BY recordedAt, CAST(idClinicalImpressionNote AS UNSIGNED)'
        );
        $stmt->execute(array_keys($grouped));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $grouped[(string) $r['idClinicalImpression']][] = $this->map($r);
        }

        return $grouped;
    }

    /**
     * Enregistre une observation complémentaire et renvoie son identifiant. L'heure d'ajout est fixée par la base.
     *
     * @throws LogicException si aucune évaluation n'est désignée
     * @throws \PDOException contrainte refusée (type inconnu, évaluation ou praticien absent) : rien n'est écrit
     */
    public function insert(ClinicalImpressionNote $note): string
    {
        if ($note->getIdClinicalImpression() === '') {
            throw new LogicException('ClinicalImpressionNoteDao::insert() requiert l\'identifiant de l\'évaluation.');
        }

        return (new Transaction($this->pdo))->run(function () use ($note): string {
            $id = (string) $this->nextId();
            $this->pdo->prepare(
                'INSERT INTO ClinicalImpressionNote (idClinicalImpressionNote, idClinicalImpression, idPractitioner,
                                                     kind, text)
                 VALUES (:id, :idClinicalImpression, :idPractitioner, :kind, :text)'
            )->execute([
                'id' => $id,
                'idClinicalImpression' => $note->getIdClinicalImpression(),
                'idPractitioner' => $note->getIdPractitioner(),
                'kind' => $note->getKind(),
                'text' => $note->getText(),
            ]);

            return $id;
        });
    }

    /** Plus grand identifiant + 1, table verrouillée (FOR UPDATE) jusqu'à la fin de la transaction. */
    private function nextId(): int
    {
        return (int) $this->pdo
            ->query('SELECT COALESCE(MAX(CAST(idClinicalImpressionNote AS UNSIGNED)), 0) + 1
                     FROM ClinicalImpressionNote FOR UPDATE')
            ->fetchColumn();
    }

    /** @param array<string, ?string> $r ligne aux colonnes de COLUMNS */
    private function map(array $r): ClinicalImpressionNote
    {
        return new ClinicalImpressionNote(
            idClinicalImpressionNote: (string) $r['idClinicalImpressionNote'],
            idClinicalImpression: (string) $r['idClinicalImpression'],
            idPractitioner: (string) $r['idPractitioner'],
            kind: (string) $r['kind'],
            text: (string) $r['text'],
            recordedAt: new DateTimeImmutable((string) $r['recordedAt']),
            removedAt: $r['removedAt'] !== null ? new DateTimeImmutable($r['removedAt']) : null
        );
    }
}

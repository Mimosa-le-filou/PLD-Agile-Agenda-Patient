<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\Pathology;
use PDO;

/**
 * Référentiel des pathologies (table Pathology, lecture seule) : ce que retient un diagnostic de séjour
 * (EpisodeDiagnosis, US-07) et ce que vise un protocole (PlanDefinition.idPathology). Chargé par
 * database/test.sql ; aucun écran ne le saisit.
 */
class PathologyDao
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Pathologies par ordre alphabétique (liste déroulante du diagnostic).
     *
     * @return Pathology[]
     */
    public function findAll(): array
    {
        $rows = $this->pdo->query('SELECT idPathology, label FROM Pathology ORDER BY label')
            ->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn(array $r) => new Pathology((string) $r['idPathology'], (string) $r['label']),
            $rows
        );
    }

    /** Pathologie du référentiel, ou null si l'identifiant est inconnu. */
    public function findById(string $idPathology): ?Pathology
    {
        $stmt = $this->pdo->prepare('SELECT idPathology, label FROM Pathology WHERE idPathology = :id');
        $stmt->execute(['id' => $idPathology]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : new Pathology((string) $row['idPathology'], (string) $row['label']);
    }
}

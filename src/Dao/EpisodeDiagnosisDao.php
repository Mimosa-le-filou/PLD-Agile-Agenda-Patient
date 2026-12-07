<?php

declare(strict_types=1);

namespace Aura\Dao;

use Aura\Domain\EpisodeDiagnosis;
use DateTimeImmutable;
use PDO;

/**
 * Accès aux diagnostics des séjours (table EpisodeDiagnosis, HL7 FHIR Encounter.diagnosis). Le référentiel des
 * pathologies qu'ils retiennent est lu par PathologyDao.
 *
 * Seuls les diagnostics actifs (removedAt IS NULL) sont lus ; retirer un diagnostic garde sa ligne (RG10) et
 * permet de ressaisir la même pathologie (colonne générée activeKey de uq_episodediagnosis_pathology).
 *
 * Ids VARCHAR(20) sans AUTO_INCREMENT, calculés par nextId() (MAX + 1, FOR UPDATE) dans la transaction d'écriture.
 */
class EpisodeDiagnosisDao
{
    private const SQL_DATE_FORMAT = 'Y-m-d H:i:s';

    private const COLUMNS = 'idEpisodeDiagnosis, idEpisodeOfCare, idClinicalImpression, idPathology, clinicalStatus,
        verificationStatus, note, recordedDate, removedAt';

    public function __construct(private PDO $pdo)
    {
    }

    /** Diagnostic actif, ou null s'il n'existe pas ou a été retiré. */
    public function findById(string $idEpisodeDiagnosis): ?EpisodeDiagnosis
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM EpisodeDiagnosis
             WHERE idEpisodeDiagnosis = :id AND removedAt IS NULL'
        );
        $stmt->execute(['id' => $idEpisodeDiagnosis]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Diagnostics actifs d'un séjour, du plus récent au plus ancien.
     *
     * @return EpisodeDiagnosis[]
     */
    public function findByEpisodeOfCare(int $idEpisodeOfCare): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM EpisodeDiagnosis
             WHERE idEpisodeOfCare = :idEpisodeOfCare AND removedAt IS NULL
             ORDER BY recordedDate DESC, CAST(idEpisodeDiagnosis AS UNSIGNED) DESC'
        );
        $stmt->execute(['idEpisodeOfCare' => (string) $idEpisodeOfCare]);

        return array_map(fn(array $r) => $this->map($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Diagnostics retirés d'un séjour (suppression logique), du plus récemment retiré au plus ancien : ils restent
     * consultables dans le dossier avec leur suivi (retour PO du 02/12/2026 : une suppression doit rester visible).
     *
     * @return EpisodeDiagnosis[]
     */
    public function findRemovedByEpisodeOfCare(int $idEpisodeOfCare): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM EpisodeDiagnosis
             WHERE idEpisodeOfCare = :idEpisodeOfCare AND removedAt IS NOT NULL
             ORDER BY removedAt DESC, CAST(idEpisodeDiagnosis AS UNSIGNED) DESC'
        );
        $stmt->execute(['idEpisodeOfCare' => (string) $idEpisodeOfCare]);

        return array_map(fn(array $r) => $this->map($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Diagnostic actif verrouillé jusqu'à la fin de la transaction en cours (SELECT … FOR UPDATE) : lecture de
     * référence d'un changement de statut ou d'un retrait (US-07). null s'il n'existe pas ou a été retiré.
     */
    public function findForUpdate(string $idEpisodeDiagnosis): ?EpisodeDiagnosis
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM EpisodeDiagnosis
             WHERE idEpisodeDiagnosis = :id AND removedAt IS NULL
             FOR UPDATE'
        );
        $stmt->execute(['id' => $idEpisodeDiagnosis]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->map($row);
    }

    /**
     * Diagnostics actifs posés lors d'une évaluation, du plus récent au plus ancien.
     *
     * @return EpisodeDiagnosis[]
     */
    public function findByClinicalImpression(string $idClinicalImpression): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM EpisodeDiagnosis
             WHERE idClinicalImpression = :id AND removedAt IS NULL
             ORDER BY recordedDate DESC, CAST(idEpisodeDiagnosis AS UNSIGNED) DESC'
        );
        $stmt->execute(['id' => $idClinicalImpression]);

        return array_map(fn(array $r) => $this->map($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Enregistre un diagnostic et renvoie son identifiant.
     *
     * @throws \PDOException contrainte refusée (statut inconnu, pathologie déjà diagnostiquée sur le séjour,
     *                       séjour, évaluation ou pathologie absents) : rien n'est enregistré
     */
    public function insert(EpisodeDiagnosis $diagnosis): string
    {
        return (new Transaction($this->pdo))->run(function () use ($diagnosis): string {
            $id = (string) $this->nextId();
            $this->pdo->prepare(
                'INSERT INTO EpisodeDiagnosis (idEpisodeDiagnosis, idEpisodeOfCare, idClinicalImpression,
                                               idPathology, clinicalStatus, verificationStatus, note,
                                               recordedDate)
                 VALUES (:id, :idEpisodeOfCare, :idClinicalImpression, :idPathology, :clinicalStatus,
                         :verificationStatus, :note, :recordedDate)'
            )->execute([
                'id' => $id,
                'idEpisodeOfCare' => (string) $diagnosis->getIdEpisodeOfCare(),
                'idClinicalImpression' => $diagnosis->getIdClinicalImpression(),
                'idPathology' => $diagnosis->getIdPathology(),
                'clinicalStatus' => $diagnosis->getClinicalStatus(),
                'verificationStatus' => $diagnosis->getVerificationStatus(),
                'note' => $diagnosis->getNote(),
                'recordedDate' => $diagnosis->getRecordedDate()->format(self::SQL_DATE_FORMAT),
            ]);

            return $id;
        });
    }

    /**
     * Change les statuts et la note d'un diagnostic actif (suspecté puis confirmé, en cours puis résolu…). Renvoie
     * false s'il n'existe pas ou a été retiré.
     *
     * @throws \PDOException statut inconnu (CHECK chk_episodediagnosis_clinical / _verification)
     */
    public function updateStatus(
        string $idEpisodeDiagnosis,
        string $clinicalStatus,
        string $verificationStatus,
        ?string $note
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE EpisodeDiagnosis
             SET clinicalStatus = :clinicalStatus, verificationStatus = :verificationStatus, note = :note
             WHERE idEpisodeDiagnosis = :id AND removedAt IS NULL'
        );
        $stmt->execute([
            'clinicalStatus' => $clinicalStatus,
            'verificationStatus' => $verificationStatus,
            'note' => $note,
            'id' => $idEpisodeDiagnosis,
        ]);

        // MariaDB ne compte pas une ligne réécrite à l'identique : on vérifie alors qu'elle existe.
        return $stmt->rowCount() === 1 || $this->findById($idEpisodeDiagnosis) !== null;
    }

    /**
     * Retire un diagnostic (suppression logique RG10 : removedAt = maintenant, horloge de la base ; aucun DELETE).
     * La colonne générée activeKey libère la pathologie, qui peut être diagnostiquée de nouveau sur le séjour.
     * Renvoie false s'il n'existe pas ou est déjà retiré.
     */
    public function softDelete(string $idEpisodeDiagnosis): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE EpisodeDiagnosis SET removedAt = CURRENT_TIMESTAMP
             WHERE idEpisodeDiagnosis = :id AND removedAt IS NULL'
        );
        $stmt->execute(['id' => $idEpisodeDiagnosis]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Plus grand identifiant + 1, table verrouillée (FOR UPDATE) jusqu'à la fin de la transaction.
     */
    private function nextId(): int
    {
        return (int) $this->pdo
            ->query('SELECT COALESCE(MAX(CAST(idEpisodeDiagnosis AS UNSIGNED)), 0) + 1
                     FROM EpisodeDiagnosis FOR UPDATE')
            ->fetchColumn();
    }

    /** @param array<string, ?string> $r ligne aux colonnes de COLUMNS */
    private function map(array $r): EpisodeDiagnosis
    {
        return new EpisodeDiagnosis(
            idEpisodeDiagnosis: (string) $r['idEpisodeDiagnosis'],
            idEpisodeOfCare: (int) $r['idEpisodeOfCare'],
            idPathology: (string) $r['idPathology'],
            recordedDate: new DateTimeImmutable((string) $r['recordedDate']),
            clinicalStatus: (string) $r['clinicalStatus'],
            verificationStatus: (string) $r['verificationStatus'],
            idClinicalImpression: $r['idClinicalImpression'],
            note: $r['note'],
            removedAt: $r['removedAt'] !== null ? new DateTimeImmutable($r['removedAt']) : null
        );
    }
}

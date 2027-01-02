<?php

namespace Platform\Services;

use PDO;

final class MaintenanceService
{
    public function __construct(private PDO $pdo, private array $config)
    {
    }

    public function run(): array
    {
        $batchSize = max(100, min(10_000, (int) ($this->config['maintenance_batch_size'] ?? 1000)));
        $maxBatches = max(1, min(100, (int) ($this->config['maintenance_max_batches'] ?? 10)));

        return [
            'sync_snapshots' => $this->deleteOlderThan('sync_snapshots', 'expires_at', 0, $batchSize, $maxBatches),
            'sync_changes' => $this->compactSyncChanges(
                max(7, (int) ($this->config['sync_history_retention_days'] ?? 90)),
                $batchSize,
                $maxBatches
            ),
            'join_attempts' => $this->deleteOlderThan(
                'join_attempts',
                'attempted_at',
                max(1, (int) ($this->config['join_attempt_retention_days'] ?? 7)),
                $batchSize,
                $maxBatches
            ),
            'registration_attempts' => $this->deleteOlderThan(
                'registration_attempts',
                'attempted_at',
                max(1, (int) ($this->config['join_attempt_retention_days'] ?? 7)),
                $batchSize,
                $maxBatches
            ),
            'admin_auth_failures' => $this->deleteOlderThan('admin_auth_failures', 'failed_at', 1, $batchSize, $maxBatches),
            // Sign in on new devices (ShopSignin): emailed codes last 15 minutes and wrong tries count for a day at most.
            'shop_signin_codes' => $this->deleteOlderThan('shop_signin_codes', 'created_at', 2, $batchSize, $maxBatches),
            'shop_signin_attempts' => $this->deleteOlderThan('shop_signin_attempts', 'attempted_at', 2, $batchSize, $maxBatches),
            'shop_invites' => $this->deleteOlderThan(
                'shop_invites',
                'expires_at',
                max(1, (int) ($this->config['invite_retention_days'] ?? 30)),
                $batchSize,
                $maxBatches
            ),
            // The owner dashboard: ended sessions, old codes and the rate-limit counters (OwnerDashboard).
            'dashboard_sessions' => $this->deleteOlderThan('dashboard_sessions', 'expires_at', 0, $batchSize, $maxBatches),
            'dashboard_codes' => $this->deleteOlderThan('dashboard_codes', 'expires_at', 1, $batchSize, $maxBatches),
            // ... except the sign-ins that worked, kept as long as an address stays known (OwnerDashboard::KNOWN_DAYS).
            'dashboard_attempts' => $this->deleteOlderThan('dashboard_attempts', 'attempted_at', 7, $batchSize, $maxBatches, "AND kind <> 'signin_ok'")
                + $this->deleteOlderThan('dashboard_attempts', 'attempted_at', OwnerDashboard::KNOWN_DAYS, $batchSize, $maxBatches, "AND kind = 'signin_ok'"),
        ];
    }

    private function compactSyncChanges(int $retentionDays, int $batchSize, int $maxBatches): int
    {
        $deleted = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            // Keep the newest event for every logical row forever. This
            // makes compaction safe for new and long-offline devices:
            // replaying the retained newest rows reconstructs current state.
            $sql = "DELETE FROM sync_changes WHERE id IN (
                SELECT id FROM (
                    SELECT DISTINCT older.id
                    FROM sync_changes older
                    INNER JOIN sync_changes newer
                        ON newer.shop_id = older.shop_id
                       AND newer.table_name = older.table_name
                       AND newer.row_id = older.row_id
                       AND newer.id > older.id
                    WHERE older.received_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $retentionDays DAY)
                      AND NOT EXISTS (SELECT 1 FROM sync_snapshot_rows r WHERE r.change_id = older.id)
                    ORDER BY older.id
                    LIMIT $batchSize
                ) stale
            )";
            $count = $this->pdo->exec($sql);
            $count = $count === false ? 0 : $count;
            $deleted += $count;
            if ($count < $batchSize) {
                break;
            }
        }
        return $deleted;
    }

    private function deleteOlderThan(
        string $table,
        string $column,
        int $retentionDays,
        int $batchSize,
        int $maxBatches,
        string $andWhere = ''
    ): int {
        $deleted = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $count = $this->pdo->exec(
                "DELETE FROM $table WHERE $column < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $retentionDays DAY) $andWhere LIMIT $batchSize"
            );
            $count = $count === false ? 0 : $count;
            $deleted += $count;
            if ($count < $batchSize) {
                break;
            }
        }
        return $deleted;
    }
}

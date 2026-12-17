<?php
declare(strict_types=1);

/**
 * Test-only CLI helper for backup-integration.spec.ts: gives a seeded
 * destination a schedule that is already due, so the spec can run the real
 * cron.php against it.
 *
 * Usage: php due_backup_schedule.php create|last-run|delete <destination name>
 *
 * CLI-only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$action = $argv[1] ?? '';
$name   = $argv[2] ?? '';
if (!in_array($action, ['create', 'last-run', 'delete'], true) || !str_starts_with($name, 'ci-')) {
    fwrite(STDERR, "Usage: due_backup_schedule.php create|last-run|delete <ci- destination name>\n");
    exit(2);
}

/** @var array<string, mixed> $config */
$config = require __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../lib.php';
$db = ipam_db($config);

$st = $db->prepare('SELECT id FROM backup_destinations WHERE name = :name');
$st->execute([':name' => $name]);
$destId = to_int($st->fetchColumn());
if ($destId <= 0) {
    fwrite(STDERR, "Destination '{$name}' not found\n");
    exit(3);
}

if ($action === 'last-run') {
    $st = $db->prepare(
        "SELECT status, size_bytes, error_message FROM backup_runs
          WHERE destination_id = :id AND triggered_by = 'schedule' ORDER BY id DESC LIMIT 1"
    );
    $st->execute([':id' => $destId]);
    echo json_encode($st->fetch(PDO::FETCH_ASSOC) ?: ['status' => 'no scheduled run recorded']), "\n";
    exit(0);
}

$db->prepare('DELETE FROM backup_schedules WHERE destination_id = :id')->execute([':id' => $destId]);
if ($action === 'create') {
    $db->prepare(
        "INSERT INTO backup_schedules (destination_id, frequency, time_of_day, is_active, next_run_at)
         VALUES (:id, 'daily', '02:00', 1, '2000-01-01 00:00:00')"
    )->execute([':id' => $destId]);
}

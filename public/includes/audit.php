<?php
// Sanctum Calendar - audit logging.

require_once __DIR__ . '/database.php';

/** Record an audit entry. Never pass secrets in $details. Returns the new audit row id. */
function calRecordAudit(
    ?int $actorUserId,
    string $action,
    string $entityType,
    ?string $entityId = null,
    array $details = [],
    ?string $ip = null,
    ?PDO $db = null
): int {
    $db = $db ?? calGetDb();
    if ($ip === null && isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    $stmt = $db->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details_json, ip_address, created_at)
         VALUES (:actor, :action, :etype, :eid, :details, :ip, :t)'
    );
    $stmt->execute([
        ':actor' => $actorUserId,
        ':action' => $action,
        ':etype' => $entityType,
        ':eid' => $entityId,
        ':details' => json_encode($details === [] ? new stdClass() : $details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ':ip' => $ip,
        ':t' => calUtcNow(),
    ]);
    return (int)$db->lastInsertId();
}

/**
 * Newest first. Filters: actor_user_id, action, entity_type, entity_id, limit (1..500, default 100), offset.
 *
 * @return list<array<string,mixed>>
 */
function calListAuditLogs(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $where = [];
    $params = [];
    if (isset($filters['actor_user_id']) && $filters['actor_user_id'] !== '') {
        $where[] = 'actor_user_id = :actor';
        $params[':actor'] = (int)$filters['actor_user_id'];
    }
    foreach (['action', 'entity_type', 'entity_id'] as $f) {
        if (isset($filters[$f]) && $filters[$f] !== '') {
            $where[] = "$f = :$f";
            $params[":$f"] = (string)$filters[$f];
        }
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 100;
    $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $sql = 'SELECT * FROM audit_logs' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $details = json_decode((string)$row['details_json'], true);
        $out[] = [
            'id' => (int)$row['id'],
            'actor_user_id' => $row['actor_user_id'] === null ? null : (int)$row['actor_user_id'],
            'action' => $row['action'],
            'entity_type' => $row['entity_type'],
            'entity_id' => $row['entity_id'],
            'details' => is_array($details) ? $details : [],
            'ip_address' => $row['ip_address'],
            'created_at' => $row['created_at'],
        ];
    }
    return $out;
}

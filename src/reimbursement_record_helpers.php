<?php

declare(strict_types=1);

/** Retain the submitted facts and distribution without retaining recoverable email bodies. */
function reimbursementHistoricalRecord(array $snapshot): array
{
    if (empty($snapshot['context']['items']) || empty($snapshot['recipients'])) {
        throw new RuntimeException('The original reimbursement record is incomplete.');
    }
    $recipients = [];
    foreach ($snapshot['deliveries'] ?? [] as $id => $message) $recipients[(string) $id] = $message['recipient'];
    return ['context' => $snapshot['context'], 'recipients' => $snapshot['recipients'], 'delivery_recipients' => $recipients];
}

function reimbursementRecord(mysqli $conn, int $id): ?array
{
    $row = $conn->execute_query('SELECT record_ciphertext,snapshot_ciphertext FROM reimbursement_submissions WHERE id=?', [$id])->fetch_assoc();
    if (!empty($row['record_ciphertext'])) return json_decode(\Dnr\Security\ApplicationKey::open($row['record_ciphertext']), true, 32, JSON_THROW_ON_ERROR);
    if (empty($row['snapshot_ciphertext'])) return null;
    return reimbursementHistoricalRecord(json_decode(\Dnr\Security\ApplicationKey::open($row['snapshot_ciphertext']), true, 32, JSON_THROW_ON_ERROR));
}

/** Backfill old submissions before retiring their original email recovery snapshots. */
function retainReimbursementRecords(mysqli $conn): void
{
    $rows = $conn->query('SELECT id,snapshot_ciphertext FROM reimbursement_submissions WHERE record_ciphertext IS NULL AND snapshot_ciphertext IS NOT NULL ORDER BY created_at,id LIMIT 100')->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $row) {
        $record = reimbursementHistoricalRecord(json_decode(\Dnr\Security\ApplicationKey::open($row['snapshot_ciphertext']), true, 32, JSON_THROW_ON_ERROR));
        $conn->execute_query('UPDATE reimbursement_submissions SET record_ciphertext=? WHERE id=? AND record_ciphertext IS NULL',
            [\Dnr\Security\ApplicationKey::seal(json_encode($record, JSON_THROW_ON_ERROR)), $row['id']]);
    }
}

function reimbursementVoidNoticeSnapshot(mysqli $conn, int $id): ?array
{
    $row = $conn->execute_query('SELECT void_notice_ciphertext FROM reimbursement_submissions WHERE id=?', [$id])->fetch_assoc();
    return empty($row['void_notice_ciphertext']) ? null : json_decode(\Dnr\Security\ApplicationKey::open($row['void_notice_ciphertext']), true, 32, JSON_THROW_ON_ERROR);
}

<?php
declare(strict_types=1);

/**
 * Salas públicas e privadas, convites e encerramento (SQL portável MySQL/PostgreSQL).
 *
 * - Pública: qualquer pessoa com o link entra direto, sem sala de espera; usuários logados
 *   veem a sala na tela inicial e entram com um clique.
 * - Privada: usuários logados veem a sala, mas só entram por convite (e-mail ou link da
 *   sala enviado pelo administrador, com aprovação na sala de espera).
 */

const ROOM_VISIBILITIES = ['public' => 'Pública', 'private' => 'Privada'];

function room_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (db_is_pgsql($pdo)) {
            $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS visibility VARCHAR(20) NOT NULL DEFAULT 'private'");
        } else {
            $cols = $pdo->query('SHOW COLUMNS FROM rooms')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('visibility', $cols, true)) {
                $pdo->exec("ALTER TABLE rooms ADD COLUMN visibility VARCHAR(20) NOT NULL DEFAULT 'private'");
            }
        }
    } catch (Throwable $e) {
        error_log('room_ensure_schema: ' . $e->getMessage());
    }
}

/** Salas públicas só existem se config.php liberar ('seguranca' => ['permitir_salas_publicas' => true]). */
function room_public_allowed(): bool
{
    return function_exists('seguranca_opcao') ? (bool)seguranca_opcao('permitir_salas_publicas') : false;
}

function room_visibility_normalize(?string $v): string
{
    return ($v === 'public' && room_public_allowed()) ? 'public' : 'private';
}

function room_is_public(array $room): bool
{
    // Sem a liberação, salas marcadas como públicas antes continuam passando pela sala de espera.
    return room_public_allowed() && ($room['visibility'] ?? 'private') === 'public';
}

/** Expressão SQL com a diferença em segundos entre dois timestamps (to - from). */
function room_seconds_diff_expr(PDO $pdo, string $from, string $to): string
{
    if (db_is_pgsql($pdo)) {
        return "CAST(EXTRACT(EPOCH FROM ($to - $from)) AS INTEGER)";
    }
    return "TIMESTAMPDIFF(SECOND, $from, $to)";
}

/** Fecha os registros de presença em aberto (todos da sala ou só de um participante). */
function room_attendance_close(PDO $pdo, int $roomId, ?string $participantKey = null): void
{
    $diff = room_seconds_diff_expr($pdo, 'joined_at', 'left_at');
    $where = 'room_id = ? AND left_at IS NULL';
    $params = [$roomId];
    if ($participantKey !== null) {
        $where .= ' AND participant_key = ?';
        $params[] = $participantKey;
    }
    try {
        $pdo->prepare("UPDATE room_attendance SET left_at = COALESCE((SELECT p.last_seen_at FROM room_presence p
                         WHERE p.room_id = room_attendance.room_id AND p.participant_key = room_attendance.participant_key), CURRENT_TIMESTAMP)
                       WHERE $where")->execute($params);
        $pdo->prepare("UPDATE room_attendance SET duration_seconds = $diff
                       WHERE room_id = ? AND duration_seconds IS NULL AND left_at IS NOT NULL")->execute([$roomId]);
    } catch (Throwable $e) {
        error_log('room_attendance_close: ' . $e->getMessage());
    }
}

/** Envia o sinal de saída para um participante (ou todos, se $recipientKey for null). */
function room_signal_leave(PDO $pdo, int $roomId, string $senderKey, ?string $recipientKey, array $payload): void
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($recipientKey !== null) {
        $pdo->prepare("INSERT INTO signaling_messages (room_id, sender_key, recipient_key, message_type, payload) VALUES (?, ?, ?, 'leave', ?)")
            ->execute([$roomId, $senderKey, $recipientKey, $json]);
        return;
    }
    $pdo->prepare("INSERT INTO signaling_messages (room_id, sender_key, recipient_key, message_type, payload)
                   SELECT ?, ?, participant_key, 'leave', ? FROM room_invites
                   WHERE room_id = ? AND participant_key IS NOT NULL AND participant_key <> ?")
        ->execute([$roomId, $senderKey, $json, $roomId, $senderKey]);
}

/** Encerra (closed) ou cancela (cancelled) a sala para todos. */
function room_close(PDO $pdo, int $roomId, string $hostKey, bool $cancel = false): void
{
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        room_attendance_close($pdo, $roomId);
        $pdo->prepare('UPDATE rooms SET status = ?, ends_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$cancel ? 'cancelled' : 'closed', $roomId]);
        $pdo->prepare('DELETE FROM room_presence WHERE room_id = ?')->execute([$roomId]);
        room_signal_leave($pdo, $roomId, $hostKey, null, ['roomEnded' => true, 'cancelled' => $cancel ? 1 : 0]);
        if ($own) $pdo->commit();
        if (!$cancel && !$pdo->inTransaction()) {
            portal_room_flow_hook($pdo, $roomId, 'room_closed');
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Revoga um convite: o link deixa de funcionar e, se a pessoa estiver na sala, ela sai.
 * Retorna false se o convite não existir ou for do próprio anfitrião.
 */
function room_revoke_invite(PDO $pdo, int $roomId, int $inviteId, string $hostKey, int $ownerUserId = 0): bool
{
    $st = $pdo->prepare('SELECT i.*, u.id AS user_id FROM room_invites i LEFT JOIN users u ON LOWER(u.email) = LOWER(i.email)
                         WHERE i.id = ? AND i.room_id = ? LIMIT 1');
    $st->execute([$inviteId, $roomId]);
    $inv = $st->fetch();
    if (!$inv) return false;
    if ((string)$inv['participant_key'] !== '' && (string)$inv['participant_key'] === $hostKey) return false;
    if ($ownerUserId > 0 && (int)($inv['user_id'] ?? 0) === $ownerUserId) return false;

    $pdo->prepare("UPDATE room_invites SET status = 'rejected' WHERE id = ? AND room_id = ?")->execute([$inviteId, $roomId]);
    $key = (string)($inv['participant_key'] ?? '');
    if ($key !== '') {
        room_attendance_close($pdo, $roomId, $key);
        $pdo->prepare('DELETE FROM room_presence WHERE room_id = ? AND participant_key = ?')->execute([$roomId, $key]);
        room_signal_leave($pdo, $roomId, $hostKey, $key, ['kicked' => true, 'removed' => true, 'action' => 'kicked', 'reason' => 'invite_revoked']);
    }
    return true;
}

/**
 * Convida e-mails para a sala e envia o convite por e-mail.
 * Retorna ['added' => n, 'skipped' => [...emails]].
 */
function room_invite_emails(PDO $pdo, array $config, array $room, array $emails): array
{
    $added = 0;
    $skipped = [];
    $ownerEmail = strtolower((string)($room['owner_email'] ?? ''));
    foreach (array_unique(array_map(static fn($e) => strtolower(trim((string)$e)), $emails)) as $email) {
        if ($email === '') continue;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $email === $ownerEmail) { $skipped[] = $email; continue; }
        $ex = $pdo->prepare("SELECT id FROM room_invites WHERE room_id = ? AND LOWER(email) = ? AND status <> 'rejected' LIMIT 1");
        $ex->execute([(int)$room['id'], $email]);
        if ($ex->fetch()) { $skipped[] = $email; continue; }
        $token = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO room_invites (room_id, email, token, status) VALUES (?, ?, ?, 'invited')")
            ->execute([(int)$room['id'], $email, $token]);
        if (function_exists('send_room_invite_mail')) {
            try { send_room_invite_mail($config, $room, $email, $token); } catch (Throwable $e) { error_log('invite mail: ' . $e->getMessage()); }
        }
        $added++;
    }
    return ['added' => $added, 'skipped' => $skipped];
}

/**
 * Salas que o usuário logado pode ver na tela inicial (abertas ou agendadas),
 * exceto as que ele já administra. Inclui o token de convite do usuário, se houver.
 */
function room_list_site_rooms(PDO $pdo, array $user): array
{
    room_ensure_schema($pdo);
    $st = $pdo->prepare("SELECT r.id, r.name, r.description, r.status, r.starts_at, r.visibility, r.join_token, u.name AS owner_name,
            (SELECT i.token FROM room_invites i WHERE i.room_id = r.id AND LOWER(i.email) = ? AND i.status <> 'rejected' ORDER BY i.id DESC LIMIT 1) AS my_token
        FROM rooms r JOIN users u ON u.id = r.owner_user_id
        WHERE r.status IN ('open','scheduled') AND r.owner_user_id <> ?
          AND NOT EXISTS (SELECT 1 FROM room_admins ra WHERE ra.room_id = r.id AND ra.user_id = ?)
        ORDER BY CASE WHEN r.status = 'open' THEN 1 ELSE 2 END, COALESCE(r.starts_at, r.created_at) DESC");
    $st->execute([strtolower((string)$user['email']), (int)$user['id'], (int)$user['id']]);
    return $st->fetchAll();
}

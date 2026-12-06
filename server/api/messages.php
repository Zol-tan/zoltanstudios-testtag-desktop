<?php
// ============================================================
// Messaging  ->  /api/messages.php?action=...
//
//   list    GET   [since=ISO8601]   conversation headers
//   get     GET   id=...            one conversation + full thread
//   create  POST  subject,message[,projectId][,clientId(admin)]
//   reply   POST  id,message
//   mark_read POST id
//   close   POST  id               (admin)
//
// 'list' supports ?since= so the polling loop can ask
// "anything changed?" instead of refetching everything.
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/_lib.php';

$user    = require_login();
$isAdmin = (int)$user['is_admin'] === 1;

/** mbstring is not guaranteed on every host - fall back to substr. */
function str_clip(string $s, int $len): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $len, 'UTF-8');
    }
    $out = substr($s, 0, $len);
    // Trim any trailing partial multi-byte sequence
    return preg_replace('/[\x80-\xBF]+$|[\xC0-\xFF]$/', '', $out) ?? $out;
}

function display_name(array $u): string
{
    $n = trim($u['first_name'] . ' ' . $u['last_name']);
    return $n !== '' ? $n : $u['email'];
}

function notify(string $recipientId, array $sender, string $text, ?string $projectId): void
{
    if ($recipientId === '' || $recipientId === $sender['id']) {
        return;
    }
    db()->prepare(
        'INSERT INTO notifications (id,recipient_id,sender_id,sender_name,message,project_id,type,is_read,created_at)
         VALUES (?,?,?,?,?,?,?,0,?)'
    )->execute([
        new_id(), $recipientId, $sender['id'], display_name($sender),
        $text, $projectId, 'message', now(),
    ]);
}

/** Every admin, for fanning client messages out. */
function admin_ids(): array
{
    return db()->query('SELECT id FROM users WHERE is_admin = 1 AND is_active = 1')
        ->fetchAll(PDO::FETCH_COLUMN);
}

function load_conversation(string $id, array $user, bool $isAdmin): array
{
    $s = db()->prepare('SELECT * FROM messages WHERE id = ?');
    $s->execute([$id]);
    $m = $s->fetch();
    if (!$m) {
        json_error(404, 'Conversation not found.');
    }
    if (!$isAdmin && $m['client_id'] !== $user['id']) {
        json_error(403, 'You do not have access to that conversation.');
    }
    return $m;
}

function thread_for(string $messageId): array
{
    $s = db()->prepare('SELECT * FROM message_thread WHERE message_id = ? ORDER BY seq ASC');
    $s->execute([$messageId]);
    return array_map(fn($p) => [
        'id'         => $p['id'],
        'senderId'   => $p['sender_id'],
        'senderName' => $p['sender_name'],
        'senderRole' => $p['sender_role'],
        'message'    => $p['body'],
        'timestamp'  => iso($p['created_at']),
    ], $s->fetchAll());
}

switch (action()) {

    // --------------------------------------------------------
    case 'list':
        $params = [];
        $sql = 'SELECT m.*, u.first_name, u.last_name, u.email
                FROM messages m JOIN users u ON u.id = m.client_id';
        $where = [];

        if (!$isAdmin) {
            $where[] = 'm.client_id = ?';
            $params[] = $user['id'];
        }

        // Polling support: only return conversations touched since a timestamp
        $since = (string)($_GET['since'] ?? '');
        if ($since !== '') {
            $ts = strtotime($since);
            if ($ts === false) {
                json_error(400, 'Invalid "since" timestamp.');
            }
            $where[] = 'm.last_updated > ?';
            $params[] = gmdate('Y-m-d H:i:s', $ts);
        }

        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY m.last_updated DESC LIMIT 200';

        $s = db()->prepare($sql);
        $s->execute($params);

        json_ok(array_map(fn($r) => [
            'id'          => $r['id'],
            'clientId'    => $r['client_id'],
            'clientName'  => trim($r['first_name'] . ' ' . $r['last_name']),
            'clientEmail' => $r['email'],
            'projectId'   => $r['project_id'],
            'subject'     => $r['subject'],
            'lastMessage' => $r['last_message'],
            'initiatedBy' => $r['initiated_by'],
            'isClosed'    => (bool)$r['is_closed'],
            'createdAt'   => iso($r['created_at']),
            'lastUpdated' => iso($r['last_updated']),
            'lastRead'    => iso($isAdmin ? $r['admin_last_read'] : $r['client_last_read']),
        ], $s->fetchAll()), ['serverTime' => iso(now())]);
        break;

    // --------------------------------------------------------
    case 'get':
        $id = (string)field('id', '');
        $m  = load_conversation($id, $user, $isAdmin);
        json_ok([
            'id'          => $m['id'],
            'clientId'    => $m['client_id'],
            'projectId'   => $m['project_id'],
            'subject'     => $m['subject'],
            'isClosed'    => (bool)$m['is_closed'],
            'createdAt'   => iso($m['created_at']),
            'lastUpdated' => iso($m['last_updated']),
            'lastRead'    => iso($isAdmin ? $m['admin_last_read'] : $m['client_last_read']),
            'thread'      => thread_for($m['id']),
        ]);
        break;

    // --------------------------------------------------------
    case 'create':
        require_csrf();
        throttle('newconvo', 20, 3600);

        $f = require_fields(['subject', 'message']);
        $clientId = $isAdmin ? (string)field('clientId', '') : $user['id'];
        if ($clientId === '') {
            json_error(400, 'A client must be selected.');
        }

        $chk = db()->prepare('SELECT 1 FROM users WHERE id = ? AND is_active = 1');
        $chk->execute([$clientId]);
        if (!$chk->fetch()) {
            json_error(404, 'That client account was not found.');
        }

        $id = new_id();
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO messages (id,client_id,project_id,subject,last_message,initiated_by,created_at,last_updated)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([
                $id, $clientId, field('projectId') ?: null,
                trim((string)$f['subject']), (string)$f['message'],
                $isAdmin ? 'admin' : 'client', now(), now(),
            ]);

            $pdo->prepare(
                'INSERT INTO message_thread (id,message_id,sender_id,sender_name,sender_role,body,created_at)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([
                new_id(), $id, $user['id'], display_name($user),
                $isAdmin ? 'admin' : 'client', (string)$f['message'], now(),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        // The conversation is already committed - a notification failure
        // must never surface as a failed send.
        try {
            $preview = 'New message: ' . str_clip((string)$f['subject'], 80);
            if ($isAdmin) {
                notify($clientId, $user, $preview, field('projectId') ?: null);
            } else {
                foreach (admin_ids() as $aid) {
                    notify($aid, $user, $preview, field('projectId') ?: null);
                }
            }
        } catch (Throwable $e) {
            error_log('[portal-api] notification failed: ' . $e->getMessage());
        }

        json_ok(['id' => $id]);
        break;

    // --------------------------------------------------------
    case 'reply':
        require_csrf();
        throttle('reply', 120, 3600);

        $f = require_fields(['id', 'message']);
        $m = load_conversation((string)$f['id'], $user, $isAdmin);
        if ((int)$m['is_closed'] === 1) {
            json_error(400, 'This conversation has been closed.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO message_thread (id,message_id,sender_id,sender_name,sender_role,body,created_at)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([
                new_id(), $m['id'], $user['id'], display_name($user),
                $isAdmin ? 'admin' : 'client', (string)$f['message'], now(),
            ]);
            $pdo->prepare('UPDATE messages SET last_message = ?, last_updated = ? WHERE id = ?')
                ->execute([(string)$f['message'], now(), $m['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        try {
            if ($isAdmin) {
                notify($m['client_id'], $user, 'Admin replied to your message', $m['project_id']);
            } else {
                foreach (admin_ids() as $aid) {
                    notify($aid, $user, 'Client replied: ' . str_clip($m['subject'], 60), $m['project_id']);
                }
            }
        } catch (Throwable $e) {
            error_log('[portal-api] notification failed: ' . $e->getMessage());
        }

        json_ok(['thread' => thread_for($m['id'])]);
        break;

    // --------------------------------------------------------
    // Marks the conversation read for whichever side is calling.
    // One timestamp write instead of rewriting the whole thread.
    case 'mark_read':
        require_csrf();
        $m = load_conversation((string)field('id', ''), $user, $isAdmin);
        $col = $isAdmin ? 'admin_last_read' : 'client_last_read';
        db()->prepare("UPDATE messages SET $col = ? WHERE id = ?")
            ->execute([now(), $m['id']]);
        json_ok(null);
        break;

    // --------------------------------------------------------
    case 'close':
        require_csrf();
        require_admin();
        db()->prepare('UPDATE messages SET is_closed = 1, last_updated = ? WHERE id = ?')
            ->execute([now(), (string)field('id', '')]);
        json_ok(null);
        break;

    // --------------------------------------------------------
    default:
        json_error(400, 'Unknown action.');
}

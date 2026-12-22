<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Core\Log;
use App\Models\Access;
use App\Models\ClientEvent;
use App\Models\SessionModel;

/**
 * Канал событий SSO → портал (§2.4): event-token (JWT RS256) POST'ом на
 * backchannel_uri. Немедленная попытка + ретраи кроном (1м, 5м, 30м, 6ч).
 */
final class EventDispatcher
{
    /**
     * Поставить в очередь и сразу попытаться доставить — за ответом (v5.46).
     *
     * Попытка стояла прямо здесь, и человек ждал каждый портал по очереди:
     * с тремя зависшими сохранение профиля занимало 15 секунд. Письма и
     * вебхуки уходят за ответом с 4.38, события порталам забыли.
     */
    public static function queue(array $client, string $event, array $payload): void
    {
        if (empty($client['backchannel_uri'])) return;
        $id = ClientEvent::enqueue((int)$client['id'], $event, $payload);
        \App\Core\Defer::after(static function () use ($id): void {
            try {
                self::attempt($id);
            } catch (\Throwable $e) {
                Log::warning('event_immediate_failed', ['event_id' => $id, 'err' => $e->getMessage()]);
            }
        });
    }

    /** Одна попытка доставки события из очереди. */
    public static function attempt(int $eventId): bool
    {
        $row = \App\Core\DB::row(
            'SELECT e.*, c.backchannel_uri, c.client_id AS oauth_client_id, c.manifest_fetched_at
             FROM {client_events} e JOIN {clients} c ON c.id = e.client_id WHERE e.id = ?', [$eventId]);
        if (!$row) {
            // Клиент удалён — событие некому доставлять; иначе крон будет дёргать его вечно
            $orphan = \App\Core\DB::row('SELECT id, attempts FROM {client_events} WHERE id = ? AND status = ?', [$eventId, 'pending']);
            if ($orphan) ClientEvent::markFailedAttempt($eventId, 99, 'клиент удалён — событие осиротело');
            return false;
        }
        if ($row['status'] !== 'pending') return false;
        $attempts = (int)$row['attempts'] + 1;
        if (empty($row['backchannel_uri'])) {
            ClientEvent::markFailedAttempt($eventId, 99, 'backchannel_uri не задан');
            return false;
        }
        // v5.4: событие отправляет один — тот, чей UPDATE сдвинул счётчик (см. Mailer::attempt)
        if (\App\Core\DB::run('UPDATE {client_events} SET attempts = ? WHERE id = ? AND attempts = ? AND status = ?',
                [$attempts, $eventId, (int)$row['attempts'], 'pending'])->rowCount() !== 1) return false;
        $payload = json_decode((string)$row['payload'], true) ?: [];
        $token = IdToken::issueEvent($row, (string)$row['event'], $payload);
        [$ok, $err] = self::post((string)$row['backchannel_uri'], $token);
        if ($ok) {
            ClientEvent::markSent($eventId, $attempts);
            return true;
        }
        ClientEvent::markFailedAttempt($eventId, $attempts, $err);
        return false;
    }

    /** POST event_token; портал отвечает 200 — и точка (§2.4). */
    private static function post(string $uri, string $token): array
    {
        [$refused, $guard] = \App\Core\Outbound::check($uri); // v5.46: не во внутреннюю сеть
        if ($refused !== null) return [false, $refused];
        $ch = curl_init($uri);
        curl_setopt_array($ch, $guard + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['event_token' => $token, 'logout_token' => $token]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false, // редиректов в back-channel нет
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code >= 200 && $code < 300) return [true, ''];
        return [false, $code > 0 ? "HTTP $code" : ($err ?: 'нет ответа')];
    }

    /* ---- Сценарии ---- */

    /** «Выйти везде»: logout всем порталам этой сессии. */
    public static function sessionLogout(int $sessionId): void
    {
        $user = \App\Core\DB::row(
            'SELECT u.public_id FROM {sessions} s JOIN {users} u ON u.id = s.user_id WHERE s.id = ?', [$sessionId]);
        foreach (SessionModel::clientsOfSession($sessionId) as $sc) {
            // ВАЖНО: $sc['id'] — id строки session_clients; id клиента — $sc['client_id']
            self::queue(
                ['id' => (int)$sc['client_id'], 'backchannel_uri' => $sc['backchannel_uri']],
                'logout',
                ['sub' => $user['public_id'] ?? '', 'sid' => $sc['sid']]
            );
            SessionModel::markLoggedOut((int)$sc['id']);
        }
    }

    /** user.blocked / user.deleted / user.updated — всем порталам пользователя. */
    public static function userEvent(array $user, string $event, array $extra = []): void
    {
        foreach (Access::forUser((int)$user['id']) as $access) {
            $client = \App\Models\Client::find((int)$access['client_id']);
            if (!$client) continue;
            $payload = ['sub' => $user['public_id']] + $extra;
            if ($event === 'user.updated') $payload['claims'] = self::profileClaims($user, $client);
            self::queue($client, $event, $payload);
        }
    }

    /**
     * Профиль для user.updated (v5.15): те же claims, что портал получает при
     * входе, по его scope, — без ролей, у них своё событие access.changed.
     *
     * До 5.15 событие везло только список изменённых полей, и порталу, чтобы
     * обновить имя или аватар, оставалось ждать входа человека или опрашивать
     * userinfo. Профиль один и живёт здесь: портал держит копию и обновляет её
     * при входе и по этому событию, а не по таймеру.
     */
    public static function profileClaims(array $user, array $client): array
    {
        $scopes = array_intersect((array)($client['allowed_scopes'] ?? []), ['openid', 'profile', 'email', 'phone']);
        return IdToken::claims($user, $client, implode(' ', $scopes));
    }

    /** Сколько дней удаление можно отменить. Потом — обезличивание (CronTasks). */
    public const DELETE_HOLD_DAYS = 14;

    /**
     * Человек удалён — и порталу сказано, в каком смысле (v4.62).
     *
     * Раньше событие было одно на четыре разных случая, и портал не мог
     * отличить «человек может вернуться» от «стереть всё». Правильного
     * поведения у него не было ни в одном: Архив, например, на любой
     * user.deleted только гасил сессии и оставлял человека у себя живым.
     *
     *   scheduled — помечен, отменить можно до restore_until;
     *   final     — срок вышел, аккаунт обезличен, человек не вернётся;
     *   purged    — администратор стёр аккаунт сразу и насовсем;
     *   merged    — слит с другим аккаунтом, merged_into — его sub.
     */
    public static function userDeleted(array $user, string $mode, array $extra = []): void
    {
        $payload = ['mode' => $mode] + $extra;
        if ($mode === 'scheduled') {
            $from = strtotime(((string)($user['deleted_at'] ?? '') ?: now()) . ' UTC') ?: time();
            $payload['restore_until'] = gmdate('c', $from + self::DELETE_HOLD_DAYS * 86400);
        }
        self::userEvent($user, 'user.deleted', $payload);
    }

    /**
     * Удаление отменено — человек вернулся (v4.62).
     *
     * Без этого события портал, честно отключивший человека по scheduled, так и
     * держал бы его отключённым: об отмене он не узнавал никак.
     */
    public static function userRestored(array $user): void
    {
        self::userEvent($user, 'user.restored');
    }

    /**
     * access.revoked — конкретному порталу (§9.1), и сказано, что сделать (v4.64):
     *   closed  — «Закрыть»: учётную запись в архив, вернуть можно (придёт access.granted);
     *   removed — «Убрать»: стереть учётную запись и её данные в сервисе.
     *
     * Решение владельца 12.09: две кнопки — два исхода. До 4.64 событие было одно
     * и без подробностей, и Архив на «Закрыть» и «Убрать» только гасил
     * сессии: человек оставался у него живым.
     */
    public static function accessRevoked(array $user, array $client, string $mode = 'closed'): void
    {
        self::queue($client, 'access.revoked', ['sub' => $user['public_id'], 'mode' => $mode]);
    }

    /**
     * Что знает о правах человека каждый его портал, получающий роли (v5.12).
     *
     * Снимок берётся до правки выдач и сравнивается со снимком после: событие
     * уходит только тем порталам, у которых что-то действительно поменялось.
     * Так не надо заново выводить, какие порталы задевает область выдачи, —
     * ответ уже посчитан тем же кодом, что собирает токен. Порталы без scope
     * `roles` ролей не видят ни в токене, ни здесь.
     *
     * @return array<int, array{roles: list<string>, access_level: int, access_tier: string}>
     */
    public static function accessSnapshot(int $userId): array
    {
        try {
            $user = \App\Models\User::find($userId);
            if ($user === null) return [];
            $out = [];
            foreach (Access::forUser($userId) as $access) {
                $client = \App\Models\Client::find((int)$access['client_id']);
                if ($client === null || empty($client['backchannel_uri'])) continue;
                if (!in_array('roles', (array)$client['allowed_scopes'], true)) continue;
                $level = \App\Core\AccessLevel::forClient($user, (int)$client['id']);
                $out[(int)$client['id']] = [
                    'roles' => \App\Models\User::rolesClaim($userId, (int)$client['id']),
                    'access_level' => $level,
                    'access_tier' => \App\Core\AccessLevel::tier($level),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            /* Снимок — подсказка порталу, а не условие выдачи: отставшая схема
               или сбой здесь не должны отменять саму правку ролей. */
            Log::warning('access_snapshot_failed', ['user_id' => $userId, 'err' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * access.changed — роли человека сменились, порталу сказано, какие они теперь (v5.12).
     *
     * До 5.12 портал узнавал о правах только при входе: снятый в SSO админ
     * оставался админом портала, пока сам не выйдет, а новому редактору
     * приходилось выходить и входить. Теперь портал получает те же три поля,
     * что в токене, и обновляет права сразу.
     *
     * @param array<int, array> $before снимок {@see accessSnapshot()} до правки
     */
    public static function accessChanged(int $userId, array $before): void
    {
        $user = \App\Models\User::find($userId);
        if ($user === null) return;
        foreach (self::accessSnapshot($userId) as $clientId => $now) {
            if (($before[$clientId] ?? null) === $now) continue;
            $client = \App\Models\Client::find($clientId);
            if ($client) self::queue($client, 'access.changed', ['sub' => $user['public_id']] + $now);
        }
    }

    /** access.granted — доступ открыли снова: сервис возвращает закрытого из архива (v4.64). */
    public static function accessGranted(array $user, array $client): void
    {
        self::queue($client, 'access.granted', ['sub' => $user['public_id']]);
    }
}

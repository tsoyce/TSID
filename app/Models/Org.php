<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\DB;

/**
 * Организации: группа людей, которой можно выдать доступ к порталу целиком.
 * Роль внутри организации (owner/admin/member) — не то же, что роль в портале:
 * первая про управление составом, вторая про права внутри сервиса.
 */
final class Org
{
    /**
     * Роли внутри организации: они про управление составом, а не про права в
     * порталах. Подписи намеренно с уточнением «организации»: слово «Владелец»
     * в этой системе уже занято владельцем удостоверения в профиле, а словарь
     * переводит по самой русской строке — одинаковый ключ дал бы в английском
     * «Holder» вместо «Owner».
     */
    public const ROLES = [
        'owner' => 'Администратор организации',
        'admin' => 'Администратор порталов организации',
        'member' => 'Участник',
    ];

    /** Схема готова? Организации появились в миграции 005. */
    public static function ready(): bool
    {
        return \App\Core\Migrations::ready('orgs', 'org_members', 'org_client_access');
    }

    public static function all(): array
    {
        if (!self::ready()) return [];
        /* Сервисы — для плитки в списке (v4.90): «сколько проектов у
           организации» — второй вопрос после «сколько людей». */
        $projects = DB::columnExists('clients', 'org_id')
            ? ', (SELECT COUNT(*) FROM {clients} c WHERE c.org_id = o.id) AS projects' : ', 0 AS projects';
        return DB::all('SELECT o.*, (SELECT COUNT(*) FROM {org_members} m WHERE m.org_id = o.id) AS members' . $projects . '
             FROM {orgs} o ORDER BY o.name');
    }

    public static function find(int $id): ?array
    {
        return DB::row('SELECT * FROM {orgs} WHERE id = ?', [$id]);
    }

    public static function create(string $name, ?string $description, ?int $createdBy): int
    {
        /* Через Translit, а не через выброс кириллицы: раньше «Департамент
           образования» и «Отдел кадров» давали один и тот же слаг «-». */
        $slug = \App\Core\Translit::slug($name, 'org');
        $base = $slug;
        for ($i = 2; DB::row('SELECT id FROM {orgs} WHERE slug = ?', [$slug]); $i++) $slug = $base . '-' . $i;

        return DB::insert('orgs', [
            'name' => mb_substr($name, 0, 100),
            'slug' => $slug,
            'description' => $description ? mb_substr($description, 0, 255) : null,
            'created_by' => $createdBy,
            'created_at' => now(),
        ]);
    }

    public static function delete(int $id): void
    {
        DB::run('DELETE FROM {orgs} WHERE id = ?', [$id]);
    }

    public static function rename(int $id, string $name, ?string $description): void
    {
        DB::update('orgs', ['name' => $name, 'description' => $description], 'id = ?', [$id]);
    }

    /** Роль участника на месте: дата добавления при этом сохраняется. */
    public static function setRole(int $orgId, int $userId, string $role): bool
    {
        if (!isset(self::ROLES[$role])) return false;
        /* У таблицы состава нет собственного id — ключ составной, поэтому
           проверяем наличие строки, а не её идентификатор. */
        $has = DB::row('SELECT 1 AS x FROM {org_members} WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
        if (!$has) return false;
        /* v5.8: колонку `role` больше не пишем — полномочие живёт только в
           выдачах (v4.25), а колонка читается лишь отставшей схемой. */
        self::applyRole($orgId, $userId, $role, null);
        return true;
    }

    /**
     * Удалить организацию со всем, что к ней привязано.
     *
     * Каскады объявлены, но у SQLite работают только при включённом PRAGMA, а
     * оставшийся состав или выданный доступ — это люди, которые продолжают
     * входить в порталы через организацию, которой уже нет.
     *
     * @return array<string,int>
     */
    public static function purge(int $id): array
    {
        /* Одним куском (v4.45): иначе обрыв между составом и доступами
           оставляет организацию, у которой людей уже нет, а выданные ею
           доступы к порталам ещё действуют. */
        return DB::tx(static function () use ($id): array {
            $counts = DB::sweep(['org_members', 'org_client_access'], 'org_id', $id);
            /* Роли, выданные на область организации, и её порталы (v4.70).
               Раньше оставались: в карточке человека висела «организация #7» —
               роль в том, чего нет, — а портал числился за удалённой
               организацией. Портал сам по себе живёт дальше, ничьим. */
            if (DB::columnExists('user_roles', 'scope_type')) {
                $n = DB::run('DELETE FROM {user_roles} WHERE scope_type = ? AND scope_id = ?',
                    [\App\Core\Scope::ORG, $id])->rowCount();
                if ($n > 0) $counts['user_roles'] = $n;
            }
            if (DB::columnExists('clients', 'org_id')) {
                $n = DB::run('UPDATE {clients} SET org_id = NULL WHERE org_id = ?', [$id])->rowCount();
                if ($n > 0) $counts['clients_detached'] = $n;
            }
            DB::run('DELETE FROM {orgs} WHERE id = ?', [$id]);
            return $counts;
        });
    }

    /* ---------- Состав ---------- */

    /**
     * Слаг роли для полномочия в организации. `member` полномочий не даёт и
     * роли не имеет: членство — самостоятельный факт, а не право.
     */
    private const ROLE_SLUG = ['owner' => 'org_owner', 'admin' => 'org_admin'];

    /**
     * Полномочие человека в организации: owner | admin | member.
     *
     * Читается из ВЫДАЧ с областью этой организации, а не из `org_members.role`:
     * с v4.25 полномочия организации — обычные роли, и держать их вторым,
     * несвязанным перечислением значило бы иметь две системы прав (SCOPES §1.3).
     */
    /** В составе ли (v5.41): одно место для вопроса, который задают и форма, и строка. */
    public static function isMember(int $orgId, int $userId): bool
    {
        return (bool)DB::val('SELECT 1 FROM {org_members} WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
    }

    public static function roleOf(int $orgId, int $userId): string
    {
        /* Отставшая схема — прежний источник: колонка состава. Она осталась на
           месте и до миграции 022 была единственной правдой. */
        if (!\App\Core\AccessResolver::ready()) {
            $v = DB::val('SELECT role FROM {org_members} WHERE org_id = ? AND user_id = ?',
                [$orgId, $userId]);
            return is_string($v) && isset(self::ROLES[$v]) ? $v : 'member';
        }

        $slugs = array_column(DB::all(
            'SELECT r.slug FROM {user_roles} ur JOIN {roles} r ON r.id = ur.role_id
              WHERE ur.user_id = ? AND ur.scope_type = ? AND ur.scope_id = ?',
            [$userId, \App\Core\Scope::ORG, $orgId]), 'slug');
        if (in_array('org_owner', $slugs, true)) return 'owner';
        if (in_array('org_admin', $slugs, true)) return 'admin';
        return 'member';
    }

    public static function members(int $orgId): array
    {
        if (!self::ready()) return [];
        $rows = DB::all('SELECT m.*, u.email, u.public_id, u.first_name, u.last_name, u.display_name,
                    u.login, u.avatar_path, u.status
             FROM {org_members} m JOIN {users} u ON u.id = m.user_id
             WHERE m.org_id = ? ORDER BY u.email', [$orgId]);
        foreach ($rows as &$row) {
            $row['role'] = self::roleOf($orgId, (int)$row['user_id']);
        }
        unset($row);
        /* Порядок прежний: сначала полномочные, потом участники. */
        $rank = ['owner' => 0, 'admin' => 1, 'member' => 2];
        usort($rows, static fn(array $a, array $b): int
            => [$rank[$a['role']], $a['email'] ?? ''] <=> [$rank[$b['role']], $b['email'] ?? '']);
        return $rows;
    }

    public static function addMember(int $orgId, int $userId, string $role, ?int $addedBy): void
    {
        if (!isset(self::ROLES[$role])) $role = 'member';
        self::ensureMember($orgId, $userId, $addedBy);
        self::applyRole($orgId, $userId, $role, $addedBy);
    }

    /**
     * Вписать в состав, если ещё не вписан (v5.23) — без полномочий.
     *
     * Зовётся из Role::assignScoped при любой выдаче на организацию: ступень на
     * организацию и есть членство, отдельного пути «стать участником» нет.
     */
    public static function ensureMember(int $orgId, int $userId, ?int $addedBy): void
    {
        if (!self::ready()) return;
        $exists = DB::row('SELECT 1 AS x FROM {org_members} WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
        if ($exists || self::find($orgId) === null) return;
        DB::insert('org_members', [
            'org_id' => $orgId, 'user_id' => $userId, 'role' => 'member',
            'added_by' => $addedBy, 'created_at' => now(),
        ]);
    }

    /**
     * Привести выдачи в соответствие с полномочием: одно из двух или ни одного.
     *
     * Снимаем обе и выдаём нужную — так понижение владельца до участника
     * действительно снимает права, а не добавляет вторую роль поверх первой.
     */
    private static function applyRole(int $orgId, int $userId, string $role, ?int $by): void
    {
        $scope = \App\Core\Scope::org($orgId);
        foreach (self::ROLE_SLUG as $slug) {
            $r = \App\Models\Role::findBySlug($slug, null);
            if ($r) \App\Models\Role::revokeScoped($userId, (int)$r['id'], $scope);
        }
        $want = self::ROLE_SLUG[$role] ?? null;
        if ($want === null) return;
        $r = \App\Models\Role::findBySlug($want, null);
        if (!$r) {
            $id = \App\Models\Role::create(null, $want, self::ROLES[$role],
                'Полномочия в своей организации', true);
            $r = \App\Models\Role::find($id);
        }
        \App\Models\Role::assignScoped($userId, (int)$r['id'], $scope, $by);
    }

    /**
     * Убрать из состава — и снять все ступени на организацию (v5.23).
     *
     * До 5.23 удалялась только строка состава: владелец, убранный из
     * организации, оставался с ролью org_owner в её области и распоряжался ей
     * дальше — роль на организацию членства не спрашивает.
     */
    public static function removeMember(int $orgId, int $userId): void
    {
        \App\Models\Role::revokeAllIn($userId, \App\Core\Scope::org($orgId));
        DB::run('DELETE FROM {org_members} WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
    }

    /** Организации пользователя — для claim `orgs` и профиля. */
    public static function forUser(int $userId): array
    {
        if (!self::ready()) return [];
        $rows = DB::all('SELECT o.* FROM {org_members} m JOIN {orgs} o ON o.id = m.org_id
             WHERE m.user_id = ? AND o.is_active = 1 ORDER BY o.name', [$userId]);
        foreach ($rows as &$row) {
            $row['role'] = self::roleOf((int)$row['id'], $userId);
        }
        unset($row);
        return $rows;
    }

    /**
     * Проекты организации — те, что ей ПРИНАДЛЕЖАТ.
     *
     * Роль, выданная на организацию, действует в каждом из них, а участники
     * входят в них без отдельного доступа (v5.8).
     */
    public static function projects(int $orgId): array
    {
        if (!DB::columnExists('clients', 'org_id')) return [];
        return DB::all('SELECT * FROM {clients} WHERE org_id = ? ORDER BY name', [$orgId]);
    }

    /** Claim для id_token: ["acme:owner", "clients-dept:member"]. */
    public static function claimFor(int $userId): array
    {
        return array_map(fn($o) => $o['slug'] . ':' . $o['role'], self::forUser($userId));
    }

    /* ---------- Вход в порталы организации ---------- */

    /**
     * Организация-владелец портала, если человек в её составе (v5.8).
     *
     * Участник организации входит в её порталы сам: портал организации — её
     * портал, политика портала тут не спрашивается. До 5.8 рядом жил второй
     * путь — «доступ организации к порталу» (org_client_access): он открывал
     * и чужие порталы и копировал роль при входе. Две дороги на одну задачу,
     * и обе дыры 5.6.1 были в нём. Его строки миграция 033 перевела в личные
     * доступы участников.
     *
     * @return array{name:string,slug:string}|null
     */
    public static function ownerMembership(int $userId, int $clientDbId): ?array
    {
        /* Вход не должен зависеть от того, применены ли миграции 005 и 022. */
        if (!self::ready() || !DB::columnExists('clients', 'org_id')) return null;
        $row = DB::row('SELECT o.name, o.slug FROM {clients} c
             JOIN {orgs} o ON o.id = c.org_id AND o.is_active = 1
             JOIN {org_members} m ON m.org_id = o.id AND m.user_id = ?
             WHERE c.id = ? LIMIT 1', [$userId, $clientDbId]);
        return $row ?: null;
    }
}

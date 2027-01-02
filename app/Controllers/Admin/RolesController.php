<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\ErrorPage;
use App\Core\Flash;
use App\Core\View;
use App\Models\Client;
use App\Models\Role;

/** /admin/roles: глобальные и скоуп-роли порталов (§9.2). */
final class RolesController extends AdminBase
{
    public function index(): never
    {
        $this->requirePerm('roles.read');
        $scope = $this->scopeClientIds();
        $roles = Role::all();
        if ($scope !== null) {
            $roles = array_values(array_filter($roles,
                fn($r) => $r['client_id'] !== null && in_array((int)$r['client_id'], $scope, true)));
        }
        /* Сколько людей у каждой роли — одним запросом на весь список.
           Было по запросу на строку: сорок ролей — сорок один запрос. Ролей
           становится больше с каждым подключённым сервисом, то есть эта цена
           растёт ровно там, где растёт установка. */
        $counts = array_column(\App\Core\DB::all(
            'SELECT role_id, COUNT(*) AS n FROM {user_roles} GROUP BY role_id'), 'n', 'role_id');
        foreach ($roles as &$r) {
            $r['users_count'] = (int)($counts[(int)$r['id']] ?? 0);
        }
        unset($r);

        /* Раскладываем по владельцам ЗДЕСЬ, а не в шаблоне: десять сервисов со
           своими ролями превращали страницу в ленту на несколько экранов, где
           системные роли тонули между чужими. Системные — отдельно и всегда на
           виду; роли сервиса — своей группой, свёрнутой по умолчанию. */
        $system = [];
        $byClient = [];
        foreach ($roles as $r) {
            if ($r['client_id'] === null) { $system[] = $r; continue; }
            $byClient[(int)$r['client_id']]['name'] = (string)$r['client_name'];
            $byClient[(int)$r['client_id']]['roles'][] = $r;
        }
        /* Сервисы по алфавиту: порядок «как в базе» меняется от установки к
           установке, и найти нужный в нём нельзя. */
        uasort($byClient, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $mine = $scope === null ? \App\Core\Ladder::levelIn((int)\App\Core\Auth::id(), \App\Core\Scope::system()) : 0;

        View::render('admin/roles', [
            'pageTitle' => t('Роли'),
            'myLevel' => $mine,
            'roles' => $roles,
            'system' => $system,
            'byClient' => $byClient,
            'clients' => $scope === null ? Client::all()
                : array_values(array_filter(Client::all(), fn($c) => in_array((int)$c['id'], $scope, true))),
            'isGlobalAdmin' => $scope === null,
        ]);
    }

    /**
     * Кто с ролями: все, кому выдано больше обычного входа, одним списком (v5.56).
     *
     * «У кого доступ к админке портала» спрашивали, открывая по очереди порталы,
     * организации и людей. Здесь строка — одна выдача: кто, какая роль, где
     * действует, кто и когда выдал. Меняют её по-прежнему в карточке человека.
     */
    public function people(): never
    {
        $this->requirePerm('roles.read');
        $this->requirePerm('users.read');
        $this->requireGlobalAdmin();
        $grants = Role::staff();
        $job = (string)($_GET['job'] ?? '');
        $place = (string)($_GET['place'] ?? '');
        $jobs = $places = [];
        foreach ($grants as $g) {
            $jobs[$g['job']] = \App\Core\RoleCatalog::JOBS[$g['job']];
            $places[$g['place']] = $g['place_name'];
        }
        /* Порядок работ — как в справочнике, от старшей: список фильтра читается
           лестницей, а не случайной очередью выдач. */
        $jobs = array_intersect_key(\App\Core\RoleCatalog::JOBS, $jobs);
        View::render('admin/role_people', [
            'pageTitle' => t('Кто с ролями'),
            'grants' => array_values(array_filter($grants, static fn(array $g): bool
                => ($job === '' || $g['job'] === $job) && ($place === '' || $g['place'] === $place))),
            'total' => count($grants),
            'jobs' => $jobs,
            'places' => $places,
            'job' => $job,
            'place' => $place,
        ]);
    }

    /**
     * Карточка роли: таблица прав и уровень доступа (v4.3).
     *
     * Права показываются сеткой «область × действие» — это ровно rwx, и
     * человек видит всю раскладку разом, а не догадывается по названию роли.
     */
    public function card(string $id): never
    {
        $this->requirePerm('roles.read');
        $this->requireGlobalAdmin();
        $role = Role::find((int)$id);
        if (!$role) ErrorPage::render(404);
        View::render('admin/role_card', [
            'pageTitle' => $role['name'],
            'role' => $role,
            'perms' => Role::permissions((int)$role['id']),
            'usersCount' => Role::usersCount((int)$role['id']),
            /* superadmin — единственная роль без галочек: ему разрешено всё,
               и возможность снять права с себя означала бы запертую систему. */
            'locked' => $role['slug'] === 'superadmin' && $role['client_id'] === null,
        ]);
    }

    public function savePermissions(string $id): never
    {
        $this->requirePerm('roles.write');
        $this->requireGlobalAdmin();
        $role = Role::find((int)$id);
        if (!$role) ErrorPage::render(404);
        if ($role['slug'] === 'superadmin' && $role['client_id'] === null) {
            Flash::error('Права главного администратора не редактируются: снять их с себя значило бы запереть систему.');
            redirect('/admin/roles/' . $role['id']);
        }

        /* v5.7: уровень роли — по лестнице. Роль портала — не выше 70, любая —
           строго ниже ступени того, кто правит, и до правки, и после: иначе
           roles.write поднимал любую роль, в том числе свою, до 99. */
        $where = $role['client_id'] === null ? \App\Core\Scope::system()
            : \App\Core\Scope::client((int)$role['client_id']);
        $mine = \App\Core\Ladder::levelIn((int)\App\Core\Auth::id(), $where);
        $why = \App\Core\Ladder::refusal($mine, (int)($_POST['access_level'] ?? 20), $where)
            ?? \App\Core\Ladder::refusal($mine, (int)($role['access_level'] ?? 0), $where,
                \App\Core\Ladder::rank($role));
        if ($why !== null) {
            Flash::error($why);
            redirect('/admin/roles/' . $role['id']);
        }
        /* v5.10: ступень — со ступеней лестницы. Прежнее число не со ступени
           (65, 75) сохраняется как есть, пока его не сменят: иначе правка
           одних галочек молча меняла бы то, что видят порталы. */
        $to = (int)($_POST['access_level'] ?? 20);
        if (!isset(\App\Core\Ladder::STEPS[$to]) && $to !== (int)($role['access_level'] ?? 0)) {
            Flash::error(t('Такой ступени нет.'));
            redirect('/admin/roles/' . $role['id']);
        }

        /* Роль портала прав в SSO не несёт никогда (ROLES.md §4): галочек у неё
           на экране нет, и подставленные в запрос — не принимаются. */
        $sent = $role['client_id'] !== null ? []
            : array_values(array_filter((array)($_POST['perms'] ?? []), 'is_string'));
        /* v5.43: название и описание своей роли правятся здесь же, той же
           кнопкой. Раньше их не правил никто: опечатка в названии оставалась
           навсегда — только удалить роль и завести заново, сняв её со всех.
           Встроенные не переименовываются: их имена переводятся по словарю. */
        if (!$role['is_system'] && isset($_POST['name'])) {
            $name = trim((string)$_POST['name']);
            if ($name === '' || mb_strlen($name) > 120) {
                Flash::error(t('Название роли: от 1 до 120 символов.'));
                redirect('/admin/roles/' . $role['id']);
            }
            $descr = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);
            Role::rename((int)$role['id'], $name, $descr !== '' ? $descr : null);
        }
        $perms = \App\Core\Permission::withImplied($sent);
        Role::setPermissions((int)$role['id'], $perms);
        Role::setLevel((int)$role['id'], (int)($_POST['access_level'] ?? 20));

        Audit::log('admin.role.permissions', ['meta' => [
            'role' => $role['slug'], 'perms' => $perms,
            'level' => (int)($_POST['access_level'] ?? 20),
        ]]);
        /* Дописанное чтение показываем, а не скрываем: человек должен понимать,
           почему галочек стало больше, чем он поставил. */
        $added = array_values(array_diff($perms, $sent));
        /* v5.43: у роли портала прав нет — «права сохранены» про неё неправда.
           Сохраняется ступень, о ней и говорим. */
        if ($role['client_id'] !== null) {
            Flash::success(t('Сохранено. Ступень роли: :n.', ['n' => (int)($_POST['access_level'] ?? 20)]));
            redirect('/admin/roles/' . $role['id']);
        }
        Flash::success($added === []
            ? t('Права роли сохранены.')
            : t('Права сохранены. Добавлено чтение области, без которого изменение не имеет смысла: :list.', ['list' => implode(', ', $added)]));
        redirect('/admin/roles/' . $role['id']);
    }

    public function create(): never
    {
        $this->requirePerm('roles.write');
        $clientDbId = (int)($_POST['client_id'] ?? 0) ?: null;
        if ($clientDbId === null) {
            $this->requireGlobalAdmin();
        } else {
            $this->assertClientScope($clientDbId);
            if (!Client::find($clientDbId)) ErrorPage::render(404);
        }
        $slug = strtolower(trim((string)($_POST['slug'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        /* v5.43: то же правило, что у роли, заведённой по сообщению портала
           (role_adopt): с точкой и до 64. Было два правила на одно имя, и
           «blog.editor», который портал присылал сам, руками завести было нельзя. */
        if (!preg_match('~^[a-z0-9._-]{2,64}$~', $slug) || $name === '') {
            Flash::error(t('Машинное имя: 2–64 символа (a-z, 0-9, точка, -, _); название обязательно.'));
            redirect(back_to('/admin/roles'));
        }
        if (Role::findBySlug($slug, $clientDbId)) {
            Flash::error(t('Такая роль уже есть в этом скоупе.'));
            redirect(back_to('/admin/roles'));
        }
        /* v5.16: ступень выбирают сразу, при создании. Раньше роль рождалась
           с уровнем по слагу (незнакомый — 20), и чтобы сделать её, скажем,
           редактором, надо было открыть карточку и выставить ступень вторым
           шагом. Правило то же, что в карточке: потолок этажа и строго ниже
           своей ступени (Ladder::refusal). Без поля — по слагу, как раньше. */
        $where = $clientDbId !== null ? \App\Core\Scope::client($clientDbId) : \App\Core\Scope::system();
        $level = null;
        if (isset($_POST['access_level']) && $_POST['access_level'] !== '') {
            $level = (int)$_POST['access_level'];
            $why = !isset(\App\Core\Ladder::STEPS[$level]) ? t('Такой ступени нет.')
                : \App\Core\Ladder::refusal(\App\Core\Ladder::levelIn((int)\App\Core\Auth::id(), $where), $level, $where);
            if ($why !== null) {
                Flash::error($why);
                redirect(back_to('/admin/roles'));
            }
        } elseif ($clientDbId !== null) {
            $level = \App\Core\RoleCatalog::levelForIncoming($slug);
        }
        $rid = Role::create($clientDbId, $slug, $name, trim((string)($_POST['description'] ?? '')) ?: null);
        if ($level !== null) Role::setLevel($rid, $level);
        if ($clientDbId !== null) Role::setPermissions($rid, []);   // роль портала прав SSO не несёт
        Audit::log('admin.role.create', ['client' => $clientDbId, 'meta' => ['slug' => $slug]]);
        Flash::success(t('Роль создана.'));
        redirect(back_to('/admin/roles'));
    }

    public function delete(string $id): never
    {
        $this->requirePerm('roles.delete');
        $role = Role::find((int)$id);
        if (!$role) ErrorPage::render(404);
        if ($role['client_id'] === null) {
            $this->requireGlobalAdmin();
        } else {
            $this->assertClientScope((int)$role['client_id']);
        }
        if (!Role::delete((int)$role['id'])) {
            Flash::error(t('Системные роли (:slug) не удаляются.', ['slug' => $role['slug']]));
        } else {
            Audit::log('admin.role.delete', ['client' => $role['client_id'] !== null ? (int)$role['client_id'] : null,
                'meta' => ['slug' => $role['slug']]]);
            Flash::success(t('Роль удалена.'));
        }
        /* v5.43: удаляют и из карточки роли, а вернуться в неё уже нельзя —
           её нет. Без адреса возврата идём туда, где роль жила: роль
           портала — к ролям портала. */
        redirect(back_to($role['client_id'] !== null
            ? '/admin/clients/' . (int)$role['client_id'] . '/roles' : '/admin/roles'));
    }
}

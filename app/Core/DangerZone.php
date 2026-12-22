<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Опасная зона: необратимое действие за отдельной страницей и паролем (v4.2).
 *
 * Появилась для удаления портала, но механизм от портала не зависит и потому
 * живёт здесь: организации, а завтра что-нибудь ещё, нуждаются ровно в том же.
 * Копировать проверку по контроллерам — верный способ однажды забыть её в
 * одном из них, и именно там, где она нужнее всего.
 *
 * Область (`scope`) — строка вида `client:5`, `org:3`. Открытая зона привязана
 * к конкретному объекту: подтвердив пароль ради одного портала, человек не
 * должен получить открытую дверь ко всем остальным.
 */
final class DangerZone
{
    /** Сколько живёт открытая зона. Десять минут — на одно осознанное действие. */
    public const TTL = 600;

    /** Сколько попыток пароля до блокировки. Перебор здесь не отличается от входа. */
    private const ATTEMPTS = 5;
    private const ATTEMPTS_WINDOW = 900;

    public static function unlocked(string $scope): bool
    {
        /* v5.48: открытая зона — за человеком, а не за браузером. PHP-сессия
           переживает выход (Auth::logout меняет её id, данные остаются), и
           второй, вошедший в том же браузере в эти десять минут, получал
           зону открытой — без своего пароля. */
        $z = $_SESSION['danger_zone'][$scope] ?? null;
        return is_array($z) && (int)($z['uid'] ?? 0) === (int)(Auth::realUser()['id'] ?? -1)
            && (int)($z['until'] ?? 0) > time();
    }

    /**
     * Проверить пароль и открыть зону.
     *
     * Пароль спрашиваем не для красоты: сессия админа живёт часами, и от чужой
     * открытой вкладки CSRF-токен не защищает. Аккаунт без пароля (вход только
     * по passkey или соцсети) зону не открывает — иначе проверка стала бы
     * необязательной для тех, у кого её нет.
     *
     * @return array{ok: bool, error: string}
     */
    public static function unlock(string $scope, #[\SensitiveParameter] string $password): array
    {
        RateLimiter::guard('danger:' . (Auth::id() ?? 0), self::ATTEMPTS, self::ATTEMPTS_WINDOW);

        $me = Auth::realUser();
        if (!$me) return ['ok' => false, 'error' => t('Сессия истекла — войдите заново.')];
        /* v5.48: тот же механизм, что у удаления аккаунта и смены почты
           (Auth::confirmed, 5.45): нет пароля — подтверждает недавний вход.
           Раньше админ, вошедший ключом или через соцсеть, получал «задайте
           пароль»: пароль, который по правилам проекта необязателен, здесь
           становился обязательным. */
        if (empty($me['password_hash']) && !Auth::fresh()) {
            return ['ok' => false, 'error' => t('Войдите заново — после входа есть :n минут.', ['n' => Auth::FRESH_MINUTES])];
        }
        if (!Auth::confirmed($me, $password)) {
            Audit::log('danger.denied', ['meta' => ['scope' => $scope]]);
            return ['ok' => false, 'error' => t('Пароль не подошёл.')];
        }

        $_SESSION['danger_zone'][$scope] = ['uid' => (int)$me['id'], 'until' => time() + self::TTL];
        Audit::log('danger.open', ['meta' => ['scope' => $scope]]);
        return ['ok' => true, 'error' => ''];
    }

    /** Закрыть зону: после выполненного действия открытая дверь ни к чему. */
    public static function close(string $scope): void
    {
        unset($_SESSION['danger_zone'][$scope]);
    }
}

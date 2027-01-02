<?php
/**
 * Сторож порталов (v5.60): упал сайт — владелец узнаёт за десять минут.
 *
 * Сайты поднимаются здесь же, встроенным сервером PHP. Проверяется решение
 * (две неудачи подряд, одно письмо на поломку, письмо о возвращении) и то, что
 * ошибкой считается: 500 и тишина — да, 403 и 404 — нет.
 *
 * Запуск: php tests/portal_watch.php  (SSO-сервер не нужен)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Controllers\Admin\DashboardController;
use App\Core\DB;
use App\Core\PortalWatch;
use App\Core\Setting;
use App\Models\Client;

$passed = 0;
$failed = 0;
$stamp = bin2hex(random_bytes(3));
$clients = [];
$saved = (string)Setting::get('portal.watch', '');
$active = array_column(DB::all('SELECT id FROM {clients} WHERE is_active = 1'), 'id');

$dir = sys_get_temp_dir() . '/watch-site-' . getmypid();
@mkdir($dir, 0777, true);
file_put_contents("$dir/index.php", '<?php $c = (int)@file_get_contents(__DIR__ . "/code"); http_response_code($c ?: 200); echo str_repeat("портал ", 5000);');
$free = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr((string)stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
};
$port = $free();
$dead = $free();
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(50000);

try {
    echo "\n── Что считать поломкой ──\n";
    ok(PortalWatch::why(200, 0) === '' && PortalWatch::why(302, 0) === '', 'открылся или переадресовал — отвечает');
    ok(PortalWatch::why(403, 0) === '' && PortalWatch::why(404, 0) === '', '403 и 404 — ответ живого сервера, а не поломка');
    ok(PortalWatch::why(502, 0) !== '' && PortalWatch::why(0, CURLE_COULDNT_CONNECT) !== '' && PortalWatch::why(0, 60) !== '',
        'ошибка сервера, тишина и негодный сертификат — поломка');

    echo "\n── Решение ──\n";
    [$s1, $f1] = PortalWatch::judge([], [7 => 'не ответил вовремя', 8 => ''], '2027-01-02 10:00:00');
    ok($f1 === [] && !$s1[7]['down'], 'одна неудача — ещё не поломка: так роняет сайт любая выкладка');
    [$s2, $f2] = PortalWatch::judge($s1, [7 => 'не ответил вовремя', 8 => ''], '2027-01-02 10:05:00');
    ok(array_keys($f2) === [7] && $s2[7]['since'] === '2027-01-02 10:00:00', 'вторая подряд — поломка, и считается она с первой');
    [$s3, $f3] = PortalWatch::judge($s2, [7 => 'не ответил вовремя', 8 => ''], '2027-01-02 10:10:00');
    ok($f3 === [] && $s3[7]['down'], 'третья — не повод писать снова');
    [$s4, $f4, $r4] = PortalWatch::judge($s3, [7 => '', 8 => ''], '2027-01-02 10:15:00');
    ok($f4 === [] && array_keys($r4) === [7] && !$s4[7]['down'], 'ожил — письмо об этом, и отсчёт с нуля');
    [$s5] = PortalWatch::judge($s1, [7 => '', 8 => ''], '2027-01-02 10:05:00');
    [, $f6] = PortalWatch::judge($s5, [7 => 'не ответил вовремя'], '2027-01-02 10:10:00');
    ok($f6 === [], 'неудачи вразбивку не складываются');

    echo "\n── Проход по сайтам ──\n";
    DB::run('UPDATE {clients} SET is_active = 0');
    foreach (['live' => $port, 'dead' => $dead] as $slug => $p) {
        [$id] = Client::create(['name' => "Сторож $slug $stamp", 'slug' => "watch-$slug-$stamp",
            'base_url' => "http://127.0.0.1:$p", 'redirect_uris' => ["http://127.0.0.1:$p/cb"],
            'post_logout_uris' => ["http://127.0.0.1:$p/"], 'backchannel_uri' => null,
            'is_trusted' => 1, 'access_policy' => 'open']);
        $clients[$slug] = (int)$id;
    }
    Setting::delete('portal.watch');
    Setting::delete('notify.admin.at.portal.down');
    Setting::delete('notify.admin.at.portal.up');
    /* Соседняя проверка могла сохранить форму «Уведомлений» и выключить их. */
    Setting::delete('notify.admin.portal.down');
    Setting::delete('notify.admin.portal.up');
    ok(\App\Core\AdminNotify::enabled('portal.down') && \App\Core\AdminNotify::enabled('portal.up'), 'включён без настройки');
    $mails = static fn(): int => (int)DB::val('SELECT COUNT(*) FROM {mail_queue}');
    $before = $mails();
    PortalWatch::run();
    ok(PortalWatch::down($clients['dead']) === null && $mails() === $before, 'первый проход — тихо');
    PortalWatch::run();
    $fell = PortalWatch::down($clients['dead']);
    ok($fell !== null && $fell['why'] === t('не принимает соединения'), 'второй — портал лежит, и причина словами', json_encode($fell, JSON_UNESCAPED_UNICODE));
    ok(PortalWatch::down($clients['live']) === null, 'живой сосед не задет');
    ok($mails() > $before, 'владельцу ушло письмо', (string)($mails() - $before));
    $after = $mails();
    PortalWatch::run();
    ok($mails() === $after, 'и больше писем о той же поломке нет');
    $att = DashboardController::attention([], 0, 7);
    ok(($att[0]['level'] ?? '') === 'fail' && str_contains((string)($att[0]['title'] ?? ''), "Сторож dead $stamp"),
        'на дашборде — первой строкой', json_encode($att, JSON_UNESCAPED_UNICODE));

    file_put_contents("$dir/code", '500');
    Client::update($clients['dead'], ['base_url' => "http://127.0.0.1:$port"]);
    PortalWatch::run();
    PortalWatch::run();
    ok(PortalWatch::down($clients['dead']) !== null && PortalWatch::down($clients['live']) === null, 'все порталы молчат разом — состояние не меняется: виновата может быть наша сеть');
    file_put_contents("$dir/code", '200');
    PortalWatch::run();
    ok(PortalWatch::down($clients['dead']) === null && $mails() > $after, 'ожил — владельцу ушло второе письмо');
} finally {
    proc_terminate($proc);
    foreach ($clients as $id) DB::run('DELETE FROM {clients} WHERE id = ?', [$id]);
    foreach ($active as $id) DB::run('UPDATE {clients} SET is_active = 1 WHERE id = ?', [(int)$id]);
    $saved !== '' ? Setting::set('portal.watch', $saved) : Setting::delete('portal.watch');
    @unlink("$dir/index.php"); @unlink("$dir/code"); @rmdir($dir);
}

echo "\nПройдено: $passed, провалено: $failed\n";
exit($failed === 0 ? 0 : 1);

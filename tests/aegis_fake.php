<?php
/**
 * Поддельный сторож сервера для tests/aegis_bridge.php (v5.27).
 *
 * Роутер встроенного сервера: каждый запрос пишет строкой JSON в журнал, а
 * ответ берёт из файла режима — проверка меняет режим между запросами, не
 * перезапуская сервер. Режим: advice, banned, sleep_ms, status.
 */
$dir = __DIR__ . '/tmp';
$mode = json_decode((string)@file_get_contents($dir . '/aegis-mode.json'), true) ?: [];
file_put_contents($dir . '/aegis-fake.log', json_encode([
    'path' => (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
    'auth' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
    'body' => json_decode((string)file_get_contents('php://input'), true),
], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

if (!empty($mode['sleep_ms'])) usleep((int)$mode['sleep_ms'] * 1000);
http_response_code((int)($mode['status'] ?? 200));
header('Content-Type: application/json');
if (str_ends_with((string)$_SERVER['REQUEST_URI'], '/v1/events')) { http_response_code(202); return true; }
echo json_encode(['ip' => '', 'score' => 64, 'level' => 'watch', 'advice' => $mode['advice'] ?? 'allow',
    'reasons' => [], 'banned' => !empty($mode['banned']), 'own' => false, 'bot' => '', 'bot_kind' => '']);
return true;

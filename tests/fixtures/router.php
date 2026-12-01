<?php
/**
 * Router untuk server uji PHP built-in (php -S).
 * Menyediakan endpoint untuk menguji semua fitur proxy.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = file_get_contents('php://input');

header('X-Test-Server: fixture');
header('X-Test-Method: ' . $method);

switch ($path) {
    case '/json':
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true,
            'method' => $method,
            'query' => $_GET,
            'body' => $body,
            'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
            'time' => date(DATE_ATOM),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return;

    case '/echo':
        header('Content-Type: text/plain; charset=utf-8');
        echo 'METHOD=' . $method . "\n";
        echo 'CONTENT_TYPE=' . ($_SERVER['CONTENT_TYPE'] ?? '') . "\n";
        echo 'BODY=' . $body . "\n";
        echo 'HOST=' . ($_SERVER['HTTP_HOST'] ?? '') . "\n";
        return;

    case '/redirect':
        header('Location: /json', true, 302);
        return;

    case '/chunked':
        header('Content-Type: text/plain; charset=utf-8');
        header('Transfer-Encoding: chunked');
        for ($i = 1; $i <= 5; $i++) {
            $chunk = "potongan-{$i}\n";
            echo dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n";
            flush();
            usleep(50000);
        }
        echo "0\r\n\r\n";
        return;

    case '/big':
        $size = (int) ($_GET['size'] ?? 1048576);
        $size = max(1, min($size, 20 * 1024 * 1024));
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $size);
        $chunk = str_repeat('A', 8192);
        $sent = 0;
        while ($sent < $size) {
            $take = min(8192, $size - $sent);
            echo substr($chunk, 0, $take);
            $sent += $take;
        }
        return;

    case '/slow':
        header('Content-Type: text/plain');
        echo "mulai\n";
        flush();
        sleep(2);
        echo "selesai\n";
        return;

    case '/cookie':
        setcookie('uji', 'kopi', ['path' => '/']);
        header('Content-Type: application/json');
        echo json_encode(['cookie' => $_COOKIE]);
        return;

    case '/status':
        http_response_code((int) ($_GET['code'] ?? 200));
        header('Content-Type: application/json');
        echo json_encode(['code' => http_response_code()]);
        return;

    default:
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><title>Fixture</title><h1>Halo dari fixture PHP</h1>';
        echo '<p>Path: ' . htmlspecialchars($path) . '</p>';
        echo '<p>Method: ' . htmlspecialchars($method) . '</p>';
        echo '<p>Body: ' . htmlspecialchars($body) . '</p>';
}

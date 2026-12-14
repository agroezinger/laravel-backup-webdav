<?php

// Minimal WebDAV server for the tests: php -S 127.0.0.1:PORT webdav-server.php, files go to $DAV_ROOT.
// A file named "fail" in the root makes every PUT answer 503.

$root = getenv('DAV_ROOT');
$path = $root.rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'u' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'p') {
    http_response_code(401);
    exit;
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'MKCOL':
        http_response_code(is_dir($path) ? 405 : (@mkdir($path) ? 201 : 409));
        break;
    case 'PUT':
        if (is_file($root.'/fail')) {
            http_response_code(503);
            break;
        }
        file_put_contents($path, file_get_contents('php://input'));
        file_put_contents($root.'/puts.log', basename($path)."\n", FILE_APPEND);
        http_response_code(201);
        break;
    case 'HEAD':
        if (! is_file($path)) {
            http_response_code(404);
            break;
        }
        header('Content-Length: '.filesize($path));
        break;
    default:
        http_response_code(405);
}

<?php

// Minimal WebDAV server for the tests: php -S 127.0.0.1:PORT webdav-server.php, files go to $DAV_ROOT.
// A file named "fail" in the root makes every PUT answer 503, "fail-METHOD" does that for another method.

$root = getenv('DAV_ROOT');
$path = $root.rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'u' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'p') {
    http_response_code(401);
    exit;
}

if (is_file($root.'/fail-'.$_SERVER['REQUEST_METHOD'])) {
    http_response_code(503);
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
    case 'PROPFIND':
        if (! file_exists($path)) {
            http_response_code(404);
            break;
        }
        http_response_code(207);
        $url = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
        echo '<?xml version="1.0"?><D:multistatus xmlns:D="DAV:">';
        foreach (['', ...array_diff(scandir($path), ['.', '..'])] as $name) {
            $file = rtrim($path, '/').($name === '' ? '' : '/'.$name);
            $href = $url.'/'.rawurlencode($name).(is_dir($file) && $name !== '' ? '/' : '');
            echo "<D:response><D:href>{$href}</D:href><D:propstat><D:prop>",
            is_dir($file) ? '<D:resourcetype><D:collection/></D:resourcetype>' : '<D:resourcetype/><D:getcontentlength>'.filesize($file).'</D:getcontentlength>',
            '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>';
        }
        echo '</D:multistatus>';
        break;
    case 'MOVE':
        $target = $root.rawurldecode(parse_url($_SERVER['HTTP_DESTINATION'], PHP_URL_PATH));
        http_response_code(! is_file($path) ? 404 : (@rename($path, $target) ? 201 : 409));
        break;
    case 'DELETE':
        http_response_code((is_dir($path) ? rmdir($path) : is_file($path) && unlink($path)) ? 204 : 404);
        break;
    default:
        http_response_code(405);
}

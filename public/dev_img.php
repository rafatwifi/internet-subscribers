<?php

$key = isset($_GET['k']) ? (string) $_GET['k'] : '';
$files = array(
    'mimosa' => 'mimosa.jpg',
    'sector' => 'sector.jpg',
    'powerbeam' => 'powerbeam.jpg',
    'mikrotik' => 'mikrotik.jpg',
    'switch' => 'switch.png',
);
if (!isset($files[$key])) {
    $key = 'sector';
}
$file = __DIR__ . '/assets/devices/' . $files[$key];
if (!is_file($file)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}
$mtime = filemtime($file);
$etag = '"' . md5($key . '|' . $mtime . '|' . filesize($file)) . '"';
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . ($ext === 'png' ? 'image/png' : 'image/jpeg'));
header('Cache-Control: public, max-age=31536000, immutable');
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
$inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) : '';
if ($inm === $etag) {
    header('HTTP/1.1 304 Not Modified');
    exit;
}
header('Content-Length: ' . filesize($file));
readfile($file);

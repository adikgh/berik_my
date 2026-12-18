<?php
// Own-domain proxy for the QR menu: put this file and .htaccess in the company domain's own folder
// (for example bes-barmak.kz/httpdocs). Every request is passed to the QR menu site, which sees the
// company's domain in X-Berik-Host and shows only that company's menu. Works on PHP 7.4 and 8.1.

$UP = getenv('BERIK_UP') ?: 'https://qrb.gprog.kz'; // the QR menu site (my.berik.c on live)

if (!function_exists('curl_init')) { http_response_code(500); exit('curl is off'); }

$host = strtolower(preg_replace('~:\d+$~', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
// Never proxy the menu site to itself (this folder is also in the my.berik.c repo)
if (isset($_SERVER['HTTP_X_BERIK_HOST']) || preg_match('~(^|\.)berik\.c$|^(www|berik|myb|qrb|admb|posb|posm|dlvb|dstb|ktcb|devb)\.gprog\.kz$|^gprog\.kz$~', $host)) { http_response_code(404); exit; }
$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
if ($uri === '' || $uri[0] !== '/') $uri = '/' . $uri;
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$self = ($https ? 'https://' : 'http://') . $host;

$send = [
	'X-Berik-Host: ' . $host,
	'X-Forwarded-For: ' . ($_SERVER['REMOTE_ADDR'] ?? ''),
	'X-Forwarded-Proto: ' . ($https ? 'https' : 'http'),
];
foreach (['HTTP_COOKIE' => 'Cookie', 'HTTP_USER_AGENT' => 'User-Agent', 'HTTP_ACCEPT' => 'Accept',
	'HTTP_ACCEPT_LANGUAGE' => 'Accept-Language', 'CONTENT_TYPE' => 'Content-Type',
	'HTTP_X_REQUESTED_WITH' => 'X-Requested-With', 'HTTP_REFERER' => 'Referer'] as $k => $n) {
	if (isset($_SERVER[$k]) && $_SERVER[$k] !== '') {
		$v = (string)$_SERVER[$k];
		if ($n === 'Referer') $v = str_replace($self, $UP, $v);
		$send[] = $n . ': ' . $v;
	}
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$ch = curl_init($UP . $uri);
curl_setopt_array($ch, [
	CURLOPT_CUSTOMREQUEST  => $method,
	CURLOPT_HTTPHEADER     => $send,
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_FOLLOWLOCATION => false,
	CURLOPT_ENCODING       => '',
	CURLOPT_CONNECTTIMEOUT => 10,
	CURLOPT_TIMEOUT        => 60,
]);
if (!in_array($method, ['GET', 'HEAD'], true)) curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents('php://input'));

$keep = ['content-type', 'location', 'set-cookie', 'cache-control', 'expires', 'last-modified', 'content-disposition'];
$out = [];
curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $line) use (&$out, $keep, $UP, $self) {
	$p = strpos($line, ':');
	if ($p === false) { if (preg_match('~^HTTP/~', $line)) $out = []; return strlen($line); }
	$name = strtolower(trim(substr($line, 0, $p)));
	$val  = trim(substr($line, $p + 1));
	if (!in_array($name, $keep, true)) return strlen($line);
	if ($name === 'location') $val = str_replace($UP, $self, $val);
	if ($name === 'set-cookie') $val = preg_replace('~;\s*domain=[^;]*~i', '', $val);
	$out[] = [$name, $val];
	return strlen($line);
});

$body = curl_exec($ch);
if ($body === false) { http_response_code(502); exit('Menu is not reachable now'); }
http_response_code((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
curl_close($ch);

foreach ($out as $h) header(ucwords($h[0], '-') . ': ' . $h[1], $h[0] !== 'set-cookie');
if ($method !== 'HEAD') echo $body;

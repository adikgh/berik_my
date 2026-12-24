<?php
// Мекеменің клиент программасына арналған API (Flutter, репо nevada_mob). База, баға, стоп-лист, тапсырыс ережесі
// сайттағы мәзірмен ортақ (config/shop.php), бөлек көшірме жоқ. Сұрау: /api/?a=<әрекет>&c=<company id не slug>, жауап JSON.
// Кіру: a=code (телефон) → WhatsApp код → a=verify → token; пароль болса a=login. Сосын Authorization: Bearer <token>.
declare(strict_types=1);
ini_set('display_errors', '0');
ob_start();
$api_c = (string)($_GET['c'] ?? '');
unset($_GET['c']); // сайттағы ?c= бағыттауы (remember_company) API-ге араласпасын
define('CLIENT_API', 1);
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/notify.php';
require_once __DIR__ . '/../config/login_code.php';
require_once __DIR__ . '/../config/xpay.php';
require_once __DIR__ . '/../config/game.php';

const API_TTL = 86400 * 365;

function out(array $r, int $code = 200): void {
	while (ob_get_level()) ob_end_clean();
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}
function fail(string $err, string $msg = '', int $code = 400): void { out(['ok' => false, 'error' => $err, 'msg' => $msg], $code); }

set_exception_handler(function ($e) {
	error_log('client api: ' . $e->getMessage() . ' @' . $e->getLine());
	fail('server', '', 500);
});

$raw = json_decode((string)file_get_contents('php://input'), true);
$in = is_array($raw) ? $raw : [];
$a = (string)($_GET['a'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// ---------- мекеме ----------
$c = ctype_digit($api_c) ? company_by_id((int)$api_c) : company_by_link($api_c);
if (!$c) fail('company', '', 404);
$cid = (int)$c['id'];
$set = menu_set($cid);
if (!$set['is_on']) fail('closed', '', 403);
if (session_status() === PHP_SESSION_ACTIVE && $a !== 'pay') session_write_close();

// ---------- қолтаңба ----------
function api_sig(string ...$p): string { return hash_hmac('sha256', 'client-api|' . implode('|', $p), code_key()); }
function api_user(int $uid): ?array {
	$q = db()->prepare('SELECT id, name, phone, password FROM user WHERE id = ? AND locked IS NULL');
	$q->execute([$uid]);
	return $q->fetch() ?: null;
}
// Парольдің ізі қолтаңбаға кіреді: пароль ауысса, бұрынғы токендер жарамсыз
function pass_mark(array $u): string { return substr(hash('sha256', (string)$u['password']), 0, 16); }
function api_token(array $u): string {
	$exp = time() + API_TTL;
	return $u['id'] . '.' . $exp . '.' . api_sig('tok', (string)$u['id'], (string)$exp, pass_mark($u));
}
function phone_in(array $in): string {
	$p = phone10((string)($in['phone'] ?? ''));
	if (strlen($p) !== 10 || $p[0] !== '7') fail('phone');
	return $p;
}
// Осы мекеменің клиент жазбасы. last_dt тек тапсырыста өзгереді, сондықтан client_for() мұнда қолданылмайды
function client_row(int $cid, array $u): array {
	$q = db()->prepare('SELECT * FROM company_client WHERE company_id = ? AND phone = ? LIMIT 1');
	$q->execute([$cid, $u['phone']]);
	if ($r = $q->fetch()) {
		if (empty($r['user_id'])) db()->prepare('UPDATE company_client SET user_id = ? WHERE id = ?')->execute([(int)$u['id'], (int)$r['id']]);
		return $r;
	}
	db()->prepare('INSERT IGNORE INTO company_client (company_id, user_id, phone, name) VALUES (?, ?, ?, ?)')
		->execute([$cid, (int)$u['id'], $u['phone'], trim((string)$u['name']) !== '' && $u['name'] !== 'Қонақ' ? $u['name'] : null]);
	$q->execute([$cid, $u['phone']]);
	return $q->fetch() ?: [];
}
function limit(string $key, int $n, int $sec): void {
	if (!notify_admin()) return;
	if (rl_over($key, $n, $sec)) fail('limit', '', 429);
	rl_hit($key);
}

$me = null;
$hdr = (string)(($_SERVER['HTTP_AUTHORIZATION'] ?? '') ?: ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '') ?: ($_SERVER['HTTP_X_TOKEN'] ?? ''));
$tok = explode('.', trim((string)preg_replace('/^Bearer\s+/i', '', $hdr)));
if (count($tok) === 3 && (int)$tok[1] > time() && ($u = api_user((int)$tok[0])) && hash_equals(api_sig('tok', $tok[0], $tok[1], pass_mark($u)), $tok[2])) $me = $u;
elseif ($hdr !== '') fail('auth', '', 401);
function need_me(): array { global $me; if (!$me) fail('auth', '', 401); return $me; }

function ord_key(int $oid): string { return substr(api_sig('order', (string)$oid), 0, 24); }

function order_out(array $o, bool $full = false): array {
	$r = ['id' => (int)$o['id'], 'key' => ord_key((int)$o['id']), 'num' => order_no($o), 'status' => (int)$o['order_status'], 'type' => (int)$o['order_type'],
		'total' => (int)$o['total'], 'delivery' => (int)$o['pay_delivery'], 'dt' => date('c', strtotime((string)$o['ins_dt'])), 'address' => (string)$o['address']];
	$q = db()->prepare("SELECT op.product_id id, op.quantity q, op.price, COALESCE(NULLIF(p.name_kz, ''), p.name_ru) name FROM retail_orders_products op LEFT JOIN product p ON p.id = op.product_id WHERE op.order_id = ? ORDER BY op.id");
	$q->execute([(int)$o['id']]);
	$r['items'] = array_map(fn($i) => ['id' => (int)$i['id'], 'q' => (int)$i['q'], 'price' => (int)$i['price'], 'name' => plain((string)$i['name'])], $q->fetchAll());
	if ($full) {
		$q = db()->prepare("SELECT new_value st, ins_dt FROM retail_orders_log WHERE order_id = ? AND field = 'status' ORDER BY id");
		$q->execute([(int)$o['id']]);
		$r['log'] = array_map(fn($l) => ['st' => (int)$l['st'], 'dt' => date('c', strtotime((string)$l['ins_dt']))], $q->fetchAll());
	}
	return $r;
}
function plain(string $s): string { return trim(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')); }
function abs_url(string $u): string { return strpos($u, '//') === 0 ? 'https:' . $u : $u; }
function me_out(array $u, array $cl): array {
	$name = trim((string)$u['name']);
	return ['id' => (int)$u['id'], 'name' => $name === 'Қонақ' ? '' : $name, 'phone' => (string)$u['phone'], 'addresses' => addr_split($cl['addresses'] ?? '')];
}

switch ($a) {

// ---------- мәзір мен мекеме баптауы (кірусіз) ----------
case 'menu':
	$br = branches($cid);
	$bid = (int)($_GET['b'] ?? 0);
	if (!in_array($bid, array_map(fn($b) => (int)$b['id'], $br), true)) $bid = (int)($br[0]['id'] ?? 0);
	$cats = menu_items($cid, branch_menu_on($c) ? $bid : 0);
	$ru = [];
	if ($cats) {
		$q = db()->query('SELECT p.id, p.name_ru FROM product p WHERE p.catalog_id IN (' . implode(',', array_keys($cats)) . ") AND p.arh = 0 AND p.name_ru <> ''");
		foreach ($q as $r) $ru[(int)$r['id']] = plain((string)$r['name_ru']);
		$q = db()->query('SELECT id, name_ru FROM product_catalog WHERE id IN (' . implode(',', array_keys($cats)) . ')');
		$cru = $q->fetchAll(PDO::FETCH_KEY_PAIR);
	}
	$out = [];
	foreach ($cats as $id => $k) {
		$items = []; $seen = [];
		foreach ($k['items'] as $i) {
			$key = mb_strtolower($i['name']) . '|' . $i['price'];
			if (isset($seen[$key])) continue; // кассада бір тағам екі рет енгізілген болса, клиентке бірі ғана көрінеді
			$seen[$key] = 1;
			$items[] = ['id' => $i['id'], 'name' => $i['name'], 'ru' => $ru[$i['id']] ?? $i['name'], 'desc' => $i['desc'], 'price' => $i['price'], 'img' => abs_url($i['img']), 'stop' => $i['stop']];
		}
		$out[] = ['id' => $id, 'name' => $k['name'], 'ru' => plain((string)($cru[$id] ?? '')) ?: $k['name'], 'icon' => $k['icon'], 'items' => $items];
	}
	// Соңғы 30 күнде ең көп алынғаны
	$q = db()->prepare("SELECT op.product_id FROM retail_orders o JOIN retail_orders_products op ON op.order_id = o.id AND op.price > 0
		WHERE o.company_id = ? AND o.ins_dt > ? AND o.paid = 1 AND o.order_status NOT IN (5, 6, 10) GROUP BY op.product_id ORDER BY SUM(op.quantity) DESC LIMIT 40");
	$q->execute([$cid, date('Y-m-d H:i:s', time() - 30 * 86400)]);
	$ids = [];
	foreach ($out as $k) foreach ($k['items'] as $i) $ids[$i['id']] = 1;
	$top = array_values(array_filter(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), fn($i) => isset($ids[$i])));
	$s2 = menu_set_b($set, $c, $bid);
	$look = menu_look($set);
	$xc = xpay_cfg($cid);
	$g = game::cfg($cid);
	out(['ok' => true, 'company' => ['id' => $cid, 'name' => (string)$c['name'], 'accent' => $look['accent'], 'note' => plain((string)$set['note'])],
		'branches' => array_map(fn($b) => ['id' => (int)$b['id'], 'name' => (string)$b['name'], 'address' => (string)$b['address']], $br), 'branch' => $bid,
		'types' => array_keys(menu_types($c, $set, false, $bid)), 'delivery' => (int)branch_ot($c, $bid)['delivery_price'], 'min' => (int)$s2['min_sum'],
		'zones' => array_map(fn($z) => ['id' => (int)$z['id'], 'name' => (string)$z['name'], 'price' => (int)$z['price']], zones($cid, $bid)),
		'pay' => $xc ? xpay_opts($xc) : null, 'cats' => $out, 'top' => array_slice($top, 0, 10), 'recommend' => menu_recommend($cid, $cats),
		'game' => $g ? ['per' => (int)$g['per'], 'wheel' => array_map(fn($w) => (int)$w[0], $g['wheel']), 'daily' => $g['daily'],
			'rewards' => array_map(fn($r) => ['id' => (int)$r['id'], 'points' => (int)$r['points'], 'product_id' => (int)$r['product_id'], 'name' => plain((string)$r['name']), 'cat' => plain((string)$r['cat']), 'img' => abs_url(img_url($r['img']))], game::rewards($cid))] : null,
		'levels' => array_map(fn($l) => ['n' => $l['n'], 'key' => $l['k'], 'x' => $l['x']], game::LEVELS),
		'code' => notify_on()]);

// ---------- кіру ----------
case 'code':
	if (!$post) fail('method', '', 405);
	$phone = phone_in($in);
	if (!notify_on()) fail('no_code');
	limit('capi_ip|' . ($_SERVER['REMOTE_ADDR'] ?? ''), 20, 3600);
	if (rl_over('capi_min|' . $phone, 1, 60)) fail('wait', '', 429);
	limit('capi_send|' . $phone, 4, 3600);
	$code = (string)random_int(1000, 9999);
	if (!send_code($phone, $code)) fail('send');
	rl_hit('capi_min|' . $phone);
	$exp = (string)(time() + 300);
	$nonce = bin2hex(random_bytes(8));
	out(['ok' => true, 'ticket' => "$exp.$nonce." . api_sig('code', $phone, $exp, $nonce, $code)] + (notify_test() ? ['test' => $code] : []));

case 'verify':
	if (!$post) fail('method', '', 405);
	$phone = phone_in($in);
	$t = explode('.', (string)($in['ticket'] ?? ''));
	if (count($t) !== 3 || (int)$t[0] < time()) fail('expired');
	if (!notify_admin()) fail('no_code');
	// Шек телефонға да, кодқа да: жаңа код сұрап, шексіз теруге болмайды
	if (rl_over('capi_try|' . $phone, 12, 3600) || rl_over('capi_try|' . $t[1], 5, 900)) fail('limit', '', 429);
	if (!hash_equals(api_sig('code', $phone, $t[0], $t[1], (string)preg_replace('/\D/', '', (string)($in['code'] ?? ''))), $t[2])) {
		rl_hit('capi_try|' . $phone); rl_hit('capi_try|' . $t[1]);
		fail('wrong');
	}
	if (rl_over('capi_used|' . $t[1], 1, 900)) fail('expired');
	rl_hit('capi_used|' . $t[1]);
	$q = db()->prepare('SELECT id, name, phone, password, locked FROM user WHERE phone = ?');
	$q->execute([$phone]);
	$u = $q->fetch();
	if ($u && $u['locked'] !== null) fail('locked', '', 403);
	if (!$u) {
		db()->prepare('INSERT IGNORE INTO user (name, phone) VALUES (?, ?)')->execute(['', $phone]);
		$q->execute([$phone]);
		$u = $q->fetch();
	}
	out(['ok' => true, 'token' => api_token($u), 'me' => me_out($u, client_row($cid, $u))]);

case 'login':
	if (!$post) fail('method', '', 405);
	$phone = phone_in($in);
	if (notify_admin() && (rl_over('capi_pw|' . $phone, 5, 900) || rl_over('capi_pwip|' . ($_SERVER['REMOTE_ADDR'] ?? ''), 30, 900))) fail('limit', '', 429);
	$q = db()->prepare('SELECT id, name, phone, password FROM user WHERE phone = ? AND locked IS NULL');
	$q->execute([$phone]);
	$u = $q->fetch();
	if (!$u || !pass_ok((string)($in['password'] ?? ''), (string)$u['password'])) {
		if (notify_admin()) { rl_hit('capi_pw|' . $phone); rl_hit('capi_pwip|' . ($_SERVER['REMOTE_ADDR'] ?? '')); }
		fail('wrong');
	}
	out(['ok' => true, 'token' => api_token($u), 'me' => me_out($u, client_row($cid, $u))]);

// ---------- клиент ----------
case 'me':
	$u = need_me();
	$cl = client_row($cid, $u);
	if ($post) {
		if (isset($in['name'])) {
			$n = mb_substr(trim(strip_tags((string)$in['name'])), 0, 60);
			if ($n === '') fail('name');
			db()->prepare('UPDATE user SET name = ? WHERE id = ?')->execute([$n, (int)$u['id']]);
			if (trim((string)$cl['name']) === '') db()->prepare('UPDATE company_client SET name = ? WHERE id = ?')->execute([$n, (int)$cl['id']]);
			$u['name'] = $n;
		}
		if (isset($in['addr_del'])) {
			$list = array_values(array_filter(addr_split($cl['addresses']), fn($x) => $x !== (string)$in['addr_del']));
			db()->prepare('UPDATE company_client SET addresses = ? WHERE id = ?')->execute([$list ? implode('; ', $list) : null, (int)$cl['id']]);
			$cl['addresses'] = implode('; ', $list);
		}
	}
	$ids = (string)(int)$cl['id'];
	$gift = gift_cards($ids)[$cid] ?? null;
	$cash = cash_cards($ids)[$cid] ?? null;
	$q = db()->prepare('SELECT * FROM retail_orders WHERE client_id = ? AND company_id = ? AND paid = 1 ORDER BY id DESC LIMIT 30');
	$q->execute([(int)$cl['id'], $cid]);
	out(['ok' => true, 'me' => me_out($u, $cl), 'gift' => $gift, 'cash' => $cash, 'cb' => cb_wallet($cid, $u), 'game' => game::state($cid, (int)$cl['id']),
		'orders' => array_map(fn($o) => order_out($o), $q->fetchAll())]);

// ---------- тапсырыс ----------
case 'order':
	if (!$post) { // күйі: өз тапсырысы не осы телефонда берілгені (key)
		$oid = (int)($_GET['id'] ?? 0);
		$q = db()->prepare('SELECT * FROM retail_orders WHERE id = ? AND company_id = ?');
		$q->execute([$oid, $cid]);
		$o = $q->fetch();
		$mine = $o && $me && (int)$o['client_id'] === (int)client_row($cid, $me)['id'];
		if (!$o || !($mine || hash_equals(ord_key($oid), (string)($_GET['key'] ?? '')))) fail('order', '', 404);
		out(['ok' => true, 'order' => order_out($o, true)]);
	}
	limit('capi_order|' . ($me ? 'u' . $me['id'] : (string)($_SERVER['REMOTE_ADDR'] ?? '')), $me ? 6 : 20, 900);
	$items = [];
	foreach ((array)($in['items'] ?? []) as $k => $n) $items[(int)$k] = (int)$n;
	$ord = ['type' => (int)($in['type'] ?? 0), 'branch' => (int)($in['branch'] ?? 0), 'table' => '', 'items' => $items,
		'name' => (string)($in['name'] ?? ''), 'phone' => (string)($in['phone'] ?? ''), 'address' => (string)($in['address'] ?? ''), 'floor_apt' => (string)($in['floor_apt'] ?? ''),
		'zone' => (int)($in['zone'] ?? 0), 'comment' => (string)($in['comment'] ?? ''), 'use_cb' => !empty($in['use_cb']) ? 1 : 0,
		'reward' => $me ? (int)($in['reward'] ?? 0) : 0, 'src' => 'my', 'app' => 1];
	$who = $me ? ['id' => (int)$me['id'], 'name' => (string)$me['name'], 'phone' => (string)$me['phone']] : null;
	$xc = xpay_cfg($cid);
	$pay = (string)($in['pay'] ?? 'later');
	try {
		if ($xc && ($pay !== 'later' || !xpay_opts($xc)['later'])) {
			$ord['use_cb'] = 0;
			$did = xpay_draft_new($xc, $c, $ord, $who, $pay === 'pre' ? 'pre' : 'full');
			out(['ok' => true, 'draft' => $did, 'key' => substr(api_sig('draft', (string)$did), 0, 24)]);
		}
		[$oid] = place_order($c, $ord, $who);
	} catch (RuntimeException $e) { fail('text', $e->getMessage()); }
	if ($me && game::cfg($cid)) game::add($cid, (int)client_row($cid, $me)['id'], 'app', 0, (string)$oid);
	$q = db()->prepare('SELECT * FROM retail_orders WHERE id = ?');
	$q->execute([$oid]);
	out(['ok' => true, 'order' => order_out($q->fetch(), true)]);

// Kaspi төлемі: төлем беті сайттікі (/pay.php), ол черновикті сессиядан таниды
case 'pay':
case 'draft':
	$did = (int)($_GET['d'] ?? 0);
	if (!$did || !hash_equals(substr(api_sig('draft', (string)$did), 0, 24), (string)($_GET['key'] ?? ''))) fail('order', '', 404);
	if ($a === 'pay') {
		$_SESSION['my_drafts'][] = $did;
		while (ob_get_level()) ob_end_clean();
		header('Location: /pay.php?d=' . $did);
		exit;
	}
	$d = xpay_draft($did);
	if (!$d || (int)$d['company_id'] !== $cid) fail('order', '', 404);
	if ((int)$d['order_id'] < 1) {
		$x = xpay_last($did);
		if ($x && !xpay_final($x)) { xpay_sync($x); $d = xpay_draft($did); }
	}
	if ((int)$d['order_id'] < 1) out(['ok' => true, 'order' => null]);
	$q = db()->prepare('SELECT * FROM retail_orders WHERE id = ?');
	$q->execute([(int)$d['order_id']]);
	out(['ok' => true, 'order' => order_out($q->fetch(), true)]);

// ---------- ойын ----------
case 'game':
	$u = need_me();
	if (!game::cfg($cid)) fail('game', '', 404);
	$cl = (int)client_row($cid, $u)['id'];
	$res = [];
	if ($post) {
		game::sync($cid, $cl);
		switch ((string)($in['do'] ?? '')) {
			case 'daily': $res['won'] = game::daily_take($cid, $cl); break;
			case 'spin': $s = game::spin($cid, $cl); if (!$s) fail('no_spin'); $res['won'] = $s['points']; $res['sector'] = $s['i']; break;
			case 'play': $res['won'] = game::play($cid, $cl, (int)($in['score'] ?? 0)); break;
			case 'quest': $res['won'] = game::quest_take($cid, $cl, (string)($in['key'] ?? '')); break;
			case 'buy': if ($e = game::buy($cid, $cl, (int)($in['id'] ?? 0))) fail($e); break;
			default: fail('action');
		}
	}
	out(['ok' => true, 'game' => game::state($cid, $cl)] + $res);
}
fail('action', '', 404);

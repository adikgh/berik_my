<?php
require_once __DIR__ . '/stop_list.php';
require_once __DIR__ . '/game.php';
// Online menu and QR menu: the company's dishes and ordering from them.
// QR menu is this same site opened by another host (alias), e.g. qr.berik.c:
// then the menu opens without login. Settings per company: company_menu (admin ▸ QR меню).

// Host alias that opens the QR menu: qr.berik.c, qrb.gprog.kz, menu.* ...
// or a company's own domain (company.domain, e.g. bes-barmak.kz), which opens only that company's menu.
function qr_mode(): bool {
	return (bool)preg_match('~^(qr|menu)[a-z0-9]?[.-]~i', (string)($_SERVER['HTTP_HOST'] ?? '')) || domain_company() !== null;
}

// Request host without port and www.
function req_host(): string {
	// A company's own domain can serve the menu through a small proxy file (domain-proxy/index.php), which sends its host here.
	// It only picks which company.domain row to show, so trusting it opens nothing that ?c= does not already open.
	$h = strtolower(trim((string)($_SERVER['HTTP_X_BERIK_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '')));
	$h = preg_replace('~:\d+$~', '', $h);
	return (string)preg_replace('~^www\.~', '', $h);
}

function domain_col(): bool {
	static $has = null;
	if ($has === null) {
		try {
			$q = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'company' AND COLUMN_NAME = 'domain'");
			$has = (int)$q->fetchColumn() > 0;
		} catch (Throwable $e) { $has = false; }
	}
	return $has;
}

// The company whose own domain this request came to (null on our own hosts)
function domain_company(): ?array {
	static $done = false, $c = null;
	if ($done) return $c;
	$done = true;
	$h = req_host();
	if ($h === '' || filter_var($h, FILTER_VALIDATE_IP) || preg_match('~(^|\.)(berik\.c|localhost)$~', $h)) return null;
	// <slug>.gprog.kz (besbarmak.gprog.kz): the company with that slug, or with that exact domain. Our own sites are skipped.
	if (preg_match('~(^|\.)gprog\.kz$~', $h)) {
		if (!preg_match('~^([a-z0-9-]+)\.gprog\.kz$~', $h, $m) || own_sub($m[1])) return null;
		$w = []; $a = [];
		if (slug_col()) { $w[] = 'slug = ?'; $a[] = $m[1]; }
		if (domain_col()) { $w[] = 'domain = ?'; $a[] = $h; }
		if (!$w) return null;
		$q = db()->prepare('SELECT * FROM company WHERE (' . implode(' OR ', $w) . ') AND (end_dt IS NULL OR end_dt > NOW()) ORDER BY id LIMIT 1');
		$q->execute($a);
		return $c = $q->fetch() ?: null;
	}
	if (!domain_col()) return null;
	$q = db()->prepare('SELECT * FROM company WHERE domain = ? AND (end_dt IS NULL OR end_dt > NOW()) LIMIT 1');
	$q->execute([$h]);
	$c = $q->fetch() ?: null;
	return $c;
}

// Our own *.gprog.kz sites (myb, qrb, admb ...): never read as a company's menu domain
function own_sub(string $sub): bool {
	return in_array($sub, ['www', 'berik', 'myb', 'qrb', 'admb', 'posb', 'posm', 'dlvb', 'dstb', 'ktcb', 'devb'], true)
		|| (bool)preg_match('~^(qr|menu)[a-z0-9]?$~', $sub);
}

// Old address of a company's own site (bes-barmak.kz/products/cat/?id=1) -> the same category of the menu.
// Map: config/legacy_links.php (old id -> category name). Unknown links open the menu.
function legacy_link(): void {
	$d = domain_company();
	$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
	if (!$d || !preg_match('~^/products(/|$)~', $path)) return;
	$to = '/menu.php';
	$map = is_file(__DIR__ . '/legacy_links.php') ? (array)(include __DIR__ . '/legacy_links.php') : [];
	$name = $map[req_host()][(int)($_GET['id'] ?? 0)] ?? '';
	if ($name !== '' && preg_match('~^/products/cat/?$~', $path)) {
		$q = db()->prepare("SELECT id FROM product_catalog WHERE company_id = ? AND type = 'main' AND arh IS NULL
			AND (TRIM(name_kz) = ? OR TRIM(name_ru) = ?) ORDER BY number, id LIMIT 1");
		$q->execute([(int)$d['id'], $name, $name]);
		if ($k = (int)$q->fetchColumn()) $to .= '?k=' . $k;
	}
	header('Location: ' . $to, true, 301);
	exit;
}

// Admin site (dish photos): local OpenServer hosts end with .c, everything else is live
function adm_base(): string {
	return preg_match('~\.c$~', req_host()) ? '//adm.berik.c' : '//admb.gprog.kz';
}

// Dish photos live on the admin site
// Тағам атауы экранға: бәрі экрандалады, тек админдағы <b class="cl_red">КОЛА</b> белгісі қызыл болып қалады
function name_hl(string $s): string {
	$s = e(trim(html_entity_decode(strip_tags($s, '<b>'), ENT_QUOTES, 'UTF-8')));
	$s = preg_replace('~&lt;b class=&quot;cl_red&quot;&gt;(.*?)&lt;/b&gt;~u', '<span class="cl_red">$1</span>', $s);
	return preg_replace('~&lt;/?b[^&]*&gt;~', '', $s);
}

function img_url(?string $img): string {
	$img = (string)$img;
	if ($img === '') return '';
	if (preg_match('~^https?://~', $img)) return $img;
	$host = adm_base();
	return $host . '/assets/uploads/products/' . rawurlencode($img);
}

function menu_on(): bool {
	static $on = null;
	if ($on === null) {
		$q = db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'company_menu'");
		$on = (int)$q->fetchColumn() === 1;
	}
	return $on;
}

function col_on(string $t, string $c): bool {
	static $m = [];
	if (!isset($m["$t.$c"])) {
		$q = db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
		$q->execute([$t, $c]);
		$m["$t.$c"] = (int)$q->fetchColumn() === 1;
	}
	return $m["$t.$c"];
}

// Кэшбэкпен төлеу (кабинетке кірген клиент): осы мекемедегі баланс пен шегі (company.cashback_pay_max %, 0 не 100 = шек жоқ)
function cb_wallet(int $cid, ?array $me): ?array {
	if (!$me || !cashback_on() || !col_on('retail_orders', 'pay_cashback')) return null;
	$pm = col_on('company', 'cashback_pay_max') ? 'c.cashback_pay_max' : '0';
	$q = db()->prepare("SELECT cc.cashback_balance bal, $pm pm FROM company_client cc JOIN company c ON c.id = cc.company_id
		WHERE cc.company_id = ? AND cc.phone = ? AND c.cashback_percent > 0 LIMIT 1");
	$q->execute([$cid, (string)$me['phone']]);
	$r = $q->fetch();
	if (!$r || (int)floor((float)$r['bal']) <= 0) return null;
	$pm = max(0, min(100, (int)$r['pm']));
	return ['bal' => (int)floor((float)$r['bal']), 'max' => $pm >= 100 ? 0 : $pm];
}

function cb_cap(array $w, int $total): int {
	return $w['max'] > 0 ? (int)floor(max(0, $total) * $w['max'] / 100) : max(0, $total);
}

function source_col(): bool {
	static $on = null;
	if ($on === null) {
		$q = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retail_orders' AND COLUMN_NAME = 'source'");
		$on = (int)$q->fetchColumn() === 1;
	}
	return $on;
}

// Public links use the company's own name (company.slug: ?c=yaki), not company.code.
// company.code stays a secret for the cash desk and admin login.
// Old links with the code (?c=y321, printed QR stickers) open and are sent on to the slug link
// while OLD_CODE_LINKS is true. After the stickers are reprinted, set it to false.
const OLD_CODE_LINKS = true;

function slug_col(): bool {
	static $on = null;
	if ($on === null) {
		$q = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'company' AND COLUMN_NAME = 'slug'");
		$on = (int)$q->fetchColumn() === 1;
	}
	return $on;
}

function slug_clean(string $s): string {
	return trim(preg_replace('/[^a-z0-9-]+/', '', strtolower($s)), '-');
}

// Company by its code: ?c=n990 → company.code '#n990'
function company_by_code(string $code): ?array {
	$code = '#' . preg_replace('/[^a-z0-9]/', '', strtolower($code));
	if ($code === '#') return null;
	$q = db()->prepare('SELECT * FROM company WHERE LOWER(code) = ? AND (end_dt IS NULL OR end_dt > NOW()) LIMIT 1');
	$q->execute([$code]);
	return $q->fetch() ?: null;
}

// Company by its public name: ?c=yaki → company.slug 'yaki'
function company_by_slug(string $slug): ?array {
	$slug = slug_clean($slug);
	if ($slug === '' || !slug_col()) return null;
	$q = db()->prepare('SELECT * FROM company WHERE slug = ? AND (end_dt IS NULL OR end_dt > NOW()) LIMIT 1');
	$q->execute([$slug]);
	return $q->fetch() ?: null;
}

// Company from a link value: the slug, else (old links) the code. $by_code tells which one matched.
function company_by_link(string $v, bool &$by_code = false): ?array {
	$by_code = false;
	$c = company_by_slug($v);
	if ($c || !(OLD_CODE_LINKS || !slug_col())) return $c;
	$c = company_by_code($v);
	$by_code = (bool)$c;
	return $c;
}

function company_by_id(int $id): ?array {
	$q = db()->prepare('SELECT * FROM company WHERE id = ? AND (end_dt IS NULL OR end_dt > NOW())');
	$q->execute([$id]);
	return $q->fetch() ?: null;
}

// Latin letters for a company name: «Яки» → yaki
function slug_from_name(string $name): string {
	$map = ['а'=>'a','ә'=>'a','б'=>'b','в'=>'v','г'=>'g','ғ'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'i',
		'к'=>'k','қ'=>'q','л'=>'l','м'=>'m','н'=>'n','ң'=>'n','о'=>'o','ө'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u',
		'ұ'=>'u','ү'=>'u','ф'=>'f','х'=>'h','һ'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sh','ъ'=>'','ы'=>'y','і'=>'i','ь'=>'',
		'э'=>'e','ю'=>'yu','я'=>'ya'];
	$s = strtr(mb_strtolower($name, 'UTF-8'), $map);
	$s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
	return substr($s, 0, 30);
}

// The company's public link name. A company without one gets it made from its name and saved.
function slug_of(array $c): string {
	if (!slug_col()) return ltrim(strtolower((string)$c['code']), '#'); // column not added yet: old behaviour
	if (!empty($c['slug'])) return (string)$c['slug'];
	$base = slug_from_name((string)$c['name']);
	if (strlen($base) < 3) $base = 'menu' . (int)$c['id'];
	$taken = db()->prepare("SELECT COUNT(*) FROM company WHERE id <> ? AND (slug = ? OR LOWER(code) = CONCAT('#', ?))");
	for ($i = 1, $s = $base; ; $s = $base . '-' . ++$i) {
		$taken->execute([(int)$c['id'], $s, $s]);
		if (!(int)$taken->fetchColumn()) break;
	}
	db()->prepare("UPDATE company SET slug = ? WHERE id = ? AND (slug IS NULL OR slug = '')")->execute([$s, (int)$c['id']]);
	$q = db()->prepare('SELECT slug FROM company WHERE id = ?');
	$q->execute([(int)$c['id']]);
	return (string)$q->fetchColumn();
}

// Remember the company the client came through (link ?c=<slug>), for a year.
// An old link with the code is sent on to the same address with the slug.
function remember_company(): void {
	if ($d = domain_company()) { $_SESSION['menu_c'] = (int)$d['id']; return; } // own domain: always this company, ?c is ignored
	if (!isset($_GET['c'])) return;
	$by_code = false;
	$c = company_by_link((string)$_GET['c'], $by_code);
	if (!$c) return;
	// Біріктірілген компанияның ескі сілтемесі (QR стикер) → негізгі компанияның сол точкасының мәзірі
	if (company_col('merged_into') && !empty($c['merged_into']) && ($m = company_by_id((int)$c['merged_into']))) {
		// QR мәзір «Бөлек» (branch_qr = 1): сілтеме өзгермейді (?c=vimo-sushi), негізгі компанияның атауы клиентке көрінбейді.
		// Мәзір негізгі компанияның сол точкасынан, ішкі сілтемелер де осы атаумен ($GLOBALS['menu_alias']).
		$mb = merged_branch((int)$c['id']);
		if ($mb && branch_qr_on($m)) {
			$GLOBALS['menu_alias'] = ['slug' => slug_of($c), 'b' => $mb];
			$_GET['b'] = $mb;
			$_SESSION['menu_c'] = (int)$m['id'];
			return;
		}
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
		$qs = $_GET;
		$qs['c'] = slug_of($m);
		if ($mb) $qs['b'] = $mb;
		header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?') . '?' . http_build_query($qs), true, 301);
		exit;
	}
	$_SESSION['menu_c'] = (int)$c['id'];
	$slug = slug_of($c);
	setcookie('menu_c', $slug, ['expires' => time() + 3600 * 24 * 365, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
	if ($by_code && slug_col() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
		$qs = $_GET;
		$qs['c'] = $slug;
		$path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
		header('Location: ' . $path . '?' . http_build_query($qs), true, 301);
		exit;
	}
}

// The company whose menu is shown now
function current_company(): ?array {
	if ($d = domain_company()) return $d;
	if (!empty($_SESSION['menu_c'])) return company_by_id((int)$_SESSION['menu_c']);
	if (!empty($_COOKIE['menu_c'])) {
		$c = company_by_slug((string)$_COOKIE['menu_c']) ?: company_by_code((string)$_COOKIE['menu_c']); // code: cookie from before the slug
		if ($c) { $_SESSION['menu_c'] = (int)$c['id']; return $c; }
	}
	return null;
}

// Settings; a company without a row has the menu turned off
function menu_set(int $cid): array {
	$def = ['is_on' => 0, 'order_on' => 1, 'delivery_on' => 1, 'pickup_on' => 1, 'table_on' => 1, 'tables' => 0, 'min_sum' => 0, 'note' => ''];
	if (!menu_on()) return $def;
	$q = db()->prepare('SELECT * FROM company_menu WHERE company_id = ?');
	$q->execute([$cid]);
	return array_merge($def, $q->fetch() ?: []);
}

// Look of the menu, set in admin «QR меню» → «Мәзір көрінісі» (company_menu.look, JSON)
function menu_look(array $s): array {
	$l = ['tpl' => 0, 'accent' => '#0ea768', 'layout' => 'list', 'photos' => 1, 'search' => 1, 'card' => 1, 'upsell' => 1, 'start' => 0];
	$j = json_decode((string)($s['look'] ?? ''), true);
	if (is_array($j)) $l = array_merge($l, array_intersect_key($j, $l));
	if (!preg_match('/^#[0-9a-f]{6}$/i', (string)$l['accent'])) $l['accent'] = '#0ea768';
	require_once __DIR__ . '/menu_tpls.php';
	$l['tpl'] = (int)$l['tpl'] >= 1 && (int)$l['tpl'] <= mtpl_max() ? (int)$l['tpl'] : 0; // 0 = негізгі, 1..N = Шаблон-N (assets/css/menu-tN.css), тізімі config/menu_tpls.php
	return $l;
}

// Emoji for a dish or category with no photo (templates draw it on a soft colour)
function food_icon(string ...$names): string {
	static $map = [
		'акци|комбо|набор|combo|бокс|box|\+|\bсет' => '🍱', // sets first: «KING + КОЛА» is a set, not a drink
		'суши|ролл|roll|маки|темпур' => '🍣', 'пицц|pizza' => '🍕', 'бургер|burger|чизбург' => '🍔', 'шаурм|донер|лаваш|шаверм|doner' => '🌯',
		'фри|картоп|картош|наггетс' => '🍟', 'хот-?дог|hot ?dog|сосис' => '🌭', 'лапш|вок|wok|рамен|лагман|удон|паст|спагет' => '🍜',
		'салат' => '🥗', 'суп|сорпа|борщ|сорп|шорп' => '🍲', 'кофе|латте|капуч|американо|эспрес|раф' => '☕', 'шай|чай|tea' => '🍵',
		'торт|десерт|тәтті|пирож|чизкейк|выпеч|тоқаш|бәліш|самса' => '🍰', 'балмұздақ|морожен|мороже' => '🍨',
		'коктейл|смузи|милкшейк|шейк|лимонад|мохито' => '🍹', 'сусын|напит|кола|cola|сок|шырын|вода|фанта|спрайт|пепси|айран|компот' => '🥤',
		'тауық|курин|куриц|крыл|чикен|chicken|тандыр' => '🍗', 'шашлык|стейк|ет |мяс|кәуап|кебаб|плов|палау|манты|бешбармак|қуырдақ' => '🥩',
		'соус' => '🥫', 'нан|хлеб|лепеш|бауырсақ' => '🥖', 'завтрак|таңғы|омлет|яичн' => '🍳',
		'балық|рыб|fish' => '🐟', 'сэндвич|сендвич|тост|клаб' => '🥪', 'хинкал|пельмен|вареник' => '🥟',
	];
	foreach ($names as $n) {
		$n = mb_strtolower($n . ' ');
		foreach ($map as $re => $ic) if (preg_match('/' . $re . '/u', $n)) return $ic;
	}
	return '🍽️';
}

// Тариф (config/plan.php): компания жабылса мәзір көрінеді, тек онлайн тапсырыс өшеді.
// PLAN_ENFORCE = false болса ештеңе тексерілмейді (базаға сұрау да жоқ).
function plan_order_off(int $cid): bool {
	static $memo = [];
	require_once __DIR__ . '/plan.php';
	if (!PLAN_ENFORCE) return false;
	if (!isset($memo[$cid])) { plan::load($cid); $memo[$cid] = plan::blocked('online'); }
	return $memo[$cid];
}

// Order types this company takes from the menu: [type id => name]
// Үстел QR сілтемесінен (?t=): компанияның «Үстелдер» беті толтырылса — белсенді үстелдің атауымен (точкасы сай),
// әйтпесе бұрынғыдай нөмір 1..company_menu.tables. Табылмаса null.
function menu_table(int $cid, string $raw, int $tables, int $branch = 0): ?array {
	$raw = mb_substr(trim(strip_tags($raw)), 0, 30);
	if ($raw === '') return null;
	static $ok = null;
	if ($ok === null) {
		try { $ok = (bool)db()->query("SHOW TABLES LIKE 'company_table'")->fetch() && (bool)db()->query("SHOW COLUMNS FROM retail_orders LIKE 'table_id'")->fetch(); }
		catch (Throwable $e) { $ok = false; }
	}
	if ($ok) {
		$q = db()->prepare('SELECT id, name, branch_id FROM company_table WHERE company_id = ? AND arh = 0');
		$q->execute([$cid]);
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		if ($rows) {
			foreach ($rows as $r) if (mb_strtolower($r['name']) === mb_strtolower($raw) && (!$branch || !$r['branch_id'] || (int)$r['branch_id'] === $branch))
				return ['id' => (int)$r['id'], 'name' => (string)$r['name']];
			return null;
		}
	}
	$n = (int)$raw;
	if ((string)$n !== $raw || $n < 1 || ($tables && $n > $tables)) return null;
	return ['id' => null, 'name' => (string)$n];
}

// Точканың тапсырыс түрлері (2026-12-07): company_branch.delivery/yourself/coffee/service/table_mode/type_def, NULL = компанияныкі
function branch_ot(array $c, int $bid): array {
	static $m = [];
	if (!$bid) return $c;
	if (!array_key_exists($bid, $m)) {
		$m[$bid] = null;
		try {
			$q = db()->prepare('SELECT * FROM company_branch WHERE id = ? AND company_id = ?');
			$q->execute([$bid, (int)$c['id']]);
			$m[$bid] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
			// бір точкалы компанияда баптау тек компаниядан
			$n = db()->prepare('SELECT COUNT(*) FROM company_branch WHERE company_id = ?');
			$n->execute([(int)$c['id']]);
			if ((int)$n->fetchColumn() < 2) $m[$bid] = null;
		} catch (Throwable $e) {}
	}
	if ($m[$bid]) foreach (['delivery', 'yourself', 'coffee', 'service', 'table_mode', 'type_def', 'delivery_price', 'chat_id', 'chat_send', 'tg_title', 'menu_min_sum', 'menu_order_on'] as $k)
		if (isset($m[$bid][$k]) && $m[$bid][$k] !== null) $c[$k] = $m[$bid][$k];
	return $c;
}

// 2026-12-07: QR мәзір баптауының үстіне точканың өз мәндері (ең аз сома, тапсырыс қабылдау). Бір точкалы компанияда өзгермейді
function menu_set_b(array $s, array $c, int $bid): array {
	$b = branch_ot($c, $bid);
	if (isset($b['menu_min_sum'])) $s['min_sum'] = (int)$b['menu_min_sum'];
	if (isset($b['menu_order_on'])) $s['order_on'] = (int)$b['menu_order_on'];
	return $s;
}

// 1 = Жеткізу, 2 = Өзі алып кету, 4 = Үстелге (кафе, тек QR үстел сілтемесімен). $bid — точка белгілі болса оның түрлері
function menu_types(array $c, array $s, bool $table, int $bid = 0): array {
	$s = menu_set_b($s, $c, $bid);
	if (!$s['order_on'] || plan_order_off((int)$c['id'])) return [];
	$c = branch_ot($c, $bid);
	if ($table) return ($s['table_on'] && (int)$c['coffee']) ? [4 => 'Үстелге'] : [];
	$t = [];
	if ($s['delivery_on'] && (int)$c['delivery']) $t[1] = 'Жеткізу';
	if ($s['pickup_on'] && (int)$c['yourself']) $t[2] = 'Өзі алып кету';
	return $t;
}

// Точка бойынша бөлек мәзір (company.branch_menu = 1, 2026-12-05): әр точканың өз тағамы мен бағасы.
// product.branch_id / product_catalog.branch_id: NULL = барлық точка. Мәзір ?b=<точка id> бойынша, таңдалмаса — точка таңдау беті.
function company_col(string $col): bool {
	static $m = [];
	if (!isset($m[$col])) {
		$q = db()->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'company' AND COLUMN_NAME = ?");
		$q->execute([$col]);
		$m[$col] = (int)$q->fetchColumn() === 1;
	}
	return $m[$col];
}
function branch_menu_on(array $c): bool { return company_col('branch_menu') && (int)($c['branch_menu'] ?? 0) === 1; }
// QR мәзір «Точка бойынша бөлек» (company.branch_qr = 1): әр точка — өз бренді, басқа точка клиентке көрінбейді
function branch_qr_on(array $c): bool { return branch_menu_on($c) && company_col('branch_qr') && (int)($c['branch_qr'] ?? 0) === 1; }
// Клиентке көрінетін атау: бөлек режимде точканың атауы (тапсырыстың не сессиядағы точка), әйтпесе компанияныкі
function brand_name(array $c, int $bid = 0): string {
	if (branch_qr_on($c)) {
		$bid = $bid ?: (int)($_SESSION['menu_b'][(int)$c['id']] ?? 0);
		foreach (branches((int)$c['id']) as $b) if ((int)$b['id'] === $bid) return (string)$b['name'];
	}
	return (string)$c['name'];
}
// Біріктірілген компанияның (company.merged_into) негізгі компаниядағы точкасы
function merged_branch(int $src): int {
	$q = db()->prepare('SELECT id FROM company_branch WHERE src_company_id = ? ORDER BY number, id LIMIT 1');
	try { $q->execute([$src]); return (int)$q->fetchColumn(); } catch (PDOException $e) { return 0; }
}

// Точканың өз мәзір көрінісі (company_branch.menu_look JSON), жоқ болса ''
function branch_look(int $bid): string {
	try {
		$q = db()->prepare('SELECT menu_look FROM company_branch WHERE id = ?');
		$q->execute([$bid]);
		return (string)$q->fetchColumn();
	} catch (PDOException $e) { return ''; } // баған әлі жоқ базада
}

function branches(int $cid): array {
	$q = db()->prepare('SELECT id, name, address FROM company_branch WHERE company_id = ? ORDER BY number, id');
	$q->execute([$cid]);
	return $q->fetchAll();
}

// Categories with their dishes (only for sale online, not archived)
// Category picture for the menu (admin Каталог): photo file in adm uploads/catalog, or an emoji
function cat_pic_cols(): bool {
	static $on = null;
	if ($on === null) {
		$q = db()->query("SHOW COLUMNS FROM product_catalog LIKE 'icon'");
		$on = $q && $q->fetch() !== false;
	}
	return $on;
}
function cat_img_url(string $img): string {
	if ($img === '') return '';
	if (preg_match('~^https?://~', $img)) return $img;
	$host = adm_base();
	return $host . '/assets/uploads/catalog/' . rawurlencode($img);
}
// What sits in the category chip: the photo, else the chosen emoji, else a guessed emoji
function cat_pic(array $k): string {
	$ico = ($k['icon'] ?? '') !== '' ? $k['icon'] : food_icon($k['name'], (string)($k['items'][0]['name'] ?? ''));
	if (($k['img'] ?? '') !== '') return '<img src="' . e($k['img']) . '" alt="" loading="lazy" data-ico="' . e($ico) . '" onerror="this.parentNode.classList.remove(\'mn_cimg\');this.outerHTML=this.dataset.ico">';
	return e($ico);
}

function menu_items(int $cid, int $bid = 0): array {
	$pic = cat_pic_cols() ? ', img, icon' : '';
	$bw = $bid ? ' AND (branch_id IS NULL OR branch_id = ' . $bid . ')' : ''; // точка бойынша бөлек мәзір
	$cats = db()->prepare("SELECT id, COALESCE(NULLIF(name_kz, ''), name_ru) name$pic FROM product_catalog
		WHERE company_id = ? AND type = 'main' AND arh IS NULL$bw ORDER BY " . ($bid ? 'branch_id IS NULL, ' : '') . "number, id"); // әр точканың өз реті, ортақ санаттар соңында
	$cats->execute([$cid]);
	$out = [];
	foreach ($cats as $r) $out[(int)$r['id']] = ['name' => strip_tags((string)$r['name']), 'items' => [],
		'img' => cat_img_url((string)($r['img'] ?? '')), 'icon' => (string)($r['icon'] ?? '')];
	if (!$out) return [];
	$stop = stop_ids($cid); // стоп-лист: «Жоқ» деп көрсетіледі, себетке салынбайды
	$p = db()->query("SELECT id, catalog_id, COALESCE(NULLIF(name_kz, ''), name_ru) name, description, price, img FROM product
		WHERE catalog_id IN (" . implode(',', array_keys($out)) . ") AND arh = 0 AND sale_online = 1$bw ORDER BY number IS NULL, number, name_kz");
	foreach ($p as $r) {
		$price = (int)preg_replace('/\D/', '', (string)$r['price']);
		if ($price <= 0) continue;
		$out[(int)$r['catalog_id']]['items'][] = [
			'id' => (int)$r['id'],
			'name' => trim(html_entity_decode(strip_tags((string)$r['name']), ENT_QUOTES, 'UTF-8')),
			'nh' => name_hl((string)$r['name']),
			'desc' => trim(strip_tags((string)$r['description'])),
			'price' => $price,
			'img' => img_url($r['img']),
			'stop' => isset($stop[(int)$r['id']]) ? 1 : 0,
		];
	}
	// Only starred dishes (the dish or its whole category, admin «Мәзір» ★). Nothing starred = the whole menu.
	$out = array_filter($out, fn($c) => $c['items']);
	$rec = menu_starred($cid);
	if (!$rec) return $out;
	$star = [];
	foreach ($out as $id => $k) {
		$k['items'] = array_values(array_filter($k['items'], fn($i) => isset($rec[$i['id']])));
		if ($k['items']) $star[$id] = $k;
	}
	return $star ?: $out; // starred dishes all off sale: still show the menu
}

// Starred dishes of a company: [product id => 1 starred itself, 2 via its category]
function menu_starred(int $cid): array {
	static $memo = [];
	if (isset($memo[$cid])) return $memo[$cid];
	$rec = [];
	try {
		$q = db()->prepare("SELECT p.id, p.recommend pr FROM product p JOIN product_catalog k ON k.id = p.catalog_id
			WHERE k.company_id = ? AND (p.recommend = 1 OR k.recommend = 1)");
		$q->execute([$cid]);
		foreach ($q as $r) $rec[(int)$r['id']] = (int)$r['pr'] ? 1 : 2;
	} catch (PDOException $e) {} // columns not added yet
	return $memo[$cid] = $rec;
}

// "Add something else?" dishes, starred in admin «Мәзір»: dishes starred one by one first,
// then dishes of starred categories, at most 12. Empty list = menu.js picks cheap dishes itself.
function menu_recommend(int $cid, array $cats, int $max = 12): array {
	$rec = menu_starred($cid);
	$out = [1 => [], 2 => []];
	foreach ($cats as $k) foreach ($k['items'] as $i) if (isset($rec[$i['id']])) $out[$rec[$i['id']]][] = $i['id'];
	return array_slice(array_merge($out[1], $out[2]), 0, $max);
}

function zones(int $cid, int $bid): array {
	$q = db()->prepare('SELECT id, name, price FROM company_delivery_zone WHERE company_id = ? AND (branch_id IS NULL OR branch_id = 0 OR branch_id = ?) ORDER BY sort, name');
	$q->execute([$cid, $bid]);
	return $q->fetchAll();
}

// Business day 06:00 → 06:00, the same as the kassa
function day_window(): array {
	$s = date('H') < 6 ? date('Y-m-d 06:00:00', strtotime('-1 day')) : date('Y-m-d 06:00:00');
	return [$s, date('Y-m-d H:i:s', strtotime($s . ' +1 day'))];
}

// Next order number of the day for this branch (the same rule as the kassa).
// company.order_num_mode = 1: one shared sequence for all branches of the company
function next_number(int $cid, int $bid): int {
	[$s, $e] = day_window();
	$shared = (bool)db()->query("SHOW COLUMNS FROM company LIKE 'order_num_mode'")->fetch();
	if ($shared) { $m = db()->prepare('SELECT order_num_mode FROM company WHERE id = ?'); $m->execute([$cid]); $shared = (int)$m->fetchColumn() === 1; }
	$pre = "(o.preorder_dt IS NOT NULL AND o.preorder_dt != '')";
	$acc = 'COALESCE(l.ins_dt, o.ins_dt)';
	$tt = "(DATE($acc) = DATE(o.ins_dt) OR DATE($acc - INTERVAL 6 HOUR) = DATE(o.ins_dt - INTERVAL 6 HOUR))";
	$q = db()->prepare("SELECT MAX(o.number) FROM retail_orders o LEFT JOIN retail_orders_log l ON l.order_id = o.id AND l.field = 'created'
		WHERE o.company_id = :c AND (o.branch_id = :b OR :sh = 1)
		AND ((NOT $pre AND o.ins_dt BETWEEN :s1 AND :e1) OR ($pre AND $tt AND $acc BETWEEN :s2 AND :e2) OR ($pre AND NOT $tt AND o.ins_dt BETWEEN :s3 AND :e3))");
	$q->execute(['c' => $cid, 'b' => $bid, 'sh' => $shared ? 1 : 0, 's1' => $s, 'e1' => $e, 's2' => $s, 'e2' => $e, 's3' => $s, 'e3' => $e]);
	return (int)$q->fetchColumn() + 1;
}

function order_log_add(int $oid, string $field, string $old, string $new): void {
	if ($old === $new) return;
	db()->prepare('INSERT INTO retail_orders_log (order_id, field, old_value, new_value, user_id, ins_dt) VALUES (?, ?, ?, ?, NULL, NOW())')
		->execute([$oid, $field, $old === '' ? null : $old, $new === '' ? null : mb_substr($new, 0, 1000)]);
}

// Client of this company by phone (created if new) and its user
function client_for(int $cid, string $phone, string $name, string $addr, string $floor_apt): int {
	$db = db();
	$db->prepare('INSERT IGNORE INTO user (name, phone) VALUES (?, ?)')->execute([$name !== '' ? $name : '', $phone]);
	$q = $db->prepare('SELECT id, name FROM user WHERE phone = ?');
	$q->execute([$phone]);
	$u = $q->fetch();
	$uid = $u ? (int)$u['id'] : null;
	if ($u && $name !== '' && trim((string)$u['name']) === '') $db->prepare('UPDATE user SET name = ? WHERE id = ?')->execute([$name, $uid]);

	$q = $db->prepare('SELECT * FROM company_client WHERE company_id = ? AND phone = ? LIMIT 1');
	$q->execute([$cid, $phone]);
	$cl = $q->fetch();
	if (!$cl) {
		$db->prepare('INSERT IGNORE INTO company_client (company_id, user_id, phone, name, first_dt, last_dt) VALUES (?, ?, ?, ?, NOW(), NOW())')
			->execute([$cid, $uid, $phone, $name !== '' ? $name : null]);
		$q->execute([$cid, $phone]);
		$cl = $q->fetch();
		if (!$cl) return 0;
	}
	$set = ['upd_dt = NOW()', 'last_dt = NOW()'];
	$args = [];
	if (empty($cl['user_id']) && $uid) { $set[] = 'user_id = ?'; $args[] = $uid; }
	if ($name !== '' && trim((string)$cl['name']) === '') { $set[] = 'name = ?'; $args[] = $name; }
	if ($addr !== '') {
		$set[] = 'address = ?'; $args[] = $addr;
		$set[] = 'floor_apt = ?'; $args[] = $floor_apt !== '' ? $floor_apt : null;
		$list = trim((string)$cl['addresses']);
		if (mb_stripos('; ' . $list . '; ', '; ' . $addr . '; ') === false) {
			$set[] = 'addresses = ?'; $args[] = $list === '' ? $addr : $list . '; ' . $addr;
		}
	}
	$args[] = (int)$cl['id'];
	$db->prepare('UPDATE company_client SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
	return (int)$cl['id'];
}

// Telegram to the company chat (company.chat_send / chat_id, the same group as the kassa).
// The bot token is in the database (sys_setting.tg_token, set in dev ▸ Telegram bot). Old config/tg.php is only a fallback.
function tg_token(): string {
	require_once __DIR__ . '/sys_set.php';
	$t = (string)sys_set('tg_token');
	if ($t !== '') return $t;
	$f = __DIR__ . '/tg.php';
	if (!is_file($f)) return '';
	$t = require $f;
	return is_string($t) ? trim($t) : '';
}

function tg_send(array $c, string $txt): void {
	if ((int)$c['chat_send'] !== 1 || empty($c['chat_id']) || !function_exists('curl_init')) return;
	$token = tg_token();
	if ($token === '') { error_log('telegram: no bot token (dev ▸ Telegram bot)'); return; }
	$ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6, CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => ['chat_id' => $c['chat_id'], 'parse_mode' => 'html', 'text' => $txt]]);
	$res = curl_exec($ch);
	if ($res === false) error_log('telegram: ' . curl_error($ch));
	elseif (strpos((string)$res, '"ok":true') === false) error_log('telegram: ' . mb_substr((string)$res, 0, 300));
	curl_close($ch);
}

// Places a menu order. $in: type, branch, table, items [id => qty], name, phone, address, floor_apt, zone, comment.
// Returns [order id, number] or throws RuntimeException with a message for the client.
// $dry: only checks and counts, returns ['total', 'type'] without saving (Kaspi online: the order is saved after payment).
// $force: the client has already paid, so «menu closed» and stop-list checks no longer stop the order.
function place_order(array $c, array $in, ?array $me, bool $dry = false, bool $force = false): array {
	$cid = (int)$c['id'];
	$s = menu_set($cid);
	if (!$s['is_on'] && !$force) throw new RuntimeException('Мәзір қазір жабық.');
	if (plan_order_off($cid) && !$force) throw new RuntimeException('Онлайн тапсырыс уақытша қолжетімсіз.');
	$t_raw = trim((string)($in['table'] ?? ''));
	$tb = $t_raw !== '' && $t_raw !== '0' ? menu_table($cid, $t_raw, (int)$s['tables'], (int)($in['branch'] ?? 0)) : null;
	if ($t_raw !== '' && $t_raw !== '0' && !$tb) throw new RuntimeException('Үстел табылмады.');
	$table = $tb ? $tb['name'] : '';
	$types = menu_types($c, $s, $table !== '', (int)($in['branch'] ?? 0));
	$type = (int)($in['type'] ?? 0);
	if (!isset($types[$type])) throw new RuntimeException('Тапсырыс түрін таңдаңыз.');

	$br = branches($cid);
	$bid = (int)($in['branch'] ?? 0);
	$ids = array_map(fn($b) => (int)$b['id'], $br);
	if (!in_array($bid, $ids, true)) $bid = $ids[0] ?? 0;
	if (!$bid) throw new RuntimeException('Мекеме табылмады.');
	$s = menu_set_b($s, $c, $bid); // 2+ точка: точканың ең аз сомасы
	$c = branch_ot($c, $bid); // 2+ точка: точканың жеткізу бағасы мен Telegram тобы

	// Prices are taken from the base, never from the browser
	$want = [];
	foreach ((array)($in['items'] ?? []) as $pid => $q) {
		$q = (int)$q;
		if ((int)$pid > 0 && $q > 0) $want[(int)$pid] = min($q, 99);
	}
	if (!$want) throw new RuntimeException('Себет бос.');
	if (count($want) > 60) throw new RuntimeException('Тым көп тағам.');
	$bw = branch_menu_on($c) ? ' AND (p.branch_id IS NULL OR p.branch_id = ' . $bid . ')' : ''; // тек осы точканың тағамы (бағасы да осы точканікі)
	$p = db()->prepare("SELECT p.id, p.price, COALESCE(NULLIF(p.name_kz, ''), p.name_ru) name FROM product p JOIN product_catalog k ON k.id = p.catalog_id
		WHERE p.id IN (" . implode(',', array_keys($want)) . ") AND k.company_id = ? AND k.arh IS NULL AND p.arh = 0 AND p.sale_online = 1$bw");
	$p->execute([$cid]);
	$lines = [];
	$food = 0;
	foreach ($p as $r) {
		$price = (int)preg_replace('/\D/', '', (string)$r['price']);
		if ($price <= 0) continue;
		$q = $want[(int)$r['id']];
		$lines[] = ['id' => (int)$r['id'], 'q' => $q, 'price' => $price, 'name' => trim(html_entity_decode(strip_tags((string)$r['name']), ENT_QUOTES, 'UTF-8'))];
		$food += $price * $q;
	}
	if (count($lines) !== count($want)) throw new RuntimeException('Кейбір тағам мәзірде жоқ. Бетті жаңартыңыз.');
	$stop = stop_ids($cid);
	if (!$force) foreach ($lines as $l) if (isset($stop[$l['id']])) throw new RuntimeException('«' . $l['name'] . '» қазір жоқ (стопта). Себеттен алып, қайта жіберіңіз.');

	$phone = $me ? (string)$me['phone'] : phone10((string)($in['phone'] ?? ''));
	$name = $me ? trim((string)$me['name']) : mb_substr(trim(strip_tags((string)($in['name'] ?? ''))), 0, 60);
	if ($name === 'Қонақ') $name = '';
	if ($type !== 4 && (strlen($phone) !== 10 || $phone[0] !== '7')) throw new RuntimeException('Телефонды толық жазыңыз.');
	if ($phone !== '' && (strlen($phone) !== 10 || $phone[0] !== '7')) $phone = '';

	$addr = '';
	$floor_apt = '';
	$delivery = 0;
	if ($type === 1) {
		$addr = mb_substr(trim(preg_replace('/\s+/', ' ', str_replace(';', ',', strip_tags((string)($in['address'] ?? ''))))), 0, 200);
		if ($addr === '') throw new RuntimeException('Мекенжайды жазыңыз.');
		$floor_apt = mb_substr(trim(strip_tags((string)($in['floor_apt'] ?? ''))), 0, 30);
		$zs = zones($cid, $bid);
		if ($zs) {
			$z = array_values(array_filter($zs, fn($z) => (int)$z['id'] === (int)($in['zone'] ?? 0)));
			if (!$z) throw new RuntimeException('Аймақты (көшені) таңдаңыз.');
			$delivery = (int)$z[0]['price'];
		} else $delivery = (int)$c['delivery_price'];
		if ($s['min_sum'] && $food < (int)$s['min_sum']) throw new RuntimeException('Жеткізу үшін ең аз сома: ' . money((int)$s['min_sum']) . '.');
	}

	$note = mb_substr(trim(strip_tags((string)($in['comment'] ?? ''))), 0, 300);
	$add = trim(($table !== '' && empty($tb['id']) ? 'Үстел ' . $table . '. ' : '') . ($name !== '' && !$me ? $name . '. ' : '') . $note);
	$total = $food + $delivery;
	// Кэшбэкпен төлеу: баланстан және мекеменің шегінен аспайды (кассадағы loyalty::order_save сияқты)
	$wal = !empty($in['use_cb']) ? cb_wallet($cid, $me) : null;
	$cb = $wal ? min($wal['bal'], cb_cap($wal, $total)) : 0;
	$src = isset($in['src']) ? (string)$in['src'] : (qr_mode() ? 'qr' : 'my');
	if ($dry) return ['total' => $total - $cb, 'type' => $type, 'table' => $table];

	$db = db();
	$db->beginTransaction();
	try {
		$client = $phone !== '' ? client_for($cid, $phone, $name, $addr, $floor_apt) : 0;
		$num = next_number($cid, $bid);
		$cbal = 0;
		if ($cb && $client) { // баланс тапсырыс сақталғанша басқа тапсырысқа кетпесін
			$l = $db->prepare('SELECT cashback_balance FROM company_client WHERE id = ? FOR UPDATE');
			$l->execute([$client]);
			$cbal = (int)floor((float)$l->fetchColumn());
			$cb = min($cb, max(0, $cbal));
		} else $cb = 0;
		$total -= $cb;
		$cols = 'number, total, quantity, paid, payment_method, pay_delivery, order_type, order_status, company_id, branch_id, address, floor_apt, phone, client_id, additional, ins_dt, upd_dt';
		$vals = [$num, $total, array_sum(array_column($lines, 'q')), 1, 'unpaid', $delivery, $type, 1, $cid, $bid,
			$addr !== '' ? $addr : null, $floor_apt !== '' ? $floor_apt : null, $phone !== '' ? $phone : null, $client ?: null, $add !== '' ? $add : null,
			date('Y-m-d H:i:s'), date('Y-m-d H:i:s')];
		if (source_col()) { $cols .= ', source'; $vals[] = $src; }
		if ($cb) { $cols .= ', pay_cashback'; $vals[] = $cb; }
		if ($tb && $type === 4 && $tb['id']) { $cols .= ', table_id, table_name'; $vals[] = $tb['id']; $vals[] = $tb['name']; }
		$db->prepare("INSERT INTO retail_orders ($cols) VALUES (" . implode(',', array_fill(0, count($vals), '?')) . ')')->execute($vals);
		$oid = (int)$db->lastInsertId();
		$ins = $db->prepare('INSERT INTO retail_orders_products (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)');
		foreach ($lines as $l) $ins->execute([$oid, $l['id'], $l['q'], $l['price']]);
		if ($cb) { // жұмсалды: касса loyalty::sync_order осы жазбаны pay_cashback-пен салыстырады (отказда қайтарады)
			$db->prepare('UPDATE company_client SET cashback_balance = ? WHERE id = ?')->execute([$cbal - $cb, $client]);
			$db->prepare("INSERT INTO company_client_cashback (company_id, client_id, order_id, type, percent, base_sum, amount, balance_after, note) VALUES (?, ?, ?, 'spend', 0, 0, ?, ?, ?)")
				->execute([$cid, $client, $oid, -$cb, $cbal - $cb, 'кабинет']);
			order_log_add($oid, 'cashback', '', (string)$cb);
		}
		// Клиент программасы: ұпайға алған сыйлығы осы тапсырысқа 0 ₸ жол болып қосылады (config/game.php)
		if ($client && !empty($in['reward'])) {
			$gift = game::use_reward($cid, $client, (int)$in['reward'], $oid);
			if (!$gift) throw new DomainException('Бұл сыйлық бұрын қолданылған не мерзімі өткен.');
			$ins->execute([$oid, $gift['product_id'], 1, 0]);
			order_log_add($oid, 'gift', '', $gift['name']);
		}
		order_log_add($oid, 'created', '', '#' . $num);
		order_log_add($oid, 'status', '', '1');
		order_log_add($oid, 'source', '', $src);
		order_log_add($oid, 'items', '', implode('; ', array_map(fn($l) => $l['name'] . ' ×' . $l['q'], $lines)));
		$db->commit();
	} catch (DomainException $e) {
		$db->rollBack();
		throw new RuntimeException($e->getMessage());
	} catch (Throwable $e) {
		$db->rollBack();
		error_log('menu order: ' . $e->getMessage());
		throw new RuntimeException('Тапсырыс сақталмады. Қайта көріңіз.');
	}

	// Telegram, as from the kassa
	$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
	$bn = count($br) > 1 ? (array_values(array_filter($br, fn($b) => (int)$b['id'] === $bid))[0]['name'] ?? '') : '';
	$txt = '🌐 <b>Сайттан тапсырыс</b> (' . (!empty($in['app']) ? 'iOS программа' : ($src === 'qr' ? 'QR меню' : 'жеке кабинет')) . ")\n<b>Тапсырыс:</b> #" . (function_exists('order_pfx') ? order_pfx($oid) : '') . $num . "\n";
	foreach (['Точка' => $bn, 'Формат' => $types[$type], 'Үстел' => $table, 'Аты' => $name, 'Телефон' => $phone, 'Адрес' => $addr, 'Этаж, кв' => $floor_apt, 'Қосымша' => $note] as $k => $v)
		if ((string)$v !== '') $txt .= "<b>$k:</b> " . $h($v) . "\n";
	$txt .= "\n<b>Тауарлар:</b>\n";
	foreach ($lines as $l) $txt .= '• ' . $h($l['name']) . ': ' . $l['q'] . ' × ' . money($l['price']) . ' = ' . money($l['q'] * $l['price']) . "\n";
	if (!empty($gift)) $txt .= '🎁 ' . $h($gift['name']) . ": тегін (ұпайға алған)\n";
	if ($delivery) $txt .= "\n<b>Жеткізу:</b> " . money($delivery);
	if ($cb) $txt .= "\n<b>Кэшбэкпен төленді:</b> −" . money($cb);
	$txt .= "\n<b>Жалпы:</b> " . money($total) . "\n<b>Төлем:</b> " . (isset($in['pay_txt']) ? $h($in['pay_txt']) : 'төленбеген');
	tg_send($c, $txt);

	return [$oid, $num];
}

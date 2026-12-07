<?php
// Company menu with ordering. In the cabinet it is the "Мәзір" tab;
// on the QR host (qr.*) it is the whole site and needs no login.
// Links: /menu.php?c=<company slug>[&b=<branch id>][&t=<table no>]
// On a company's own domain (company.domain): https://bes-barmak.kz/ [?t=5&b=2], no ?c needed.
// &k=<category id> opens the menu at that category (QR on each page of a printed menu).
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/layout.php';
require_once __DIR__ . '/config/xpay.php';

$me = me();
if ($me && !profile_done($me) && !qr_mode()) $me = null; // unfinished profile orders like a guest
$c = current_company();
$own = domain_company() !== null; // company's own domain: only its menu, never the list of other places
$alias = $GLOBALS['menu_alias'] ?? null; // біріктірілген компанияның сілтемесі (?c=vimo-sushi), бөлек режимде
if ($c && !$own && !empty($_GET['c']) && slug_of($c) !== slug_clean((string)$_GET['c']) && !($alias && $alias['slug'] === slug_clean((string)$_GET['c']))) $c = null;
$s = $c ? menu_set((int)$c['id']) : null;
// A remembered place whose menu is off: show the list of open ones instead
if ($c && !$own && !$s['is_on'] && empty($_GET['c'])) { $c = null; $s = null; }

// Table and branch from the QR link stay for this company while the session lives
if ($c && isset($_GET['t'])) $_SESSION['menu_t'][(int)$c['id']] = mb_substr(trim(strip_tags((string)$_GET['t'])), 0, 30);
if ($c && isset($_GET['b'])) $_SESSION['menu_b'][(int)$c['id']] = (int)$_GET['b'];
// Үстел: «Үстелдер» бетіндегі атауымен (VIP-1 т.б.), олар жоқ болса — 1..«Үстел саны»
$tb = ($c && $s) ? menu_table((int)$c['id'], (string)($_SESSION['menu_t'][(int)$c['id']] ?? ''), (int)$s['tables'], (int)($_SESSION['menu_b'][(int)$c['id']] ?? 0)) : null;
$table = $tb ? $tb['name'] : '';

function out(array $r): void {
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($r, JSON_UNESCAPED_UNICODE);
	exit;
}

// Send the order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['send'])) {
	if (!csrf_ok()) out(['ok' => false, 'msg' => 'Бетті жаңартып, қайта көріңіз.']);
	if (!$c) out(['ok' => false, 'msg' => 'Мекеме табылмады.']);
	if (too_many('order', 5)) out(['ok' => false, 'msg' => 'Тым көп тапсырыс. Сәл кейін көріңіз.']);
	$in = [
		'type' => $_POST['type'] ?? 0,
			'branch' => $_SESSION['menu_b'][(int)$c['id']] ?? ($_POST['branch'] ?? 0),
			'table' => $table,
			'items' => $_POST['items'] ?? [],
			'name' => $_POST['name'] ?? '',
			'phone' => $_POST['phone'] ?? '',
			'address' => $_POST['address'] ?? '',
			'floor_apt' => $_POST['floor_apt'] ?? '',
			'zone' => $_POST['zone'] ?? 0,
			'comment' => $_POST['comment'] ?? '',
			'use_cb' => !empty($_POST['use_cb']) ? 1 : 0,
		];
	// Kaspi online (xpayment): the order is saved only after payment (full or prepay); the client goes to the payment page
	$xcfg = xpay_cfg((int)$c['id']);
	$pay = (string)($_POST['pay'] ?? '');
	if ($xcfg && ($pay !== 'later' || !xpay_opts($xcfg)['later'])) {
		$in['use_cb'] = 0; // онлайн төлемде кэшбэк жоқ (сома төлем кезінде өзгермесін)
		try {
			$did = xpay_draft_new($xcfg, $c, $in, $me, $pay === 'pre' ? 'pre' : 'full');
		} catch (RuntimeException $e) {
			out(['ok' => false, 'msg' => $e->getMessage()]);
		}
		hit('order');
		out(['ok' => true, 'pay' => 1, 'url' => '/pay.php?d=' . $did]);
	}
	try {
		[$oid, $num] = place_order($c, $in, $me);
	} catch (RuntimeException $e) {
		out(['ok' => false, 'msg' => $e->getMessage()]);
	}
	hit('order');
	$_SESSION['my_orders'][] = $oid;
	$_SESSION['my_orders'] = array_slice(array_unique($_SESSION['my_orders']), -20);
	out(['ok' => true, 'num' => $num, 'url' => ($me && !qr_mode() ? '/order.php?id=' : '/menu.php?o=') . $oid]);
}

// Status of an order made from this browser (guests, QR)
if (isset($_GET['o'])) {
	$oid = (int)$_GET['o'];
	if (!in_array($oid, array_map('intval', $_SESSION['my_orders'] ?? []), true)) { header('Location: /menu.php'); exit; }
	$q = db()->prepare('SELECT o.*, c.name company, c.id cid, t.name type_name FROM retail_orders o LEFT JOIN company c ON c.id = o.company_id
		LEFT JOIN retail_orders_type t ON t.id = o.order_type WHERE o.id = ?');
	$q->execute([$oid]);
	$o = $q->fetch();
	if (!$o) { header('Location: /menu.php'); exit; }
	$p = db()->prepare("SELECT op.quantity, op.price, COALESCE(NULLIF(p.name_kz, ''), p.name_ru) name FROM retail_orders_products op LEFT JOIN product p ON p.id = op.product_id WHERE op.order_id = ?");
	$p->execute([$oid]);
	$items = $p->fetchAll();
	$st = status_words('kz');
	$active = !in_array((int)$o['order_status'], array_merge(DONE_ST, REFUSED_ST), true);
	// Бөлек режимде — тапсырыс түскен точканың атауы
	$oc = ($o['cid'] && ($cc = company_by_id((int)$o['cid']))) ? $cc : null;
	if ($oc) $o['company'] = brand_name($oc, (int)($o['branch_id'] ?? 0));
	head('Тапсырыс №' . order_no($o), 'menu', $active ? '<meta http-equiv="refresh" content="30">' : '', $oc ? (string)$o['company'] : ($c ? (string)$c['name'] : ''));
	?>
	<p><a href="/menu.php">← Мәзір</a></p>
	<div class="card">
		<div class="row"><h1>№<?= order_no($o) ?></h1><?= badge($st[(int)$o['order_status']] ?? null) ?></div>
		<p class="muted"><?= e($o['company']) ?> · <?= e($o['type_name']) ?> · <?= dt($o['ins_dt']) ?></p>
		<ul class="items">
			<?php foreach ($items as $i): ?>
				<li><span><?= e(strip_tags((string)$i['name'])) ?> <small>× <?= (int)$i['quantity'] ?></small></span><span><?= money((int)$i['price'] * (int)$i['quantity']) ?></span></li>
			<?php endforeach; ?>
		</ul>
		<?php if ((int)$o['pay_delivery']): ?><div class="row"><span>Жеткізу</span><span><?= money((int)$o['pay_delivery']) ?></span></div><?php endif; ?>
		<div class="row total"><span>Барлығы</span><span><?= money((int)$o['total']) ?></span></div>
	</div>
	<?php if ($active): ?><p class="muted small center">Статус әр 30 секунд сайын жаңарады</p><?php endif; ?>
	<?php foot();
	exit;
}

// No company chosen: every place whose menu is turned on (this client's places first).
// If there is only one, it opens right away.
if (!$c) {
	$places = [];
	if (menu_on()) {
		$mine = $me ? my_clients((int)$me['id']) : '0';
		$places = db()->query("SELECT c.*,
				(SELECT MAX(cc.last_dt) FROM company_client cc WHERE cc.company_id = c.id AND cc.id IN ($mine)) mine
			FROM company c JOIN company_menu m ON m.company_id = c.id AND m.is_on = 1
			WHERE (c.end_dt IS NULL OR c.end_dt > NOW())" . (company_col('merged_into') ? ' AND c.merged_into IS NULL' : '') . "
			ORDER BY mine IS NULL, mine DESC, c.number, c.id")->fetchAll();
	}
	if (count($places) === 1) { header('Location: /menu.php?c=' . rawurlencode(slug_of($places[0]))); exit; }
	head('Мәзір', 'menu');
	?>
	<h1>Мәзір</h1>
	<?php if ($places): ?>
		<p class="muted">Мекемені таңдаңыз</p>
		<ul class="card list">
			<?php foreach ($places as $p): ?>
				<li><a href="/menu.php?c=<?= e(rawurlencode(slug_of($p))) ?>"><?= e($p['name']) ?></a><b><?= e(ucfirst((string)$p['city'])) ?></b></li>
			<?php endforeach; ?>
		</ul>
	<?php else: ?>
		<p class="empty">Әзірге мәзірі ашық мекеме жоқ.</p>
	<?php endif; ?>
	<?php foot();
	exit;
}

$name = (string)$c['name'];
if (!$s['is_on']) {
	head('Мәзір', 'menu', '', $name);
	echo '<h1>' . e($name) . '</h1><p class="empty">Мәзір әзірге ашылмаған.</p>';
	foot();
	exit;
}

$br = branches((int)$c['id']);
$bfix = (int)($_SESSION['menu_b'][(int)$c['id']] ?? 0);
if ($bfix && !in_array($bfix, array_map(fn($b) => (int)$b['id'], $br), true)) $bfix = 0;
// Точка бойынша бөлек мәзір (company.branch_menu): әр точканың өз тағамы мен бағасы, точка таңдалмаса — бірінші точка
$bmenu = branch_menu_on($c);
// QR мәзір (company.branch_qr): 0 Бірге — бір сілтеме, мәзір үстінде точка чиптері; 1 Бөлек — әр точканың өз сілтемесі, чипсіз,
// басқа точканың атауы клиентке көрінбейді. Мәзір ішіндегі сілтемелер точканы сақтайды ($mlink).
$bqr = count($br) > 1 && branch_qr_on($c);
// Бөлек: ?b-сыз негізгі сілтеме тек бірінші (негізгі) точканы ашады — таңдау беті де, басқа точка атауы да жоқ
$entry = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['c']) || domain_company())
	&& !isset($_GET['b']) && !isset($_GET['k']) && !isset($_GET['p']) && !isset($_GET['all']);
if ($bqr && $entry) $bfix = 0;
if ($bmenu && !$bfix && $br) $bfix = (int)$br[0]['id'];
if ($bmenu && $bfix) $_SESSION['menu_b'][(int)$c['id']] = $bfix; // тапсырыс осы точкаға (send POST сессиядан алады)
$bchips = $bmenu && !$bqr && count($br) > 1 && $table === '';
$cats = menu_items((int)$c['id'], $bmenu ? $bfix : 0);
// Бөлек режимде әр точка — өз бренді: атауы точканікі, көрінісі company_branch.menu_look (бос болса — компанияныкі)
if ($bqr && $bfix) {
	foreach ($br as $b) if ((int)$b['id'] === $bfix) $name = (string)$b['name'];
	if ($bl = branch_look($bfix)) $s['look'] = $bl;
}
$look = menu_look($s);
// Арнайы шаблон тек өз компаниясында (config/menu_tpls.php), басқада Негізгі
$look['tpl'] = mtpl_valid($look['tpl'], slug_of($c));
$types = menu_types($c, $s, $table !== '', $bfix ?: (count($br) === 1 ? (int)$br[0]['id'] : 0)); // точканың тапсырыс түрлері
$zbr = $bfix ?: (int)($br[0]['id'] ?? 0);
$zs = isset($types[1]) ? zones((int)$c['id'], $zbr) : [];

// Saved addresses of this client at this company
$addrs = [];
if ($me) {
	$q = db()->prepare('SELECT addresses FROM company_client WHERE company_id = ? AND user_id = ?');
	$q->execute([(int)$c['id'], (int)$me['id']]);
	$addrs = array_values(array_filter(array_map('trim', explode(';', (string)$q->fetchColumn())), 'strlen'));
}

$cfg = [
	'cid' => (int)$c['id'],
	'csrf' => csrf(),
	'types' => $types,
	'delivery' => (int)branch_ot($c, (int)$bfix)['delivery_price'],
	'zones' => array_map(fn($z) => ['id' => (int)$z['id'], 'name' => $z['name'], 'price' => (int)$z['price']], $zs),
	'min' => (int)menu_set_b($s, $c, (int)$bfix)['min_sum'],
	'guest' => !$me,
	'table' => $table !== '' ? 1 : 0,
	'branches' => $bfix || count($br) < 2 || $table !== '' ? [] : array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['name'], 'addr' => (string)$b['address']], $br),
	'addrs' => $addrs,
	'card' => (int)$look['card'],
	'upsell' => (int)$look['upsell'],
	'upsell_ids' => menu_recommend((int)$c['id'], $cats),
	'xpay' => ($xc = xpay_cfg((int)$c['id'])) ? xpay_opts($xc) : 0,
	'cb' => cb_wallet((int)$c['id'], $me) ?: 0, // кэшбэкпен төлеу: баланс пен шегі (%)
	'bid' => $bmenu ? $bfix : 0, // точка мәзірі: себет әр точкаға бөлек
];

// Menu link of this company: own domain needs no ?c; branch menus keep their branch (b=)
$blink = domain_company() ? '/menu.php?' : '/menu.php?c=' . rawurlencode($alias ? $alias['slug'] : slug_of($c)) . '&';
$mlink = $blink . ($bmenu && $bfix && !$alias && !($bqr && $bfix === (int)$br[0]['id']) ? 'b=' . $bfix . '&' : ''); // бөлек: негізгі точка мен біріктірілген атауға b= керек емес

// Catalog view (look.start, e.g. Бес Бармақ): first a page of category tiles, a tile opens the dishes (?k=);
// cards like a printed menu (photo, name, price), view only: no cart and no ordering.
$cat_mode = !empty($look['start']);
$start = $cat_mode && $cats && !isset($_GET['k']) && !isset($_GET['p']) && !isset($_GET['all']);
if ($cat_mode) $types = [];

$tpl = $look['tpl'];
$tcss = $tpl ? '<link rel="stylesheet" href="/assets/css/menu-t' . $tpl . '.css?v=' . @filemtime(__DIR__ . '/assets/css/menu-t' . $tpl . '.css') . '">' : '';
$GLOBALS['mn_nav'] = (bool)$tpl;
head('Мәзір · ' . $name, 'menu', '<link rel="stylesheet" href="/assets/css/menu.css?v=' . @filemtime(__DIR__ . '/assets/css/menu.css') . '">' . $tcss
	. '<style>:root{--green:' . e($look['accent']) . '}</style>', $name);
// Templates: a soft tile with an emoji stands in for a missing photo; a broken photo falls back to it too
$media = function (array $i, string $cat) use ($tpl, $look): string {
	$img = $i['img'] && $look['photos'] ? '<img src="' . e($i['img']) . '" alt="" loading="lazy" onerror="this.remove()">' : '';
	return '<div class="mn_ph" style="--h:' . ($i['id'] * 47 % 360) . '"><em aria-hidden="true">' . food_icon($i['name'], $cat) . '</em>' . $img . '</div>';
};
?>
<div class="mn_tpl<?= $tpl ? ' mn_t' . $tpl : '' ?><?= $cat_mode ? ' mn_old' : '' ?>">
<?php if ($tpl):
	// Template top row: where the order goes (table or branch address) and a cart button
	$bb = $bfix ? (array_values(array_filter($br, fn($b) => (int)$b['id'] === $bfix))[0] ?? null) : ($br[0] ?? null);
	$place = $table !== '' ? 'Үстел №' . $table : trim((string)($bb['address'] ?? ''));
?>
<div class="mn_topbar">
	<span class="mn_tb_ic"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg></span>
	<span class="mn_tb_t"><small><?= $table !== '' ? 'Сіз отырған орын' : (isset($types[1]) ? 'Жеткізу · самовывоз' : 'Мекеме') ?></small><b><?= e($place !== '' ? $place : $name) ?></b></span>
	<?php if ($types): ?><button type="button" class="mn_tcart" aria-label="Себет"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M5 8h14l-1.2 12.1a1 1 0 0 1-1 .9H7.2a1 1 0 0 1-1-.9zM9 10V6.5a3 3 0 0 1 6 0V10"/></svg><i class="mn_ncnt" hidden>0</i></button><?php endif; ?>
</div>
<?php endif; ?>
<div class="mn_head" id="mn_top">
	<?php if ($cat_mode && !$start): ?><a class="ms_back" href="<?= e(rtrim($mlink, '?&')) ?>">← Санаттар</a><?php endif; ?>
	<?php if ($tpl): ?><p class="mn_hi"><?= $table !== '' ? 'Қош келдіңіз!' : 'Бүгін не жейміз?' ?></p><?php endif; ?>
	<h1><?= e($name) ?></h1>
	<?php if ($table !== ''): ?><p class="mn_table">🍽 Үстел №<?= e($table) ?></p><?php endif; ?>
	<?php if (trim((string)$s['note']) !== ''): ?><p class="mn_note"><?= nl2br(e((string)$s['note'])) ?></p><?php endif; ?>
	<?php if ($bchips): // Бірге: точка чиптері (кассадағыдай), себет әр точкаға бөлек ?>
		<nav class="chips mn_brs" aria-label="Точка">
			<?php foreach ($br as $b): ?><a href="<?= e($blink . 'b=' . (int)$b['id']) ?>"<?= (int)$b['id'] === $bfix ? ' class="on" aria-current="true"' : '' ?> data-b="<?= (int)$b['id'] ?>"><?= e($b['name']) ?></a><?php endforeach; ?>
		</nav>
	<?php endif; ?>
	<?php if (!$types && !$cat_mode): ?><p class="alert"><?= plan_order_off((int)$c['id']) ? 'Онлайн тапсырыс уақытша қолжетімсіз. Мәзірді қарауға болады.' : 'Қазір мәзірден тапсырыс қабылданбайды, тек қарауға болады.' ?></p><?php endif; ?>
</div>

<?php if ($start): $n = 0; ?>
	<?php if ($look['search']): // search on the start page opens the whole menu filtered (?all=1&q=) ?>
		<form class="mn_find" action="/menu.php" method="get">
			<?php if (!domain_company()): ?><input type="hidden" name="c" value="<?= e(slug_of($c)) ?>"><?php endif; ?>
			<?php if (preg_match('/[?&]b=(\d+)/', $mlink, $bm)): ?><input type="hidden" name="b" value="<?= (int)$bm[1] ?>"><?php endif; ?>
			<input type="hidden" name="all" value="1">
			<input type="search" name="q" placeholder="Мәзірден іздеу" autocomplete="off" aria-label="Мәзірден іздеу" enterkeyhint="search">
		</form>
	<?php endif; ?>
	<div class="ms_grid">
		<?php foreach ($cats as $id => $k):
			$wide = ++$n % 5 === 0;
			// No category photo: the first dish photo of the category
			$kimg = ($k['img'] ?? '') !== '' ? $k['img'] : (string)(array_values(array_filter(array_column($k['items'], 'img')))[0] ?? ''); ?>
			<a class="ms_t<?= $wide ? ' ms_w' : '' ?><?= $kimg === '' ? ' ms_noimg' : '' ?>" href="<?= e($mlink . 'k=' . $id) ?>">
				<?php if ($kimg !== ''): ?><img src="<?= e($kimg) ?>" alt="" loading="<?= $n > 6 ? 'lazy' : 'eager' ?>" onerror="this.parentNode.classList.add('ms_noimg');this.remove()"><?php endif; ?>
				<em aria-hidden="true"><?= e(($k['icon'] ?? '') !== '' ? $k['icon'] : food_icon($k['name'], (string)($k['items'][0]['name'] ?? ''))) ?></em>
				<span><?= e($k['name']) ?></span>
			</a>
		<?php endforeach; ?>
	</div>
<?php elseif (!$cats): ?>
	<p class="empty">Мәзір бос.</p>
<?php else: ?>
	<?php if ($look['search']): ?><div class="mn_find"><input type="search" id="mn_q" placeholder="Мәзірден іздеу" autocomplete="off" aria-label="Мәзірден іздеу"><?php if ($tpl && !$cat_mode): ?><button type="button" class="mn_view" aria-label="Тізім не тор"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg></button><?php endif; ?></div><?php endif; ?>
	<nav class="mn_cats" id="cats">
		<?php if ($tpl): ?><a href="#mn_top" class="mn_all"><i aria-hidden="true">🍽️</i><span>Барлығы</span></a><?php endif; ?>
		<?php foreach ($cats as $id => $k): ?><a href="#cat<?= $id ?>"><i aria-hidden="true"<?= ($k['img'] ?? '') !== '' ? ' class="mn_cimg"' : '' ?>><?= cat_pic($k) ?></i><span><?= e($k['name']) ?></span></a><?php endforeach; ?>
	</nav>
	<p class="empty mn_none" hidden>Ештеңе табылмады.</p>
	<?php foreach ($cats as $id => $k): ?>
		<section class="mn_sec" id="cat<?= $id ?>">
			<h2><?= e($k['name']) ?><?php if ($tpl): ?> <small><?= count($k['items']) ?></small><?php endif; ?></h2>
			<div class="mn_grid<?= $look['layout'] === 'grid' || $cat_mode ? ' mn_tiles' : '' ?>">
				<?php foreach ($k['items'] as $i): ?>
					<div class="mn_it<?= $i['stop'] ? ' mn_it_stop' : '' ?>"<?= $i['stop'] ? ' data-stop="1"' : '' ?> data-id="<?= $i['id'] ?>" data-cat="<?= $id ?>" data-name="<?= e($i['name']) ?>" data-price="<?= $i['price'] ?>" data-desc="<?= e($i['desc']) ?>" data-img="<?= $look['photos'] ? e($i['img']) : '' ?>" data-ico="<?= e(food_icon($i['name'], $k['name'])) ?>" data-h="<?= $i['id'] * 47 % 360 ?>">
						<?= $media($i, $k['name']) ?>
						<div class="mn_it_b">
							<b><?= $i['nh'] ?></b>
							<?php if ($i['desc'] !== ''): ?><small><?= e($i['desc']) ?></small><?php endif; ?>
							<div class="row">
								<span class="mn_pr"><?= money($i['price']) ?></span>
								<?php if ($i['stop']): ?>
									<span class="mn_stop">Қазір жоқ</span>
								<?php elseif ($types): ?>
									<span class="mn_q"><button type="button" class="mn_minus" aria-label="Азайту">−</button><i>0</i><button type="button" class="mn_plus" aria-label="Қосу">+</button></span>
								<?php endif; ?>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endforeach; ?>
<?php endif; ?>

<?php if ($cats): ?>
<div class="mn_sheet mn_card" hidden>
	<div class="mn_box">
		<button type="button" class="mn_x mn_close" aria-label="Жабу">✕</button>
		<img class="mn_c_img" alt="" hidden>
		<div class="mn_c_ph" hidden><em aria-hidden="true"></em></div>
		<h2 class="mn_c_name"></h2>
		<p class="mn_c_desc"></p>
		<p class="mn_c_pr"></p>
		<div class="mn_up" hidden><h3>Тағы қосасыз ба?</h3><div class="mn_up_list"></div></div>
		<?php if ($types): ?>
			<div class="mn_c_foot">
				<span class="mn_q mn_c_q"><button type="button" class="mn_c_minus" aria-label="Азайту">−</button><i>1</i><button type="button" class="mn_c_plus" aria-label="Көбейту">+</button></span>
				<button type="button" class="mn_c_add">Қосу</button>
			</div>
		<?php endif; ?>
	</div>
</div>
<?php endif; ?>

<?php if ($types): ?>
<button type="button" class="mn_bar" hidden><span>Себет · <b class="mn_cnt">0</b></span><b class="mn_sum">0 ₸</b></button>

<div class="mn_sheet" hidden>
	<div class="mn_box">
		<div class="row"><h2>Себет</h2><button type="button" class="link mn_close" aria-label="Жабу">✕</button></div>
		<ul class="items mn_lines"></ul>
		<div class="mn_up mn_up_cart" hidden><h3>Тағы қосасыз ба?</h3><div class="mn_up_list"></div></div>
		<form class="mn_form">
			<?php if (count($types) > 1): ?>
				<div class="chips mn_types">
					<?php foreach ($types as $t => $tn): ?><label><input type="radio" name="type" value="<?= $t ?>"<?= $t === array_key_first($types) ? ' checked' : '' ?>><span><?= e($tn) ?></span></label><?php endforeach; ?>
				</div>
			<?php else: ?>
				<input type="hidden" name="type" value="<?= array_key_first($types) ?>">
				<p class="muted"><?= e(reset($types)) ?></p>
			<?php endif; ?>

			<?php if ($cfg['branches']): ?>
				<label class="mn_f_branch">Мекеме
					<select name="branch">
						<?php foreach ($cfg['branches'] as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name'] . ($b['addr'] !== '' ? ' · ' . $b['addr'] : '')) ?></option><?php endforeach; ?>
					</select>
				</label>
			<?php endif; ?>

			<?php if (!$me): ?>
				<label>Атыңыз <input name="name" maxlength="60" autocomplete="given-name"<?= $table !== '' ? '' : ' required' ?>></label>
				<label>Телефон <?= phone_input('', $table === '') ?></label>
			<?php endif; ?>

			<div class="mn_dlv" data-t="1">
				<?php if ($cfg['zones']): ?>
					<label>Көше / аудан
						<select name="zone">
							<option value="">Таңдаңыз</option>
							<?php foreach ($cfg['zones'] as $z): ?><option value="<?= $z['id'] ?>" data-price="<?= $z['price'] ?>"><?= e($z['name']) ?> · <?= money($z['price']) ?></option><?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
				<label>Мекенжай
					<input name="address" maxlength="200" list="mn_addrs" placeholder="Көше, үй" autocomplete="street-address">
					<?php if ($addrs): ?><datalist id="mn_addrs"><?php foreach ($addrs as $a): ?><option value="<?= e($a) ?>"><?php endforeach; ?></datalist><?php endif; ?>
				</label>
				<label>Қабат, пәтер <input name="floor_apt" maxlength="30" placeholder="4 қабат, 15 пәтер"></label>
			</div>
			<label>Ескертпе <input name="comment" maxlength="300" placeholder="Мысалы: ащы болмасын"></label>

			<div class="mn_tot">
				<div class="row mn_dlv" data-t="1"><span>Жеткізу</span><span class="mn_dsum"></span></div>
				<?php if ($cfg['cb']): ?>
					<label class="mn_cb"><input type="checkbox" name="use_cb" value="1"><span>Кэшбэкпен төлеу <small>баланс <?= money($cfg['cb']['bal']) ?><?= $cfg['cb']['max'] ? ', сомасының ' . $cfg['cb']['max'] . '%-ына дейін' : '' ?></small></span></label>
					<div class="row mn_cbrow" hidden><span>Кэшбэк</span><span class="mn_cbsum"></span></div>
				<?php endif; ?>
				<div class="row total"><span>Барлығы</span><span class="mn_total"></span></div>
				<?php if ($cfg['xpay']): $xo = $cfg['xpay']; ?>
					<div class="mn_pay" role="radiogroup" aria-label="Төлем">
						<?php if ($xo['pre']): ?><label class="mn_po" data-pre="1"><input type="radio" name="pay" value="pre"<?= $xo['def'] === 'pre' ? ' checked' : '' ?>><span class="mn_po_t"><b>Предоплата</b><small><?= money($xo['pre']) ?> қазір, қалғаны кейін</small></span><i class="mn_po_c"></i></label><?php endif; ?>
						<?php if ($xo['full']): ?><label class="mn_po"><input type="radio" name="pay" value="full"<?= $xo['def'] === 'full' ? ' checked' : '' ?>><span class="mn_po_t"><b>Толық төлеу</b><small>Бүкіл сома қазір</small></span><i class="mn_po_c"></i></label><?php endif; ?>
						<?php if ($xo['later']): ?><label class="mn_po"><input type="radio" name="pay" value="later"<?= $xo['def'] === 'later' ? ' checked' : '' ?>><span class="mn_po_t"><b>Алғанда төлеймін</b><small>Қолма-қол не Kaspi</small></span><i class="mn_po_c"></i></label><?php endif; ?>
					</div>
					<p class="mn_pay_n"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>Kaspi арқылы. Тапсырыс төлемнен кейін қабылданады.</p>
				<?php else: ?>
					<p class="muted small">Төлем тапсырысты алғанда (қолма-қол немесе Kaspi).</p>
				<?php endif; ?>
			</div>
			<p class="alert mn_err" hidden></p>
			<button type="submit" class="mn_send"><?= $cfg['xpay'] && $cfg['xpay']['def'] !== 'later' ? 'Төлеу' : 'Тапсырыс беру' ?></button>
		</form>
	</div>
</div>

<div class="mn_sheet mn_done" hidden>
	<div class="mn_box center">
		<div class="mn_ok">✓</div>
		<h2>Тапсырыс қабылданды</h2>
		<p>Тапсырыс нөмірі <b class="mn_num"></b>. Жақында хабарласамыз.</p>
		<p><a class="btn mn_link" href="#">Тапсырысты көру</a></p>
	</div>
</div>
<?php endif; ?>
<?php if ($tpl && !$cat_mode): // catalog view needs no bottom bar ?>
<nav class="mn_nav" aria-label="Мәзір бөлімдері">
	<a href="#mn_top" class="mn_nv on" data-go="top"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M4 10.5 12 4l8 6.5V19a1 1 0 0 1-1 1h-4.5v-5h-5v5H5a1 1 0 0 1-1-1z"/></svg><span>Мәзір</span></a>
	<?php if ($look['search'] && $cats && !$start): ?><a href="#" class="mn_nv" data-go="find"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/></svg><span>Іздеу</span></a><?php endif; ?>
	<?php if ($types && $cats): ?><a href="#" class="mn_nv" data-go="cart"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M5 8h14l-1.2 12.1a1 1 0 0 1-1 .9H7.2a1 1 0 0 1-1-.9zM9 10V6.5a3 3 0 0 1 6 0V10"/></svg><span>Себет</span><i class="mn_ncnt" hidden>0</i></a><?php endif; ?>
	<?php if (!qr_mode()): ?>
		<a href="<?= $me ? '/orders.php' : '/login.php' ?>" class="mn_nv"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M7 3h10l2 3v14a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V6zM9 10h6M9 14h6"/></svg><span><?= $me ? 'Тапсырыстар' : 'Кіру' ?></span></a>
		<?php if ($me): ?><a href="/profile.php" class="mn_nv"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/></svg><span>Профиль</span></a><?php endif; ?>
	<?php elseif (!$cat_mode): // QR: the client can sign in to his own account (name and phone fill in, orders go to his account) ?>
		<a href="<?= $me ? '/exit.php' : '/login.php' ?>" class="mn_nv"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/></svg><span><?= $me ? 'Шығу' : 'Кіру' ?></span></a>
	<?php endif; ?>
</nav>
<?php endif; ?>
</div>
<?php if ($cats && !$start): ?>
<script>window.MENU = <?= json_encode($cfg, JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="/assets/js/menu.js?v=<?= @filemtime(__DIR__ . '/assets/js/menu.js') ?>"></script>
<?php endif; ?>
<?php foot();

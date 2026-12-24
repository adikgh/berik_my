<?php
// Клиент программасының ойын бөлімі: ұпай, күнделікті белгі, дөңгелек, шағын ойын, тапсырмалар, сыйлықтар.
// Кестелер: company_game (баптау), company_reward (сыйлықтар), company_client_point (ұпай қозғалысы),
// company_client_reward (клиент алған сыйлықтар). Кесте жоқ не is_on = 0 болса, бөлім мүлде көрінбейді.
// Ұпай балансы бөлек сақталмайды: company_client_point қосындысы. Бір оқиға екі рет жазылмайды (UNIQUE client_id, type, ref).
// Ақша жұмсалатын жалғыз жер — company_reward: мекеме қай тағамды неше ұпайға беретінін өзі қояды.

class game {
	const DEF = [
		'per' => 100,                             // әр неше теңгеге 1 ұпай (аяқталған тапсырыстан)
		'daily' => [5, 5, 10, 10, 15, 15, 30],    // қатарынан 1..7-күн
		'wheel' => [[10, 30], [20, 26], [30, 18], [50, 12], [15, 8], [100, 4], [25, 1], [300, 1]], // [ұпай, салмағы]
		'play_max' => 20,                         // шағын ойыннан күніне ең көбі
		'reward_days' => 30,                      // алынған сыйлық неше күн жарамды
	];
	// Деңгейлер: аяқталған тапсырыс саны (бүкіл тарих) => ұпай көбейткіші
	const LEVELS = [['n' => 0, 'k' => 'guest', 'x' => 1.0], ['n' => 3, 'k' => 'student', 'x' => 1.0], ['n' => 10, 'k' => 'samurai', 'x' => 1.25],
		['n' => 25, 'k' => 'sensei', 'x' => 1.5], ['n' => 50, 'k' => 'shogun', 'x' => 2.0]];

	private static $cfg = [];

	public static function cfg(int $cid): ?array {
		if (!array_key_exists($cid, self::$cfg)) {
			self::$cfg[$cid] = null;
			if (table_on('company_game') && table_on('company_client_point') && table_on('company_reward') && table_on('company_client_reward')) {
				$q = db()->prepare('SELECT * FROM company_game WHERE company_id = ? AND is_on = 1');
				$q->execute([$cid]);
				if ($r = $q->fetch()) {
					$j = json_decode((string)$r['cfg'], true);
					self::$cfg[$cid] = array_merge(self::DEF, is_array($j) ? array_intersect_key($j, self::DEF) : [], ['from' => (string)$r['from_dt']]);
				}
			}
		}
		return self::$cfg[$cid];
	}

	// Ұпай жазу. Осы ref бұрын жазылса false
	public static function add(int $cid, int $client, string $type, int $amount, string $ref): bool {
		$q = db()->prepare('INSERT IGNORE INTO company_client_point (company_id, client_id, type, ref, amount, ins_dt) VALUES (?, ?, ?, ?, ?, ?)');
		$q->execute([$cid, $client, $type, $ref, $amount, date('Y-m-d H:i:s')]);
		return $q->rowCount() > 0;
	}

	public static function balance(int $client): int {
		$q = db()->prepare('SELECT COALESCE(SUM(amount), 0) FROM company_client_point WHERE client_id = ?');
		$q->execute([$client]);
		return (int)$q->fetchColumn();
	}

	private static function has(int $client, string $type, string $ref): bool {
		$q = db()->prepare('SELECT 1 FROM company_client_point WHERE client_id = ? AND type = ? AND ref = ?');
		$q->execute([$client, $type, $ref]);
		return (bool)$q->fetchColumn();
	}

	// Ресторан күні 06:00-де ауысады, күнделікті санақтар да солай
	public static function day(int $shift = 0): string {
		return date('Y-m-d', time() - 6 * 3600 + $shift * 86400);
	}

	public static function done_orders(int $cid, int $client): int {
		$q = db()->prepare('SELECT COUNT(*) FROM retail_orders WHERE client_id = ? AND company_id = ? AND paid = 1 AND order_status = 4');
		$q->execute([$client, $cid]);
		$n = (int)$q->fetchColumn();
		if (col_on('company_client', 'ext_orders_cnt')) {
			$q = db()->prepare('SELECT ext_orders_cnt FROM company_client WHERE id = ?');
			$q->execute([$client]);
			$n += (int)$q->fetchColumn();
		}
		return $n;
	}

	public static function level(int $orders): array {
		$i = 0;
		foreach (self::LEVELS as $k => $l) if ($orders >= $l['n']) $i = $k;
		$next = self::LEVELS[$i + 1] ?? null;
		return ['i' => $i, 'key' => self::LEVELS[$i]['k'], 'x' => self::LEVELS[$i]['x'], 'from' => self::LEVELS[$i]['n'], 'next' => $next ? $next['n'] : 0, 'next_key' => $next ? $next['k'] : ''];
	}

	// Клиент программаны ашқанда: аяқталған тапсырыстарға ұпай, бас тартылғанынан қайтару
	public static function sync(int $cid, int $client): void {
		$c = self::cfg($cid);
		if (!$c) return;
		$db = db();
		// Аяқталған еді, кейін статусы өзгерді: ұпайы алынады
		$db->prepare("DELETE p FROM company_client_point p JOIN retail_orders o ON o.id = CAST(p.ref AS UNSIGNED) WHERE p.client_id = ? AND p.type = 'order' AND (o.order_status <> 4 OR o.client_id <> p.client_id)")->execute([$client]);
		// Сыйлық салынған тапсырыс қайтарылса, сыйлық клиентке қайтады
		$db->prepare("UPDATE company_client_reward r JOIN retail_orders o ON o.id = r.order_id SET r.status = 'new', r.order_id = NULL WHERE r.client_id = ? AND r.status = 'used' AND o.order_status IN (5, 6, 10)")->execute([$client]);
		$q = $db->prepare("SELECT o.id, (SELECT COALESCE(SUM(op.quantity * op.price), 0) FROM retail_orders_products op WHERE op.order_id = o.id) food
			FROM retail_orders o LEFT JOIN company_client_point p ON p.client_id = o.client_id AND p.type = 'order' AND p.ref = CAST(o.id AS CHAR)
			WHERE o.client_id = ? AND o.company_id = ? AND o.paid = 1 AND o.order_status = 4 AND o.ins_dt >= ? AND p.id IS NULL LIMIT 200");
		$q->execute([$client, $cid, $c['from']]);
		$rows = $q->fetchAll();
		if (!$rows) return;
		$x = self::level(self::done_orders($cid, $client))['x'];
		foreach ($rows as $r) {
			$n = (int)floor((int)$r['food'] / max(1, (int)$c['per']) * $x);
			if ($n > 0) self::add($cid, $client, 'order', $n, (string)(int)$r['id']);
		}
	}

	// Күнделікті белгі: қатарынан нешінші күн (1..7, сосын қайта басынан) және бүгін алынды ма
	public static function daily(int $cid, int $client): array {
		$q = db()->prepare("SELECT ref FROM company_client_point WHERE client_id = ? AND type = 'daily' ORDER BY ref DESC LIMIT 60");
		$q->execute([$client]);
		$days = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
		$done = isset($days[self::day()]);
		$n = 0;
		for ($i = $done ? 0 : -1; isset($days[self::day($i)]); $i--) $n++;
		$c = self::cfg($cid);
		$len = count($c['daily']);
		return ['done' => $done, 'streak' => $n, 'pos' => $done ? ($n - 1) % $len : $n % $len, 'plan' => $c['daily']];
	}

	public static function daily_take(int $cid, int $client): int {
		$d = self::daily($cid, $client);
		if ($d['done']) return 0;
		$n = (int)$d['plan'][$d['pos']];
		return self::add($cid, $client, 'daily', $n, self::day()) ? $n : 0;
	}

	// Дөңгелек: әр аяқталған тапсырысқа бір айналдыру (ойын қосылған күннен бастап)
	public static function spins(int $cid, int $client): int {
		return count(self::spin_refs($client));
	}
	private static function spin_refs(int $client): array {
		$q = db()->prepare("SELECT o.ref FROM company_client_point o LEFT JOIN company_client_point s ON s.client_id = o.client_id AND s.type = 'spin' AND s.ref = o.ref
			WHERE o.client_id = ? AND o.type IN ('order', 'bonus_spin') AND s.id IS NULL ORDER BY o.id");
		$q->execute([$client]);
		return $q->fetchAll(PDO::FETCH_COLUMN);
	}
	public static function spin(int $cid, int $client): ?array {
		$w = self::cfg($cid)['wheel'];
		foreach (self::spin_refs($client) as $ref) {
			$r = random_int(1, max(1, (int)array_sum(array_column($w, 1))));
			$hit = 0;
			foreach ($w as $i => $s) { $r -= (int)$s[1]; if ($r <= 0) { $hit = $i; break; } }
			if (self::add($cid, $client, 'spin', (int)$w[$hit][0], (string)$ref)) return ['i' => $hit, 'points' => (int)$w[$hit][0]];
		}
		return null;
	}

	// Шағын ойын: ұпай күніне бір рет жазылады, шегі play_max (нәтижені телефон жібереді, сондықтан шек серверде)
	public static function play(int $cid, int $client, int $score): int {
		$n = min((int)self::cfg($cid)['play_max'], (int)floor(max(0, $score) / 5));
		if ($n < 1) return 0;
		return self::add($cid, $client, 'play', $n, self::day()) ? $n : 0;
	}

	// Тапсырмалар: орындалуын база өзі санайды
	public static function quests(int $cid, int $client): array {
		$from = max(date('Y-m-01 00:00:00'), self::cfg($cid)['from']);
		$q = db()->prepare('SELECT COUNT(*) n, COALESCE(MAX(o.total), 0) mx FROM retail_orders o WHERE o.client_id = ? AND o.company_id = ? AND o.paid = 1 AND o.order_status = 4 AND o.ins_dt >= ?');
		$q->execute([$client, $cid, $from]);
		$m = $q->fetch();
		$q = db()->prepare('SELECT COUNT(DISTINCT p.catalog_id) FROM retail_orders o JOIN retail_orders_products op ON op.order_id = o.id JOIN product p ON p.id = op.product_id
			WHERE o.client_id = ? AND o.company_id = ? AND o.paid = 1 AND o.order_status = 4 AND o.ins_dt >= ?');
		$q->execute([$client, $cid, $from]);
		$cats = (int)$q->fetchColumn();
		$q = db()->prepare("SELECT COUNT(*) FROM company_client_point p JOIN retail_orders o ON o.id = CAST(p.ref AS UNSIGNED) WHERE p.client_id = ? AND p.type = 'app' AND o.order_status = 4");
		$q->execute([$client]);
		$app = (int)$q->fetchColumn();
		$mon = date('Y-m');
		$all = [
			['key' => 'first_app', 'ref' => 'first_app', 'have' => $app, 'need' => 1, 'points' => 50],
			['key' => 'month3', 'ref' => 'month3.' . $mon, 'have' => (int)$m['n'], 'need' => 3, 'points' => 60],
			['key' => 'taste3', 'ref' => 'taste3.' . $mon, 'have' => $cats, 'need' => 3, 'points' => 40],
			['key' => 'big', 'ref' => 'big.' . $mon, 'have' => (int)$m['mx'], 'need' => 10000, 'points' => 40],
			['key' => 'streak7', 'ref' => 'streak7', 'have' => self::daily($cid, $client)['streak'], 'need' => 7, 'points' => 30],
		];
		$out = [];
		foreach ($all as $a) {
			$a['taken'] = self::has($client, 'quest', $a['ref']);
			$a['have'] = $a['taken'] ? $a['need'] : min($a['have'], $a['need']);
			$out[] = $a;
		}
		return $out;
	}
	public static function quest_take(int $cid, int $client, string $key): int {
		foreach (self::quests($cid, $client) as $a)
			if ($a['key'] === $key && !$a['taken'] && $a['have'] >= $a['need'] && self::add($cid, $client, 'quest', $a['points'], $a['ref'])) return $a['points'];
		return 0;
	}

	// Ұпайға алынатын сыйлықтар (тек сатылымдағы тағам)
	public static function rewards(int $cid): array {
		$q = db()->prepare("SELECT r.id, r.points, r.product_id, COALESCE(NULLIF(r.name, ''), NULLIF(p.name_kz, ''), p.name_ru) name, p.img, p.catalog_id, k.name_ru cat
			FROM company_reward r JOIN product p ON p.id = r.product_id AND p.arh = 0 JOIN product_catalog k ON k.id = p.catalog_id AND k.company_id = r.company_id
			WHERE r.company_id = ? AND r.active = 1 AND r.points > 0 ORDER BY r.points, r.id");
		$q->execute([$cid]);
		return $q->fetchAll();
	}

	// Сыйлық алу: ұпай шегеріледі, сыйлық «менің сыйлықтарым» ішіне түседі. Қатар екі сұрау балансты минусқа түсірмейді (FOR UPDATE)
	public static function buy(int $cid, int $client, int $rid): ?string {
		$r = null;
		foreach (self::rewards($cid) as $x) if ((int)$x['id'] === $rid) $r = $x;
		if (!$r) return 'none';
		$db = db();
		$db->beginTransaction();
		try {
			$db->prepare('SELECT id FROM company_client WHERE id = ? FOR UPDATE')->execute([$client]);
			if (self::balance($client) < (int)$r['points']) { $db->rollBack(); return 'points'; }
			$db->prepare("INSERT INTO company_client_reward (company_id, client_id, reward_id, product_id, name, points, status, exp_dt, ins_dt) VALUES (?, ?, ?, ?, ?, ?, 'new', ?, ?)")
				->execute([$cid, $client, $rid, (int)$r['product_id'], strip_tags((string)$r['name']), (int)$r['points'],
					date('Y-m-d 23:59:59', time() + 86400 * (int)self::cfg($cid)['reward_days']), date('Y-m-d H:i:s')]);
			self::add($cid, $client, 'reward', -(int)$r['points'], (string)$db->lastInsertId());
			$db->commit();
		} catch (Throwable $e) { $db->rollBack(); throw $e; }
		return null;
	}

	public static function my_rewards(int $client): array {
		$q = db()->prepare("SELECT id, product_id, name, points, exp_dt FROM company_client_reward WHERE client_id = ? AND status = 'new' AND exp_dt >= ? ORDER BY exp_dt, id");
		$q->execute([$client, date('Y-m-d H:i:s')]);
		return $q->fetchAll();
	}

	// place_order транзакциясының ішінен шақырылады
	public static function use_reward(int $cid, int $client, int $id, int $oid): ?array {
		if (!self::cfg($cid)) return null;
		$q = db()->prepare("SELECT id, product_id, name FROM company_client_reward WHERE id = ? AND client_id = ? AND company_id = ? AND status = 'new' AND exp_dt >= ? FOR UPDATE");
		$q->execute([$id, $client, $cid, date('Y-m-d H:i:s')]);
		$r = $q->fetch();
		if (!$r) return null;
		db()->prepare("UPDATE company_client_reward SET status = 'used', order_id = ?, use_dt = ? WHERE id = ?")->execute([$oid, date('Y-m-d H:i:s'), $id]);
		return $r;
	}

	public static function state(int $cid, int $client): ?array {
		$c = self::cfg($cid);
		if (!$c) return null;
		self::sync($cid, $client);
		$n = self::done_orders($cid, $client);
		return ['points' => self::balance($client), 'orders' => $n, 'level' => self::level($n), 'daily' => self::daily($cid, $client),
			'spins' => self::spins($cid, $client), 'wheel' => array_map(fn($w) => (int)$w[0], $c['wheel']),
			'played' => self::has($client, 'play', self::day()), 'play_max' => (int)$c['play_max'], 'per' => (int)$c['per'],
			'quests' => self::quests($cid, $client), 'mine' => array_map(fn($r) => ['id' => (int)$r['id'], 'product_id' => (int)$r['product_id'], 'name' => $r['name'], 'exp' => substr($r['exp_dt'], 0, 10)], self::my_rewards($client))];
	}
}

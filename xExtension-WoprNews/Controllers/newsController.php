<?php
declare(strict_types=1);

final class FreshExtension_news_Controller extends FreshRSS_ActionController {
	/** @var array<string,mixed> Daten für die Ansichten */
	public static array $data = [];

	private const HOURS = 36;
	/** So viele Topthemen gehen rein nach Gewicht, die übrigen Plätze an Rubriken, die sonst fehlen. */
	private const TOP_MAIN = 5;
	/** Karten auf einer Rubrikseite. */
	private const PER_PAGE = 48;
	/** So weit wird eine Artikelseite auf der Suche nach dem Vorschaubild gelesen. */
	private const PAGE_MAX = 400_000;
	private const PER_SECTION = 9;
	private const EVENTS = 'Termine'; // Rubrik mit Feeds, deren Text mit einem Datum beginnt
	private const IMAGE_MAX = 6 * 1024 * 1024;
	private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

	#[\Override]
	public function firstAction(): void {
		// Ohne Anmeldung gibt es nur Lesezugriff auf die öffentliche Auswahl (das Standardkonto).
		$public = in_array(Minz_Request::actionName(), ['index', 'top', 'image'], true);
		if (!FreshRSS_Auth::hasAccess() && !($public && FreshRSS_Auth::allowAnonymous())) {
			// Nach der Anmeldung hierher zurück.
			Minz_Request::forward(['c' => 'auth', 'a' => 'login', 'params' => [
				'original_request' => Minz_Url::serialize(['c' => 'news', 'a' => 'index'])]], true);
			exit;
		}
		$this->_csp([
			'default-src' => "'self'",
			'frame-ancestors' => "'none'",
			'form-action' => "'self'",
			'base-uri' => "'none'",
		]);
		$this->view->_layout(null);
	}

	public function indexAction(): void {
		$cats = $this->categories();
		$current = Minz_Request::paramInt('cat');
		$view = ['cats' => $cats, 'current' => isset($cats[$current]) ? $current : 0, 'top' => [], 'sections' => [], 'events' => []];
		if ($view['current'] && $cats[$current]['name'] === self::EVENTS) {
			$view['events'] = $this->events($current, 100);
		} elseif ($view['current']) {
			// Seite 2 und weitere holt news.js beim Scrollen. "bis" hält die Reihenfolge fest, auch wenn inzwischen Neues ankommt.
			$page = max(1, min(100, Minz_Request::paramInt('page')));
			$until = Minz_Request::paramInt('until');
			$until = $page > 1 && $until > 0 ? min($until, time() + 3600) : time() + 3600;
			$cards = $this->category($cats[$current]['feeds'], $page * self::PER_PAGE + 1, $until);
			$view['top'] = array_slice($cards, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
			$view['next'] = count($cards) > $page * self::PER_PAGE ? _url('news', 'index', 'cat', $current, 'page', $page + 1, 'until', $until) : '';
		} else {
			$view['top'] = $this->topics($cats);
			$shown = [];
			foreach ($view['top'] as $topic) {
				foreach ($topic as $a) {
					$shown[$a['link']] = true;
				}
			}
			foreach ($cats as $id => $cat) {
				if ($cat['name'] === self::EVENTS) {
					$view['events'] = $this->events($id, 6);
				} else {
					$view['sections'][$id] = $this->mix(array_filter($this->articles('c', $id, 150), fn($a) => !isset($shown[$a['link']])));
					foreach ($view['sections'][$id] as $a) {
						$shown[$a['link']] = true; // dieselbe Meldung nicht in zwei Rubriken
					}
				}
			}
		}
		$this->show('index', $view);
	}

	/** Topthemen als JSON, für den Block auf der Landingpage. */
	public function topAction(): void {
		$out = [];
		foreach (array_slice($this->topics($this->categories()), 0, 6) as $topic) {
			$a = $topic[0];
			$out[] = ['title' => $a['title'], 'link' => $a['link'], 'image' => $this->topicImage($topic), 'date' => $a['date'],
				'sources' => array_values(array_unique(array_column($topic, 'source')))];
		}
		header('Content-Type: application/json; charset=UTF-8');
		header('Cache-Control: private, max-age=300');
		// Lesbar für die Landingpage auf einer anderen Adresse. Ohne Cookies, also nur die öffentliche Auswahl.
		header('Access-Control-Allow-Origin: *');
		echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		exit;
	}

	public function feedsAction(): void {
		$catalog = json_decode((string)file_get_contents(dirname(__DIR__) . '/catalog.json'), true);
		$have = [];
		foreach (FreshRSS_Factory::createFeedDao()->listFeeds() as $f) {
			$have[htmlspecialchars_decode($f->url(), ENT_QUOTES)] = true;
		}
		foreach ($catalog as $cat => $feeds) {
			$catalog[$cat] = array_filter($feeds, fn($url) => !isset($have[$url]));
		}
		$this->show('feeds', ['cats' => $this->categories(withEmpty: true), 'catalog' => array_filter($catalog),
			'message' => Minz_Session::paramString('woprnews'), 'failed' => Minz_Session::paramBoolean('woprnews_bad')]);
		Minz_Session::_params(['woprnews' => false, 'woprnews_bad' => false]);
	}

	public function addAction(): void {
		$this->requirePost();
		$url = trim(Minz_Request::paramString('url', plaintext: true));
		if ($url !== '' && !preg_match('#^https?://#i', $url)) {
			$url = 'https://' . $url;
		}
		$new = trim(Minz_Request::paramString('new_category'));
		$cat = Minz_Request::paramInt('category');
		if ($new !== '') {
			$found = FreshRSS_Factory::createCategoryDao()->searchByName($new);
			$cat = $found === null ? 0 : $found->id();
		}
		try {
			$feed = FreshRSS_feed_Controller::addFeed($url, '', $cat, $cat > 0 ? '' : $new);
			$this->back('„' . htmlspecialchars_decode($feed->name(), ENT_QUOTES) . '“ ist jetzt dabei.');
		} catch (FreshRSS_AlreadySubscribed_Exception) {
			$this->back('Diese Quelle hast du schon.', true);
		} catch (Exception $e) {
			Minz_Log::warning('Wopr News: ' . $e->getMessage());
			$this->back('Dort wurde kein Feed gefunden. Manche Seiten bieten keinen an.', true);
		}
	}

	public function removeAction(): void {
		$this->requirePost();
		$feed = FreshRSS_Factory::createFeedDao()->searchById(Minz_Request::paramInt('id'));
		if ($feed !== null && FreshRSS_feed_Controller::deleteFeed($feed->id())) {
			$this->back('„' . htmlspecialchars_decode($feed->name(), ENT_QUOTES) . '“ ist entfernt.');
		}
		$this->back('Diese Quelle gibt es nicht mehr.', true);
	}

	public function moveAction(): void {
		$this->requirePost();
		FreshRSS_feed_Controller::moveFeed(Minz_Request::paramInt('id'), Minz_Request::paramInt('category'));
		$this->back('Verschoben.');
	}

	public function refreshAction(): void {
		$this->requirePost();
		session_write_close();
		FreshRSS_feed_Controller::actualizeFeedsAndCommit();
		Minz_Request::forward(['c' => 'news'], true);
		exit;
	}

	/** Gelesenes merken, damit es auch in der Handy-App als gelesen gilt. */
	public function readAction(): void {
		$this->requirePost();
		$id = Minz_Request::paramString('id');
		if (ctype_digit($id)) {
			FreshRSS_Factory::createEntryDao()->markRead($id, true);
		}
		http_response_code(204);
		exit;
	}

	/** Bilder über den eigenen Server laden, damit die Verlage den Leser nicht sehen. */
	public function imageAction(): void {
		$url = Minz_Request::paramString('u', plaintext: true);
		$page = Minz_Request::paramBoolean('p');
		if (!hash_equals(self::sign(($page ? 'page:' : '') . $url), Minz_Request::paramString('s', plaintext: true))) {
			http_response_code(403);
			exit;
		}
		session_write_close(); // sonst warten alle Bilder aufeinander
		$dir = CACHE_PATH . '/woprnews';
		if (!is_dir($dir)) {
			@mkdir($dir, 0770, true);
		}
		$file = $dir . '/' . hash('sha256', ($page ? 'page:' : '') . $url);
		if (!is_file($file) || filemtime($file) < time() - 7 * 86400) {
			$source = $page ? self::previewUrl($url) : $url;
			$data = $source === '' ? '' : self::download($source);
			file_put_contents($file . '.tmp' . getmypid(), $data);
			rename($file . '.tmp' . getmypid(), $file);
			if (random_int(1, 200) === 1) {
				foreach (glob($dir . '/*') ?: [] as $old) {
					if (filemtime($old) < time() - 7 * 86400) {
						@unlink($old);
					}
				}
			}
		}
		$type = filesize($file) > 0 ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($file) : '';
		if (!in_array($type, self::IMAGE_TYPES, true)) {
			http_response_code(404); // auch Fehlschläge bleiben im Cache, damit niemand bestürmt wird
			exit;
		}
		header('Content-Type: ' . $type);
		header('Content-Length: ' . filesize($file));
		header('X-Content-Type-Options: nosniff');
		header("Content-Security-Policy: default-src 'none'; sandbox");
		header_remove('Pragma');
		header_remove('Expires');
		header('Cache-Control: private, max-age=604800, immutable');
		readfile($file);
		exit;
	}

	// --- Daten ---

	/** @return array<int,array{name:string,feeds:array<int,string>}> */
	private function categories(bool $withEmpty = false): array {
		$out = [];
		foreach (FreshRSS_Factory::createCategoryDao()->listCategories(prePopulateFeeds: true) as $c) {
			$feeds = [];
			foreach ($c->feeds() as $f) {
				$feeds[$f->id()] = self::plain($f->name());
			}
			if ($feeds || $withEmpty) {
				$out[$c->id()] = ['name' => self::plain($c->name()), 'feeds' => $feeds];
			}
		}
		// Reihenfolge des Anlegens; "Unkategorisiert" (1) ans Ende.
		uksort($out, fn($a, $b) => [$a === 1, $a] <=> [$b === 1, $b]);
		return $out;
	}

	/** @return list<array<string,mixed>> */
	private function articles(string $type, int $id, int $limit): array {
		static $names = null;
		$names ??= array_map(fn($f) => self::plain($f->name()), FreshRSS_Factory::createFeedDao()->listFeeds());
		$out = [];
		$titles = [];
		foreach (FreshRSS_Factory::createEntryDao()->listWhere($type, $id, sort: 'date', order: 'DESC', limit: $limit) as $e) {
			$title = preg_replace('/^POL-[A-Z]+: /', '', self::plain($e->title())) ?? '';
			if (preg_match('/^(heise-Angebot|Anzeige)\b/i', $title)) {
				continue; // Werbung im Nachrichtenfeed
			}
			$key = $e->feedId() . $title;
			if ((int)$e->date(true) > time() + 3600 || $title === '' || isset($titles[$key])) {
				continue;
			}
			$titles[$key] = true;
			$html = $e->content(withEnclosures: false);
			$text = trim(preg_replace('/\s+/u', ' ', self::plain(preg_replace('#<(script|style|figcaption)\b.*?</\1>#is', ' ', $html) ?? '')) ?? '');
			$text = trim(preg_replace(['/\[mehr\]$/', '/^Comments$/', '/^.{0,80}\[Newsroom\].{0,60}?\(ots\) - /u'], '', $text) ?? $text);
			$out[] = ['id' => $e->id(), 'title' => $title, 'link' => self::cleanLink(htmlspecialchars_decode($e->link(), ENT_QUOTES)),
				'text' => mb_strlen($text) > 220 ? rtrim(mb_substr($text, 0, 200)) . ' …' : $text,
				'feed' => $e->feedId(), 'site' => self::site($e->link(raw: true)), 'source' => $names[$e->feedId()] ?? '', 'date' => (int)$e->date(true),
				'read' => (bool)$e->isRead(), 'image' => $this->image($e, $html), 'preview' => self::preview($e)];
		}
		return $out;
	}

	/** @param array<int,array{name:string,feeds:array<int,string>}> $cats
	 * @return list<list<array<string,mixed>>> */
	private function topics(array $cats): array {
		$of = [];
		foreach ($cats as $id => $c) {
			if ($c['name'] !== self::EVENTS) {
				$of += array_fill_keys(array_keys($c['feeds']), $id);
			}
		}
		$since = time() - self::HOURS * 3600;
		$pool = array_filter($this->articles('a', 0, 900), fn($a) => isset($of[$a['feed']]) && $a['date'] >= $since);
		$catsOf = fn(array $topic) => array_unique(array_map(fn($a) => $of[$a['feed']], $topic));

		$strong = $this->bundle($pool);
		$main = array_slice($strong, 0, self::TOP_MAIN);
		// Technik oder Lokales kämen gegen die Politik nie an: Jede Rubrik, die fehlt, bekommt einen Platz.
		$missing = array_diff(array_unique(array_values($of)), ...array_map($catsOf, $main));
		$rest = array_filter($pool, fn($a) => in_array($of[$a['feed']], $missing, true));
		$loose = $this->bundle($rest, null, WoprNews_Topics::LOOSE);
		$picks = $singles = [];
		foreach ($missing as $cat) {
			foreach ($loose as $k => $topic) {
				if (in_array($cat, $catsOf($topic), true)) {
					$picks[] = $topic;
					unset($loose[$k]);
					continue 2;
				}
			}
			$used = array_column(array_merge(...$picks, ...$loose), 'link');
			foreach ($rest as $a) {
				if ($of[$a['feed']] === $cat && !in_array($a['link'], $used, true)) {
					$singles[] = [$a]; // kein gemeinsames Thema: die neueste Meldung der Rubrik
					break;
				}
			}
		}
		$picks = array_merge($picks, $singles);
		// 8 oder 11 Karten füllen das Raster ohne Lücke.
		$size = count($main) + count($picks) <= 8 ? 8 : 11;
		$picks = array_slice(array_merge($picks, $loose), 0, max(0, $size - count($main)));
		// Die zwei stärksten zuerst, dann abwechselnd.
		$out = array_splice($main, 0, 2);
		while ($main || $picks) {
			array_push($out, ...array_splice($picks, 0, 1), ...array_splice($main, 0, 1));
		}
		$shown = array_flip(array_column(array_merge(...$out), 'link'));
		foreach (array_slice($strong, self::TOP_MAIN) as $topic) {
			if (count($out) < $size && !array_filter($topic, fn($a) => isset($shown[$a['link']]))) {
				$out[] = $topic;
			}
		}
		return array_slice($out, 0, $size);
	}

	/** Eine Rubrik als gemischte Karten: erst Themen mehrerer Quellen, dann reihum von jeder Quelle die nächste
	 * Meldung, damit fleißige Quellen die kleinen nicht verdrängen.
	 * @param array<int,string> $feeds
	 * @return list<list<array<string,mixed>>> */
	private function category(array $feeds, int $count, int $until): array {
		$by = [];
		foreach ($feeds as $id => $_) {
			$by[$id] = array_values(array_filter($this->articles('f', $id, $count + 10), fn($a) => $a['date'] <= $until));
		}
		$out = count($feeds) > 1 ? array_slice($this->bundle($this->byDate(array_merge(...$by)), $until), 0, 6) : [];
		$shown = array_flip(array_column(array_merge(...$out), 'link'));
		for ($round = 0; count($out) < $count; $round++) {
			$row = [];
			foreach ($by as $id => $_) {
				while ($by[$id] && ($round === 0 || $by[$id][0]['date'] > $until - 30 * 86400)) {
					$a = array_shift($by[$id]);
					if (!isset($shown[$a['link']])) {
						$shown[$a['link']] = true;
						$row[] = $a;
						break;
					}
				}
			}
			if (!$row) {
				break;
			}
			foreach ($this->byDate($row) as $a) {
				$out[] = [$a];
			}
		}
		// Älteres als 30 Tage einfach nach Datum.
		foreach ($this->byDate(array_merge(...$by)) as $a) {
			if (!isset($shown[$a['link']])) {
				$shown[$a['link']] = true;
				$out[] = [$a];
			}
		}
		return array_slice($out, 0, $count);
	}

	/** @param array<array<string,mixed>> $articles
	 * @return list<array<string,mixed>> neueste zuerst */
	private function byDate(array $articles): array {
		usort($articles, fn($a, $b) => $b['date'] <=> $a['date']);
		return $articles;
	}

	/** @param array<array<string,mixed>> $articles
	 * @return list<list<array<string,mixed>>> */
	private function bundle(array $articles, ?int $now = null, ?float $threshold = null): array {
		$now ??= time();
		$since = $now - self::HOURS * 3600;
		$pool = array_values(array_filter($articles, fn($a) => $a['date'] >= $since));
		$topics = [];
		foreach (($threshold === null ? WoprNews_Topics::cluster($pool, $now) : WoprNews_Topics::cluster($pool, $now, $threshold)) as $c) {
			// Pro Quelle eine Meldung, die neueste zuerst.
			$one = [];
			foreach ($c as $i) {
				$one[$pool[$i]['site']] ??= $pool[$i];
			}
			$topics[] = array_values($one);
		}
		return $topics;
	}

	/** Erst von jeder Quelle die neueste Meldung, dann nach Zeit auffüllen: kleine Quellen gehen so nicht unter.
	 * @param array<array<string,mixed>> $articles
	 * @return list<array<string,mixed>> */
	private function mix(array $articles): array {
		$first = $rest = $count = [];
		foreach ($articles as $a) {
			$n = $count[$a['feed']] = ($count[$a['feed']] ?? 0) + 1;
			if ($n === 1 && $a['date'] > time() - 30 * 86400) {
				$first[] = $a;
			} elseif ($n <= 4) {
				$rest[] = $a;
			}
		}
		$out = array_slice(array_merge($first, $rest), 0, max(self::PER_SECTION, min(count($first), 12)));
		usort($out, fn($a, $b) => $b['date'] <=> $a['date']);
		return $out;
	}

	/** @return list<array<string,mixed>> kommende Termine, der nächste zuerst */
	private function events(int $cat, int $limit): array {
		$out = [];
		foreach ($this->articles('c', $cat, 300) as $a) {
			if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:\D{0,6}(\d{2}):(\d{2}))?[^:]{0,12}:?\s*(.*)$/su', $a['text'], $m)) {
				$when = mktime((int)($m[4] ?: 0), (int)($m[5] ?: 0), 0, (int)$m[2], (int)$m[1], (int)$m[3]);
				if ($when >= strtotime('today')) {
					$out[$a['title'] . $when] = ['when' => $when, 'time' => $m[4] !== '' ? "$m[4]:$m[5]" : ''] + $a;
				}
			}
		}
		usort($out, fn($a, $b) => $a['when'] <=> $b['when']);
		return array_slice($out, 0, $limit);
	}

	// --- Hilfen ---

	private static function plain(string $html): string {
		return trim(html_entity_decode(strip_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/** Kampagnen- und Trackingparameter aus Artikellinks entfernen; nur http(s) zulassen. */
	private static function cleanLink(string $url): string {
		if (!preg_match('#^https?://#i', $url)) {
			return '';
		}
		[$base, $hash] = array_pad(explode('#', $url, 2), 2, '');
		[$path, $query] = array_pad(explode('?', $base, 2), 2, '');
		$keep = array_filter(explode('&', $query), fn($p) => $p !== '' &&
			!preg_match('/^(utm_\w+|wt_\w+|at_\w+|pk_\w+|mtm_\w+|fbclid|gclid|cmp|ns_\w+|xtor|maca|partner)=/i', $p));
		if (preg_match('/^(ref=rss|rss|wt\.|xtor|#)/i', $hash)) {
			$hash = '';
		}
		return $path . ($keep ? '?' . implode('&', $keep) : '') . ($hash !== '' ? "#$hash" : '');
	}

	/** Vorschaubild der Artikelseite für Feeds ohne Bilder; geladen wird es erst, wenn der Browser es anzeigt. */
	private static function preview(FreshRSS_Entry $e): string {
		$page = htmlspecialchars_decode($e->link(raw: true), ENT_QUOTES);
		// Links mit # zeigen auf Übersichtsseiten, dort gibt es kein Bild zur Meldung.
		return !preg_match('~^https?://[^#]+$~i', $page) ? '' : _url('news', 'image', 'u', $page, 'p', 1, 's', self::sign('page:' . $page));
	}

	/** og:image aus dem Kopf der Seite; Platzhalter und Logos zählen nicht. */
	private static function previewUrl(string $page): string {
		$html = self::download($page, page: true);
		foreach (['property', 'name'] as $attr) {
			if (preg_match('/<meta[^>]+' . $attr . '=["\']og:image["\'][^>]*>/i', $html, $tag) && preg_match('/content=["\']([^"\']+)/i', $tag[0], $m)) {
				$url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
				return preg_match('#^https?://#i', $url) && !preg_match('#(default|logo|placeholder|favicon|kuketz-blog\.png)#i', $url) ? $url : '';
			}
		}
		return '';
	}

	/** "www.ndr.de" -> "ndr.de": mehrere Feeds eines Hauses gelten als eine Quelle. */
	private static function site(string $url): string {
		return implode('.', array_slice(explode('.', (string)parse_url($url, PHP_URL_HOST)), -2));
	}

	private function image(FreshRSS_Entry $e, string $html): string {
		$url = (string)($e->thumbnail()['url'] ?? '');
		if ($url === '' && preg_match('/<img[^>]+src="([^"]+)"/i', $html, $m)) {
			$url = $m[1];
		}
		$url = htmlspecialchars_decode($url, ENT_QUOTES);
		// Zählpixel sind keine Bilder.
		if (!preg_match('#^https?://#i', $url) || preg_match('#(vgwort|/pixel|/count|1x1|doubleclick|ivw)#i', $url)) {
			return '';
		}
		return _url('news', 'image', 'u', $url, 's', self::sign($url));
	}

	/** @param list<array<string,mixed>> $topic */
	private function topicImage(array $topic): string {
		foreach ($topic as $a) {
			if ($a['image'] !== '') {
				return html_entity_decode($a['image'], ENT_QUOTES);
			}
		}
		return '';
	}

	/** Nur Adressen, die diese Seite selbst ausgegeben hat, werden geladen. */
	private static function sign(string $url): string {
		return substr(hash_hmac('sha256', 'woprnews:' . $url, FreshRSS_Context::systemConf()->salt), 0, 32);
	}

	private static function download(string $url, bool $page = false): string {
		for ($hop = 0; $hop < 4; $hop++) {
			$resolve = preg_match('#^https?://#i', $url) ? FreshRSS_http_Util::getCurlResolveInfo($url) : null;
			if (!is_array($resolve)) {
				return ''; // unbekannt oder interne Adresse
			}
			$data = '';
			$ch = curl_init($url);
			curl_setopt_array($ch, [
				CURLOPT_RESOLVE => $resolve, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '',
				CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; WoprNews/1.0)', CURLOPT_HTTPHEADER => ['Accept: ' . ($page ? 'text/html' : 'image/avif,image/webp,image/*')],
				CURLOPT_WRITEFUNCTION => function ($_, string $chunk) use (&$data, $page): int {
					$data .= $chunk;
					return strlen($data) > ($page ? self::PAGE_MAX : self::IMAGE_MAX) ? 0 : strlen($chunk);
				},
			]);
			$ok = curl_exec($ch);
			$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			if ($code >= 300 && $code < 400 && $next !== '') {
				$url = $next; // jede Station wird neu geprüft
				continue;
			}
			return ($ok || $page) && $code === 200 ? $data : ''; // von Seiten genügt der Anfang
		}
		return '';
	}

	private function requirePost(): void {
		if (!Minz_Request::isPost() || !FreshRSS_Auth::hasAccess()) { // das CSRF-Token prüft FreshRSS bei jedem POST selbst
			Minz_Error::error(405);
		}
	}

	private function back(string $message, bool $bad = false): never {
		Minz_Session::_params(['woprnews' => $message, 'woprnews_bad' => $bad]);
		Minz_Request::forward(['c' => 'news', 'a' => 'feeds'], true);
		exit;
	}

	/** @param array<string,mixed> $data */
	private function show(string $page, array $data): void {
		$ext = Minz_ExtensionManager::findExtension('Wopr News');
		$data['css'] = $ext?->getFileUrl('news.css') ?? '';
		$data['js'] = $ext?->getFileUrl('news.js') ?? '';
		$data['theme'] = $ext?->getFileUrl('theme.js') ?? '';
		$data['user'] = FreshRSS_Auth::hasAccess() ? (Minz_User::name() ?? '') : '';
		$data['csrf'] = FreshRSS_Auth::csrfToken();
		header('Referrer-Policy: no-referrer');
		self::$data = $data;
		$this->view->_path("news/$page.phtml");
	}
}

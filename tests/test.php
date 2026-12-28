<?php
// Prüft die laufende Instanz: php tests/test.php   (legt einen Testbenutzer an und löscht ihn wieder)
$env = parse_ini_file(__DIR__ . '/../.env');
$B = getenv('NEWS_URL') ?: "http://localhost:{$env['PORT']}";
$C = getenv('NEWS_PODMAN') ?: trim(shell_exec('command -v docker || command -v podman')); // z. B. "ssh server podman"
$fr = fn(string $cmd) => shell_exec("$C exec --user www-data " . ($env['NAME'] ?? 'wopr-news') . " $cmd 2>&1");
function check(string $what, bool $ok, mixed $info = ''): void {
	echo $ok ? "ok      $what\n" : "FEHLER  $what " . (is_string($info) ? $info : json_encode($info)) . "\n";
	$GLOBALS['bad'] = ($GLOBALS['bad'] ?? 0) + ($ok ? 0 : 1);
}
/** Eigene Cookie-Verwaltung: curl verwechselt die Pfade "/i" und "/i/" und löscht so die Sitzung, Browser nicht. */
function web(?string $jar, string $url, ?array $post = null, array $headers = [], int $hops = 0): array {
	$cookies = $jar ? (json_decode((string)file_get_contents($jar), true) ?: []) : [];
	$ch = curl_init($url);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_HTTPHEADER => $headers,
		CURLOPT_COOKIE => implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies)),
		CURLOPT_HEADERFUNCTION => function ($_, string $h) use (&$cookies): int {
			if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)(.*)/i', $h, $m) && !str_contains($m[3], 'path=/i/')) { $cookies[$m[1]] = $m[2]; }
			return strlen($h);
		}]);
	if ($r = getenv('NEWS_RESOLVE')) { curl_setopt($ch, CURLOPT_RESOLVE, [$r]); } // z. B. news.example.org:443:192.0.2.1
	if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
	$body = (string)curl_exec($ch);
	if ($jar) { file_put_contents($jar, json_encode($cookies)); }
	$next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
	// FreshRSS leitet teils auch per HTML-Seite weiter.
	if ($next === '' && preg_match('/http-equiv="refresh" content="0; url=([^"]+)"/', $body, $m) && !str_contains($m[1], 'c=error')) {
		$next = html_entity_decode($m[1]);
		$next = str_starts_with($next, 'http') ? $next : $GLOBALS['B'] . $next;
	}
	return $next !== '' && $hops < 5 ? web($jar, $next, null, $headers, $hops + 1) : [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, $url];
}
function csrf(string $html): string { return preg_match('/(?:data-csrf|name="_csrf" value)="([^"]+)/', $html, $m) ? $m[1] : ''; }
function login(string $user, string $pass): string {
	global $B;
	$jar = tempnam(sys_get_temp_dir(), 'jar');
	$form = web($jar, "$B/i/?c=news&a=feeds")[1]; // leitet zur Anmeldung und danach zurück
	$orig = preg_match('/name="original_request" value="([^"]*)/', $form, $m) ? html_entity_decode($m[1]) : '';
	$r = web($jar, "$B/i/?c=auth&a=login", ['_csrf' => csrf($form), 'original_request' => $orig, 'username' => $user, 'passwordPlain' => $pass]);
	check('nach der Anmeldung zurück zur Nachrichtenseite', str_contains($r[2] . $r[1], 'c=news'), $r[2]);
	return $jar;
}
$N = "$B/i/?c=news";
[$code, $home] = web(null, $N);
check('Startseite ohne Anmeldung', $code === 200 && str_contains($home, 'Topthemen'), $code);
check('Dunkelmodus: Skript vor dem Zeichnen, Umschalter da', preg_match('/<script src="[^"]*theme\.js[^"]*"><\/script>/', $home) === 1 && str_contains($home, 'id="theme"'));
preg_match('/cat=(\d+)"[^>]*>Hacker/', $home, $m);
$hack = web(null, "$N&cat=" . ($m[1] ?? 0))[1];
preg_match_all('/class="meta"><span>([^<]+)/', $hack, $m);
$n = array_count_values($m[1]);
check('Rubrik gemischt, keine Quelle verdrängt die anderen', count($n) >= 8 && max($n) <= 12, $n);
preg_match_all('/<a class="pic" href="([^"]+)".*?<h3><a href="([^"]+)"/s', $hack, $m);
check('Bild führt zum selben Artikel wie die Überschrift', count($m[1]) >= 30 && $m[1] === $m[2], count($m[1]));
check('Rubrik mit Bildern', substr_count($hack, 'class="pic"') >= 30 && substr_count($hack, '<img') >= 25, substr_count($hack, '<img'));
preg_match_all('/<h3><a href="([^"]+)"/', $hack, $p1);
$seen = $p1[1];
$next = $hack;
$pages = 1;
while ($pages < 6 && preg_match('/class="next"><a href="([^"]+)"/', $next, $m)) {
	$next = web(null, str_starts_with($u2 = html_entity_decode($m[1]), '/') ? $B . $u2 : "$B/i/" . preg_replace('#^\./#', '', $u2))[1];
	preg_match_all('/<h3><a href="([^"]+)"/', $next, $p1);
	$seen = array_merge($seen, $p1[1]);
	$pages++;
}
check('ältere Meldungen blättern, ohne Doppelte', $pages > 1 && count($seen) > 48 && count($seen) === count(array_unique($seen)), "$pages Seiten, " . count($seen) . ', davon verschieden ' . count(array_unique($seen)));
$topHtml = strstr(strstr($home, '<div class="topics">'), '</section>', true);
check('Topthemen auch aus Technik und Security', preg_match('/heise online|netzpolitik|LWN|Planet KDE/', $topHtml) === 1
	&& preg_match('/Tarnkappe|BornCity|BleepingComputer|The Hacker News|TorrentFreak|Kuketz|404 Media|Krebs/', $topHtml) === 1 && in_array(substr_count($topHtml, '<article'), [8, 11], true), substr_count($topHtml, '<article'));
check('nichts von fremden Servern eingebunden', !preg_match('/<(img|script|link|iframe)[^>]+(src|href)="https?:/', $home));
check('Rubrik Lokal', preg_match('/cat=\d+"[^>]*>Lokal/', $home) === 1);
check('keine Verwaltung ohne Anmeldung', !str_contains(web(null, "$N&a=feeds")[1], 'Meine Quellen</h1>'));
$jar0 = tempnam(sys_get_temp_dir(), 'jar');
$t = csrf(web($jar0, $N)[1]);
$r = web($jar0, "$N&a=add", ['_csrf' => $t, 'url' => 'https://taz.de/!p4608;rss/']);
check('kein Hinzufügen ohne Anmeldung', !str_contains(web(null, $N)[1], 'taz.de') && !str_contains($fr('cli/export-opml-for-user.php --user wopr'), 'taz.de'), $r[0]);
$r = web(null, "$N&a=image&u=" . urlencode('http://192.168.0.1/') . '&s=' . str_repeat('0', 32));
check('Bild-Proxy nur für eigene Adressen', $r[0] === 403, $r[0]);
$top = web(null, "$N&a=top");
$j = json_decode($top[1], true);
check('Topthemen als JSON', count($j ?? []) >= 1 && count($j[0]['sources']) >= 2, $top[1]);

$u = 'test' . random_int(1000, 9999); $p = bin2hex(random_bytes(8)); $ap = bin2hex(random_bytes(8));
try {
	$fr("cli/create-user.php --user $u --password $p --api-password $ap --language de");
	$jar = login($u, $p);
	[, $page] = web($jar, "$N&a=feeds");
	check('Anmeldung, Startauswahl für neue Benutzer', str_contains($page, 'Meine Quellen</h1>') && str_contains($page, 'Tagesschau'), substr(strip_tags($page), 0, 300));
	[, $home] = web($jar, $N);
	check('frisches Konto bietet Abholen an', str_contains($home, 'Jetzt abholen'));
	[, $home] = web($jar, "$N&a=refresh", ['_csrf' => csrf($home)]);
	check('Abholen füllt die Seite', substr_count($home, '<article') > 20 && str_contains($home, 'Tarnkappe'), substr_count($home, '<article'));
	[, $page] = web($jar, "$N&a=add", ['_csrf' => csrf($page), 'url' => 'taz.de/!p4608;rss/', 'new_category' => 'Meine Rubrik']);
	check('eigener Feed mit neuer Rubrik', str_contains($page, 'ist jetzt dabei') && str_contains($page, 'Meine Rubrik'), substr(strip_tags($page), 0, 400));
	[, $page] = web($jar, "$N&a=add", ['_csrf' => csrf($page), 'url' => 'www.schneier.com']);
	check('Feed über Website-Adresse gefunden', str_contains($page, 'ist jetzt dabei') || str_contains($page, 'hast du schon'), substr(strip_tags($page), 0, 400));
	[, $page] = web($jar, "$N&a=add", ['_csrf' => csrf($page), 'url' => 'http://192.168.0.1/']);
	check('interne Adressen gesperrt', str_contains($page, 'kein Feed gefunden'), substr(strip_tags($page), 0, 400));
	check('andere sehen den Feed nicht', !str_contains(web(null, $N)[1], 'Meine Rubrik'));
	[, $home] = web($jar, $N);
	check('eigene Rubrik auf der Seite', str_contains($home, 'Meine Rubrik'));
	preg_match('/data-id="(\d+)"/', $home, $m);
	check('gelesen merken', web($jar, "$N&a=read", ['_csrf' => csrf($home), 'id' => $m[1]])[0] === 204 && preg_match('/data-id="' . $m[1] . '"[^>]*class="read"/', web($jar, $N)[1]) === 1);
	check('ohne Token abgelehnt', web($jar, "$N&a=read", ['id' => $m[1]])[0] !== 204);
	preg_match('#<li><span>taz.*?name="id" value="(\d+)"#s', $page, $m);
	[, $page] = web($jar, "$N&a=remove", ['_csrf' => csrf($page), 'id' => $m[1] ?? 0]);
	check('Feed entfernen', str_contains($page, 'ist entfernt'), $m);
	// wie Capy Reader: Google-Reader-Schnittstelle
	$auth = web(null, "$B/api/greader.php/accounts/ClientLogin", ['Email' => $u, 'Passwd' => $ap])[1];
	preg_match('/Auth=(\S+)/', $auth, $m);
	$h = ['Authorization: GoogleLogin auth=' . ($m[1] ?? '')];
	$subs = json_decode(web(null, "$B/api/greader.php/reader/api/0/subscription/list?output=json", null, $h)[1], true);
	check('Handy-Schnittstelle: Feeds', count($subs['subscriptions'] ?? []) >= 15, $auth);
	$items = json_decode(web(null, "$B/api/greader.php/reader/api/0/stream/contents/reading-list?n=5&output=json", null, $h)[1], true);
	check('Handy-Schnittstelle: Artikel', count($items['items'] ?? []) === 5);
} finally {
	$fr("cli/delete-user.php --user $u");
}
exit(($GLOBALS['bad'] ?? 0) ? 1 : 0);

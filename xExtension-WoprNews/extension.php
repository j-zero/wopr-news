<?php
declare(strict_types=1);

final class WoprNewsExtension extends Minz_Extension {
	#[\Override]
	public function init(): void {
		parent::init();
		require_once __DIR__ . '/Topics.php';
		$this->registerController('news');
		$this->registerViews();
		// Eigene Korrekturen an Artikeln, siehe README: local.php gibt eine Funktion zurück, die einen Artikel nimmt und zurückgibt.
		if (is_file(__DIR__ . '/local.php')) {
			$this->registerHook('entry_before_add', require __DIR__ . '/local.php');
		}
		$this->registerHook('menu_other_entry', [self::class, 'menu']);
	}

	public static function menu(): string {
		return '<li class="item"><a href="' . _url('news', 'index') . '">Nachrichtenseite</a></li>';
	}
}

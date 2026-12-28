<?php
// Voreinstellungen für neue Konten.
return [
	'theme' => 'Dark', // Anmeldeseite und FreshRSS-Verwaltung passend zur dunklen Nachrichtenseite
	// Bis zu drei Monate zum Zurückscrollen aufheben (FreshRSS: höchstens 200 je Quelle, das sind bei manchen nur Tage).
	'archiving' => ['keep_period' => 'P3M', 'keep_max' => 1000, 'keep_min' => 50, 'keep_favourites' => true, 'keep_labels' => true, 'keep_unreads' => false],
];

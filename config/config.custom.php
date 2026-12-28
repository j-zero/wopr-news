<?php
// Voreinstellungen für die Ersteinrichtung; danach gilt data/config.php.
return [
	'title' => 'WOPR News',
	'language' => 'de',
	'api_enabled' => true, // für Capy Reader und andere Apps
	'allow_anonymous' => true, // Lesen ohne Anmeldung: zeigt die Auswahl des Standardkontos
	'allow_referrer' => false,
	'extensions_enabled' => ['Wopr News' => true],
];

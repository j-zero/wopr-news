# WOPR News

Eine Nachrichtenseite im Stil von Google News, ohne Tracking, auf dem eigenen Server.

[FreshRSS](https://freshrss.org) sammelt die Feeds, die Erweiterung `xExtension-WoprNews` macht daraus die Seite:

- **Topthemen**: Berichten mehrere Quellen über dasselbe, wird daraus ein Thema.
- **Rubriken** mit gemischten Karten und Bildern; ältere Meldungen laden beim Scrollen nach.
- **Eigene Quellen** für jedes Konto. Lesen geht auch ohne Anmeldung.
- **Android**: über Apps, die FreshRSS unterstützen.
- **Kein Tracking**: Bilder laufen über den eigenen Server. Beim Lesen spricht der Browser mit keinem fremden, erst beim Öffnen eines Artikels.
- Dunkel und hell, für Handy und Desktop. Die Oberfläche ist deutsch.

## Schnellstart

Du brauchst Linux mit `docker` oder `podman` (jeweils mit `compose`) und `openssl`.

    git clone https://github.com/j-zero/wopr-news.git
    cd wopr-news
    ./setup.sh

Danach läuft die Seite unter <http://localhost:8380/i/?c=news>, gefüllt mit den Beispielquellen aus `config/opml.xml`.
Das dauert ein bis zwei Minuten, weil alle Feeds geholt werden. Das Skript kann beliebig oft laufen. Beim ersten Mal erzeugt es `.env` mit zufälligen Passwörtern für zwei Konten:

| Konto | Passwort in `.env` | Wofür |
|---|---|---|
| `wopr` | `WOPR_PASSWORD` | Verwaltung. Die Quellen dieses Kontos sieht man ohne Anmeldung. |
| dein Benutzername | `MY_PASSWORD` | Dein eigenes Konto mit eigenen Quellen |

Anderer Name oder Port beim ersten Start: `MY_USER=alice PORT=9000 ./setup.sh`. Alle Einstellungen stehen in `.env.example`.

## Quellen anpassen

- **Im Browser**: anmelden, dann „Meine Quellen“. Meist genügt die Adresse der Website, der Feed wird gesucht.
  Als `wopr` angemeldet änderst du, was alle ohne Anmeldung sehen.
- **Startauswahl für neue Konten**: `config/opml.xml`. Die Rubrik „Lokal“ zeigt als Beispiel Berlin, trag dort deine Gegend ein,
  am besten **vor** dem ersten `./setup.sh`. Bestehende Konten ändern sich dadurch nicht.
- **Vorschläge** auf der Seite „Meine Quellen“: `xExtension-WoprNews/catalog.json`.
- Eine Rubrik namens **„Termine“** ist für Veranstaltungen gedacht und kommt nicht in die Topthemen.

Feeds werden alle 20 Minuten geholt (`CRON_MIN` in `compose.yml`).

**Weiteres Konto anlegen**: als `wopr` anmelden und `/i/?c=user&a=manage` öffnen.

## Android

Zum Beispiel mit *Capy Reader*:

- Kontotyp: FreshRSS
- Adresse: `https://<dein-server>/api/greader.php`
- Benutzername und das **API-Passwort** (`MY_API_PASSWORD` in `.env`, nicht das normale Passwort).
  Andere Konten setzen es in ihrem FreshRSS-Profil.

## Auf einem Server betreiben

Der Container lauscht nur auf `127.0.0.1`. Davor gehört ein Webserver mit HTTPS: `deploy/nginx.conf` anpassen
(`news.example.org` und die Zertifikate) und in nginx einbinden.

Mit **podman ohne root als systemd-Dienst** statt `compose` (Projekt in `~/wopr-news`, Port 8380):

    mkdir -p ~/wopr-news/data ~/.config/containers/systemd
    cp deploy/wopr-news.container ~/.config/containers/systemd/
    loginctl enable-linger      # läuft auch ohne Anmeldung weiter
    ./setup.sh

Die Daten liegen dann in `~/wopr-news/data`, sonst im Volume `data`. **Sichern** solltest du diese Daten und `.env`.

## Topthemen auf einer anderen Seite

    <div id="wopr-news"></div>
    <script src="https://<dein-server>/ext.php?f=xExtension-WoprNews/static/top.js" defer></script>

Das Aussehen bestimmt die einbindende Seite. Hat sie eine Content-Security-Policy, muss diese `<dein-server>` in
`script-src` und `connect-src` erlauben.

## Wie die Topthemen entstehen

Rein rechnerisch, ohne KI und ohne Auswertung des Leseverhaltens (`xExtension-WoprNews/Topics.php`):

1. Meldungen der letzten 36 Stunden werden nach ihren Wörtern verglichen (TF-IDF). Die Überschrift zählt dreifach.
2. Ähnliche Meldungen aus mindestens zwei Häusern bilden ein Thema. Mehr Quellen heben es, Alter senkt es.
3. Die fünf stärksten Themen sind gesetzt. Rubriken, die darin fehlen, bekommen danach einen Platz, sonst stünde dort oft nur Politik.

## Eigene Anpassungen

Diese Dateien ignoriert Git:

- `local/`: Platz für Eigenes, zum Beispiel eine Startauswahl mit `OPML=./local/opml.xml` in `.env`.
- `xExtension-WoprNews/local.php`: korrigiert Artikel beim Abholen, etwa kaputte Links eines Feeds:

      <?php
      return static function (FreshRSS_Entry $entry): FreshRSS_Entry {
          $entry->_link(str_replace('http://', 'https://', $entry->link(raw: true)));
          return $entry;
      };

## Prüfen

    php tests/test.php

Braucht PHP mit curl auf dem Rechner und Internet. Der Test legt ein Konto an und löscht es wieder. Er erwartet die Beispielrubriken.
Gegen einen Server: `NEWS_URL=https://news.example.org NEWS_PODMAN="ssh server podman" php tests/test.php`.

## Entfernen

    docker compose down       # oder podman compose; mit -v werden auch alle Daten gelöscht

## Hinweis zu den Quellen

Bitte nur Feeds eintragen, die eine Website dafür anbietet. Meldungen und Bilder gehören den jeweiligen Anbietern. Wer die Seite
öffentlich ins Netz stellt, sollte deren Nutzungsbedingungen prüfen.

## Lizenz

[AGPL-3.0](LICENSE), wie FreshRSS.

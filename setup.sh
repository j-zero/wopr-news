#!/bin/bash
# Ersteinrichtung. Kann gefahrlos wiederholt werden.
# Legt zwei Konten an: "wopr" (Verwaltung; seine Auswahl sieht man ohne Anmeldung) und dein eigenes.
set -e
cd "$(dirname "$0")"
C=$(command -v docker || command -v podman)
if [ ! -f .env ]; then
  pw() { openssl rand -hex 12; }
  (umask 077; printf '%s\n' "PORT=${PORT:-8380}" "NAME=${NAME:-wopr-news}" "WOPR_PASSWORD=$(pw)" "MY_USER=${MY_USER:-$USER}" "MY_PASSWORD=$(pw)" "MY_API_PASSWORD=$(pw)" > .env)
fi
. ./.env; NAME=${NAME:-wopr-news}
if [ "$NAME" = wopr-news ] && [ -f ~/.config/containers/systemd/wopr-news.container ]; then   # läuft als systemd-Dienst, siehe deploy/
  systemctl --user daemon-reload; systemctl --user start wopr-news
else
  $C compose up -d
fi
fr() { $C exec -i --user www-data "$NAME" "$@"; }
for _ in $(seq 30); do fr test -d data/users/_ 2>/dev/null && break; sleep 1; done
R=0; fr cli/do-install.php --default-user wopr --auth-type form --db-type sqlite --title "WOPR News" --language de --allow-anonymous true --api-enabled true || R=$?
[ $R = 0 ] || [ $R = 3 ] || exit $R   # 3: schon eingerichtet
fr cp data/config-user.custom.php data/users/_/config.php   # Farben der Anmeldeseite
user() { # Passwörter über Dateien statt über die Prozessliste
  fr cli/list-users.php | grep -qx "$1" && return
  printf '%s\n%s\n' "$2" "$3" | $C exec -i --user www-data -e U="$1" "$NAME" sh -c '
    umask 077; read -r p; read -r a; printf %s "$p" >/tmp/p; printf %s "$a" >/tmp/a
    ./cli/create-user.php --user "$U" --password-file /tmp/p --api-password-file /tmp/a --language de; r=$?
    rm -f /tmp/p /tmp/a; exit $r'
  fr cli/actualize-user.php --user "$1" || true
}
user wopr "$WOPR_PASSWORD" "$(openssl rand -hex 12)"
user "$MY_USER" "$MY_PASSWORD" "$MY_API_PASSWORD"
echo; echo "Bereit: http://localhost:$PORT/i/?c=news   Konten: wopr, $MY_USER   Passwörter: .env"

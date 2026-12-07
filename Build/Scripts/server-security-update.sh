#!/usr/bin/env bash
#
# Sicherheitsupdate Flow/Neos (9.0.12/9.0.20, 9.1.7/9.1.12 oder 9.2.5/9.2.2) für osteopathie-in-balance (Anna-Liesa Rixgens) auf dem SERVER
# ausrollen + prüfen, ob die Lücken bereits ausgenutzt wurden. Übernommen aus den GitLab-Projekten
# (Vorlage tzpz-oyten, Stand 06.12.2026); Angriffsmuster aus kallan-2026-neos (04.12.2026).
#
# Advisories (01.12.2026):
#   https://discuss.neos.io/t/flow-security-releases-8-3-24-8-4-9-9-0-12-9-1-7-and-9-2-5/7273
#   https://discuss.neos.io/t/neos-security-releases-8-3-37-8-4-10-9-0-19-9-1-12-and-9-2-2/7275
#   u. a. GHSA-w95m-jch5-4w86 (ResourceTypeConverter: beliebige Pfade importierbar),
#   GHSA-qxxj-fvrv-j2jw (unauthentifiziert beliebige Dateien veröffentlichen),
#   GHSA-944w-5hjq-x6vh (CSRF in Backend-Modulen), GHSA-2cj2-h3gf-63wg (Rollen-Eskalation).
#
# Das Update bleibt im installierten Release-Zweig (9.0 → 9.0.x, 9.1 → 9.1.x, 9.2 → 9.2.x):
# 9.2 braucht PHP 8.4. composer.lock ist in diesem Projekt versioniert und enthält schon die
# gepatchten Versionen → auf dem Server genügt `composer install`. Die Pakete der Lock-Datei
# brauchen PHP ≥ 8.2.
#
# Läuft im Projektverzeichnis der Neos-Installation (Production), z. B.
#   cd <projektverzeichnis> && Build/Scripts/server-security-update.sh
#   NICHT `php84 Build/Scripts/…sh` — das gibt das Bash-Skript nur als Text aus.
#
# Ablauf (schreibende Schritte nach Rückfrage):
#   0. Vorab-Check: installierte Versionen anzeigen; trustedProxies prüfen — Flow ab
#      9.1.7/9.2.5 lehnt kommaseparierte `Neos.Flow.http.trustedProxies.headers` ab
#      (InvalidConfigurationException → Seite tot). Treffer → Abbruch VOR dem Update.
#   1. Datenbank-Sicherung (PHP-Dump über server-security-db.php → Data/Backups/)
#   2. git pull + composer install (versionierte composer.lock)
#   3. neos.flow:cache:flush, doctrine:migrate, cr:setup, cache:flush, resource:publish
#   4. Kontrolle: Paketversionen, cr:status, Startseite/Backend-Login per HTTP
#   5. Spurensuche (nur lesend): Data/Persistent/Resources gegen SHA1 + Datenbank
#      abgleichen, verwaiste Symlinks in Web/_Resources, PHP-Dateien unter Web/,
#      Backend-Benutzer auflisten; falls vorhanden Quarantäne-Ordner des Hosters typisieren
#   6. Bereinigung (je Teilschritt Rückfrage; nicht mit --checks-only):
#      a) Angreifer-Dateien, die in Data/Persistent/Resources liegen, in einen
#         Quarantäne-Ordner verschieben
#      b) Abgleich: welche DB-Einträge haben keine Datei? Fehlen auch ECHTE Dateien,
#         wird das gemeldet und nicht angefasst
#      c) Angreifer-Einträge ohne Datei per SQL löschen (nach Sicherung; nur wenn kein
#         Fremdschlüssel darauf zeigt). NICHT ./flow resource:clean: brach in Flow 9.1.7
#         bei vielen Ressourcen mit „Detached entity … cannot be removed" ab
#      d) verwaiste Symlinks in Web/_Resources/Persistent löschen, resource:publish,
#         cache:flush — resource:publish muss danach ohne „Could not publish" laufen
#
# Optionen:
#   --yes             keine Rückfragen
#   --no-backup       ohne Datenbank-Sicherung (nicht empfohlen)
#   --skip-pull       kein git pull
#   --checks-only     nur Schritt 0 + 5 (kein Update, keine Bereinigung)
#   --cleanup-only    nur Schritt 0, 5 + 6 (Update ist schon gelaufen)
#   --no-cleanup      Schritt 6 auslassen
#   --quarantine DIR  Quarantäne-Ordner (Standard: sucht backup/quarantine-* im
#                     Projekt und bis zu zwei Ebenen darüber)
#   --base-url U      Basis-URL für die HTTP-Kontrolle (Standard: https://www.osteopathie-in-balance.com)
#
# Umgebung: FLOW_CONTEXT (Standard Production), PHP_BIN (PHP-CLI ≥ 8.2; Standard: gesucht —
#           phpBinaryPathAndFilename, php8.x-cli, php8x, php), COMPOSER_BIN (Standard: gesucht —
#           PATH, composer.phar im Projekt/darüber, ~/composer.phar, ~/bin; sonst Angebot,
#           composer.phar nach ~/composer.phar zu laden; läuft immer über PHP_BIN),
#           WEB_PHP (PHP-Version der Website laut Hoster-Panel, z. B. 8.3; ohne Angabe wird beim
#           Update gefragt — Composer/Flow laufen dann mit genau dieser Version).

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

export FLOW_CONTEXT="${FLOW_CONTEXT:-Production}"
YES=false
BACKUP=true
PULL=true
CHECKS_ONLY=false
CLEANUP=true
UPDATE=true
QUARANTINE=""
BASE_URL="https://www.osteopathie-in-balance.com"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --yes) YES=true ;;
    --no-backup) BACKUP=false ;;
    --skip-pull) PULL=false ;;
    --checks-only) CHECKS_ONLY=true; UPDATE=false; CLEANUP=false ;;
    --cleanup-only) UPDATE=false ;;
    --no-cleanup) CLEANUP=false ;;
    --quarantine) QUARANTINE="${2:?--quarantine braucht einen Ordner}"; shift ;;
    --base-url) BASE_URL="${2:?--base-url braucht eine URL}"; shift ;;
    -h|--help) awk 'NR == 1 { next } /^#/ { sub(/^# ?/, ""); print; next } { exit }' "$ROOT/Build/Scripts/server-security-update.sh"; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done
BASE_URL="${BASE_URL%/}"

flow() { "$PHP_BIN" ./flow "$@"; }
step() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[33mWARNUNG: %s\033[0m\n' "$*"; }
abort() { echo "ABBRUCH: $*" >&2; exit 1; }
confirm() {
  $YES && return 0
  local answer
  read -r -p "$1 [j/N] " answer
  [[ "$answer" =~ ^([jJ]|[yY]|ja|yes)$ ]]
}

# DB-Zugang aus der wirksamen Flow-Konfiguration (für Sicherung + Abgleich)
DB_CONF=""
conf_value() {
  printf '%s\n' "$DB_CONF" | sed -n "s/^$1:[[:space:]]*//p" | head -1 | sed -e "s/^'\(.*\)'$/\1/" -e 's/^"\(.*\)"$/\1/'
}
load_db_conf() {
  DB_CONF=$(flow configuration:show --type Settings --path Neos.Flow.persistence.backendOptions 2>&1 || true)
  DB_HOST=$(conf_value host); DB_NAME=$(conf_value dbname); DB_USER=$(conf_value user)
  DB_PASS=$(conf_value password); DB_PORT=$(conf_value port); DB_SOCKET=$(conf_value unix_socket)
}
# Datenbank, Dump und Dateityp über PHP (Build/Scripts/server-security-db.php): auf
# Shared-Hosting fehlen mysql/mysqldump und file oft, PHP ist immer da.
# PHP-CLI suchen: auf Shared-Hosting ist `php` oft eine CGI- oder uralte Version (IONOS: /usr/bin/php
# gibt nur „Content-type: text/html“ bzw. die Hilfe aus) — dann scheitern ./flow, Sicherung und Abgleich.
PHP_MIN_ID=80200   # 8.2
php_ok() {
  local id sapi
  id=$("$1" -r 'echo PHP_VERSION_ID;' </dev/null 2>/dev/null) || return 1
  sapi=$("$1" -r 'echo PHP_SAPI;' </dev/null 2>/dev/null) || return 1
  [[ "$id" =~ ^[0-9]+$ && "$id" -ge "$PHP_MIN_ID" && "$sapi" == "cli" ]]
}
# nur wirksame Konfiguration (nicht Development/Docker, Testing)
FLOW_PHP=$(grep -rhE --include='*.yaml' --exclude-dir=Development --exclude-dir=Testing \
    '^[[:space:]]*phpBinaryPathAndFilename:' Configuration 2>/dev/null \
  | head -1 | sed -E "s/^[^:]*:[[:space:]]*//; s/[[:space:]]+#.*$//; s/^['\"]//; s/['\"]$//" || true)
PHP_BIN_GIVEN=false
if [[ -n "${PHP_BIN:-}" ]]; then
  PHP_BIN_GIVEN=true
  php_ok "$PHP_BIN" || abort "PHP_BIN=$PHP_BIN ist kein PHP-CLI ≥ 8.2"
else
  for candidate in "$FLOW_PHP" php8.5-cli php8.4-cli php8.3-cli php8.2-cli php8.1-cli \
      /usr/bin/php8.5-cli /usr/bin/php8.4-cli /usr/bin/php8.3-cli /usr/bin/php8.2-cli /usr/bin/php8.1-cli \
      php85 php84 php83 php82 php81 php8.5 php8.4 php8.3 php8.2 php8.1 php-cli php; do
    [[ -n "$candidate" ]] || continue
    command -v "$candidate" >/dev/null 2>&1 || [[ -x "$candidate" ]] || continue
    if php_ok "$candidate"; then PHP_BIN="$candidate"; break; fi
  done
  [[ -n "${PHP_BIN:-}" ]] || abort "kein PHP-CLI ≥ 8.2 gefunden (ls /usr/bin/php*) — PHP_BIN=/usr/bin/php8.x-cli setzen"
fi
# Composer und ./flow müssen mit derselben PHP-Version laufen wie die Website: sonst löst
# composer Pakete für eine andere Version auf (→ HTTP 500, IONOS 04.12.2026). Die Version der
# Website steht im Hoster-Panel; per WEB_PHP=8.x vorgeben oder hier eingeben.
php_minor() { "$1" -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' </dev/null 2>/dev/null; }
php_for_minor() {
  local v="$1" c
  for c in "php$v-cli" "/usr/bin/php$v-cli" "php${v/./}" "php$v" "/usr/bin/php$v" \
      "/usr/local/bin/php$v" "/usr/local/bin/php${v/./}" "/opt/php$v/bin/php" php-cli php; do
    command -v "$c" >/dev/null 2>&1 || [[ -x "$c" ]] || continue
    php_ok "$c" && [[ "$(php_minor "$c")" == "$v" ]] && { echo "$c"; return 0; }
  done
  return 1
}
CLI_MINOR=$(php_minor "$PHP_BIN")
if ! $PHP_BIN_GIVEN && $UPDATE; then
  if [[ -z "${WEB_PHP:-}" ]] && ! $YES && [[ -t 0 ]]; then
    read -r -p "PHP-Version der Website laut Hoster-Panel (z. B. 8.3) [Enter = $CLI_MINOR]: " WEB_PHP || true
  fi
  if [[ -n "${WEB_PHP:-}" && "$WEB_PHP" != "$CLI_MINOR" ]]; then
    [[ "$WEB_PHP" =~ ^[0-9]+\.[0-9]+$ ]] || abort "WEB_PHP=$WEB_PHP — bitte als 8.x angeben"
    (( ${WEB_PHP%%.*} * 10000 + ${WEB_PHP#*.} * 100 >= PHP_MIN_ID )) \
      || abort "Website-PHP $WEB_PHP zu alt für dieses Projekt (braucht ≥ 8.2) — erst im Hoster-Panel umstellen"
    PHP_BIN=$(php_for_minor "$WEB_PHP") \
      || abort "kein PHP-CLI $WEB_PHP gefunden (ls /usr/bin/php*) — PHP_BIN=/pfad/php$WEB_PHP-cli setzen"
  elif [[ -z "${WEB_PHP:-}" ]]; then
    warn "PHP-Version der Website nicht abgeglichen (WEB_PHP=8.x setzen) — Composer löst für PHP $CLI_MINOR auf"
  fi
fi
echo "PHP (CLI): $PHP_BIN $("$PHP_BIN" -r 'echo PHP_VERSION;')"
if [[ -z "$FLOW_PHP" ]]; then
  echo "Hinweis: Neos.Flow.core.phpBinaryPathAndFilename steht nicht in Configuration/ — Flow startet"
  echo "  Unterprozesse dann mit dem Standard-PHP. Scheitert ./flow, in Configuration/Settings.yaml"
  echo "  Neos.Flow.core.phpBinaryPathAndFilename: '$(command -v "$PHP_BIN" || echo "$PHP_BIN")' eintragen."
elif [[ "$FLOW_PHP" != "$PHP_BIN" ]] && ! php_ok "$FLOW_PHP"; then
  warn "Flow ist auf PHP '$FLOW_PHP' konfiguriert, das kein PHP-CLI ≥ 8.2 ist — ./flow kann scheitern"
fi

# Composer immer über PHP_BIN starten (der Shebang `#!/usr/bin/env php` träfe sonst das CGI-PHP)
COMPOSER_PHAR=""
find_composer() {
  local candidate
  for candidate in "${COMPOSER_BIN:-}" "$(command -v composer 2>/dev/null || true)" \
      "$(command -v composer.phar 2>/dev/null || true)" "$ROOT/composer.phar" "$ROOT/../composer.phar" \
      "$HOME/composer.phar" "$HOME/bin/composer" "$HOME/bin/composer.phar" "$HOME/.local/bin/composer"; do
    [[ -n "$candidate" ]] || continue
    [[ -f "$candidate" ]] || candidate=$(command -v "$candidate" 2>/dev/null || true)
    [[ -n "$candidate" && -f "$candidate" ]] || continue
    # Ausgabe prüfen, nicht nur den Exit-Code: PHP gibt eine Nicht-PHP-Datei (Shell-Wrapper) einfach aus
    if "$PHP_BIN" "$candidate" --version --no-ansi </dev/null 2>/dev/null | grep -q '^Composer'; then
      COMPOSER_PHAR="$candidate"; return 0
    fi
  done
  return 1
}
download_composer() {
  # Offizielles composer.phar + SHA-256 von getcomposer.org
  local target="$HOME/composer.phar" expected actual
  expected=$(curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar.sha256 | cut -d' ' -f1) \
    || abort "Prüfsumme von getcomposer.org nicht ladbar"
  curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o "$target.tmp" \
    || abort "composer.phar nicht ladbar"
  actual=$("$PHP_BIN" -r 'echo hash_file("sha256", $argv[1]);' "$target.tmp")
  [[ -n "$expected" && "$expected" == "$actual" ]] || { rm -f "$target.tmp"; abort "composer.phar: Prüfsumme falsch"; }
  mv "$target.tmp" "$target"
  COMPOSER_PHAR="$target"
  echo "composer.phar geladen: $target"
}
require_composer() {
  [[ -n "$COMPOSER_PHAR" ]] && return 0
  if ! find_composer; then
    echo "composer nicht gefunden (PATH, Projekt, ~/composer.phar, ~/bin)"
    if confirm "composer.phar von getcomposer.org nach ~/composer.phar laden (Prüfsumme wird geprüft)?"; then
      download_composer
    else
      abort "composer fehlt — COMPOSER_BIN=/pfad/zu/composer.phar setzen"
    fi
  fi
  echo "Composer: $COMPOSER_PHAR $(composer_run --version --no-ansi 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
}
composer_run() { COMPOSER_MEMORY_LIMIT=-1 "$PHP_BIN" -d memory_limit=-1 "$COMPOSER_PHAR" "$@"; }
DB_HELPER="$ROOT/Build/Scripts/server-security-db.php"
db_php() {
  SEC_DB_HOST="${DB_HOST:-}" SEC_DB_PORT="${DB_PORT:-}" SEC_DB_SOCKET="${DB_SOCKET:-}" \
  SEC_DB_NAME="${DB_NAME:-}" SEC_DB_USER="${DB_USER:-}" SEC_DB_PASS="${DB_PASS:-}" \
    "$PHP_BIN" "$DB_HELPER" "$@"
}
mime_of() { db_php mime "$1" 2>/dev/null || echo "?"; }
DB_OK=""
db_check() {
  # Verbindung einmal testen; bei Fehler ausgeben, WAS gelesen wurde und WARUM es scheitert (ohne Passwort)
  [[ "$DB_OK" == yes ]] && return 0
  local err=""
  if [[ -z "${DB_NAME:-}" || -z "${DB_USER:-}" ]]; then
    err="Zugangsdaten nicht aus ./flow configuration:show gelesen"
  elif err=$(db_php query <<<'SELECT 1' 2>&1 >/dev/null); then
    DB_OK=yes; return 0
  fi
  DB_OK=no
  {
    echo "Datenbank nicht erreichbar: $err"
    echo "  PHP:      $(command -v "$PHP_BIN" || echo "—") $("$PHP_BIN" -r 'echo PHP_VERSION, " pdo_mysql=", (int)extension_loaded("pdo_mysql"), " mysqli=", (int)extension_loaded("mysqli");' 2>/dev/null)"
    echo "  gelesen:  host=${DB_HOST:-—} port=${DB_PORT:-—} socket=${DB_SOCKET:-—} dbname=${DB_NAME:-—} user=${DB_USER:-—} passwort=${#DB_PASS} Zeichen"
    echo "  configuration:show (ohne Passwort):"
    printf '%s\n' "$DB_CONF" | grep -viE 'password' | sed 's/^/    /' | head -20
  } >&2
  return 1
}
mysql_query() {
  db_check 2>/dev/null || return 1
  db_php query <<<"$1"
}

DUMP_FILE=""
db_backup() {
  # $1 = Anlass im Dateinamen; legt je Lauf höchstens eine Sicherung an
  [[ -n "$DUMP_FILE" ]] && { echo "Sicherung schon vorhanden: $DUMP_FILE"; return 0; }
  if ! $BACKUP; then echo "Sicherung übersprungen (--no-backup)"; return 0; fi
  db_check || abort "Sicherung nicht möglich (Diagnose oben) — Sicherung anders anlegen oder --no-backup"
  mkdir -p Data/Backups
  DUMP_FILE="Data/Backups/$(date +%Y%m%d-%H%M%S)-$1.sql.gz"
  db_php dump | gzip > "$DUMP_FILE" || abort "Sicherung fehlgeschlagen: $DUMP_FILE"
  gzip -dc "$DUMP_FILE" | tail -1 | grep -q -- '-- Ende' || abort "Sicherung unvollständig: $DUMP_FILE"
  echo "Sicherung: $DUMP_FILE ($(du -h "$DUMP_FILE" | cut -f1))"
  echo "  Zurückspielen nur im Notfall, z. B. über phpMyAdmin/mStudio-Import (kein mysql-Client auf dem Server)"
}

# ---------------------------------------------------------------------------
step "0. Vorab-Check (FLOW_CONTEXT=$FLOW_CONTEXT, $ROOT)"
[[ -f ./flow && -f composer.json ]] || abort "kein Neos-Projektverzeichnis: $ROOT"
version_ge() { [[ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -1)" == "$2" ]]; }
installed_version() { flow package:list 2>/dev/null | sed -n "s/^ *$1  *\([0-9.]*\).*/\1/p" | head -1; }
# Gepatchte Versionen je Release-Zweig; das Update bleibt im installierten Zweig
# (9.2 verlangt PHP 8.4 — ein Zweigwechsel gehört nicht in ein Sicherheitsupdate).
INSTALLED_FLOW=$(installed_version 'Neos\.Flow' || true)
INSTALLED_NEOS=$(installed_version 'Neos\.Neos' || true)
PHP_CLI_VERSION=$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo "?")
BRANCH=$(sed -n 's/^\([0-9]*\.[0-9]*\)\..*/\1/p' <<<"$INSTALLED_NEOS")
if [[ -z "$BRANCH" ]]; then
  if version_ge "$PHP_CLI_VERSION" 8.4; then BRANCH=9.2; else BRANCH=9.1; fi
  warn "Installierte Neos-Version nicht lesbar — nehme Zweig $BRANCH an (PHP $PHP_CLI_VERSION)"
fi
case "$BRANCH" in
  9.0) MIN_FLOW=9.0.12; MIN_NEOS=9.0.20; WITH_FLOW='~9.0.12'; WITH_NEOS='~9.0.20' ;;
  9.1) MIN_FLOW=9.1.7;  MIN_NEOS=9.1.12; WITH_FLOW='~9.1.7';  WITH_NEOS='~9.1.12' ;;
  9.2) MIN_FLOW=9.2.5;  MIN_NEOS=9.2.2;  WITH_FLOW='~9.2.5';  WITH_NEOS='~9.2.2' ;;
  *) abort "Neos $INSTALLED_NEOS: unbekannter Release-Zweig $BRANCH — Skript kennt nur 9.0, 9.1 und 9.2" ;;
esac
echo "Installiert: Neos.Flow ${INSTALLED_FLOW:-?} / Neos.Neos ${INSTALLED_NEOS:-?} (PHP $PHP_CLI_VERSION) — Zweig $BRANCH, sicher ab Flow $MIN_FLOW / Neos $MIN_NEOS"
if [[ "$BRANCH" == 9.2 ]] && ! version_ge "$PHP_CLI_VERSION" 8.4; then
  abort "Neos 9.2 braucht PHP 8.4, die Kommandozeile nutzt PHP $PHP_CLI_VERSION — PHP_BIN auf ein PHP 8.4 setzen"
fi

# Alle YAML-Dateien unter Configuration/ (auch die gitignorierte Server-Settings.yaml)
# und den Site-Paketen: headers mit Komma = ab Flow 9.1.7 ungültig.
# Nur echte YAML-Dateien, auskommentierte Zeilen raus
proxy_config() {
  grep -rn -A12 --include='*.yaml' 'trustedProxies' Configuration DistributionPackages/*/Configuration 2>/dev/null \
    | grep -vE '^[^:]+[:-][0-9]+[:-][[:space:]]*#' || true
}
PROXY_HITS=$(proxy_config \
  | grep -E "(headers|clientIp|host|port|proto):[[:space:]]*['\"]?[^'\"#]*,[^'\"#]*" || true)
if [[ -n "$PROXY_HITS" ]]; then
  echo "$PROXY_HITS"
  abort "trustedProxies.headers enthält eine kommaseparierte Liste — auf EINEN Header kürzen (z. B. 'X-Forwarded-For' bzw. die Map-Schreibweise clientIp/host/port/proto), sonst startet Flow $MIN_FLOW nicht"
fi
PROXY_CONF=$(proxy_config)
if [[ -n "$PROXY_CONF" ]]; then echo "$PROXY_CONF"; else echo "keine eigene trustedProxies-Konfiguration"; fi
if grep -qE "proxies:[[:space:]]*['\"]\*['\"]" <<<"$PROXY_CONF"; then
  warn "trustedProxies.proxies = '*' ist laut Flow nur für lokale Entwicklung gedacht — auf die IPs des Hoster-Proxys eingrenzen"
fi

# Neos-Migration Version20260930150314 ergänzt in neos_asset_usage den fehlenden Primärschlüssel
# (neos-development-collection#5988). Ohne Schlüssel konnten sich doppelte Zeilen ansammeln —
# dann bricht doctrine:migrate mit „Duplicate entry … for key 'neos_asset_usage.PRIMARY'" ab.
# Abhilfe: Tabelle mit Schlüssel neu aufbauen (Duplikate entfallen), alte Tabelle bleibt als Kopie.
fix_asset_usage_duplicates() {
  local pk_cols='`contentrepositoryid`,`assetid`,`workspacename`,`nodeaggregateid`,`origindimensionspacepointhash`,`propertyname`'
  local has_table has_pk total dups ts new old
  db_check 2>/dev/null || { warn "neos_asset_usage nicht prüfbar (keine Datenbankverbindung)"; return 0; }
  has_table=$(mysql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'neos_asset_usage'")
  [[ "$has_table" == 1 ]] || return 0
  has_pk=$(mysql_query "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'neos_asset_usage' AND constraint_type = 'PRIMARY KEY'")
  [[ "$has_pk" == 0 ]] || return 0
  total=$(mysql_query "SELECT COUNT(*) FROM neos_asset_usage")
  dups=$(mysql_query "SELECT COALESCE(SUM(n - 1), 0) FROM (SELECT COUNT(*) AS n FROM neos_asset_usage GROUP BY $pk_cols HAVING COUNT(*) > 1) d")
  local nulls
  nulls=$(mysql_query "SELECT COUNT(*) FROM neos_asset_usage WHERE contentrepositoryid IS NULL")
  echo "neos_asset_usage: kein Primärschlüssel, $total Zeilen, davon $dups doppelt, $nulls ohne contentrepositoryid"
  [[ "$dups" == 0 && "$nulls" == 0 ]] && return 0
  ts=$(date +%Y%m%d%H%M%S)
  new="neos_asset_usage_new_$ts"; old="neos_asset_usage_alt_$ts"
  confirm "neos_asset_usage ohne Duplikate neu aufbauen (alte Tabelle bleibt als $old)?" || abort "abgebrochen — ohne Bereinigung scheitert doctrine:migrate"
  db_backup vor-security-update
  mysql_query "CREATE TABLE \`$new\` LIKE neos_asset_usage"
  mysql_query "ALTER TABLE \`$new\` MODIFY \`contentrepositoryid\` char(16) NOT NULL, ADD PRIMARY KEY ($pk_cols)"
  mysql_query "INSERT IGNORE INTO \`$new\` SELECT * FROM neos_asset_usage WHERE contentrepositoryid IS NOT NULL"
  mysql_query "RENAME TABLE neos_asset_usage TO \`$old\`, \`$new\` TO neos_asset_usage"
  echo "neos_asset_usage neu aufgebaut: $(mysql_query "SELECT COUNT(*) FROM neos_asset_usage") Zeilen (vorher $total). Kopie: $old — kann später gelöscht werden (DROP TABLE)."
}

if $UPDATE; then
  # -------------------------------------------------------------------------
  step "1. Datenbank-Sicherung"
  load_db_conf
  db_backup vor-security-update

  # -------------------------------------------------------------------------
  step "2. Code + Pakete aktualisieren"
  if $PULL; then git pull --ff-only; else echo "git pull übersprungen (--skip-pull)"; fi
  git log --oneline -1
  require_composer
  grep -E '"neos/flow":' composer.json | grep -qF "$WITH_FLOW" \
    || warn "composer.json verlangt nicht neos/flow $WITH_FLOW (installierter Zweig $BRANCH) — git pull gelaufen? Zweigwechsel?"
  # composer.lock ist versioniert und enthält die gepatchten Versionen → nur installieren
  LOCK_FLOW=$("$PHP_BIN" -r '$l = json_decode(file_get_contents("composer.lock"), true); foreach ($l["packages"] as $p) { if ($p["name"] === "neos/flow") echo $p["version"]; }' 2>/dev/null || true)
  echo "composer.lock: neos/flow ${LOCK_FLOW:-?}"
  version_ge "${LOCK_FLOW:-0}" "$MIN_FLOW" || abort "composer.lock enthält neos/flow ${LOCK_FLOW:-?} — erwartet ≥ $MIN_FLOW (git pull gelaufen?)"
  COMPOSER_ARGS=(--no-interaction)
  [[ -d Packages/Libraries/phpunit ]] || COMPOSER_ARGS+=(--no-dev)
  confirm "composer install ${COMPOSER_ARGS[*]} (→ Flow ${LOCK_FLOW:-?} laut composer.lock) ausführen?" || abort "abgebrochen"
  composer_run install "${COMPOSER_ARGS[@]}" || abort "composer install fehlgeschlagen"

  # -------------------------------------------------------------------------
  step "3. Caches, Migrationen, Content-Repository"
  flow neos.flow:cache:flush
  flow doctrine:migrationstatus | grep -E 'New|Neu' || true
  confirm "doctrine:migrate + cr:setup ausführen?" || abort "abgebrochen"
  fix_asset_usage_duplicates
  flow doctrine:migrate
  flow cr:setup
  flow neos.flow:cache:flush
  flow resource:publish | tail -2
  CR_STATUS=$(flow cr:status 2>&1 || true)
  CR_STATES=$(grep -E '^[[:space:]]*(Setup|Projection): ' <<<"$CR_STATUS" | sed -e 's/ at position.*//' -e 's/^[[:space:]]*//' || true)
  sort <<<"$CR_STATES" | uniq -c
  if [[ -z "$CR_STATES" ]] || grep -qvE '^(Setup: OK|Projection: ACTIVE)$' <<<"$CR_STATES"; then
    warn "Content Repository nicht vollständig aktiv — $PHP_BIN ./flow cr:status ansehen, ggf. $PHP_BIN ./flow subscription:replayall"
  fi

  # -------------------------------------------------------------------------
  step "4. Kontrolle"
  flow package:list | grep -E '^ *Neos\.(Flow|Neos|Media|Fusion) ' || true
  FLOW_VERSION=$(installed_version 'Neos\.Flow')
  NEOS_VERSION=$(installed_version 'Neos\.Neos')
  version_ge "$FLOW_VERSION" "$MIN_FLOW" || warn "Neos.Flow ist $FLOW_VERSION — erwartet ≥ $MIN_FLOW"
  version_ge "$NEOS_VERSION" "$MIN_NEOS" || warn "Neos.Neos ist $NEOS_VERSION — erwartet ≥ $MIN_NEOS"
  if [[ -z "$BASE_URL" ]]; then
    warn "HTTP-Kontrolle übersprungen (kein --base-url). Von Hand: / und /neos/login aufrufen"
  else
    echo "HTTP-Kontrolle gegen $BASE_URL (erwartet: 200):"
    for path in / /neos/login; do
      code=$(curl -s -L -o /dev/null -m 60 -w '%{http_code}' "$BASE_URL$path" || true)
      printf '  %-14s %s\n' "$path" "$code"
      [[ "$code" == 200 ]] || warn "$BASE_URL$path antwortet mit $code"
    done
  fi
fi

# ---------------------------------------------------------------------------
step "5. Spurensuche (nur lesend)"
load_db_conf
db_check || warn "Ohne Datenbank laufen 5a/5b/5d nur eingeschränkt (Diagnose oben)"

# 5a. Quarantäne-Dateien typisieren (nur falls der Hoster schon Dateien verschoben hat)
if [[ -z "$QUARANTINE" ]]; then
  QUARANTINE=$(ls -d backup/quarantine-* ../backup/quarantine-* ../../backup/quarantine-* 2>/dev/null | head -1 || true)
fi
if [[ -n "$QUARANTINE" && -d "$QUARANTINE" ]]; then
  echo "Quarantäne: $QUARANTINE"
  find "$QUARANTINE" -type f | while read -r f; do
    name=$(basename "$f")
    sum=$(sha1sum "$f" | cut -d' ' -f1)
    known=$(mysql_query "SELECT CONCAT(collectionname,' ',filename,' ',mediatype) FROM neos_flow_resourcemanagement_persistentresource WHERE sha1='$name' LIMIT 1" 2>/dev/null || echo "?")
    flag=""
    [[ "$sum" != "$name" ]] && flag="$flag SHA1≠NAME"
    grep -qaE '<\?php|<\?=|eval\(|base64_decode|system\(|passthru|shell_exec' "$f" && flag="$flag PHP/SHELLCODE"
    printf '%s  %6s B  %-26s  DB: %-40s %s\n' "$name" "$(stat -c %s "$f")" "$(mime_of "$f")" "${known:-—}" "$flag"
  done
else
  echo "Kein Quarantäne-Ordner gefunden (in Ordnung, wenn der Hoster nichts verschoben hat; sonst --quarantine <pfad>)"
fi

# 5b. Data/Persistent/Resources: Dateiname muss SHA1 des Inhalts sein und in der DB stehen
echo
echo "Data/Persistent/Resources — Abweichungen (SHA1 ≠ Name / nicht in DB / PHP-Code):"
if [[ "$DB_OK" == yes ]]; then
  db_php scan Data/Persistent/Resources || warn "Ressourcen-Prüfung fehlgeschlagen"
else
  DB_NAME="" db_php scan Data/Persistent/Resources || warn "Ressourcen-Prüfung fehlgeschlagen"
fi

# 5c. Veröffentlichte Ressourcen: verwaiste Symlinks (Ziel in Quarantäne) + PHP unter Web/
echo
echo "Web/_Resources — verwaiste Symlinks:"
find Web/_Resources -xtype l 2>/dev/null | head -50 || true
echo "PHP-/Skript-/Konfigdateien unter Web/ (erwartet: Web/index.php, Web/.htaccess, Web/_Resources/.htaccess):"
find Web -path Web/_Resources/Static -prune -o \( -type f -o -type l \) \
  \( -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '.htaccess' -o -iname '.user.ini' \) -print 2>/dev/null
echo "Zuletzt geänderte Dateien unter Web/ (30 Tage, ohne _Resources):"
find Web -path Web/_Resources -prune -o -type f -mtime -30 -print 2>/dev/null | head -30

# 5d. Backend-Benutzer (GHSA-2cj2: Rollen-Eskalation) — unbekannte Konten/Rollen?
echo
echo "Backend-Benutzer (auf unbekannte Konten / Administrator-Rollen prüfen):"
flow user:list 2>/dev/null || warn "user:list fehlgeschlagen"
echo "Konten nach Anlagedatum (neu angelegte / unbekannte prüfen):"
mysql_query "SELECT creationdate, accountidentifier, authenticationprovidername, roleidentifiers, lastsuccessfulauthenticationdate FROM neos_flow_security_account ORDER BY creationdate DESC" 2>/dev/null \
  || warn "Konten-Abfrage nicht möglich (Datenbank-Diagnose in Schritt 5)"

# ---------------------------------------------------------------------------
if $CLEANUP; then
  step "6. Bereinigung"
  db_check || abort "Bereinigung braucht die Datenbank — Diagnose oben (oder --no-cleanup)"

  # Erst das Update schließt den Weg (anonymes upload-asset) — ohne Update laden die Bots nach
  CURRENT_FLOW=$(installed_version 'Neos\.Flow')
  if ! version_ge "$CURRENT_FLOW" "$MIN_FLOW"; then
    abort "Neos.Flow ist $CURRENT_FLOW — erst das Update einspielen (ohne --cleanup-only), sonst kommen neue Uploads nach"
  fi

  # Angreifer-Muster: ausführbare Endungen sowie Dateinamen und probe.txt-SHA1 der Upload-Welle,
  # die am 04.12.2026 auf einer anderen Neos-9-Installation beobachtet wurde (Nx-zD_…,
  # nx<12 hex>, x_<6 hex>). Andere Funde zeigt Schritt 5b (NICHT-IN-DB / PHP).
  read -r -d '' ATTACK_WHERE <<'SQL' || true
collectionname = 'persistent' AND (
     filename REGEXP '\\.(php[0-9]?|pht|phtm|phtml|phps|phar|inc|module|shtml|cgi|pl|py|sh)$'
  OR filename REGEXP '^(Nx-zD_|nx[0-9a-f]{12}\\.|x_[0-9a-f]{6}\\.)'
  OR sha1 LIKE '0642deb8%' OR sha1 LIKE '88e3811d%'
)
SQL
  resource_path() { local s="$1"; printf 'Data/Persistent/Resources/%s/%s/%s/%s/%s' "${s:0:1}" "${s:1:1}" "${s:2:1}" "${s:3:1}" "$s"; }

  echo "Angreifer-Einträge in der Datenbank (sha1, Dateiname, verknüpfte Assets):"
  ATTACK_ROWS=$(mysql_query "SELECT r.sha1, r.filename, (SELECT COUNT(*) FROM neos_media_domain_model_asset a WHERE a.resource = r.persistence_object_identifier) FROM neos_flow_resourcemanagement_persistentresource r WHERE $ATTACK_WHERE ORDER BY r.sha1, r.filename")
  if [[ -z "$ATTACK_ROWS" ]]; then
    echo "  keine"
  else
    { column -t 2>/dev/null || cat; } <<<"$ATTACK_ROWS" | sed 's/^/  /'
    echo "  → $(wc -l <<<"$ATTACK_ROWS") Einträge, $(cut -f1 <<<"$ATTACK_ROWS" | sort -u | wc -l) verschiedene Dateien"
    awk -F'\t' '$3 > 0 { found = 1 } END { exit !found }' <<<"$ATTACK_ROWS" \
      && warn "Einige Angreifer-Dateien hängen an Assets (Medienverwaltung) — diese Einträge löscht 6c nicht, erst Assets in der Medienverwaltung entfernen"
  fi

  # 6a. Noch vorhandene Angreifer-Dateien in eine neue Quarantäne verschieben
  ATTACK_SHAS=$(cut -f1 <<<"$ATTACK_ROWS" | sort -u | grep -E '^[0-9a-f]{40}$' || true)
  PRESENT=""
  for s in $ATTACK_SHAS; do
    [[ -f "$(resource_path "$s")" ]] && PRESENT="$PRESENT $s"
  done
  if [[ -n "${PRESENT// /}" ]]; then
    echo
    echo "Noch vorhandene Angreifer-Dateien:"
    for s in $PRESENT; do printf '  %s  %s\n' "$(resource_path "$s")" "$(mime_of "$(resource_path "$s")")"; done
    NEW_QUARANTINE="backup/quarantine-$(date -u +%Y%m%dT%H%M%SZ)-script"
    if confirm "In $NEW_QUARANTINE verschieben?"; then
      mkdir -p "$NEW_QUARANTINE"
      for s in $PRESENT; do mv -v "$(resource_path "$s")" "$NEW_QUARANTINE/"; done
    fi
  fi

  # 6b. Abgleich: welche Einträge haben keine Datei mehr?
  echo
  echo "Einträge ohne Datei, die KEINE Angreifer-Dateien sind (echte Dateien fehlen!):"
  ALL_ROWS=$(mysql_query "SELECT persistence_object_identifier, sha1, filename, IF($ATTACK_WHERE, 'A', '-') FROM neos_flow_resourcemanagement_persistentresource WHERE collectionname = 'persistent'")
  MISSING_REAL=0
  ATTACK_IDS=()
  while IFS=$'\t' read -r id s fname kind; do
    [[ -z "$s" || -f "$(resource_path "$s")" ]] && continue
    if [[ "$kind" == "A" ]]; then
      [[ "$id" =~ ^[0-9A-Za-z-]+$ ]] && ATTACK_IDS+=("$id")
    else
      MISSING_REAL=$((MISSING_REAL + 1))
      [[ $MISSING_REAL -le 30 ]] && printf '  %s  %s\n' "$s" "$fname"
    fi
  done <<<"$ALL_ROWS"
  [[ $MISSING_REAL -eq 0 ]] && echo "  keine"
  [[ $MISSING_REAL -gt 30 ]] && echo "  … und $((MISSING_REAL - 30)) weitere"
  echo "  → ohne Datei: ${#ATTACK_IDS[@]} Angreifer-Einträge, $MISSING_REAL andere"
  [[ $MISSING_REAL -gt 0 ]] && warn "$MISSING_REAL echte Datei(en) fehlen — bleiben unangetastet; Dateien aus Backup/vom Hoster wiederherstellen"

  # 6c. Angreifer-Einträge ohne Datei löschen — direkt per SQL statt ./flow resource:clean
  if [[ ${#ATTACK_IDS[@]} -gt 0 ]]; then
    ID_LIST=$(printf "'%s'," "${ATTACK_IDS[@]}"); ID_LIST="${ID_LIST%,}"
    # Fremdschlüssel auf die Ressourcen-Tabelle (Asset, Thumbnail, …): verweist etwas auf
    # einen der Einträge, nicht löschen (die Datenbank würde es ohnehin ablehnen)
    REFERENCED=0
    # Kein `done < <(…)`: auf manchen Shared-Hostings fehlt /dev/fd („/dev/fd/63: No such file", 04./07.12.2026)
    FK_ROWS=$(mysql_query "SELECT table_name, column_name FROM information_schema.key_column_usage WHERE referenced_table_schema = DATABASE() AND referenced_table_name = 'neos_flow_resourcemanagement_persistentresource'")
    while IFS=$'\t' read -r ref_table ref_column; do
      [[ -z "$ref_table" ]] && continue
      n=$(mysql_query "SELECT COUNT(*) FROM \`$ref_table\` WHERE \`$ref_column\` IN ($ID_LIST)")
      if [[ "$n" != "0" ]]; then
        warn "$n Verweis(e) aus $ref_table.$ref_column"
        REFERENCED=$((REFERENCED + n))
      fi
    done <<<"$FK_ROWS"
    if [[ $REFERENCED -gt 0 ]]; then
      warn "Angreifer-Einträge werden noch verwendet — nicht gelöscht. Erst die Assets in der Medienverwaltung entfernen, dann erneut laufen lassen."
    elif confirm "Datenbank sichern und ${#ATTACK_IDS[@]} Angreifer-Einträge (ohne Datei, ohne Verweise) löschen?"; then
      db_backup vor-resource-bereinigung
      mysql_query "DELETE FROM neos_flow_resourcemanagement_persistentresource WHERE collectionname = 'persistent' AND persistence_object_identifier IN ($ID_LIST)"
      LEFT=$(mysql_query "SELECT COUNT(*) FROM neos_flow_resourcemanagement_persistentresource WHERE persistence_object_identifier IN ($ID_LIST)")
      echo "Gelöscht: $(( ${#ATTACK_IDS[@]} - LEFT )) von ${#ATTACK_IDS[@]} (übrig: $LEFT)"
    fi
  else
    echo "Keine Angreifer-Einträge ohne Datei — nichts zu löschen."
  fi

  # 6d. Tote Symlinks + neu veröffentlichen
  echo
  DEAD_LINKS=$(find Web/_Resources/Persistent -xtype l 2>/dev/null || true)
  if [[ -n "$DEAD_LINKS" ]]; then
    echo "Verwaiste Symlinks in Web/_Resources/Persistent:"
    printf '  %s\n' "$DEAD_LINKS"
    if confirm "$(wc -l <<<"$DEAD_LINKS") verwaiste Symlinks löschen?"; then
      find Web/_Resources/Persistent -xtype l -delete
      find Web/_Resources/Persistent -mindepth 1 -type d -empty -delete
    fi
  else
    echo "Keine verwaisten Symlinks."
  fi
  if confirm "resource:publish + cache:flush ausführen?"; then
    PUBLISH_LOG=$(flow resource:publish 2>&1 || true)
    printf '%s\n' "$PUBLISH_LOG" | tail -3
    PUBLISH_ERRORS=$(grep -c 'Could not publish' <<<"$PUBLISH_LOG" || true)
    if [[ "$PUBLISH_ERRORS" -gt 0 ]]; then
      warn "resource:publish meldet noch $PUBLISH_ERRORS Fehler:"
      grep 'Could not publish' <<<"$PUBLISH_LOG" | head -10
    else
      echo "resource:publish ohne Fehler."
    fi
    flow neos.flow:cache:flush
  fi
fi

cat <<'EOF'

Bewertung:
  - Bekannter Angriffsweg: PHP-Webshells/Probe-Dateien über anonymes POST /neos/content/upload-asset
    (ungepatchtes Flow importierte beim Property-Mapping vor der Rechteprüfung). Sichtbar als
    PHP / NICHT-IN-DB in 5b, als Angreifer-Einträge in Schritt 6 und im access.log des Servers.
  - Zeigen 5a/5b Funde oder Schritt 5d unbekannte Konten bzw. Administrator-Rollen → Geheimnisse
    tauschen: Datenbank-Passwort, SMTP-Zugang (Neos.SymfonyMailer dsn), ggf. Matomo token_auth,
    Passwörter aller Backend-Benutzer; unbekannte Konten löschen (./flow user:delete).
  - Keine Funde → Update genügt.
EOF

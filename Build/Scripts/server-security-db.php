<?php
/**
 * Hilfsskript für Build/Scripts/server-security-update.sh (tzpz-oyten) — ersetzt
 * mysql, mysqldump und file, die auf Shared-Hosting oft fehlen. Nur PHP + mysqli/PDO.
 *
 * Zugang per Umgebung (vom Shell-Skript aus ./flow configuration:show gesetzt):
 *   SEC_DB_HOST, SEC_DB_PORT, SEC_DB_SOCKET, SEC_DB_NAME, SEC_DB_USER, SEC_DB_PASS
 *   (SEC_DB_DRIVER=mysqli erzwingt mysqli statt pdo_mysql)
 *
 * Modi:
 *   php server-security-db.php query          SQL von STDIN, Ergebnis tab-getrennt auf STDOUT
 *   php server-security-db.php dump           komplette Datenbank als SQL auf STDOUT
 *   php server-security-db.php scan <dir>     Data/Persistent/Resources prüfen (SHA1, DB, PHP-Code)
 *   php server-security-db.php mime <datei>…  MIME-Typ je Datei (Ersatz für `file -b`)
 */

declare(strict_types=1);

const PHP_TEXT_TYPES = ['application/x-php', 'text/x-php', 'application/x-httpd-php', 'text/html', 'application/octet-stream', 'inode/x-empty'];

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

/**
 * Minimal-Zugriff über pdo_mysql oder — falls nur das vorhanden ist — mysqli
 * (je nachdem, welcher Treiber auf dem Server geladen ist).
 */
final class Db
{
    private ?PDO $pdo = null;
    private ?mysqli $mysqli = null;

    public function __construct()
    {
        $name = getenv('SEC_DB_NAME') ?: '';
        if ($name === '') {
            fail('SEC_DB_NAME leer — Zugangsdaten nicht gelesen');
        }
        $host = getenv('SEC_DB_HOST') ?: 'localhost';
        $port = (int)(getenv('SEC_DB_PORT') ?: 3306);
        $socket = getenv('SEC_DB_SOCKET') ?: '';
        $user = getenv('SEC_DB_USER') ?: '';
        $pass = getenv('SEC_DB_PASS') ?: '';
        try {
            // SEC_DB_DRIVER=mysqli erzwingt mysqli (Test des Server-Pfads)
            if (extension_loaded('pdo_mysql') && getenv('SEC_DB_DRIVER') !== 'mysqli') {
                $dsn = $socket !== ''
                    ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, $name)
                    : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
                $this->pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
            } elseif (extension_loaded('mysqli')) {
                mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
                $this->mysqli = mysqli_init();
                $this->mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
                $this->mysqli->real_connect($host, $user, $pass, $name, $port, $socket !== '' ? $socket : null);
                $this->mysqli->set_charset('utf8mb4');
            } else {
                fail('weder pdo_mysql noch mysqli in PHP geladen (php -m)');
            }
        } catch (Throwable $e) {
            fail('Verbindung fehlgeschlagen: ' . $e->getMessage());
        }
    }

    public function exec(string $sql): void
    {
        $this->pdo ? $this->pdo->exec($sql) : $this->mysqli->query($sql);
    }

    /** @return Generator<int, list<string|null>> */
    public function rows(string $sql, bool $unbuffered = false): Generator
    {
        if ($this->pdo) {
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, !$unbuffered);
            $statement = $this->pdo->query($sql);
            if ($statement->columnCount() > 0) {
                while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                    yield $row;
                }
            }
            $statement->closeCursor();
            return;
        }
        $result = $this->mysqli->query($sql, $unbuffered ? MYSQLI_USE_RESULT : MYSQLI_STORE_RESULT);
        if ($result instanceof mysqli_result) {
            while (($row = $result->fetch_row()) !== null) {
                yield $row;
            }
            $result->free();
        }
    }

    /** @return list<string|null> */
    public function column(string $sql): array
    {
        return array_map(static fn(array $row) => $row[0], iterator_to_array($this->rows($sql), false));
    }
}

function connect(): Db
{
    return new Db();
}

function cell(mixed $value): string
{
    return $value === null ? 'NULL' : str_replace(["\t", "\r", "\n"], ' ', (string)$value);
}

function modeQuery(): void
{
    $sql = trim((string)stream_get_contents(STDIN));
    if ($sql === '') {
        fail('kein SQL auf STDIN');
    }
    try {
        foreach (connect()->rows($sql) as $row) {
            echo implode("\t", array_map('cell', $row)), "\n";
        }
    } catch (Throwable $e) {
        fail('SQL-Fehler: ' . $e->getMessage());
    }
}

function modeDump(): void
{
    $db = connect();
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    echo "-- Dump von server-security-db.php, ", date('c'), "\n";
    echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";

    $tables = $db->column("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
    foreach ($tables as $table) {
        $quoted = '`' . str_replace('`', '``', $table) . '`';
        $create = iterator_to_array($db->rows("SHOW CREATE TABLE $quoted"), false)[0][1];
        echo "DROP TABLE IF EXISTS $quoted;\n$create;\n";

        $batch = [];
        $flush = static function () use (&$batch, $quoted): void {
            if ($batch !== []) {
                echo "INSERT INTO $quoted VALUES\n", implode(",\n", $batch), ";\n";
                $batch = [];
            }
        };
        foreach ($db->rows("SELECT * FROM $quoted", true) as $row) {
            $values = [];
            foreach ($row as $value) {
                // Hex mit _binary-Introducer: binärsicher und unabhängig vom Escaping; der Introducer
                // macht daraus einen String — ein nacktes 0x3132 wäre in Zahlenspalten 12594 statt 12
                $values[] = $value === null ? 'NULL' : ($value === '' ? "''" : '_binary 0x' . bin2hex((string)$value));
            }
            $batch[] = '(' . implode(',', $values) . ')';
            if (count($batch) >= 200) {
                $flush();
            }
        }
        $flush();
        echo "\n";
    }
    $db->exec('COMMIT');
    echo "SET FOREIGN_KEY_CHECKS=1;\n-- Ende\n";
}

function mimeOf(finfo $finfo, string $path): string
{
    return (string)($finfo->file($path) ?: 'unbekannt');
}

function modeMime(array $paths): void
{
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    foreach ($paths as $path) {
        echo mimeOf($finfo, $path), "\n";
    }
}

/**
 * Prüft jede Datei unter $dir: Name = SHA1 des Inhalts? In der DB bekannt? PHP-Code?
 * PHP-Erkennung: `<?php` überall (5 Byte, in Binärdaten praktisch nie zufällig, fängt
 * auch Polyglotten wie GIF89a<?php); das kurze `<?=` nur in Text-/unbekannten Typen —
 * in großen Bildern/PDFs kommt es zufällig vor (Fehlalarme).
 */
function modeScan(string $dir): void
{
    if (!is_dir($dir)) {
        fail("Ordner fehlt: $dir");
    }
    $known = null;
    if ((getenv('SEC_DB_NAME') ?: '') !== '') {
        try {
            $known = array_flip(connect()->column('SELECT DISTINCT sha1 FROM neos_flow_resourcemanagement_persistentresource'));
        } catch (Throwable $e) {
            fwrite(STDERR, 'DB-Abgleich nicht möglich: ' . $e->getMessage() . "\n");
        }
    }
    if ($known === null) {
        fwrite(STDERR, "WARNUNG: ohne DB-Abgleich — nur SHA1- und PHP-Prüfung\n");
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $files = 0;
    $suspicious = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $files++;
        $path = $file->getPathname();
        $name = $file->getFilename();
        $mime = mimeOf($finfo, $path);
        $reasons = [];
        if (sha1_file($path) !== $name) {
            $reasons[] = 'SHA1≠NAME';
        }
        if ($known !== null && !isset($known[$name])) {
            $reasons[] = 'NICHT-IN-DB';
        }
        $content = (string)file_get_contents($path);
        $isText = str_starts_with($mime, 'text/') || in_array($mime, PHP_TEXT_TYPES, true);
        if (preg_match('/<\?php(\s|$)/i', $content) === 1 || ($isText && str_contains($content, '<?='))) {
            $reasons[] = 'PHP';
        }
        if ($reasons !== []) {
            $suspicious++;
            printf("  %s  %-28s %s  (%s)\n", $path, $mime, implode(' ', $reasons), date('Y-m-d H:i:s', $file->getMTime()));
        }
    }
    printf("  → %d auffällige von %d Datei(en)%s\n", $suspicious, $files, $known === null ? ' (ohne DB-Abgleich)' : '');
}

$mode = $argv[1] ?? '';
match ($mode) {
    'query' => modeQuery(),
    'dump' => modeDump(),
    'scan' => modeScan($argv[2] ?? 'Data/Persistent/Resources'),
    'mime' => modeMime(array_slice($argv, 2)),
    default => fail("Modus: query | dump | scan <dir> | mime <datei>…", 2),
};

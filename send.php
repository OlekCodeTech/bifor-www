<?php
declare(strict_types=1);

/* BIFOR — odbiór zgłoszeń z formularzy: „Umów prezentację” (dolacz.html)
   i zapis na webinar (webinar.html; pole form = "webinar").
   Formularz wysyła JSON metodą POST; skrypt sprawdza dane, zapisuje kopię
   zgłoszenia w pliku CSV na serwerze i wysyła e-mail na skrzynkę BIFOR.

   Kopia zapasowa (na wypadek, gdyby e-mail nie doszedł): katalog „bifor-zgloszenia”
   obok katalogu strony — poza zasięgiem przeglądarki i poza wdrożeniem z Gita:
     webinar-2027-01-19.csv  — zapisy na webinar,
     prezentacje.csv         — zgłoszenia „Umów prezentację”,
     bledy-wysylki.log       — zgłoszenia zapisane, ale bez wysłanego e-maila.
   Pliki otwiera Excel (średnik, UTF-8). Zawierają dane osobowe — pobierać
   przez FTP / menedżer plików OVH i nie przenosić do katalogu strony.
   Poza tym skrypt trzyma tylko licznik zgłoszeń z jednego adresu IP. */

const MAIL_TO     = 'kontakt@bifor.pl';
const MAIL_FROM   = 'kontakt@bifor.pl';   // skrzynka w domenie strony — inaczej poczta trafi do spamu
const RATE_MAX    = 5;                    // tyle zgłoszeń z jednego IP…
const RATE_WINDOW = 3600;                 // …w ciągu godziny
const RATE_MAX_WEBINAR = 20;              // zapisy z reklam: wiele osób bywa za jednym adresem operatora
const WEBINAR_NAME = 'Webinar BIFOR, 19 stycznia 2027';
const MIN_FILL_S  = 3;                    // szybciej wypełnia tylko bot

date_default_timezone_set('Europe/Warsaw');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Tekst z formularza: bez znaków sterujących, przycięty do limitu. */
function clean(mixed $v, int $max, bool $multiline = false): string
{
    if (!is_string($v)) {
        return '';
    }
    $v = str_replace("\r\n", "\n", $v);
    $v = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', $multiline ? '' : ' ', $v) ?? '';
    $v = trim($v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
}

function header_text(string $v): string
{
    return '=?UTF-8?B?' . base64_encode($v) . '?=';
}

/** Katalog kopii zapasowej zgłoszeń (albo null, gdy serwer nie pozwala w nim pisać). */
function data_dir(): ?string
{
    $env = getenv('BIFOR_DATA_DIR'); // test lokalny
    $dir = is_string($env) && $env !== '' ? $env : dirname(__DIR__) . '/bifor-zgloszenia';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    // drugie zabezpieczenie, gdyby katalog nadrzędny był kiedyś wystawiony do sieci
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return is_writable($dir) ? $dir : null;
}

/** Komórka CSV: jedna linia, cudzysłowy, bez możliwości wstrzyknięcia formuły do arkusza. */
function csv_cell(string $v): string
{
    $v = trim(preg_replace('/\s*\n\s*/', ' / ', $v) ?? '');
    // numer telefonu z plusem (+48 …) zostaje bez zmian — to nie formuła
    if ($v !== '' && strpbrk($v[0], "=+-@\t") !== false && !preg_match('/^\+[\d\s()-]+$/', $v)) {
        $v = "'" . $v;
    }
    return '"' . str_replace('"', '""', $v) . '"';
}

/** Dopisuje wiersz do pliku CSV w katalogu kopii; nowy plik dostaje wiersz nagłówków. */
function save_row(string $name, array $row): bool
{
    $dir = data_dir();
    if ($dir === null) {
        return false;
    }
    $file = $dir . '/' . $name;
    $line = implode(';', array_map('csv_cell', array_values($row))) . "\r\n";
    if (!is_file($file) || filesize($file) === 0) {
        $line = "\xEF\xBB\xBF" . implode(';', array_map('csv_cell', array_keys($row))) . "\r\n" . $line;
    }
    return @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    out(405, ['ok' => false, 'error' => 'method']);
}

// zgłoszenie musi pochodzić z tej samej domeny co skrypt
$host   = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '') ?? '');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) {
    out(403, ['ok' => false, 'error' => 'origin']);
}

$raw = file_get_contents('php://input', false, null, 0, 20000);
$d   = json_decode($raw === false ? '' : $raw, true);
if (!is_array($d)) {
    out(400, ['ok' => false, 'error' => 'json']);
}

// kontrola po wdrożeniu: czy serwer pozwala zapisywać kopie zgłoszeń (nie zwraca żadnych danych)
if (($d['check'] ?? '') === 'storage') {
    out(200, ['ok' => true, 'storage' => data_dir() !== null]);
}

// pułapka na boty: udajemy sukces, nic nie wysyłamy
if (!empty($d['company_website']) || (int) ($d['fill_seconds'] ?? 0) < MIN_FILL_S) {
    out(200, ['ok' => true]);
}

$webinar = ($d['form'] ?? '') === 'webinar';

$first   = clean($d['first_name'] ?? '', 60);
$last    = clean($d['last_name'] ?? '', 80);
$email   = clean($d['email'] ?? '', 120);
$phone   = clean($d['phone'] ?? '', 20);
$company = clean($d['company'] ?? '', 120);
$street  = clean($d['street'] ?? '', 120);
$zip     = clean($d['postal_code'] ?? '', 6);
$city    = clean($d['city'] ?? '', 80);
$website = clean($d['website'] ?? '', 200);
$social  = clean($d['social'] ?? '', 200);
$message = clean($d['message'] ?? '', 1000, true);

$ROLES = [
    'wlasciciel_obiektu'   => 'Właściciel / właścicielka obiektu',
    'manager'              => 'Manager / managerka',
    'event_manager'        => 'Event manager',
    'sprzedaz_organizacja' => 'Sprzedaż / organizacja wydarzeń',
    'agencja_eventowa'     => 'Agencja eventowa',
    'uslugodawca'          => 'Usługodawca',
    'inne'                 => 'Inne',
];
$EVENTS = [
    'do_20'    => 'do 20',
    '21_50'    => '21–50',
    '51_100'   => '51–100',
    '101_200'  => '101–200',
    '200_plus' => 'powyżej 200',
];
$role   = $ROLES[$d['role'] ?? ''] ?? '';
$events = $EVENTS[$d['events_per_year'] ?? ''] ?? '';

$errors = [];
if (strlen($first) < 2)   { $errors[] = 'first_name'; }
if (strlen($last) < 2)    { $errors[] = 'last_name'; }
if (strlen($company) < 2) { $errors[] = 'company'; }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'email'; }
if (($d['consent_rodo'] ?? false) !== true)     { $errors[] = 'consent_rodo'; }
if ($errors) {
    out(422, ['ok' => false, 'error' => 'validation', 'fields' => $errors]);
}

// limit zgłoszeń z jednego adresu
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$file = rtrim(sys_get_temp_dir(), '/\\') . '/bifor_' . ($webinar ? 'webinar' : 'form') . '_' . hash('sha256', $ip) . '.json';
$now  = time();
$hits = [];
if (is_file($file)) {
    $hits = json_decode((string) @file_get_contents($file), true);
    $hits = is_array($hits) ? array_values(array_filter($hits, fn($t) => is_int($t) && $t > $now - RATE_WINDOW)) : [];
}
if (count($hits) >= ($webinar ? RATE_MAX_WEBINAR : RATE_MAX)) {
    out(429, ['ok' => false, 'error' => 'rate']);
}
$hits[] = $now;
@file_put_contents($file, json_encode($hits), LOCK_EX);

// treść wiadomości
$line = fn(string $label, string $value): string => $value === '' ? '' : $label . ': ' . $value . "\n";
$address = trim($street . ', ' . trim($zip . ' ' . $city), ', ');
$origin_data = [
    'utm_source'   => clean($d['utm_source'] ?? '', 100),
    'utm_medium'   => clean($d['utm_medium'] ?? '', 100),
    'utm_campaign' => clean($d['utm_campaign'] ?? '', 100),
    'utm_content'  => clean($d['utm_content'] ?? '', 100),
    'skąd'         => clean($d['referrer'] ?? '', 300),
    'strona wejścia' => clean($d['landing_page'] ?? '', 300),
];
$source    = array_filter($origin_data);
$marketing = ($d['consent_marketing'] ?? false) === true ? 'tak' : 'nie';

// kopia zapasowa — zapisujemy ją PRZED wysyłką, żeby zgłoszenie nie przepadło razem z e-mailem
$row = ['Data' => date('Y-m-d H:i:s'), 'Imię' => $first, 'Nazwisko' => $last, 'E-mail' => $email, 'Telefon' => $phone, 'Firma / lokal' => $company];
if (!$webinar) {
    $row += ['Rola' => $role, 'Adres' => $address, 'Strona' => $website, 'Instagram / Facebook' => $social, 'Wydarzeń rocznie' => $events, 'Wiadomość' => $message];
}
$row  += ['Zgoda na nowości' => $marketing] + $origin_data;
$saved = save_row($webinar ? 'webinar-2027-01-19.csv' : 'prezentacje.csv', $row);
if (!$saved) {
    error_log('BIFOR formularz: nie udało się zapisać kopii zgłoszenia od ' . $email);
}

$body  = $webinar
    ? "Nowy zapis na webinar na bifor.pl\n" . WEBINAR_NAME . "\n\n"
    : "Nowe zgłoszenie z formularza „Umów prezentację” na bifor.pl\n\n";
$body .= $line('Imię i nazwisko', $first . ' ' . $last);
$body .= $line('E-mail', $email);
$body .= $line('Telefon', $phone);
$body .= $line('Rola', $role);
$body .= "\n";
$body .= $line('Firma / lokal', $company);
$body .= $line('Adres', $address);
$body .= $line('Strona', $website);
$body .= $line('Instagram / Facebook', $social);
$body .= $line('Wydarzeń rocznie', $events);
if ($message !== '') {
    $body .= "\nWiadomość:\n" . $message . "\n";
}
$body .= $webinar
    ? "\nZgoda na przetwarzanie danych w celu zapisu na webinar: tak\n"
    : "\nZgoda na kontakt w sprawie zgłoszenia: tak\n";
$body .= 'Zgoda na informacje o nowościach BIFOR: ' . $marketing . "\n";
$body .= "\n--\nWysłano: " . date('Y-m-d H:i') . "\n";
foreach ($source as $k => $v) {
    $body .= $k . ': ' . $v . "\n";
}
$body .= $webinar
    ? "Odpowiedz na tę wiadomość, żeby napisać bezpośrednio do zapisanej osoby (np. wysłać link do spotkania).\n"
    : "Odpowiedz na tę wiadomość, żeby napisać bezpośrednio do zgłaszającego.\n";

$subject = ($webinar ? 'Webinar 19.01.2027 — zapis: ' : 'Prezentacja BIFOR: ') . $company . ' (' . $first . ' ' . $last . ')';
$headers = implode("\r\n", [
    'From: ' . header_text('BIFOR — formularz') . ' <' . MAIL_FROM . '>',
    'Reply-To: ' . header_text($first . ' ' . $last) . ' <' . $email . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
    'X-Mailer: bifor.pl',
]);
$encoded = rtrim(chunk_split(base64_encode($body)));

// test lokalny: BIFOR_MAIL_DRYRUN=ścieżka zapisuje wiadomość do pliku zamiast wysyłać
$dry = getenv('BIFOR_MAIL_DRYRUN');
if (is_string($dry) && $dry !== '') {
    $sent = @file_put_contents($dry, "To: " . MAIL_TO . "\nSubject: " . $subject . "\n" . $headers . "\n\n" . $body) !== false;
} else {
    $sent = @mail(MAIL_TO, header_text($subject), $encoded, $headers, '-f' . MAIL_FROM);
}

if (!$sent) {
    error_log('BIFOR formularz: mail() nie wysłał zgłoszenia od ' . $email);
    if ($saved) {
        // zgłoszenie jest bezpieczne w pliku — odnotowujemy, że trzeba je obsłużyć ręcznie
        @file_put_contents(
            data_dir() . '/bledy-wysylki.log',
            date('Y-m-d H:i:s') . ' | ' . ($webinar ? 'webinar' : 'prezentacja') . ' | ' . $email . " | e-mail nie został wysłany\n",
            FILE_APPEND | LOCK_EX
        );
        out(200, ['ok' => true, 'saved' => true, 'mail' => false]);
    }
    out(500, ['ok' => false, 'error' => 'mail']);
}
out(200, ['ok' => true, 'saved' => $saved]);

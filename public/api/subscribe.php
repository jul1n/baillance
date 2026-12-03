<?php
/**
 * Bailance.fr — inscription aux Carnets (hébergement mutualisé PHP).
 *
 * Reçoit {"email": "...", "source": "..."} en POST JSON et l'ajoute à
 * api/data/inscrits.csv (date ; email ; source), sans doublon.
 * Le dossier data/ est fermé au web (.htaccess ci-dessous et règle à la racine) :
 * on récupère le fichier par FTP.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function reply($status, $payload)
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/* Une cellule commençant par = + - @ serait lue comme une formule par un tableur. */
function cell($value)
{
    $value = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $value);
    return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, ['error' => 'Méthode non autorisée']);
}

$raw = file_get_contents('php://input', false, null, 0, 4096);
$data = json_decode($raw === false ? '' : $raw, true);
$email = is_array($data) && isset($data['email']) && is_string($data['email'])
    ? trim($data['email'])
    : '';

if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reply(400, ['error' => 'Adresse invalide']);
}

$source = is_array($data) && isset($data['source']) && is_string($data['source'])
    ? trim($data['source'])
    : '';
$source = function_exists('mb_substr') ? mb_substr($source, 0, 60) : substr($source, 0, 60);

$dir = __DIR__ . '/data';
if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
    reply(500, ['error' => 'Stockage indisponible']);
}
$guard = $dir . '/.htaccess';
if (!is_file($guard)) {
    @file_put_contents(
        $guard,
        "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
    );
}

$file = $dir . '/inscrits.csv';
if (is_file($file) && filesize($file) > 5 * 1024 * 1024) {
    reply(507, ['error' => 'Stockage plein']);
}

$fh = @fopen($file, 'c+');
if ($fh === false || !flock($fh, LOCK_EX)) {
    reply(500, ['error' => 'Stockage indisponible']);
}

$needle = strtolower($email);
$known = false;
$isNew = fstat($fh)['size'] === 0;
while (($row = fgetcsv($fh, 0, ';', '"', '\\')) !== false) {
    if (isset($row[1]) && strtolower(ltrim($row[1], "'")) === $needle) {
        $known = true;
        break;
    }
}

if (!$known) {
    fseek($fh, 0, SEEK_END);
    if ($isNew) {
        fwrite($fh, "\xEF\xBB\xBF"); // BOM : accents corrects à l'ouverture dans Excel
        fputcsv($fh, ['date', 'email', 'source'], ';', '"', '\\');
    }
    fputcsv($fh, [date('c'), cell($email), cell($source)], ';', '"', '\\');
    fflush($fh);
}

flock($fh, LOCK_UN);
fclose($fh);

reply(200, ['success' => true]);

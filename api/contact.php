<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json; charset=utf-8');

// ── CORS ──
$allowed_origins = ['https://mirmibug.com'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (preg_match('#^https?://localhost(:\d+)?$#', $origin)) {
  $allowed_origins[] = $origin;
}
if (in_array($origin, $allowed_origins, true)) {
  header("Access-Control-Allow-Origin: $origin");
  header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
  exit;
}

// ── Rate limiting por IP ──
// Endpoint público (formulario web + botón Email del cotizador): sin límite es
// un vector de spam/mail-bomb. Mismo mecanismo de archivos que chat.php.
// Holgado para no molestar a un usuario real: 5 envíos cada 10 minutos.
(function () {
  $ip       = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
  $rateDir  = sys_get_temp_dir() . '/mirmibug_contact_rate';
  if (!is_dir($rateDir)) @mkdir($rateDir, 0700, true);
  $rateFile = $rateDir . '/' . md5($ip) . '.json';
  $now      = time();
  $window   = 600; // 10 min
  $limit    = 5;

  $hits = [];
  if (file_exists($rateFile)) {
    $hits = json_decode((string)file_get_contents($rateFile), true) ?: [];
    $hits = array_filter($hits, static fn($t) => is_int($t) && $t > $now - $window);
  }
  if (count($hits) >= $limit) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Demasiados envíos. Intenta de nuevo en unos minutos.'], JSON_UNESCAPED_UNICODE);
    exit;
  }
  $hits[] = $now;
  @file_put_contents($rateFile, json_encode(array_values($hits)), LOCK_EX);
})();

require_once __DIR__ . '/config.php';

define('LOG_FILE', __DIR__ . '/contact.log');

/* =========================
   HELPERS
========================= */
function clean($s): string { return trim((string)$s); }
function is_email($s): bool { return filter_var($s, FILTER_VALIDATE_EMAIL) !== false; }
function log_line(string $msg): void {
  @file_put_contents(LOG_FILE, '['.date('Y-m-d H:i:s').'] '.$msg.PHP_EOL, FILE_APPEND);
}

/* =========================
   INPUT
========================= */
$nombre   = str_replace(["\r", "\n"], '', clean($_POST['nombre'] ?? ''));
$email    = clean($_POST['email'] ?? '');
$telefono = clean($_POST['telefono'] ?? '');
$empresa  = clean($_POST['empresa'] ?? '');
$mensaje  = clean($_POST['mensaje'] ?? '');
$consentimiento = !empty($_POST['consentimiento']) ? 1 : 0;
$origen   = clean($_POST['origen'] ?? '');
$honeypot = clean($_POST['website'] ?? '');

if ($honeypot !== '') {
  echo json_encode(['ok' => true, 'saved' => false, 'email_ok' => false], JSON_UNESCAPED_UNICODE);
  exit;
}

if ($nombre === '' || !is_email($email) || $mensaje === '') {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'Invalid data'], JSON_UNESCAPED_UNICODE);
  exit;
}

/* =========================
   META (IP + USER AGENT)
========================= */
$ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
$ip = $ip !== '' ? $ip : null;

$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
$user_agent = $user_agent !== '' ? substr($user_agent, 0, 255) : null;

/* =========================
   1) SAVE TO DB
========================= */
$saved = false;

try {
  $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
  ]);

  $stmt = $pdo->prepare("
    INSERT INTO contact_leads
      (nombre, email, telefono, empresa, mensaje, origen, ip, user_agent, consentimiento)
    VALUES
      (:nombre, :email, :telefono, :empresa, :mensaje, :origen, :ip, :user_agent, :consentimiento)
  ");

  $stmt->execute([
    ':nombre'     => $nombre,
    ':email'      => strtolower($email),
    ':telefono'   => ($telefono !== '' ? $telefono : null),
    ':empresa'    => ($empresa !== '' ? $empresa : null),
    ':mensaje'    => $mensaje,
    ':origen'     => ($origen !== '' ? $origen : null),
    ':ip'         => $ip,
    ':user_agent' => $user_agent,
    ':consentimiento' => $consentimiento
  ]);

  $saved = true;

} catch (Throwable $e) {
  log_line('DB ERROR: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode(['ok' => false, 'saved' => false, 'error' => 'DB error'], JSON_UNESCAPED_UNICODE);
  exit;
}

/* =========================
   2) RESPUESTA INMEDIATA AL USUARIO
   (no hacer esperar por el email)
========================= */
ignore_user_abort(true);
$response = json_encode(['ok' => true, 'saved' => true], JSON_UNESCAPED_UNICODE);
header('Connection: close');
header('Content-Length: ' . strlen($response));
echo $response;
if (function_exists('fastcgi_finish_request')) {
  fastcgi_finish_request();
} else {
  if (ob_get_level()) ob_end_flush();
  flush();
}

/* =========================
   3) SEND EMAIL EN BACKGROUND (PHPMailer SMTP)
   El usuario ya recibió su respuesta
========================= */
try {
  require_once __DIR__ . '/mailer/Exception.php';
  require_once __DIR__ . '/mailer/PHPMailer.php';
  require_once __DIR__ . '/mailer/SMTP.php';

  $mail = new PHPMailer(true);
  $mail->CharSet = 'UTF-8';

  $mail->isSMTP();
  $mail->Host = SMTP_HOST;
  $mail->SMTPAuth = true;
  $mail->Username = SMTP_USER;
  $mail->Password = SMTP_PASS;
  $mail->Port = 587;
  $mail->Timeout = 15;
  $mail->SMTPKeepAlive = false;
  $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

  $mail->setFrom(SMTP_USER, 'Mirmibug Web');
  $mail->addAddress(MAIL_TO, 'Contacto Mirmibug');
  $mail->addReplyTo($email, $nombre);

  $mail->Subject = "Nuevo contacto web - {$nombre}";
  $mail->Body =
    "Nuevo contacto recibido:\n\n" .
    "Nombre: {$nombre}\n" .
    "Email: {$email}\n" .
    "Teléfono: " . ($telefono ?: '-') . "\n" .
    "Empresa: " . ($empresa ?: '-') . "\n\n" .
    "Mensaje:\n{$mensaje}\n\n" .
    "Origen: " . ($origen ?: '-') . "\n" .
    "IP: " . ($ip ?: '-') . "\n" .
    "User-Agent: " . ($user_agent ?: '-') . "\n";

  $mail->send();
  log_line('MAIL OK: enviado a ' . MAIL_TO . ' (contacto de ' . $email . ')');

} catch (Throwable $e) {
  log_line('MAIL ERROR: ' . $e->getMessage());
}

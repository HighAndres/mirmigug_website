<?php
declare(strict_types=1);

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
  header('Access-Control-Allow-Headers: Content-Type, X-Vendor-Token, X-Admin-Token');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/vendor-auth.php';

// ── Tokens de admin en memoria (sesión PHP) ──
session_start();

// Umbrales del rate limiting de login (ver helpers al final del archivo).
// Van acá arriba porque const, a diferencia de las funciones, no se hoistea.
const LOGIN_MAX_FAILS   = 8;
const LOGIN_FAIL_WINDOW = 900; // 15 minutos

// Vida del token de sesión. Un login lo renueva; logout lo revoca.
const TOKEN_TTL_HOURS = 12;

$action = $_GET['action'] ?? '';

try {
  $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

  switch ($action) {

    // ══════════════════════════════════
    // SETUP — deshabilitado en producción
    case 'setup':
      http_response_code(403);
      echo json_encode(['ok' => false, 'error' => 'Endpoint deshabilitado']);
      exit;

    // ══════════════════════════════════
    // LOGIN — validar PIN server-side
    // POST { pin }
    // ══════════════════════════════════
    case 'login':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'POST required']);
        exit;
      }

      // El PIN es el único factor de acceso y el espacio de búsqueda es chico,
      // así que el lockout por IP es la defensa real: sleep(1) solo no alcanza
      // porque un atacante paraleliza las conexiones.
      $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
      if (countLoginFailures($ip) >= LOGIN_MAX_FAILS) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Demasiados intentos fallidos. Espera unos minutos.']);
        exit;
      }

      $data = json_decode(file_get_contents('php://input'), true);
      $pin  = trim((string)($data['pin'] ?? ''));

      if ($pin === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'PIN requerido']);
        exit;
      }

      // Buscar todos los vendedores activos y verificar PIN
      $stmt = $pdo->prepare("SELECT vendor_id, name, pin_hash, role FROM sales_vendors WHERE active = 1");
      $stmt->execute();
      $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);

      $matched = null;
      foreach ($vendors as $v) {
        if (password_verify($pin, $v['pin_hash'])) {
          $matched = $v;
          break;
        }
      }

      if (!$matched) {
        recordLoginFailure($ip);
        sleep(1); // ralentiza brute force
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'PIN incorrecto']);
        exit;
      }

      clearLoginFailures($ip);

      // Generar vendor_token para todos los usuarios
      $vendorToken = bin2hex(random_bytes(16));
      $_SESSION['vendor_token']    = $vendorToken;
      $_SESSION['vendor_id']       = $matched['vendor_id'];

      $response = [
        'ok'           => true,
        'vendor_token' => $vendorToken,
        'user' => [
          'id'   => $matched['vendor_id'],
          'name' => $matched['name'],
          'role' => $matched['role'],
        ],
      ];

      $adminToken = null;
      // Si es admin, generar token adicional de admin
      if ($matched['role'] === 'admin') {
        $adminToken = bin2hex(random_bytes(16));
        $_SESSION['admin_token'] = $adminToken;
        $_SESSION['admin_vendor_id'] = $matched['vendor_id'];
        $response['admin_token'] = $adminToken;
      }

      // Persistir tokens en DB para auth stateless (no depender de sesión PHP).
      // Con vencimiento si la columna existe; sin ella, degrada al comportamiento previo.
      try {
        if (columnExists($pdo, 'sales_vendors', 'vendor_token')) {
          if (columnExists($pdo, 'sales_vendors', 'token_expires_at')) {
            $upd = $pdo->prepare("UPDATE sales_vendors SET vendor_token = ?, admin_token = ?, token_expires_at = DATE_ADD(NOW(), INTERVAL ? HOUR) WHERE vendor_id = ?");
            $upd->execute([$vendorToken, $adminToken, TOKEN_TTL_HOURS, $matched['vendor_id']]);
          } else {
            $upd = $pdo->prepare("UPDATE sales_vendors SET vendor_token = ?, admin_token = ? WHERE vendor_id = ?");
            $upd->execute([$vendorToken, $adminToken, $matched['vendor_id']]);
          }
        }
      } catch (Throwable $ignore) {}

      echo json_encode($response, JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // LOGOUT — revocar el token del vendedor en la DB
    // POST — requiere X-Vendor-Token
    // ══════════════════════════════════
    case 'logout':
      $vendorId = requireVendor();
      try {
        if (columnExists($pdo, 'sales_vendors', 'vendor_token')) {
          $upd = $pdo->prepare("UPDATE sales_vendors SET vendor_token = NULL, admin_token = NULL WHERE vendor_id = ?");
          $upd->execute([$vendorId]);
        }
      } catch (Throwable $ignore) {}
      $_SESSION = [];
      if (session_id() !== '') session_destroy();
      echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // LIST — listar vendedores (solo admin)
    // GET
    // ══════════════════════════════════
    case 'list':
      requireAdmin();
      $stmt = $pdo->query("SELECT vendor_id, name, role, active, created_at FROM sales_vendors ORDER BY vendor_id");
      $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);
      echo json_encode(['ok' => true, 'vendors' => $vendors], JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // CREATE — crear vendedor (solo admin)
    // POST { name, pin }
    // ══════════════════════════════════
    case 'create':
      requireAdmin();
      requirePost();

      $data = json_decode(file_get_contents('php://input'), true);
      $name = trim((string)($data['name'] ?? ''));
      $pin  = trim((string)($data['pin']  ?? ''));

      if ($name === '' || $pin === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Nombre y PIN requeridos']);
        exit;
      }

      if (mb_strlen($pin) < 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'PIN debe tener al menos 6 caracteres']);
        exit;
      }

      // Auto-generar siguiente vendor_id
      $lastId = $pdo->query("SELECT vendor_id FROM sales_vendors ORDER BY id DESC LIMIT 1")->fetchColumn();
      if ($lastId && preg_match('/V(\d+)/', $lastId, $m)) {
        $nextNum = intval($m[1]) + 1;
      } else {
        $nextNum = 1;
      }
      $vendorId = 'V' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);

      $hash = password_hash($pin, PASSWORD_DEFAULT);
      $stmt = $pdo->prepare("INSERT INTO sales_vendors (vendor_id, name, pin_hash) VALUES (?, ?, ?)");
      $stmt->execute([$vendorId, mb_substr($name, 0, 60), $hash]);

      echo json_encode(['ok' => true, 'vendor_id' => $vendorId, 'name' => $name], JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // UPDATE_PIN — cambiar PIN (solo admin)
    // POST { vendor_id, new_pin }
    // ══════════════════════════════════
    case 'update_pin':
      requireAdmin();
      requirePost();

      $data   = json_decode(file_get_contents('php://input'), true);
      $vid    = trim((string)($data['vendor_id'] ?? ''));
      $newPin = trim((string)($data['new_pin']   ?? ''));

      if ($vid === '' || $newPin === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'vendor_id y new_pin requeridos']);
        exit;
      }

      if (mb_strlen($newPin) < 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'PIN debe tener al menos 6 caracteres']);
        exit;
      }

      $hash = password_hash($newPin, PASSWORD_DEFAULT);
      $stmt = $pdo->prepare("UPDATE sales_vendors SET pin_hash = ? WHERE vendor_id = ?");
      $stmt->execute([$hash, $vid]);

      if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Vendedor no encontrado']);
        exit;
      }

      echo json_encode(['ok' => true, 'message' => 'PIN actualizado'], JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // TOGGLE — activar/desactivar (solo admin)
    // POST { vendor_id }
    // ══════════════════════════════════
    case 'toggle':
      requireAdmin();
      requirePost();

      $data = json_decode(file_get_contents('php://input'), true);
      $vid  = trim((string)($data['vendor_id'] ?? ''));

      if ($vid === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'vendor_id requerido']);
        exit;
      }

      // No permitir desactivar al propio admin
      if ($vid === ($_SESSION['admin_vendor_id'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'No puedes desactivarte a ti mismo']);
        exit;
      }

      $stmt = $pdo->prepare("UPDATE sales_vendors SET active = NOT active WHERE vendor_id = ?");
      $stmt->execute([$vid]);

      if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Vendedor no encontrado']);
        exit;
      }

      // Obtener nuevo estado
      $st = $pdo->prepare("SELECT active FROM sales_vendors WHERE vendor_id = ?");
      $st->execute([$vid]);
      $newActive = (bool)$st->fetchColumn();

      echo json_encode(['ok' => true, 'vendor_id' => $vid, 'active' => $newActive], JSON_UNESCAPED_UNICODE);
      break;

    // ══════════════════════════════════
    // DELETE — eliminar vendedor (solo admin)
    // POST { vendor_id }
    // ══════════════════════════════════
    case 'delete':
      requireAdmin();
      requirePost();

      $data = json_decode(file_get_contents('php://input'), true);
      $vid  = trim((string)($data['vendor_id'] ?? ''));

      if ($vid === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'vendor_id requerido']);
        exit;
      }

      // No permitir eliminar al propio admin
      if ($vid === ($_SESSION['admin_vendor_id'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'No puedes eliminarte a ti mismo']);
        exit;
      }

      $stmt = $pdo->prepare("DELETE FROM sales_vendors WHERE vendor_id = ?");
      $stmt->execute([$vid]);

      if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Vendedor no encontrado']);
        exit;
      }

      echo json_encode(['ok' => true, 'message' => 'Vendedor eliminado'], JSON_UNESCAPED_UNICODE);
      break;

    default:
      http_response_code(400);
      echo json_encode(['ok' => false, 'error' => 'Acción no válida']);
  }

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'Error del servidor']);
}

// ── Rate limiting de login (por IP) ──
// Mismo mecanismo de archivos que chat.php, pero contando solo intentos
// fallidos: un login exitoso limpia el contador.
// Las constantes se declaran arriba del try: const no se hoistea.

function loginRateFile(string $ip): string {
  $dir = sys_get_temp_dir() . '/mirmibug_login_rate';
  if (!is_dir($dir)) {
    @mkdir($dir, 0700, true);
  }
  return $dir . '/' . md5($ip) . '.json';
}

function countLoginFailures(string $ip): int {
  $file = loginRateFile($ip);
  if (!file_exists($file)) return 0;
  $hits = json_decode((string)file_get_contents($file), true) ?: [];
  $now  = time();
  $hits = array_filter($hits, static fn($t) => is_int($t) && $t > $now - LOGIN_FAIL_WINDOW);
  return count($hits);
}

function recordLoginFailure(string $ip): void {
  $file = loginRateFile($ip);
  $hits = [];
  if (file_exists($file)) {
    $hits = json_decode((string)file_get_contents($file), true) ?: [];
  }
  $now  = time();
  $hits = array_filter($hits, static fn($t) => is_int($t) && $t > $now - LOGIN_FAIL_WINDOW);
  $hits[] = $now;
  @file_put_contents($file, json_encode(array_values($hits)), LOCK_EX);
}

function clearLoginFailures(string $ip): void {
  @unlink(loginRateFile($ip));
}

// ── Helpers ──

function requireAdmin(): void {
  global $pdo;
  $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
  if ($token === '') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
  }

  // DB-based validation (stateless), honrando la expiración del token.
  try {
    if (columnExists($pdo, 'sales_vendors', 'admin_token')) {
      $hasExp = columnExists($pdo, 'sales_vendors', 'token_expires_at');
      $sql = 'SELECT id' . ($hasExp ? ', token_expires_at' : '') .
             " FROM sales_vendors WHERE admin_token = ? AND role = 'admin' AND active = 1";
      $stmt = $pdo->prepare($sql);
      $stmt->execute([$token]);
      $row = $stmt->fetch(PDO::FETCH_ASSOC);
      if ($row) {
        if ($hasExp && tokenExpired($row['token_expires_at'] ?? null)) {
          http_response_code(401);
          echo json_encode(['ok' => false, 'error' => 'Sesión expirada']);
          exit;
        }
        return; // authorized
      }
    }
  } catch (Throwable $ignore) {}

  // Fallback: session-based validation (legacy)
  if (!isset($_SESSION['admin_token']) || $token !== $_SESSION['admin_token']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
  }
}

function requirePost(): void {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
  }
}

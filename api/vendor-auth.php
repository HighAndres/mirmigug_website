<?php
declare(strict_types=1);

// Helpers de autenticación de vendedores, compartidos por los endpoints del
// cotizador de ventas. Solo define funciones: no produce salida al invocarse.

if (!function_exists('columnExists')) {
  /**
   * ¿Existe la columna? Cacheado por request. Permite añadir columnas nuevas
   * (p.ej. token_expires_at) sin romper una DB donde la migración aún no corrió.
   */
  function columnExists(PDO $pdo, string $table, string $col): bool {
    static $cache = [];
    $key = "$table.$col";
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
      $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
      $stmt->execute([$col]);
      return $cache[$key] = $stmt->rowCount() > 0;
    } catch (Throwable $e) {
      return $cache[$key] = false;
    }
  }

  /** True si el timestamp (string de DB o null) ya venció. Null = no expira. */
  function tokenExpired($expiresAt): bool {
    return $expiresAt !== null && $expiresAt !== '' && strtotime((string)$expiresAt) < time();
  }
}

if (!function_exists('requireVendor')) {

  /**
   * Valida el token de vendedor contra la DB (stateless), honrando la
   * expiración si la columna token_expires_at existe.
   * Devuelve vendor_id si es válido; corta con 403/401 si no.
   */
  function requireVendor(): string {
    global $pdo;
    $token = $_SERVER['HTTP_X_VENDOR_TOKEN'] ?? '';
    if ($token === '') {
      http_response_code(403);
      echo json_encode(['ok' => false, 'error' => 'No autorizado — inicia sesión de nuevo']);
      exit;
    }

    try {
      if (columnExists($pdo, 'sales_vendors', 'vendor_token')) {
        $hasExp = columnExists($pdo, 'sales_vendors', 'token_expires_at');
        $sql = 'SELECT vendor_id' . ($hasExp ? ', token_expires_at' : '') .
               ' FROM sales_vendors WHERE vendor_token = ? AND active = 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
          if ($hasExp && tokenExpired($row['token_expires_at'] ?? null)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Sesión expirada — inicia sesión de nuevo']);
            exit;
          }
          return (string)$row['vendor_id'];
        }
      }
    } catch (Throwable $ignore) {}

    // Fallback legacy: validación por sesión
    if (!isset($_SESSION['vendor_token']) || $token !== $_SESSION['vendor_token']) {
      http_response_code(403);
      echo json_encode(['ok' => false, 'error' => 'No autorizado — inicia sesión de nuevo']);
      exit;
    }
    return (string)($_SESSION['vendor_id'] ?? '');
  }

  /**
   * Indica si la request trae un token de admin válido (y no expirado).
   * Consulta la DB primero, luego cae a sesión.
   */
  function isAdminSession(): bool {
    global $pdo;
    $adminToken = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if ($adminToken === '') return false;

    try {
      if (columnExists($pdo, 'sales_vendors', 'admin_token')) {
        $hasExp = columnExists($pdo, 'sales_vendors', 'token_expires_at');
        $sql = 'SELECT id' . ($hasExp ? ', token_expires_at' : '') .
               " FROM sales_vendors WHERE admin_token = ? AND role = 'admin' AND active = 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$adminToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !($hasExp && tokenExpired($row['token_expires_at'] ?? null))) return true;
      }
    } catch (Throwable $ignore) {}

    return isset($_SESSION['admin_token']) && $adminToken === $_SESSION['admin_token'];
  }
}

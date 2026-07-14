<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── CORS ──
$allowed_origins = ['https://mirmibug.com'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (preg_match('#^https?://localhost(:\d+)?$#', $origin)) {
  $allowed_origins[] = $origin;
}
if (in_array($origin, $allowed_origins, true)) {
  header("Access-Control-Allow-Origin: $origin");
  header('Access-Control-Allow-Methods: POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type, X-Vendor-Token, X-Admin-Token');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/vendor-auth.php';
@session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
  exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data) || (empty($data['items']) && empty($data['equipment']))) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'Invalid data']);
  exit;
}

/**
 * Reconstruye la cotización desde cero con una whitelist de campos y tipos.
 * Nada que venga del cliente llega a quote_json sin pasar por acá: es lo que
 * impide que un payload hostil se persista y luego se renderice en propuesta.php.
 */
function sanitizeQuote(array $in, string $vendedorId): array {
  $str = static fn($v, int $max): string => mb_substr(trim((string)(is_scalar($v) ? $v : '')), 0, $max);
  $num = static fn($v): float => is_numeric($v) ? (float)$v : 0.0;
  $int = static fn($v): int => is_numeric($v) ? (int)$v : 0;

  $out = [
    'empresa'          => $str($in['empresa']          ?? '', 120),
    'contacto'         => $str($in['contacto']         ?? '', 120),
    'email'            => $str($in['email']            ?? '', 180),
    'rfc_cliente'      => $str($in['rfc_cliente']      ?? '', 30),
    'vendedor'         => $str($in['vendedor']         ?? '', 60),
    'vendedor_id'      => $vendedorId,
    'notas'            => $str($in['notas']            ?? '', 500),
    'condiciones_pago' => $str($in['condiciones_pago'] ?? '', 60),
    'vigencia_dias'    => max(1, min(120, $int($in['vigencia_dias'] ?? 30))),
    'descuento_pct'    => max(0.0, min(100.0, $num($in['descuento_pct'] ?? 0))),
    'fecha'            => $str($in['fecha'] ?? '', 10),
    'raw_mensual'      => $num($in['raw_mensual']   ?? 0),
    'raw_unico'        => $num($in['raw_unico']     ?? 0),
    'total_mensual'    => $num($in['total_mensual'] ?? 0),
    'total_unico'      => $num($in['total_unico']   ?? 0),
    'total'            => $num($in['total']         ?? 0),
    'items'            => [],
    'equipment'        => [],
  ];

  $items = is_array($in['items'] ?? null) ? $in['items'] : [];
  foreach (array_slice($items, 0, 50) as $item) {
    if (!is_array($item)) continue;
    $mode = (string)($item['mode'] ?? 'mensual');
    if (!in_array($mode, ['mensual', 'hora', 'proyecto'], true)) $mode = 'mensual';

    $row = [
      'id'    => $str($item['id']   ?? '', 40),
      'name'  => $str($item['name'] ?? '', 80),
      'icon'  => $str($item['icon'] ?? '', 8),
      'sub'   => $str($item['sub']  ?? '', 80),
      'desc'  => $str($item['desc'] ?? '', 400),
      'mode'  => $mode,
      'total' => $num($item['total'] ?? 0),
    ];

    if ($mode === 'mensual') {
      $row['base']     = $num($item['base']     ?? 0);
      $row['qty']      = $int($item['qty']      ?? 0);
      $row['varUnit']  = $str($item['varUnit']  ?? '', 30);
      $row['varRate']  = $num($item['varRate']  ?? 0);
      $row['variable'] = $num($item['variable'] ?? 0);
    } elseif ($mode === 'hora') {
      $row['hours']      = $num($item['hours']      ?? 0);
      $row['hourlyRate'] = $num($item['hourlyRate'] ?? 0);
    }

    $out['items'][] = $row;
  }

  $equipment = is_array($in['equipment'] ?? null) ? $in['equipment'] : [];
  foreach (array_slice($equipment, 0, 50) as $eq) {
    if (!is_array($eq)) continue;
    $out['equipment'][] = [
      'catalogId'  => $str($eq['catalogId'] ?? '', 40),
      'name'       => $str($eq['name']      ?? '', 80),
      'qty'        => $int($eq['qty']       ?? 0),
      'unitPrice'  => $num($eq['unitPrice'] ?? 0),
      'lineTotal'  => $num($eq['lineTotal'] ?? 0),
    ];
  }

  return $out;
}

try {
  $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

  // ── Auth: el vendedor sale del token, NUNCA del body ──
  $vendedor_id = requireVendor();
  if (!preg_match('/^V\d{3}$/', $vendedor_id)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Vendedor no válido']);
    exit;
  }

  // ── Edición: si viene un token válido de una cotización propia, se
  //    actualiza en su lugar (mismo folio y mismo enlace) en vez de crear una
  //    nueva. Así el link que ya tiene el cliente refleja los cambios. ──
  $editToken = trim((string)($data['token'] ?? ''));
  if ($editToken !== '' && strlen($editToken) === 16 && ctype_xdigit($editToken)) {
    $sel = $pdo->prepare("SELECT vendedor_id, folio FROM sales_quotes WHERE token = ?");
    $sel->execute([$editToken]);
    $existing = $sel->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
      http_response_code(404);
      echo json_encode(['ok' => false, 'error' => 'Cotización no encontrada']);
      exit;
    }
    // Solo el dueño de la cotización o un admin pueden editarla.
    if ((string)$existing['vendedor_id'] !== $vendedor_id && !isAdminSession()) {
      http_response_code(403);
      echo json_encode(['ok' => false, 'error' => 'No puedes editar esta cotización']);
      exit;
    }

    // Se preserva la atribución original (vendedor y folio); se re-emite la fecha.
    $ownerId  = (string)$existing['vendedor_id'];
    $quote    = sanitizeQuote($data, $ownerId);
    $vigencia = $quote['vigencia_dias'];

    $upd = $pdo->prepare("
      UPDATE sales_quotes SET
        cliente_empresa = :empresa, cliente_contacto = :contacto, cliente_email = :email,
        quote_json = :json, total_mensual = :total, notas = :notas,
        rfc_cliente = :rfc_cliente, condiciones_pago = :condiciones_pago,
        vigencia_dias = :vigencia_dias, descuento_pct = :descuento_pct,
        created_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL :vigencia DAY)
      WHERE token = :token
    ");
    $upd->execute([
      ':empresa'          => $quote['empresa'],
      ':contacto'         => $quote['contacto'],
      ':email'            => $quote['email'],
      ':json'             => json_encode($quote, JSON_UNESCAPED_UNICODE),
      ':total'            => $quote['total_mensual'],
      ':notas'            => $quote['notas'],
      ':rfc_cliente'      => $quote['rfc_cliente'],
      ':condiciones_pago' => $quote['condiciones_pago'],
      ':vigencia_dias'    => $vigencia,
      ':descuento_pct'    => $quote['descuento_pct'],
      ':vigencia'         => $vigencia,
      ':token'            => $editToken,
    ]);

    try {
      $u2 = $pdo->prepare("UPDATE sales_quotes SET total_unico = ? WHERE token = ?");
      $u2->execute([$quote['total_unico'] > 0 ? $quote['total_unico'] : null, $editToken]);
    } catch (Throwable $ignore) {}

    echo json_encode(['ok' => true, 'token' => $editToken, 'folio' => $existing['folio'], 'updated' => true], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $quote    = sanitizeQuote($data, $vendedor_id);
  $vigencia = $quote['vigencia_dias'];

  // Token único de 16 caracteres hexadecimales
  do {
    $token = bin2hex(random_bytes(8));
    $chk   = $pdo->prepare('SELECT id FROM sales_quotes WHERE token = ?');
    $chk->execute([$token]);
  } while ($chk->fetch());

  $pdo->beginTransaction();

  // Último folio de este vendedor, con lock
  $seqStmt = $pdo->prepare("
    SELECT folio FROM sales_quotes
    WHERE vendedor_id = ?
    ORDER BY id DESC
    LIMIT 1
    FOR UPDATE
  ");
  $seqStmt->execute([$vendedor_id]);
  $lastFolio = $seqStmt->fetchColumn();

  $nextSeq = ($lastFolio && preg_match('/(\d+)$/', (string)$lastFolio, $m))
    ? intval($m[1]) + 1
    : 1;

  $folio = 'MB-' . $vendedor_id . '-' . str_pad((string)$nextSeq, 4, '0', STR_PAD_LEFT);

  $stmt = $pdo->prepare("
    INSERT INTO sales_quotes
      (token, folio, cliente_empresa, cliente_contacto, cliente_email,
       vendedor, vendedor_id, quote_json, total_mensual, notas,
       rfc_cliente, condiciones_pago, vigencia_dias, descuento_pct,
       expires_at)
    VALUES
      (:token, :folio, :empresa, :contacto, :email,
       :vendedor, :vendedor_id, :json, :total, :notas,
       :rfc_cliente, :condiciones_pago, :vigencia_dias, :descuento_pct,
       DATE_ADD(NOW(), INTERVAL :vigencia DAY))
  ");

  $stmt->execute([
    ':token'            => $token,
    ':folio'            => $folio,
    ':empresa'          => $quote['empresa'],
    ':contacto'         => $quote['contacto'],
    ':email'            => $quote['email'],
    ':vendedor'         => $quote['vendedor'],
    ':vendedor_id'      => $vendedor_id,
    ':json'             => json_encode($quote, JSON_UNESCAPED_UNICODE),
    ':total'            => $quote['total_mensual'],
    ':notas'            => $quote['notas'],
    ':rfc_cliente'      => $quote['rfc_cliente'],
    ':condiciones_pago' => $quote['condiciones_pago'],
    ':vigencia_dias'    => $vigencia,
    ':descuento_pct'    => $quote['descuento_pct'],
    ':vigencia'         => $vigencia,
  ]);

  $pdo->commit();

  // Guardar total_unico si la columna existe (migración opcional)
  if ($quote['total_unico'] > 0) {
    try {
      $upd = $pdo->prepare("UPDATE sales_quotes SET total_unico = ? WHERE token = ?");
      $upd->execute([$quote['total_unico'], $token]);
    } catch (Throwable $ignore) {}
  }

  echo json_encode(['ok' => true, 'token' => $token, 'folio' => $folio], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
  if (isset($pdo) && $pdo->inTransaction()) {
    $pdo->rollBack();
  }
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'DB error']);
}

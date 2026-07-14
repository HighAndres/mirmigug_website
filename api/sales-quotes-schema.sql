-- =============================================
-- Tabla: contact_leads
-- Contactos del formulario web
-- Ejecutar en: andres63_mirmibug_web
-- =============================================

CREATE TABLE IF NOT EXISTS contact_leads (
  id            INT UNSIGNED   AUTO_INCREMENT PRIMARY KEY,
  nombre        VARCHAR(120)   NOT NULL,
  email         VARCHAR(180)   NOT NULL,
  telefono      VARCHAR(30)    DEFAULT NULL,
  empresa       VARCHAR(120)   DEFAULT NULL,
  mensaje       TEXT           NOT NULL,
  origen        VARCHAR(255)   DEFAULT NULL,
  ip            VARCHAR(45)    DEFAULT NULL,
  user_agent    VARCHAR(255)   DEFAULT NULL,
  consentimiento TINYINT(1)    DEFAULT 0,
  created_at    DATETIME       DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_email    (email),
  INDEX idx_created  (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- Tabla: sales_quotes
-- Propuestas guardadas del Cotizador de Ventas
-- Mirmibug IT Solutions
-- Ejecutar en: andres63_mirmibug_web
-- =============================================

CREATE TABLE IF NOT EXISTS sales_quotes (
  id               INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
  token            VARCHAR(16)     NOT NULL UNIQUE COMMENT 'Token URL de 16 chars hex',
  folio            VARCHAR(20)     DEFAULT NULL UNIQUE COMMENT 'Folio: MB-V001-0001',
  cliente_empresa  VARCHAR(120),
  cliente_contacto VARCHAR(120),
  cliente_email    VARCHAR(180),
  vendedor         VARCHAR(60),
  vendedor_id      VARCHAR(10)     DEFAULT NULL COMMENT 'ID vendedor: V001, V002...',
  quote_json       TEXT            NOT NULL COMMENT 'JSON completo de la propuesta',
  total_mensual    DECIMAL(12,2)   DEFAULT 0,
  total_unico      DECIMAL(12,2)   DEFAULT NULL COMMENT 'Total cargos únicos (hora, proyecto, equipos)',
  notas            VARCHAR(500),
  created_at       DATETIME        DEFAULT CURRENT_TIMESTAMP,
  expires_at       DATETIME        COMMENT 'NULL = no expira',
  INDEX idx_token  (token),
  INDEX idx_folio  (folio),
  INDEX idx_vendedor_id (vendedor_id),
  INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- Migración: agregar folio y vendedor_id
-- Ejecutar si la tabla ya existe
-- =============================================
-- ALTER TABLE sales_quotes
--   ADD COLUMN folio VARCHAR(20) DEFAULT NULL UNIQUE AFTER token,
--   ADD COLUMN vendedor_id VARCHAR(10) DEFAULT NULL AFTER vendedor,
--   ADD INDEX idx_vendedor_id (vendedor_id);

-- =============================================
-- Migración: agregar total_unico
-- Ejecutar si la tabla ya existe
-- =============================================
-- ALTER TABLE sales_quotes
--   ADD COLUMN total_unico DECIMAL(12,2) DEFAULT NULL AFTER total_mensual;

-- =============================================
-- Migración: nuevos campos de cotización (v2)
-- Ejecutar si la tabla ya existe
-- =============================================
-- ALTER TABLE sales_quotes
--   ADD COLUMN rfc_cliente      VARCHAR(30)  DEFAULT NULL AFTER cliente_email,
--   ADD COLUMN condiciones_pago VARCHAR(60)  DEFAULT NULL AFTER notas,
--   ADD COLUMN vigencia_dias    TINYINT      DEFAULT 30   AFTER condiciones_pago,
--   ADD COLUMN descuento_pct    DECIMAL(5,2) DEFAULT 0    AFTER vigencia_dias;

-- =============================================
-- Tabla: company_config
-- Configuración de empresa y precios (admin)
-- =============================================
CREATE TABLE IF NOT EXISTS company_config (
  cfg_key    VARCHAR(80)  NOT NULL PRIMARY KEY,
  cfg_value  TEXT,
  updated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- Seed inicial de configuración de empresa
-- Personalizar estos valores en el panel admin
-- =============================================
-- INSERT IGNORE INTO company_config (cfg_key, cfg_value) VALUES
--   ('rfc',          'MIS-XXXXXX'),
--   ('address',      'Ciudad de México, CDMX'),
--   ('phone',        '+52 55 0000-0000'),
--   ('clabe',        '000000000000000000'),
--   ('bank',         'BBVA'),
--   ('bank_titular', 'Mirmibug IT Solutions'),
--   ('terms',        'Precios en MXN sin IVA. IVA aplicable 16%. Contrato mensual sin permanencia mínima. Pago mensual adelantado.'),
--   ('max_discount', '20');

-- =============================================
-- Tabla: sales_vendors
-- Vendedores del cotizador con autenticación server-side
-- =============================================

CREATE TABLE IF NOT EXISTS sales_vendors (
  id           INT UNSIGNED   AUTO_INCREMENT PRIMARY KEY,
  vendor_id    VARCHAR(10)    NOT NULL UNIQUE COMMENT 'V001, V002...',
  name         VARCHAR(60)    NOT NULL,
  pin_hash     VARCHAR(255)   NOT NULL COMMENT 'password_hash()',
  role         ENUM('vendor','admin') DEFAULT 'vendor',
  active       TINYINT(1)     DEFAULT 1,
  created_at   TIMESTAMP      DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_vendor_id (vendor_id),
  INDEX idx_active    (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- Migración: tokens stateless para vendedores (auth sin sesión PHP)
-- Ejecutar si la tabla ya existe
-- =============================================
-- ALTER TABLE sales_vendors
--   ADD COLUMN vendor_token VARCHAR(64) DEFAULT NULL COMMENT 'Token activo del vendedor',
--   ADD COLUMN admin_token  VARCHAR(64) DEFAULT NULL COMMENT 'Token activo de admin (solo role=admin)',
--   ADD INDEX idx_vendor_token (vendor_token),
--   ADD INDEX idx_admin_token  (admin_token);

-- =============================================
-- Migración: vencimiento de token de sesión (login renueva, logout revoca)
-- Ejecutar si la tabla ya existe. El código degrada solo si esta columna
-- falta, pero sin ella los tokens no expiran.
-- =============================================
-- ALTER TABLE sales_vendors
--   ADD COLUMN token_expires_at DATETIME DEFAULT NULL COMMENT 'NULL = sin sesión activa / no expira';

-- =============================================
-- Seed: vendedor inicial (Andres como admin)
-- El hash se genera al ejecutar api/vendors.php?action=setup
-- desde el navegador UNA sola vez.
-- =============================================
-- INSERT INTO sales_vendors (vendor_id, name, pin_hash, role)
-- VALUES ('V001', 'Andres', '<hash_generado>', 'admin');

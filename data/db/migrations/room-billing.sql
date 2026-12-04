CREATE TABLE IF NOT EXISTS bs_billing_cancellations (
  cid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bid INT UNSIGNED NOT NULL, rid INT UNSIGNED NOT NULL, uid INT UNSIGNED NOT NULL,
  sid INT UNSIGNED NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL,
  cancelled_at DATETIME NOT NULL, fee_percent SMALLINT UNSIGNED NOT NULL,
  original_lines LONGTEXT NOT NULL,
  UNIQUE KEY cancellation_slice (rid, starts_at, ends_at),
  KEY cancellation_month (starts_at), KEY cancellation_booking (bid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bs_invoices (
  iid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uid INT UNSIGNED NOT NULL, period DATE NOT NULL, issued_at DATETIME NOT NULL,
  currency CHAR(3) NOT NULL, net_cents BIGINT NOT NULL, tax_cents BIGINT NOT NULL,
  total_cents BIGINT NOT NULL, snapshot LONGTEXT NOT NULL,
  sent_at DATETIME NULL,
  UNIQUE KEY invoice_period_user (period, uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bs_invoice_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  iid BIGINT UNSIGNED NOT NULL, description VARCHAR(512) NOT NULL,
  service_date DATE NOT NULL, net_cents BIGINT NOT NULL, tax_cents BIGINT NOT NULL,
  total_cents BIGINT NOT NULL, vat_rate INT UNSIGNED NOT NULL,
  source_key VARCHAR(128) NOT NULL,
  UNIQUE KEY invoice_source (source_key),
  KEY invoice_items (iid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bs_invoice_payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  iid BIGINT UNSIGNED NOT NULL, paid_at DATETIME NOT NULL, amount_cents BIGINT UNSIGNED NOT NULL,
  reference VARCHAR(255) NOT NULL DEFAULT '',
  KEY invoice_payments (iid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

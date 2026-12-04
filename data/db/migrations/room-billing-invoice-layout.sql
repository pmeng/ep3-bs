ALTER TABLE bs_invoices ADD COLUMN invoice_number VARCHAR(80) DEFAULT NULL AFTER iid;
UPDATE bs_invoices SET invoice_number=CONCAT('R-', YEAR(issued_at), '-', IF(CHAR_LENGTH(CAST(iid AS CHAR))>=6, CAST(iid AS CHAR), LPAD(iid,6,'0'))) WHERE invoice_number IS NULL;
ALTER TABLE bs_invoices MODIFY invoice_number VARCHAR(80) NOT NULL, ADD UNIQUE KEY invoice_number_unique (invoice_number);
CREATE TABLE IF NOT EXISTS bs_invoice_sequences (
  prefix VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  invoice_year SMALLINT UNSIGNED NOT NULL,
  last_number BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (prefix, invoice_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bs_invoice_settings (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  prefix VARCHAR(32) NOT NULL DEFAULT 'TH-',
  year_digits TINYINT UNSIGNED NOT NULL DEFAULT 2,
  sequence_digits TINYINT UNSIGNED NOT NULL DEFAULT 3,
  logo MEDIUMBLOB DEFAULT NULL,
  auto_send TINYINT(1) NOT NULL DEFAULT 0,
  copy_email VARCHAR(254) NOT NULL DEFAULT '',
  copy_mode VARCHAR(3) NOT NULL DEFAULT 'bcc'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

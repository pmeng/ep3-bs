ALTER TABLE bs_bookings_bills
  ADD COLUMN service_start DATETIME DEFAULT NULL AFTER description,
  ADD COLUMN service_end DATETIME DEFAULT NULL AFTER service_start;

ALTER TABLE users
  ADD COLUMN permissions JSON NULL AFTER discount_limit_percent;

CREATE TABLE IF NOT EXISTS attendance_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  clock_in DATETIME NULL,
  clock_out DATETIME NULL,
  status ENUM('present','late','absent','approved_leave') NOT NULL DEFAULT 'present',
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_attendance_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_attendance_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  UNIQUE KEY uq_attendance_user_date (user_id, work_date),
  INDEX idx_attendance_branch_date (branch_id, work_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_shifts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  shift_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  notes VARCHAR(255) NULL,
  status ENUM('scheduled','completed','cancelled') NOT NULL DEFAULT 'scheduled',
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_shifts_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_shifts_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_shifts_creator FOREIGN KEY (created_by) REFERENCES users(id),
  UNIQUE KEY uq_shift_user_date (user_id, shift_date),
  INDEX idx_shifts_date (branch_id, shift_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS leave_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_leave_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_leave_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_leave_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_leave_status_date (status, start_date, end_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_counts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  branch_id BIGINT UNSIGNED NOT NULL,
  counted_by BIGINT UNSIGNED NOT NULL,
  status ENUM('draft','submitted','approved','cancelled') NOT NULL DEFAULT 'submitted',
  notes VARCHAR(500) NULL,
  approved_by BIGINT UNSIGNED NULL,
  approved_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_counts_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_counts_counter FOREIGN KEY (counted_by) REFERENCES users(id),
  CONSTRAINT fk_counts_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_counts_branch_date (branch_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_count_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stock_count_id BIGINT UNSIGNED NOT NULL,
  variant_id BIGINT UNSIGNED NOT NULL,
  system_quantity INT UNSIGNED NOT NULL,
  counted_quantity INT UNSIGNED NOT NULL,
  variance INT NOT NULL,
  reason VARCHAR(255) NULL,
  CONSTRAINT fk_count_items_count FOREIGN KEY (stock_count_id) REFERENCES stock_counts(id) ON DELETE CASCADE,
  CONSTRAINT fk_count_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id),
  UNIQUE KEY uq_count_variant (stock_count_id, variant_id)
) ENGINE=InnoDB;

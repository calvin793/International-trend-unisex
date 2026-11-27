ALTER TABLE attendance_records
  ADD COLUMN reopen_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER clock_out,
  ADD COLUMN last_reopened_at DATETIME NULL AFTER reopen_count,
  ADD COLUMN last_reopened_by BIGINT UNSIGNED NULL AFTER last_reopened_at;

CREATE TABLE IF NOT EXISTS attendance_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attendance_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  event_type ENUM('clock_in','clock_out','reopened') NOT NULL,
  event_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recorded_by BIGINT UNSIGNED NOT NULL,
  CONSTRAINT fk_attendance_events_record FOREIGN KEY (attendance_id) REFERENCES attendance_records(id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_events_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_attendance_events_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_attendance_events_recorder FOREIGN KEY (recorded_by) REFERENCES users(id),
  INDEX idx_attendance_events_user_date (user_id, event_at)
) ENGINE=InnoDB;

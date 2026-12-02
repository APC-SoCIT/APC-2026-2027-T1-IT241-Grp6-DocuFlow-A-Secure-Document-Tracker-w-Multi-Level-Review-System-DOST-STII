-- DocuFlow ERD V3 MySQL script (Dec 2, 2026). Matches "DocuFlow ERD Business Rules V3" (65 rules, 29 relationships).
-- Column list accepted "for now" by Leo. Not yet tested. MySQL 8.0.16 or newer.
-- Dec 2: ai_feedback.status changed to the Rule 57 list accepted by Leo ('Generated','AI off','AI unavailable','Type not selected','No readable file').

CREATE DATABASE IF NOT EXISTS docuflow CHARACTER SET utf8mb4;
USE docuflow;

CREATE TABLE roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id BIGINT UNSIGNED NOT NULL,
  email VARCHAR(255) NOT NULL UNIQUE,
  full_name VARCHAR(150) NOT NULL,
  profile_photo_url VARCHAR(2048) NULL,
  status ENUM('Active','Disabled') NOT NULL DEFAULT 'Active',
  super_admin_type ENUM('Primary','Backup') NULL,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (role_id) REFERENCES roles(id) -- R1
);

CREATE TABLE document_types (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL UNIQUE,
  reference_code VARCHAR(20) NOT NULL UNIQUE,
  ai_feedback_enabled BOOLEAN NOT NULL
);

CREATE TABLE documents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  submitter_id BIGINT UNSIGNED NOT NULL,
  first_reviewer_id BIGINT UNSIGNED NOT NULL,
  document_type_id BIGINT UNSIGNED NOT NULL,
  reference_number VARCHAR(30) NOT NULL UNIQUE,
  other_type_name VARCHAR(100) NULL,
  description TEXT NULL,
  first_review_level TINYINT UNSIGNED NOT NULL CHECK (first_review_level BETWEEN 1 AND 3),
  status ENUM('Pending Level 1 Review','Pending Level 2 Review','Pending Level 3 Review',
    'Returned to Source','Cancelled by Source','Approved - Complete') NOT NULL,
  date_submitted DATETIME NOT NULL,
  is_overdue BOOLEAN NOT NULL DEFAULT FALSE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (submitter_id) REFERENCES users(id), -- R2
  FOREIGN KEY (first_reviewer_id) REFERENCES users(id), -- R3
  FOREIGN KEY (document_type_id) REFERENCES document_types(id) -- R4
);

CREATE TABLE reference_counters (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_type_id BIGINT UNSIGNED NOT NULL,
  `year` YEAR NOT NULL,
  last_number INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE (document_type_id, `year`),
  FOREIGN KEY (document_type_id) REFERENCES document_types(id) -- R5
);

CREATE TABLE document_versions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id BIGINT UNSIGNED NOT NULL,
  version_number SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  attempt_number SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  change_note TEXT NULL,
  unchanged_warning BOOLEAN NOT NULL DEFAULT FALSE,
  submitted_at DATETIME NOT NULL,
  replaced_at DATETIME NULL,
  UNIQUE (document_id, version_number, attempt_number),
  FOREIGN KEY (document_id) REFERENCES documents(id) -- R6
);

CREATE TABLE attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_version_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('Link','File') NOT NULL,
  link_url VARCHAR(2048) NULL,
  file_path VARCHAR(500) NULL,
  file_name VARCHAR(255) NULL,
  mime_type VARCHAR(150) NULL,
  size_bytes INT UNSIGNED NULL,
  content_hash CHAR(64) NULL,
  check_result ENUM('Checked','Not shared','Unreadable','Google unreachable') NOT NULL,
  duplicate_reference VARCHAR(30) NULL,
  FOREIGN KEY (document_version_id) REFERENCES document_versions(id) -- R7
);

CREATE TABLE review_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_version_id BIGINT UNSIGNED NOT NULL,
  reviewer_id BIGINT UNSIGNED NOT NULL,
  covered_reviewer_id BIGINT UNSIGNED NULL,
  review_level TINYINT UNSIGNED NOT NULL CHECK (review_level BETWEEN 1 AND 3),
  assigned_at DATETIME NOT NULL,
  opened_at DATETIME NULL,
  ended_at DATETIME NULL,
  end_reason ENUM('Decided','Role changed','Account disabled','New Division Chief',
    'OIC started','OIC ended','Returned by system','Cancelled') NULL,
  tat_working_days SMALLINT UNSIGNED NULL,
  FOREIGN KEY (document_version_id) REFERENCES document_versions(id), -- R8
  FOREIGN KEY (reviewer_id) REFERENCES users(id), -- R9
  FOREIGN KEY (covered_reviewer_id) REFERENCES users(id) -- R10
);

CREATE TABLE reviews (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  review_assignment_id BIGINT UNSIGNED NOT NULL UNIQUE,
  decision ENUM('Forwarded','Endorsed','Approved','Returned') NOT NULL,
  official_remarks TEXT NOT NULL,
  marked_for_ai BOOLEAN NOT NULL DEFAULT FALSE,
  decided_at DATETIME NOT NULL,
  FOREIGN KEY (review_assignment_id) REFERENCES review_assignments(id) -- R11
);

CREATE TABLE oic_periods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  absent_reviewer_id BIGINT UNSIGNED NOT NULL,
  oic_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NULL,
  FOREIGN KEY (absent_reviewer_id) REFERENCES users(id), -- R12
  FOREIGN KEY (oic_id) REFERENCES users(id) -- R13
);

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiver_id BIGINT UNSIGNED NOT NULL,
  document_id BIGINT UNSIGNED NULL,
  type ENUM('New assignment','Progress','Approved','Returned','Return notice',
    'Changes completed','Overdue','Moved','Returned by system','Role changed',
    'Account disabled','Account reactivated') NOT NULL,
  message TEXT NOT NULL,
  channel ENUM('Both','In-system only','Email only') NOT NULL,
  email_status ENUM('Not needed','Pending','Sent','Failed') NOT NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (receiver_id) REFERENCES users(id), -- R14
  FOREIGN KEY (document_id) REFERENCES documents(id) -- R15
);

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT UNSIGNED NULL,
  target_user_id BIGINT UNSIGNED NULL,
  document_id BIGINT UNSIGNED NULL,
  actor_role_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  old_values JSON NULL,
  new_values JSON NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (actor_id) REFERENCES users(id), -- R16
  FOREIGN KEY (target_user_id) REFERENCES users(id), -- R17
  FOREIGN KEY (document_id) REFERENCES documents(id), -- R18
  FOREIGN KEY (actor_role_id) REFERENCES roles(id) -- R19
);

CREATE TABLE ai_feedback (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_version_id BIGINT UNSIGNED NOT NULL,
  review_level TINYINT UNSIGNED NOT NULL CHECK (review_level BETWEEN 1 AND 3),
  status ENUM('Generated','AI off','AI unavailable','Type not selected',
    'No readable file') NOT NULL,
  preliminary_remarks TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (document_version_id, review_level),
  FOREIGN KEY (document_version_id) REFERENCES document_versions(id) -- R20
);

CREATE TABLE ai_suggestions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ai_feedback_id BIGINT UNSIGNED NOT NULL,
  review_id BIGINT UNSIGNED NULL,
  suggestion_text TEXT NOT NULL,
  response ENUM('Accept','Modify','Disregard','Flag') NULL,
  modified_text TEXT NULL,
  FOREIGN KEY (ai_feedback_id) REFERENCES ai_feedback(id), -- R21
  FOREIGN KEY (review_id) REFERENCES reviews(id) -- R22
);

CREATE TABLE ai_knowledge (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_review_id BIGINT UNSIGNED NULL UNIQUE,
  source_suggestion_id BIGINT UNSIGNED NULL UNIQUE,
  document_type_id BIGINT UNSIGNED NOT NULL,
  decided_by_id BIGINT UNSIGNED NULL,
  review_level TINYINT UNSIGNED NOT NULL CHECK (review_level BETWEEN 1 AND 3),
  entry_type ENUM('Marked remark','Modified suggestion','Flagged suggestion') NOT NULL,
  knowledge_text TEXT NOT NULL,
  status ENUM('Pending','Active','Disabled','Rejected') NOT NULL DEFAULT 'Pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME NULL,
  CHECK ((source_review_id IS NULL) <> (source_suggestion_id IS NULL)),
  FOREIGN KEY (source_review_id) REFERENCES reviews(id), -- R23
  FOREIGN KEY (source_suggestion_id) REFERENCES ai_suggestions(id), -- R24
  FOREIGN KEY (document_type_id) REFERENCES document_types(id), -- R25
  FOREIGN KEY (decided_by_id) REFERENCES users(id) -- R26
);

CREATE TABLE ai_settings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  last_changed_by_id BIGINT UNSIGNED NULL UNIQUE,
  is_enabled BOOLEAN NOT NULL,
  updated_at DATETIME NULL,
  FOREIGN KEY (last_changed_by_id) REFERENCES users(id) -- R27
);

CREATE TABLE holidays (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  last_changed_by_id BIGINT UNSIGNED NULL,
  holiday_date DATE NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  type ENUM('Holiday','Special Non-Working Day','Work Suspension') NOT NULL,
  source ENUM('Preloaded','Added') NOT NULL,
  updated_at DATETIME NULL,
  FOREIGN KEY (last_changed_by_id) REFERENCES users(id) -- R28
);

CREATE TABLE working_day_settings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  changed_by_id BIGINT UNSIGNED NULL,
  effective_from DATE NOT NULL,
  monday BOOLEAN NOT NULL DEFAULT TRUE,
  tuesday BOOLEAN NOT NULL DEFAULT TRUE,
  wednesday BOOLEAN NOT NULL DEFAULT TRUE,
  thursday BOOLEAN NOT NULL DEFAULT TRUE,
  friday BOOLEAN NOT NULL DEFAULT FALSE,
  saturday BOOLEAN NOT NULL DEFAULT FALSE,
  sunday BOOLEAN NOT NULL DEFAULT FALSE,
  changed_at DATETIME NULL,
  FOREIGN KEY (changed_by_id) REFERENCES users(id) -- R29
);

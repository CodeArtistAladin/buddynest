-- BuddyNest MySQL Schema for InfinityFree (phpMyAdmin Import)

CREATE TABLE IF NOT EXISTS users (
  id VARCHAR(64) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  username VARCHAR(60) NOT NULL UNIQUE,
  avatar LONGTEXT NOT NULL,
  role ENUM('main_admin', 'admin', 'user') NOT NULL DEFAULT 'user',
  bio VARCHAR(300) NOT NULL DEFAULT '',
  password VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  token VARCHAR(128) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS events (
  id VARCHAR(64) PRIMARY KEY,
  title VARCHAR(160) NOT NULL,
  description TEXT NOT NULL,
  location VARCHAR(200) NOT NULL,
  event_date DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  cover_image LONGTEXT NOT NULL,
  created_by VARCHAR(64) NOT NULL,
  created_by_name VARCHAR(120) NOT NULL,
  created_by_avatar LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL,
  fields_json LONGTEXT NOT NULL,
  payment_enabled TINYINT(1) NOT NULL DEFAULT 0,
  payment_amount VARCHAR(60) DEFAULT NULL,
  payment_currency VARCHAR(20) DEFAULT NULL,
  payment_description TEXT DEFAULT NULL,
  payment_proof_required TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS submissions (
  id VARCHAR(64) PRIMARY KEY,
  event_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  user_name VARCHAR(120) NOT NULL,
  username VARCHAR(60) NOT NULL,
  user_avatar LONGTEXT NOT NULL,
  answers_json LONGTEXT NOT NULL,
  comment TEXT NOT NULL,
  transaction_id VARCHAR(160) DEFAULT '',
  status ENUM('pending', 'approved', 'changes_requested', 'rejected') NOT NULL DEFAULT 'pending',
  can_edit TINYINT(1) NOT NULL DEFAULT 0,
  admin_note TEXT DEFAULT NULL,
  reviewed_by VARCHAR(64) DEFAULT NULL,
  reviewed_by_name VARCHAR(120) DEFAULT NULL,
  submitted_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uniq_event_user (event_id, user_id),
  FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wall_comments (
  id VARCHAR(64) PRIMARY KEY,
  event_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  user_name VARCHAR(120) NOT NULL,
  user_avatar LONGTEXT NOT NULL,
  text VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_appeals (
  id VARCHAR(64) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  username VARCHAR(60) NOT NULL,
  user_name VARCHAR(120) NOT NULL,
  user_avatar LONGTEXT NOT NULL,
  remembered_old_password VARCHAR(160) NOT NULL,
  requested_new_password VARCHAR(255) NOT NULL,
  appeal_message TEXT NOT NULL,
  status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  reviewed_by VARCHAR(64) DEFAULT NULL,
  reviewed_by_name VARCHAR(120) DEFAULT NULL,
  review_note VARCHAR(300) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  reviewed_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_requests (
  id VARCHAR(64) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  username VARCHAR(60) NOT NULL,
  user_name VARCHAR(120) NOT NULL,
  user_avatar LONGTEXT NOT NULL,
  reason VARCHAR(400) NOT NULL,
  status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  reviewed_by_name VARCHAR(120) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  reviewed_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id VARCHAR(64) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  title VARCHAR(160) NOT NULL,
  message TEXT NOT NULL,
  type VARCHAR(40) NOT NULL,
  event_id VARCHAR(64) DEFAULT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
  id VARCHAR(64) PRIMARY KEY,
  actor_id VARCHAR(64) NOT NULL,
  actor_name VARCHAR(120) NOT NULL,
  actor_username VARCHAR(60) NOT NULL,
  actor_role VARCHAR(20) NOT NULL,
  actor_avatar LONGTEXT NOT NULL,
  action VARCHAR(120) NOT NULL,
  details TEXT NOT NULL,
  target_type VARCHAR(40) NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

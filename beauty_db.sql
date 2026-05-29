-- ============================================================
--  BeautyVerify.ke — Full Database Setup (Fresh Install)
--  Run this only on a NEW database.
--  If you already have beauty_db set up, use migration.sql instead.
-- ============================================================

CREATE DATABASE IF NOT EXISTS beauty_db;
USE beauty_db;

-- Table: Admin Users
CREATE TABLE IF NOT EXISTS admins (
    admin_id      INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50)  NOT NULL UNIQUE,
    email         VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Table: Beauty Products (includes soft delete)
CREATE TABLE IF NOT EXISTS products (
    product_id   INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(255) NOT NULL,
    unique_code  VARCHAR(100) NOT NULL UNIQUE,
    batch_number VARCHAR(50),
    mfg_date     DATE NOT NULL,
    exp_date     DATE NOT NULL,
    description  TEXT,
    ingredients  TEXT,
    added_by     INT,
    deleted_at   TIMESTAMP NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (added_by) REFERENCES admins(admin_id)
);

-- Table: Login Attempts (for rate limiting)
CREATE TABLE IF NOT EXISTS login_attempts (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    ip_address   VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip   (ip_address),
    INDEX idx_time (attempted_at)
);

-- Indexes for faster lookups
CREATE INDEX IF NOT EXISTS idx_unique_code ON products(unique_code);
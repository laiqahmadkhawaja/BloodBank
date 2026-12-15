-- Blood Bank Management System (BBMS) - Complete Database Schema
-- Engine: InnoDB | Charset: utf8mb4

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `blood_bank_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `blood_bank_db`;

-- ---------------------------------------------------------------------------
-- 1. Security, Users, Roles & Permissions
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_key` VARCHAR(50) NOT NULL,
  `role_name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_system` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_key` (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `module_key` VARCHAR(60) NOT NULL,
  `page_key` VARCHAR(80) NOT NULL,
  `action_key` VARCHAR(40) NOT NULL,
  `permission_key` VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_key` (`permission_key`),
  KEY `idx_perm_module` (`module_key`, `action_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_id` INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  `record_scope` ENUM('all','own','department','restricted_allowed') NOT NULL DEFAULT 'all',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_perm` (`role_id`, `permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(60) NOT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(120) DEFAULT NULL,
  `phone` VARCHAR(30) DEFAULT NULL,
  `designation` VARCHAR(100) DEFAULT NULL,
  `department` VARCHAR(100) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `status` ENUM('active','inactive','locked') NOT NULL DEFAULT 'active',
  `failed_login_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME DEFAULT NULL,
  `last_login_at` DATETIME DEFAULT NULL,
  `last_login_ip` VARCHAR(45) DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  KEY `idx_users_status` (`status`, `is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `role_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_role` (`user_id`, `role_id`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(60) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `success` TINYINT(1) NOT NULL DEFAULT 0,
  `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_login_user_time` (`username`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `token_hash` VARCHAR(255) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pr_user` (`user_id`),
  CONSTRAINT `fk_pr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. System Settings, Lookups, Document Sequences & Audit
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `system_settings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_group` VARCHAR(60) NOT NULL,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `value_type` ENUM('string','int','float','bool','json','text') NOT NULL DEFAULT 'string',
  `label` VARCHAR(150) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_setting_key` (`setting_key`),
  KEY `idx_setting_group` (`setting_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dynamic_lookup_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lookup_group` VARCHAR(60) NOT NULL,
  `item_code` VARCHAR(60) NOT NULL,
  `item_label` VARCHAR(150) NOT NULL,
  `meta_json` TEXT DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lookup_group_code` (`lookup_group`, `item_code`),
  KEY `idx_lookup_group` (`lookup_group`, `is_active`, `is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `document_sequences` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_type` VARCHAR(50) NOT NULL,
  `prefix` VARCHAR(20) NOT NULL,
  `year_format` VARCHAR(10) NOT NULL DEFAULT 'Y',
  `current_year` VARCHAR(10) NOT NULL,
  `last_seq` INT UNSIGNED NOT NULL DEFAULT 0,
  `pad_length` TINYINT UNSIGNED NOT NULL DEFAULT 6,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_doc_seq_type` (`doc_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `username` VARCHAR(60) DEFAULT NULL,
  `action` VARCHAR(80) NOT NULL,
  `module` VARCHAR(80) NOT NULL,
  `record_id` VARCHAR(64) DEFAULT NULL,
  `record_ref` VARCHAR(100) DEFAULT NULL,
  `old_values` LONGTEXT DEFAULT NULL,
  `new_values` LONGTEXT DEFAULT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_module_time` (`module`, `created_at`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_record` (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Donors, Screenings, Deferrals, Donations & Reactions
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `donors` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `donor_code` VARCHAR(32) NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `father_husband_name` VARCHAR(150) DEFAULT NULL,
  `gender` VARCHAR(20) NOT NULL,
  `dob` DATE NOT NULL,
  `cnic` VARCHAR(25) DEFAULT NULL,
  `mobile` VARCHAR(30) NOT NULL,
  `alt_mobile` VARCHAR(30) DEFAULT NULL,
  `address` VARCHAR(255) NOT NULL,
  `city` VARCHAR(100) NOT NULL,
  `area` VARCHAR(100) DEFAULT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `blood_group_confirmed` TINYINT(1) NOT NULL DEFAULT 0,
  `donor_type` VARCHAR(40) NOT NULL DEFAULT 'Voluntary',
  `registration_date` DATE NOT NULL,
  `last_donation_date` DATE DEFAULT NULL,
  `next_eligible_date` DATE DEFAULT NULL,
  `total_donations` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('Active','Deferred','Permanently Deferred') NOT NULL DEFAULT 'Active',
  `contact_permission` TINYINT(1) NOT NULL DEFAULT 1,
  `whatsapp_opt_in` TINYINT(1) NOT NULL DEFAULT 1,
  `emergency_contact_name` VARCHAR(120) DEFAULT NULL,
  `emergency_contact_phone` VARCHAR(30) DEFAULT NULL,
  `consent_signed` TINYINT(1) NOT NULL DEFAULT 0,
  `consent_date` DATETIME DEFAULT NULL,
  `medical_notes` TEXT DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_donor_code` (`donor_code`),
  KEY `idx_donor_mobile` (`mobile`),
  KEY `idx_donor_cnic` (`cnic`),
  KEY `idx_donor_bg_city` (`blood_group`, `city`, `status`, `is_deleted`),
  KEY `idx_donor_name` (`full_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `donor_screenings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `donor_id` INT UNSIGNED NOT NULL,
  `screening_date` DATETIME NOT NULL,
  `bp_systolic` SMALLINT UNSIGNED DEFAULT NULL,
  `bp_diastolic` SMALLINT UNSIGNED DEFAULT NULL,
  `temperature_c` DECIMAL(4,1) DEFAULT NULL,
  `pulse_bpm` SMALLINT UNSIGNED DEFAULT NULL,
  `weight_kg` DECIMAL(5,2) DEFAULT NULL,
  `hemoglobin_gdl` DECIMAL(4,2) DEFAULT NULL,
  `questionnaire_json` TEXT DEFAULT NULL,
  `medical_history_notes` TEXT DEFAULT NULL,
  `medication_risk_notes` TEXT DEFAULT NULL,
  `eligibility_status` ENUM('Pending Screening','Eligible','Temporarily Deferred','Permanently Deferred','Rejected for Current Donation') NOT NULL DEFAULT 'Pending Screening',
  `deferral_reason_code` VARCHAR(60) DEFAULT NULL,
  `deferral_reason_text` VARCHAR(255) DEFAULT NULL,
  `deferral_until` DATE DEFAULT NULL,
  `medical_officer_id` INT UNSIGNED DEFAULT NULL,
  `medical_officer_remarks` TEXT DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ds_donor` (`donor_id`, `screening_date`),
  CONSTRAINT `fk_ds_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `donor_deferrals` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `donor_id` INT UNSIGNED NOT NULL,
  `screening_id` INT UNSIGNED DEFAULT NULL,
  `deferral_type` ENUM('Temporary','Permanent','Current Rejection') NOT NULL,
  `reason_code` VARCHAR(60) DEFAULT NULL,
  `reason_text` VARCHAR(255) NOT NULL,
  `deferral_date` DATE NOT NULL,
  `expected_return_date` DATE DEFAULT NULL,
  `medical_officer_id` INT UNSIGNED DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `status` ENUM('Active','Completed','Lifted') NOT NULL DEFAULT 'Active',
  `lifted_by` INT UNSIGNED DEFAULT NULL,
  `lifted_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dd_donor` (`donor_id`, `status`),
  CONSTRAINT `fk_dd_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `donations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `donation_code` VARCHAR(32) NOT NULL,
  `donor_id` INT UNSIGNED NOT NULL,
  `screening_id` INT UNSIGNED DEFAULT NULL,
  `donation_date` DATE NOT NULL,
  `donation_time` TIME NOT NULL,
  `donation_type` VARCHAR(50) NOT NULL DEFAULT 'Whole Blood',
  `collection_location` VARCHAR(120) NOT NULL,
  `collection_staff_id` INT UNSIGNED DEFAULT NULL,
  `medical_officer_id` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('Registered','Screening Pending','Screening Approved','Collection In Progress','Collected','Collection Failed','Cancelled') NOT NULL DEFAULT 'Registered',
  `reaction_recorded` TINYINT(1) NOT NULL DEFAULT 0,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_donation_code` (`donation_code`),
  KEY `idx_don_donor_date` (`donor_id`, `donation_date`),
  KEY `idx_don_status` (`status`),
  CONSTRAINT `fk_don_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`),
  CONSTRAINT `fk_don_screening` FOREIGN KEY (`screening_id`) REFERENCES `donor_screenings` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Components, Storage Locations, Blood Units & Lab Testing
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blood_components` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(20) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `short_code` VARCHAR(15) NOT NULL,
  `default_shelf_life_days` INT UNSIGNED NOT NULL DEFAULT 35,
  `storage_temp_min` DECIMAL(5,2) NOT NULL DEFAULT 2.00,
  `storage_temp_max` DECIMAL(5,2) NOT NULL DEFAULT 6.00,
  `default_storage_type` VARCHAR(50) NOT NULL DEFAULT 'Blood Refrigerator',
  `is_separable` TINYINT(1) NOT NULL DEFAULT 0,
  `default_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `low_stock_threshold` INT UNSIGNED NOT NULL DEFAULT 5,
  `critical_stock_threshold` INT UNSIGNED NOT NULL DEFAULT 2,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_comp_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `storage_locations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `location_code` VARCHAR(32) NOT NULL,
  `location_name` VARCHAR(120) NOT NULL,
  `storage_type` VARCHAR(60) NOT NULL,
  `temp_min` DECIMAL(5,2) NOT NULL,
  `temp_max` DECIMAL(5,2) NOT NULL,
  `capacity` INT UNSIGNED NOT NULL DEFAULT 100,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` TEXT DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_storage_code` (`location_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_units` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_code` VARCHAR(40) NOT NULL,
  `barcode` VARCHAR(64) NOT NULL,
  `qr_data` VARCHAR(255) DEFAULT NULL,
  `donation_id` INT UNSIGNED NOT NULL,
  `donor_id` INT UNSIGNED NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `parent_unit_id` INT UNSIGNED DEFAULT NULL,
  `is_component` TINYINT(1) NOT NULL DEFAULT 0,
  `collection_datetime` DATETIME NOT NULL,
  `collection_staff_id` INT UNSIGNED DEFAULT NULL,
  `bag_type` VARCHAR(50) DEFAULT 'Triple Bag',
  `anticoagulant_type` VARCHAR(50) DEFAULT 'CPDA-1',
  `volume_ml` INT UNSIGNED NOT NULL DEFAULT 450,
  `initial_blood_group` VARCHAR(10) NOT NULL,
  `confirmed_blood_group` VARCHAR(10) DEFAULT NULL,
  `abo_group` VARCHAR(5) DEFAULT NULL,
  `rh_factor` VARCHAR(15) DEFAULT NULL,
  `group_status` ENUM('Pending','Preliminary','Confirmed','Discrepancy','Rejected') NOT NULL DEFAULT 'Pending',
  `testing_status` ENUM('Pending','In Progress','Approved','Rejected','Blocked') NOT NULL DEFAULT 'Pending',
  `processing_status` ENUM('Unprocessed','Processing','Separated','Not Applicable') NOT NULL DEFAULT 'Unprocessed',
  `inventory_status` ENUM('Quarantine','Testing Pending','Processing','Available','Reserved','Issued','Returned Pending Inspection','Discard Pending','Discarded','Expired','Recalled','Transferred') NOT NULL DEFAULT 'Testing Pending',
  `storage_location_id` INT UNSIGNED DEFAULT NULL,
  `refrigerator_name` VARCHAR(100) DEFAULT NULL,
  `shelf_rack` VARCHAR(60) DEFAULT NULL,
  `expiry_date` DATE NOT NULL,
  `is_reserved` TINYINT(1) NOT NULL DEFAULT 0,
  `reserved_for_request_id` INT UNSIGNED DEFAULT NULL,
  `is_quarantined` TINYINT(1) NOT NULL DEFAULT 1,
  `quarantine_reason` VARCHAR(255) DEFAULT 'Awaiting Mandatory Testing',
  `excursion_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_unit_code` (`unit_code`),
  UNIQUE KEY `uq_unit_barcode` (`barcode`),
  KEY `idx_bu_status_bg` (`inventory_status`, `confirmed_blood_group`, `component_id`, `expiry_date`),
  KEY `idx_bu_donation` (`donation_id`),
  KEY `idx_bu_parent` (`parent_unit_id`),
  KEY `idx_bu_storage` (`storage_location_id`),
  CONSTRAINT `fk_bu_donation` FOREIGN KEY (`donation_id`) REFERENCES `donations` (`id`),
  CONSTRAINT `fk_bu_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`),
  CONSTRAINT `fk_bu_component` FOREIGN KEY (`component_id`) REFERENCES `blood_components` (`id`),
  CONSTRAINT `fk_bu_parent` FOREIGN KEY (`parent_unit_id`) REFERENCES `blood_units` (`id`),
  CONSTRAINT `fk_bu_storage` FOREIGN KEY (`storage_location_id`) REFERENCES `storage_locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_group_tests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `sample_id` VARCHAR(40) NOT NULL,
  `forward_grouping` VARCHAR(40) DEFAULT NULL,
  `reverse_grouping` VARCHAR(40) DEFAULT NULL,
  `abo_group` VARCHAR(5) NOT NULL,
  `rh_factor` VARCHAR(15) NOT NULL,
  `confirmatory_result` VARCHAR(15) DEFAULT NULL,
  `discrepancy_notes` TEXT DEFAULT NULL,
  `status` ENUM('Pending','Preliminary','Confirmed','Discrepancy','Rejected') NOT NULL DEFAULT 'Pending',
  `tested_by` INT UNSIGNED DEFAULT NULL,
  `tested_at` DATETIME NOT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bgt_unit` (`blood_unit_id`),
  CONSTRAINT `fk_bgt_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_unit_tests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `test_code` VARCHAR(40) NOT NULL,
  `test_name` VARCHAR(100) NOT NULL,
  `sample_id` VARCHAR(40) NOT NULL,
  `method_kit` VARCHAR(120) DEFAULT NULL,
  `result` ENUM('Pending','Non-Reactive','Reactive','Invalid','Repeat Required') NOT NULL DEFAULT 'Pending',
  `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
  `tested_by` INT UNSIGNED DEFAULT NULL,
  `tested_at` DATETIME DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_but_unit` (`blood_unit_id`, `test_code`),
  CONSTRAINT `fk_but_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `component_processing` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `process_code` VARCHAR(32) NOT NULL,
  `parent_unit_id` INT UNSIGNED NOT NULL,
  `processing_date` DATETIME NOT NULL,
  `operator_id` INT UNSIGNED DEFAULT NULL,
  `equipment_name` VARCHAR(120) DEFAULT NULL,
  `procedure_name` VARCHAR(120) DEFAULT 'Standard Centrifugation Separation',
  `status` ENUM('In Progress','Pending Approval','Approved','Rejected') NOT NULL DEFAULT 'In Progress',
  `submitted_by` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_proc_code` (`process_code`),
  KEY `idx_cp_parent` (`parent_unit_id`),
  CONSTRAINT `fk_cp_parent` FOREIGN KEY (`parent_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `component_units` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `processing_id` INT UNSIGNED NOT NULL,
  `parent_unit_id` INT UNSIGNED NOT NULL,
  `child_unit_id` INT UNSIGNED NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `barcode` VARCHAR(64) NOT NULL,
  `volume_ml` INT UNSIGNED NOT NULL,
  `expiry_date` DATE NOT NULL,
  `storage_location_id` INT UNSIGNED DEFAULT NULL,
  `status` VARCHAR(40) NOT NULL DEFAULT 'Pending Approval',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cu_child` (`child_unit_id`),
  CONSTRAINT `fk_cu_proc` FOREIGN KEY (`processing_id`) REFERENCES `component_processing` (`id`),
  CONSTRAINT `fk_cu_parent` FOREIGN KEY (`parent_unit_id`) REFERENCES `blood_units` (`id`),
  CONSTRAINT `fk_cu_child` FOREIGN KEY (`child_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Inventory Ledger & Cold Chain Monitoring
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `inventory_movements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `movement_code` VARCHAR(36) NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `from_status` VARCHAR(50) DEFAULT NULL,
  `to_status` VARCHAR(50) NOT NULL,
  `from_location_id` INT UNSIGNED DEFAULT NULL,
  `to_location_id` INT UNSIGNED DEFAULT NULL,
  `transaction_type` ENUM('Collection','Testing','Processing','Storage transfer','Reservation','Reservation release','Issue','Return','Discard','Expiry','Reconciliation','Authorized correction') NOT NULL,
  `quantity` INT NOT NULL DEFAULT 1,
  `transaction_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `reference_type` VARCHAR(50) DEFAULT NULL,
  `reference_id` INT UNSIGNED DEFAULT NULL,
  `reference_code` VARCHAR(64) DEFAULT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mov_code` (`movement_code`),
  KEY `idx_im_unit` (`blood_unit_id`, `transaction_at`),
  KEY `idx_im_type` (`transaction_type`, `transaction_at`),
  CONSTRAINT `fk_im_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `equipment` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `equipment_code` VARCHAR(32) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `equipment_type` VARCHAR(60) NOT NULL,
  `serial_number` VARCHAR(80) DEFAULT NULL,
  `manufacturer` VARCHAR(100) DEFAULT NULL,
  `storage_location_id` INT UNSIGNED DEFAULT NULL,
  `last_calibration_date` DATE DEFAULT NULL,
  `next_calibration_date` DATE DEFAULT NULL,
  `last_maintenance_date` DATE DEFAULT NULL,
  `next_maintenance_date` DATE DEFAULT NULL,
  `status` ENUM('Operational','Maintenance Due','Under Repair','Out of Service') NOT NULL DEFAULT 'Operational',
  `notes` TEXT DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_equip_code` (`equipment_code`),
  KEY `idx_equip_storage` (`storage_location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `temperature_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `equipment_id` INT UNSIGNED DEFAULT NULL,
  `storage_location_id` INT UNSIGNED NOT NULL,
  `refrigerator_code` VARCHAR(50) DEFAULT NULL,
  `temperature_c` DECIMAL(5,2) NOT NULL,
  `recorded_date` DATE NOT NULL,
  `recorded_time` TIME NOT NULL,
  `recorded_by` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('Normal','Out of Range','Excursion') NOT NULL DEFAULT 'Normal',
  `remarks` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tl_loc_date` (`storage_location_id`, `recorded_date`),
  CONSTRAINT `fk_tl_loc` FOREIGN KEY (`storage_location_id`) REFERENCES `storage_locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `temperature_alerts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `alert_code` VARCHAR(32) NOT NULL,
  `temperature_log_id` BIGINT UNSIGNED DEFAULT NULL,
  `equipment_id` INT UNSIGNED DEFAULT NULL,
  `storage_location_id` INT UNSIGNED NOT NULL,
  `alert_type` ENUM('Out-of-range reading','Missing scheduled reading','Refrigerator malfunction','Temperature excursion') NOT NULL,
  `severity` ENUM('Warning','Critical') NOT NULL DEFAULT 'Critical',
  `temperature_c` DECIMAL(5,2) DEFAULT NULL,
  `message` VARCHAR(255) NOT NULL,
  `status` ENUM('Open','Corrective Action Pending','QA Review Pending','Resolved') NOT NULL DEFAULT 'Open',
  `corrective_action` TEXT DEFAULT NULL,
  `action_by` INT UNSIGNED DEFAULT NULL,
  `action_at` DATETIME DEFAULT NULL,
  `qa_approved_by` INT UNSIGNED DEFAULT NULL,
  `qa_approved_at` DATETIME DEFAULT NULL,
  `qa_decision` ENUM('Pending','Release Affected Inventory','Quarantine Affected Inventory') NOT NULL DEFAULT 'Pending',
  `qa_remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ta_code` (`alert_code`),
  KEY `idx_ta_status` (`status`, `storage_location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Hospitals, Patients, Requests, Cross-Match, Reservations & Issue
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `hospitals` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `hospital_code` VARCHAR(32) NOT NULL,
  `hospital_name` VARCHAR(160) NOT NULL,
  `hospital_type` VARCHAR(60) NOT NULL,
  `address` VARCHAR(255) NOT NULL,
  `city` VARCHAR(100) NOT NULL,
  `contact_person` VARCHAR(120) NOT NULL,
  `contact_phone` VARCHAR(30) NOT NULL,
  `email` VARCHAR(120) DEFAULT NULL,
  `license_number` VARCHAR(80) DEFAULT NULL,
  `billing_info` TEXT DEFAULT NULL,
  `credit_limit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('Active','Inactive','Suspended') NOT NULL DEFAULT 'Active',
  `notes` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hosp_code` (`hospital_code`),
  KEY `idx_hosp_name_city` (`hospital_name`, `city`, `status`, `is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `patients` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `patient_code` VARCHAR(32) NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `mr_number` VARCHAR(60) DEFAULT NULL,
  `gender` VARCHAR(20) NOT NULL,
  `dob` DATE DEFAULT NULL,
  `age_years` SMALLINT UNSIGNED DEFAULT NULL,
  `hospital_id` INT UNSIGNED DEFAULT NULL,
  `ward` VARCHAR(80) DEFAULT NULL,
  `bed_number` VARCHAR(30) DEFAULT NULL,
  `consultant_name` VARCHAR(120) DEFAULT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `diagnosis` TEXT DEFAULT NULL,
  `contact_phone` VARCHAR(30) DEFAULT NULL,
  `status` ENUM('Active','Discharged','Deceased') NOT NULL DEFAULT 'Active',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_patient_code` (`patient_code`),
  KEY `idx_pat_mr` (`mr_number`),
  KEY `idx_pat_hosp` (`hospital_id`),
  KEY `idx_pat_bg` (`blood_group`),
  CONSTRAINT `fk_pat_hospital` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_requests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_code` VARCHAR(32) NOT NULL,
  `request_datetime` DATETIME NOT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `patient_mr` VARCHAR(60) DEFAULT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `units_requested` INT UNSIGNED NOT NULL,
  `units_fulfilled` INT UNSIGNED NOT NULL DEFAULT 0,
  `required_datetime` DATETIME NOT NULL,
  `priority` ENUM('Routine','Urgent','Emergency') NOT NULL DEFAULT 'Routine',
  `doctor_name` VARCHAR(120) NOT NULL,
  `requesting_dept` VARCHAR(100) DEFAULT NULL,
  `clinical_indication` TEXT DEFAULT NULL,
  `special_requirements` VARCHAR(255) DEFAULT NULL,
  `requested_by_name` VARCHAR(120) DEFAULT NULL,
  `approval_status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `status` ENUM('Draft','Submitted','Pending Approval','Approved','Partially Fulfilled','Fulfilled','Rejected','Cancelled') NOT NULL DEFAULT 'Submitted',
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `rejection_reason` VARCHAR(255) DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_req_code` (`request_code`),
  KEY `idx_req_status_prio` (`status`, `priority`, `request_datetime`),
  KEY `idx_req_hosp_pat` (`hospital_id`, `patient_id`),
  CONSTRAINT `fk_req_hospital` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`),
  CONSTRAINT `fk_req_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`),
  CONSTRAINT `fk_req_component` FOREIGN KEY (`component_id`) REFERENCES `blood_components` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_request_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` INT UNSIGNED NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `units_requested` INT UNSIGNED NOT NULL,
  `units_reserved` INT UNSIGNED NOT NULL DEFAULT 0,
  `units_issued` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(40) NOT NULL DEFAULT 'Pending',
  PRIMARY KEY (`id`),
  KEY `idx_bri_req` (`request_id`),
  CONSTRAINT `fk_bri_req` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crossmatch_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `crossmatch_code` VARCHAR(32) NOT NULL,
  `request_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `donor_blood_group` VARCHAR(10) NOT NULL,
  `patient_blood_group` VARCHAR(10) NOT NULL,
  `test_method` VARCHAR(100) NOT NULL DEFAULT 'Saline + IAT Gel Card',
  `test_datetime` DATETIME NOT NULL,
  `valid_until` DATETIME NOT NULL,
  `technician_id` INT UNSIGNED DEFAULT NULL,
  `result` ENUM('Compatible','Incompatible','Pending','Invalid','Repeat Required') NOT NULL DEFAULT 'Pending',
  `reviewer_id` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `is_valid` TINYINT(1) NOT NULL DEFAULT 1,
  `invalidation_reason` VARCHAR(255) DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cm_code` (`crossmatch_code`),
  KEY `idx_cm_req_pat_unit` (`request_id`, `patient_id`, `blood_unit_id`, `result`),
  CONSTRAINT `fk_cm_req` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`),
  CONSTRAINT `fk_cm_pat` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`),
  CONSTRAINT `fk_cm_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_reservations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reservation_code` VARCHAR(32) NOT NULL,
  `request_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `reserved_at` DATETIME NOT NULL,
  `reserved_by` INT UNSIGNED DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `status` ENUM('Active','Fulfilled','Released','Expired','Cancelled') NOT NULL DEFAULT 'Active',
  `released_by` INT UNSIGNED DEFAULT NULL,
  `released_at` DATETIME DEFAULT NULL,
  `release_reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_res_code` (`reservation_code`),
  KEY `idx_res_req_status` (`request_id`, `status`),
  KEY `idx_res_unit_status` (`blood_unit_id`, `status`),
  CONSTRAINT `fk_res_req` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`),
  CONSTRAINT `fk_res_pat` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`),
  CONSTRAINT `fk_res_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_issues` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `issue_code` VARCHAR(32) NOT NULL,
  `voucher_number` VARCHAR(36) NOT NULL,
  `request_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `issue_datetime` DATETIME NOT NULL,
  `issued_by` INT UNSIGNED NOT NULL,
  `received_by` VARCHAR(120) NOT NULL,
  `receiver_id_no` VARCHAR(60) DEFAULT NULL,
  `transport_details` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('Issued','Partially Returned','Returned','Voided') NOT NULL DEFAULT 'Issued',
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_issue_code` (`issue_code`),
  UNIQUE KEY `uq_voucher_no` (`voucher_number`),
  KEY `idx_issue_req` (`request_id`),
  CONSTRAINT `fk_issue_req` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`),
  CONSTRAINT `fk_issue_pat` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`),
  CONSTRAINT `fk_issue_hosp` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_issue_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `issue_id` INT UNSIGNED NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `crossmatch_id` INT UNSIGNED DEFAULT NULL,
  `reservation_id` INT UNSIGNED DEFAULT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `unit_barcode` VARCHAR(64) NOT NULL,
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `expiry_date` DATE NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_issue_unit` (`issue_id`, `blood_unit_id`),
  CONSTRAINT `fk_bii_issue` FOREIGN KEY (`issue_id`) REFERENCES `blood_issues` (`id`),
  CONSTRAINT `fk_bii_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 7. Returns, Discards, Reactions, Quality, Equipment & Incidents
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blood_returns` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `return_code` VARCHAR(32) NOT NULL,
  `issue_id` INT UNSIGNED NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `return_datetime` DATETIME NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `transport_conditions` VARCHAR(255) DEFAULT NULL,
  `return_temp_c` DECIMAL(5,2) DEFAULT NULL,
  `returned_by` VARCHAR(120) NOT NULL,
  `received_by` INT UNSIGNED DEFAULT NULL,
  `inspection_status` ENUM('Pending','Acceptable','Compromised') NOT NULL DEFAULT 'Pending',
  `status` ENUM('Return Requested','Received for Inspection','Quarantined','Approved for Re-entry','Rejected','Discarded') NOT NULL DEFAULT 'Quarantined',
  `medical_approved_by` INT UNSIGNED DEFAULT NULL,
  `medical_approved_at` DATETIME DEFAULT NULL,
  `inspection_notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_return_code` (`return_code`),
  KEY `idx_br_unit` (`blood_unit_id`),
  CONSTRAINT `fk_br_issue` FOREIGN KEY (`issue_id`) REFERENCES `blood_issues` (`id`),
  CONSTRAINT `fk_br_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blood_discards` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `discard_code` VARCHAR(32) NOT NULL,
  `blood_unit_id` INT UNSIGNED NOT NULL,
  `component_id` INT UNSIGNED NOT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `reason_category` ENUM('Expired','Failed screening','Contaminated','Damaged bag','Temperature excursion','Collection failure','Processing failure','Incompatible / unsuitable status','Quality control failure','Other') NOT NULL,
  `reason_details` TEXT NOT NULL,
  `discard_datetime` DATETIME NOT NULL,
  `initiated_by` INT UNSIGNED NOT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `witness_name` VARCHAR(120) DEFAULT NULL,
  `status` ENUM('Pending Approval','Approved','Rejected') NOT NULL DEFAULT 'Pending Approval',
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_discard_code` (`discard_code`),
  KEY `idx_bd_unit` (`blood_unit_id`),
  CONSTRAINT `fk_bd_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `donor_reactions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reaction_code` VARCHAR(32) NOT NULL,
  `donation_id` INT UNSIGNED NOT NULL,
  `donor_id` INT UNSIGNED NOT NULL,
  `reaction_time` DATETIME NOT NULL,
  `symptoms` TEXT DEFAULT NULL,
  `severity` ENUM('No reaction','Mild reaction','Moderate reaction','Severe reaction','Other') NOT NULL DEFAULT 'No reaction',
  `intervention` TEXT DEFAULT NULL,
  `staff_id` INT UNSIGNED DEFAULT NULL,
  `medical_officer_id` INT UNSIGNED DEFAULT NULL,
  `outcome` VARCHAR(150) DEFAULT NULL,
  `followup_required` TINYINT(1) NOT NULL DEFAULT 0,
  `followup_date` DATE DEFAULT NULL,
  `escalated_incident_id` INT UNSIGNED DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_react_code` (`reaction_code`),
  KEY `idx_dr_donation` (`donation_id`),
  CONSTRAINT `fk_dr_donation` FOREIGN KEY (`donation_id`) REFERENCES `donations` (`id`),
  CONSTRAINT `fk_dr_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incidents` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_code` VARCHAR(32) NOT NULL,
  `incident_datetime` DATETIME NOT NULL,
  `category` VARCHAR(80) NOT NULL,
  `related_type` VARCHAR(40) DEFAULT NULL,
  `related_id` INT UNSIGNED DEFAULT NULL,
  `related_ref` VARCHAR(64) DEFAULT NULL,
  `description` TEXT NOT NULL,
  `immediate_action` TEXT DEFAULT NULL,
  `reported_by` INT UNSIGNED DEFAULT NULL,
  `investigation` TEXT DEFAULT NULL,
  `corrective_action` TEXT DEFAULT NULL,
  `responsible_user_id` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `closed_at` DATETIME DEFAULT NULL,
  `status` ENUM('Open','Investigating','Action Pending','Closed') NOT NULL DEFAULT 'Open',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inc_code` (`incident_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quality_actions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `action_code` VARCHAR(32) NOT NULL,
  `action_type` ENUM('Corrective Action','Preventive Action','Nonconformance') NOT NULL,
  `incident_id` INT UNSIGNED DEFAULT NULL,
  `title` VARCHAR(160) NOT NULL,
  `description` TEXT NOT NULL,
  `root_cause` TEXT DEFAULT NULL,
  `action_plan` TEXT DEFAULT NULL,
  `owner_user_id` INT UNSIGNED DEFAULT NULL,
  `due_date` DATE DEFAULT NULL,
  `completed_date` DATE DEFAULT NULL,
  `verified_by` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('Open','In Progress','Verification Pending','Closed') NOT NULL DEFAULT 'Open',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_qa_code` (`action_code`),
  KEY `idx_qa_incident` (`incident_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `equipment_maintenance` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `equipment_id` INT UNSIGNED NOT NULL,
  `record_type` ENUM('Maintenance','Calibration','Repair','QC Check') NOT NULL,
  `performed_date` DATE NOT NULL,
  `performed_by` VARCHAR(120) NOT NULL,
  `vendor` VARCHAR(120) DEFAULT NULL,
  `summary` TEXT NOT NULL,
  `result` ENUM('Pass','Fail','Conditional') NOT NULL DEFAULT 'Pass',
  `next_due_date` DATE DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_em_equip` (`equipment_id`),
  CONSTRAINT `fk_em_equip` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sop_documents` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sop_code` VARCHAR(32) NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `category` VARCHAR(80) NOT NULL,
  `version` VARCHAR(20) NOT NULL DEFAULT '1.0',
  `effective_date` DATE NOT NULL,
  `review_date` DATE NOT NULL,
  `status` ENUM('Active','Under Review','Archived') NOT NULL DEFAULT 'Active',
  `summary` TEXT DEFAULT NULL,
  `owner_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sop_code_ver` (`sop_code`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_training` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `training_topic` VARCHAR(180) NOT NULL,
  `sop_id` INT UNSIGNED DEFAULT NULL,
  `trainer_name` VARCHAR(120) DEFAULT NULL,
  `training_date` DATE NOT NULL,
  `valid_until` DATE DEFAULT NULL,
  `score_status` ENUM('Completed','Pass','Needs Refresher') NOT NULL DEFAULT 'Completed',
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_st_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `internal_audits` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `audit_code` VARCHAR(32) NOT NULL,
  `audit_date` DATE NOT NULL,
  `area` VARCHAR(120) NOT NULL,
  `auditor_id` INT UNSIGNED DEFAULT NULL,
  `findings` TEXT NOT NULL,
  `recommendations` TEXT DEFAULT NULL,
  `status` ENUM('Open','Follow-up','Closed') NOT NULL DEFAULT 'Open',
  `closed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ia_code` (`audit_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 8. Finance & Billing, Notifications, Emergency Finder, Certificates & Backup
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoices` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `invoice_number` VARCHAR(32) NOT NULL,
  `invoice_date` DATE NOT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED DEFAULT NULL,
  `request_id` INT UNSIGNED DEFAULT NULL,
  `issue_id` INT UNSIGNED DEFAULT NULL,
  `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `balance_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('Draft','Unpaid','Partially Paid','Paid','Voided') NOT NULL DEFAULT 'Unpaid',
  `notes` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inv_num` (`invoice_number`),
  KEY `idx_inv_hosp` (`hospital_id`, `status`),
  CONSTRAINT `fk_inv_hosp` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoice_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `invoice_id` INT UNSIGNED NOT NULL,
  `item_type` VARCHAR(50) NOT NULL,
  `description` VARCHAR(200) NOT NULL,
  `blood_unit_id` INT UNSIGNED DEFAULT NULL,
  `component_id` INT UNSIGNED DEFAULT NULL,
  `quantity` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
  `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_ii_inv` (`invoice_id`),
  CONSTRAINT `fk_ii_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `receipt_number` VARCHAR(32) NOT NULL,
  `invoice_id` INT UNSIGNED DEFAULT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `payment_date` DATE NOT NULL,
  `payment_method` VARCHAR(50) NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_type` ENUM('Invoice Payment','Advance','Refund') NOT NULL DEFAULT 'Invoice Payment',
  `reference_no` VARCHAR(80) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `received_by` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `is_refund` TINYINT(1) NOT NULL DEFAULT 0,
  `status` ENUM('Completed','Pending Approval','Voided') NOT NULL DEFAULT 'Completed',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pay_rcpt` (`receipt_number`),
  KEY `idx_pay_hosp_inv` (`hospital_id`, `invoice_id`),
  CONSTRAINT `fk_pay_hosp` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `expenses` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `expense_code` VARCHAR(32) NOT NULL,
  `expense_date` DATE NOT NULL,
  `category` VARCHAR(80) NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_method` VARCHAR(50) NOT NULL,
  `vendor_name` VARCHAR(140) DEFAULT NULL,
  `reference_no` VARCHAR(80) DEFAULT NULL,
  `description` TEXT NOT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `status` ENUM('Pending Approval','Approved','Rejected','Voided') NOT NULL DEFAULT 'Pending Approval',
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exp_code` (`expense_code`),
  KEY `idx_exp_date_cat` (`expense_date`, `category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel` ENUM('SMS','WhatsApp','System') NOT NULL DEFAULT 'SMS',
  `recipient_name` VARCHAR(150) NOT NULL,
  `mobile_number` VARCHAR(30) DEFAULT NULL,
  `message_type` VARCHAR(80) NOT NULL,
  `message_content` TEXT NOT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `delivery_status` ENUM('Queued','Sent','Delivered','Failed','Simulated') NOT NULL DEFAULT 'Simulated',
  `related_type` VARCHAR(40) DEFAULT NULL,
  `related_id` INT UNSIGNED DEFAULT NULL,
  `sent_by` INT UNSIGNED DEFAULT NULL,
  `failure_reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_type_time` (`message_type`, `sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_contact_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` INT UNSIGNED DEFAULT NULL,
  `blood_group` VARCHAR(10) NOT NULL,
  `donor_id` INT UNSIGNED NOT NULL,
  `contacted_by` INT UNSIGNED NOT NULL,
  `contact_channel` ENUM('Call','WhatsApp','SMS') NOT NULL DEFAULT 'Call',
  `contacted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `contact_status` ENUM('Not Contacted','Contacted','Available','Unavailable','Donated','No Response') NOT NULL DEFAULT 'Contacted',
  `response_notes` VARCHAR(255) DEFAULT NULL,
  `donation_id` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ecl_donor` (`donor_id`, `contacted_at`),
  CONSTRAINT `fk_ecl_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `donor_certificates` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `certificate_number` VARCHAR(32) NOT NULL,
  `donation_id` INT UNSIGNED NOT NULL,
  `donor_id` INT UNSIGNED NOT NULL,
  `issue_date` DATE NOT NULL,
  `issued_by` INT UNSIGNED NOT NULL,
  `authorized_signatory` VARCHAR(120) NOT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cert_num` (`certificate_number`),
  UNIQUE KEY `uq_cert_donation` (`donation_id`),
  CONSTRAINT `fk_cert_donation` FOREIGN KEY (`donation_id`) REFERENCES `donations` (`id`),
  CONSTRAINT `fk_cert_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `backup_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `filename` VARCHAR(160) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sha256_hash` VARCHAR(64) DEFAULT NULL,
  `backup_type` ENUM('Manual','Scheduled','Pre-Restore Safety') NOT NULL DEFAULT 'Manual',
  `status` ENUM('Completed','Failed','Verified') NOT NULL DEFAULT 'Completed',
  `notes` VARCHAR(255) DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 10. Consumable Items Stock (CPD Bags, Screening Kits, Supplies)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `consumable_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `item_name` VARCHAR(120) NOT NULL,
  `category` VARCHAR(60) NOT NULL DEFAULT 'Screening Kit',
  `unit_label` VARCHAR(30) NOT NULL DEFAULT 'Pcs',
  `quantity` INT NOT NULL DEFAULT 0,
  `low_threshold` INT NOT NULL DEFAULT 10,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cons_active` (`is_deleted`, `is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_movements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `consumable_id` INT UNSIGNED NOT NULL,
  `movement_type` ENUM('Opening','Stock In','Used','Adjustment') NOT NULL DEFAULT 'Stock In',
  `qty_change` INT NOT NULL,
  `qty_after` INT NOT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cons_mov_item` (`consumable_id`, `id`),
  CONSTRAINT `fk_cons_mov_item` FOREIGN KEY (`consumable_id`) REFERENCES `consumable_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 11. Separation Only Service Records
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `separation_only_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sep_code` VARCHAR(32) NOT NULL,
  `hospital_id` INT UNSIGNED NOT NULL,
  `hospital_name` VARCHAR(160) NOT NULL,
  `blood_group` VARCHAR(10) DEFAULT NULL,
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `issued_components` VARCHAR(120) DEFAULT NULL,
  `reserved_components` VARCHAR(120) DEFAULT NULL,
  `fee_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
  `issue_id` INT UNSIGNED DEFAULT NULL,
  `invoice_id` INT UNSIGNED DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sep_hosp` (`hospital_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 12. Lab Test Register & Lab Expense Sheet
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lab_test_entries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `entry_date` DATE NOT NULL,
  `entry_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `shift_id` INT UNSIGNED DEFAULT NULL,
  `slip_no` VARCHAR(40) NOT NULL,
  `patient_name` VARCHAR(160) NOT NULL,
  `age_sex` VARCHAR(40) NOT NULL DEFAULT '',
  `test_procedure` VARCHAR(200) NOT NULL,
  `ref_by` VARCHAR(120) NOT NULL DEFAULT '',
  `dr_name` VARCHAR(120) NOT NULL DEFAULT '',
  `payment_status` ENUM('Paid','Due','Partial','Online') NOT NULL DEFAULT 'Paid',
  `total_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `received_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `due_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `share_paid` TINYINT(1) NOT NULL DEFAULT 0,
  `dr_share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `dr_share_paid` TINYINT(1) NOT NULL DEFAULT 0,
  `notes` VARCHAR(255) NOT NULL DEFAULT '',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lab_entry_date` (`entry_date`, `is_deleted`),
  KEY `idx_lab_entry_shift` (`shift_id`, `is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lab_expenses` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `expense_date` DATE NOT NULL,
  `expense_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `shift_id` INT UNSIGNED DEFAULT NULL,
  `description` VARCHAR(220) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `payment_status` ENUM('Paid','Due','Online') NOT NULL DEFAULT 'Paid',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lab_exp_date` (`expense_date`, `is_deleted`),
  KEY `idx_lab_exp_shift` (`shift_id`, `is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

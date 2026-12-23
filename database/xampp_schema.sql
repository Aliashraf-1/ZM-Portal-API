-- Zameen Dost portal — fresh-install schema for XAMPP MySQL/MariaDB.
-- Run this file in phpMyAdmin (or the MySQL console) on a NEW / EMPTY database.
-- It creates the base schema through migration 000008 and marks those migrations as applied.
-- After configuring .env, run `php artisan migrate --force` to apply later additive migrations,
-- then `php artisan db:seed` from the API root.
-- Do not import this over a populated database. For an existing install, back up first
-- and use Laravel migrations only.

CREATE DATABASE IF NOT EXISTS `zameen_dost_portal`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `zameen_dost_portal`;

CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(255) NOT NULL DEFAULT 'user',
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  KEY `users_role_index` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `payload` longtext NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `personal_access_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) NOT NULL,
  `tokenable_id` bigint unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `token` varchar(64) NOT NULL,
  `abilities` text DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`, `tokenable_id`),
  KEY `personal_access_tokens_expires_at_index` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_courses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL,
  `icon` varchar(32) DEFAULT NULL,
  `short_description` varchar(500) DEFAULT NULL,
  `hero_heading` varchar(255) DEFAULT NULL,
  `hero_description` text DEFAULT NULL,
  `overview` longtext DEFAULT NULL,
  `estimated_minutes` int unsigned NOT NULL DEFAULT 15,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `training_courses_slug_unique` (`slug`),
  KEY `training_courses_sort_order_index` (`sort_order`),
  KEY `training_courses_is_active_index` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_subsections` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint unsigned NOT NULL,
  `slug` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL,
  `content` longtext DEFAULT NULL,
  `section_type` varchar(24) NOT NULL DEFAULT 'paragraph',
  `callout_tone` varchar(16) NOT NULL DEFAULT 'blue',
  `estimated_minutes` int unsigned NOT NULL DEFAULT 10,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `training_subsections_course_id_slug_unique` (`course_id`, `slug`),
  KEY `training_subsections_course_id_sort_order_index` (`course_id`, `sort_order`),
  CONSTRAINT `training_subsections_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_resources` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint unsigned NOT NULL,
  `subsection_id` bigint unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL COMMENT 'video, pdf, or image',
  `source` varchar(16) NOT NULL DEFAULT 'url',
  `title` varchar(255) NOT NULL,
  `url` text DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `mime_type` varchar(120) DEFAULT NULL,
  `duration_minutes` smallint unsigned DEFAULT NULL,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `metadata` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `training_resources_course_id_subsection_id_sort_order_index` (`course_id`, `subsection_id`, `sort_order`),
  CONSTRAINT `training_resources_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `training_resources_subsection_id_foreign`
    FOREIGN KEY (`subsection_id`) REFERENCES `training_subsections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_progress` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `course_id` bigint unsigned NOT NULL,
  `subsection_id` bigint unsigned DEFAULT NULL,
  `scope_key` varchar(120) NOT NULL DEFAULT 'course',
  `seconds_spent` bigint unsigned NOT NULL DEFAULT 0,
  `last_activity_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `test_passed` tinyint(1) NOT NULL DEFAULT 0,
  `test_score` tinyint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `training_progress_user_course_scope_unique` (`user_id`, `course_id`, `scope_key`),
  KEY `training_progress_user_id_course_id_index` (`user_id`, `course_id`),
  CONSTRAINT `training_progress_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `training_progress_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `training_progress_subsection_id_foreign`
    FOREIGN KEY (`subsection_id`) REFERENCES `training_subsections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quizzes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint unsigned NOT NULL,
  `title` varchar(255) NOT NULL,
  `passing_percentage` tinyint unsigned NOT NULL DEFAULT 70,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `generated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quizzes_course_id_unique` (`course_id`),
  CONSTRAINT `quizzes_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quiz_questions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quiz_id` bigint unsigned NOT NULL,
  `question_text` text NOT NULL,
  `options` json NOT NULL,
  `correct_option_index` tinyint unsigned NOT NULL,
  `explanation` text DEFAULT NULL,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quiz_questions_quiz_id_sort_order_index` (`quiz_id`, `sort_order`),
  CONSTRAINT `quiz_questions_quiz_id_foreign`
    FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `applications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `course_id` bigint unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `phone` varchar(40) NOT NULL,
  `message` text DEFAULT NULL,
  `test_option` varchar(16) NOT NULL DEFAULT 'take' COMMENT 'take or skip',
  `test_status` varchar(16) NOT NULL DEFAULT 'pending' COMMENT 'pending, completed, skipped',
  `test_score` tinyint unsigned DEFAULT NULL,
  `test_total` smallint unsigned DEFAULT NULL,
  `test_answers` json DEFAULT NULL,
  `total_training_seconds` bigint unsigned NOT NULL DEFAULT 0,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `test_completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `applications_email_index` (`email`),
  KEY `applications_submitted_at_index` (`submitted_at`),
  KEY `applications_course_id_test_status_index` (`course_id`, `test_status`),
  CONSTRAINT `applications_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `applications_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Laravel migration repository. These names exactly match the migration files in this project.
CREATE TABLE IF NOT EXISTS `training_tests` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint unsigned NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `pass_percentage` tinyint unsigned NOT NULL DEFAULT 70,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `training_tests_course_id_unique` (`course_id`),
  CONSTRAINT `training_tests_course_id_foreign`
    FOREIGN KEY (`course_id`) REFERENCES `training_courses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `training_questions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `training_test_id` bigint unsigned NOT NULL,
  `question` text NOT NULL,
  `question_type` varchar(32) NOT NULL DEFAULT 'multiple_choice',
  `options` json DEFAULT NULL,
  `correct_answer` longtext NOT NULL,
  `points` smallint unsigned NOT NULL DEFAULT 1,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `training_questions_training_test_id_sort_order_index` (`training_test_id`, `sort_order`),
  CONSTRAINT `training_questions_training_test_id_foreign`
    FOREIGN KEY (`training_test_id`) REFERENCES `training_tests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '0001_01_01_000000_create_users_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '0001_01_01_000000_create_users_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000001_create_personal_access_tokens_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000001_create_personal_access_tokens_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000002_create_training_courses_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000002_create_training_courses_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000003_create_training_subsections_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000003_create_training_subsections_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000004_create_training_resources_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000004_create_training_resources_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000005_create_training_progress_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000005_create_training_progress_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000006_create_quizzes_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000006_create_quizzes_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_01_01_000007_create_applications_table', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_01_01_000007_create_applications_table');
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_22_000008_extend_legacy_training_schema', 1
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_22_000008_extend_legacy_training_schema');

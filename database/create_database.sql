-- Zameen Dost portal — create the empty MySQL/MariaDB database in XAMPP.
-- Run this in phpMyAdmin > SQL (or the MySQL console), then use Laravel migrations:
--   cd backend
--   php artisan migrate --seed
-- The migrations create all application tables and seed the admin and five courses.
-- For a complete SQL-only schema import, use xampp_schema.sql instead (not both).

CREATE DATABASE IF NOT EXISTS `zameen_dost_portal`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `zameen_dost_portal`;

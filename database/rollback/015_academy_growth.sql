-- Rollback for migration 015_academy_growth.
-- TEST DATABASES ONLY. Never execute against novavix_academy without an
-- approved backup and a reviewed change window.

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS nv_lesson_bookmarks;
DROP TABLE IF EXISTS nv_lesson_notes;
DROP TABLE IF EXISTS nv_instructor_profiles;
DROP TABLE IF EXISTS nv_course_answers;
DROP TABLE IF EXISTS nv_course_questions;
DROP TABLE IF EXISTS nv_course_announcements;
DROP TABLE IF EXISTS nv_notifications;
DROP TABLE IF EXISTS nv_user_achievements;
DROP TABLE IF EXISTS nv_achievements;
DROP TABLE IF EXISTS nv_student_goals;
DROP TABLE IF EXISTS nv_review_reports;
DROP TABLE IF EXISTS nv_course_reviews;

SET FOREIGN_KEY_CHECKS = 1;

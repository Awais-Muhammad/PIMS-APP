-- University Management System - MySQL 5.7+/8+ / MariaDB 10.3+ schema
-- Migration 0001: initial schema.  Every table is InnoDB / utf8mb4.
-- Conventions: ids are BIGINT UNSIGNED, indexed VARCHARs are <= 190 chars (older InnoDB key limit).

CREATE TABLE roles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(80) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permission_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(255) NULL,
  base_role_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_profiles_name (name),
  CONSTRAINT fk_profiles_role FOREIGN KEY (base_role_id) REFERENCES roles (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_id BIGINT UNSIGNED NOT NULL,
  username VARCHAR(100) NOT NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(30) NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(150) NOT NULL,
  status ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active',
  profile_id BIGINT UNSIGNED NULL,
  perm_version INT NOT NULL DEFAULT 1,
  failed_logins INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login_at DATETIME NULL,
  must_change_password TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  KEY ix_users_role (role_id),
  KEY ix_users_status (status),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (id),
  CONSTRAINT fk_users_profile FOREIGN KEY (profile_id) REFERENCES permission_profiles (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE modules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(40) NOT NULL,
  name VARCHAR(120) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_modules_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  module_id BIGINT UNSIGNED NOT NULL,
  action ENUM('view','create','edit','delete','approve','publish','export','manage') NOT NULL,
  code VARCHAR(60) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_permissions_code (code),
  UNIQUE KEY uq_permissions_module_action (module_id, action),
  CONSTRAINT fk_permissions_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_modules (
  role_id BIGINT UNSIGNED NOT NULL,
  module_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, module_id),
  CONSTRAINT fk_rm_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
  CONSTRAINT fk_rm_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  allowed TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE profile_modules (
  profile_id BIGINT UNSIGNED NOT NULL,
  module_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (profile_id, module_id),
  CONSTRAINT fk_pm_profile FOREIGN KEY (profile_id) REFERENCES permission_profiles (id) ON DELETE CASCADE,
  CONSTRAINT fk_pm_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE profile_permissions (
  profile_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  allowed TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (profile_id, permission_id),
  CONSTRAINT fk_pp_profile FOREIGN KEY (profile_id) REFERENCES permission_profiles (id) ON DELETE CASCADE,
  CONSTRAINT fk_pp_perm FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_modules (
  user_id BIGINT UNSIGNED NOT NULL,
  module_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, module_id),
  CONSTRAINT fk_um_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_um_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_permissions (
  user_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  allowed TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, permission_id),
  CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_up_perm FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE departments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(150) NOT NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_departments_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE programs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  department_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(150) NOT NULL,
  duration_semesters INT NOT NULL DEFAULT 8,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_programs_code (code),
  KEY ix_programs_dept (department_id),
  CONSTRAINT fk_programs_dept FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE academic_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  is_current TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sessions_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE semesters (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  is_current TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_semesters_name (session_id, name),
  CONSTRAINT fk_semesters_session FOREIGN KEY (session_id) REFERENCES academic_sessions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE classes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  program_id BIGINT UNSIGNED NOT NULL,
  semester_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_classes_name (program_id, semester_id, name),
  KEY ix_classes_sem (semester_id),
  CONSTRAINT fk_classes_program FOREIGN KEY (program_id) REFERENCES programs (id),
  CONSTRAINT fk_classes_sem FOREIGN KEY (semester_id) REFERENCES semesters (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  class_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(50) NOT NULL,
  capacity INT NOT NULL DEFAULT 60,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sections_name (class_id, name),
  CONSTRAINT fk_sections_class FOREIGN KEY (class_id) REFERENCES classes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subjects (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  department_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(150) NOT NULL,
  credit_hours DECIMAL(3,1) NOT NULL DEFAULT 3.0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_subjects_code (code),
  KEY ix_subjects_dept (department_id),
  CONSTRAINT fk_subjects_dept FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A course = a subject offered to a class (optionally a single section).
CREATE TABLE courses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  section_id BIGINT UNSIGNED NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  KEY ix_courses_class (class_id),
  KEY ix_courses_subject (subject_id),
  CONSTRAINT fk_courses_subject FOREIGN KEY (subject_id) REFERENCES subjects (id),
  CONSTRAINT fk_courses_class FOREIGN KEY (class_id) REFERENCES classes (id),
  CONSTRAINT fk_courses_section FOREIGN KEY (section_id) REFERENCES sections (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE students (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  reg_no VARCHAR(50) NOT NULL,
  program_id BIGINT UNSIGNED NOT NULL,
  admission_date DATE NULL,
  guardian_name VARCHAR(150) NULL,
  guardian_phone VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  status ENUM('active','graduated','left') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_students_user (user_id),
  UNIQUE KEY uq_students_reg (reg_no),
  KEY ix_students_program (program_id),
  CONSTRAINT fk_students_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_students_program FOREIGN KEY (program_id) REFERENCES programs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE teachers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  employee_no VARCHAR(50) NOT NULL,
  department_id BIGINT UNSIGNED NOT NULL,
  designation VARCHAR(100) NULL,
  qualification VARCHAR(150) NULL,
  joining_date DATE NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_teachers_user (user_id),
  UNIQUE KEY uq_teachers_emp (employee_no),
  CONSTRAINT fk_teachers_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_teachers_dept FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE coordinators (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  employee_no VARCHAR(50) NOT NULL,
  department_id BIGINT UNSIGNED NULL,
  designation VARCHAR(100) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_coord_user (user_id),
  UNIQUE KEY uq_coord_emp (employee_no),
  CONSTRAINT fk_coord_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_coord_dept FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE enrollments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  section_id BIGINT UNSIGNED NULL,
  semester_id BIGINT UNSIGNED NOT NULL,
  status ENUM('enrolled','dropped','completed') NOT NULL DEFAULT 'enrolled',
  PRIMARY KEY (id),
  UNIQUE KEY uq_enroll (student_id, semester_id),
  KEY ix_enroll_class (class_id, section_id),
  CONSTRAINT fk_enroll_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
  CONSTRAINT fk_enroll_class FOREIGN KEY (class_id) REFERENCES classes (id),
  CONSTRAINT fk_enroll_section FOREIGN KEY (section_id) REFERENCES sections (id),
  CONSTRAINT fk_enroll_sem FOREIGN KEY (semester_id) REFERENCES semesters (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE teacher_assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id BIGINT UNSIGNED NOT NULL,
  course_id BIGINT UNSIGNED NOT NULL,
  assigned_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ta (teacher_id, course_id),
  KEY ix_ta_course (course_id),
  CONSTRAINT fk_ta_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id) ON DELETE CASCADE,
  CONSTRAINT fk_ta_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE classrooms (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  building VARCHAR(100) NULL,
  capacity INT NOT NULL DEFAULT 50,
  room_type ENUM('lecture','lab','seminar') NOT NULL DEFAULT 'lecture',
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_classrooms_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE time_periods (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(60) NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  is_break TINYINT NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE holidays (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  holiday_date DATE NOT NULL,
  title VARCHAR(150) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_holidays_date (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE teacher_availability (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id BIGINT UNSIGNED NOT NULL,
  day_of_week TINYINT NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  note VARCHAR(150) NULL,
  PRIMARY KEY (id),
  KEY ix_tav_teacher (teacher_id, day_of_week),
  CONSTRAINT fk_tav_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- teacher_availability rows are UNAVAILABLE windows (teacher cannot be scheduled).

CREATE TABLE timetables (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  class_id BIGINT UNSIGNED NOT NULL,
  section_id BIGINT UNSIGNED NULL,
  semester_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  version INT NOT NULL DEFAULT 0,
  published_at DATETIME NULL,
  published_by BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_tt_class (class_id, section_id),
  CONSTRAINT fk_tt_class FOREIGN KEY (class_id) REFERENCES classes (id),
  CONSTRAINT fk_tt_section FOREIGN KEY (section_id) REFERENCES sections (id),
  CONSTRAINT fk_tt_sem FOREIGN KEY (semester_id) REFERENCES semesters (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE timetable_entries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  timetable_id BIGINT UNSIGNED NOT NULL,
  day_of_week TINYINT NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  period_id BIGINT UNSIGNED NULL,
  course_id BIGINT UNSIGNED NOT NULL,
  teacher_id BIGINT UNSIGNED NOT NULL,
  classroom_id BIGINT UNSIGNED NULL,
  note VARCHAR(190) NULL,
  PRIMARY KEY (id),
  KEY ix_tte_tt (timetable_id),
  KEY ix_tte_teacher (teacher_id, day_of_week),
  KEY ix_tte_room (classroom_id, day_of_week),
  CONSTRAINT fk_tte_tt FOREIGN KEY (timetable_id) REFERENCES timetables (id) ON DELETE CASCADE,
  CONSTRAINT fk_tte_period FOREIGN KEY (period_id) REFERENCES time_periods (id) ON DELETE SET NULL,
  CONSTRAINT fk_tte_course FOREIGN KEY (course_id) REFERENCES courses (id),
  CONSTRAINT fk_tte_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id),
  CONSTRAINT fk_tte_room FOREIGN KEY (classroom_id) REFERENCES classrooms (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE timetable_exceptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_id BIGINT UNSIGNED NOT NULL,
  exc_date DATE NOT NULL,
  action ENUM('cancel','reschedule') NOT NULL,
  new_start TIME NULL,
  new_end TIME NULL,
  new_classroom_id BIGINT UNSIGNED NULL,
  note VARCHAR(190) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tex (entry_id, exc_date),
  CONSTRAINT fk_tex_entry FOREIGN KEY (entry_id) REFERENCES timetable_entries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE timetable_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  timetable_id BIGINT UNSIGNED NOT NULL,
  version INT NOT NULL,
  snapshot LONGTEXT NOT NULL,
  published_by BIGINT UNSIGNED NULL,
  published_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ttv (timetable_id, version),
  CONSTRAINT fk_ttv_tt FOREIGN KEY (timetable_id) REFERENCES timetables (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id BIGINT UNSIGNED NOT NULL,
  teacher_id BIGINT UNSIGNED NOT NULL,
  lecture_date DATE NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  status ENUM('active','closed') NOT NULL DEFAULT 'active',
  qr_secret CHAR(64) NOT NULL,
  refresh_seconds INT NOT NULL DEFAULT 30,
  expiry_seconds INT NOT NULL DEFAULT 45,
  late_after_minutes INT NOT NULL DEFAULT 15,
  require_location TINYINT NOT NULL DEFAULT 0,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  radius_m INT NULL,
  topic VARCHAR(190) NULL,
  PRIMARY KEY (id),
  KEY ix_as_course (course_id, lecture_date),
  KEY ix_as_teacher (teacher_id, status),
  CONSTRAINT fk_as_course FOREIGN KEY (course_id) REFERENCES courses (id),
  CONSTRAINT fk_as_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_qr_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  jti CHAR(32) NOT NULL,
  issued_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_aqt_jti (jti),
  KEY ix_aqt_session (session_id, expires_at),
  CONSTRAINT fk_aqt_session FOREIGN KEY (session_id) REFERENCES attendance_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_attendance (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  status ENUM('present','absent','late','excused') NOT NULL,
  method ENUM('qr','manual','auto') NOT NULL DEFAULT 'qr',
  marked_at DATETIME NOT NULL,
  token_jti CHAR(32) NULL,
  device_uid VARCHAR(100) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  marked_by BIGINT UNSIGNED NULL,
  note VARCHAR(190) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sa_student (session_id, student_id),
  UNIQUE KEY uq_sa_device (session_id, device_uid),
  KEY ix_sa_student (student_id),
  CONSTRAINT fk_sa_session FOREIGN KEY (session_id) REFERENCES attendance_sessions (id) ON DELETE CASCADE,
  CONSTRAINT fk_sa_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_stations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(150) NOT NULL,
  code VARCHAR(80) NOT NULL,
  lat DECIMAL(10,7) NOT NULL,
  lng DECIMAL(10,7) NOT NULL,
  radius_m INT NOT NULL DEFAULT 100,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  allowed_from TIME NULL,
  allowed_to TIME NULL,
  allowed_days VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5,6,7',
  outside_policy ENUM('reject','flag') NOT NULL DEFAULT 'reject',
  max_accuracy_m INT NOT NULL DEFAULT 100,
  replaced_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_station_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE teacher_attendance (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  attendance_date DATE NOT NULL,
  check_in_time DATETIME NOT NULL,
  check_out_time DATETIME NULL,
  status ENUM('present','late') NOT NULL DEFAULT 'present',
  in_lat DECIMAL(10,7) NULL,
  in_lng DECIMAL(10,7) NULL,
  in_accuracy DECIMAL(8,2) NULL,
  in_distance DECIMAL(10,2) NULL,
  in_device_uid VARCHAR(100) NULL,
  out_lat DECIMAL(10,7) NULL,
  out_lng DECIMAL(10,7) NULL,
  out_accuracy DECIMAL(8,2) NULL,
  out_distance DECIMAL(10,2) NULL,
  out_device_uid VARCHAR(100) NULL,
  verification_status ENUM('verified','flagged') NOT NULL DEFAULT 'verified',
  flags VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ta_day (teacher_id, attendance_date),
  KEY ix_tatt_station (station_id),
  CONSTRAINT fk_tatt_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id) ON DELETE CASCADE,
  CONSTRAINT fk_tatt_station FOREIGN KEY (station_id) REFERENCES attendance_stations (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NULL,
  station_id BIGINT UNSIGNED NULL,
  action VARCHAR(20) NOT NULL,
  result ENUM('accepted','flagged','rejected') NOT NULL,
  reason VARCHAR(120) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  accuracy DECIMAL(8,2) NULL,
  distance DECIMAL(10,2) NULL,
  device_uid VARCHAR(100) NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_aa_user (user_id, created_at),
  KEY ix_aa_station (station_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE files (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_id BIGINT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(100) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  purpose VARCHAR(30) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_files_stored (stored_name),
  KEY ix_files_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id BIGINT UNSIGNED NOT NULL,
  teacher_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  instructions TEXT NULL,
  due_at DATETIME NOT NULL,
  max_marks DECIMAL(6,2) NOT NULL DEFAULT 10,
  file_id BIGINT UNSIGNED NULL,
  status ENUM('draft','published','closed') NOT NULL DEFAULT 'published',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_assign_course (course_id, due_at),
  CONSTRAINT fk_assign_course FOREIGN KEY (course_id) REFERENCES courses (id),
  CONSTRAINT fk_assign_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id),
  CONSTRAINT fk_assign_file FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE materials (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id BIGINT UNSIGNED NOT NULL,
  teacher_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  description VARCHAR(255) NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('notes','material') NOT NULL DEFAULT 'notes',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_mat_course (course_id),
  CONSTRAINT fk_mat_course FOREIGN KEY (course_id) REFERENCES courses (id),
  CONSTRAINT fk_mat_teacher FOREIGN KEY (teacher_id) REFERENCES teachers (id),
  CONSTRAINT fk_mat_file FOREIGN KEY (file_id) REFERENCES files (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_submissions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  assignment_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NULL,
  answer_text TEXT NULL,
  submitted_at DATETIME NOT NULL,
  is_late TINYINT NOT NULL DEFAULT 0,
  status ENUM('submitted','graded','returned') NOT NULL DEFAULT 'submitted',
  marks DECIMAL(6,2) NULL,
  feedback VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sub (assignment_id, student_id),
  CONSTRAINT fk_sub_assign FOREIGN KEY (assignment_id) REFERENCES assignments (id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_file FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE examinations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  semester_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  exam_type ENUM('quiz','midterm','final','other') NOT NULL DEFAULT 'midterm',
  start_date DATE NULL,
  end_date DATE NULL,
  status ENUM('draft','scheduled','completed') NOT NULL DEFAULT 'draft',
  results_published TINYINT NOT NULL DEFAULT 0,
  counts_for_gpa TINYINT NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY ix_exam_class (class_id),
  CONSTRAINT fk_exam_sem FOREIGN KEY (semester_id) REFERENCES semesters (id),
  CONSTRAINT fk_exam_class FOREIGN KEY (class_id) REFERENCES classes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE exam_papers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  examination_id BIGINT UNSIGNED NOT NULL,
  course_id BIGINT UNSIGNED NOT NULL,
  exam_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  room VARCHAR(100) NULL,
  total_marks DECIMAL(6,2) NOT NULL,
  passing_marks DECIMAL(6,2) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_paper (examination_id, course_id),
  CONSTRAINT fk_paper_exam FOREIGN KEY (examination_id) REFERENCES examinations (id) ON DELETE CASCADE,
  CONSTRAINT fk_paper_course FOREIGN KEY (course_id) REFERENCES courses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE marks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  paper_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  obtained_marks DECIMAL(6,2) NULL,
  is_absent TINYINT NOT NULL DEFAULT 0,
  entered_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_marks (paper_id, student_id),
  KEY ix_marks_student (student_id),
  CONSTRAINT fk_marks_paper FOREIGN KEY (paper_id) REFERENCES exam_papers (id) ON DELETE CASCADE,
  CONSTRAINT fk_marks_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE grade_scales (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  min_percentage DECIMAL(5,2) NOT NULL,
  grade VARCHAR(4) NOT NULL,
  grade_points DECIMAL(3,2) NOT NULL,
  is_pass TINYINT NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_grade_min (min_percentage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE results (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  examination_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  total_marks DECIMAL(8,2) NOT NULL,
  obtained_marks DECIMAL(8,2) NOT NULL,
  percentage DECIMAL(5,2) NOT NULL,
  grade VARCHAR(4) NOT NULL,
  gpa DECIMAL(4,2) NOT NULL,
  result_status ENUM('pass','fail') NOT NULL,
  published_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_result (examination_id, student_id),
  KEY ix_result_student (student_id),
  CONSTRAINT fk_result_exam FOREIGN KEY (examination_id) REFERENCES examinations (id) ON DELETE CASCADE,
  CONSTRAINT fk_result_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_structures (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  program_id BIGINT UNSIGNED NULL,
  class_id BIGINT UNSIGNED NULL,
  semester_id BIGINT UNSIGNED NULL,
  fee_type ENUM('monthly','semester','admission','exam','other') NOT NULL,
  title VARCHAR(150) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  due_days INT NOT NULL DEFAULT 15,
  late_fine_per_day DECIMAL(10,2) NOT NULL DEFAULT 0,
  max_fine DECIMAL(10,2) NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  CONSTRAINT fk_fs_program FOREIGN KEY (program_id) REFERENCES programs (id),
  CONSTRAINT fk_fs_class FOREIGN KEY (class_id) REFERENCES classes (id),
  CONSTRAINT fk_fs_sem FOREIGN KEY (semester_id) REFERENCES semesters (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_vouchers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  voucher_no VARCHAR(40) NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  structure_id BIGINT UNSIGNED NULL,
  title VARCHAR(190) NOT NULL,
  period_label VARCHAR(60) NULL,
  issue_date DATE NOT NULL,
  due_date DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  scholarship DECIMAL(12,2) NOT NULL DEFAULT 0,
  late_fine_per_day DECIMAL(10,2) NOT NULL DEFAULT 0,
  max_fine DECIMAL(10,2) NULL,
  fine_frozen DECIMAL(12,2) NULL,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('unpaid','partial','paid','cancelled') NOT NULL DEFAULT 'unpaid',
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_voucher_no (voucher_no),
  KEY ix_voucher_student (student_id, status),
  CONSTRAINT fk_voucher_student FOREIGN KEY (student_id) REFERENCES students (id),
  CONSTRAINT fk_voucher_fs FOREIGN KEY (structure_id) REFERENCES fee_structures (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  voucher_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  method ENUM('cash','bank','online','other') NOT NULL DEFAULT 'cash',
  reference VARCHAR(100) NULL,
  paid_at DATETIME NOT NULL,
  received_by BIGINT UNSIGNED NULL,
  note VARCHAR(190) NULL,
  status ENUM('valid','void') NOT NULL DEFAULT 'valid',
  PRIMARY KEY (id),
  KEY ix_pay_voucher (voucher_id),
  KEY ix_pay_student (student_id),
  CONSTRAINT fk_pay_voucher FOREIGN KEY (voucher_id) REFERENCES fee_vouchers (id),
  CONSTRAINT fk_pay_student FOREIGN KEY (student_id) REFERENCES students (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE leave_applications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  leave_type ENUM('casual','sick','other') NOT NULL DEFAULT 'casual',
  from_date DATE NOT NULL,
  to_date DATE NOT NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  decided_by BIGINT UNSIGNED NULL,
  decided_at DATETIME NULL,
  decision_note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_leave_user (user_id, status),
  CONSTRAINT fk_leave_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE announcements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(190) NOT NULL,
  body TEXT NOT NULL,
  audience ENUM('all','students','teachers','coordinators') NOT NULL DEFAULT 'all',
  class_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  status ENUM('draft','published') NOT NULL DEFAULT 'published',
  publish_at DATETIME NOT NULL,
  expires_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_ann_pub (status, publish_at),
  CONSTRAINT fk_ann_class FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  body VARCHAR(500) NOT NULL,
  type VARCHAR(40) NOT NULL,
  data TEXT NULL,
  is_read TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  pushed_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_notif_user (user_id, is_read, id),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  device_uid VARCHAR(100) NOT NULL,
  name VARCHAR(150) NULL,
  platform VARCHAR(30) NULL,
  app_version VARCHAR(30) NULL,
  fcm_token VARCHAR(512) NULL,
  last_ip VARCHAR(45) NULL,
  last_seen_at DATETIME NULL,
  status ENUM('active','blocked') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  UNIQUE KEY uq_device (user_id, device_uid),
  CONSTRAINT fk_device_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  device_id BIGINT UNSIGNED NULL,
  token_hash CHAR(64) NOT NULL,
  family_id CHAR(32) NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  replaced_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(190) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_session_token (token_hash),
  KEY ix_session_user (user_id, revoked_at),
  KEY ix_session_family (family_id),
  CONSTRAINT fk_session_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_session_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  version_name VARCHAR(30) NOT NULL,
  version_code INT NOT NULL,
  release_notes TEXT NULL,
  is_mandatory TINYINT NOT NULL DEFAULT 0,
  file_id BIGINT UNSIGNED NULL,
  sha256 CHAR(64) NULL,
  size_bytes BIGINT UNSIGNED NULL,
  status ENUM('draft','published','withdrawn') NOT NULL DEFAULT 'draft',
  published_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_appver_code (version_code),
  CONSTRAINT fk_appver_file FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(60) NULL,
  entity_id VARCHAR(40) NULL,
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_audit_user (user_id, created_at),
  KEY ix_audit_entity (entity, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
  skey VARCHAR(100) NOT NULL,
  svalue TEXT NULL,
  updated_at DATETIME NULL,
  PRIMARY KEY (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
  rkey VARCHAR(190) NOT NULL,
  window_start INT NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  PRIMARY KEY (rkey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

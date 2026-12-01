<?php
declare(strict_types=1);

if (!defined('UNI_PRIVATE')) {
    define('UNI_PRIVATE', dirname(__DIR__));
}
require_once __DIR__ . '/Core.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Qr.php';
require_once __DIR__ . '/Export.php';
require_once __DIR__ . '/Files.php';
require_once __DIR__ . '/Notify.php';
require_once __DIR__ . '/Grades.php';
require_once __DIR__ . '/Timetable.php';
require_once __DIR__ . '/Attendance.php';
require_once __DIR__ . '/Resources.php';
require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Controllers/AuthCtl.php';
require_once __DIR__ . '/Controllers/AdminCtl.php';
require_once __DIR__ . '/Controllers/AcademicCtl.php';
require_once __DIR__ . '/Controllers/LearningCtl.php';
require_once __DIR__ . '/App.php';

\Uni\Env::load(UNI_PRIVATE . '/.env');
date_default_timezone_set(\Uni\Env::get('TIMEZONE', 'Asia/Karachi') ?: 'Asia/Karachi');

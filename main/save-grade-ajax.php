<?php
session_start();
require_once __DIR__ . '/../db.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, "utf8mb4");

header("Content-Type: application/json; charset=UTF-8");

try {

    if (empty($_SESSION['instructor_id'])) {
        throw new Exception("Session expired.");
    }

    if ($_SERVER["REQUEST_METHOD"] != "POST") {
        throw new Exception("Invalid request.");
    }

    $student_id = intval($_POST['student_id'] ?? 0);
    $course = strtoupper(trim($_POST['course'] ?? ""));
    $subject = trim($_POST['subject'] ?? "");

    if ($student_id <= 0)
        throw new Exception("Invalid student.");

    if ($course == "")
        throw new Exception("Course is required.");

    if ($subject == "")
        throw new Exception("Subject is required.");

    function grade($value)
    {
        if ($value === "" || $value === null)
            return null;

        if (!is_numeric($value))
            throw new Exception("Invalid grade.");

        $value = round(floatval($value), 2);

        if ($value < 1 || $value > 5)
            throw new Exception("Grades must be between 1.00 and 5.00.");

        return $value;
    }

    $prelim = grade($_POST['prelim'] ?? null);
    $midterm = grade($_POST['midterm'] ?? null);
    $prefinal = grade($_POST['prefinal'] ?? null);
    $finals = grade($_POST['finals'] ?? null);

    // Verify student exists
    $check = mysqli_prepare($conn,
        "SELECT id
         FROM students
         WHERE id=?
         LIMIT 1");

    mysqli_stmt_bind_param($check,"i",$student_id);

    mysqli_stmt_execute($check);

    mysqli_stmt_store_result($check);

    if(mysqli_stmt_num_rows($check)==0){
        throw new Exception("Student not found.");
    }

    mysqli_stmt_close($check);

    $average = null;
    $remarks = null;

    if(
        $prelim!==null &&
        $midterm!==null &&
        $prefinal!==null &&
        $finals!==null
    ){

        $average = round(
            ($prelim+$midterm+$prefinal+$finals)/4,
            2
        );

        $remarks = ($average<=3.00)
            ? "Passed"
            : "Failed";

    }

    $sql = "

INSERT INTO grades
(
student_id,
course,
subject,
prelim,
midterm,
prefinal,
finals,
average,
remarks,
recorded_at
)

VALUES

(
?,
?,
?,
?,
?,
?,
?,
?,
?,
NOW()
)

ON DUPLICATE KEY UPDATE

course=VALUES(course),
prelim=VALUES(prelim),
midterm=VALUES(midterm),
prefinal=VALUES(prefinal),
finals=VALUES(finals),
average=VALUES(average),
remarks=VALUES(remarks),
recorded_at=NOW()

";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(

        $stmt,

        "issddddds",

        $student_id,
        $course,
        $subject,
        $prelim,
        $midterm,
        $prefinal,
        $finals,
        $average,
        $remarks

    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_close($stmt);

    echo json_encode([

        "success"=>true,
        "average"=>$average,
        "remarks"=>$remarks,
        "recorded_at"=>date("M d, Y h:i A")

    ]);

}catch(Exception $e){

    echo json_encode([

        "success"=>false,
        "message"=>$e->getMessage()

    ]);

}
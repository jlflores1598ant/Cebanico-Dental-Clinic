<?php
session_start();
date_default_timezone_set("Asia/Manila");
mysqli_report(MYSQLI_REPORT_OFF);
require_once "db_connect.php";
require_once "booking-helpers.php";

sendNoCacheHeaders();

// Dedicated Make.com webhook for appointment creation, verification, updates, and cancellations
$webhookUrl = "https://hook.eu1.make.com/2fclldv8qyafokwo62upwq3oxrwbusuk";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: appointment.php");
    exit;
}

// Bookings are only accepted from a signed-in patient; their details come from sign-up
if (!isset($_SESSION["patient"]) || !is_array($_SESSION["patient"]) || empty($_SESSION["patient"]["email"])) {
    header("Location: signin.php");
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
    $_SESSION["booking_errors"] = ["Database connection failed. Please try again later."];
    header("Location: appointment.php");
    exit;
}

function tableHasColumn(mysqli $conn, string $table, string $column): bool
{
    $safeTable  = preg_replace("/[^a-zA-Z0-9_]/", "", $table);
    $safeColumn = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeColumn}'");
    if ($res instanceof mysqli_result) {
        $exists = $res->num_rows > 0;
        $res->free();
        return $exists;
    }
    return false;
}

function sendAppointmentWebhook(string $webhookUrl, array $payload): void
{
    if (empty($webhookUrl)) {
        return;
    }

    $ch = curl_init($webhookUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            "Content-Type: application/json",
            "Accept: application/json"
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// Name, email and contact number are taken from the signed-in account (provided during sign-up),
// so the booking form only asks for services and time.
$patientSession   = $_SESSION["patient"];
$fullName         = trim((string)($patientSession["username"] ?? ""));
$email            = strtolower(trim((string)($patientSession["email"] ?? "")));
$contactNumber    = preg_replace("/[^0-9]/", "", (string)($patientSession["contact_number"] ?? ""));
$selectedServices = cleanSelectedServices($_POST["service"] ?? []);
$service          = implode(", ", $selectedServices);
$appointmentDate  = trim($_POST["appointmentDate"] ?? "");
$appointmentTime  = trim($_POST["appointmentTime"] ?? "");
$consent         = isset($_POST["consent"]) ? 1 : 0;

$errors = [];

if ($fullName === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "Your account details are incomplete. Please sign in again.";
}
if (!preg_match("/^09[0-9]{9}$/", $contactNumber)) {
    $errors[] = "Your account has no valid contact number. Please update it in My Profile.";
}
if (empty($selectedServices)) {
    $errors[] = "Please select at least one dental service.";
}
if (!in_array($appointmentTime, CLINIC_TIME_SLOTS, true)) {
    $errors[] = "Please select a valid preferred time slot.";
}

$dateObj = DateTime::createFromFormat("Y-m-d", $appointmentDate);
if (!$dateObj || $dateObj->format("Y-m-d") !== $appointmentDate) {
    $errors[] = "Please select a valid appointment date.";
} else {
    $dateObj->setTime(0, 0, 0);
    $todayObj = new DateTime("today");
    $todayObj->setTime(0, 0, 0);

    $maxYear = (int)date("Y") + 1;
    $maxDate = DateTime::createFromFormat("Y-m-d", $maxYear . "-12-31");
    $maxDate->setTime(0, 0, 0);

    if ($dateObj < $todayObj) {
        $errors[] = "Appointment date cannot be in the past.";
    }
    if ($dateObj > $maxDate) {
        $errors[] = "Appointments can only be booked up to December 31, {$maxYear}.";
    }
    if ((int)$dateObj->format("N") === 4) {
        $errors[] = "Cebanico Dental Clinic is closed on Thursdays.";
    }
}

if ($consent !== 1) {
    $errors[] = "You must agree to the contact consent checkbox.";
}

if (empty($errors)) {
    ensureBookingSchema($conn);
    // Only active (Pending/Confirmed) bookings hold a slot; cancelled slots are free to book again
    if (isSlotTaken($conn, $appointmentDate, $appointmentTime)) {
        $errors[] = "The {$appointmentTime} slot on that day is already booked. Please choose another open time.";
    }
}

if (!empty($errors)) {
    $_SESSION["booking_errors"] = $errors;
    header("Location: appointment.php");
    exit;
}

$dayOfWeek        = $dateObj->format("l");
$prettyDate       = $dateObj->format("l, F j, Y");
$verificationCode = (string)random_int(100000, 999999);
$timeParam        = $appointmentTime;

$hasReqTime      = tableHasColumn($conn, "appointment_requests", "appointment_time");
$hasReqConsGiven = tableHasColumn($conn, "appointment_requests", "consent_given");
$hasReqCons      = tableHasColumn($conn, "appointment_requests", "consent");

$hasApptFullName = tableHasColumn($conn, "appointments", "full_name");
$hasApptTime     = tableHasColumn($conn, "appointments", "appointment_time");
$hasVerifCode    = tableHasColumn($conn, "appointments", "verification_code");
$hasIsVerif      = tableHasColumn($conn, "appointments", "is_verified");

$conn->begin_transaction();

try {
    if ($hasReqTime && $hasReqConsGiven && $hasReqCons) {
        $reqStmt = $conn->prepare(
            "INSERT INTO appointment_requests (full_name, email, contact_number, service, appointment_date, appointment_time, consent_given, consent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$reqStmt) {
            throw new Exception("Prepare failed (requests): " . $conn->error);
        }
        $reqStmt->bind_param("ssssssii", $fullName, $email, $contactNumber, $service, $appointmentDate, $timeParam, $consent, $consent);
    } elseif ($hasReqTime && $hasReqConsGiven) {
        $reqStmt = $conn->prepare(
            "INSERT INTO appointment_requests (full_name, email, contact_number, service, appointment_date, appointment_time, consent_given)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$reqStmt) {
            throw new Exception("Prepare failed (requests): " . $conn->error);
        }
        $reqStmt->bind_param("ssssssi", $fullName, $email, $contactNumber, $service, $appointmentDate, $timeParam, $consent);
    } elseif ($hasReqTime) {
        $reqStmt = $conn->prepare(
            "INSERT INTO appointment_requests (full_name, email, contact_number, service, appointment_date, appointment_time)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        if (!$reqStmt) {
            throw new Exception("Prepare failed (requests): " . $conn->error);
        }
        $reqStmt->bind_param("ssssss", $fullName, $email, $contactNumber, $service, $appointmentDate, $timeParam);
    } elseif ($hasReqCons) {
        $reqStmt = $conn->prepare(
            "INSERT INTO appointment_requests (full_name, email, contact_number, service, appointment_date, consent)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        if (!$reqStmt) {
            throw new Exception("Prepare failed (requests): " . $conn->error);
        }
        $reqStmt->bind_param("sssssi", $fullName, $email, $contactNumber, $service, $appointmentDate, $consent);
    } else {
        $reqStmt = $conn->prepare(
            "INSERT INTO appointment_requests (full_name, email, contact_number, service, appointment_date)
             VALUES (?, ?, ?, ?, ?)"
        );
        if (!$reqStmt) {
            throw new Exception("Prepare failed (requests): " . $conn->error);
        }
        $reqStmt->bind_param("sssss", $fullName, $email, $contactNumber, $service, $appointmentDate);
    }

    if (!$reqStmt->execute()) {
        throw new Exception("Failed to save appointment request: " . $reqStmt->error);
    }
    $requestId = (int)$conn->insert_id;
    $reqStmt->close();

    if ($hasApptFullName && $hasApptTime && $hasVerifCode && $hasIsVerif) {
        $apptStmt = $conn->prepare(
            "INSERT INTO appointments (request_id, full_name, appointment_date, appointment_time, day_of_week, service, verification_code, is_verified, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 'Pending')"
        );
        if (!$apptStmt) {
            throw new Exception("Prepare failed (appointments): " . $conn->error);
        }
        $apptStmt->bind_param("issssss", $requestId, $fullName, $appointmentDate, $timeParam, $dayOfWeek, $service, $verificationCode);
    } elseif ($hasApptTime && $hasVerifCode && $hasIsVerif) {
        $apptStmt = $conn->prepare(
            "INSERT INTO appointments (request_id, appointment_date, appointment_time, day_of_week, service, verification_code, is_verified, status)
             VALUES (?, ?, ?, ?, ?, ?, 0, 'Pending')"
        );
        if (!$apptStmt) {
            throw new Exception("Prepare failed (appointments): " . $conn->error);
        }
        $apptStmt->bind_param("isssss", $requestId, $appointmentDate, $timeParam, $dayOfWeek, $service, $verificationCode);
    } elseif ($hasVerifCode && $hasIsVerif) {
        $apptStmt = $conn->prepare(
            "INSERT INTO appointments (request_id, appointment_date, day_of_week, service, verification_code, is_verified, status)
             VALUES (?, ?, ?, ?, ?, 0, 'Pending')"
        );
        if (!$apptStmt) {
            throw new Exception("Prepare failed (appointments): " . $conn->error);
        }
        $apptStmt->bind_param("issss", $requestId, $appointmentDate, $dayOfWeek, $service, $verificationCode);
    } else {
        $apptStmt = $conn->prepare(
            "INSERT INTO appointments (request_id, appointment_date, day_of_week, service, status)
             VALUES (?, ?, ?, ?, 'Pending')"
        );
        if (!$apptStmt) {
            throw new Exception("Prepare failed (appointments): " . $conn->error);
        }
        $apptStmt->bind_param("isss", $requestId, $appointmentDate, $dayOfWeek, $service);
    }

    if (!$apptStmt->execute()) {
        throw new Exception("Failed to schedule appointment: " . $apptStmt->error);
    }
    $appointmentId = (int)$conn->insert_id;
    $apptStmt->close();

    $conn->commit();

    $refNumber = "CDC-" . str_pad((string)$appointmentId, 4, "0", STR_PAD_LEFT);

    sendAppointmentWebhook($webhookUrl, [
        "event_type"        => "appointment_created",
        "clinic_name"       => "Cebanico Dental Clinic",
        "reference_number"  => $refNumber,
        "appointment_id"    => $appointmentId,
        "request_id"        => $requestId,
        "full_name"         => $fullName,
        "email"             => $email,
        "to_email"          => $email,
        "contact_number"    => $contactNumber,
        "service"           => $service,
        "appointment_date"  => $appointmentDate,
        "appointment_time"  => $timeParam,
        "pretty_date"       => $prettyDate,
        "day_of_week"       => $dayOfWeek,
        "verification_code" => $verificationCode,
        "status"            => "Pending"
    ]);

    $conn->close();
    header("Location: verify-code.php?ref=" . urlencode($refNumber) . "&sent=1");
    exit;
} catch (Throwable $e) {
    $conn->rollback();
    $conn->close();
    $_SESSION["booking_errors"] = [$e->getMessage()];
    header("Location: appointment.php");
    exit;
}
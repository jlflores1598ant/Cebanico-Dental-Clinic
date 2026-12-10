<?php
// Shared booking helpers: services, fixed clinic time slots, slot availability,
// and no-cache headers for pages with sensitive information.

const CLINIC_SERVICES = [
    "Consultation",
    "Oral Prophylaxis (Cleaning)",
    "Tooth Extraction (Bunot)",
    "Tooth Restoration (Pasta)",
    "Dentures (Pustiso)",
    "Teeth Whitening",
    "Braces Installation",
    "Braces Adjustment",
    "EMAX Crown",
    "Root Canal Treatment",
    "Fixed Bridge - Tooth Preparation"
];

const CLINIC_TIME_SLOTS = [
    "10:00 AM",
    "11:00 AM",
    "12:00 PM",
    "1:00 PM",
    "2:00 PM",
    "3:00 PM",
    "4:00 PM",
    "5:00 PM"
];

/**
 * Prevents the browser from caching pages with login credentials or patient data,
 * so pressing Back after logging in/out re-requests the page instead of showing a stale copy.
 */
function sendNoCacheHeaders(): void
{
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");
    header("Expires: 0");
}

function bookingTableHasColumn(mysqli $conn, string $table, string $column): bool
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

/**
 * Makes sure the columns needed for time-slot booking and multi-service bookings exist.
 */
function ensureBookingSchema(mysqli $conn): void
{
    if (!bookingTableHasColumn($conn, "appointments", "appointment_time")) {
        $conn->query("ALTER TABLE `appointments` ADD COLUMN `appointment_time` VARCHAR(20) NOT NULL DEFAULT '' AFTER `appointment_date`");
    }

    // Multiple services are stored comma-separated, so widen the service columns if needed
    foreach (["appointments", "appointment_requests"] as $table) {
        $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE 'service'");
        if ($res instanceof mysqli_result) {
            $col = $res->fetch_assoc();
            $res->free();
            if ($col && preg_match("/varchar\((\d+)\)/i", (string)$col["Type"], $m) && (int)$m[1] < 500) {
                $conn->query("ALTER TABLE `{$table}` MODIFY `service` VARCHAR(500) NOT NULL");
            }
        }
    }
}

/**
 * Returns a map of "Y-m-d" => [time, ...] for every slot currently held by an active booking.
 * A cancelled appointment simply stops appearing here, so its exact slot opens up again.
 * No other appointment is moved: every booking keeps its own date and time.
 */
function getBookedSlotsMap(mysqli $conn, int $excludeAppointmentId = 0): array
{
    $map = [];
    if (!bookingTableHasColumn($conn, "appointments", "appointment_time")) {
        return $map;
    }

    $stmt = $conn->prepare(
        "SELECT appointment_date, appointment_time
         FROM appointments
         WHERE appointment_date >= CURDATE()
           AND status IN ('Pending', 'Confirmed')
           AND appointment_id <> ?"
    );
    if (!$stmt) {
        return $map;
    }
    $stmt->bind_param("i", $excludeAppointmentId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $time = trim((string)$row["appointment_time"]);
        if ($time === "") {
            continue;
        }
        $map[(string)$row["appointment_date"]][] = $time;
    }
    $stmt->close();
    return $map;
}

function isSlotTaken(mysqli $conn, string $date, string $time, int $excludeAppointmentId = 0): bool
{
    if (!bookingTableHasColumn($conn, "appointments", "appointment_time")) {
        return false;
    }
    $stmt = $conn->prepare(
        "SELECT 1 FROM appointments
         WHERE appointment_date = ?
           AND appointment_time = ?
           AND status IN ('Pending', 'Confirmed')
           AND appointment_id <> ?
         LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param("ssi", $date, $time, $excludeAppointmentId);
    $stmt->execute();
    $taken = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $taken;
}

/**
 * Validates posted service[] values and returns the clean list (in the clinic's order).
 */
function cleanSelectedServices($posted): array
{
    if (!is_array($posted)) {
        $posted = $posted === null || $posted === "" ? [] : [$posted];
    }
    $posted = array_map(static fn($s) => trim((string)$s), $posted);
    return array_values(array_filter(CLINIC_SERVICES, static fn($s) => in_array($s, $posted, true)));
}

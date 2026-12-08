<?php
/* Pending requests share times; only an approved appointment reserves time.
 * Pending and approved appointments expire automatically at midnight (South African
 * time) after their date: see appointment_expire_past(). Completed, cancelled and
 * declined appointments are never changed, and nothing is deleted (history stays). */
require_once __DIR__ . '/notify.php';

function appointment_interval(array $appointment, int $minutes): array
{
    $seconds = static function (string $time): int {
        $parts = array_map('intval', explode(':', $time));
        return $parts[0] * 3600 + ($parts[1] ?? 0) * 60 + ($parts[2] ?? 0);
    };
    $start = $seconds($appointment['start_time']);
    $end = !empty($appointment['end_time']) ? $seconds($appointment['end_time']) : 0;
    return [$start, $end > $start ? $end : $start + $minutes * 60];
}

function appointment_overlaps(array $left, array $right, int $minutes): bool
{
    [$start, $end] = appointment_interval($left, $minutes);
    [$otherStart, $otherEnd] = appointment_interval($right, $minutes);
    return $start < $otherEnd && $end > $otherStart;
}

function appointment_begin(PDO $pdo): void
{
    // Day rows serialize competing changes. Fresh reads also see customers who
    // registered while approval waited, and avoid locking gaps on other dates.
    // This applies only to the next transaction, not other website workflows.
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}

/* Lock an actual day row, including when that day has no appointments yet.
 * Every booking/status/cancellation uses this lock before locking appointments. */
function appointment_lock_day(PDO $pdo, string $date): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Appointment schedule locks require a transaction.');
    }
    $pdo->prepare('INSERT INTO appointment_schedule_days (appointment_date) VALUES (?)
        ON DUPLICATE KEY UPDATE appointment_date = VALUES(appointment_date)')->execute([$date]);
    $query = $pdo->prepare('SELECT * FROM appointments WHERE appointment_date = ? ORDER BY appointment_id FOR UPDATE');
    $query->execute([$date]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function appointment_reserved_slots(PDO $pdo, string $date, array $slots, int $minutes): array
{
    $query = $pdo->prepare("SELECT start_time, end_time FROM appointments
        WHERE appointment_date = ? AND status IN ('Confirmed', 'Completed')");
    $query->execute([$date]);
    $booked = $query->fetchAll(PDO::FETCH_ASSOC);
    $reserved = [];
    foreach ($slots as $slot) {
        foreach ($booked as $appointment) {
            if (appointment_overlaps(['start_time' => $slot], $appointment, $minutes)) {
                $reserved[] = $slot;
                break;
            }
        }
    }
    return $reserved;
}

/* Customer booking limits: one active (Pending or Confirmed) appointment per day,
 * and at most this many upcoming active appointments in total. */
const APPOINTMENT_MAX_UPCOMING = 3;

/* The customer's own active appointment on a date (or null) and how many upcoming
 * active appointments they have. Used by the page to explain the limits up front. */
function appointment_customer_limits(PDO $pdo, int $userId, string $date): array
{
    $query = $pdo->prepare("SELECT appointment_id, appointment_type, TIME_FORMAT(start_time, '%H:%i') AS start_time, status
        FROM appointments WHERE user_id = ? AND appointment_date = ? AND status IN ('Pending', 'Confirmed')
        ORDER BY start_time LIMIT 1");
    $query->execute([$userId, $date]);
    $sameDay = $query->fetch(PDO::FETCH_ASSOC) ?: null;

    $query = $pdo->prepare("SELECT COUNT(*) FROM appointments
        WHERE user_id = ? AND appointment_date >= ? AND status IN ('Pending', 'Confirmed')");
    $query->execute([$userId, sa_today()]);

    return ['same_day' => $sameDay, 'upcoming' => (int) $query->fetchColumn()];
}

/* The page checks the configured service, date, hours and notes before calling. */
function appointment_request(PDO $pdo, int $userId, string $type, string $date, string $slot, int $minutes, string $notes): int
{
    $end = (new DateTimeImmutable("$date $slot"))->modify("+$minutes minutes")->format('H:i:s');
    $request = ['start_time' => $slot, 'end_time' => $end];
    appointment_begin($pdo);
    try {
        // Lock the customer's row first so two requests from the same customer on
        // different days cannot both slip under the limits at the same moment.
        $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$userId]);
        $limits = appointment_customer_limits($pdo, $userId, $date);
        if ($limits['same_day']) {
            $mine = $limits['same_day'];
            throw new DomainException('You already have an appointment on ' . date('l j F', strtotime($date))
                . ' (' . $mine['appointment_type'] . ' at ' . $mine['start_time'] . ', ' . strtolower($mine['status']) . ').'
                . ' You can book one appointment per day. Cancel that one first if you would like a different time.');
        }
        if ($limits['upcoming'] >= APPOINTMENT_MAX_UPCOMING) {
            throw new DomainException('You already have ' . APPOINTMENT_MAX_UPCOMING . ' upcoming appointments (pending or confirmed).'
                . ' Please cancel one, or wait until one has taken place, before booking another.');
        }
        foreach (appointment_lock_day($pdo, $date) as $appointment) {
            if (in_array($appointment['status'], ['Confirmed', 'Completed'], true)
                && appointment_overlaps($request, $appointment, $minutes)) {
                throw new DomainException('That time has already been approved for another appointment. Please choose another time.');
            }
            if ((int) $appointment['user_id'] === $userId
                && in_array($appointment['status'], ['Pending', 'Confirmed'], true)
                && appointment_interval($request, $minutes) === appointment_interval($appointment, $minutes)) {
                throw new DomainException('You already have a request for this time. You can check its status under My appointments or choose another time.');
            }
        }
        $pdo->prepare("INSERT INTO appointments
            (user_id, appointment_type, appointment_date, start_time, end_time, status, notes)
            VALUES (?, ?, ?, ?, ?, 'Pending', ?)")->execute([$userId, $type, $date, $slot, $end, $notes !== '' ? $notes : null]);
        $id = (int) $pdo->lastInsertId();
        notify_appointment_requested($pdo, $id);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

/*
 * Expire Pending/Confirmed appointments whose date has passed (from 00:00 SA time the
 * next day). Runs on page loads (includes/db.php) because the host has no cron.
 * It is one indexed UPDATE, so it is cheap. Returns the number expired.
 */
function appointment_expire_past(PDO $pdo): int
{
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    try {
        $stmt = $pdo->prepare("UPDATE appointments SET expired_from = status, status = 'Expired'
            WHERE status IN ('Pending', 'Confirmed') AND appointment_date < ?");
        $stmt->execute([sa_today()]);
        $done = $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('Appointment expiry failed: ' . $e->getMessage());
        $done = 0;
    }
    return $done;
}

/* Customer-facing name for a status. */
function appointment_status_label(string $status): string
{
    return ['Rejected' => 'Declined'][$status] ?? $status;
}

function appointment_admin_update(PDO $pdo, int $id, string $status, string $message, int $minutes): array
{
    // An approved appointment that expired can still be recorded as Completed afterwards.
    $transitions = ['Pending' => ['Confirmed', 'Rejected'], 'Confirmed' => ['Completed', 'Cancelled'], 'Expired' => ['Completed']];
    $message = trim($message);
    if (!in_array($status, ['Confirmed', 'Rejected', 'Completed', 'Cancelled'], true)) {
        throw new DomainException("That change isn't allowed for this appointment.");
    }
    if (in_array($status, ['Rejected', 'Cancelled'], true) && mb_strlen($message) < 5) {
        throw new DomainException('Please give the customer a short reason (it is included in their notification).');
    }
    if (mb_strlen($message) > 500) {
        throw new DomainException('The message can be at most 500 characters.');
    }

    appointment_begin($pdo);
    try {
        $query = $pdo->prepare('SELECT appointment_date FROM appointments WHERE appointment_id = ?');
        $query->execute([$id]);
        $date = $query->fetchColumn();
        if (!$date) { throw new DomainException('This appointment could not be found.'); }
        $appointments = appointment_lock_day($pdo, $date);
        $selected = null;
        foreach ($appointments as $appointment) {
            if ((int) $appointment['appointment_id'] === $id) { $selected = $appointment; break; }
        }
        if (!$selected) { throw new DomainException('This appointment could not be found.'); }
        if ($selected['status'] === $status) {
            $pdo->commit();
            return ['changed' => false, 'declined' => 0];
        }
        if (!in_array($status, $transitions[$selected['status']] ?? [], true)
            || ($selected['status'] === 'Expired' && ($selected['expired_from'] ?? '') !== 'Confirmed')) {
            throw new DomainException("That change isn't allowed for this appointment. Please refresh to see its current status.");
        }
        if ($status === 'Confirmed') {
            foreach ($appointments as $appointment) {
                if ((int) $appointment['appointment_id'] !== $id
                    && in_array($appointment['status'], ['Confirmed', 'Completed'], true)
                    && appointment_overlaps($selected, $appointment, $minutes)) {
                    throw new DomainException('Another appointment has already been approved for this time. Please decline this request or choose a different appointment.');
                }
            }
        }
        $update = $pdo->prepare('UPDATE appointments SET status = ?, admin_note = ? WHERE appointment_id = ?');
        $update->execute([$status, $message !== '' ? $message : null, $id]);
        notify_appointment_status($pdo, $id, $status, $message);

        $declined = 0;
        if ($status === 'Confirmed') {
            $reason = 'Lelo has approved another appointment that overlaps this time. Please request a different time.';
            foreach ($appointments as $appointment) {
                $otherId = (int) $appointment['appointment_id'];
                if ($otherId !== $id && $appointment['status'] === 'Pending'
                    && appointment_overlaps($selected, $appointment, $minutes)) {
                    $update->execute(['Rejected', $reason, $otherId]);
                    notify_appointment_status($pdo, $otherId, 'Rejected', $reason);
                    ++$declined;
                }
            }
        }
        $pdo->commit();
        return ['changed' => true, 'declined' => $declined];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function appointment_customer_cancel(PDO $pdo, int $id, int $userId): bool
{
    appointment_begin($pdo);
    try {
        $query = $pdo->prepare('SELECT appointment_date FROM appointments WHERE appointment_id = ? AND user_id = ?');
        $query->execute([$id, $userId]);
        $date = $query->fetchColumn();
        $changed = false;
        if ($date) {
            appointment_lock_day($pdo, $date);
            $query = $pdo->prepare("UPDATE appointments SET status = 'Cancelled'
                WHERE appointment_id = ? AND user_id = ? AND status IN ('Pending', 'Confirmed') AND appointment_date >= ?");
            $query->execute([$id, $userId, sa_today()]);
            $changed = $query->rowCount() > 0;
            if ($changed) { notify_appointment_customer_cancelled($pdo, $id); }
        }
        $pdo->commit();
        return $changed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

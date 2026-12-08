<?php
require_once "../includes/admin_auth.php";

if (!isset($conn) || $conn->connect_error) {
    die("Database connection not found.");
}

/*
|--------------------------------------------------------------------------
| Update appointment status
|--------------------------------------------------------------------------
*/

require_once "../includes/appointments.php";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_status"])) {

    $appointment_id = (int) ($_POST["appointment_id"] ?? 0);
    $status = is_string($_POST["status"] ?? null) ? $_POST["status"] : "";
    $message = is_string($_POST["message"] ?? null) ? trim($_POST["message"]) : "";
    $cfg = require __DIR__ . '/../includes/config.php';
    try {
        $outcome = appointment_admin_update($pdo, $appointment_id, $status, $message, (int) $cfg['appointment_minutes']);
        if (!$outcome['changed']) {
            flash('success', 'This appointment already has that status. No additional notifications were sent.');
        } else {
            $label = $status === 'Rejected' ? 'declined' : strtolower($status);
            $summary = 'Appointment ' . $label . '.';
            if ($outcome['declined'] > 0) {
                $summary .= ' ' . $outcome['declined'] . ' competing request(s) automatically declined.';
            }
            flash('success', $summary . ' Customer notifications were saved and emails queued.');
        }
    } catch (DomainException $error) {
        flash('error', $error->getMessage());
    }

    header("Location: appointments.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| Get appointments
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        a.appointment_id,
        a.user_id,
        u.first_name,
        u.last_name,
        u.email,
        a.admin_note,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.appointment_type,
        a.status,
        a.expired_from,
        a.notes
    FROM appointments a
    JOIN users u ON u.user_id = a.user_id
    ORDER BY FIELD(a.status, 'Pending', 'Confirmed') DESC, a.appointment_date DESC, a.start_time DESC
";

$result = $conn->query($sql);

if (!$result) {
    die("Could not load appointments: " . $conn->error);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Appointments | Beautified By Lelo</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f7f7f7;
            color: #222;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 250px;
            height: 100vh;
            background: #111;
            color: white;
            padding-top: 25px;
        }

        .logo {
            font-size: 25px;
            font-weight: bold;
            padding: 0 25px 35px;
        }

        .sidebar a {
            display: block;
            padding: 18px 25px;
            color: white;
            text-decoration: none;
            font-size: 17px;
        }

        .sidebar a:hover {
            background: #2b2b2b;
        }

        .sidebar a.active {
            background: #2b2b2b;
        }

        /* MAIN */

        .main {
            margin-left: 250px;
            padding: 40px;
        }

        .page-header {
            margin-bottom: 30px;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 32px;
        }

        .page-header p {
            margin: 0;
            color: #666;
        }

        /* CARD */

        .card {
            background: white;
            border-radius: 18px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.06);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 25px;
        }

        /* TABLE */

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }

        th {
            background: #f2f2f2;
            text-align: left;
            padding: 16px;
            font-size: 15px;
        }

        td {
            padding: 16px;
            border-bottom: 1px solid #e5e5e5;
            vertical-align: middle;
        }

        tr:hover {
            background: #fafafa;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .confirmed {
            background: #d9f2df;
            color: #1f6b32;
        }

        .completed {
            background: #d9eaf7;
            color: #1d5276;
        }

        .expired {
            background: #ececec;
            color: #555;
        }

        .cancelled, .rejected {
            background: #f8d7da;
            color: #842029;
        }

        /* ACTIONS */

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        button {
            border: none;
            border-radius: 8px;
            padding: 9px 13px;
            cursor: pointer;
            font-size: 13px;
        }

        .confirm-btn {
            background: #111;
            color: white;
        }

        .complete-btn {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancel-btn {
            background: #f1f1f1;
            color: #842029;
        }

        button:hover {
            opacity: 0.85;
        }

        .notes {
            max-width: 250px;
            line-height: 1.5;
            color: #555;
        }

        .no-appointments {
            text-align: center;
            padding: 50px;
            color: #777;
        }

        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {
                width: 200px;
            }

            .main {
                margin-left: 200px;
                padding: 25px;
            }

        }

    </style>

</head>

<body class="bbl-admin">

<!-- SIDEBAR -->

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>


<!-- MAIN CONTENT -->

<div class="main">

    <div class="page-header">

        <h1>Appointments</h1>

        <p>
            Requests stay pending until you approve them. Approving one automatically declines other pending requests that overlap its time and notifies those customers.
        </p>

    </div>


    <?php foreach (flash_take() as $m): ?>
        <div role="alert" style="padding:12px 16px;border-radius:10px;margin-bottom:20px;background:<?php echo $m["type"] === "error" ? "#f8d7da" : "#d9f2df"; ?>;color:<?php echo $m["type"] === "error" ? "#842029" : "#1f6b32"; ?>">
            <?php echo htmlspecialchars($m["message"]); ?>
        </div>
    <?php endforeach; ?>

    <div class="card">

        <h2>All Appointments</h2>

        <div class="table-container">

            <?php if ($result->num_rows > 0): ?>

                <table>

                    <thead>

                        <tr>

                            <th>ID</th>

                            <th>Customer</th>

                            <th>Date</th>

                            <th>Time</th>

                            <th>Appointment Type</th>

                            <th>Notes</th>

                            <th>Status</th>

                            <th>Actions</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php while ($appointment = $result->fetch_assoc()): ?>

                        <?php

                        $status = $appointment["status"] ?? "Pending";

                        $status_class = strtolower($status);

                        ?>

                        <tr id="appointment-<?= (int) $appointment["appointment_id"] ?>">

                            <td>
                                #<?php echo htmlspecialchars($appointment["appointment_id"]); ?>
                            </td>


                            <td>

                                <strong><?php echo htmlspecialchars($appointment["first_name"] . " " . $appointment["last_name"]); ?></strong><br>
                                <small><?php echo htmlspecialchars($appointment["email"]); ?></small>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    date(
                                        "d M Y",
                                        strtotime($appointment["appointment_date"])
                                    )
                                );

                                ?>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    date(
                                        "H:i",
                                        strtotime($appointment["start_time"])
                                    )
                                );

                                ?>

                                <?php if (!empty($appointment["end_time"])): ?>

                                    -

                                    <?php

                                    echo htmlspecialchars(
                                        date(
                                            "H:i",
                                            strtotime($appointment["end_time"])
                                        )
                                    );

                                    ?>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php
                                echo htmlspecialchars(
                                    $appointment["appointment_type"]
                                );
                                ?>

                            </td>


                            <td class="notes">

                                <?php

                                if (!empty($appointment["notes"])) {

                                    echo htmlspecialchars(
                                        $appointment["notes"]
                                    );

                                } else {

                                    echo "No notes";

                                }

                                ?>

                            </td>


                            <td>

                                <span class="status <?php echo $status_class; ?>">

                                    <?php
                                    echo htmlspecialchars(appointment_status_label($status));
                                    if ($status === 'Expired') {
                                        echo '<br><small style="font-weight:normal">was ' . htmlspecialchars(strtolower(appointment_status_label($appointment['expired_from'] ?: 'Pending'))) . '</small>';
                                    }
                                    ?>

                                </span>

                            </td>


                            <td>

                                <?php if ($status === "Pending" || $status === "Confirmed"): ?>
                                <form method="POST" class="actions" style="flex-direction:column;align-items:stretch;min-width:230px">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="appointment_id" value="<?php echo (int) $appointment["appointment_id"]; ?>">
                                    <textarea name="message" rows="2" maxlength="500" placeholder="Message / reason for the customer (required to decline or cancel)" style="padding:8px;border:1px solid #ccc;border-radius:8px;font:inherit;font-size:13px"></textarea>
                                    <div class="actions">
                                        <?php if ($status === "Pending"): ?>
                                            <button type="submit" name="update_status" value="1" class="confirm-btn" onclick="this.form.querySelector('[name=status]').value='Confirmed'">Approve</button>
                                            <button type="submit" name="update_status" value="1" class="cancel-btn" onclick="this.form.querySelector('[name=status]').value='Rejected'">Decline</button>
                                        <?php else: ?>
                                            <button type="submit" name="update_status" value="1" class="complete-btn" onclick="this.form.querySelector('[name=status]').value='Completed'">Complete</button>
                                            <button type="submit" name="update_status" value="1" class="cancel-btn" onclick="this.form.querySelector('[name=status]').value='Cancelled'">Cancel</button>
                                        <?php endif; ?>
                                    </div>
                                    <input type="hidden" name="status" value="">
                                </form>
                                <small>A website notification and email are queued for the customer. Approval also declines overlapping pending requests.</small>
                            <?php elseif ($status === "Expired" && ($appointment["expired_from"] ?? "") === "Confirmed"): ?>
                                <form method="POST" class="actions">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="appointment_id" value="<?php echo (int) $appointment["appointment_id"]; ?>">
                                    <input type="hidden" name="status" value="Completed">
                                    <input type="hidden" name="message" value="">
                                    <button type="submit" name="update_status" value="1" class="complete-btn">Mark completed</button>
                                </form>
                                <small>Expired automatically after the date. If the appointment took place, you can still record it as completed.</small>
                            <?php elseif (!empty($appointment["admin_note"])): ?>
                                <small>Message sent: <?php echo htmlspecialchars($appointment["admin_note"]); ?></small>
                            <?php else: ?>
                                <small>No further actions</small>
                            <?php endif; ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                    </tbody>

                </table>

            <?php else: ?>

                <div class="no-appointments">

                    <h3>No appointments yet</h3>

                    <p>
                        Customer appointments will appear here.
                    </p>

                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>

</html>

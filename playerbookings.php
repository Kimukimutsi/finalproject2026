<?php
// Database connection (SQL Server via sqlsrv)
$serverName = "LAPTOP-INNVJ0IA\\SQLEXPRESS";
$connectionOptions = [
    "Database" => "DLSU2",
    "Uid" => "",
    "PWD" => ""
];
$conn = sqlsrv_connect($serverName, $connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

$postedUserId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
$playerName   = trim($_POST['fullname'] ?? '') !== '' ? trim($_POST['fullname']) : 'Player';
$playerEmail  = trim($_POST['email'] ?? '');
$playerSkill  = trim($_POST['skillLevel'] ?? '') !== '' ? trim($_POST['skillLevel']) : 'Intermediate';
$viewFilter   = isset($_POST['view_filter']) && in_array($_POST['view_filter'], ['all', 'courts', 'openplays'], true)
    ? $_POST['view_filter']
    : 'all';

if ($postedUserId <= 0 && $playerEmail !== '') {
    $user_query = sqlsrv_query($conn, "SELECT TOP 1 user_id, full_name, skill_level FROM dbo.USERS WHERE email = ?", [$playerEmail]);
    $uRow  = ($user_query !== false) ? sqlsrv_fetch_array($user_query, SQLSRV_FETCH_ASSOC) : null;
    if (is_array($uRow)) {
        $postedUserId = (int) ($uRow['user_id'] ?? 0);
        if (trim($_POST['fullname'] ?? '') === '' && !empty($uRow['full_name'])) {
            $playerName = (string) $uRow['full_name'];
        }
        if (trim($_POST['skillLevel'] ?? '') === '' && !empty($uRow['skill_level'])) {
            $playerSkill = (string) $uRow['skill_level'];
        }
    }
}

$bookingMessage = '';
$bookingMessageType = 'info';

//$_POST actions to cancel a reserved court or leave a joined open play
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['manage_action'], $_POST['item_id'])) {
    $manageAction = $_POST['manage_action'];
    $itemId       = (int) $_POST['item_id'];

    if ($manageAction === 'cancel_court' && $itemId > 0) {
        $cancel_booking_query = sqlsrv_query(
            $conn,
            "UPDATE dbo.COURT_BOOKINGS SET status = 'Cancelled' WHERE booking_id = ? AND player_id = ?",
            [$itemId, $postedUserId]
        );
        if ($cancel_booking_query !== false) {
            $bookingMessage = 'Court reservation cancelled.';
            $bookingMessageType = 'warning';
        }
    } elseif ($manageAction === 'leave_openplay' && $itemId > 0) {
        $registration_query = sqlsrv_query(
            $conn,
            "SELECT reg_id, session_id FROM dbo.OPEN_PLAY_REGISTRATIONS WHERE reg_id = ? AND player_id = ?",
            [$itemId, $postedUserId]
        );
        $regRow = ($registration_query !== false) ? sqlsrv_fetch_array($registration_query, SQLSRV_FETCH_ASSOC) : null;
        if (is_array($regRow)) {
            $sid = (int) ($regRow['session_id'] ?? 0);
            $update_reg_query = sqlsrv_query($conn, "UPDATE dbo.OPEN_PLAY_REGISTRATIONS SET status = 'Left' WHERE reg_id = ?", [$itemId]);
            if ($update_reg_query !== false && $sid > 0) {
                $session_query = sqlsrv_query($conn, "SELECT total_slots, status FROM dbo.OPEN_PLAY_SESSIONS WHERE session_id = ?", [$sid]);
                $sesRow  = ($session_query !== false) ? sqlsrv_fetch_array($session_query, SQLSRV_FETCH_ASSOC) : null;
                $used_slots_query = sqlsrv_query($conn, "SELECT COALESCE(SUM(COALESCE(slots_booked, 1)), 0) AS used_slots FROM dbo.OPEN_PLAY_REGISTRATIONS WHERE session_id = ? AND status = 'Joined'", [$sid]);
                $sumRow  = ($used_slots_query !== false) ? sqlsrv_fetch_array($used_slots_query, SQLSRV_FETCH_ASSOC) : null;
                $usedNow = is_array($sumRow) ? (int) ($sumRow['used_slots'] ?? 0) : 0;
                $totNow  = is_array($sesRow) ? (int) ($sesRow['total_slots'] ?? 4) : 4;
                if ($usedNow < $totNow && strtolower((string) ($sesRow['status'] ?? '')) === 'full') {
                    $reopen_session_query = sqlsrv_query($conn, "UPDATE dbo.OPEN_PLAY_SESSIONS SET status = 'Open' WHERE session_id = ?", [$sid]);
                }
            }
            $bookingMessage = 'You have left the open play session.';
            $bookingMessageType = 'warning';
        }
    }
}


// Load reserved courts (without Open Play / Private label)
$reservedCourts = [];
$rcSql = "SELECT b.booking_id, b.booking_date, b.time_slot, b.slots_booked, b.amount, b.status,
                 c.court_name, c.venue_location
          FROM dbo.COURT_BOOKINGS b
          INNER JOIN dbo.COURTS c ON b.court_id = c.court_id
          WHERE b.player_id = ? AND (b.status IS NULL OR b.status <> 'Cancelled')
          ORDER BY b.booking_date ASC, b.booking_id ASC";
$reserved_courts_query = sqlsrv_query($conn, $rcSql, [$postedUserId]);
if ($reserved_courts_query !== false) {
    while ($rc = sqlsrv_fetch_array($reserved_courts_query, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($rc)) {
            continue;
        }
        $bDate = ($rc['booking_date'] instanceof DateTimeInterface)
            ? $rc['booking_date']->format('M j, Y')
            : (string) ($rc['booking_date'] ?? '');
        $reservedCourts[] = [
            'id'        => (int) ($rc['booking_id'] ?? 0),
            'court'     => (string) ($rc['court_name'] ?? 'Court'),
            'venue'     => (string) ($rc['venue_location'] ?? ''),
            'date'      => $bDate,
            'time_slot' => (string) ($rc['time_slot'] ?? ''),
            'slots'     => max(1, (int) ($rc['slots_booked'] ?? 1)),
            'total'     => '₱' . number_format((float) ($rc['amount'] ?? 0), 2),
            'status'    => (string) ($rc['status'] ?? 'Confirmed')
        ];
    }
}


// Load joined open plays
$joinedOpenPlays = [];
$opSql = "SELECT r.reg_id, COALESCE(r.slots_booked, 1) AS slots_booked, r.status,
                 s.title, s.session_date, s.time_slot, s.venue_court_label,
                 u.full_name AS host_name
          FROM dbo.OPEN_PLAY_REGISTRATIONS r
          INNER JOIN dbo.OPEN_PLAY_SESSIONS s ON r.session_id = s.session_id
          LEFT JOIN dbo.USERS u ON s.manager_id = u.user_id
          WHERE r.player_id = ? AND r.status = 'Joined'
          ORDER BY s.session_date ASC, r.reg_id ASC";
$joined_openplays_query = sqlsrv_query($conn, $opSql, [$postedUserId]);
if ($joined_openplays_query === false) {
    $opSql = "SELECT r.reg_id, 1 AS slots_booked, r.status,
                     s.title, s.session_date, s.time_slot, s.venue_court_label,
                     u.full_name AS host_name
              FROM dbo.OPEN_PLAY_REGISTRATIONS r
              INNER JOIN dbo.OPEN_PLAY_SESSIONS s ON r.session_id = s.session_id
              LEFT JOIN dbo.USERS u ON s.manager_id = u.user_id
              WHERE r.player_id = ? AND r.status = 'Joined'
              ORDER BY s.session_date ASC, r.reg_id ASC";
    $joined_openplays_query = sqlsrv_query($conn, $opSql, [$postedUserId]);
}
if ($joined_openplays_query !== false) {
    while ($op = sqlsrv_fetch_array($joined_openplays_query, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($op)) {
            continue;
        }
        $sDate = ($op['session_date'] instanceof DateTimeInterface)
            ? $op['session_date']->format('M j, Y')
            : (string) ($op['session_date'] ?? '');
        $joinedOpenPlays[] = [
            'id'        => (int) ($op['reg_id'] ?? 0),
            'title'     => (string) ($op['title'] ?? 'Open Play Session'),
            'venue'     => (string) ($op['venue_court_label'] ?? ''),
            'date'      => $sDate,
            'time_slot' => (string) ($op['time_slot'] ?? ''),
            'slots'     => max(1, (int) ($op['slots_booked'] ?? 1)),
            'host'      => (string) ($op['host_name'] ?? 'Manager'),
            'status'    => (string) ($op['status'] ?? 'Joined')
        ];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | My Bookings &amp; Schedule</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">

</head>
<body class="bg-light d-flex flex-column min-vh-100">
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top">
        <div class="container">
            <a class="navbar-brand fw-bold" href="home.html">PickleSTRIKE</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#playerNav" aria-controls="playerNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="playerNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-2">
                    <li class="nav-item"><a class="nav-link" href="home.html">Home</a></li>
                    <li class="nav-item">
                        <form method="POST" action="playerdashboard.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Dashboard</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="openplays.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Open Plays</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="courtrent.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Book Court</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="logout.php" class="d-inline">
                            <button type="submit" class="btn btn-outline-light btn-sm px-3">Log Out</button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <main class="container py-5 flex-grow-1">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h3 fw-bold mb-1">Bookings &amp; Schedule</h1>
                <p class="text-muted mb-0">View your reserved courts and joined open play games for <?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>.</p>
            </div>
        </div>

        <?php if ($bookingMessage !== ''): ?>
            <div class="alert alert-<?php echo htmlspecialchars($bookingMessageType, ENT_QUOTES, 'UTF-8'); ?> shadow-sm mb-4" role="alert">
                <?php echo htmlspecialchars($bookingMessage, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <section class="mb-5">
            <h2 class="h5 fw-bold mb-3">Reserved Courts</h2>
            <div class="card border-0 shadow-sm">
                <div class="list-group list-group-flush">
                    <?php if (empty($reservedCourts)): ?>
                        <div class="list-group-item p-4 text-muted small">No upcoming court reservations.</div>
                    <?php else: ?>
                        <?php foreach ($reservedCourts as $court): ?>
                            <div class="list-group-item p-3 p-md-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <span class="badge bg-primary">Reserved Court</span>
                                        <strong><?php echo htmlspecialchars($court['court'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </div>
                                    <div class="small text-muted">
                                        <?php echo htmlspecialchars($court['date'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($court['time_slot'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo (int) $court['slots']; ?> <?php echo (int) $court['slots'] === 1 ? 'Slot' : 'Slots'; ?>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        <?php echo htmlspecialchars($court['venue'], ENT_QUOTES, 'UTF-8'); ?> &bull; Total: <strong class="text-dark"><?php echo htmlspecialchars($court['total'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </div>
                                </div>
                                <form method="POST" action="playerbookings.php" class="flex-shrink-0">
                                    <input type="hidden" name="item_id" value="<?php echo (int) $court['id']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" name="manage_action" value="cancel_court" class="btn btn-outline-danger btn-sm">Cancel Rental</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section>
            <h2 class="h5 fw-bold mb-3">Joined Open Play Games</h2>
            <div class="card border-0 shadow-sm">
                <div class="list-group list-group-flush">
                    <?php if (empty($joinedOpenPlays)): ?>
                        <div class="list-group-item p-4 text-muted small">No upcoming open play sessions joined.</div>
                    <?php else: ?>
                        <?php foreach ($joinedOpenPlays as $play): ?>
                            <div class="list-group-item p-3 p-md-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <span class="badge bg-success"><?php echo htmlspecialchars($play['status'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <strong><?php echo htmlspecialchars($play['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </div>
                                    <div class="small text-muted">
                                        <?php echo htmlspecialchars($play['date'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($play['time_slot'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo (int) $play['slots']; ?> <?php echo (int) $play['slots'] === 1 ? 'Slot' : 'Slots'; ?>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        <?php echo htmlspecialchars($play['venue'], ENT_QUOTES, 'UTF-8'); ?> &bull; Host: <strong class="text-dark"><?php echo htmlspecialchars($play['host'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </div>
                                </div>
                                <form method="POST" action="playerbookings.php" class="flex-shrink-0">
                                    <input type="hidden" name="item_id" value="<?php echo (int) $play['id']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" name="manage_action" value="leave_openplay" class="btn btn-outline-danger btn-sm">Leave Session</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <footer class="bg-dark text-white py-4 mt-auto">
        <div class="container">
            <p class="text-center mb-0">&copy; 2026 PickleSTRIKE. All rights reserved.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>

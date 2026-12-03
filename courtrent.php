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

$filterDate   = trim($_POST['filter_date'] ?? '');
$filterVenue  = trim($_POST['filter_venue'] ?? '');
$statusMsg    = '';
$statusType   = 'info';

if ($postedUserId <= 0 && $playerEmail !== '') {
    $uStmt = sqlsrv_query($conn, "SELECT TOP 1 user_id, full_name, skill_level FROM dbo.USERS WHERE email = ?", [$playerEmail]);
    $uRow  = ($uStmt !== false) ? sqlsrv_fetch_array($uStmt, SQLSRV_FETCH_ASSOC) : null;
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

// Handle court booking via $_POST (players reserve courts only; no Open Play session creation)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['book_court'])) {
    $courtId     = isset($_POST['court_id']) ? (int) $_POST['court_id'] : 0;
    $bookingDate = trim($_POST['booking_date'] ?? '');
    $timeSlot    = trim($_POST['time_slot'] ?? '');
    $slotsBooked = isset($_POST['slots_booked']) ? (int) $_POST['slots_booked'] : 1;

    if ($postedUserId <= 0) {
        $statusMsg  = 'Please log in with a player account before reserving a court.';
        $statusType = 'warning';
    } elseif ($courtId <= 0 || $bookingDate === '' || $timeSlot === '') {
        $statusMsg  = 'Please select a court, booking date, and time slot.';
        $statusType = 'warning';
    } elseif ($slotsBooked < 1 || $slotsBooked > 4) {
        $statusMsg  = 'You can reserve between 1 and 4 slots per court booking.';
        $statusType = 'warning';
    } else {
        $cStmt = sqlsrv_query(
            $conn,
            "SELECT court_id, court_name, venue_location, court_rate, max_slots, status FROM dbo.COURTS WHERE court_id = ?",
            [$courtId]
        );
        $cRow = ($cStmt !== false) ? sqlsrv_fetch_array($cStmt, SQLSRV_FETCH_ASSOC) : null;

        if (!is_array($cRow)) {
            $statusMsg  = 'Selected court was not found.';
            $statusType = 'danger';
        } elseif (strcasecmp((string) ($cRow['status'] ?? ''), 'Available') !== 0) {
            $statusMsg  = 'This court is currently under maintenance and unavailable for booking.';
            $statusType = 'warning';
        } else {
            $maxSlots = max(1, min(4, (int) ($cRow['max_slots'] ?? 4)));
            if ($slotsBooked > $maxSlots) {
                $statusMsg  = 'This court allows at most ' . $maxSlots . ' slots per booking.';
                $statusType = 'warning';
            } else {

                // Check blockouts
                $blkStmt = sqlsrv_query(
                    $conn,
                    "SELECT TOP 1 block_id, reason FROM dbo.COURT_BLOCKOUTS
                     WHERE (court_id IS NULL OR court_id = ?)
                       AND CONVERT(date, block_date) = CONVERT(date, ?)
                       AND (time_window = ? OR time_window = 'All Day')",
                    [$courtId, $bookingDate, $timeSlot]
                );
                $blkRow = ($blkStmt !== false) ? sqlsrv_fetch_array($blkStmt, SQLSRV_FETCH_ASSOC) : null;

                if (is_array($blkRow)) {
                    $statusMsg  = 'Court is blocked during that date/time (' . (string) ($blkRow['reason'] ?? 'Maintenance/Holiday') . ').';
                    $statusType = 'warning';
                } else {
                    
                    // Check remaining slots on this court/date/slot
                    $usedStmt = sqlsrv_query(
                        $conn,
                        "SELECT COALESCE(SUM(slots_booked), 0) AS used_slots
                         FROM dbo.COURT_BOOKINGS
                         WHERE court_id = ?
                           AND CONVERT(date, booking_date) = CONVERT(date, ?)
                           AND time_slot = ?
                           AND status = 'Confirmed'",
                        [$courtId, $bookingDate, $timeSlot]
                    );
                    $usedRow  = ($usedStmt !== false) ? sqlsrv_fetch_array($usedStmt, SQLSRV_FETCH_ASSOC) : null;
                    $usedNow  = is_array($usedRow) ? (int) ($usedRow['used_slots'] ?? 0) : 0;
                    $remSlots = max(0, $maxSlots - $usedNow);

                    if ($slotsBooked > $remSlots) {
                        $statusMsg  = 'Only ' . $remSlots . ' slot(s) remain for that court, date, and time slot.';
                        $statusType = 'warning';
                    } else {
                        $rate        = (float) ($cRow['court_rate'] ?? 500.00);
                        $totalAmount = $rate * $slotsBooked;

                        $insSql = "INSERT INTO dbo.COURT_BOOKINGS (court_id, player_id, booking_date, time_slot, slots_booked, total_amount, status)
                                   VALUES (?, ?, ?, ?, ?, ?, 'Confirmed')";
                        $insStmt = sqlsrv_query($conn, $insSql, [$courtId, $postedUserId, $bookingDate, $timeSlot, $slotsBooked, $totalAmount]);

                        if ($insStmt === false) {$statusMsg  = 'Could not save court reservation: ' . print_r(sqlsrv_errors(), true);
                            $statusType = 'danger';
                        } else {
                            $statusMsg  = 'Reserved ' . (string) ($cRow['court_name'] ?? 'Court') . ' (' .$slotsBooked . ' slot(s), ₱' . number_format($totalAmount, 2) . ') on ' .$bookingDate . ' • ' . $timeSlot . '.';$statusType = 'success';
                        }
                    }
                }
            }
        }
    }
}

// Load courts
$courts = [];
$venueOptions = [];$hasPhotoCol = true;
$qCourts = "SELECT court_id, court_name, venue_location, surface_type, court_rate, max_slots, status, court_image_path
            FROM dbo.COURTS
            ORDER BY court_id DESC";
$stCourts = sqlsrv_query($conn,$qCourts);
if ($stCourts === false) {$hasPhotoCol = false;
    $qCourts = "SELECT court_id, court_name, venue_location, surface_type, court_rate, max_slots, status
                FROM dbo.COURTS
                ORDER BY court_id DESC";
    $stCourts = sqlsrv_query($conn,$qCourts);
}

if ($stCourts !== false) {
    while ($c = sqlsrv_fetch_array($stCourts, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($c)) {
            continue;
        }
        $vLoc = trim((string) ($c['venue_location'] ?? ''));
        if ($vLoc !== '' && !in_array($vLoc,$venueOptions, true)) {
            $venueOptions[] =$vLoc;
        }
        $imgPath  =$hasPhotoCol ? trim((string) ($c['court_image_path'] ?? '')) : '';$cleanRel = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $imgPath), DIRECTORY_SEPARATOR);$hasImage = ($imgPath !== '' && is_file(__DIR__ . DIRECTORY_SEPARATOR . $cleanRel));

        $courts[] = [
            'court_id'       => (int) ($c['court_id'] ?? 0),
            'court_name'     => (string) ($c['court_name'] ?? 'Court'),
            'venue_location' => $vLoc,
            'surface_type'   => (string) ($c['surface_type'] ?? 'Hardcourt'),
            'court_rate'     => (float) ($c['court_rate'] ?? 500.00),
            'max_slots'      => max(1, min(4, (int) ($c['max_slots'] ?? 4))),
            'status'         => (string) ($c['status'] ?? 'Available'),
            'has_image'      => $hasImage,
            'image_src'      => str_replace('\\', '/', $imgPath)
        ];
    }
}

$filteredCourts = [];
foreach ($courts as$c) {
    if ($filterVenue !== '' && strcasecmp($c['venue_location'],$filterVenue) !== 0) {
        continue;
    }
    $filteredCourts[] =$c;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Book Court</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">

    <style>
        .court-thumb-box {
            width: 100%;
            height: 190px;
            background-color: #e9ecef;
            overflow: hidden;
        }
        .court-thumb-box img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
    </style>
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
                        <form method="POST" action="playerbookings.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Bookings</button>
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
                <h1 class="h3 fw-bold mb-1">Book Court</h1>
                <p class="text-muted mb-0">Reserve a pickleball court slot (1–4 slots) and manage your reservations under Bookings.</p>
            </div>
            <form method="POST" action="playerbookings.php" class="d-inline">
                <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-outline-dark btn-sm">View My Bookings &rarr;</button>
            </form>
        </div>

        <?php if ($statusMsg !== ''): ?>
            <div class="alert alert-<?php echo htmlspecialchars($statusType, ENT_QUOTES, 'UTF-8'); ?> shadow-sm mb-4" role="alert">
                <?php echo htmlspecialchars($statusMsg, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <form method="POST" action="courtrent.php" class="row g-3 align-items-end">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-5">
                        <label for="filterDate" class="form-label small fw-semibold mb-1">Preferred Date</label>
                        <input type="date" id="filterDate" name="filter_date" class="form-control" value="<?php echo htmlspecialchars($filterDate, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="col-md-5">
                        <label for="filterVenue" class="form-label small fw-semibold mb-1">Filter by Venue</label>
                        <select id="filterVenue" name="filter_venue" class="form-select">
                            <option value="">All Venues</option>
                            <?php foreach ($venueOptions as$vOpt): ?>
                                <option value="<?php echo htmlspecialchars($vOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo strcasecmp($filterVenue,$vOpt) === 0 ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($vOpt, ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <button type="submit" class="btn btn-dark w-100">Filter</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="row g-4">
            <?php foreach ($filteredCourts as$c): ?>
                <?php $isAvail = (strcasecmp($c['status'], 'Available') === 0); ?>
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100 overflow-hidden">
                        <div class="court-thumb-box">
                            <?php if (!empty($c['has_image'])): ?>
                                <img src="<?php echo htmlspecialchars((string) $c['image_src'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($c['court_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endif; ?>
                        </div>
                        <div class="card-body p-4 d-flex flex-column justify-content-between gap-3">
                            <div>
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <h2 class="h5 fw-bold mb-0"><?php echo htmlspecialchars($c['court_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                    <span class="badge <?php echo $isAvail ? 'bg-success' : 'bg-secondary'; ?>">
                                        <?php echo htmlspecialchars($c['status'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </div>
                                <div class="small text-muted mb-2"><?php echo htmlspecialchars($c['venue_location'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($c['surface_type'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="fw-bold text-dark">₱<?php echo number_format($c['court_rate'], 2); ?> <span class="small fw-normal text-muted">/ slot (Max <?php echo (int) $c['max_slots']; ?> slots)</span></div>
                            </div>

                            <?php if ($isAvail): ?>
                                <form method="POST" action="courtrent.php" class="row g-2 pt-2 border-top">
                                    <input type="hidden" name="court_id" value="<?php echo (int) $c['court_id']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">

                                    <div class="col-sm-4">
                                        <label class="form-label small mb-1">Date</label>
                                        <input type="date" name="booking_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($filterDate !== '' ?$filterDate : date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label small mb-1">Time Slot</label>
                                        <select name="time_slot" class="form-select form-select-sm" required>
                                            <option value="8:00 AM – 9:00 AM">8:00 AM – 9:00 AM</option>
                                            <option value="9:00 AM – 10:00 AM">9:00 AM – 10:00 AM</option>
                                            <option value="1:00 PM – 2:00 PM">1:00 PM – 2:00 PM</option>
                                            <option value="2:00 PM – 3:00 PM">2:00 PM – 3:00 PM</option>
                                            <option value="4:00 PM – 5:00 PM">4:00 PM – 5:00 PM</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label small mb-1">Slots (1–<?php echo (int) $c['max_slots']; ?>)</label>
                                        <select name="slots_booked" class="form-select form-select-sm">
                                            <?php for ($i = 1; $i <= $c['max_slots'];$i++): ?>
                                                <option value="<?php echo $i; ?>"><?php echo $i; ?> <?php echo$i === 1 ? 'Slot' : 'Slots'; ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="col-12 mt-2">
                                        <button type="submit" name="book_court" value="1" class="btn btn-primary btn-sm w-100">Reserve Court</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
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

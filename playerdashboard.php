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

$todayIso      = date('Y-m-d');
$postedUserId  = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
$postedEmail   = trim($_POST['email'] ?? '');
$playerName    = trim($_POST['fullname'] ?? '') !== '' ? trim($_POST['fullname']) : 'Player';
$playerEmail   = $postedEmail;
$playerSkill   = trim($_POST['skillLevel'] ?? '') !== '' ? trim($_POST['skillLevel']) : 'Intermediate';
$playerRankPts = 0;

$userRow = null;
if ($postedUserId > 0) {
    $uSql = "SELECT TOP 1 user_id, email, full_name, gender, mobile, skill_level, ranking_points
             FROM dbo.USERS WHERE user_id = ?";
    $user_query = sqlsrv_query($conn, $uSql, [$postedUserId]);
    if ($user_query !== false) {
        $userRow = sqlsrv_fetch_array($user_query, SQLSRV_FETCH_ASSOC) ?: null;
    }
} elseif ($postedEmail !== '') {
    $uSql = "SELECT TOP 1 user_id, email, full_name, gender, mobile, skill_level, ranking_points
             FROM dbo.USERS WHERE email = ?";
    $user_query = sqlsrv_query($conn, $uSql, [$postedEmail]);
    if ($user_query !== false) {
        $userRow = sqlsrv_fetch_array($user_query, SQLSRV_FETCH_ASSOC) ?: null;
    }
}

if ($userRow !== null) {
    $postedUserId  = (int) ($userRow['user_id'] ?? $postedUserId);
    $playerName    = (string) ($userRow['full_name'] ?? $playerName);
    $playerEmail   = (string) ($userRow['email'] ?? $playerEmail);
    $playerSkill   = (string) ($userRow['skill_level'] ?? $playerSkill);
    $playerRankPts = (int) ($userRow['ranking_points'] ?? 0);
}

$dashMsg  = '';
$dashType = 'success';

// Handle player confirming a match is finished and awarding ranking points
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_match_finished'])) {
    if ($postedUserId <= 0) {
        $dashMsg  = 'Please log in with a player account to confirm a finished match.';
        $dashType = 'warning';
    } else {
        $matchTitle   = trim($_POST['match_title'] ?? 'Pickleball Match');
        $matchVenue   = trim($_POST['match_venue'] ?? 'PickleSTRIKE Court');
        $matchDateRaw = trim($_POST['match_date'] ?? $todayIso);
        $matchDateIso = preg_match('/^\d{4}-\d{2}-\d{2}$/', $matchDateRaw) ? $matchDateRaw : $todayIso;
        $matchSlot    = trim($_POST['match_slot'] ?? '');
        $outcomePick  = trim($_POST['match_outcome'] ?? 'Win');
        $scoreNote    = trim($_POST['score_note'] ?? '');

        if (!in_array($outcomePick, ['Win', 'Loss'], true)) {
            $outcomePick = 'Win';
        }

        $pointsEarned = ($outcomePick === 'Win') ? 25 : 10;
        $resultText   = ($outcomePick === 'Win') ? 'Won' : 'Lost';
        if ($scoreNote !== '') {
            $resultText .= ' (' . $scoreNote . ')';
        }

        $opponentOrCourt = $matchTitle;
        if ($matchSlot !== '') {
            $opponentOrCourt .= ' • ' . $matchSlot;
        }

        $receiptRef = 'CONF-' . $postedUserId . '-' . date('YmdHis');

        $insert_match_query = sqlsrv_query(
            $conn,
            "INSERT INTO dbo.MATCH_HISTORY (player_id, opponent_or_court, match_date, result_summary, points_delta, receipt_ref)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$postedUserId, $opponentOrCourt, $matchDateIso, $resultText, $pointsEarned, $receiptRef]
        );
        if ($insert_match_query === false) {
            $insert_match_query = sqlsrv_query(
                $conn,
                "INSERT INTO dbo.MATCH_HISTORY (player_id, opponent_or_court, match_date, result_summary, points_delta)
                 VALUES (?, ?, ?, ?, ?)",
                [$postedUserId, $opponentOrCourt, $matchDateIso, $resultText, $pointsEarned]
            );
        }

        if ($insert_match_query === false) {
            $dashMsg  = 'Could not save finished match: ' . print_r(sqlsrv_errors(), true);
            $dashType = 'danger';
        } else {
            sqlsrv_query(
                $conn,
                "UPDATE dbo.USERS SET ranking_points = COALESCE(ranking_points, 0) + ? WHERE user_id = ?",
                [$pointsEarned, $postedUserId]
            );
            $playerRankPts += $pointsEarned;
            $dashMsg  = 'Match confirmed (' . htmlspecialchars($resultText, ENT_QUOTES, 'UTF-8') . '), moved to Past Activity, and awarded +' . $pointsEarned . ' ranking points.';
            $dashType = 'success';
        }
    }
}

// Collect existing match dates/titles so already-confirmed sessions don't stay in Upcoming
$confirmedMatchKeys = [];
if ($postedUserId > 0) {
    $chkSql = "SELECT opponent_or_court, match_date FROM dbo.MATCH_HISTORY WHERE player_id = ?";
    $check_matches_query = sqlsrv_query($conn, $chkSql, [$postedUserId]);
    if ($check_matches_query !== false) {
        while ($chkRow = sqlsrv_fetch_array($check_matches_query, SQLSRV_FETCH_ASSOC)) {
            $cDateIso = ($chkRow['match_date'] instanceof DateTimeInterface)
                ? $chkRow['match_date']->format('Y-m-d')
                : substr((string) ($chkRow['match_date'] ?? ''), 0, 10);
            $cTitleLow = strtolower(trim((string) ($chkRow['opponent_or_court'] ?? '')));
            if ($cDateIso !== '' && $cTitleLow !== '') {
                $confirmedMatchKeys[$cDateIso . '|' . $cTitleLow] = true;
            }
        }
    }
}

// Upcoming (>= today) vs Past (< today) Court Bookings & Joined Open Plays
$upcomingBookings = [];
$pastBookings     = [];

if ($postedUserId > 0) {
    $cbSql = "SELECT cb.booking_id, cb.booking_date, cb.time_slot, cb.slots_booked, cb.booking_purpose, cb.amount, cb.status,
                     c.court_name, c.venue_location
              FROM dbo.COURT_BOOKINGS cb
              INNER JOIN dbo.COURTS c ON cb.court_id = c.court_id
              WHERE cb.player_id = ? AND cb.status <> 'Cancelled'
              ORDER BY cb.booking_date ASC, cb.booking_id ASC";
    $court_bookings_query = sqlsrv_query($conn, $cbSql, [$postedUserId]);
    if ($court_bookings_query !== false) {
        while ($r = sqlsrv_fetch_array($court_bookings_query, SQLSRV_FETCH_ASSOC)) {
            $dateIso = ($r['booking_date'] instanceof DateTimeInterface)
                ? $r['booking_date']->format('Y-m-d')
                : substr((string) ($r['booking_date'] ?? ''), 0, 10);
            $dateStr = ($r['booking_date'] instanceof DateTimeInterface)
                ? $r['booking_date']->format('M j, Y')
                : (string) ($r['booking_date'] ?? '');

            $courtTitle = (string) ($r['court_name'] ?? 'PickleSTRIKE Court');
            $slotText   = (string) ($r['time_slot'] ?? '');
            $purpose    = strtolower((string) ($r['booking_purpose'] ?? 'personal')) === 'open_play' ? 'Open Play' : 'Personal';

            $matchKeyA = strtolower(trim($dateIso . '|' . $courtTitle));
            $matchKeyB = strtolower(trim($dateIso . '|' . $courtTitle . ' • ' . $slotText));
            $alreadyConfirmed = isset($confirmedMatchKeys[$matchKeyA]) || isset($confirmedMatchKeys[$matchKeyB]);

            $item = [
                'type'       => 'Court Rental (' . $purpose . ')',
                'title'      => $courtTitle,
                'date_iso'   => ($dateIso !== '') ? $dateIso : $todayIso,
                'time_slot'  => $slotText,
                'venue_name' => (string) ($r['venue_location'] ?? 'PickleSTRIKE Court'),
                'schedule'   => $dateStr . ' • ' . $slotText,
                'detail'     => (string) ($r['venue_location'] ?? '') . ' • Slots: ' . (int) ($r['slots_booked'] ?? 1) . ' • ₱' . number_format((float) ($r['amount'] ?? 0), 2),
                'status'     => (string) ($r['status'] ?? 'Confirmed')
            ];

            if ($dateIso !== '' && $dateIso < $todayIso) {
                $item['status'] = 'Completed (Past Date)';
                $pastBookings[] = $item;
            } elseif (!$alreadyConfirmed) {
                $upcomingBookings[] = $item;
            }
        }
    }

    $opSql = "SELECT r.reg_id, r.status, s.title, s.session_date, s.time_slot, s.venue_court_label
              FROM dbo.OPEN_PLAY_REGISTRATIONS r
              INNER JOIN dbo.OPEN_PLAY_SESSIONS s ON r.session_id = s.session_id
              WHERE r.player_id = ? AND r.status = 'Joined'
              ORDER BY s.session_date ASC, s.session_id ASC";
    $open_play_query = sqlsrv_query($conn, $opSql, [$postedUserId]);
    if ($open_play_query !== false) {
        while ($r = sqlsrv_fetch_array($open_play_query, SQLSRV_FETCH_ASSOC)) {
            $sDateIso = ($r['session_date'] instanceof DateTimeInterface)
                ? $r['session_date']->format('Y-m-d')
                : substr((string) ($r['session_date'] ?? ''), 0, 10);
            $sDate = ($r['session_date'] instanceof DateTimeInterface)
                ? $r['session_date']->format('M j, Y')
                : (string) ($r['session_date'] ?? '');

            $opTitle  = (string) ($r['title'] ?? 'Open Play Session');
            $opSlot   = (string) ($r['time_slot'] ?? '');
            $opVenue  = (string) ($r['venue_court_label'] ?? 'PickleSTRIKE Court');

            $matchKeyA = strtolower(trim($sDateIso . '|' . $opTitle));
            $matchKeyB = strtolower(trim($sDateIso . '|' . $opTitle . ' • ' . $opSlot));
            $alreadyConfirmed = isset($confirmedMatchKeys[$matchKeyA]) || isset($confirmedMatchKeys[$matchKeyB]);

            $item = [
                'type'       => 'Joined Open Play',
                'title'      => $opTitle,
                'date_iso'   => ($sDateIso !== '') ? $sDateIso : $todayIso,
                'time_slot'  => $opSlot,
                'venue_name' => $opVenue,
                'schedule'   => $sDate . ' • ' . $opSlot,
                'detail'     => $opVenue,
                'status'     => (string) ($r['status'] ?? 'Joined')
            ];

            if ($sDateIso !== '' && $sDateIso < $todayIso) {
                $item['status'] = 'Completed (Past Date)';
                $pastBookings[] = $item;
            } elseif (!$alreadyConfirmed) {
                $upcomingBookings[] = $item;
            }
        }
    }
}

// Past Activity items from MATCH_HISTORY (up to 3 shown alongside past-date bookings)
$recentMatches = [];
if ($postedUserId > 0) {
    $mSql = "SELECT TOP (3) match_id, opponent_or_court, match_date, result_summary, points_delta
             FROM dbo.MATCH_HISTORY
             WHERE player_id = ?
             ORDER BY match_date DESC, match_id DESC";
    $recent_matches_query = sqlsrv_query($conn, $mSql, [$postedUserId]);
    if ($recent_matches_query !== false) {
        while ($m = sqlsrv_fetch_array($recent_matches_query, SQLSRV_FETCH_ASSOC)) {
            $mDate = ($m['match_date'] instanceof DateTimeInterface)
                ? $m['match_date']->format('M j, Y')
                : (string) ($m['match_date'] ?? '');
            $recentMatches[] = [
                'opponent_or_court' => (string) ($m['opponent_or_court'] ?? 'Match'),
                'match_date'        => $mDate,
                'result_summary'    => (string) ($m['result_summary'] ?? 'Completed'),
                'points_delta'      => (int) ($m['points_delta'] ?? 0)
            ];
        }
    }
}

$pastActivityFeed = [];
foreach ($recentMatches as $rm) {
    $pastActivityFeed[] = [
        'badge'    => 'Confirmed Match',
        'title'    => $rm['opponent_or_court'],
        'date_str' => $rm['match_date'],
        'right_a'  => $rm['result_summary'],
        'right_b'  => ($rm['points_delta'] >= 0 ? '+' : '') . (int) $rm['points_delta'] . ' pts',
        'is_pts'   => true
    ];
}
foreach ($pastBookings as $pb) {
    if (count($pastActivityFeed) >= 3) {
        break;
    }
    $pastActivityFeed[] = [
        'badge'    => $pb['type'],
        'title'    => $pb['title'],
        'date_str' => $pb['schedule'] . ' • ' . $pb['detail'],
        'right_a'  => $pb['status'],
        'right_b'  => 'Past Date',
        'is_pts'   => false
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Player Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="playerdashboardstyle.css">
    <link rel="stylesheet" href="theme.css">
</head>
<body class="bg-light d-flex flex-column min-vh-100">

    <!-- Top Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top">
        <div class="container">
            <a class="navbar-brand fw-bold" href="home.html">PickleSTRIKE</a>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#playerNav" aria-controls="playerNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="playerNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-2">
                    <li class="nav-item">
                        <a class="nav-link" href="home.html">Home</a>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="playerdashboard.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link active btn btn-link text-decoration-none px-2">Dashboard</button>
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
                        <form method="POST" action="ranking.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Ranking</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="playerprofile.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Profile</button>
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

        <!-- Welcome Header -->
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h3 fw-bold mb-1">Welcome, <?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>!</h1>
                <p class="text-muted mb-0">
                    Skill Level: <strong><?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?></strong> • Ranking Points: <strong><?php echo (int) $playerRankPts; ?> pts</strong>
                </p>
            </div>
            <div>
                <form method="POST" action="playerprofile.php" class="d-inline">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="btn btn-dark btn-sm">View Profile</button>
                </form>
            </div>
        </div>

        <?php if ($dashMsg !== ''): ?>
            <div class="alert alert-<?php echo htmlspecialchars($dashType, ENT_QUOTES, 'UTF-8'); ?> shadow-sm mb-4" role="alert">
                <?php echo $dashMsg; ?>
            </div>
        <?php endif; ?>

        <!-- Services Section -->
        <section class="mb-5">
            <h2 class="h4 fw-bold mb-4">Services</h2>

            <div class="d-flex flex-column gap-4">
                <!-- Band 1: Open Plays -->
                <div class="service-band service-band-openplay rounded-3 shadow-sm p-4 p-md-5">
                    <div class="row w-100">
                        <div class="col-lg-7 col-xl-6">
                            <div class="card border-0 shadow">
                                <div class="card-body p-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                                    <div>
                                        <h3 class="h5 card-title fw-bold mb-1">Open Plays</h3>
                                        <p class="card-text small text-muted mb-0">Browse available open play schedules and join a game.</p>
                                    </div>
                                    <form method="POST" action="openplays.php" class="flex-shrink-0">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                        <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-success">Open Plays</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Band 2: Ranking / Match Activity -->
                <div class="service-band service-band-activities rounded-3 shadow-sm p-4 p-md-5">
                    <div class="row w-100">
                        <div class="col-lg-7 col-xl-6">
                            <div class="card border-0 shadow">
                                <div class="card-body p-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                                    <div>
                                        <h3 class="h5 card-title fw-bold mb-1">Ranking</h3>
                                        <p class="card-text small text-muted mb-0">Check leaderboard standings, wins, and ranking points.</p>
                                    </div>
                                    <form method="POST" action="ranking.php" class="flex-shrink-0">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                        <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-success">Ranking</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Band 3: Book Court -->
                <div class="service-band service-band-rental rounded-3 shadow-sm p-4 p-md-5">
                    <div class="row w-100">
                        <div class="col-lg-7 col-xl-6">
                            <div class="card border-0 shadow">
                                <div class="card-body p-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                                    <div>
                                        <h3 class="h5 card-title fw-bold mb-1">Book Court</h3>
                                        <p class="card-text small text-muted mb-0">Reserve a whole court for personal play or open play.</p>
                                    </div>
                                    <form method="POST" action="courtrent.php" class="flex-shrink-0">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                        <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-success">Book Court</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Upcoming Bookings & Joined Open Plays -->
        <section class="mb-5">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="h4 fw-bold mb-0">Upcoming Bookings</h2>
                <form method="POST" action="playerbookings.php" class="d-inline">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="btn btn-link p-0 small text-decoration-none">Go to Bookings &rarr;</button>
                </form>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="list-group list-group-flush">
                    <?php if (empty($upcomingBookings)): ?>
                        <div class="list-group-item p-4 text-muted small">
                            No upcoming court bookings or joined open play sessions yet.
                        </div>
                    <?php else: ?>
                        <?php foreach ($upcomingBookings as $b): ?>
                            <div class="list-group-item p-3 p-md-4">
                                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                                    <div>
                                        <span class="badge bg-success mb-1"><?php echo htmlspecialchars($b['type'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($b['title'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="small text-muted"><?php echo htmlspecialchars($b['schedule'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="small text-muted"><?php echo htmlspecialchars($b['detail'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    </div>
                                    <span class="badge bg-dark align-self-start align-self-sm-center"><?php echo htmlspecialchars($b['status'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>

                                <form method="POST" action="playerdashboard.php" class="row g-2 mt-2 pt-2 border-top align-items-center">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="match_title" value="<?php echo htmlspecialchars($b['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="match_venue" value="<?php echo htmlspecialchars($b['venue_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="match_date" value="<?php echo htmlspecialchars($b['date_iso'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="match_slot" value="<?php echo htmlspecialchars($b['time_slot'], ENT_QUOTES, 'UTF-8'); ?>">

                                    <div class="col-sm-3">
                                        <select name="match_outcome" class="form-select form-select-sm" aria-label="Match Outcome">
                                            <option value="Win">Win (+25 pts)</option>
                                            <option value="Loss">Loss (+10 pts)</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-5">
                                        <input type="text" name="score_note" class="form-control form-control-sm" placeholder="Score / note (optional, e.g., 11-7)">
                                    </div>
                                    <div class="col-sm-4">
                                        <button type="submit" name="confirm_match_finished" value="1" class="btn btn-outline-success btn-sm w-100">
                                            Confirm Match Finished
                                        </button>
                                    </div>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- Past Activity (Max 3) -->
        <section>
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="h4 fw-bold mb-0">Past Activity</h2>
                <form method="POST" action="matchhistory.php" class="d-inline">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="btn btn-link p-0 small text-decoration-none">View All Match History &rarr;</button>
                </form>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="list-group list-group-flush">
                    <?php if (empty($pastActivityFeed)): ?>
                        <div class="list-group-item p-4 text-muted small">
                            No past match or session activity yet.
                        </div>
                    <?php else: ?>
                        <?php foreach ($pastActivityFeed as $pa): ?>
                            <div class="list-group-item p-3 p-md-4 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                                <div>
                                    <span class="badge bg-secondary mb-1"><?php echo htmlspecialchars($pa['badge'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <div class="fw-semibold"><?php echo htmlspecialchars($pa['title'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($pa['date_str'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                                <div class="text-sm-end">
                                    <span class="fw-semibold"><?php echo htmlspecialchars($pa['right_a'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <div class="small <?php echo !empty($pa['is_pts']) ? 'text-success' : 'text-muted'; ?>">
                                        <?php echo htmlspecialchars($pa['right_b'], ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>

    </main>

    <!-- Footer -->
    <footer class="bg-dark text-white py-4 mt-auto">
        <div class="container">
            <p class="text-center mb-0">&copy; 2026 PickleSTRIKE. All rights reserved.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>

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

$filterDate  = trim($_POST['filter_date'] ?? '');
$filterVenue = trim($_POST['filter_venue'] ?? '');
$statusMsg   = '';
$statusType  = 'info';

// Resolve active player ID if not explicitly posted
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

// creator/host cannot join their own open play
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['join_session'])) {
    $sessionId   = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;
    $slotsToJoin = isset($_POST['slots_to_join']) ? (int) $_POST['slots_to_join'] : 1;
    if ($slotsToJoin < 1) {
        $slotsToJoin = 1;
    }
    if ($slotsToJoin > 4) {
        $slotsToJoin = 4;
    }

    if ($postedUserId <= 0) {
        $statusMsg  = 'Please log in with a player account to join an open play session.';
        $statusType = 'warning';
    } elseif ($sessionId <= 0) {
        $statusMsg  = 'Invalid open play session selected.';
        $statusType = 'warning';
    } else {
        $session_query = sqlsrv_query(
            $conn,
            "SELECT session_id, manager_id, title, total_slots, status FROM dbo.OPEN_PLAY_SESSIONS WHERE session_id = ?",
            [$sessionId]
        );
        $sesRow = ($session_query !== false) ? sqlsrv_fetch_array($session_query, SQLSRV_FETCH_ASSOC) : null;

        if (!is_array($sesRow)) {
            $statusMsg  = 'Open play session was not found.';
            $statusType = 'danger';
        } elseif ((int) ($sesRow['manager_id'] ?? 0) === $postedUserId) {
            $statusMsg  = 'You hosted/created this open play session, so your player slot is already reserved.';
            $statusType = 'info';
        } elseif (strtolower((string) ($sesRow['status'] ?? '')) === 'cancelled') {
            $statusMsg  = 'This open play session has been cancelled.';
            $statusType = 'warning';
        } else {
            $existing_reg_query = sqlsrv_query(
                $conn,
                "SELECT TOP 1 reg_id FROM dbo.OPEN_PLAY_REGISTRATIONS WHERE session_id = ? AND player_id = ? AND status = 'Joined'",
                [$sessionId, $postedUserId]
            );
            $alreadyRow = ($existing_reg_query !== false) ? sqlsrv_fetch_array($existing_reg_query, SQLSRV_FETCH_ASSOC) : null;

            if (is_array($alreadyRow)) {
                $statusMsg  = 'You have already joined this open play session.';
                $statusType = 'info';
            } else {
                $joined_slots_query = sqlsrv_query(
                    $conn,
                    "SELECT COALESCE(SUM(COALESCE(slots_reserved, 1)), 0) AS joined_slots
                     FROM dbo.OPEN_PLAY_REGISTRATIONS
                     WHERE session_id = ? AND status = 'Joined'",
                    [$sessionId]
                );
                if ($joined_slots_query === false) {
                    $joined_slots_query = sqlsrv_query(
                        $conn,
                        "SELECT COUNT(*) AS joined_slots
                         FROM dbo.OPEN_PLAY_REGISTRATIONS
                         WHERE session_id = ? AND status = 'Joined'",
                        [$sessionId]
                    );
                }
                $cntRow    = ($joined_slots_query !== false) ? sqlsrv_fetch_array($joined_slots_query, SQLSRV_FETCH_ASSOC) : null;
                $joinedNow = is_array($cntRow) ? (int) ($cntRow['joined_slots'] ?? 0) : 0;
                $totSlots  = max(1, (int) ($sesRow['total_slots'] ?? 4));
                $openSlots = max(0, $totSlots - $joinedNow);

                if ($openSlots <= 0) {
                    $statusMsg  = 'This open play session is already full.';
                    $statusType = 'warning';
                } elseif ($slotsToJoin > $openSlots) {
                    $statusMsg  = 'Only ' . $openSlots . ' slot(s) remaining in this session.';
                    $statusType = 'warning';
                } else {
                    $insert_reg_query = sqlsrv_query(
                        $conn,
                        "INSERT INTO dbo.OPEN_PLAY_REGISTRATIONS (session_id, player_id, slots_reserved, status) VALUES (?, ?, ?, 'Joined')",
                        [$sessionId, $postedUserId, $slotsToJoin]
                    );
                    if ($insert_reg_query === false) {
                        $insert_reg_query = sqlsrv_query(
                            $conn,
                            "INSERT INTO dbo.OPEN_PLAY_REGISTRATIONS (session_id, player_id, status) VALUES (?, ?, 'Joined')",
                            [$sessionId, $postedUserId]
                        );
                    }

                    if ($insert_reg_query === false) {
                        $statusMsg  = 'Could not join session: ' . print_r(sqlsrv_errors(), true);
                        $statusType = 'danger';
                    } else {
                        $newJoined = $joinedNow + $slotsToJoin;
                        if ($newJoined >= $totSlots) {
                            $mark_full_query = sqlsrv_query($conn, "UPDATE dbo.OPEN_PLAY_SESSIONS SET status = 'Full' WHERE session_id = ?", [$sessionId]);
                        }
                        $statusMsg  = 'You have joined "' . (string) ($sesRow['title'] ?? 'Open Play Session') . '" with ' . $slotsToJoin . ' slot(s).';
                        $statusType = 'success';
                    }
                }
            }
        }
    }
}

// Load open play sessions with host details and optional linked court details/photo
$sessions = [];
$hasCourtPhotoCol = true;
$sSql = "SELECT s.session_id, s.manager_id, s.court_id, s.title, s.session_date, s.time_slot,
                s.venue_court_label, s.total_slots, s.status,
                u.full_name AS host_name,
                c.court_name, c.venue_location, c.court_image_path
         FROM dbo.OPEN_PLAY_SESSIONS s
         LEFT JOIN dbo.USERS u ON s.manager_id = u.user_id
         LEFT JOIN dbo.COURTS c ON s.court_id = c.court_id
         WHERE s.status <> 'Cancelled'
         ORDER BY s.session_date ASC, s.session_id DESC";
$sessions_query = sqlsrv_query($conn, $sSql);

if ($sessions_query === false) {
    $hasCourtPhotoCol = false;
    $sSql = "SELECT s.session_id, s.manager_id, s.court_id, s.title, s.session_date, s.time_slot,
                    s.venue_court_label, s.total_slots, s.status,
                    u.full_name AS host_name,
                    c.court_name, c.venue_location
             FROM dbo.OPEN_PLAY_SESSIONS s
             LEFT JOIN dbo.USERS u ON s.manager_id = u.user_id
             LEFT JOIN dbo.COURTS c ON s.court_id = c.court_id
             WHERE s.status <> 'Cancelled'
             ORDER BY s.session_date ASC, s.session_id DESC";
    $sessions_query = sqlsrv_query($conn, $sSql);
}

$venueOptions = [];

if ($sessions_query !== false) {
    while ($row = sqlsrv_fetch_array($sessions_query, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($row)) {
            continue;
        }
        $sid       = (int) ($row['session_id'] ?? 0);
        $hostId    = (int) ($row['manager_id'] ?? 0);
        $rawDate   = ($row['session_date'] instanceof DateTimeInterface)
            ? $row['session_date']->format('Y-m-d')
            : substr((string) ($row['session_date'] ?? ''), 0, 10);
        $dispDate  = ($row['session_date'] instanceof DateTimeInterface)
            ? $row['session_date']->format('M j, Y')
            : (string) ($row['session_date'] ?? '');

        $venueLoc   = trim((string) ($row['venue_location'] ?? ''));
        $venueLabel = trim((string) ($row['venue_court_label'] ?? ''));
        if ($venueLoc !== '' && !in_array($venueLoc, $venueOptions, true)) {
            $venueOptions[] = $venueLoc;
        }

        // Fetch joined players and reserved slot counts for this session
        $playersJoined = [];
        $userAlreadyJoined = false;
        $joinedSlotsSum = 0;

        $registrations_query = sqlsrv_query(
            $conn,
            "SELECT r.player_id, COALESCE(r.slots_reserved, 1) AS slots_reserved, u.full_name
             FROM dbo.OPEN_PLAY_REGISTRATIONS r
             INNER JOIN dbo.USERS u ON r.player_id = u.user_id
             WHERE r.session_id = ? AND r.status = 'Joined'
             ORDER BY r.reg_id ASC",
            [$sid]
        );
        if ($registrations_query === false) {
            $registrations_query = sqlsrv_query(
                $conn,
                "SELECT r.player_id, 1 AS slots_reserved, u.full_name
                 FROM dbo.OPEN_PLAY_REGISTRATIONS r
                 INNER JOIN dbo.USERS u ON r.player_id = u.user_id
                 WHERE r.session_id = ? AND r.status = 'Joined'
                 ORDER BY r.reg_id ASC",
                [$sid]
            );
        }

        if ($registrations_query !== false) {
            while ($pr = sqlsrv_fetch_array($registrations_query, SQLSRV_FETCH_ASSOC)) {
                if (!is_array($pr)) {
                    continue;
                }
                $pid   = (int) ($pr['player_id'] ?? 0);
                $pname = trim((string) ($pr['full_name'] ?? 'Player'));
                $slCnt = max(1, min(4, (int) ($pr['slots_reserved'] ?? 1)));
                $joinedSlotsSum += $slCnt;
                $playersJoined[] = ($slCnt > 1) ? ($pname . ' (' . $slCnt . ' slots)') : $pname;

                if ($postedUserId > 0 && $pid === $postedUserId) {
                    $userAlreadyJoined = true;
                }
            }
        }

        $totSlots  = max(1, (int) ($row['total_slots'] ?? 4));
        $openSlots = max(0, $totSlots - $joinedSlotsSum);

        $imgPath  = $hasCourtPhotoCol ? trim((string) ($row['court_image_path'] ?? '')) : '';
        $cleanRel = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $imgPath), DIRECTORY_SEPARATOR);
        $hasImage = ($imgPath !== '' && is_file(__DIR__ . DIRECTORY_SEPARATOR . $cleanRel));
        $imgSrc   = str_replace('\\', '/', $imgPath);

        $hostName = trim((string) ($row['host_name'] ?? ''));
        if ($hostName === '') {
            $hostName = 'Host';
        }

        $isCreator = ($postedUserId > 0 && $hostId === $postedUserId);

        $sessions[] = [
            'session_id'      => $sid,
            'host_id'         => $hostId,
            'host_name'       => $hostName,
            'is_creator'      => $isCreator,
            'already_joined'  => $userAlreadyJoined,
            'title'           => (string) ($row['title'] ?? 'Open Play Session'),
            'raw_date'        => $rawDate,
            'disp_date'       => $dispDate,
            'time_slot'       => (string) ($row['time_slot'] ?? ''),
            'venue_label'     => $venueLabel !== '' ? $venueLabel : ($venueLoc !== '' ? $venueLoc : 'PickleSTRIKE Court'),
            'venue_location'  => $venueLoc,
            'total_slots'     => $totSlots,
            'joined_count'    => $joinedSlotsSum,
            'open_slots'      => $openSlots,
            'status'          => ($openSlots <= 0) ? 'Full' : (string) ($row['status'] ?? 'Open'),
            'players_joined'  => $playersJoined,
            'has_image'       => $hasImage,
            'image_src'       => $imgSrc
        ];
    }
}

// Apply optional Date & Venue filters
$filteredSessions = [];
foreach ($sessions as $s) {
    if ($filterDate !== '' && $s['raw_date'] !== $filterDate) {
        continue;
    }
    if ($filterVenue !== '' && strcasecmp($s['venue_location'], $filterVenue) !== 0 && stripos($s['venue_label'], $filterVenue) === false) {
        continue;
    }
    $filteredSessions[] = $s;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Open Plays</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">
    <style>
        .session-thumb-box {
            width: 100%;
            min-height: 190px;
            max-height: 220px;
            background-color: #e9ecef;
            overflow: hidden;
        }
        .session-thumb-box img {
            width: 100%;
            height: 100%;
            min-height: 190px;
            max-height: 220px;
            object-fit: cover;
            display: block;
        }
    </style>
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
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Dashboard</button>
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

        <!-- Page Header -->
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h3 fw-bold mb-1">Open Plays</h1>
                <p class="text-muted mb-0">Browse open play sessions, see who is hosting, check venue &amp; court details, and claim open slots.</p>
            </div>
            <form method="POST" action="playerdashboard.php" class="d-inline align-self-start align-self-md-auto">
                <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-outline-dark btn-sm">&larr; Back to Dashboard</button>
            </form>
        </div>

        <?php if ($statusMsg !== ''): ?>
            <div class="alert alert-<?php echo htmlspecialchars($statusType, ENT_QUOTES, 'UTF-8'); ?> shadow-sm mb-4" role="alert">
                <?php echo htmlspecialchars($statusMsg, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <!-- Filter Form -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <form method="POST" action="openplays.php" class="row g-3 align-items-end">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-5">
                        <label for="filterDate" class="form-label small fw-semibold mb-1">Filter by Date</label>
                        <input type="date" id="filterDate" name="filter_date" class="form-control" value="<?php echo htmlspecialchars($filterDate, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="col-md-5">
                        <label for="filterVenue" class="form-label small fw-semibold mb-1">Filter by Venue</label>
                        <select id="filterVenue" name="filter_venue" class="form-select">
                            <option value="">All Venues</option>
                            <?php foreach ($venueOptions as $vOpt): ?>
                                <option value="<?php echo htmlspecialchars($vOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo strcasecmp($filterVenue, $vOpt) === 0 ? 'selected' : ''; ?>>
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

        <!-- Open Play Sessions List -->
        <section class="d-flex flex-column gap-4">
            <?php if (empty($filteredSessions)): ?>
                <div class="card border-0 shadow-sm">
                    <div class="card-body p-4 text-center">
                        <p class="text-muted mb-3">No open play sessions match your selected date or venue filter.</p>
                        <form method="POST" action="openplays.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="btn btn-outline-dark btn-sm">Show All Open Plays</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <?php foreach ($filteredSessions as $s): ?>
                    <div class="card border-0 shadow-sm overflow-hidden">
                        <div class="row g-0">
                            <div class="col-md-4">
                                <div class="session-thumb-box" aria-label="Court Picture">
                                    <?php if (!empty($s['has_image'])): ?>
                                        <img src="<?php echo htmlspecialchars((string) $s['image_src'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($s['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="col-md-8">
                                <div class="card-body p-4 h-100 d-flex flex-column justify-content-between gap-3">
                                    <div>
                                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                            <div>
                                                <h2 class="h5 fw-bold mb-1"><?php echo htmlspecialchars($s['title'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                                <div class="small text-muted">
                                                    Hosted by: <strong class="text-dark"><?php echo htmlspecialchars($s['host_name'], ENT_QUOTES, 'UTF-8'); ?></strong> &bull;
                                                    Venue / Court: <strong class="text-dark"><?php echo htmlspecialchars($s['venue_label'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                </div>
                                            </div>
                                            <span class="badge <?php echo $s['open_slots'] > 0 && strtolower($s['status']) !== 'full' ? 'bg-success' : 'bg-secondary'; ?>">
                                                <?php echo htmlspecialchars($s['status'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo (int) $s['open_slots']; ?> / <?php echo (int) $s['total_slots']; ?> slots open
                                            </span>
                                        </div>

                                        <div class="small text-muted mb-2">
                                            Schedule: <strong class="text-dark"><?php echo htmlspecialchars($s['disp_date'], ENT_QUOTES, 'UTF-8'); ?></strong> &bull;
                                            Time: <strong class="text-dark"><?php echo htmlspecialchars($s['time_slot'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        </div>

                                        <div class="small text-muted">
                                            Players in Session (<?php echo (int) $s['joined_count']; ?>/<?php echo (int) $s['total_slots']; ?>):
                                            <?php if (empty($s['players_joined'])): ?>
                                                <span>None yet</span>
                                            <?php else: ?>
                                                <strong class="text-dark"><?php echo htmlspecialchars(implode(', ', $s['players_joined']), ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <div class="pt-2 border-top d-flex flex-wrap align-items-center justify-content-between gap-2">
                                        <?php if ($s['is_creator']): ?>
                                            <span class="badge bg-dark px-3 py-2">Hosted by You (1 Slot Reserved)</span>
                                        <?php elseif ($s['already_joined']): ?>
                                            <span class="badge bg-primary px-3 py-2">Joined</span>
                                        <?php elseif ($s['open_slots'] > 0 && strtolower($s['status']) !== 'full'): ?>
                                            <form method="POST" action="openplays.php" class="d-flex flex-wrap align-items-center gap-2">
                                                <input type="hidden" name="session_id" value="<?php echo (int) $s['session_id']; ?>">
                                                <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                                                <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="filter_date" value="<?php echo htmlspecialchars($filterDate, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="filter_venue" value="<?php echo htmlspecialchars($filterVenue, ENT_QUOTES, 'UTF-8'); ?>">

                                                <select name="slots_to_join" class="form-select form-select-sm w-auto" aria-label="Slots to join">
                                                    <?php for ($slotOpt = 1; $slotOpt <= (int) $s['open_slots']; $slotOpt++): ?>
                                                        <option value="<?php echo $slotOpt; ?>">
                                                            <?php echo $slotOpt . ($slotOpt === 1 ? ' Slot' : ' Slots'); ?>
                                                        </option>
                                                    <?php endfor; ?>
                                                </select>

                                                <button type="submit" name="join_session" value="1" class="btn btn-success btn-sm px-4">Join</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge bg-secondary px-3 py-2">Session Full</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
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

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

$resultFilter = trim($_POST['result_filter'] ?? 'all');
if (!in_array($resultFilter, ['all', 'Win', 'Loss'], true)) {
    $resultFilter = 'all';
}
$searchMatch = trim($_POST['search_match'] ?? '');

$matches     = [];
$totalWins   = 0;
$totalLosses = 0;

if ($postedUserId > 0) {
    $match_history_query = sqlsrv_query(
        $conn,
        "SELECT match_id, player_id, opponent_or_court, match_date, result_summary, points_delta, receipt_ref
         FROM dbo.MATCH_HISTORY
         WHERE player_id = ?
         ORDER BY match_date DESC, match_id DESC",
        [$postedUserId]
    );
    if ($match_history_query === false) {
        $match_history_query = sqlsrv_query(
            $conn,
            "SELECT match_id, player_id, opponent_or_court, match_date, result_summary, points_delta
             FROM dbo.MATCH_HISTORY
             WHERE player_id = ?
             ORDER BY match_date DESC, match_id DESC",
            [$postedUserId]
        );
    }
} else {
    $match_history_query = sqlsrv_query(
        $conn,
        "SELECT match_id, player_id, opponent_or_court, match_date, result_summary, points_delta, receipt_ref
         FROM dbo.MATCH_HISTORY
         ORDER BY match_date DESC, match_id DESC"
    );
    if ($match_history_query === false) {
        $match_history_query = sqlsrv_query(
            $conn,
            "SELECT match_id, player_id, opponent_or_court, match_date, result_summary, points_delta
             FROM dbo.MATCH_HISTORY
             ORDER BY match_date DESC, match_id DESC"
        );
    }
}

if ($match_history_query !== false) {
    while ($row = sqlsrv_fetch_array($match_history_query, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($row)) {
            continue;
        }
        $summary = (string) ($row['result_summary'] ?? 'Completed');
        $isWin   = (stripos($summary, 'won') !== false || stripos($summary, 'win') !== false);
        $isLoss  = (stripos($summary, 'lost') !== false || stripos($summary, 'loss') !== false);

        if ($isWin) {
            $totalWins++;
            $statusLabel = 'Win';
            $badgeClass  = 'bg-success';
        } elseif ($isLoss) {
            $totalLosses++;
            $statusLabel = 'Loss';
            $badgeClass  = 'bg-secondary';
        } else {
            $statusLabel = 'Completed';
            $badgeClass  = 'bg-dark';
        }

        $dateText = ($row['match_date'] instanceof DateTimeInterface)
            ? $row['match_date']->format('M j, Y')
            : (string) ($row['match_date'] ?? '');

        $delta   = (int) ($row['points_delta'] ?? 0);
        $receipt = trim((string) ($row['receipt_ref'] ?? ''));

        $matches[] = [
            'matchup'     => (string) ($row['opponent_or_court'] ?? 'Pickleball Match'),
            'date_time'   => $dateText,
            'score'       => $summary . ' (' . ($delta >= 0 ? '+' : '') . $delta . ' pts)',
            'status'      => $statusLabel,
            'badge_class' => $badgeClass,
            'venue'       => $receipt !== '' ? 'Receipt Ref: ' . $receipt : 'PickleSTRIKE Court'
        ];
    }
}

$filteredMatches = [];
foreach ($matches as $m) {
    if (!is_array($m)) {
        continue;
    }
    if ($resultFilter === 'Win' && ($m['status'] ?? '') !== 'Win') {
        continue;
    }
    if ($resultFilter === 'Loss' && ($m['status'] ?? '') !== 'Loss') {
        continue;
    }
    if ($searchMatch !== '') {
        $haystack = strtolower(($m['matchup'] ?? '') . ' ' . ($m['venue'] ?? '') . ' ' . ($m['score'] ?? ''));
        if (strpos($haystack, strtolower($searchMatch)) === false) {
            continue;
        }
    }
    $filteredMatches[] = $m;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Match History</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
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
                <h1 class="h3 fw-bold mb-1">Match History</h1>
                <p class="text-muted mb-0">Complete Pickleball match log for <?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form method="POST" action="playerdashboard.php" class="d-inline">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="btn btn-outline-dark btn-sm">&larr; Back to Dashboard</button>
                </form>
            </div>
        </div>

        <!-- Summary Strip -->
        <section class="row g-3 mb-4">
            <div class="col-sm-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-3 px-4">
                        <div class="text-muted small">Matches Played</div>
                        <div class="h4 fw-bold mb-0 mt-1"><?php echo count($matches); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-3 px-4">
                        <div class="text-muted small">Wins</div>
                        <div class="h4 fw-bold text-success mb-0 mt-1"><?php echo (int) $totalWins; ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-3 px-4">
                        <div class="text-muted small">Losses</div>
                        <div class="h4 fw-bold text-secondary mb-0 mt-1"><?php echo (int) $totalLosses; ?></div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Filter & Search ($_POST) -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <form method="POST" action="matchhistory.php" class="row g-3 align-items-end">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-4">
                        <label for="resultFilter" class="form-label small fw-semibold mb-1">Result</label>
                        <select id="resultFilter" name="result_filter" class="form-select form-select-sm">
                            <option value="all" <?php echo $resultFilter === 'all' ? 'selected' : ''; ?>>All Matches</option>
                            <option value="Win" <?php echo $resultFilter === 'Win' ? 'selected' : ''; ?>>Wins Only</option>
                            <option value="Loss" <?php echo $resultFilter === 'Loss' ? 'selected' : ''; ?>>Losses Only</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label for="searchMatch" class="form-label small fw-semibold mb-1">Search Opponent or Court</label>
                        <input type="text" id="searchMatch" name="search_match" class="form-control form-control-sm" value="<?php echo htmlspecialchars($searchMatch, ENT_QUOTES, 'UTF-8'); ?>" placeholder="e.g., Court 1, Doubles">
                    </div>

                    <div class="col-md-2">
                        <button type="submit" class="btn btn-dark btn-sm w-100">Filter</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Full Match Log -->
        <section class="card border-0 shadow-sm">
            <div class="list-group list-group-flush">
                <?php if (empty($filteredMatches)): ?>
                    <div class="list-group-item p-4 text-center text-muted small">
                        No matches found for the selected filter.
                    </div>
                <?php else: ?>
                    <?php foreach ($filteredMatches as $match): ?>
                        <?php if (!is_array($match)) { continue; } ?>
                        <div class="list-group-item p-3 p-md-4 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="badge <?php echo htmlspecialchars((string) ($match['badge_class'] ?? 'bg-dark'), ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars((string) ($match['status'] ?? 'Completed'), ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                    <strong><?php echo htmlspecialchars((string) ($match['matchup'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong>
                                </div>
                                <div class="small text-muted"><?php echo htmlspecialchars((string) ($match['date_time'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars((string) ($match['venue'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                            <div class="fw-bold text-dark text-sm-end">
                                <?php echo htmlspecialchars((string) ($match['score'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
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

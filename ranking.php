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

$filterLevel  = trim($_POST['filter_level'] ?? 'all');
$searchPlayer = trim($_POST['search_player'] ?? '');

$rankings = [];
$rSql = "SELECT u.user_id, u.full_name, u.email, u.skill_level, u.ranking_points,
                COUNT(m.match_id) AS played_count,
                SUM(CASE WHEN m.result_summary LIKE '%Won%' OR m.result_summary LIKE '%Win%' THEN 1 ELSE 0 END) AS wins_count,
                SUM(CASE WHEN m.result_summary LIKE '%Lost%' OR m.result_summary LIKE '%Loss%' THEN 1 ELSE 0 END) AS losses_count
         FROM dbo.USERS u
         LEFT JOIN dbo.MATCH_HISTORY m ON u.user_id = m.player_id
         WHERE u.role = 'player'
         GROUP BY u.user_id, u.full_name, u.email, u.skill_level, u.ranking_points
         ORDER BY u.ranking_points DESC, u.full_name ASC";
$rankings_query = sqlsrv_query($conn, $rSql);

$position = 1;
$currentUserRow = null;
if ($rankings_query !== false) {
    while ($row = sqlsrv_fetch_array($rankings_query, SQLSRV_FETCH_ASSOC)) {
        if (!is_array($row)) {
            continue;
        }
        $entry = [
            'user_id'     => (int) ($row['user_id'] ?? 0),
            'rank'        => $position++,
            'name'        => (string) ($row['full_name'] ?? 'Player'),
            'email'       => (string) ($row['email'] ?? ''),
            'skill_level' => trim((string) ($row['skill_level'] ?? '')) !== '' ? trim((string) $row['skill_level']) : 'Beginner',
            'played'      => (int) ($row['played_count'] ?? 0),
            'wins'        => (int) ($row['wins_count'] ?? 0),
            'losses'      => (int) ($row['losses_count'] ?? 0),
            'points'      => (int) ($row['ranking_points'] ?? 0)
        ];
        $rankings[] = $entry;

        if (($postedUserId > 0 && $entry['user_id'] === $postedUserId) ||
            ($postedUserId <= 0 && strcasecmp($entry['name'], $playerName) === 0)) {
            $currentUserRow = $entry;
        }
    }
}

$filteredRankings = [];
foreach ($rankings as $row) {
    if ($filterLevel !== 'all' && strcasecmp($row['skill_level'], $filterLevel) !== 0) {
        continue;
    }
    if ($searchPlayer !== '' && stripos($row['name'], $searchPlayer) === false) {
        continue;
    }
    $filteredRankings[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Pickleball Rankings</title>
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
                            <button type="submit" class="nav-link active btn btn-link text-decoration-none px-2">Ranking</button>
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
                <h1 class="h3 fw-bold mb-1">Pickleball Rankings</h1>
                <p class="text-muted mb-0">Leaderboard standings based on Pickleball match results, wins, and ranking points.</p>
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

        <!-- Current Player Ranking Summary Strip -->
        <?php if ($currentUserRow !== null): ?>
            <section class="row g-3 mb-4">
                <div class="col-sm-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3 px-4">
                            <div class="text-muted small">Your Current Rank</div>
                            <div class="h4 fw-bold text-success mb-0 mt-1">#<?php echo (int) $currentUserRow['rank']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3 px-4">
                            <div class="text-muted small">Skill Division</div>
                            <div class="h4 fw-bold mb-0 mt-1"><?php echo htmlspecialchars($currentUserRow['skill_level'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3 px-4">
                            <div class="text-muted small">Ranking Points</div>
                            <div class="h4 fw-bold mb-0 mt-1"><?php echo (int) $currentUserRow['points']; ?> pts</div>
                        </div>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <!-- Filter by Skill Level & Player Name -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <form method="POST" action="ranking.php" class="row g-3 align-items-end">
                    <input type="hidden" name="user_id" value="<?php echo (int) $postedUserId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($playerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($playerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($playerSkill, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-4">
                        <label for="filterLevel" class="form-label small fw-semibold mb-1">Skill Level</label>
                        <select id="filterLevel" name="filter_level" class="form-select form-select-sm">
                            <option value="all" <?php echo $filterLevel === 'all' ? 'selected' : ''; ?>>All Skill Levels</option>
                            <option value="Beginner" <?php echo strcasecmp($filterLevel, 'Beginner') === 0 ? 'selected' : ''; ?>>Beginner</option>
                            <option value="Intermediate" <?php echo strcasecmp($filterLevel, 'Intermediate') === 0 ? 'selected' : ''; ?>>Intermediate</option>
                            <option value="Advanced" <?php echo strcasecmp($filterLevel, 'Advanced') === 0 ? 'selected' : ''; ?>>Advanced</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label for="searchPlayer" class="form-label small fw-semibold mb-1">Search Player</label>
                        <input type="text" id="searchPlayer" name="search_player" class="form-control form-control-sm" value="<?php echo htmlspecialchars($searchPlayer, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Enter player name">
                    </div>

                    <div class="col-md-2">
                        <button type="submit" class="btn btn-dark btn-sm w-100">Filter</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Leaderboard Table -->
        <section class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col" class="ps-4">Rank</th>
                            <th scope="col">Player</th>
                            <th scope="col">Skill Level</th>
                            <th scope="col" class="text-center">Played</th>
                            <th scope="col" class="text-center">W – L</th>
                            <th scope="col" class="text-end pe-4">Points</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($filteredRankings)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted small">No players match your filter.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($filteredRankings as $row): ?>
                                <?php $isCurrentPlayer = ($postedUserId > 0 && (int) $row['user_id'] === $postedUserId) || ($postedUserId <= 0 && strcasecmp($row['name'], $playerName) === 0); ?>
                                <tr class="<?php echo $isCurrentPlayer ? 'table-success' : ''; ?>">
                                    <td class="ps-4 fw-bold">#<?php echo (int) $row['rank']; ?></td>
                                    <td>
                                        <span class="fw-semibold"><?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php if ($isCurrentPlayer): ?>
                                            <span class="badge bg-success ms-1">You</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($row['skill_level'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="text-center"><?php echo (int) $row['played']; ?></td>
                                    <td class="text-center"><?php echo (int) $row['wins']; ?> – <?php echo (int) $row['losses']; ?></td>
                                    <td class="text-end pe-4 fw-bold"><?php echo (int) $row['points']; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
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

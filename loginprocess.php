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

$loginError = ''; // Initialize the login error message
$authenticatedUser = null; // Initialize the authenticated user data
$targetDashboard = ''; // Initialize the target dashboard URL
$targetLabel = ''; // Initialize the target button label

//saves the user data to the session if login is successful
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';

    // Validate email and password inputs
    if ($email === '' || $password === '') {
        $loginError = 'Please enter both your email address and password.';
    } else {
        $sql = "SELECT TOP 1 user_id, email, password_hash, role, full_name, skill_level
                FROM dbo.USERS
                WHERE email = ?";
        $user_query = sqlsrv_query($conn, $sql, [$email]);

        if ($user_query === false) {
            die(print_r(sqlsrv_errors(), true));
        }

        $row = sqlsrv_fetch_array($user_query, SQLSRV_FETCH_ASSOC);
        if (is_array($row)) {
            $storedHash = (string) ($row['password_hash'] ?? '');
            $isValidPassword = ($storedHash !== '') && (
                password_verify($password, $storedHash) || hash_equals($storedHash, $password)
            );

            if ($isValidPassword) {
                $rawRole = strtolower(trim((string) ($row['role'] ?? '')));
                $userId = (int) ($row['user_id'] ?? 0);
                $fullName = trim((string) ($row['full_name'] ?? ''));
                $userEmail = trim((string) ($row['email'] ?? $email));
                $skillLevel = trim((string) ($row['skill_level'] ?? ''));

                //checks the role of the user and sets the target dashboard and label accordingly

                //if role is venue owner/manager
                if ($rawRole === 'venue_owner' || $rawRole === 'admin' || $rawRole === 'manager') {
                    $targetDashboard = 'managerdashboard.php';
                    $targetLabel = 'Continue to Manager Dashboard';
                    $authenticatedUser = [
                        'user_id'    => $userId,
                        'fullname'   => $fullName !== '' ? $fullName : 'Venue Manager',
                        'email'      => $userEmail,
                        'role'       => 'venue_owner',
                        'skillLevel' => ''
                    ];
                //if role is player
                } elseif ($rawRole === 'player') {
                    $targetDashboard = 'playerdashboard.php';
                    $targetLabel = 'Continue to Player Dashboard';
                    $authenticatedUser = [
                        'user_id'    => $userId,
                        'fullname'   => $fullName !== '' ? $fullName : 'Player Name',
                        'email'      => $userEmail,
                        'role'       => 'player',
                        'skillLevel' => $skillLevel !== '' ? $skillLevel : 'Intermediate'
                    ];
                } else {
                    $loginError = 'Your account role is not recognized. Please register again.';
                }
            } else {
                $loginError = 'Invalid email address or password.';
            }
        } else {
            $loginError = 'Invalid email address or password.';
        }
    }
} else {
    $loginError = 'Please submit the login form to sign in.';
}

?>
<!-- shows if the login is successful or not and redirects to the appropriate dashboard if successful -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Sign In Status</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">

</head>
<body class="bg-light d-flex flex-column min-vh-100">

    <nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top">
        <div class="container">
            <a class="navbar-brand fw-bold" href="home.html">PickleSTRIKE</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#authNav" aria-controls="authNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="authNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-2">
                    <li class="nav-item"><a class="nav-link" href="home.html">Home</a></li>
                    <li class="nav-item"><a class="nav-link" href="login.html">Log In</a></li>
                    <li class="nav-item"><a class="nav-link" href="register.php">Register</a></li>
                </ul>
            </div>
        </div>
    </nav>

    <main class="container py-5 flex-grow-1 d-flex align-items-center justify-content-center">
        <div class="col-12 col-md-8 col-lg-6">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4 p-md-5">
                    <?php if ($authenticatedUser !== null && $targetDashboard !== ''): ?>
                        <span class="badge bg-success mb-2">Login Verified</span>
                        <h1 class="h4 fw-bold mb-2">Welcome back, <?php echo htmlspecialchars($authenticatedUser['fullname'], ENT_QUOTES, 'UTF-8'); ?>!</h1>
                        <p class="text-muted small mb-4">
                            Signed in as <strong><?php echo htmlspecialchars($authenticatedUser['email'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            (<?php echo htmlspecialchars($authenticatedUser['role'] === 'venue_owner' ? 'Venue Owner / Court Manager' : 'Player', ENT_QUOTES, 'UTF-8'); ?>).
                        </p>

                        <form action="<?php echo htmlspecialchars($targetDashboard, ENT_QUOTES, 'UTF-8'); ?>" method="POST" class="d-grid">
                            <input type="hidden" name="user_id" value="<?php echo (int) $authenticatedUser['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($authenticatedUser['fullname'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($authenticatedUser['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="role" value="<?php echo htmlspecialchars($authenticatedUser['role'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php if ($authenticatedUser['skillLevel'] !== ''): ?>
                                <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($authenticatedUser['skillLevel'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endif; ?>
                            <button type="submit" class="btn btn-success btn-lg"><?php echo htmlspecialchars($targetLabel, ENT_QUOTES, 'UTF-8'); ?></button>
                        </form>
                    <?php else: ?>
                        <span class="badge bg-danger mb-2">Sign In Failed</span>
                        <h1 class="h4 fw-bold mb-2">Unable to Log In</h1>
                        <p class="text-muted mb-4"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></p>
                        <div class="d-flex flex-wrap gap-2">
                            <a href="login.html" class="btn btn-dark">Back to Log In</a>
                            <a href="register.php" class="btn btn-outline-secondary">Create Account</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>

    <footer class="bg-dark text-white py-4 mt-auto">
        <div class="container">
            <p class="text-center mb-0">&copy; 2026 PickleSTRIKE. All rights reserved.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>

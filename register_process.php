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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: register.html");
    exit;
}

$role     = trim($_POST['role'] ?? '');
$email    = trim($_POST['email'] ?? '');
$fullname = trim($_POST['fullname'] ?? '');
$age      = isset($_POST['age']) ? (int) $_POST['age'] : 0;
$gender   = trim($_POST['gender'] ?? '');
$phone    = trim($_POST['phone'] ?? '');
$rawSkill = trim($_POST['skillLevel'] ?? '');
$password = $_POST['password'] ?? '';

$errors = [];
$allowedSkills  = ['Beginner', 'Intermediate', 'Advanced'];
$allowedGenders = ['male', 'female', 'other'];

if (!in_array($role, ['player', 'venue_owner'], true)) {
    $errors[] = "Please select a valid account role.";
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "Please enter a valid email address.";
}
if ($fullname === '') {
    $errors[] = "Please enter your full name.";
}
if ($age < 13 || $age > 100) {
    $errors[] = "Age must be between 13 and 100.";
}
if (!in_array($gender, $allowedGenders, true)) {
    $errors[] = "Please select a valid gender.";
}
if ($phone === '') {
    $errors[] = "Please enter a phone number.";
}
if (strlen($password) < 6) {
    $errors[] = "Password must be at least 6 characters.";
}

if ($role === 'player') {
    if (!in_array($rawSkill, $allowedSkills, true)) {
        $errors[] = "Players must select Beginner, Intermediate, or Advanced.";
    }
    $skillLevelToSave = $rawSkill;
} else {
    $skillLevelToSave = 'Not Applicable';
}

// Default non-null path; user can upload a JPG/PNG ID picture in Player/Manager Profile
$defaultIdPath = 'uploads/default_id.png';

$createdUserId = null;
if (empty($errors)) {
    $check_sql = "SELECT TOP 1 user_id FROM dbo.USERS WHERE email = ?";
    $check_query = sqlsrv_query($conn, $check_sql, [$email]);
    if ($check_query === false) {
        $errors[] = "Database error checking email: " . print_r(sqlsrv_errors(), true);
    } elseif (sqlsrv_fetch_array($check_query, SQLSRV_FETCH_ASSOC)) {
        $errors[] = "An account with that email already exists.";
    } else {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $insert_sql = "INSERT INTO dbo.USERS (email, password_hash, role, full_name, gender, mobile, skill_level, ranking_points, id_upload_path)
                       VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?);
                       SELECT SCOPE_IDENTITY() AS new_id;";
        $insert_query = sqlsrv_query($conn, $insert_sql, [
            $email,
            $passwordHash,
            $role,
            $fullname,
            $gender,
            $phone,
            $skillLevelToSave,
            $defaultIdPath
        ]);

        if ($insert_query === false) {
            $errors[] = "Could not create account: " . print_r(sqlsrv_errors(), true);
        } else {
            sqlsrv_next_result($insert_query);
            $idRow = sqlsrv_fetch_array($insert_query, SQLSRV_FETCH_ASSOC);
            $createdUserId = isset($idRow['new_id']) ? (int) $idRow['new_id'] : null;
        }
    }
}

$targetDashboard = ($role === 'venue_owner') ? 'managerdashboard.php' : 'playerdashboard.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Registration Status</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">
    
</head>
<body class="bg-light d-flex flex-column min-vh-100">
    <main class="container py-5 flex-grow-1 d-flex align-items-center">
        <div class="row justify-content-center w-100">
            <div class="col-12 col-lg-7">
                <div class="card border-0 shadow-sm">
                    <div class="card-body p-4 p-md-5">
                        <?php if (!empty($errors)): ?>
                            <h1 class="h4 fw-bold text-danger mb-3">Registration Incomplete</h1>
                            <ul class="mb-4">
                                <?php foreach ($errors as $error): ?>
                                    <li><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <a href="register.html" class="btn btn-dark">Back to Register</a>
                        <?php else: ?>
                            <h1 class="h4 fw-bold text-success mb-3">Account Registered</h1>
                            <p class="text-muted small mb-4">Your PickleStrike account is ready. You can add your birthday, country, city, and JPG/PNG ID picture anytime in your profile.</p>
                            <ul class="list-group list-group-flush mb-4 small">
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Role</span>
                                    <strong><?php echo htmlspecialchars($role === 'player' ? 'Player' : 'Venue Owner / Court Manager', ENT_QUOTES, 'UTF-8'); ?></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Full Name</span>
                                    <strong><?php echo htmlspecialchars($fullname, ENT_QUOTES, 'UTF-8'); ?></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Gender</span>
                                    <strong><?php echo htmlspecialchars(ucfirst($gender), ENT_QUOTES, 'UTF-8'); ?></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Email</span>
                                    <strong><?php echo htmlspecialchars($email, ENT_QUOTES, 'UTF-8'); ?></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Skill Level</span>
                                    <strong><?php echo htmlspecialchars($skillLevelToSave, ENT_QUOTES, 'UTF-8'); ?></strong>
                                </li>
                            </ul>

                            <form action="<?php echo htmlspecialchars($targetDashboard, ENT_QUOTES, 'UTF-8'); ?>" method="POST">
                                <input type="hidden" name="user_id" value="<?php echo (int) ($createdUserId ?? 0); ?>">
                                <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($fullname, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="email" value="<?php echo htmlspecialchars($email, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="role" value="<?php echo htmlspecialchars($role, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($skillLevelToSave, ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="btn btn-<?php echo $role === 'venue_owner' ? 'dark' : 'success'; ?>">
                                    Continue to <?php echo $role === 'venue_owner' ? 'Manager Dashboard' : 'Player Dashboard'; ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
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
$postedEmail  = trim($_POST['email'] ?? '');

$profile = [
    'user_id'        => $postedUserId,
    'full_name'      => trim($_POST['fullname'] ?? '') !== '' ? trim($_POST['fullname']) : 'Player',
    'email'          => $postedEmail,
    'gender'         => 'other',
    'mobile'         => '',
    'birthdate'      => '',
    'country'        => '',
    'city'           => '',
    'skill_level'    => trim($_POST['skillLevel'] ?? '') !== '' ? trim($_POST['skillLevel']) : 'Intermediate',
    'ranking_points' => 0,
    'id_upload_path' => 'uploads/default_id.png'
];

$saveErrors  = [];
$saveSuccess = '';
$openEdit    = isset($_POST['open_edit']) && (string) $_POST['open_edit'] === '1';

// Handle profile update via $_POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {
    $openEdit     = true;
    $targetUserId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
    $fullName     = trim($_POST['full_name'] ?? '');
    $email        = trim($_POST['email'] ?? '');
    $gender       = trim($_POST['gender'] ?? '');
    $mobile       = trim($_POST['mobile'] ?? '');
    $birthdate    = trim($_POST['birthdate'] ?? '');
    $country      = trim($_POST['country'] ?? '');
    $city         = trim($_POST['city'] ?? '');
    $skillLevel   = trim($_POST['skill_level'] ?? '');

    $allowedSkills  = ['Beginner', 'Intermediate', 'Advanced'];
    $allowedGenders = ['male', 'female', 'other'];

    if ($targetUserId <= 0) {
        $saveErrors[] = "Invalid User ID.";
    }
    if ($fullName === '') {
        $saveErrors[] = "Full name is required.";
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $saveErrors[] = "A valid email address is required.";
    }
    if (!in_array($gender, $allowedGenders, true)) {
        $saveErrors[] = "Please select a valid gender.";
    }
    if ($mobile === '') {
        $saveErrors[] = "Mobile number is required.";
    }
    if (!in_array($skillLevel, $allowedSkills, true)) {
        $saveErrors[] = "Skill level must be Beginner, Intermediate, or Advanced.";
    }

    $birthdateToSave = null;
    if ($birthdate !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $birthdate);
        if ($dt === false || $dt->format('Y-m-d') !== $birthdate) {
            $saveErrors[] = "Birthdate must be a valid date (YYYY-MM-DD).";
        } else {
            $birthdateToSave = $birthdate;
        }
    }

    // Preserve existing id_upload_path if no new image is uploaded
    $currentIdPath = $profile['id_upload_path'];
    if ($targetUserId > 0) {
        $current_id_query = sqlsrv_query($conn, "SELECT TOP 1 id_upload_path FROM dbo.USERS WHERE user_id = ?", [$targetUserId]);
        if ($current_id_query !== false) {
            $curRow = sqlsrv_fetch_array($current_id_query, SQLSRV_FETCH_ASSOC);
            if ($curRow && !empty($curRow['id_upload_path'])) {
                $currentIdPath = (string) $curRow['id_upload_path'];
            }
        }
    }

    $newIdPathToSave = $currentIdPath;
    $fileInfo = $_FILES['id_upload'] ?? null;
    $allowedExtMap = [
        'jpg'  => 'jpg',
        'jpeg' => 'jpg',
        'png'  => 'png'
    ];

    if ($fileInfo !== null && isset($fileInfo['error']) && (int) $fileInfo['error'] !== UPLOAD_ERR_NO_FILE) {
        if ((int) $fileInfo['error'] !== UPLOAD_ERR_OK) {
            $saveErrors[] = "Error uploading ID/profile picture.";
        } else {
            $origName = (string) ($fileInfo['name'] ?? '');
            $tmpName  = (string) ($fileInfo['tmp_name'] ?? '');
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            if (!isset($allowedExtMap[$ext])) {
                $saveErrors[] = "Only JPG or PNG files are accepted for the ID/profile picture.";
            } else {
                $imgSize  = @getimagesize($tmpName);
                $mimeType = is_array($imgSize) ? ($imgSize['mime'] ?? '') : '';
                if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
                    $saveErrors[] = "Uploaded file must be a valid JPG or PNG image.";
                } elseif (empty($saveErrors)) {
                    $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                        $saveErrors[] = "Could not create uploads directory.";
                    } else {
                        $fileName   = 'id_' . $targetUserId . '_' . time() . '.' . $allowedExtMap[$ext];
                        $diskTarget = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
                        if (!move_uploaded_file($tmpName, $diskTarget)) {
                            $saveErrors[] = "Failed to save uploaded JPG/PNG file.";
                        } else {
                            $newIdPathToSave = 'uploads/' . $fileName;
                        }
                    }
                }
            }
        }
    }

    if (empty($saveErrors)) {
        $updSql = "UPDATE dbo.USERS
                   SET full_name = ?,
                       email = ?,
                       gender = ?,
                       mobile = ?,
                       birthdate = ?,
                       country = ?,
                       city = ?,
                       skill_level = ?,
                       id_upload_path = ?
                   WHERE user_id = ?";
        $update_profile_query = sqlsrv_query($conn, $updSql, [
            $fullName,
            $email,
            $gender,
            $mobile,
            $birthdateToSave,
            $country !== '' ? $country : null,
            $city !== '' ? $city : null,
            $skillLevel,
            $newIdPathToSave,
            $targetUserId
        ]);
        if ($update_profile_query === false) {
            $saveErrors[] = "Could not update profile: " . print_r(sqlsrv_errors(), true);
        } else {
            $saveSuccess  = "Profile details updated in DLSU2.";
            $postedUserId = $targetUserId;
            $openEdit     = false;
        }
    }
}

// Reload latest user profile from dbo.USERS
if ($postedUserId > 0) {
    $qSql = "SELECT TOP 1 user_id, email, full_name, gender, mobile, birthdate, country, city, skill_level, ranking_points, id_upload_path
             FROM dbo.USERS WHERE user_id = ?";
    $profile_query = sqlsrv_query($conn, $qSql, [$postedUserId]);
    if ($profile_query !== false) {
        $row = sqlsrv_fetch_array($profile_query, SQLSRV_FETCH_ASSOC);
        if ($row) {
            $bdayFormatted = '';
            if ($row['birthdate'] instanceof DateTimeInterface) {
                $bdayFormatted = $row['birthdate']->format('Y-m-d');
            } elseif (!empty($row['birthdate'])) {
                $bdayFormatted = (string) $row['birthdate'];
            }
            $profile = [
                'user_id'        => (int) $row['user_id'],
                'full_name'      => (string) ($row['full_name'] ?? ''),
                'email'          => (string) ($row['email'] ?? ''),
                'gender'         => strtolower((string) ($row['gender'] ?? 'other')),
                'mobile'         => (string) ($row['mobile'] ?? ''),
                'birthdate'      => $bdayFormatted,
                'country'        => (string) ($row['country'] ?? ''),
                'city'           => (string) ($row['city'] ?? ''),
                'skill_level'    => (string) ($row['skill_level'] ?? 'Intermediate'),
                'ranking_points' => (int) ($row['ranking_points'] ?? 0),
                'id_upload_path' => (string) ($row['id_upload_path'] ?? 'uploads/default_id.png')
            ];
        }
    }
}

// Determine whether a custom uploaded ID image exists
$cleanRelPath = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $profile['id_upload_path']), DIRECTORY_SEPARATOR);
$hasUploadedId = (
    $profile['id_upload_path'] !== '' &&
    $profile['id_upload_path'] !== 'uploads/default_id.png' &&
    is_file(__DIR__ . DIRECTORY_SEPARATOR . $cleanRelPath)
);
$idImgSrc = str_replace('\\', '/', $profile['id_upload_path']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Player Profile</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">

    <style>
        .profile-id-circle {
            width: 96px;
            height: 96px;
            border-radius: 50%;
            background-color: #ced4da;
            overflow: hidden;
            flex-shrink: 0;
        }
        .profile-id-circle img {
            width: 100%;
            height: 100%;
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
                            <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Dashboard</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="playerbookings.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Bookings</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="ranking.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link btn btn-link text-decoration-none px-2">Ranking</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="playerprofile.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link active btn btn-link text-decoration-none px-2">Profile</button>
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
        <div class="row justify-content-center">
            <div class="col-12 col-lg-8">

                <?php if ($saveSuccess !== ''): ?>
                    <div class="alert alert-success"><?php echo htmlspecialchars($saveSuccess, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <?php if (!empty($saveErrors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($saveErrors as $err): ?>
                                <li><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <!-- Profile Header Card (Circular Gray Placeholder / Uploaded ID Picture Alongside Name & User ID) -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="profile-id-circle" aria-label="Player ID Picture">
                                <?php if ($hasUploadedId): ?>
                                    <img src="<?php echo htmlspecialchars($idImgSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="ID Picture of <?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                <?php endif; ?>
                            </div>
                            <div>
                                <h1 class="h3 fw-bold mb-1"><?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?></h1>
                                <div class="small text-muted">User ID: <?php echo (int) $profile['user_id']; ?></div>
                                <div class="mt-2">
                                    <span class="badge bg-success"><?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="badge bg-dark ms-1"><?php echo (int) $profile['ranking_points']; ?> pts</span>
                                </div>
                            </div>
                        </div>

                        <form method="POST" action="playerprofile.php" class="align-self-start align-self-sm-center">
                            <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="skillLevel" value="<?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="open_edit" value="<?php echo $openEdit ? '0' : '1'; ?>">
                            <button type="submit" class="btn btn-dark btn-sm"><?php echo $openEdit ? 'Close Edit' : 'Edit Profile'; ?></button>
                        </form>
                    </div>
                </div>

                <!-- Personal Details Card -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5 fw-bold mb-3">Personal Details</h2>
                        <ul class="list-group list-group-flush">
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Full Name</span>
                                <strong><?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Email</span>
                                <strong><?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Gender</span>
                                <strong><?php echo htmlspecialchars(ucfirst($profile['gender']), ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Mobile</span>
                                <strong><?php echo htmlspecialchars($profile['mobile'] !== '' ? $profile['mobile'] : 'Not set', ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Birthday</span>
                                <strong><?php echo htmlspecialchars($profile['birthdate'] !== '' ? $profile['birthdate'] : 'Not set', ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Country</span>
                                <strong><?php echo htmlspecialchars($profile['country'] !== '' ? $profile['country'] : 'Not set', ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">City</span>
                                <strong><?php echo htmlspecialchars($profile['city'] !== '' ? $profile['city'] : 'Not set', ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <span class="text-muted">Skill Level</span>
                                <strong><?php echo htmlspecialchars($profile['skill_level'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Edit Profile Form -->
                <?php if ($openEdit): ?>
                    <div class="card border-0 shadow-sm">
                        <div class="card-body p-4 p-md-5">
                            <h2 class="h5 fw-bold mb-4">Edit Profile</h2>
                            <form method="POST" action="playerprofile.php" enctype="multipart/form-data">
                                <input type="hidden" name="save_profile" value="1">
                                <input type="hidden" name="user_id" value="<?php echo (int) $profile['user_id']; ?>">

                                <div class="row mb-3 align-items-center">
                                    <label class="col-sm-4 col-form-label fw-semibold">User ID</label>
                                    <div class="col-sm-8">
                                        <input type="text" class="form-control bg-light" value="<?php echo (int) $profile['user_id']; ?>" readonly>
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="fullName" class="col-sm-4 col-form-label fw-semibold">Full Name</label>
                                    <div class="col-sm-8">
                                        <input type="text" id="fullName" name="full_name" class="form-control" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="email" class="col-sm-4 col-form-label fw-semibold">Email Address</label>
                                    <div class="col-sm-8">
                                        <input type="email" id="email" name="email" class="form-control" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="gender" class="col-sm-4 col-form-label fw-semibold">Gender</label>
                                    <div class="col-sm-8">
                                        <select id="gender" name="gender" class="form-select" required>
                                            <option value="male" <?php echo $profile['gender'] === 'male' ? 'selected' : ''; ?>>Male</option>
                                            <option value="female" <?php echo $profile['gender'] === 'female' ? 'selected' : ''; ?>>Female</option>
                                            <option value="other" <?php echo $profile['gender'] === 'other' ? 'selected' : ''; ?>>Other</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="mobile" class="col-sm-4 col-form-label fw-semibold">Mobile Number</label>
                                    <div class="col-sm-8">
                                        <input type="text" id="mobile" name="mobile" class="form-control" value="<?php echo htmlspecialchars($profile['mobile'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="birthdate" class="col-sm-4 col-form-label fw-semibold">Birthday</label>
                                    <div class="col-sm-8">
                                        <input type="date" id="birthdate" name="birthdate" class="form-control" value="<?php echo htmlspecialchars($profile['birthdate'], ENT_QUOTES, 'UTF-8'); ?>">
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="country" class="col-sm-4 col-form-label fw-semibold">Country</label>
                                    <div class="col-sm-8">
                                        <input type="text" id="country" name="country" class="form-control" value="<?php echo htmlspecialchars($profile['country'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="e.g., Philippines">
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="city" class="col-sm-4 col-form-label fw-semibold">City</label>
                                    <div class="col-sm-8">
                                        <input type="text" id="city" name="city" class="form-control" value="<?php echo htmlspecialchars($profile['city'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="e.g., Manila">
                                    </div>
                                </div>

                                <div class="row mb-3 align-items-center">
                                    <label for="skillLevel" class="col-sm-4 col-form-label fw-semibold">Skill Level</label>
                                    <div class="col-sm-8">
                                        <select id="skillLevel" name="skill_level" class="form-select" required>
                                            <option value="Beginner" <?php echo $profile['skill_level'] === 'Beginner' ? 'selected' : ''; ?>>Beginner</option>
                                            <option value="Intermediate" <?php echo $profile['skill_level'] === 'Intermediate' ? 'selected' : ''; ?>>Intermediate</option>
                                            <option value="Advanced" <?php echo $profile['skill_level'] === 'Advanced' ? 'selected' : ''; ?>>Advanced</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="row mb-4 align-items-start">
                                    <label for="idUpload" class="col-sm-4 col-form-label fw-semibold">ID / Profile Picture</label>
                                    <div class="col-sm-8">
                                        <input type="file" id="idUpload" name="id_upload" class="form-control" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
                                        <small class="form-text text-muted">Only JPG or PNG files are accepted.</small>
                                    </div>
                                </div>

                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg">Save Changes</button>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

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

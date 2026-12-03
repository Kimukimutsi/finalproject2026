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
    header("Location: home.html");
    exit;
}

$senderName  = trim($_POST['contact_name'] ?? '');
$senderEmail = trim($_POST['contact_email'] ?? '');
$subject     = trim($_POST['contact_subject'] ?? 'Website Inquiry');
$messageBody = trim($_POST['contact_message'] ?? '');
$rawUserId   = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
$userId      = $rawUserId > 0 ? $rawUserId : null;

$errors = [];
if ($senderName === '') {
    $errors[] = "Please enter your name.";
}
if ($senderEmail === '' || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "Please enter a valid email address.";
}
if ($subject === '') {
    $errors[] = "Please enter a subject.";
}
if ($messageBody === '') {
    $errors[] = "Please enter your message.";
}

$saved = false;
if (empty($errors)) {
    $sql = "INSERT INTO dbo.CONTACT_MESSAGES (user_id, sender_name, sender_email, subject, message_body)
            VALUES (?, ?, ?, ?, ?)";
    $params = [$userId, $senderName, $senderEmail, $subject, $messageBody];
    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        $errors[] = "Could not save message: " . print_r(sqlsrv_errors(), true);
    } else {
        $saved = true;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Contact Status</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">

</head>
<body class="bg-light d-flex flex-column min-vh-100">
    <main class="container py-5 flex-grow-1 d-flex align-items-center">
        <div class="row justify-content-center w-100">
            <div class="col-12 col-md-8 col-lg-6">
                <div class="card border-0 shadow-sm">
                    <div class="card-body p-4 p-md-5 text-center">
                        <?php if ($saved): ?>
                            <h1 class="h4 fw-bold text-success mb-2">Message Sent</h1>
                            <p class="text-muted mb-4">Your message has been recorded in PickleStrike.</p>
                            <a href="home.html" class="btn btn-dark">Back to Home</a>
                        <?php else: ?>
                            <h1 class="h4 fw-bold text-danger mb-3">Unable to Send Message</h1>
                            <ul class="text-start mb-4">
                                <?php foreach ($errors as $err): ?>
                                    <li><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <a href="home.html#contact" class="btn btn-dark">Back to Contact Form</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
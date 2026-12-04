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

$defaultSlotsText = "8:00 AM – 9:00 AM, 9:00 AM – 10:00 AM, 1:00 PM – 2:00 PM, 2:00 PM – 3:00 PM, 4:00 PM – 5:00 PM";

$postedUserId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
$managerName  = trim($_POST['fullname'] ?? '') !== '' ? trim($_POST['fullname']) : 'Venue Manager';
$managerEmail = trim($_POST['email'] ?? '');

$activeManagerId = $postedUserId;
if ($activeManagerId <= 0 && $managerEmail !== '') {
    $manager_email_query = sqlsrv_query($conn, "SELECT TOP 1 user_id, full_name, email FROM dbo.USERS WHERE email = ? AND role = 'venue_owner'", [$managerEmail]);
    $mEmailRow = ($manager_email_query !== false) ? sqlsrv_fetch_array($manager_email_query, SQLSRV_FETCH_ASSOC) : null;
    if (is_array($mEmailRow)) {
        $activeManagerId = (int) ($mEmailRow['user_id'] ?? 0);
        if (trim($_POST['fullname'] ?? '') === '' && !empty($mEmailRow['full_name'])) {
            $managerName = (string) $mEmailRow['full_name'];
        }
    }
}
if ($activeManagerId <= 0) {
    $manager_query = sqlsrv_query($conn, "SELECT TOP 1 user_id, full_name, email FROM dbo.USERS WHERE role = 'venue_owner' ORDER BY user_id ASC");
    $mRow  = ($manager_query !== false) ? sqlsrv_fetch_array($manager_query, SQLSRV_FETCH_ASSOC) : null;
    if (is_array($mRow)) {
        $activeManagerId = (int) ($mRow['user_id'] ?? 0);
        if (trim($_POST['fullname'] ?? '') === '' && !empty($mRow['full_name'])) {
            $managerName = (string) $mRow['full_name'];
        }
        if ($managerEmail === '' && !empty($mRow['email'])) {
            $managerEmail = (string) $mRow['email'];
        }
    }
}

// Load courts belonging only to the active manager
$courts = [];
if ($activeManagerId > 0) {
    $courts_query = sqlsrv_query(
        $conn,
        "SELECT court_id, manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status, available_slots
         FROM dbo.COURTS
         WHERE manager_id = ?
         ORDER BY court_id ASC",
        [$activeManagerId]
    );
    if ($courts_query === false) {
        $courts_query = sqlsrv_query(
            $conn,
            "SELECT court_id, manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status
             FROM dbo.COURTS
             WHERE manager_id = ?
             ORDER BY court_id ASC",
            [$activeManagerId]
        );
    }
    if ($courts_query !== false) {
        while ($row = sqlsrv_fetch_array($courts_query, SQLSRV_FETCH_ASSOC)) {
            if (!is_array($row)) { continue; }
            $rawAvailSlots = trim((string) ($row['available_slots'] ?? ''));
            $slotCleanList = [];
            if ($rawAvailSlots !== '') {
                foreach (explode(',', $rawAvailSlots) as $slotPiece) {
                    $slotTrimmed = trim($slotPiece);
                    if ($slotTrimmed !== '') {
                        $slotCleanList[] = $slotTrimmed;
                    }
                }
            }
            $formattedSlots = !empty($slotCleanList) ? implode(', ', $slotCleanList) : $defaultSlotsText;

            $courts[] = [
                'court_id'        => (int) ($row['court_id'] ?? 0),
                'manager_id'      => (int) ($row['manager_id'] ?? 0),
                'court_name'      => (string) ($row['court_name'] ?? 'PickleSTRIKE court'),
                'venue_location'  => (string) ($row['venue_location'] ?? 'PickleSTRIKE court'),
                'surface_type'    => (string) ($row['surface_type'] ?? 'Indoor Hardcourt'),
                'court_rate'      => (float) ($row['court_rate'] ?? 0),
                'max_slots'       => max(1, min(4, (int) ($row['max_slots'] ?? 4))),
                'status'          => (string) ($row['status'] ?? 'Available'),
                'available_slots' => $formattedSlots
            ];
        }
    }
}

// Courts belonging to the active manager (no fallback to other managers' courts)
$managerCourts = $courts;

// Build selectable time windows from the manager's courts' available_slots
$blockableWindows = ['All Day'];
foreach ($managerCourts as $mc) {
    foreach (explode(',', (string) ($mc['available_slots'] ?? '')) as $slotItem) {
        $slotTrim = trim($slotItem);
        if ($slotTrim !== '' && !in_array($slotTrim, $blockableWindows, true)) {
            $blockableWindows[] = $slotTrim;
        }
    }
}

$feedbackMsg  = '';
$feedbackType = 'success';

// $_POST actions for Courts, Blackouts, and Open Play Sessions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mgr_action'])) {
    $action = trim((string) $_POST['mgr_action']);

    if ($activeManagerId <= 0) {
        $feedbackMsg  = 'Valid venue manager account ID is required.';
        $feedbackType = 'warning';
    }
    // Create Court
    elseif ($action === 'create_court') {
        $courtName = trim($_POST['court_name'] ?? '');
        $location  = trim($_POST['venue_location'] ?? '');
        $surface   = trim($_POST['surface_type'] ?? 'Indoor Hardcourt');
        $rate      = isset($_POST['court_rate']) ? (float) $_POST['court_rate'] : 0;
        $maxSlots  = isset($_POST['max_slots']) ? (int) $_POST['max_slots'] : 4;
        $status    = trim($_POST['status'] ?? 'Available');

        $rawSlotsInput = trim((string) ($_POST['available_slots'] ?? $defaultSlotsText));
        $slotPartsList = [];
        if ($rawSlotsInput !== '') {
            foreach (explode(',', $rawSlotsInput) as $slotPiece) {
                $slotTrimmed = trim($slotPiece);
                if ($slotTrimmed !== '') {
                    $slotPartsList[] = $slotTrimmed;
                }
            }
        }
        $availableSlots = !empty($slotPartsList) ? implode(', ', $slotPartsList) : $defaultSlotsText;

        if ($maxSlots < 1) { $maxSlots = 1; }
        if ($maxSlots > 4) { $maxSlots = 4; }
        if (!in_array($status, ['Available', 'Maintenance'], true)) {
            $status = 'Available';
        }

        $imgPathToSave = null;
        $fileInfo = $_FILES['court_image'] ?? null;
        $allowedExtMap = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png'];

        if ($fileInfo !== null && isset($fileInfo['error']) && (int) $fileInfo['error'] !== UPLOAD_ERR_NO_FILE) {
            if ((int) $fileInfo['error'] !== UPLOAD_ERR_OK) {
                $feedbackMsg  = 'Error uploading court image.';
                $feedbackType = 'danger';
            } else {
                $ext = strtolower(pathinfo((string) ($fileInfo['name'] ?? ''), PATHINFO_EXTENSION));
                $imgSize = @getimagesize((string) ($fileInfo['tmp_name'] ?? ''));
                $mimeType = is_array($imgSize) ? ($imgSize['mime'] ?? '') : '';

                if (!isset($allowedExtMap[$ext]) || !in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
                    $feedbackMsg  = 'Only JPG or PNG files are accepted for court images.';
                    $feedbackType = 'danger';
                } else {
                    $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                        $feedbackMsg  = 'Could not create uploads folder.';
                        $feedbackType = 'danger';
                    } else {
                        $fname = 'court_' . $activeManagerId . '_' . time() . '.' . $allowedExtMap[$ext];
                        if (move_uploaded_file((string) $fileInfo['tmp_name'], $uploadDir . DIRECTORY_SEPARATOR . $fname)) {
                            $imgPathToSave = 'uploads/' . $fname;
                        } else {
                            $feedbackMsg  = 'Failed to save court image.';
                            $feedbackType = 'danger';
                        }
                    }
                }
            }
        }

        if ($feedbackMsg === '') {
            if ($courtName === '' || $location === '' || $rate < 50) {
                $feedbackMsg  = 'Please enter court name, venue location, and a rate of at least ₱50.';
                $feedbackType = 'warning';
            } else {
                $insSql = "INSERT INTO dbo.COURTS (manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status, court_image_path, available_slots)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $insert_court_query = sqlsrv_query($conn, $insSql, [$activeManagerId, $courtName, $location, $surface, $rate, $maxSlots, $status, $imgPathToSave, $availableSlots]);
                if ($insert_court_query === false) {
                    $insSqlNoSlots = "INSERT INTO dbo.COURTS (manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status, court_image_path)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                    $insert_court_query = sqlsrv_query($conn, $insSqlNoSlots, [$activeManagerId, $courtName, $location, $surface, $rate, $maxSlots, $status, $imgPathToSave]);
                }
                if ($insert_court_query === false) {
                    $insSqlFallback = "INSERT INTO dbo.COURTS (manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status)
                                       VALUES (?, ?, ?, ?, ?, ?, ?)";
                    $insert_court_query = sqlsrv_query($conn, $insSqlFallback, [$activeManagerId, $courtName, $location, $surface, $rate, $maxSlots, $status]);
                }

                if ($insert_court_query === false) {
                    $feedbackMsg  = 'Could not create court: ' . print_r(sqlsrv_errors(), true);
                    $feedbackType = 'danger';
                } else {
                    $feedbackMsg  = 'New court listing added.';
                    $feedbackType = 'success';
                }
            }
        }
    } elseif ($action === 'edit_court') {
        $courtId   = isset($_POST['court_id']) ? (int) $_POST['court_id'] : 0;
        $courtName = trim($_POST['court_name'] ?? '');
        $location  = trim($_POST['venue_location'] ?? '');
        $surface   = trim($_POST['surface_type'] ?? 'Indoor Hardcourt');
        $rate      = isset($_POST['court_rate']) ? (float) $_POST['court_rate'] : 0;
        $maxSlots  = isset($_POST['max_slots']) ? (int) $_POST['max_slots'] : 4;
        $status    = trim($_POST['status'] ?? 'Available');

        $rawSlotsInput = trim((string) ($_POST['available_slots'] ?? $defaultSlotsText));
        $slotPartsList = [];
        if ($rawSlotsInput !== '') {
            foreach (explode(',', $rawSlotsInput) as $slotPiece) {
                $slotTrimmed = trim($slotPiece);
                if ($slotTrimmed !== '') {
                    $slotPartsList[] = $slotTrimmed;
                }
            }
        }
        $availableSlots = !empty($slotPartsList) ? implode(', ', $slotPartsList) : $defaultSlotsText;

        if ($maxSlots < 1) { $maxSlots = 1; }
        if ($maxSlots > 4) { $maxSlots = 4; }
        if (!in_array($status, ['Available', 'Maintenance'], true)) {
            $status = 'Available';
        }

        $newImgPath = null;
        $hasNewImg  = false;
        $fileInfo   = $_FILES['court_image'] ?? null;
        $allowedExtMap = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png'];

        if ($fileInfo !== null && isset($fileInfo['error']) && (int) $fileInfo['error'] !== UPLOAD_ERR_NO_FILE) {
            if ((int) $fileInfo['error'] !== UPLOAD_ERR_OK) {
                $feedbackMsg  = 'Error uploading court image.';
                $feedbackType = 'danger';
            } else {
                $ext = strtolower(pathinfo((string) ($fileInfo['name'] ?? ''), PATHINFO_EXTENSION));
                $imgSize = @getimagesize((string) ($fileInfo['tmp_name'] ?? ''));
                $mimeType = is_array($imgSize) ? ($imgSize['mime'] ?? '') : '';

                if (!isset($allowedExtMap[$ext]) || !in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
                    $feedbackMsg  = 'Only JPG or PNG files are accepted for court images.';
                    $feedbackType = 'danger';
                } else {
                    $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                        $feedbackMsg  = 'Could not create uploads folder.';
                        $feedbackType = 'danger';
                    } else {
                        $fname = 'court_' . $activeManagerId . '_' . $courtId . '_' . time() . '.' . $allowedExtMap[$ext];
                        if (move_uploaded_file((string) $fileInfo['tmp_name'], $uploadDir . DIRECTORY_SEPARATOR . $fname)) {
                            $newImgPath = 'uploads/' . $fname;
                            $hasNewImg  = true;
                        } else {
                            $feedbackMsg  = 'Failed to save court image.';
                            $feedbackType = 'danger';
                        }
                    }
                }
            }
        }

        if ($feedbackMsg === '') {
            if ($courtId <= 0 || $courtName === '' || $location === '' || $rate < 50) {
                $feedbackMsg  = 'Please enter a valid court name, venue location, and rate of at least ₱50.';
                $feedbackType = 'warning';
            } else {
                if ($hasNewImg) {
                    $update_court_query = sqlsrv_query(
                        $conn,
                        "UPDATE dbo.COURTS
                         SET court_name = ?, venue_location = ?, surface_type = ?, court_rate = ?, max_slots = ?, status = ?, court_image_path = ?, available_slots = ?
                         WHERE court_id = ? AND manager_id = ?",
                        [$courtName, $location, $surface, $rate, $maxSlots, $status, $newImgPath, $availableSlots, $courtId, $activeManagerId]
                    );
                    if ($update_court_query === false) {
                        $update_court_query = sqlsrv_query(
                            $conn,
                            "UPDATE dbo.COURTS
                             SET court_name = ?, venue_location = ?, surface_type = ?, court_rate = ?, max_slots = ?, status = ?, court_image_path = ?
                             WHERE court_id = ? AND manager_id = ?",
                            [$courtName, $location, $surface, $rate, $maxSlots, $status, $newImgPath, $courtId, $activeManagerId]
                        );
                    }
                } else {
                    $update_court_query = sqlsrv_query(
                        $conn,
                        "UPDATE dbo.COURTS
                         SET court_name = ?, venue_location = ?, surface_type = ?, court_rate = ?, max_slots = ?, status = ?, available_slots = ?
                         WHERE court_id = ? AND manager_id = ?",
                        [$courtName, $location, $surface, $rate, $maxSlots, $status, $availableSlots, $courtId, $activeManagerId]
                    );
                    if ($update_court_query === false) {
                        $update_court_query = sqlsrv_query(
                            $conn,
                            "UPDATE dbo.COURTS
                             SET court_name = ?, venue_location = ?, surface_type = ?, court_rate = ?, max_slots = ?, status = ?
                             WHERE court_id = ? AND manager_id = ?",
                            [$courtName, $location, $surface, $rate, $maxSlots, $status, $courtId, $activeManagerId]
                        );
                    }
                }

                if ($update_court_query === false) {
                    $feedbackMsg  = 'Could not update court: ' . print_r(sqlsrv_errors(), true);
                    $feedbackType = 'danger';
                } else {
                    $feedbackMsg  = 'Court details updated.';
                    $feedbackType = 'success';
                }
            }
        }
    } elseif ($action === 'toggle_court_status') {
        $courtId   = isset($_POST['court_id']) ? (int) $_POST['court_id'] : 0;
        $newStatus = trim($_POST['new_status'] ?? 'Available');
        if ($courtId > 0 && in_array($newStatus, ['Available', 'Maintenance'], true)) {
            $toggle_court_query = sqlsrv_query(
                $conn,
                "UPDATE dbo.COURTS SET status = ? WHERE court_id = ? AND manager_id = ?",
                [$newStatus, $courtId, $activeManagerId]
            );
            if ($toggle_court_query !== false) {
                $feedbackMsg  = 'Court status updated to ' . $newStatus . '.';
                $feedbackType = 'info';
            }
        }
    } elseif ($action === 'delete_court') {
        $courtId = isset($_POST['court_id']) ? (int) $_POST['court_id'] : 0;
        if ($courtId > 0) {
            $owned_court_query = sqlsrv_query(
                $conn,
                "SELECT court_id FROM dbo.COURTS WHERE court_id = ? AND manager_id = ?",
                [$courtId, $activeManagerId]
            );
            $ownedRow = ($owned_court_query !== false) ? sqlsrv_fetch_array($owned_court_query, SQLSRV_FETCH_ASSOC) : null;

            if (!is_array($ownedRow)) {
                $feedbackMsg  = 'You can only delete courts that you own.';
                $feedbackType = 'warning';
            } else {
                $delete_bookings_query = sqlsrv_query($conn, "DELETE FROM dbo.COURT_BOOKINGS WHERE court_id = ?", [$courtId]);
                $delete_blockouts_query = sqlsrv_query($conn, "DELETE FROM dbo.COURT_BLOCKOUTS WHERE court_id = ?", [$courtId]);
                $clear_openplay_court_query = sqlsrv_query($conn, "UPDATE dbo.OPEN_PLAY_SESSIONS SET court_id = NULL WHERE court_id = ?", [$courtId]);
                $delete_court_query = sqlsrv_query(
                    $conn,
                    "DELETE FROM dbo.COURTS WHERE court_id = ? AND manager_id = ?",
                    [$courtId, $activeManagerId]
                );
                if ($delete_court_query === false) {
                    $feedbackMsg  = 'Could not delete court: ' . print_r(sqlsrv_errors(), true);
                    $feedbackType = 'danger';
                } else {
                    $feedbackMsg  = 'Court removed.';
                    $feedbackType = 'info';
                }
            }
        }
    }
    // Block Windows
    elseif ($action === 'add_blockout') {
        $courtIdRaw = trim($_POST['block_court_id'] ?? '');
        $courtId    = ($courtIdRaw === '' || $courtIdRaw === 'all') ? null : (int) $courtIdRaw;
        $blockDate  = trim($_POST['block_date'] ?? '');
        $timeWindow = trim($_POST['time_window'] ?? '');
        $reason     = trim($_POST['reason'] ?? '');

        $validBlockCourt = true;
        if ($courtId !== null) {
            $check_block_court_query = sqlsrv_query(
                $conn,
                "SELECT court_id FROM dbo.COURTS WHERE court_id = ? AND manager_id = ?",
                [$courtId, $activeManagerId]
            );
            $blockCourtRow = ($check_block_court_query !== false) ? sqlsrv_fetch_array($check_block_court_query, SQLSRV_FETCH_ASSOC) : null;
            if (!is_array($blockCourtRow)) {
                $validBlockCourt = false;
            }
        }

        if (!$validBlockCourt) {
            $feedbackMsg  = 'You can only block hours on courts that you own.';
            $feedbackType = 'warning';
        } elseif ($blockDate === '' || $timeWindow === '' || $reason === '') {
            $feedbackMsg  = 'Please fill in block date, time window, and reason.';
            $feedbackType = 'warning';
        } elseif (!in_array($timeWindow, $blockableWindows, true)) {
            $feedbackMsg  = 'Please choose a valid time window from the court’s available hours.';
            $feedbackType = 'warning';
        } else {
            $insert_blockout_query = sqlsrv_query(
                $conn,
                "INSERT INTO dbo.COURT_BLOCKOUTS (court_id, created_by, block_date, time_window, reason) VALUES (?, ?, ?, ?, ?)",
                [$courtId, $activeManagerId, $blockDate, $timeWindow, $reason]
            );
            if ($insert_blockout_query === false) {
                $feedbackMsg  = 'Could not add blockout: ' . print_r(sqlsrv_errors(), true);
                $feedbackType = 'danger';
            } else {
                $feedbackMsg  = 'Unavailable hours blocked.';
                $feedbackType = 'success';
            }
        }
    } elseif ($action === 'delete_blockout') {
        $blockId = isset($_POST['block_id']) ? (int) $_POST['block_id'] : 0;
        if ($blockId > 0) {
            $delete_blockout_query = sqlsrv_query(
                $conn,
                "DELETE FROM dbo.COURT_BLOCKOUTS WHERE block_id = ? AND created_by = ?",
                [$blockId, $activeManagerId]
            );
            $feedbackMsg  = 'Blockout removed.';
            $feedbackType = 'info';
        }
    }
    // Create Open Plays
    elseif ($action === 'create_openplay') {
        $title       = trim($_POST['title'] ?? '');
        $courtIdRaw  = trim($_POST['court_id'] ?? '');
        $courtId     = ($courtIdRaw !== '' && (int) $courtIdRaw > 0) ? (int) $courtIdRaw : null;
        $sessionDate = trim($_POST['session_date'] ?? '');
        $timeSlot    = trim($_POST['time_slot'] ?? '');
        $venueLabel  = trim($_POST['venue_court_label'] ?? '');
        $totalSlots  = isset($_POST['total_slots']) ? (int) $_POST['total_slots'] : 4;
        if ($totalSlots < 1) { $totalSlots = 1; }
        if ($totalSlots > 4) { $totalSlots = 4; }

        if ($courtId !== null) {
            $check_op_court_query = sqlsrv_query(
                $conn,
                "SELECT court_id FROM dbo.COURTS WHERE court_id = ? AND manager_id = ?",
                [$courtId, $activeManagerId]
            );
            $opCourtRow = ($check_op_court_query !== false) ? sqlsrv_fetch_array($check_op_court_query, SQLSRV_FETCH_ASSOC) : null;
            if (!is_array($opCourtRow)) {
                $courtId = null;
            }
        }

        if ($title === '' || $sessionDate === '' || $timeSlot === '' || $venueLabel === '') {
            $feedbackMsg  = 'Please fill in session title, date, time slot, and venue/court label.';
            $feedbackType = 'warning';
        } else {
            $insert_openplay_query = sqlsrv_query(
                $conn,
                "INSERT INTO dbo.OPEN_PLAY_SESSIONS (manager_id, court_id, title, session_date, time_slot, venue_court_label, total_slots, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Open')",
                [$activeManagerId, $courtId, $title, $sessionDate, $timeSlot, $venueLabel, $totalSlots]
            );
            if ($insert_openplay_query === false) {
                $feedbackMsg  = 'Could not create open play session: ' . print_r(sqlsrv_errors(), true);
                $feedbackType = 'danger';
            } else {
                $feedbackMsg  = 'Open play session created.';
                $feedbackType = 'success';
            }
        }
    } elseif ($action === 'edit_openplay') {
        $sessionId   = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;
        $title       = trim($_POST['title'] ?? '');
        $sessionDate = trim($_POST['session_date'] ?? '');
        $timeSlot    = trim($_POST['time_slot'] ?? '');
        $venueLabel  = trim($_POST['venue_court_label'] ?? '');
        $totalSlots  = isset($_POST['total_slots']) ? (int) $_POST['total_slots'] : 4;
        if ($totalSlots < 1) { $totalSlots = 1; }
        if ($totalSlots > 4) { $totalSlots = 4; }

        if ($sessionId > 0 && $title !== '' && $sessionDate !== '' && $timeSlot !== '' && $venueLabel !== '') {
            $used_slots_query = sqlsrv_query(
                $conn,
                "SELECT COALESCE(SUM(slots_reserved), 0) AS used_slots
                 FROM dbo.OPEN_PLAY_REGISTRATIONS
                 WHERE session_id = ? AND status = 'Joined'",
                [$sessionId]
            );
            $cntRow = ($used_slots_query !== false) ? sqlsrv_fetch_array($used_slots_query, SQLSRV_FETCH_ASSOC) : null;
            $usedSlots = is_array($cntRow) ? (int) ($cntRow['used_slots'] ?? 0) : 0;
            $newStatus = ($usedSlots >= $totalSlots) ? 'Full' : 'Open';

            $update_openplay_query = sqlsrv_query(
                $conn,
                "UPDATE dbo.OPEN_PLAY_SESSIONS
                 SET title = ?, session_date = ?, time_slot = ?, venue_court_label = ?, total_slots = ?, status = ?
                 WHERE session_id = ? AND manager_id = ?",
                [$title, $sessionDate, $timeSlot, $venueLabel, $totalSlots, $newStatus, $sessionId, $activeManagerId]
            );
            if ($update_openplay_query !== false) {
                $feedbackMsg  = 'Open play session updated.';
                $feedbackType = 'success';
            } else {
                $feedbackMsg  = 'Could not update open play session: ' . print_r(sqlsrv_errors(), true);
                $feedbackType = 'danger';
            }
        }
    } elseif ($action === 'delete_openplay') {
        $sessionId = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;
        if ($sessionId > 0) {
            $owned_op_query = sqlsrv_query(
                $conn,
                "SELECT session_id FROM dbo.OPEN_PLAY_SESSIONS WHERE session_id = ? AND manager_id = ?",
                [$sessionId, $activeManagerId]
            );
            $ownedOpRow = ($owned_op_query !== false) ? sqlsrv_fetch_array($owned_op_query, SQLSRV_FETCH_ASSOC) : null;

            if (is_array($ownedOpRow)) {
                $delete_regs_query = sqlsrv_query($conn, "DELETE FROM dbo.OPEN_PLAY_REGISTRATIONS WHERE session_id = ?", [$sessionId]);
                $delete_openplay_query = sqlsrv_query(
                    $conn,
                    "DELETE FROM dbo.OPEN_PLAY_SESSIONS WHERE session_id = ? AND manager_id = ?",
                    [$sessionId, $activeManagerId]
                );
                if ($delete_openplay_query !== false) {
                    $feedbackMsg  = 'Open play session deleted.';
                    $feedbackType = 'info';
                }
            }
        }
    }
}

// Refresh active manager's courts after any $_POST action
$courts = [];
if ($activeManagerId > 0) {
    $courts_refresh_query = sqlsrv_query(
        $conn,
        "SELECT court_id, manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status, available_slots
         FROM dbo.COURTS
         WHERE manager_id = ?
         ORDER BY court_id ASC",
        [$activeManagerId]
    );
    if ($courts_refresh_query === false) {
        $courts_refresh_query = sqlsrv_query(
            $conn,
            "SELECT court_id, manager_id, court_name, venue_location, surface_type, court_rate, max_slots, status
             FROM dbo.COURTS
             WHERE manager_id = ?
             ORDER BY court_id ASC",
            [$activeManagerId]
        );
    }
    if ($courts_refresh_query !== false) {
        while ($row = sqlsrv_fetch_array($courts_refresh_query, SQLSRV_FETCH_ASSOC)) {
            if (!is_array($row)) { continue; }
            $rawAvailSlots = trim((string) ($row['available_slots'] ?? ''));
            $slotCleanList = [];
            if ($rawAvailSlots !== '') {
                foreach (explode(',', $rawAvailSlots) as $slotPiece) {
                    $slotTrimmed = trim($slotPiece);
                    if ($slotTrimmed !== '') {
                        $slotCleanList[] = $slotTrimmed;
                    }
                }
            }
            $formattedSlots = !empty($slotCleanList) ? implode(', ', $slotCleanList) : $defaultSlotsText;

            $courts[] = [
                'court_id'        => (int) ($row['court_id'] ?? 0),
                'manager_id'      => (int) ($row['manager_id'] ?? 0),
                'court_name'      => (string) ($row['court_name'] ?? 'PickleSTRIKE court'),
                'venue_location'  => (string) ($row['venue_location'] ?? 'PickleSTRIKE court'),
                'surface_type'    => (string) ($row['surface_type'] ?? 'Indoor Hardcourt'),
                'court_rate'      => (float) ($row['court_rate'] ?? 0),
                'max_slots'       => max(1, min(4, (int) ($row['max_slots'] ?? 4))),
                'status'          => (string) ($row['status'] ?? 'Available'),
                'available_slots' => $formattedSlots
            ];
        }
    }
}

$managerCourts = $courts;

$blockableWindows = ['All Day'];
foreach ($managerCourts as $mc) {
    foreach (explode(',', (string) ($mc['available_slots'] ?? '')) as $slotItem) {
        $slotTrim = trim($slotItem);
        if ($slotTrim !== '' && !in_array($slotTrim, $blockableWindows, true)) {
            $blockableWindows[] = $slotTrim;
        }
    }
}

// Load court bookings grouped by court_id for the active manager's courts
$bookingsByCourt = [];
if ($activeManagerId > 0) {
    $bSql = "SELECT b.booking_id, b.court_id, b.booking_date, b.time_slot, b.slots_booked, b.booking_purpose, b.amount, b.status,
                    u.full_name AS player_name
             FROM dbo.COURT_BOOKINGS b
             INNER JOIN dbo.COURTS c ON b.court_id = c.court_id
             INNER JOIN dbo.USERS u ON b.player_id = u.user_id
             WHERE c.manager_id = ? AND b.status <> 'Cancelled'
             ORDER BY b.booking_date ASC, b.booking_id ASC";
    $bookings_query = sqlsrv_query($conn, $bSql, [$activeManagerId]);
    if ($bookings_query !== false) {
        while ($row = sqlsrv_fetch_array($bookings_query, SQLSRV_FETCH_ASSOC)) {
            if (!is_array($row)) { continue; }
            $cid = (int) ($row['court_id'] ?? 0);
            $bDate = ($row['booking_date'] instanceof DateTimeInterface)
                ? $row['booking_date']->format('M j, Y')
                : (string) ($row['booking_date'] ?? '');

            $rawPurpose = strtolower(trim((string) ($row['booking_purpose'] ?? 'private')));
            $purposeLabel = ($rawPurpose === 'open_play') ? 'Open Play' : 'Private';

            $bookingsByCourt[$cid][] = [
                'player_name'  => (string) ($row['player_name'] ?? 'Player'),
                'booking_date' => $bDate,
                'time_slot'    => (string) ($row['time_slot'] ?? ''),
                'slots_booked' => max(1, min(4, (int) ($row['slots_booked'] ?? 1))),
                'purpose'      => $purposeLabel,
                'total_amount' => (float) ($row['amount'] ?? ($row['total_amount'] ?? 0))
            ];
        }
    }
}

// Load court blockouts belonging to the active manager
$blockouts = [];
if ($activeManagerId > 0) {
    $blkSql = "SELECT bl.block_id, bl.court_id, bl.block_date, bl.time_window, bl.reason, c.court_name
               FROM dbo.COURT_BLOCKOUTS bl
               LEFT JOIN dbo.COURTS c ON bl.court_id = c.court_id
               WHERE bl.created_by = ? OR c.manager_id = ?
               ORDER BY bl.block_date ASC, bl.block_id DESC";
    $blockouts_query = sqlsrv_query($conn, $blkSql, [$activeManagerId, $activeManagerId]);
    if ($blockouts_query !== false) {
        while ($row = sqlsrv_fetch_array($blockouts_query, SQLSRV_FETCH_ASSOC)) {
            if (!is_array($row)) { continue; }
            $blDate = ($row['block_date'] instanceof DateTimeInterface)
                ? $row['block_date']->format('Y-m-d')
                : (string) ($row['block_date'] ?? '');
            $blockouts[] = [
                'block_id'    => (int) ($row['block_id'] ?? 0),
                'court_label' => trim((string) ($row['court_name'] ?? '')) !== '' ? (string) $row['court_name'] : 'All Courts',
                'block_date'  => $blDate,
                'time_window' => (string) ($row['time_window'] ?? ''),
                'reason'      => (string) ($row['reason'] ?? '')
            ];
        }
    }
}

// Load open play sessions belonging to the active manager
$openPlays = [];
if ($activeManagerId > 0) {
    $opSql = "SELECT s.session_id, s.manager_id, s.court_id, s.title, s.session_date, s.time_slot, s.venue_court_label, s.total_slots, s.status,
                     u.full_name AS host_name
              FROM dbo.OPEN_PLAY_SESSIONS s
              LEFT JOIN dbo.USERS u ON s.manager_id = u.user_id
              WHERE s.manager_id = ?
              ORDER BY s.session_date ASC, s.session_id DESC";
    $openplays_query = sqlsrv_query($conn, $opSql, [$activeManagerId]);
    if ($openplays_query !== false) {
        while ($row = sqlsrv_fetch_array($openplays_query, SQLSRV_FETCH_ASSOC)) {
            if (!is_array($row)) { continue; }
            $sid = (int) ($row['session_id'] ?? 0);
            $sDateRaw = ($row['session_date'] instanceof DateTimeInterface)
                ? $row['session_date']->format('Y-m-d')
                : (string) ($row['session_date'] ?? '');

            $totSlots = max(1, min(4, (int) ($row['total_slots'] ?? 4)));
            $joinedList = [];
            $usedSlots = 0;

            $session_players_query = sqlsrv_query(
                $conn,
                "SELECT r.slots_reserved, u.full_name
                 FROM dbo.OPEN_PLAY_REGISTRATIONS r
                 INNER JOIN dbo.USERS u ON r.player_id = u.user_id
                 WHERE r.session_id = ? AND r.status = 'Joined'
                 ORDER BY r.reg_id ASC",
                [$sid]
            );
            if ($session_players_query !== false) {
                while ($rRow = sqlsrv_fetch_array($session_players_query, SQLSRV_FETCH_ASSOC)) {
                    if (!is_array($rRow)) { continue; }
                    $sl = max(1, min(4, (int) ($rRow['slots_reserved'] ?? 1)));
                    $usedSlots += $sl;
                    $joinedList[] = (string) ($rRow['full_name'] ?? 'Player') . ' (' . $sl . ')';
                }
            }

            $availSlots = max(0, $totSlots - $usedSlots);
            $openPlays[] = [
                'session_id'        => $sid,
                'court_id'          => (int) ($row['court_id'] ?? 0),
                'title'             => (string) ($row['title'] ?? 'Open Play'),
                'session_date'      => $sDateRaw,
                'time_slot'         => (string) ($row['time_slot'] ?? ''),
                'venue_court_label' => trim((string) ($row['venue_court_label'] ?? '')) !== '' ? (string) $row['venue_court_label'] : 'PickleSTRIKE court',
                'host_name'         => (string) ($row['host_name'] ?? $managerName),
                'total_slots'       => $totSlots,
                'used_slots'        => $usedSlots,
                'avail_slots'       => $availSlots,
                'joined_players'    => $joinedList,
                'status'            => (string) ($row['status'] ?? 'Open')
            ];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PickleStrike | Manager Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="theme.css">
</head>
<body class="bg-light d-flex flex-column min-vh-100">

    <!-- Top Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top">
        <div class="container">
            <a class="navbar-brand fw-bold" href="home.html">PickleSTRIKE</a>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mgrNav" aria-controls="mgrNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="mgrNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-2">
                    <li class="nav-item">
                        <a class="nav-link" href="home.html">Home</a>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="managerdashboard.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="nav-link active btn btn-link text-decoration-none px-2">Dashboard</button>
                        </form>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="managerprofile.php" class="d-inline">
                            <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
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

        <!-- Header -->
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h3 fw-bold mb-1">Venue Manager Dashboard</h1>
                <p class="text-muted mb-0">Welcome, <strong><?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?></strong> &bull; Manage courts, blackout hours, and open play sessions.</p>
            </div>
        </div>

        <?php if ($feedbackMsg !== ''): ?>
            <div class="alert alert-<?php echo htmlspecialchars($feedbackType, ENT_QUOTES, 'UTF-8'); ?> shadow-sm mb-4" role="alert">
                <?php echo htmlspecialchars($feedbackMsg, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <!-- Create Court -->
        <section class="card border-0 shadow-sm mb-5">
            <div class="card-body p-4">
                <h2 class="h5 fw-bold mb-3">Court Rentals &amp; Bookings</h2>

                <form method="POST" action="managerdashboard.php" enctype="multipart/form-data" class="row g-3 mb-4 pb-4 border-bottom">
                    <input type="hidden" name="mgr_action" value="create_court">
                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-4">
                        <label for="courtName" class="form-label small fw-semibold mb-1">Court Name</label>
                        <input type="text" id="courtName" name="court_name" class="form-control form-control-sm" placeholder="PickleSTRIKE court" required>
                    </div>
                    <div class="col-md-4">
                        <label for="venueLocation" class="form-label small fw-semibold mb-1">Venue / Location</label>
                        <input type="text" id="venueLocation" name="venue_location" class="form-control form-control-sm" placeholder="PickleSTRIKE court" required>
                    </div>
                    <div class="col-md-4">
                        <label for="surfaceType" class="form-label small fw-semibold mb-1">Surface Type</label>
                        <input type="text" id="surfaceType" name="surface_type" class="form-control form-control-sm" value="Indoor Hardcourt">
                    </div>
                    <div class="col-md-3">
                        <label for="courtRate" class="form-label small fw-semibold mb-1">Whole-Court Rate (₱)</label>
                        <input type="number" step="0.01" min="50" id="courtRate" name="court_rate" class="form-control form-control-sm" placeholder="600" required>
                    </div>
                    <div class="col-md-2">
                        <label for="maxSlots" class="form-label small fw-semibold mb-1">Max Slots (1–4)</label>
                        <input type="number" min="1" max="4" id="maxSlots" name="max_slots" class="form-control form-control-sm" value="4" required>
                    </div>
                    <div class="col-md-3">
                        <label for="courtStatus" class="form-label small fw-semibold mb-1">Status</label>
                        <select id="courtStatus" name="status" class="form-select form-select-sm">
                            <option value="Available">Available</option>
                            <option value="Maintenance">Maintenance</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="courtImage" class="form-label small fw-semibold mb-1">Court Photo (JPG/PNG)</label>
                        <input type="file" id="courtImage" name="court_image" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
                    </div>
                    <div class="col-md-10">
                        <label for="availableSlotsInput" class="form-label small fw-semibold mb-1">Available Time Slots for Booking (comma-separated)</label>
                        <input type="text" id="availableSlotsInput" name="available_slots" class="form-control form-control-sm"
                               value="<?php echo htmlspecialchars($defaultSlotsText, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-dark btn-sm w-100">Add Court</button>
                    </div>
                </form>

                <?php if (empty($courts)): ?>
                    <p class="text-muted small mb-0">No courts created yet.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($courts as $c): ?>
                            <?php
                            $cid = (int) $c['court_id'];
                            $cBookings = $bookingsByCourt[$cid] ?? [];
                            $usedBookSlots = 0;
                            foreach ($cBookings as $cb) {
                                $usedBookSlots += (int) $cb['slots_booked'];
                            }
                            $availBookSlots = max(0, (int) $c['max_slots'] - $usedBookSlots);
                            ?>
                            <div class="border rounded p-3 bg-white">
                                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2 mb-2">
                                    <div>
                                        <span class="fw-bold"><?php echo htmlspecialchars((string) $c['court_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="badge <?php echo $c['status'] === 'Available' ? 'bg-success' : 'bg-secondary'; ?> ms-1">
                                            <?php echo htmlspecialchars((string) $c['status'], ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                        <div class="small text-muted">
                                            Venue / Court: <strong><?php echo htmlspecialchars((string) $c['venue_location'], ENT_QUOTES, 'UTF-8'); ?></strong> &bull;
                                            <?php echo htmlspecialchars((string) $c['surface_type'], ENT_QUOTES, 'UTF-8'); ?> &bull;
                                            <strong>₱<?php echo number_format((float) $c['court_rate'], 2); ?></strong> / court &bull;
                                            Slots: <strong><?php echo (int) $availBookSlots; ?> available</strong> / <?php echo (int) $c['max_slots']; ?> max
                                        </div>
                                        <div class="small text-muted mt-1">
                                            Booking Times: <strong><?php echo htmlspecialchars((string) $c['available_slots'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <form method="POST" action="managerdashboard.php" class="d-inline">
                                            <input type="hidden" name="mgr_action" value="toggle_court_status">
                                            <input type="hidden" name="court_id" value="<?php echo $cid; ?>">
                                            <input type="hidden" name="new_status" value="<?php echo $c['status'] === 'Available' ? 'Maintenance' : 'Available'; ?>">
                                            <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                            <button type="submit" class="btn btn-outline-secondary btn-sm">
                                                Set <?php echo $c['status'] === 'Available' ? 'Maintenance' : 'Available'; ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="managerdashboard.php" class="d-inline">
                                            <input type="hidden" name="mgr_action" value="delete_court">
                                            <input type="hidden" name="court_id" value="<?php echo $cid; ?>">
                                            <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                            <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </div>

                                <div class="small bg-light rounded p-2">
                                    <strong class="d-block mb-1">Players Who Booked:</strong>
                                    <?php if (empty($cBookings)): ?>
                                        <span class="text-muted">No active bookings for this court yet.</span>
                                    <?php else: ?>
                                        <ul class="mb-0 ps-3">
                                            <?php foreach ($cBookings as $cb): ?>
                                                <li>
                                                    <strong><?php echo htmlspecialchars((string) $cb['player_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                    &mdash; <?php echo htmlspecialchars((string) $cb['booking_date'], ENT_QUOTES, 'UTF-8'); ?>
                                                    (<?php echo htmlspecialchars((string) $cb['time_slot'], ENT_QUOTES, 'UTF-8'); ?>) &bull;
                                                    <span class="badge <?php echo ((string) $cb['purpose'] === 'Open Play') ? 'bg-success' : 'bg-dark'; ?>">
                                                        <?php echo htmlspecialchars((string) $cb['purpose'], ENT_QUOTES, 'UTF-8'); ?>
                                                    </span>
                                                    &bull; ₱<?php echo number_format((float) $cb['total_amount'], 2); ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </div>

                                <!-- Inline Edit Court Form -->
                                <form method="POST" action="managerdashboard.php" enctype="multipart/form-data" class="row g-2 pt-2 mt-2 border-top align-items-end">
                                    <input type="hidden" name="mgr_action" value="edit_court">
                                    <input type="hidden" name="court_id" value="<?php echo $cid; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">

                                    <div class="col-md-3">
                                        <label class="form-label small mb-0">Court Name</label>
                                        <input type="text" name="court_name" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $c['court_name'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small mb-0">Venue / Location</label>
                                        <input type="text" name="venue_location" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $c['venue_location'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-0">Surface</label>
                                        <input type="text" name="surface_type" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $c['surface_type'], ENT_QUOTES, 'UTF-8'); ?>">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-0">Rate (₱)</label>
                                        <input type="number" step="0.01" min="50" name="court_rate" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $c['court_rate'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label small mb-0">Slots</label>
                                        <input type="number" min="1" max="4" name="max_slots" class="form-control form-control-sm" value="<?php echo (int) $c['max_slots']; ?>" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label small mb-0">Status</label>
                                        <select name="status" class="form-select form-select-sm">
                                            <option value="Available" <?php echo $c['status'] === 'Available' ? 'selected' : ''; ?>>Available</option>
                                            <option value="Maintenance" <?php echo $c['status'] === 'Maintenance' ? 'selected' : ''; ?>>Maintenance</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small mb-0">Available Time Slots (comma-separated)</label>
                                        <input type="text" name="available_slots" class="form-control form-control-sm"
                                               value="<?php echo htmlspecialchars((string) $c['available_slots'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small mb-0">Replace Photo (JPG/PNG, Optional)</label>
                                        <input type="file" name="court_image" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn btn-outline-dark btn-sm w-100">Update Court</button>
                                    </div>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Create Open Plays -->
        <section class="card border-0 shadow-sm mb-5">
            <div class="card-body p-4">
                <h2 class="h5 fw-bold mb-3">Open Play Sessions</h2>

                <form method="POST" action="managerdashboard.php" class="row g-3 mb-4 pb-4 border-bottom">
                    <input type="hidden" name="mgr_action" value="create_openplay">
                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-4">
                        <label for="opTitle" class="form-label small fw-semibold mb-1">Session Title</label>
                        <input type="text" id="opTitle" name="title" class="form-control form-control-sm" placeholder="Evening Doubles Rally" required>
                    </div>
                    <div class="col-md-4">
                        <label for="opVenue" class="form-label small fw-semibold mb-1">Venue / Court</label>
                        <input type="text" id="opVenue" name="venue_court_label" class="form-control form-control-sm" value="PickleSTRIKE court" required>
                    </div>
                    <div class="col-md-2">
                        <label for="opDate" class="form-label small fw-semibold mb-1">Date</label>
                        <input type="date" id="opDate" name="session_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="col-md-2">
                        <label for="opSlots" class="form-label small fw-semibold mb-1">Slots (1–4)</label>
                        <input type="number" min="1" max="4" id="opSlots" name="total_slots" class="form-control form-control-sm" value="4" required>
                    </div>
                    <div class="col-md-4">
                        <label for="opTime" class="form-label small fw-semibold mb-1">Time Slot</label>
                        <input type="text" id="opTime" name="time_slot" class="form-control form-control-sm" placeholder="4:00 PM – 6:00 PM" required>
                    </div>
                    <div class="col-md-4">
                        <label for="opCourt" class="form-label small fw-semibold mb-1">Linked Court (Optional)</label>
                        <select id="opCourt" name="court_id" class="form-select form-select-sm">
                            <option value="">None / General</option>
                            <?php foreach ($courts as $c): ?>
                                <option value="<?php echo (int) $c['court_id']; ?>"><?php echo htmlspecialchars((string) $c['court_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button type="submit" class="btn btn-success btn-sm w-100">Create Open Play</button>
                    </div>
                </form>

                <?php if (empty($openPlays)): ?>
                    <p class="text-muted small mb-0">No open play sessions created yet.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($openPlays as $op): ?>
                            <div class="border rounded p-3 bg-white">
                                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2 mb-2">
                                    <div>
                                        <span class="fw-bold"><?php echo htmlspecialchars((string) $op['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="badge <?php echo ((int) $op['avail_slots'] > 0) ? 'bg-success' : 'bg-secondary'; ?> ms-1">
                                            <?php echo (int) $op['avail_slots']; ?> / <?php echo (int) $op['total_slots']; ?> slots available
                                        </span>
                                        <div class="small text-muted">
                                            Venue / Court: <strong><?php echo htmlspecialchars((string) $op['venue_court_label'], ENT_QUOTES, 'UTF-8'); ?></strong> &bull;
                                            <?php echo htmlspecialchars((string) $op['session_date'], ENT_QUOTES, 'UTF-8'); ?> &bull;
                                            <?php echo htmlspecialchars((string) $op['time_slot'], ENT_QUOTES, 'UTF-8'); ?> &bull;
                                            Host: <?php echo htmlspecialchars((string) $op['host_name'], ENT_QUOTES, 'UTF-8'); ?>
                                        </div>
                                        <div class="small text-muted mt-1">
                                            Joined Players:
                                            <?php if (empty($op['joined_players'])): ?>
                                                <span>None yet</span>
                                            <?php else: ?>
                                                <strong class="text-dark"><?php echo htmlspecialchars(implode(', ', $op['joined_players']), ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <form method="POST" action="managerdashboard.php" class="d-inline">
                                        <input type="hidden" name="mgr_action" value="delete_openplay">
                                        <input type="hidden" name="session_id" value="<?php echo (int) $op['session_id']; ?>">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                        <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                    </form>
                                </div>

                                <!-- Inline Edit Form -->
                                <form method="POST" action="managerdashboard.php" class="row g-2 pt-2 border-top align-items-end">
                                    <input type="hidden" name="mgr_action" value="edit_openplay">
                                    <input type="hidden" name="session_id" value="<?php echo (int) $op['session_id']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">

                                    <div class="col-md-3">
                                        <label class="form-label small mb-0">Title</label>
                                        <input type="text" name="title" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $op['title'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small mb-0">Venue / Court</label>
                                        <input type="text" name="venue_court_label" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $op['venue_court_label'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-0">Date</label>
                                        <input type="date" name="session_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $op['session_date'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-0">Time Slot</label>
                                        <input type="text" name="time_slot" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string) $op['time_slot'], ENT_QUOTES, 'UTF-8'); ?>" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label small mb-0">Slots</label>
                                        <input type="number" min="1" max="4" name="total_slots" class="form-control form-control-sm" value="<?php echo (int) $op['total_slots']; ?>" required>
                                    </div>
                                    <div class="col-md-1">
                                        <button type="submit" class="btn btn-outline-dark btn-sm w-100">Save</button>
                                    </div>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Block Windows -->
        <section class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <h2 class="h5 fw-bold mb-3">Block Out Unavailable Hours</h2>

                <form method="POST" action="managerdashboard.php" class="row g-3 mb-4 pb-4 border-bottom">
                    <input type="hidden" name="mgr_action" value="add_blockout">
                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="col-md-3">
                        <label for="blockCourt" class="form-label small fw-semibold mb-1">Court</label>
                        <select id="blockCourt" name="block_court_id" class="form-select form-select-sm">
                            <option value="all">All Courts</option>
                            <?php foreach ($managerCourts as $c): ?>
                                <option value="<?php echo (int) $c['court_id']; ?>"><?php echo htmlspecialchars((string) $c['court_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="blockDate" class="form-label small fw-semibold mb-1">Date</label>
                        <input type="date" id="blockDate" name="block_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label for="blockWindow" class="form-label small fw-semibold mb-1">Time Window</label>
                        <select id="blockWindow" name="time_window" class="form-select form-select-sm" required>
                            <?php foreach ($blockableWindows as $winOpt): ?>
                                <option value="<?php echo htmlspecialchars((string) $winOpt, ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo htmlspecialchars((string) $winOpt, ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="blockReason" class="form-label small fw-semibold mb-1">Reason</label>
                        <input type="text" id="blockReason" name="reason" class="form-control form-control-sm" placeholder="Maintenance" required>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-dark btn-sm w-100">Block Hours</button>
                    </div>
                </form>

                <?php if (empty($blockouts)): ?>
                    <p class="text-muted small mb-0">No blackout hours scheduled.</p>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($blockouts as $bl): ?>
                            <li class="list-group-item px-0 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                                <div class="small">
                                    <strong><?php echo htmlspecialchars((string) $bl['court_label'], ENT_QUOTES, 'UTF-8'); ?></strong> &bull;
                                    <?php echo htmlspecialchars((string) $bl['block_date'], ENT_QUOTES, 'UTF-8'); ?> &bull;
                                    <?php echo htmlspecialchars((string) $bl['time_window'], ENT_QUOTES, 'UTF-8'); ?> &mdash;
                                    <?php echo htmlspecialchars((string) $bl['reason'], ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                                <form method="POST" action="managerdashboard.php" class="d-inline">
                                    <input type="hidden" name="mgr_action" value="delete_blockout">
                                    <input type="hidden" name="block_id" value="<?php echo (int) $bl['block_id']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $activeManagerId; ?>">
                                    <input type="hidden" name="fullname" value="<?php echo htmlspecialchars($managerName, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($managerEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Remove</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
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

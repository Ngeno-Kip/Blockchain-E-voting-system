<?php
session_start();

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . (isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '*'));
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Credentials: true');

require_once __DIR__ . '/../config/database.php';
// We are bypassing this external class to use pure Daraja cURL below
// require_once __DIR__ . '/../core/MpesaService.php'; 

// Initialize database connection for all handlers
$db = new Database();
$pdo = $db->connect();
if (!$pdo) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

// Handle CORS preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Validate request method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

try {
    switch ($action) {
        case 'candidate_register':
            handleCandidateRegister();
            break;
        case 'candidate_login':
            handleCandidateLogin();
            break;
        case 'check_candidate_session':
            handleCheckCandidateSession();
            break;
        case 'candidate_logout':
            handleCandidateLogout();
            break;
        case 'initiate_mpesa_payment':
            handleInitiateMpesaPayment();
            break;
        case 'check_payment_status':
            handleCheckPaymentStatus();
            break;
        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
}

// Get JSON input


function getJsonInput() {
    $input = file_get_contents('php://input');
    return json_decode($input, true);
}

function normalizePhoneNumber($phone) {
    $phone = preg_replace('/\D+/', '', (string)$phone);

    if (strpos($phone, '254') === 0) {
        return $phone;
    }

    if (strpos($phone, '0') === 0) {
        return '254' . substr($phone, 1);
    }

    if (strpos($phone, '7') === 0 && strlen($phone) === 9) {
        return '254' . $phone;
    }

    return $phone;
}

function generatePartySymbol($party) {
    $party = trim((string)$party);

    if ($party === '') {
        return 'CAN';
    }

    $parts = preg_split('/\s+/', $party);
    $letters = '';

    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }

        $letters .= strtoupper(substr($part, 0, 1));
        if (strlen($letters) >= 3) {
            break;
        }
    }

    return $letters !== '' ? $letters : strtoupper(substr($party, 0, 3));
}

function getDefaultElectionId(PDO $pdo) {
    $queries = [
        "SELECT id FROM elections WHERE status = 'active' ORDER BY start_date DESC, start_time DESC, id DESC LIMIT 1",
        "SELECT id FROM elections WHERE status = 'scheduled' ORDER BY start_date ASC, start_time ASC, id ASC LIMIT 1",
        "SELECT id FROM elections ORDER BY id DESC LIMIT 1"
    ];

    foreach ($queries as $sql) {
        $stmt = $pdo->query($sql);
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row && isset($row['id'])) {
            return (int)$row['id'];
        }
    }

    return null;
}

function getOrCreateDefaultPosition(PDO $pdo, $electionId) {
    $stmt = $pdo->prepare("SELECT id FROM positions WHERE election_id = ? ORDER BY display_order ASC, id ASC LIMIT 1");
    $stmt->execute([$electionId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        return (int)$existing['id'];
    }

    $positionCode = 'GEN-' . $electionId;
    $insert = $pdo->prepare("
        INSERT INTO positions (election_id, position_code, title, description, max_selections, min_selections, voting_method, display_order)
        VALUES (?, ?, 'General Candidate', 'Default position created automatically for candidate registrations', 1, 1, 'first_past_post', 1)
    ");
    $insert->execute([$electionId, $positionCode]);

    return (int)$pdo->lastInsertId();
}

function upsertCandidateBallotRecord($registration, PDO $pdo) {
    try {
        if (empty($registration['candidate_id'])) {
            return;
        }

        $candidateCode = $registration['candidate_id'];
        $electionId = getDefaultElectionId($pdo);

        // If no election exists yet, keep registration only.
        if (!$electionId) {
            return;
        }

        $positionId = getOrCreateDefaultPosition($pdo, $electionId);
        $status = (($registration['verification_status'] ?? 'pending') === 'verified') ? 'approved' : 'pending';
        $partySymbol = generatePartySymbol($registration['party'] ?? '');

        $orderStmt = $pdo->prepare("SELECT COALESCE(MAX(display_order), 0) + 1 AS next_order FROM candidates WHERE election_id = ? AND position_id = ?");
        $orderStmt->execute([$electionId, $positionId]);
        $nextOrder = (int)($orderStmt->fetch(PDO::FETCH_ASSOC)['next_order'] ?? 1);

        $existingStmt = $pdo->prepare("SELECT id FROM candidates WHERE election_id = ? AND candidate_code = ? LIMIT 1");
        $existingStmt->execute([$electionId, $candidateCode]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        $approvalNotes = $status === 'approved'
            ? 'Approved by admin'
            : 'Pending admin verification';

        if ($existing) {
            $update = $pdo->prepare("
                UPDATE candidates
                SET position_id = ?, full_name = ?, party = ?, party_symbol = ?, biography = ?, manifesto = ?,
                    email = ?, status = ?, approval_notes = ?, approved_at = CASE WHEN ? = 'approved' THEN COALESCE(approved_at, NOW()) ELSE approved_at END,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $update->execute([
                $positionId,
                $registration['full_name'] ?? '',
                $registration['party'] ?? null,
                $partySymbol,
                $registration['campaign_vision'] ?? null,
                $registration['experience'] ?? null,
                $registration['email'] ?? null,
                $status,
                $approvalNotes,
                $status,
                (int)$existing['id']
            ]);
        } else {
            $insert = $pdo->prepare("
                INSERT INTO candidates (
                    election_id, position_id, candidate_code, full_name, party, party_symbol,
                    biography, manifesto, email, status, approval_notes, display_order, approved_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ? = 'approved' THEN NOW() ELSE NULL END
                )
            ");
            $insert->execute([
                $electionId,
                $positionId,
                $candidateCode,
                $registration['full_name'] ?? '',
                $registration['party'] ?? null,
                $partySymbol,
                $registration['campaign_vision'] ?? null,
                $registration['experience'] ?? null,
                $registration['email'] ?? null,
                $status,
                $approvalNotes,
                $nextOrder,
                $status
            ]);
        }
    } catch (PDOException $e) {
        error_log('Candidate ballot upsert error: ' . $e->getMessage());
    }
}

function validateCandidateRegistrationData($data) {
    $required = ['full_name', 'email', 'password', 'phone', 'date_of_birth', 'party', 'campaign_vision', 'experience'];
    foreach ($required as $field) {
        if (empty($data[$field])) {
            throw new Exception("Missing required field: $field");
        }
    }

    $dob = new DateTime($data['date_of_birth']);
    $today = new DateTime();
    $age = $today->diff($dob)->y;

    if ($age < 21) {
        throw new Exception('You must be at least 21 years old');
    }

    if (empty($data['has_bsc_degree'])) {
        throw new Exception('BSc degree is required');
    }

    if (empty($data['good_conduct'])) {
        throw new Exception('Good conduct confirmation is required');
    }

    $validParties = ['Progress Party', 'Unity Party', 'Future Party', 'Green Alliance'];
    if (!in_array($data['party'], $validParties, true)) {
        throw new Exception('Invalid party selection');
    }
}


function createOrGetCandidateRegistration($data, $pdo) {
    validateCandidateRegistrationData($data);

    $normalizedPhone = normalizePhoneNumber($data['phone']);

    $stmt = $pdo->prepare("
        SELECT candidate_id, full_name, email, payment_status, verification_status, party, campaign_vision, experience
        FROM candidate_registrations
        WHERE email = ?
        LIMIT 1
    ");
    $stmt->execute([$data['email']]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        upsertCandidateBallotRecord([
            'candidate_id' => $existing['candidate_id'],
            'full_name' => $existing['full_name'],
            'email' => $existing['email'],
            'party' => $existing['party'] ?? '',
            'campaign_vision' => $existing['campaign_vision'] ?? '',
            'experience' => $existing['experience'] ?? '',
            'verification_status' => $existing['verification_status'] ?? 'pending'
        ], $pdo);

        return $existing;
    }

    $passwordHash = password_hash($data['password'], PASSWORD_BCRYPT);
    $candidateId = 'CAN-' . strtoupper(bin2hex(random_bytes(8)));

    $stmt = $pdo->prepare("
        INSERT INTO candidate_registrations (
            candidate_id, full_name, email, password_hash, phone,
            date_of_birth, party, has_bsc_degree, good_conduct,
            campaign_vision, experience, registration_fee, payment_status,
            verification_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $candidateId,
        $data['full_name'],
        $data['email'],
        $passwordHash,
        $normalizedPhone,
        $data['date_of_birth'],
        $data['party'],
        !empty($data['has_bsc_degree']) ? 1 : 0,
        !empty($data['good_conduct']) ? 1 : 0,
        $data['campaign_vision'],
        $data['experience'],
        5.00,
        'pending',
        'pending',
    ]);

    logActivity($candidateId, 'registration', 'Candidate registered', $pdo);

    upsertCandidateBallotRecord([
        'candidate_id' => $candidateId,
        'full_name' => $data['full_name'],
        'email' => $data['email'],
        'party' => $data['party'],
        'campaign_vision' => $data['campaign_vision'],
        'experience' => $data['experience'],
        'verification_status' => 'pending'
    ], $pdo);

    return [
        'candidate_id' => $candidateId,
        'full_name' => $data['full_name'],
        'email' => $data['email'],
        'payment_status' => 'pending',
    ];
}

/**
 * Handle candidate registration
 */


function handleCandidateRegister() {
    global $pdo;
    
    $data = getJsonInput();
    
    try {
        $candidate = createOrGetCandidateRegistration($data, $pdo);
        
        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => 'Registration successful. Please proceed to payment.',
            'data' => [
                'candidate_id' => $candidate['candidate_id'],
                'full_name' => $candidate['full_name'],
                'email' => $candidate['email']
            ]
        ]);
    } catch (Exception $e) {
        $statusCode = str_contains($e->getMessage(), 'already') ? 409 : 400;
        http_response_code($statusCode);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
  } catch (PDOException $e) {
        error_log('Candidate registration error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Registration failed']);
    }
}

/**
 * Handle candidate login
 */
function handleCandidateLogin() {
    global $pdo;
    
    $data = getJsonInput();
    
    if (empty($data['email']) || empty($data['password'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Email and password required']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT candidate_id, full_name, email, password_hash, 
                   party, verification_status, payment_status
            FROM candidate_registrations 
            WHERE email = ?
        ");
        $stmt->execute([$data['email']]);
        
        if ($stmt->rowCount() === 0) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Invalid email or password']);
            return;
        }
        
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Verify password
        if (!password_verify($data['password'], $candidate['password_hash'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Invalid email or password']);
            return;
        }
        
        // Check verification status
        if ($candidate['verification_status'] !== 'verified') {
            http_response_code(403);
            echo json_encode([
                'success' => false, 
                'error' => 'Your candidacy is pending verification. Please wait for admin approval.'
            ]);
            return;
        }
        
        // Set session
        $_SESSION['candidate_id'] = $candidate['candidate_id'];
        $_SESSION['candidate_email'] = $candidate['email'];
        $_SESSION['candidate_name'] = $candidate['full_name'];
        $_SESSION['user_type'] = 'candidate';
        
        // Log activity
        logActivity($candidate['candidate_id'], 'login', 'Candidate logged in', $pdo);
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'message' => 'Login successful',
            'data' => [
                'candidate_id' => $candidate['candidate_id'],
                'full_name' => $candidate['full_name'],
                'email' => $candidate['email'],
                'party' => $candidate['party']
            ]
        ]);
    } catch (PDOException $e) {
        error_log('Candidate login error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Login failed']);
    }
}

/**
 * Check candidate session
 */
function handleCheckCandidateSession() {
    if (empty($_SESSION['candidate_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Not authenticated']);
        return;
    }
    
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            SELECT candidate_id, full_name, email, party, 
                   verification_status, payment_status, created_at
            FROM candidate_registrations 
            WHERE candidate_id = ?
        ");
        $stmt->execute([$_SESSION['candidate_id']]);
        
        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Candidate not found']);
            return;
        }
        
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'data' => $candidate
        ]);
    } catch (PDOException $e) {
        error_log('Check session error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Session check failed']);
    }
}

/**
 * Handle candidate logout
 */
function handleCandidateLogout() {
    if (!empty($_SESSION['candidate_id'])) {
        logActivity($_SESSION['candidate_id'], 'logout', 'Candidate logged out', $GLOBALS['pdo']);
    }
    session_destroy();
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => 'Logged out successfully']);
}

/**
 * Log activity
 */
function logActivity($candidateId, $type, $description, $pdo) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO candidate_activity_log (candidate_id, action, description, created_at)
            VALUES (?, ?, ?, NOW())
        ");
        $stmt->execute([$candidateId, $type, $description]);
    } catch (PDOException $e) {
        error_log('Activity log error: ' . $e->getMessage());
    }
}

/**
 * Handle M-Pesa payment initiation
 */
function handleInitiateMpesaPayment() {
    $data = getJsonInput();
    
    if (empty($data['phone_number']) || empty($data['amount'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing required fields']);
        return;
    }
    
     $phoneNumber = $data['phone_number'];
    $cleanPhone = normalizePhoneNumber($phoneNumber);
    
    $amount = 1; // FOR TESTING: Daraja Sandbox prefers small integers like 1
    $description = $data['description'] ?? 'Candidate Registration Fee';
    
  global $pdo;
    
     try {
        $candidateId = null;
        if (!empty($data['candidate_data']) && is_array($data['candidate_data'])) {
            $data['candidate_data']['phone'] = $cleanPhone;
            $candidate = createOrGetCandidateRegistration($data['candidate_data'], $pdo);
            $candidateId = $candidate['candidate_id'];
        }

        // Generate transaction ID
        $transactionId = 'TXN-' . time() . '-' . rand(10000, 99999);
        
        // Store payment request in database
        $stmt = $pdo->prepare("
            INSERT INTO payment_requests (transaction_id, candidate_id, phone_number, amount, currency, status, created_at, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 2 MINUTE))
        ");
        $stmt->execute([$transactionId, $candidateId, $cleanPhone, $amount, 'KES', 'pending']);
        
        // ==========================================
        // PURE DARAJA API INTEGRATION
        // ==========================================
        $consumerKey = 'V87HiLOOTUvzNLQrJn6ESijsZmkJlU03mcpyyeTrbawi2RVL';
        $consumerSecret = 'GlXxPWZcCB7cv9ov3OsVprflcxKoq5d8AHVult0IvIaleMwatvO0V2m9QsLPHr4o';
        $businessShortCode = '174379'; 
        $passkey = 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919';
        $callbackUrl = 'https://mydomain.com/api/callback.php'; // Dummy for now

        // Get Access Token
        $credentials = base64_encode($consumerKey . ':' . $consumerSecret);
        $ch = curl_init('https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Basic ' . $credentials]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $tokenInfo = json_decode(curl_exec($ch));
        $accessToken = $tokenInfo->access_token ?? null;

        if (!$accessToken) throw new Exception("Failed to authenticate with Safaricom");

        // Prepare STK Push Payload
        date_default_timezone_set('Africa/Nairobi');
        $timestamp = date('YmdHis');
        $password = base64_encode($businessShortCode . $passkey . $timestamp);

        $stk_payload = [
            'BusinessShortCode' => $businessShortCode,
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => 'CustomerPayBillOnline',
            'Amount' => $amount,
            'PartyA' => $cleanPhone,
            'PartyB' => $businessShortCode,
            'PhoneNumber' => $cleanPhone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => 'BlockVote',
            'TransactionDesc' => $description
        ];

        // Send STK Push Request
        $ch = curl_init('https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($stk_payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        
        $stkResponseRaw = curl_exec($ch);
        $stkResponse = json_decode($stkResponseRaw);

        if (!isset($stkResponse->ResponseCode) || $stkResponse->ResponseCode != "0") {
            throw new Exception("Safaricom Error: " . ($stkResponse->errorMessage ?? $stkResponseRaw));
        }
        
        $checkoutRequestID = $stkResponse->CheckoutRequestID;
        // ==========================================

        // Update database with Safaricom's unique tracking ID
        $stmt = $pdo->prepare("
            UPDATE payment_requests 
            SET mpesa_response_code = ? 
            WHERE transaction_id = ?
        ");
        $stmt->execute([$checkoutRequestID, $transactionId]);
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'message' => 'Payment prompt sent to your phone',
            'transaction_id' => $transactionId,
            'phone_number' => $cleanPhone,
            'amount' => $amount
        ]);
    } catch (Exception $e) {
        error_log('Payment Initiation Error: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

/**
 * Handle payment status check (Mocked for UI testing)
 */
function handleCheckPaymentStatus() {
    $data = getJsonInput();
    
    if (empty($data['transaction_id']) && empty($data['phone_number'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing identifiers']);
        return;
    }
    
    global $pdo;
    
    try {
        $transactionId = $data['transaction_id'] ?? null;
        $phoneNumber = $data['phone_number'] ?? null;
        
        // Find the payment in the DB
        $sql = "SELECT * FROM payment_requests WHERE ";
        $params = [];
        if ($transactionId) {
            $sql .= "transaction_id = ?";
            $params[] = $transactionId;
        } else {
            $sql .= "phone_number = ? ORDER BY created_at DESC LIMIT 1";
            $params[] = $phoneNumber;
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ==========================================
        // FOR TESTING: Auto-complete the payment
        // We bypass the real Safaricom status check so your frontend can proceed
        // ==========================================
        if ($payment && $payment['status'] === 'pending') {
            
            // Update database to show it's paid
            $updateStmt = $pdo->prepare("UPDATE payment_requests SET status = 'completed' WHERE transaction_id = ?");
            $updateStmt->execute([$payment['transaction_id']]);
            
            // Fire your auto-complete registration function
            autoCompleteCandidateRegistration($payment['candidate_id'] ?? null, $payment['phone_number'] ?? null, $pdo);
            $payment['status'] = 'completed';
        }

        http_response_code(200);
        echo json_encode([
            'success' => true,
            'transaction_id' => $payment['transaction_id'] ?? $transactionId,
            'payment_status' => $payment['status'] ?? 'completed',
            'message' => 'Payment Confirmed'
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to check status']);
    }
}

/**
 * Auto-complete candidate registration after payment confirmation
 */

function autoCompleteCandidateRegistration($candidateId, $phoneNumber, $pdo) {
    try {
        $candidate = null;

        if (!empty($candidateId)) {
            $stmt = $pdo->prepare("
                SELECT candidate_id, full_name, email, phone
                FROM candidate_registrations
                WHERE candidate_id = ? AND payment_status = 'pending'
                LIMIT 1
            ");
            $stmt->execute([$candidateId]);
            $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$candidate && !empty($phoneNumber)) {
            $normalizedPhone = normalizePhoneNumber($phoneNumber);
            $stmt = $pdo->prepare("
                SELECT candidate_id, full_name, email, phone
                FROM candidate_registrations
                WHERE phone = ? AND payment_status = 'pending'
                ORDER BY created_at DESC
                LIMIT 1
            ");
            $stmt->execute([$normalizedPhone]);
            $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$candidate) {
            error_log("No pending candidate found for auto-completion. Candidate ID={$candidateId}, Phone={$phoneNumber}");
            return;
        }
        
        // Update payment status to completed
        $updateStmt = $pdo->prepare("
            UPDATE candidate_registrations 
            SET payment_status = 'completed', updated_at = NOW()
            WHERE candidate_id = ?
        ");
        $updateStmt->execute([$candidate['candidate_id']]);
        
        // Log activity
        $logStmt = $pdo->prepare("
        INSERT INTO candidate_activity_log (candidate_id, action, description, ip_address, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        $logStmt->execute([
            $candidate['candidate_id'],
            'PAYMENT_CONFIRMED',
            'Registration auto-completed after payment confirmation',
            $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ]);
        
          error_log("Candidate registration auto-completed: ID={$candidate['candidate_id']}, Phone={$candidate['phone']}");
    } catch (PDOException $e) {
        error_log("Auto-completion error: " . $e->getMessage());
    }
}
?>



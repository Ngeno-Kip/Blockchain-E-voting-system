<?php
session_start();

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . (isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '*'));
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Credentials: true');

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['success' => false, 'error' => 'Method not allowed'], 405);
}

$action = $_GET['action'] ?? '';
$publicActions = ['get_public_candidates'];

if (!in_array($action, $publicActions, true) && empty($_SESSION['admin_id'])) {
    sendJson(['success' => false, 'error' => 'Not authorized'], 401);
}

try {
    $database = new Database();
    $pdo = $database->connect();

    if (!$pdo) {
        throw new RuntimeException('Database connection failed');
    }

    syncElectionStatuses($pdo);

    switch ($action) {
        case 'get_candidates':
            handleGetCandidates($pdo);
            break;

        case 'get_candidate_details':
            handleGetCandidateDetails($pdo);
            break;

        case 'verify_candidate':
            handleVerifyCandidate($pdo);
            break;

        case 'reject_candidate':
            handleRejectCandidate($pdo);
            break;

        case 'process_payment':
            handleProcessPayment($pdo);
            break;

        case 'get_candidates_stats':
            handleGetCandidatesStats($pdo);
            break;

        case 'get_public_candidates':
            handleGetPublicCandidates($pdo);
            break;

        default:
            sendJson(['success' => false, 'error' => 'Invalid action'], 400);
    }
} catch (Throwable $e) {
    error_log('admin-candidates fatal: ' . $e->getMessage());
    sendJson(['success' => false, 'error' => 'Server error'], 500);
}

function getJsonInput(): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function sendJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function buildElectionDateTimeExpression(PDO $pdo, string $dateColumn, string $timeColumn): ?string {
    if (!tableHasColumn($pdo, 'elections', $dateColumn)) {
        return null;
    }

    if (tableHasColumn($pdo, 'elections', $timeColumn)) {
        return "TIMESTAMP(`{$dateColumn}`, `{$timeColumn}`)";
    }

    return "`{$dateColumn}`";
}

function syncElectionStatuses(PDO $pdo): void {
    try {
        if (empty(getTableColumns($pdo, 'elections')) || !tableHasColumn($pdo, 'elections', 'status')) {
            return;
        }

        $startExpression = buildElectionDateTimeExpression($pdo, 'start_date', 'start_time');
        $endExpression = buildElectionDateTimeExpression($pdo, 'end_date', 'end_time');
        if ($startExpression === null || $endExpression === null) {
            return;
        }

        $pdo->exec("
            UPDATE elections
            SET status = 'completed'
            WHERE status NOT IN ('completed', 'cancelled')
              AND {$endExpression} < NOW()
        ");

        $pdo->exec("
            UPDATE elections
            SET status = 'active'
            WHERE status IN ('scheduled', 'draft')
              AND {$startExpression} <= NOW()
              AND {$endExpression} >= NOW()
        ");

        $earlyVotingCondition = tableHasColumn($pdo, 'elections', 'allow_early_voting')
            ? '(allow_early_voting = 0 OR allow_early_voting IS NULL)'
            : '1=1';
        $pdo->exec("
            UPDATE elections
            SET status = 'scheduled'
            WHERE status = 'active'
              AND {$startExpression} > NOW()
              AND {$earlyVotingCondition}
        ");

        $pdo->exec("
            UPDATE elections
            SET status = 'scheduled'
            WHERE status = 'draft'
              AND {$startExpression} > NOW()
        ");
    } catch (Throwable $e) {
        error_log('Election status sync skipped: ' . $e->getMessage());
    }
}

function calculateAge(?string $dob): ?int {
    if (empty($dob)) {
        return null;
    }

    try {
        $dobDate = new DateTime($dob);
        $today = new DateTime();
        return $today->diff($dobDate)->y;
    } catch (Throwable $e) {
        return null;
    }
}

function checkEligibility(array $candidate): array {
    $eligible = true;
    $failedChecks = [];

    $age = calculateAge($candidate['date_of_birth'] ?? null);
    if ($age === null || $age < 21) {
        $eligible = false;
        $failedChecks[] = 'Age must be 21 or older';
    }

    if ((int)($candidate['has_bsc_degree'] ?? 0) !== 1) {
        $eligible = false;
        $failedChecks[] = 'Must have BSc degree';
    }

    if ((int)($candidate['good_conduct'] ?? 0) !== 1) {
        $eligible = false;
        $failedChecks[] = 'Must confirm good conduct';
    }

    if (($candidate['payment_status'] ?? '') !== 'completed') {
        $eligible = false;
        $failedChecks[] = 'Registration fee payment not completed';
    }

    return [
        'eligible' => $eligible,
        'failed_checks' => $failedChecks
    ];
}

function generatePartySymbol(?string $party): string {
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

function getPrimaryElectionId(PDO $pdo, ?int $requestedElectionId = null): ?int {
    syncElectionStatuses($pdo);

    if (!empty($requestedElectionId)) {
        $stmt = $pdo->prepare('SELECT id FROM elections WHERE id = ? LIMIT 1');
        $stmt->execute([$requestedElectionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? (int)$row['id'] : null;
    }

    $queries = [
        "SELECT id FROM elections WHERE status = 'active' ORDER BY start_date DESC, start_time DESC, id DESC LIMIT 1",
        "SELECT id FROM elections WHERE status = 'scheduled' ORDER BY start_date ASC, start_time ASC, id ASC LIMIT 1",
        'SELECT id FROM elections ORDER BY id DESC LIMIT 1'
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

function getOrCreateDefaultPosition(PDO $pdo, int $electionId): int {
    $stmt = $pdo->prepare('SELECT id FROM positions WHERE election_id = ? ORDER BY display_order ASC, id ASC LIMIT 1');
    $stmt->execute([$electionId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        return (int)$existing['id'];
    }

    $positionCode = 'GEN-' . $electionId;
    $insert = $pdo->prepare(
        'INSERT INTO positions (election_id, position_code, title, description, max_selections, min_selections, voting_method, display_order)
         VALUES (?, ?, ?, ?, 1, 1, ?, 1)'
    );
    $insert->execute([
        $electionId,
        $positionCode,
        'General Candidate',
        'Default position created automatically for approved candidates',
        'first_past_post'
    ]);

    return (int)$pdo->lastInsertId();
}

function getTableColumns(PDO $pdo, string $table): array {
    static $cache = [];

    $tableKey = strtolower($table);
    if (array_key_exists($tableKey, $cache)) {
        return $cache[$tableKey];
    }

    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
        $columns = [];

        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $columnName = strtolower((string)($column['Field'] ?? ''));
                if ($columnName !== '') {
                    $columns[$columnName] = true;
                }
            }
        }

        $cache[$tableKey] = $columns;
    } catch (Throwable $e) {
        $cache[$tableKey] = [];
    }

    return $cache[$tableKey];
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    $columns = getTableColumns($pdo, $table);
    return isset($columns[strtolower($column)]);
}

function safeLogCandidateActivity(PDO $pdo, string $candidateId, string $action, string $description): void {
    try {
        $columns = getTableColumns($pdo, 'candidate_activity_log');
        if (empty($columns)) {
            return;
        }

        $actionColumn = isset($columns['action']) ? 'action' : (isset($columns['activity_type']) ? 'activity_type' : null);
        if ($actionColumn === null) {
            return;
        }

        $hasIpAddress = isset($columns['ip_address']);
        $query = 'INSERT INTO candidate_activity_log (candidate_id, ' . $actionColumn . ', description'
            . ($hasIpAddress ? ', ip_address' : '') . ', created_at) VALUES (?, ?, ?'
            . ($hasIpAddress ? ', ?' : '') . ', NOW())';

        $stmt = $pdo->prepare($query);
        $params = [
            $candidateId,
            $action,
            $description
        ];

        if ($hasIpAddress) {
            $params[] = $_SERVER['REMOTE_ADDR'] ?? null;
        }

        $stmt->execute($params);
    } catch (Throwable $e) {
        error_log('Candidate activity log skipped: ' . $e->getMessage());
    }
}

function mapBallotStatusToVerificationStatus(string $status): string {
    $normalized = strtolower(trim($status));
    if ($normalized === 'approved' || $normalized === 'verified') {
        return 'verified';
    }
    if ($normalized === 'rejected') {
        return 'rejected';
    }
    return 'pending';
}

function getCandidatesFromBallotTable(PDO $pdo, string $status, string $search): array {
    $candidateColumns = getTableColumns($pdo, 'candidates');
    if (empty($candidateColumns)) {
        return [];
    }

    $idExpression = isset($candidateColumns['candidate_code'])
        ? 'c.candidate_code'
        : (isset($candidateColumns['candidate_id']) ? 'c.candidate_id' : 'c.id');
    $nameExpression = isset($candidateColumns['full_name'])
        ? 'c.full_name'
        : (isset($candidateColumns['candidate_name']) ? 'c.candidate_name' : $idExpression);
    $partyExpression = isset($candidateColumns['party']) ? 'c.party' : 'NULL';
    $statusExpression = isset($candidateColumns['status'])
        ? 'c.status'
        : (isset($candidateColumns['verification_status']) ? 'c.verification_status' : "'pending'");
    $paymentExpression = isset($candidateColumns['payment_status']) ? 'c.payment_status' : "'completed'";
    $createdExpression = isset($candidateColumns['created_at'])
        ? 'c.created_at'
        : (isset($candidateColumns['updated_at']) ? 'c.updated_at' : 'NOW()');
    $electionExpression = isset($candidateColumns['election_id']) ? 'c.election_id' : 'NULL';
    $hasElectionJoin = isset($candidateColumns['election_id']);
    $electionTitleExpression = $hasElectionJoin ? 'e.title' : 'NULL';

    $query = 'SELECT '
        . $idExpression . ' AS candidate_code, '
        . $nameExpression . ' AS full_name, '
        . $partyExpression . ' AS party, '
        . $statusExpression . ' AS ballot_status, '
        . $paymentExpression . ' AS payment_status, '
        . $createdExpression . ' AS created_at, '
        . $electionExpression . ' AS assigned_election_id, '
        . $electionTitleExpression . ' AS assigned_election_title'
        . ' FROM candidates c';

    if ($hasElectionJoin) {
        $query .= ' LEFT JOIN elections e ON e.id = c.election_id';
    }

    $query .= ' WHERE 1=1';
    $params = [];

    if ($status !== 'all') {
        if (isset($candidateColumns['status'])) {
            $statusMap = [
                'pending' => 'pending',
                'verified' => 'approved',
                'rejected' => 'rejected',
            ];
            $query .= ' AND LOWER(c.status) = ?';
            $params[] = $statusMap[$status] ?? $status;
        } elseif (isset($candidateColumns['verification_status'])) {
            $query .= ' AND LOWER(c.verification_status) = ?';
            $params[] = $status;
        }
    }

    if ($search !== '') {
        $query .= ' AND ('
            . $nameExpression . ' LIKE ? OR '
            . $idExpression . ' LIKE ?';
        $searchLike = '%' . $search . '%';
        $params[] = $searchLike;
        $params[] = $searchLike;

        if (isset($candidateColumns['party'])) {
            $query .= ' OR c.party LIKE ?';
            $params[] = $searchLike;
        }

        if (isset($candidateColumns['email'])) {
            $query .= ' OR c.email LIKE ?';
            $params[] = $searchLike;
        }

        $query .= ')';
    }

    if (isset($candidateColumns['created_at'])) {
        $query .= ' ORDER BY c.created_at DESC';
    } elseif (isset($candidateColumns['updated_at'])) {
        $query .= ' ORDER BY c.updated_at DESC';
    } elseif (isset($candidateColumns['id'])) {
        $query .= ' ORDER BY c.id DESC';
    } else {
        $query .= ' ORDER BY 1 DESC';
    }

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $normalizedRows = [];
    foreach ($rows as $row) {
        $candidateCode = (string)($row['candidate_code'] ?? '');
        $ballotStatus = (string)($row['ballot_status'] ?? 'pending');
        $verificationStatus = mapBallotStatusToVerificationStatus($ballotStatus);

        if ($status !== 'all' && $verificationStatus !== $status) {
            continue;
        }

        $normalizedRows[] = [
            'candidate_id' => $candidateCode,
            'candidate_code' => $candidateCode,
            'full_name' => (string)($row['full_name'] ?? $candidateCode),
            'email' => null,
            'party' => $row['party'] ?? null,
            'payment_status' => (string)($row['payment_status'] ?? 'completed'),
            'verification_status' => $verificationStatus,
            'status' => $verificationStatus,
            'has_bsc_degree' => null,
            'good_conduct' => null,
            'date_of_birth' => null,
            'created_at' => $row['created_at'] ?? null,
            'ballot_candidate_id' => null,
            'assigned_election_id' => isset($row['assigned_election_id']) ? (int)$row['assigned_election_id'] : null,
            'ballot_status' => $ballotStatus,
            'assigned_election_title' => $row['assigned_election_title'] ?? null,
        ];
    }

    return $normalizedRows;
}

function upsertApprovedCandidateToBallot(PDO $pdo, array $registration, ?int $requestedElectionId, string $notes = ''): array {
    $candidateCode = (string)$registration['candidate_id'];
    $candidateColumns = getTableColumns($pdo, 'candidates');

    $hasModernSchema = isset($candidateColumns['candidate_code']) && isset($candidateColumns['full_name']) && isset($candidateColumns['status']);
    $hasLegacySchema = isset($candidateColumns['candidate_name']) && isset($candidateColumns['election_id']);

    if (!$hasModernSchema && !$hasLegacySchema) {
        throw new RuntimeException('Candidates table schema does not support ballot synchronization');
    }

    $fullName = trim((string)($registration['full_name'] ?? ''));
    $party = trim((string)($registration['party'] ?? ''));
    $email = trim((string)($registration['email'] ?? ''));
    $biography = trim((string)($registration['campaign_vision'] ?? ''));
    $manifesto = trim((string)($registration['experience'] ?? ''));
    $partySymbol = generatePartySymbol($party);

    $existingElection = null;
    if ($hasModernSchema) {
        // Keep existing election assignment for the same registered candidate when available.
        $existingElectionStmt = $pdo->prepare(
            'SELECT election_id FROM candidates WHERE candidate_code = ? ORDER BY id DESC LIMIT 1'
        );
        $existingElectionStmt->execute([$candidateCode]);
        $existingElection = $existingElectionStmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($hasLegacySchema && $fullName !== '') {
        $existingElectionStmt = $pdo->prepare(
            'SELECT election_id FROM candidates WHERE candidate_name = ? ORDER BY candidate_id DESC LIMIT 1'
        );
        $existingElectionStmt->execute([$fullName]);
        $existingElection = $existingElectionStmt->fetch(PDO::FETCH_ASSOC);
    }

    $electionId = null;
    if (!empty($requestedElectionId)) {
        $electionId = getPrimaryElectionId($pdo, $requestedElectionId);
    } elseif ($existingElection && isset($existingElection['election_id'])) {
        $electionId = (int)$existingElection['election_id'];
    } else {
        $electionId = getPrimaryElectionId($pdo, null);
    }

    if (!$electionId) {
        throw new RuntimeException('No election available. Create an election first.');
    }

    if ($hasLegacySchema && !$hasModernSchema) {
        $candidateName = $fullName !== '' ? $fullName : ('Candidate ' . $candidateCode);
        $existingLegacyStmt = $pdo->prepare(
            'SELECT candidate_id FROM candidates WHERE election_id = ? AND candidate_name = ? LIMIT 1'
        );
        $existingLegacyStmt->execute([$electionId, $candidateName]);
        $existingLegacy = $existingLegacyStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingLegacy) {
            $updateLegacy = $pdo->prepare(
                'UPDATE candidates SET party = ?, symbol = ? WHERE candidate_id = ?'
            );
            $updateLegacy->execute([
                $party !== '' ? $party : null,
                $partySymbol,
                (int)$existingLegacy['candidate_id']
            ]);

            $candidateDbId = (int)$existingLegacy['candidate_id'];
        } else {
            $insertLegacy = $pdo->prepare(
                'INSERT INTO candidates (election_id, candidate_name, party, symbol) VALUES (?, ?, ?, ?)'
            );
            $insertLegacy->execute([
                $electionId,
                $candidateName,
                $party !== '' ? $party : null,
                $partySymbol
            ]);

            $candidateDbId = (int)$pdo->lastInsertId();
        }

        return [
            'candidate_db_id' => $candidateDbId,
            'election_id' => $electionId,
            'position_id' => null,
        ];
    }

    $positionId = getOrCreateDefaultPosition($pdo, $electionId);

    $orderStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(display_order), 0) + 1 AS next_order FROM candidates WHERE election_id = ? AND position_id = ?'
    );
    $orderStmt->execute([$electionId, $positionId]);
    $nextOrder = (int)($orderStmt->fetch(PDO::FETCH_ASSOC)['next_order'] ?? 1);

    $existingStmt = $pdo->prepare(
        'SELECT id FROM candidates WHERE election_id = ? AND candidate_code = ? LIMIT 1'
    );
    $existingStmt->execute([$electionId, $candidateCode]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

    $approvalNotes = trim($notes) !== ''
        ? 'Approved by admin: ' . $notes
        : 'Approved by admin from candidate registration';

    if ($existing) {
        $update = $pdo->prepare(
            "UPDATE candidates
             SET position_id = ?, full_name = ?, party = ?, party_symbol = ?, biography = ?, manifesto = ?,
                 email = ?, status = 'approved', approval_notes = ?, approved_at = NOW(), updated_at = NOW()
             WHERE id = ?"
        );
        $update->execute([
            $positionId,
            $fullName,
            $party,
            $partySymbol,
            $biography !== '' ? $biography : null,
            $manifesto !== '' ? $manifesto : null,
            $email !== '' ? $email : null,
            $approvalNotes,
            (int)$existing['id']
        ]);

        $candidateDbId = (int)$existing['id'];
    } else {
        $insert = $pdo->prepare(
            "INSERT INTO candidates (
                election_id, position_id, candidate_code, full_name, party, party_symbol,
                biography, manifesto, email, status, approval_notes, display_order, approved_at
             ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, NOW()
             )"
        );
        $insert->execute([
            $electionId,
            $positionId,
            $candidateCode,
            $fullName,
            $party !== '' ? $party : null,
            $partySymbol,
            $biography !== '' ? $biography : null,
            $manifesto !== '' ? $manifesto : null,
            $email !== '' ? $email : null,
            $approvalNotes,
            $nextOrder
        ]);

        $candidateDbId = (int)$pdo->lastInsertId();
    }

    return [
        'candidate_db_id' => $candidateDbId,
        'election_id' => $electionId,
        'position_id' => $positionId,
    ];
}

function handleGetCandidates(PDO $pdo): void {
    $data = getJsonInput();
    $status = strtolower(trim((string)($data['status'] ?? 'all')));
    $search = trim((string)($data['search'] ?? ''));

    $validStatuses = ['all', 'pending', 'verified', 'rejected'];
    if (!in_array($status, $validStatuses, true)) {
        $status = 'all';
    }

    $params = [];
    $candidates = [];
    $usedFallbackQuery = false;

    $query = "
        SELECT
            cr.*,
            cb.id AS ballot_candidate_id,
            cb.election_id AS assigned_election_id,
            cb.status AS ballot_status,
            e.title AS assigned_election_title
        FROM candidate_registrations cr
        LEFT JOIN (
            SELECT c1.*
            FROM candidates c1
            INNER JOIN (
                SELECT candidate_code, MAX(id) AS max_id
                FROM candidates
                GROUP BY candidate_code
            ) latest ON latest.max_id = c1.id
        ) cb ON cb.candidate_code = cr.candidate_id
        LEFT JOIN elections e ON e.id = cb.election_id
        WHERE 1=1
    ";

    if ($status !== 'all') {
        $query .= ' AND cr.verification_status = ?';
        $params[] = $status;
    }

    if ($search !== '') {
        $query .= ' AND (cr.full_name LIKE ? OR cr.email LIKE ? OR cr.party LIKE ? OR cr.candidate_id LIKE ?)';
        $searchLike = '%' . $search . '%';
        $params[] = $searchLike;
        $params[] = $searchLike;
        $params[] = $searchLike;
        $params[] = $searchLike;
    }

    $query .= ' ORDER BY cr.created_at DESC';

    try {
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Some deployments still have legacy candidates schema without candidate_code.
        // Fall back to registration-only listing so admin can still view and approve candidates.
        error_log('Get candidates primary query fallback: ' . $e->getMessage());
        $usedFallbackQuery = true;
    }

    if ($usedFallbackQuery) {
        $fallbackQuery = 'SELECT cr.* FROM candidate_registrations cr WHERE 1=1';
        $fallbackParams = [];

        if ($status !== 'all') {
            $fallbackQuery .= ' AND cr.verification_status = ?';
            $fallbackParams[] = $status;
        }

        if ($search !== '') {
            $fallbackQuery .= ' AND (cr.full_name LIKE ? OR cr.email LIKE ? OR cr.party LIKE ? OR cr.candidate_id LIKE ?)';
            $searchLike = '%' . $search . '%';
            $fallbackParams[] = $searchLike;
            $fallbackParams[] = $searchLike;
            $fallbackParams[] = $searchLike;
            $fallbackParams[] = $searchLike;
        }

        $fallbackQuery .= ' ORDER BY cr.created_at DESC';
        try {
            $stmt = $pdo->prepare($fallbackQuery);
            $stmt->execute($fallbackParams);
            $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $fallbackError) {
            // Final fallback for deployments that only have legacy `candidates` table.
            error_log('Get candidates registration fallback failed: ' . $fallbackError->getMessage());
            $candidates = getCandidatesFromBallotTable($pdo, $status, $search);
        }
    }

    foreach ($candidates as &$candidate) {
        unset($candidate['password_hash']);
        $candidateId = (string)($candidate['candidate_id'] ?? $candidate['candidate_code'] ?? '');
        $candidate['candidate_id'] = $candidateId;
        $candidate['candidate_code'] = $candidateId;

        if (!isset($candidate['verification_status'])) {
            $candidate['verification_status'] = mapBallotStatusToVerificationStatus((string)($candidate['ballot_status'] ?? 'pending'));
        }
        $candidate['status'] = $candidate['verification_status'];
        $candidate['age'] = calculateAge($candidate['date_of_birth'] ?? null);

        if (!array_key_exists('ballot_candidate_id', $candidate)) {
            $candidate['ballot_candidate_id'] = null;
        }
        if (!array_key_exists('assigned_election_id', $candidate)) {
            $candidate['assigned_election_id'] = null;
        }
        if (!array_key_exists('ballot_status', $candidate)) {
            $candidate['ballot_status'] = null;
        }
        if (!array_key_exists('assigned_election_title', $candidate)) {
            $candidate['assigned_election_title'] = null;
        }
    }

    sendJson([
        'success' => true,
        'data' => $candidates,
        'total' => count($candidates)
    ]);
}

function handleGetCandidateDetails(PDO $pdo): void {
    $data = getJsonInput();
    $candidateId = trim((string)($data['candidate_id'] ?? ''));

    if ($candidateId === '') {
        sendJson(['success' => false, 'error' => 'Candidate ID required'], 400);
    }

    $candidate = null;
    try {
        $stmt = $pdo->prepare('SELECT * FROM candidate_registrations WHERE candidate_id = ? LIMIT 1');
        $stmt->execute([$candidateId]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Candidate details registration lookup skipped: ' . $e->getMessage());
    }

    if (!$candidate) {
        $legacyCandidates = getCandidatesFromBallotTable($pdo, 'all', $candidateId);
        foreach ($legacyCandidates as $legacyCandidate) {
            if (($legacyCandidate['candidate_id'] ?? '') === $candidateId || ($legacyCandidate['candidate_code'] ?? '') === $candidateId) {
                $candidate = $legacyCandidate;
                break;
            }
        }
    }

    if (!$candidate) {
        sendJson(['success' => false, 'error' => 'Candidate not found'], 404);
    }

    $candidate['candidate_code'] = $candidate['candidate_id'];
    unset($candidate['password_hash']);
    $candidate['status'] = $candidate['verification_status'];
    $candidate['age'] = calculateAge($candidate['date_of_birth'] ?? null);
    $candidate['eligibility_status'] = checkEligibility($candidate);

    $candidate['ballot_entries'] = [];
    $candidateTableColumns = getTableColumns($pdo, 'candidates');
    if (isset($candidateTableColumns['candidate_code'])) {
        $placementStmt = $pdo->prepare(
            'SELECT c.id, c.election_id, c.position_id, c.status AS ballot_status, c.approved_at,
                    e.title AS election_title, p.title AS position_title
             FROM candidates c
             LEFT JOIN elections e ON e.id = c.election_id
             LEFT JOIN positions p ON p.id = c.position_id
             WHERE c.candidate_code = ?
             ORDER BY c.id DESC'
        );
        $placementStmt->execute([$candidateId]);
        $candidate['ballot_entries'] = $placementStmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif (isset($candidateTableColumns['candidate_id'])) {
        // Legacy schemas may use candidate_id instead of candidate_code.
        $placementStmt = $pdo->prepare(
            'SELECT c.candidate_id AS id, c.election_id, NULL AS position_id, NULL AS ballot_status, NULL AS approved_at,
                    e.title AS election_title, NULL AS position_title
             FROM candidates c
             LEFT JOIN elections e ON e.id = c.election_id
             WHERE c.candidate_id = ?
             ORDER BY c.candidate_id DESC'
        );
        $placementStmt->execute([$candidateId]);
        $candidate['ballot_entries'] = $placementStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $candidate['activity_log'] = [];
    $activityColumns = getTableColumns($pdo, 'candidate_activity_log');
    $activityActionColumn = isset($activityColumns['action']) ? 'action' : (isset($activityColumns['activity_type']) ? 'activity_type' : null);

    if ($activityActionColumn !== null) {
        $hasIpAddress = isset($activityColumns['ip_address']);
        $activityQuery = 'SELECT ' . $activityActionColumn . ' AS action, description'
            . ($hasIpAddress ? ', ip_address' : ", NULL AS ip_address")
            . ', created_at
             FROM candidate_activity_log
             WHERE candidate_id = ?
             ORDER BY created_at DESC
             LIMIT 10';

        $activityStmt = $pdo->prepare($activityQuery);
        $activityStmt->execute([$candidateId]);
        $candidate['activity_log'] = $activityStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    sendJson([
        'success' => true,
        'data' => $candidate
    ]);
}

function tryVerifyCandidateFromLegacyTable(PDO $pdo, string $candidateId, string $notes = ''): array {
    $candidateColumns = getTableColumns($pdo, 'candidates');
    if (empty($candidateColumns)) {
        return ['handled' => false];
    }

    $identifierColumn = null;
    if (isset($candidateColumns['candidate_id'])) {
        $identifierColumn = 'candidate_id';
    } elseif (isset($candidateColumns['candidate_code'])) {
        $identifierColumn = 'candidate_code';
    } elseif (isset($candidateColumns['id']) && ctype_digit($candidateId)) {
        $identifierColumn = 'id';
    }

    if ($identifierColumn === null) {
        return ['handled' => false];
    }

    try {
        $lookupValue = $identifierColumn === 'id' ? (int)$candidateId : $candidateId;

        $lookupStmt = $pdo->prepare('SELECT * FROM candidates WHERE ' . $identifierColumn . ' = ? LIMIT 1');
        $lookupStmt->execute([$lookupValue]);
        $legacyCandidate = $lookupStmt->fetch(PDO::FETCH_ASSOC);

        if (!$legacyCandidate) {
            return ['handled' => false];
        }

        $failedChecks = [];
        if (isset($candidateColumns['date_of_birth']) && !empty($legacyCandidate['date_of_birth'])) {
            $age = calculateAge($legacyCandidate['date_of_birth']);
            if ($age === null || $age < 21) {
                $failedChecks[] = 'Age must be 21 or older';
            }
        }
        if (isset($candidateColumns['has_bsc_degree']) && (int)($legacyCandidate['has_bsc_degree'] ?? 0) !== 1) {
            $failedChecks[] = 'Must have BSc degree';
        }
        if (isset($candidateColumns['good_conduct']) && (int)($legacyCandidate['good_conduct'] ?? 0) !== 1) {
            $failedChecks[] = 'Must confirm good conduct';
        }
        if (isset($candidateColumns['payment_status']) && strtolower((string)($legacyCandidate['payment_status'] ?? '')) !== 'completed') {
            $failedChecks[] = 'Registration fee payment not completed';
        }

        if (!empty($failedChecks)) {
            return [
                'handled' => true,
                'status_code' => 400,
                'payload' => [
                    'success' => false,
                    'error' => 'Candidate does not meet eligibility requirements',
                    'failed_checks' => $failedChecks
                ]
            ];
        }

        $setParts = [];
        $setParams = [];

        if (isset($candidateColumns['verification_status'])) {
            $setParts[] = "verification_status = 'verified'";
        }
        if (isset($candidateColumns['status'])) {
            $setParts[] = "status = 'approved'";
        }
        if (isset($candidateColumns['approved_at'])) {
            $setParts[] = 'approved_at = NOW()';
        }
        if (isset($candidateColumns['updated_at'])) {
            $setParts[] = 'updated_at = NOW()';
        }
        if (isset($candidateColumns['approval_notes'])) {
            $approvalNotes = trim($notes) !== '' ? 'Approved by admin: ' . $notes : 'Approved by admin';
            $setParts[] = 'approval_notes = ?';
            $setParams[] = $approvalNotes;
        }

        if (empty($setParts)) {
            return [
                'handled' => true,
                'status_code' => 500,
                'payload' => [
                    'success' => false,
                    'error' => 'Candidate record exists but cannot be updated to verified in this schema'
                ]
            ];
        }

        $updateSql = 'UPDATE candidates SET ' . implode(', ', $setParts) . ' WHERE ' . $identifierColumn . ' = ?';
        $setParams[] = $lookupValue;
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($setParams);

        safeLogCandidateActivity($pdo, $candidateId, 'verification', 'Candidate verified from legacy candidates table');

        $responseData = [
            'candidate_db_id' => isset($legacyCandidate['id'])
                ? (int)$legacyCandidate['id']
                : (isset($legacyCandidate['candidate_id']) && is_numeric((string)$legacyCandidate['candidate_id'])
                    ? (int)$legacyCandidate['candidate_id']
                    : null),
            'election_id' => isset($legacyCandidate['election_id']) ? (int)$legacyCandidate['election_id'] : null,
            'position_id' => isset($legacyCandidate['position_id']) ? (int)$legacyCandidate['position_id'] : null,
        ];

        return [
            'handled' => true,
            'status_code' => 200,
            'payload' => [
                'success' => true,
                'message' => 'Candidate verified successfully',
                'data' => $responseData
            ]
        ];
    } catch (Throwable $e) {
        error_log('Legacy candidate verification failed: ' . $e->getMessage());
        return ['handled' => false];
    }
}

function handleVerifyCandidate(PDO $pdo): void {
    $data = getJsonInput();
    $candidateId = trim((string)($data['candidate_id'] ?? ''));
    $notes = trim((string)($data['notes'] ?? ''));
    $requestedElectionId = isset($data['election_id']) && is_numeric($data['election_id'])
        ? (int)$data['election_id']
        : null;

    if ($candidateId === '') {
        sendJson(['success' => false, 'error' => 'Candidate ID required'], 400);
    }

    $candidate = null;
    try {
        $candidateStmt = $pdo->prepare('SELECT * FROM candidate_registrations WHERE candidate_id = ? LIMIT 1');
        $candidateStmt->execute([$candidateId]);
        $candidate = $candidateStmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Verify candidate registration lookup skipped: ' . $e->getMessage());
    }

    if (!$candidate) {
        $legacyVerification = tryVerifyCandidateFromLegacyTable($pdo, $candidateId, $notes);
        if (!empty($legacyVerification['handled'])) {
            sendJson(
                $legacyVerification['payload'],
                (int)($legacyVerification['status_code'] ?? 200)
            );
        }
        sendJson(['success' => false, 'error' => 'Candidate not found'], 404);
    }

    $eligibility = checkEligibility($candidate);
    if (!$eligibility['eligible']) {
        sendJson([
            'success' => false,
            'error' => 'Candidate does not meet eligibility requirements',
            'failed_checks' => $eligibility['failed_checks']
        ], 400);
    }

    try {
        $pdo->beginTransaction();

        $update = $pdo->prepare(
            "UPDATE candidate_registrations
             SET verification_status = 'verified', updated_at = NOW()
             WHERE candidate_id = ?"
        );
        $update->execute([$candidateId]);

        $assignment = null;
        $syncWarning = null;

        try {
            $assignment = upsertApprovedCandidateToBallot($pdo, $candidate, $requestedElectionId, $notes);
        } catch (Throwable $syncError) {
            // Keep verification successful even when ballot sync cannot run on legacy schemas.
            $syncWarning = 'Candidate was verified, but ballot synchronization could not be completed automatically.';
            error_log('Ballot sync skipped during verify: ' . $syncError->getMessage());
        }

        if ($assignment && isset($assignment['election_id'])) {
            $description = 'Candidate verified and added to ballot for election #' . $assignment['election_id'];
        } else {
            $description = 'Candidate verified by admin';
        }
        if ($notes !== '') {
            $description .= '. Notes: ' . $notes;
        }
        safeLogCandidateActivity($pdo, $candidateId, 'verification', $description);

        $pdo->commit();

        $response = [
            'success' => true,
            'message' => $assignment
                ? 'Candidate verified and added to election ballot'
                : 'Candidate verified successfully'
        ];

        if ($assignment) {
            $response['data'] = $assignment;
        }

        if ($syncWarning !== null) {
            $response['warning'] = $syncWarning;
        }

        sendJson($response);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Verify candidate error: ' . $e->getMessage());
        sendJson(['success' => false, 'error' => 'Verification failed'], 500);
    }
}

function tryRejectCandidateFromLegacyTable(PDO $pdo, string $candidateId, string $reason): array {
    $candidateColumns = getTableColumns($pdo, 'candidates');
    if (empty($candidateColumns)) {
        return ['handled' => false];
    }

    $identifierColumn = null;
    if (isset($candidateColumns['candidate_id'])) {
        $identifierColumn = 'candidate_id';
    } elseif (isset($candidateColumns['candidate_code'])) {
        $identifierColumn = 'candidate_code';
    } elseif (isset($candidateColumns['id']) && ctype_digit($candidateId)) {
        $identifierColumn = 'id';
    }

    if ($identifierColumn === null) {
        return ['handled' => false];
    }

    try {
        $lookupValue = $identifierColumn === 'id' ? (int)$candidateId : $candidateId;

        $lookupStmt = $pdo->prepare('SELECT 1 FROM candidates WHERE ' . $identifierColumn . ' = ? LIMIT 1');
        $lookupStmt->execute([$lookupValue]);
        if (!$lookupStmt->fetch(PDO::FETCH_ASSOC)) {
            return ['handled' => false];
        }

        $setParts = [];
        $setParams = [];

        if (isset($candidateColumns['verification_status'])) {
            $setParts[] = "verification_status = 'rejected'";
        }
        if (isset($candidateColumns['status'])) {
            $setParts[] = "status = 'rejected'";
        }
        if (isset($candidateColumns['rejected_reason'])) {
            $setParts[] = 'rejected_reason = ?';
            $setParams[] = $reason;
        }
        if (isset($candidateColumns['approval_notes'])) {
            $setParts[] = 'approval_notes = ?';
            $setParams[] = 'Rejected by admin: ' . $reason;
        }
        if (isset($candidateColumns['updated_at'])) {
            $setParts[] = 'updated_at = NOW()';
        }

        if (empty($setParts)) {
            return [
                'handled' => true,
                'status_code' => 500,
                'payload' => [
                    'success' => false,
                    'error' => 'Candidate record exists but cannot be updated to rejected in this schema'
                ]
            ];
        }

        $updateSql = 'UPDATE candidates SET ' . implode(', ', $setParts) . ' WHERE ' . $identifierColumn . ' = ?';
        $setParams[] = $lookupValue;
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($setParams);

        safeLogCandidateActivity($pdo, $candidateId, 'rejection', 'Candidate rejected from legacy candidates table. Reason: ' . $reason);

        return [
            'handled' => true,
            'status_code' => 200,
            'payload' => [
                'success' => true,
                'message' => 'Candidate rejected successfully'
            ]
        ];
    } catch (Throwable $e) {
        error_log('Legacy candidate rejection failed: ' . $e->getMessage());
        return ['handled' => false];
    }
}

function handleRejectCandidate(PDO $pdo): void {
    $data = getJsonInput();
    $candidateId = trim((string)($data['candidate_id'] ?? ''));
    $reason = trim((string)($data['reason'] ?? 'No reason provided'));

    if ($candidateId === '') {
        sendJson(['success' => false, 'error' => 'Candidate ID required'], 400);
    }

    $registrationExists = false;
    try {
        $registrationExistsStmt = $pdo->prepare('SELECT candidate_id FROM candidate_registrations WHERE candidate_id = ? LIMIT 1');
        $registrationExistsStmt->execute([$candidateId]);
        $registrationExists = (bool)$registrationExistsStmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Registration table may not exist in older deployments.
        error_log('Reject candidate registration lookup skipped: ' . $e->getMessage());
    }

    if (!$registrationExists) {
        $legacyRejection = tryRejectCandidateFromLegacyTable($pdo, $candidateId, $reason);
        if (!empty($legacyRejection['handled'])) {
            sendJson(
                $legacyRejection['payload'],
                (int)($legacyRejection['status_code'] ?? 200)
            );
        }

        sendJson(['success' => false, 'error' => 'Candidate not found'], 404);
    }

    try {
        $pdo->beginTransaction();

        $rejectRegistration = $pdo->prepare(
            "UPDATE candidate_registrations
             SET verification_status = 'rejected', updated_at = NOW()
             WHERE candidate_id = ?"
        );
        $rejectRegistration->execute([$candidateId]);

        $candidateColumns = getTableColumns($pdo, 'candidates');
        if (isset($candidateColumns['candidate_code']) && isset($candidateColumns['status'])) {
            $rejectBallot = $pdo->prepare(
                "UPDATE candidates
                 SET status = 'rejected', approval_notes = ?, updated_at = NOW()
                 WHERE candidate_code = ?"
            );
            $rejectBallot->execute(['Rejected by admin: ' . $reason, $candidateId]);
        } elseif (isset($candidateColumns['candidate_id']) && isset($candidateColumns['verification_status'])) {
            $rejectBallot = $pdo->prepare(
                "UPDATE candidates
                 SET verification_status = 'rejected', updated_at = NOW()
                 WHERE candidate_id = ?"
            );
            $rejectBallot->execute([$candidateId]);

            if (isset($candidateColumns['rejected_reason'])) {
                $rejectReason = $pdo->prepare(
                    'UPDATE candidates SET rejected_reason = ? WHERE candidate_id = ?'
                );
                $rejectReason->execute([$reason, $candidateId]);
            }
        }

        safeLogCandidateActivity($pdo, $candidateId, 'rejection', 'Candidate rejected. Reason: ' . $reason);

        $pdo->commit();

        sendJson([
            'success' => true,
            'message' => 'Candidate rejected successfully'
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Reject candidate error: ' . $e->getMessage());
        sendJson(['success' => false, 'error' => 'Rejection failed'], 500);
    }
}

function handleProcessPayment(PDO $pdo): void {
    $data = getJsonInput();
    $candidateId = trim((string)($data['candidate_id'] ?? ''));
    $transactionId = trim((string)($data['transaction_id'] ?? ('MANUAL-' . time())));

    if ($candidateId === '') {
        sendJson(['success' => false, 'error' => 'Candidate ID required'], 400);
    }

    $stmt = $pdo->prepare('SELECT candidate_id FROM candidate_registrations WHERE candidate_id = ? LIMIT 1');
    $stmt->execute([$candidateId]);
    if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
        sendJson(['success' => false, 'error' => 'Candidate not found'], 404);
    }

    try {
        $pdo->beginTransaction();

        $update = $pdo->prepare(
            "UPDATE candidate_registrations
             SET payment_status = 'completed', updated_at = NOW()
             WHERE candidate_id = ?"
        );
        $update->execute([$candidateId]);

        safeLogCandidateActivity(
            $pdo,
            $candidateId,
            'payment',
            'Payment marked as completed by admin. Transaction ID: ' . $transactionId
        );

        $pdo->commit();

        sendJson([
            'success' => true,
            'message' => 'Payment processed successfully'
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Process payment error: ' . $e->getMessage());
        sendJson(['success' => false, 'error' => 'Payment processing failed'], 500);
    }
}

function handleGetCandidatesStats(PDO $pdo): void {
    try {
        $totalCandidates = 0;
        $pendingVerification = 0;
        $verifiedCandidates = 0;
        $rejectedCandidates = 0;
        $paymentsCompleted = 0;
        $revenue = 0.0;

        $registrationColumns = getTableColumns($pdo, 'candidate_registrations');
        if (!empty($registrationColumns)) {
            $totalCandidates = (int)$pdo->query('SELECT COUNT(*) FROM candidate_registrations')->fetchColumn();
            $pendingVerification = (int)$pdo->query("SELECT COUNT(*) FROM candidate_registrations WHERE verification_status = 'pending'")->fetchColumn();
            $verifiedCandidates = (int)$pdo->query("SELECT COUNT(*) FROM candidate_registrations WHERE verification_status = 'verified'")->fetchColumn();
            $rejectedCandidates = (int)$pdo->query("SELECT COUNT(*) FROM candidate_registrations WHERE verification_status = 'rejected'")->fetchColumn();
            $paymentsCompleted = (int)$pdo->query("SELECT COUNT(*) FROM candidate_registrations WHERE payment_status = 'completed'")->fetchColumn();
            $revenueStmt = $pdo->query("SELECT COALESCE(SUM(registration_fee), 0) FROM candidate_registrations WHERE payment_status = 'completed'");
            $revenue = (float)$revenueStmt->fetchColumn();
        } else {
            $fallbackCandidates = getCandidatesFromBallotTable($pdo, 'all', '');
            $totalCandidates = count($fallbackCandidates);

            foreach ($fallbackCandidates as $candidate) {
                $statusValue = strtolower((string)($candidate['verification_status'] ?? 'pending'));
                if ($statusValue === 'verified') {
                    $verifiedCandidates++;
                } elseif ($statusValue === 'rejected') {
                    $rejectedCandidates++;
                } else {
                    $pendingVerification++;
                }

                if (strtolower((string)($candidate['payment_status'] ?? '')) === 'completed') {
                    $paymentsCompleted++;
                }
            }
        }

        $approvedInElections = 0;

        $candidateColumns = getTableColumns($pdo, 'candidates');
        if (!empty($candidateColumns)) {
            if (isset($candidateColumns['status'])) {
                $approvedInElections = (int)$pdo->query("SELECT COUNT(*) FROM candidates WHERE status = 'approved'")->fetchColumn();
            } elseif (isset($candidateColumns['verification_status'])) {
                $approvedInElections = (int)$pdo->query("SELECT COUNT(*) FROM candidates WHERE verification_status = 'verified'")->fetchColumn();
            } else {
                $approvedInElections = (int)$pdo->query('SELECT COUNT(*) FROM candidates')->fetchColumn();
            }
        }

        sendJson([
            'success' => true,
            'data' => [
                'total_candidates' => $totalCandidates,
                'pending_verification' => $pendingVerification,
                'verified_candidates' => $verifiedCandidates,
                'rejected_candidates' => $rejectedCandidates,
                'payments_completed' => $paymentsCompleted,
                'approved_in_elections' => $approvedInElections,
                'revenue_collected' => $revenue
            ]
        ]);
    } catch (Throwable $e) {
        error_log('Get candidate stats error: ' . $e->getMessage());
        sendJson(['success' => false, 'error' => 'Failed to get stats'], 500);
    }
}

function handleGetPublicCandidates(PDO $pdo): void {
    $data = getJsonInput();
    $requestedElectionId = isset($data['election_id']) && is_numeric($data['election_id'])
        ? (int)$data['election_id']
        : null;

    $electionId = getPrimaryElectionId($pdo, $requestedElectionId);

    if (!$electionId) {
        sendJson([
            'success' => true,
            'data' => [],
            'count' => 0,
            'election_id' => null
        ]);
    }

    $candidateColumns = getTableColumns($pdo, 'candidates');
    $nameExpression = 'c.candidate_code';
    if (isset($candidateColumns['full_name']) && isset($candidateColumns['candidate_name'])) {
        $nameExpression = "COALESCE(NULLIF(TRIM(c.full_name), ''), NULLIF(TRIM(c.candidate_name), ''), c.candidate_code)";
    } elseif (isset($candidateColumns['full_name'])) {
        $nameExpression = "COALESCE(NULLIF(TRIM(c.full_name), ''), c.candidate_code)";
    } elseif (isset($candidateColumns['candidate_name'])) {
        $nameExpression = "COALESCE(NULLIF(TRIM(c.candidate_name), ''), c.candidate_code)";
    }

    $query = "
        SELECT
            c.id AS candidate_id,
            c.candidate_code,
            c.election_id,
            c.position_id,
            {$nameExpression} AS candidate_name,
            {$nameExpression} AS full_name,
            c.party,
            c.party_symbol,
            c.biography,
            c.manifesto,
            c.photo_url,
            c.display_order,
            p.title AS position_title,
            e.title AS election_title
        FROM candidates c
        INNER JOIN elections e ON e.id = c.election_id
        LEFT JOIN positions p ON p.id = c.position_id
        WHERE c.status = 'approved' AND c.election_id = ?
        ORDER BY c.display_order ASC, c.id ASC
    ";

    $stmt = $pdo->prepare($query);
    $stmt->execute([$electionId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $candidates = [];
    foreach ($rows as $row) {
        $description = trim((string)($row['biography'] ?? ''));
        if ($description === '') {
            $description = trim((string)($row['manifesto'] ?? ''));
        }
        if ($description === '') {
            $description = 'Approved candidate in this election';
        }

        $displayName = trim((string)($row['candidate_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim((string)($row['full_name'] ?? ''));
        }
        if ($displayName === '') {
            $displayName = (string)($row['candidate_code'] ?? 'Candidate');
        }

        $candidates[] = [
            'candidate_id' => (int)$row['candidate_id'],
            'candidate_code' => $row['candidate_code'],
            'election_id' => (int)$row['election_id'],
            'position_id' => isset($row['position_id']) ? (int)$row['position_id'] : null,
            'position_title' => $row['position_title'] ?? 'General Candidate',
            'candidate_name' => $displayName,
            'full_name' => $displayName,
            'party' => $row['party'] ?? 'Independent',
            'symbol' => trim((string)($row['party_symbol'] ?? '')) !== ''
                ? $row['party_symbol']
                : generatePartySymbol($row['party'] ?? ''),
            'description' => $description,
            'photo_url' => $row['photo_url'] ?? null,
        ];
    }

    sendJson([
        'success' => true,
        'data' => $candidates,
        'count' => count($candidates),
        'election_id' => $electionId
    ]);
}
?>

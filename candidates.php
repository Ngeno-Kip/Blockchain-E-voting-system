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

if (empty($_SESSION['candidate_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

try {
    $db = new Database();
    $pdo = $db->connect();
    if (!$pdo) {
        throw new RuntimeException('Database connection failed');
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'get_stats':
            handleGetStats($pdo);
            break;

        case 'get_activity':
            handleGetActivity($pdo);
            break;

        case 'get_vote_results':
            handleGetVoteResults($pdo);
            break;

        case 'get_candidate_profile':
            handleGetProfile($pdo);
            break;

        default:
            respond(['success' => false, 'error' => 'Invalid action'], 400);
    }
} catch (Throwable $e) {
    error_log('candidates.php fatal: ' . $e->getMessage());
    respond(['success' => false, 'error' => 'Server error'], 500);
}

function getJsonInput(): array {
    $input = file_get_contents('php://input');
    if ($input === false || trim($input) === '') {
        return [];
    }

    $decoded = json_decode($input, true);
    return is_array($decoded) ? $decoded : [];
}

function respond(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        return (bool)$stmt->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        return false;
    }
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        return false;
    }
}

function getLatestCandidateRow(PDO $pdo, string $candidateCode): ?array {
    $stmt = $pdo->prepare(
        "SELECT id, election_id, position_id, full_name, party, status, approved_at, created_at
         FROM candidates
         WHERE candidate_code = ?
         ORDER BY (CASE WHEN status = 'approved' THEN 0 ELSE 1 END), id DESC
         LIMIT 1"
    );
    $stmt->execute([$candidateCode]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function getCandidateRowIds(PDO $pdo, string $candidateCode): array {
    $stmt = $pdo->prepare('SELECT id FROM candidates WHERE candidate_code = ? ORDER BY id DESC');
    $stmt->execute([$candidateCode]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $ids = [];
    foreach ($rows as $row) {
        if (isset($row['id']) && is_numeric((string)$row['id'])) {
            $ids[] = (int)$row['id'];
        }
    }

    return $ids;
}

function getVerifiedVotersCount(PDO $pdo): int {
    if (!tableExists($pdo, 'voters')) {
        return 0;
    }

    if (tableHasColumn($pdo, 'voters', 'admin_verified')) {
        return (int)$pdo->query('SELECT COUNT(*) FROM voters WHERE admin_verified = 1')->fetchColumn();
    }

    if (tableHasColumn($pdo, 'voters', 'registration_status')) {
        return (int)$pdo->query("SELECT COUNT(*) FROM voters WHERE LOWER(registration_status) IN ('verified', 'approved')")->fetchColumn();
    }

    if (tableHasColumn($pdo, 'voters', 'is_verified')) {
        return (int)$pdo->query('SELECT COUNT(*) FROM voters WHERE is_verified = 1')->fetchColumn();
    }

    return (int)$pdo->query('SELECT COUNT(*) FROM voters')->fetchColumn();
}

function getBlockchainBlocksCount(PDO $pdo): int {
    if (tableExists($pdo, 'blockchain_blocks')) {
        try {
            return (int)$pdo->query('SELECT COUNT(*) FROM blockchain_blocks')->fetchColumn();
        } catch (Throwable $e) {
            // Continue to synthetic fallback.
        }
    }

    if (!tableExists($pdo, 'votes')) {
        return 0;
    }

    if (tableHasColumn($pdo, 'votes', 'submitted_at')) {
        try {
            return (int)$pdo->query('SELECT COUNT(DISTINCT DATE(submitted_at)) FROM votes')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    if (tableHasColumn($pdo, 'votes', 'timestamp')) {
        try {
            return (int)$pdo->query('SELECT COUNT(DISTINCT DATE(`timestamp`)) FROM votes')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    return 0;
}

function handleGetStats(PDO $pdo): void {
    $data = getJsonInput();
    $candidateCode = trim((string)($data['candidate_id'] ?? $_SESSION['candidate_id']));

    $totalVotes = 0;
    $candidateRowIds = getCandidateRowIds($pdo, $candidateCode);

    if (!empty($candidateRowIds)) {
        $placeholders = implode(',', array_fill(0, count($candidateRowIds), '?'));
        $voteQuery = "SELECT COUNT(*) FROM votes WHERE candidate_id IN ($placeholders)";
        $stmt = $pdo->prepare($voteQuery);
        foreach ($candidateRowIds as $index => $candidateRowId) {
            $stmt->bindValue($index + 1, $candidateRowId, PDO::PARAM_INT);
        }
        $stmt->execute();
        $totalVotes = (int)$stmt->fetchColumn();
    }

    $totalVoters = getVerifiedVotersCount($pdo);

    $votesCast = 0;
    try {
        $votesCast = (int)$pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
    } catch (Throwable $e) {
        $votesCast = 0;
    }

    $blockchainBlocks = getBlockchainBlocksCount($pdo);

    $votesByCandidate = [];
    try {
        $votesByCandidateStmt = $pdo->query(
            "SELECT c.full_name AS candidate_name, COUNT(v.id) AS vote_count
             FROM candidates c
             LEFT JOIN votes v ON v.candidate_id = c.id
             WHERE c.status = 'approved'
             GROUP BY c.id, c.full_name
             ORDER BY vote_count DESC"
        );
        $votesByCandidate = $votesByCandidateStmt ? $votesByCandidateStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        $votesByCandidate = [];
    }

    respond([
        'success' => true,
        'data' => [
            'total_votes' => $totalVotes,
            'total_voters' => $totalVoters,
            'votes_cast' => $votesCast,
            'blockchain_blocks' => $blockchainBlocks,
            'votes_by_candidate' => $votesByCandidate
        ]
    ]);
}

function handleGetActivity(PDO $pdo): void {
    $stmt = $pdo->prepare(
        'SELECT action AS type, description, created_at AS timestamp
         FROM candidate_activity_log
         WHERE candidate_id = ?
         ORDER BY created_at DESC
         LIMIT 10'
    );
    $stmt->execute([$_SESSION['candidate_id']]);

    respond([
        'success' => true,
        'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)
    ]);
}

function handleGetVoteResults(PDO $pdo): void {
    $stmt = $pdo->query(
        "SELECT c.full_name AS name, c.party, COUNT(v.id) AS votes
         FROM candidates c
         LEFT JOIN votes v ON v.candidate_id = c.id
         WHERE c.status = 'approved'
         GROUP BY c.id, c.full_name, c.party
         ORDER BY votes DESC"
    );

    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $totalVotes = (int)$pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();

    respond([
        'success' => true,
        'data' => [
            'candidates' => $candidates,
            'total_votes' => $totalVotes
        ]
    ]);
}

function handleGetProfile(PDO $pdo): void {
    $candidateCode = $_SESSION['candidate_id'];

    $profileStmt = $pdo->prepare(
        'SELECT candidate_id, full_name, email, phone,
                date_of_birth, party, has_bsc_degree, good_conduct,
                campaign_vision, experience, verification_status,
                payment_status, created_at
         FROM candidate_registrations
         WHERE candidate_id = ?
         LIMIT 1'
    );
    $profileStmt->execute([$candidateCode]);
    $profile = $profileStmt->fetch(PDO::FETCH_ASSOC);

    if (!$profile) {
        respond(['success' => false, 'error' => 'Candidate not found'], 404);
    }

    $placementStmt = $pdo->prepare(
        'SELECT c.id, c.election_id, c.position_id, c.status, c.approved_at,
                e.title AS election_title, p.title AS position_title
         FROM candidates c
         LEFT JOIN elections e ON e.id = c.election_id
         LEFT JOIN positions p ON p.id = c.position_id
         WHERE c.candidate_code = ?
         ORDER BY c.id DESC
         LIMIT 1'
    );
    $placementStmt->execute([$candidateCode]);
    $profile['ballot_entry'] = $placementStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!empty($profile['date_of_birth'])) {
        $dob = new DateTime($profile['date_of_birth']);
        $today = new DateTime();
        $profile['age'] = $today->diff($dob)->y;
    } else {
        $profile['age'] = null;
    }

    respond([
        'success' => true,
        'data' => $profile
    ]);
}
?>

<?php
require_once '../config/database.php';
require_once '../core/Cryptography.php';
require_once '../core/Blockchain.php';
require_once '../core/Validator.php';

header("Content-Type: application/json");
session_start();

class AdminAPI {
    private $db;
    private $crypto;
    
     public function __construct() {
        $this->db = (new Database())->connect();
        $this->crypto = new Cryptography();
        $this->syncElectionStatuses();
    }

    private function tableExists($table) {
        try {
            $stmt = $this->db->prepare("SHOW TABLES LIKE :table_name");
            $stmt->bindValue(":table_name", $table);
            $stmt->execute();
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function hasColumn($table, $column) {
        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `$table` LIKE :column_name");
            $stmt->bindValue(":column_name", $column);
            $stmt->execute();
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function normalizeBoolean($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return ((int)$value) === 1;
        }
        $stringValue = strtolower(trim((string)$value));
        return in_array($stringValue, ['1', 'true', 'yes', 'on'], true);
    }

    private function getElectionDateTimeExpression($dateColumn, $timeColumn) {
        $hasDateColumn = $this->hasColumn('elections', $dateColumn);
        if (!$hasDateColumn) {
            return null;
        }

        $hasTimeColumn = $this->hasColumn('elections', $timeColumn);
        if ($hasTimeColumn) {
            return "TIMESTAMP(`{$dateColumn}`, `{$timeColumn}`)";
        }

        return "`{$dateColumn}`";
    }

    private function syncElectionStatuses() {
        try {
            if (!$this->tableExists('elections') || !$this->hasColumn('elections', 'status')) {
                return;
            }

            $startExpression = $this->getElectionDateTimeExpression('start_date', 'start_time');
            $endExpression = $this->getElectionDateTimeExpression('end_date', 'end_time');
            if ($startExpression === null || $endExpression === null) {
                return;
            }

            // Auto-end elections that have reached their configured end date/time.
            $this->db->exec("
                UPDATE elections
                SET status = 'completed'
                WHERE status NOT IN ('completed', 'cancelled')
                  AND {$endExpression} < NOW()
            ");

            // Auto-start elections once their start date/time is reached.
            $this->db->exec("
                UPDATE elections
                SET status = 'active'
                WHERE status IN ('scheduled', 'draft')
                  AND {$startExpression} <= NOW()
                  AND {$endExpression} >= NOW()
            ");

            // If an election is marked active before its start time, keep it as upcoming
            // unless early voting is explicitly enabled.
            $earlyVotingCondition = $this->hasColumn('elections', 'allow_early_voting')
                ? '(allow_early_voting = 0 OR allow_early_voting IS NULL)'
                : '1=1';
            $this->db->exec("
                UPDATE elections
                SET status = 'scheduled'
                WHERE status = 'active'
                  AND {$startExpression} > NOW()
                  AND {$earlyVotingCondition}
            ");

            // Keep future draft elections visible as upcoming.
            $this->db->exec("
                UPDATE elections
                SET status = 'scheduled'
                WHERE status = 'draft'
                  AND {$startExpression} > NOW()
            ");
        } catch (PDOException $e) {
            error_log('Election status sync error: ' . $e->getMessage());
        }
    }

    // Create new election
    public function createElection($data) {
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }

        $adminRole = $_SESSION['admin_role'] ?? '';
        if ($adminRole !== 'super_admin' && $adminRole !== 'election_officer') {
            return $this->errorResponse("Unauthorized");
        }

        $validation = Validator::validateElection($data);
        if (!$validation['is_valid']) {
            return $this->errorResponse("Validation failed", $validation['errors']);
        }

        $data = Validator::sanitize($data);

        try {
            $title = $data['election_name'];
            $description = isset($data['description']) ? $data['description'] : '';
            $startTimestamp = strtotime($data['start_date']);
            $endTimestamp = strtotime($data['end_date']);

            if ($startTimestamp === false || $endTimestamp === false) {
                return $this->errorResponse("Invalid election dates");
            }

            $electionCode = 'ELEC-' . strtoupper(substr(md5($title . microtime(true)), 0, 8));
            $startDate = date('Y-m-d', $startTimestamp);
            $startTime = date('H:i:s', $startTimestamp);
            $endDate = date('Y-m-d', $endTimestamp);
            $endTime = date('H:i:s', $endTimestamp);
            $status = ($startTimestamp <= time()) ? 'active' : 'scheduled';
            $visibility = 'public';

            $query = "INSERT INTO elections (
                        election_code, title, description, start_date, start_time, end_date, end_time, status, visibility
                      ) VALUES (
                        :election_code, :title, :description, :start_date, :start_time, :end_date, :end_time, :status, :visibility
                      )";

            $stmt = $this->db->prepare($query);
            $stmt->bindValue(":election_code", $electionCode);
            $stmt->bindValue(":title", $title);
            $stmt->bindValue(":description", $description);
            $stmt->bindValue(":start_date", $startDate);
            $stmt->bindValue(":start_time", $startTime);
            $stmt->bindValue(":end_date", $endDate);
            $stmt->bindValue(":end_time", $endTime);
            $stmt->bindValue(":status", $status);
            $stmt->bindValue(":visibility", $visibility);

            if (!$stmt->execute()) {
                return $this->errorResponse("Failed to create election");
            }

            $election_id = $this->db->lastInsertId();

            try {
                $blockchain = new Blockchain();
                $blockchain->createGenesisBlock($election_id);
            } catch (Throwable $t) {
                error_log("Genesis block creation skipped: " . $t->getMessage());
            }

            $this->logAudit("CREATE_ELECTION", "Created election: " . $title);

            return $this->successResponse([
                "message" => "Election created successfully",
                "election_id" => $election_id
            ]);
        } catch (PDOException $e) {
            error_log("Create election error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Add candidate to election
    public function addCandidate($data) {
        // Check admin privileges
        if (!isset($_SESSION['admin_id']) || !in_array($_SESSION['admin_role'], ['super_admin', 'election_officer'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        $validation = Validator::validateCandidate($data);
        if (!$validation['is_valid']) {
            return $this->errorResponse("Validation failed", $validation['errors']);
        }
        
        $data = Validator::sanitize($data);
        
        try {
            $query = "INSERT INTO candidates (election_id, candidate_name, party, symbol) 
                     VALUES (:election_id, :name, :party, :symbol)";
            
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":election_id", $data['election_id']);
            $stmt->bindParam(":name", $data['candidate_name']);
            $stmt->bindParam(":party", $data['party'] ?? '');
            $stmt->bindParam(":symbol", $data['symbol'] ?? '');
            
            if ($stmt->execute()) {
                $candidate_id = $this->db->lastInsertId();
                
                $this->logAudit("ADD_CANDIDATE", 
                    "Added candidate: " . $data['candidate_name'] . " to election " . $data['election_id']);
                
                return $this->successResponse([
                    "message" => "Candidate added successfully",
                    "candidate_id" => $candidate_id
                ]);
            }
            
            return $this->errorResponse("Failed to add candidate");
            
        } catch(PDOException $e) {
            error_log("Add candidate error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
   // Get all elections
    public function getElections($data) {
        try {
            $this->syncElectionStatuses();
            $status = $data['status'] ?? null;
            $isAdmin = isset($_SESSION['admin_id']);
            
            $query = "SELECT 
                        id AS election_id,
                        election_code,
                        title AS election_name,
                        description,
                        CONCAT(start_date, ' ', start_time) AS start_date,
                        CONCAT(end_date, ' ', end_time) AS end_date,
                        CASE
                            WHEN status = 'scheduled' THEN 'upcoming'
                            WHEN status = 'active' THEN 'ongoing'
                            WHEN status = 'draft' THEN 'upcoming'
                            WHEN status = 'completed' THEN 'completed'
                            ELSE status
                        END AS status,
                        visibility,
                        created_at
                      FROM elections";
            $conditions = [];
            if ($status) {
                $conditions[] = "status = :status";
            }
            if (!$isAdmin) {
                $conditions[] = "visibility = 'public'";
            }
            if (!empty($conditions)) {
                $query .= " WHERE " . implode(" AND ", $conditions);
            }
            $query .= " ORDER BY created_at DESC";
            
            $stmt = $this->db->prepare($query);
            if ($status) {
                switch ($status) {
                    case 'incoming':
                    case 'upcoming':
                        $dbStatus = 'scheduled';
                        break;
                    case 'ongoing':
                        $dbStatus = 'active';
                        break;
                    case 'completed':
                        $dbStatus = 'completed';
                        break;
                    default:
                        $dbStatus = $status;
                        break;
                }
                $stmt->bindParam(":status", $dbStatus);
            }
            $stmt->execute();
            $elections = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Get candidate count for each election
            foreach ($elections as &$election) {
                $query = "SELECT COUNT(*) as candidate_count FROM candidates WHERE election_id = :election_id";
                if (!$isAdmin) {
                    $query .= " AND status = 'approved'";
                }
                $stmt2 = $this->db->prepare($query);
                $stmt2->bindParam(":election_id", $election['election_id']);
                $stmt2->execute();
                $count = $stmt2->fetch(PDO::FETCH_ASSOC);
                $election['candidate_count'] = $count['candidate_count'];
            }
            
            return $this->successResponse([
                "elections" => $elections,
                "count" => count($elections)
            ]);
            
        } catch(PDOException $e) {
            error_log("Get elections error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Get all voters
    public function getVoters($data) {
        // Check admin privileges
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        try {
            $search = $data['search'] ?? '';
            
            if (!empty($search)) {
                // Search by voter_id, full_name, or email
                $query = "SELECT voter_id, full_name, email, registered_at as registration_date, admin_verified as is_verified, has_voted 
                         FROM voters 
                         WHERE voter_id LIKE :search OR full_name LIKE :search OR email LIKE :search 
                         ORDER BY registered_at DESC";
                
                $stmt = $this->db->prepare($query);
                $searchTerm = "%$search%";
                $stmt->bindParam(":search", $searchTerm);
            } else {
                // Get all voters
                $query = "SELECT voter_id, full_name, email, registered_at as registration_date, admin_verified as is_verified, has_voted 
                         FROM voters ORDER BY registered_at DESC";
                
                $stmt = $this->db->prepare($query);
            }
            
            $stmt->execute();
            
            $voters = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            return $this->successResponse([
                "voters" => $voters,
                "count" => count($voters)
            ]);
            
        } catch(PDOException $e) {
            error_log("Get voters error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Start election
      public function startElection($data) {
        // Check admin privileges
        if (!isset($_SESSION['admin_id']) || !in_array($_SESSION['admin_role'], ['super_admin', 'election_officer'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        if (!isset($data['election_id']) || !is_numeric($data['election_id'])) {
            return $this->errorResponse("Valid election ID required");
        }
        
            try {
            $query = "UPDATE elections SET status = 'active' WHERE id = :election_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":election_id", $data['election_id']);
            
            if ($stmt->execute()) {
                $this->logAudit("START_ELECTION", "Started election ID: " . $data['election_id']);
                
                return $this->successResponse([
                    "message" => "Election started successfully"
                ]);
            }
            
            return $this->errorResponse("Failed to start election");
            
        } catch(PDOException $e) {
            error_log("Start election error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // End election
   public function endElection($data) {
        // Check admin privileges
        if (!isset($_SESSION['admin_id']) || !in_array($_SESSION['admin_role'], ['super_admin', 'election_officer'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        if (!isset($data['election_id']) || !is_numeric($data['election_id'])) {
            return $this->errorResponse("Valid election ID required");
        }
        
              try {
            $query = "UPDATE elections 
                     SET status = 'completed', end_date = CURDATE(), end_time = CURTIME()
                     WHERE id = :election_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":election_id", $data['election_id']);
            
            if ($stmt->execute()) {
                $this->logAudit("END_ELECTION", "Ended election ID: " . $data['election_id']);
                
                return $this->successResponse([
                    "message" => "Election ended successfully"
                ]);
            }
            
            return $this->errorResponse("Failed to end election");
            
        } catch(PDOException $e) {
            error_log("End election error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Get blockchain statistics
    public function getBlockchainStats() {
        // Check admin privileges
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        try {
            $totalBlocks = 0;
            $totalTransactions = 0;
            $latestBlock = null;
            $dailyStats = [];

            if ($this->tableExists('blockchain_blocks') && $this->tableExists('transactions')) {
                $query = "SELECT COUNT(*) as total_blocks FROM blockchain_blocks";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $blocks = $stmt->fetch(PDO::FETCH_ASSOC);
                $totalBlocks = (int)($blocks['total_blocks'] ?? 0);

                $query = "SELECT COUNT(*) as total_transactions FROM transactions";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $transactions = $stmt->fetch(PDO::FETCH_ASSOC);
                $totalTransactions = (int)($transactions['total_transactions'] ?? 0);

                $query = "SELECT * FROM blockchain_blocks ORDER BY block_id DESC LIMIT 1";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $latestBlock = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $query = "SELECT DATE(timestamp) as date, COUNT(*) as count 
                         FROM transactions 
                         GROUP BY DATE(timestamp) 
                         ORDER BY date DESC 
                         LIMIT 7";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $dailyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($this->tableExists('votes')) {
                $query = "SELECT COUNT(*) as total_votes FROM votes";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $totalTransactions = (int)($stmt->fetch(PDO::FETCH_ASSOC)['total_votes'] ?? 0);

                $query = "SELECT COUNT(DISTINCT DATE(submitted_at)) as synthetic_blocks FROM votes";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $totalBlocks = (int)($stmt->fetch(PDO::FETCH_ASSOC)['synthetic_blocks'] ?? 0);

                $query = "SELECT DATE(submitted_at) as block_date, COUNT(*) as tx_count, MAX(submitted_at) as last_tx_time
                         FROM votes
                         GROUP BY DATE(submitted_at)
                         ORDER BY block_date DESC
                         LIMIT 1";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $latestVoteGroup = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($latestVoteGroup) {
                    $syntheticHash = hash('sha256', ($latestVoteGroup['block_date'] ?? '') . '|' . ($latestVoteGroup['tx_count'] ?? 0));
                    $latestBlock = [
                        'block_id' => $totalBlocks,
                        'block_hash' => $syntheticHash,
                        'timestamp' => $latestVoteGroup['last_tx_time'],
                        'transactions_count' => (int)($latestVoteGroup['tx_count'] ?? 0),
                        'synthetic' => true
                    ];
                }

                $query = "SELECT DATE(submitted_at) as date, COUNT(*) as count
                         FROM votes
                         GROUP BY DATE(submitted_at)
                         ORDER BY date DESC
                         LIMIT 7";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $dailyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            
            return $this->successResponse([
                "blockchain_stats" => [
                    "total_blocks" => $totalBlocks,
                    "total_transactions" => $totalTransactions,
                    "latest_block" => $latestBlock,
                    "daily_stats" => $dailyStats
                ]
            ]);
            
        } catch(PDOException $e) {
            error_log("Get blockchain stats error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Get audit logs
    public function getAuditLogs($data) {
        // Check admin privileges
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }
        
        try {
            $limit = min($data['limit'] ?? 100, 1000);
            $offset = $data['offset'] ?? 0;

            $dateFilter = trim((string)($data['date'] ?? ''));

            $logs = [];
            if ($this->tableExists('audit_logs')) {
                $query = "SELECT timestamp, user_id, action, description, ip_address
                         FROM audit_logs
                         WHERE 1=1";
                if ($dateFilter !== '') {
                    $query .= " AND DATE(timestamp) = :log_date";
                }
                $query .= " ORDER BY timestamp DESC LIMIT :limit OFFSET :offset";
                $stmt = $this->db->prepare($query);
                if ($dateFilter !== '') {
                    $stmt->bindValue(":log_date", $dateFilter);
                }
                $stmt->bindValue(":limit", (int)$limit, PDO::PARAM_INT);
                $stmt->bindValue(":offset", (int)$offset, PDO::PARAM_INT);
                $stmt->execute();
                $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($this->tableExists('audit_log')) {
                $query = "SELECT timestamp, user_id, action, description, ip_address
                         FROM audit_log
                         WHERE 1=1";
                if ($dateFilter !== '') {
                    $query .= " AND DATE(timestamp) = :log_date";
                }
                $query .= " ORDER BY timestamp DESC LIMIT :limit OFFSET :offset";
                $stmt = $this->db->prepare($query);
                if ($dateFilter !== '') {
                    $stmt->bindValue(":log_date", $dateFilter);
                }
                $stmt->bindValue(":limit", (int)$limit, PDO::PARAM_INT);
                $stmt->bindValue(":offset", (int)$offset, PDO::PARAM_INT);
                $stmt->execute();
                $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            
            return $this->successResponse([
                "logs" => $logs,
                "count" => count($logs)
            ]);
            
        } catch(PDOException $e) {
            error_log("Get audit logs error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Reset voter voting status (for testing)
    public function resetVoterStatus($data) {
        // Check admin privileges (super admin only)
        if (!isset($_SESSION['admin_id']) || $_SESSION['admin_role'] !== 'super_admin') {
            return $this->errorResponse("Unauthorized");
        }
        
        if (!isset($data['voter_id']) || empty($data['voter_id'])) {
            return $this->errorResponse("Voter ID required");
        }
        
        try {
            $query = "UPDATE voters SET has_voted = 0 WHERE voter_id = :voter_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":voter_id", $data['voter_id']);
            
            if ($stmt->execute()) {
                $this->logAudit("RESET_VOTER", "Reset voting status for: " . $data['voter_id']);
                
                return $this->successResponse([
                    "message" => "Voter status reset successfully"
                ]);
            }
            
            return $this->errorResponse("Failed to reset voter status");
            
        } catch(PDOException $e) {
            error_log("Reset voter status error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }

    public function getResults($data) {
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }

        try {
            $requestedElectionId = isset($data['election_id']) && is_numeric($data['election_id'])
                ? (int)$data['election_id']
                : null;

            $election = null;
            if ($requestedElectionId) {
                $stmt = $this->db->prepare("SELECT id, title, status, start_date, start_time, end_date, end_time FROM elections WHERE id = :id LIMIT 1");
                $stmt->bindValue(":id", $requestedElectionId, PDO::PARAM_INT);
                $stmt->execute();
                $election = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if (!$election) {
                $stmt = $this->db->query("SELECT id, title, status, start_date, start_time, end_date, end_time FROM elections WHERE status = 'active' ORDER BY id DESC LIMIT 1");
                $election = $stmt ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: null) : null;
            }

            if (!$election) {
                $stmt = $this->db->query("SELECT id, title, status, start_date, start_time, end_date, end_time FROM elections ORDER BY id DESC LIMIT 1");
                $election = $stmt ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: null) : null;
            }

            if (!$election) {
                return $this->successResponse([
                    "election" => null,
                    "summary" => [
                        "total_votes" => 0,
                        "total_candidates" => 0,
                        "turnout_rate" => 0
                    ],
                    "candidates" => [],
                    "trend" => []
                ]);
            }

            $electionId = (int)$election['id'];

            $candidateStatusFilter = "c.status = 'approved'";
            $statusCheckStmt = $this->db->prepare("SELECT COUNT(*) AS approved_count FROM candidates c WHERE c.election_id = :election_id AND c.status = 'approved'");
            $statusCheckStmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $statusCheckStmt->execute();
            $approvedCount = (int)($statusCheckStmt->fetch(PDO::FETCH_ASSOC)['approved_count'] ?? 0);
            if ($approvedCount === 0) {
                $candidateStatusFilter = "1=1";
            }

            $candidateQuery = "
                SELECT
                    c.id AS candidate_id,
                    c.full_name AS candidate_name,
                    COALESCE(c.party, 'Independent') AS party,
                    COUNT(v.id) AS votes
                FROM candidates c
                LEFT JOIN votes v
                    ON v.candidate_id = c.id
                    AND v.election_id = c.election_id
                WHERE c.election_id = :election_id
                  AND $candidateStatusFilter
                GROUP BY c.id, c.full_name, c.party
                ORDER BY votes DESC, c.full_name ASC
            ";
            $stmt = $this->db->prepare($candidateQuery);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->execute();
            $candidateRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $votesQuery = "SELECT COUNT(*) AS total_votes FROM votes WHERE election_id = :election_id";
            $stmt = $this->db->prepare($votesQuery);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->execute();
            $totalVotes = (int)($stmt->fetch(PDO::FETCH_ASSOC)['total_votes'] ?? 0);

            $voterCountQuery = "SELECT COUNT(*) AS voters_count FROM voters WHERE admin_verified = 1";
            $stmt = $this->db->query($voterCountQuery);
            $verifiedVoters = (int)($stmt ? ($stmt->fetch(PDO::FETCH_ASSOC)['voters_count'] ?? 0) : 0);
            $turnoutRate = $verifiedVoters > 0 ? round(($totalVotes / $verifiedVoters) * 100, 2) : 0;

            $candidates = [];
            foreach ($candidateRows as $row) {
                $candidateVotes = (int)$row['votes'];
                $candidates[] = [
                    "candidate_id" => (int)$row['candidate_id'],
                    "candidate_name" => $row['candidate_name'],
                    "party" => $row['party'],
                    "votes" => $candidateVotes,
                    "percentage" => $totalVotes > 0 ? round(($candidateVotes / $totalVotes) * 100, 2) : 0
                ];
            }

            $trendQuery = "
                SELECT DATE_FORMAT(submitted_at, '%Y-%m-%d %H:00:00') AS bucket, COUNT(*) AS votes
                FROM votes
                WHERE election_id = :election_id
                GROUP BY bucket
                ORDER BY bucket ASC
            ";
            $stmt = $this->db->prepare($trendQuery);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->execute();
            $trendRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $trend = [];
            $cumulative = 0;
            foreach ($trendRows as $row) {
                $bucketVotes = (int)($row['votes'] ?? 0);
                $cumulative += $bucketVotes;
                $trend[] = [
                    "label" => $row['bucket'],
                    "votes" => $bucketVotes,
                    "cumulative_votes" => $cumulative
                ];
            }

            return $this->successResponse([
                "election" => [
                    "election_id" => $electionId,
                    "title" => $election['title'],
                    "status" => $election['status'],
                    "start_at" => ($election['start_date'] ?? '') . ' ' . ($election['start_time'] ?? ''),
                    "end_at" => ($election['end_date'] ?? '') . ' ' . ($election['end_time'] ?? '')
                ],
                "summary" => [
                    "total_votes" => $totalVotes,
                    "total_candidates" => count($candidates),
                    "verified_voters" => $verifiedVoters,
                    "turnout_rate" => $turnoutRate
                ],
                "candidates" => $candidates,
                "trend" => $trend
            ]);
        } catch (PDOException $e) {
            error_log("Get results error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }

    public function getTransactions($data) {
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }

        if (!$this->tableExists('votes')) {
            return $this->successResponse([
                "transactions" => [],
                "count" => 0
            ]);
        }

        try {
            $limit = min((int)($data['limit'] ?? 100), 500);
            if ($limit <= 0) {
                $limit = 100;
            }
            $offset = max((int)($data['offset'] ?? 0), 0);
            $search = trim((string)($data['search'] ?? ''));
            $electionId = isset($data['election_id']) && is_numeric($data['election_id']) ? (int)$data['election_id'] : null;
            $verifiedByAdminExpression = $this->hasColumn('votes', 'verified_by_admin')
                ? "COALESCE(v.verified_by_admin, 0)"
                : "0";

            $query = "
                SELECT
                    v.id AS transaction_id,
                    v.vote_uid,
                    v.vote_hash,
                    v.election_id,
                    e.title AS election_name,
                    v.position_id,
                    p.title AS position_title,
                    v.candidate_id,
                    COALESCE(c.full_name, v.write_in_name, 'N/A') AS candidate_name,
                    v.submitted_at AS timestamp,
                    {$verifiedByAdminExpression} AS verified_by_admin,
                    CASE WHEN v.id IS NOT NULL THEN 1 ELSE 0 END AS voter_verified
                FROM votes v
                LEFT JOIN elections e ON e.id = v.election_id
                LEFT JOIN positions p ON p.id = v.position_id
                LEFT JOIN candidates c ON c.id = v.candidate_id
                WHERE 1=1
            ";
            $params = [];

            if ($electionId !== null) {
                $query .= " AND v.election_id = :election_id";
                $params[':election_id'] = $electionId;
            }

            if ($search !== '') {
                $query .= " AND (v.vote_uid LIKE :search OR v.vote_hash LIKE :search OR COALESCE(c.full_name, '') LIKE :search OR COALESCE(e.title, '') LIKE :search)";
                $params[':search'] = '%' . $search . '%';
            }

            $query .= " ORDER BY v.submitted_at DESC LIMIT :limit OFFSET :offset";
            $stmt = $this->db->prepare($query);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->bindValue(":limit", $limit, PDO::PARAM_INT);
            $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return $this->successResponse([
                "transactions" => $rows,
                "count" => count($rows)
            ]);
        } catch (PDOException $e) {
            error_log("Get transactions error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }

    public function getSettings() {
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }

        $defaults = [
            "site_name" => "BlockVote Voting System",
            "support_email" => "support@blockvote.local",
            "auto_refresh_seconds" => 30,
            "allow_candidate_registration" => true,
            "show_live_results" => true,
            "maintenance_mode" => false
        ];

        if (!$this->tableExists('system_settings')) {
            return $this->successResponse([
                "settings" => $defaults
            ]);
        }

        try {
            $stmt = $this->db->query("SELECT setting_key, setting_value, data_type FROM system_settings");
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $settings = $defaults;

            foreach ($rows as $row) {
                $key = $row['setting_key'];
                $value = $row['setting_value'];
                $type = $row['data_type'] ?? 'string';

                if ($type === 'integer') {
                    $value = (int)$value;
                } elseif ($type === 'float') {
                    $value = (float)$value;
                } elseif ($type === 'boolean') {
                    $value = $this->normalizeBoolean($value);
                } elseif ($type === 'json') {
                    $decoded = json_decode((string)$value, true);
                    $value = $decoded !== null ? $decoded : $value;
                }

                $settings[$key] = $value;
            }

            return $this->successResponse([
                "settings" => $settings
            ]);
        } catch (PDOException $e) {
            error_log("Get settings error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }

    public function saveSettings($data) {
        if (!isset($_SESSION['admin_id'])) {
            return $this->errorResponse("Unauthorized");
        }

        if (!$this->tableExists('system_settings')) {
            return $this->errorResponse("Settings table missing");
        }

        $settings = $data['settings'] ?? null;
        if (!is_array($settings) || empty($settings)) {
            return $this->errorResponse("Settings payload required");
        }

        try {
            $this->db->beginTransaction();

            $query = "
                INSERT INTO system_settings (setting_key, setting_value, data_type, category, is_public, updated_by)
                VALUES (:setting_key, :setting_value, :data_type, 'admin_dashboard', 0, NULL)
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    data_type = VALUES(data_type),
                    category = VALUES(category),
                    is_public = VALUES(is_public),
                    updated_by = VALUES(updated_by),
                    updated_at = CURRENT_TIMESTAMP
            ";
            $stmt = $this->db->prepare($query);

            foreach ($settings as $key => $value) {
                $dataType = 'string';
                $storedValue = $value;

                if (is_bool($value)) {
                    $dataType = 'boolean';
                    $storedValue = $value ? '1' : '0';
                } elseif (is_int($value)) {
                    $dataType = 'integer';
                    $storedValue = (string)$value;
                } elseif (is_float($value)) {
                    $dataType = 'float';
                    $storedValue = (string)$value;
                } elseif (is_array($value)) {
                    $dataType = 'json';
                    $storedValue = json_encode($value);
                }

                $stmt->bindValue(":setting_key", (string)$key);
                $stmt->bindValue(":setting_value", (string)$storedValue);
                $stmt->bindValue(":data_type", $dataType);
                $stmt->execute();
            }

            $this->db->commit();

            $this->logAudit("UPDATE_SETTINGS", "Updated admin dashboard settings");

            return $this->successResponse([
                "message" => "Settings saved successfully"
            ]);
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("Save settings error: " . $e->getMessage());
            return $this->errorResponse("Database error");
        }
    }
    
    // Helper methods
    private function logAudit($action, $description) {
        try {
            if ($this->tableExists('audit_logs')) {
                $query = "INSERT INTO audit_logs (user_id, action, description, ip_address, user_agent) 
                         VALUES (:user_id, :action, :description, :ip, :agent)";
                
                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":user_id", $_SESSION['admin_username'] ?? 'admin');
                $stmt->bindValue(":action", $action);
                $stmt->bindValue(":description", $description);
                $stmt->bindValue(":ip", $_SERVER['REMOTE_ADDR'] ?? 'unknown');
                $stmt->bindValue(":agent", $_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
                $stmt->execute();
            } elseif ($this->tableExists('audit_log')) {
                $query = "INSERT INTO audit_log (user_type, user_id, action, entity_type, entity_id, description, ip_address, user_agent, severity)
                         VALUES ('admin', NULL, :action, 'system', NULL, :description, :ip, :agent, 'info')";
                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":action", $action);
                $stmt->bindValue(":description", $description);
                $stmt->bindValue(":ip", $_SERVER['REMOTE_ADDR'] ?? 'unknown');
                $stmt->bindValue(":agent", $_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
                $stmt->execute();
            }
        } catch(PDOException $e) {
            // Silent fail for audit logs
        }
    }
    
    private function successResponse($data) {
        return json_encode([
            "success" => true,
            "data" => $data
        ], JSON_PRETTY_PRINT);
    }
    
    private function errorResponse($message, $errors = []) {
        $response = [
            "success" => false,
            "error" => $message
        ];
        
        if (!empty($errors)) {
            $response["errors"] = $errors;
        }
        
        return json_encode($response, JSON_PRETTY_PRINT);
    }
}

// Handle API request
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $api = new AdminAPI();
    $data = json_decode(file_get_contents("php://input"), true);
    
    $action = $_GET["action"] ?? "";
    
    switch ($action) {
        case "create_election":
            echo $api->createElection($data);
            break;
        case "add_candidate":
            echo $api->addCandidate($data);
            break;
        case "get_elections":
            echo $api->getElections($data);
            break;
        case "get_voters":
            echo $api->getVoters($data);
            break;
        case "start_election":
            echo $api->startElection($data);
            break;
        case "end_election":
            echo $api->endElection($data);
            break;
        case "get_blockchain_stats":
            echo $api->getBlockchainStats();
            break;
        case "get_transactions":
            echo $api->getTransactions($data);
            break;
        case "get_results":
            echo $api->getResults($data);
            break;
        case "get_audit_logs":
            echo $api->getAuditLogs($data);
            break;
        case "get_settings":
            echo $api->getSettings();
            break;
        case "save_settings":
            echo $api->saveSettings($data);
            break;
        case "reset_voter_status":
            echo $api->resetVoterStatus($data);
            break;
        default:
            echo json_encode([
                "success" => false, 
                "error" => "Invalid action"
            ], JSON_PRETTY_PRINT);
    }
}
?>

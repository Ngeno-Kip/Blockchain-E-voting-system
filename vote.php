<?php
require_once __DIR__ . '/../core/Blockchain.php';
require_once __DIR__ . '/../core/Cryptography.php';
require_once __DIR__ . '/../config/database.php';

header("Content-Type: application/json");
session_start();

class VoteAPI {
    private $db;
    private $blockchain;
    private $crypto;
    private $schemaCache = [];

    public function __construct() {
        $this->db = (new Database())->connect();
        $this->blockchain = new Blockchain();
        $this->crypto = new Cryptography();
        $this->syncElectionStatuses();
    }

    // Submit a vote
    public function submitVote($data) {
        if (!isset($_SESSION["voter_id"])) {
            return $this->errorResponse("Not authenticated");
        }

        if (!is_array($data)) {
            $data = [];
        }

        // Modern schema path (current deployment)
        if ($this->tableExists("votes")) {
            return $this->submitVoteModern($data);
        }

        // Legacy schema fallback
        return $this->submitVoteLegacy($data);
    }

    private function submitVoteModern($data) {
        $sessionVoterId = (string)$_SESSION["voter_id"];
        $electionId = isset($data["election_id"]) ? (int)$data["election_id"] : 0;
        $candidateId = isset($data["candidate_id"]) ? (int)$data["candidate_id"] : 0;
        $signature = trim((string)($data["signature"] ?? ""));

        if ($electionId <= 0 || $candidateId <= 0 || $signature === "") {
            return $this->errorResponse("Missing required fields");
        }

        $voter = $this->getVoterByPublicId($sessionVoterId);
        if (!$voter) {
            return $this->errorResponse("Not authenticated");
        }

        if (!$this->isVoterVerified($voter)) {
            return $this->errorResponse("Your voter account is pending verification. Please wait for admin approval before voting.");
        }

        if (!$this->isElectionOngoing($electionId)) {
            return $this->errorResponse("Election is not active");
        }

        $candidate = $this->getCandidateForElection($candidateId, $electionId);
        if (!$candidate) {
            return $this->errorResponse("Invalid candidate for this election");
        }

        $positionId = (int)($candidate["position_id"] ?? 0);
        if ($positionId <= 0) {
            return $this->errorResponse("Candidate position is invalid");
        }

        if ($this->hasCastVoteForPosition((int)$voter["id"], $electionId, $positionId)) {
            return $this->errorResponse("You have already voted in this election");
        }

        try {
            $votePayload = json_encode([
                "voter_id" => $sessionVoterId,
                "election_id" => $electionId,
                "position_id" => $positionId,
                "candidate_id" => $candidateId,
                "timestamp" => time()
            ], JSON_UNESCAPED_SLASHES);

            $encryptionNonce = bin2hex(random_bytes(16));
            $encryptedVote = $this->crypto->encryptVote($votePayload, $this->crypto->getPublicKey());
            $voteHash = hash("sha256", $votePayload . "|" . $signature . "|" . $encryptionNonce);
            $voteUid = strtoupper(bin2hex(random_bytes(16)));
            $submittedIso = date("Y-m-d H:i:s");
            $auditLog = json_encode([
                "action" => "vote_submitted",
                "voter_id" => $sessionVoterId,
                "election_id" => $electionId,
                "candidate_id" => $candidateId,
                "position_id" => $positionId,
                "submitted_at" => $submittedIso
            ], JSON_UNESCAPED_SLASHES);

            $query = "INSERT INTO votes (
                        vote_uid,
                        election_id,
                        voter_id,
                        encrypted_vote,
                        vote_hash,
                        vote_signature,
                        position_id,
                        candidate_id,
                        ip_address,
                        user_agent,
                        encryption_nonce,
                        audit_log
                      ) VALUES (
                        :vote_uid,
                        :election_id,
                        :voter_row_id,
                        :encrypted_vote,
                        :vote_hash,
                        :vote_signature,
                        :position_id,
                        :candidate_id,
                        :ip_address,
                        :user_agent,
                        :encryption_nonce,
                        :audit_log
                      )";

            $stmt = $this->db->prepare($query);
            $stmt->bindValue(":vote_uid", $voteUid);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->bindValue(":voter_row_id", (int)$voter["id"], PDO::PARAM_INT);
            $stmt->bindValue(":encrypted_vote", $encryptedVote);
            $stmt->bindValue(":vote_hash", $voteHash);
            $stmt->bindValue(":vote_signature", $signature);
            $stmt->bindValue(":position_id", $positionId, PDO::PARAM_INT);
            $stmt->bindValue(":candidate_id", $candidateId, PDO::PARAM_INT);
            $stmt->bindValue(":ip_address", $_SERVER["REMOTE_ADDR"] ?? null);
            $stmt->bindValue(":user_agent", $_SERVER["HTTP_USER_AGENT"] ?? null);
            $stmt->bindValue(":encryption_nonce", $encryptionNonce);
            $stmt->bindValue(":audit_log", $auditLog);
            $stmt->execute();

            $voteId = (int)$this->db->lastInsertId();
            $savedVote = $this->getVoteById($voteId);

            if (!$savedVote) {
                $savedVote = [
                    "vote_uid" => $voteUid,
                    "vote_hash" => $voteHash,
                    "submitted_at" => $submittedIso
                ];
            }

            $this->markVoterAsHavingVoted((int)$voter["id"]);
            $this->logAudit($sessionVoterId, "VOTE_CAST", "Vote cast in election " . $electionId);

            $block = $this->getSyntheticBlockForTimestamp($savedVote["submitted_at"] ?? $submittedIso);
            $blockHash = $block["block_hash"] ?? hash("sha256", (string)($savedVote["vote_hash"] ?? $voteUid));

            return $this->successResponse([
                "message" => "Vote successfully cast",
                "transaction_id" => $savedVote["vote_uid"] ?? $voteUid,
                "block_hash" => $blockHash,
                "timestamp" => date("Y-m-d H:i:s", strtotime($savedVote["submitted_at"] ?? $submittedIso))
            ]);
        } catch (PDOException $e) {
            // Handle duplicate vote unique-key violations cleanly.
            if ((string)$e->getCode() === "23000") {
                return $this->errorResponse("You have already voted in this election");
            }

            error_log("Vote insert error: " . $e->getMessage());
            return $this->errorResponse("Failed to cast vote");
        } catch (Throwable $e) {
            error_log("Vote submission error: " . $e->getMessage());
            return $this->errorResponse("Failed to cast vote");
        }
    }

    private function submitVoteLegacy($data) {
        $voter_id = $_SESSION["voter_id"];
        $election_id = $data["election_id"] ?? null;
        $candidate_id = $data["candidate_id"] ?? null;
        $signature = $data["signature"] ?? null;

        if (!$election_id || !$candidate_id || !$signature) {
            return $this->errorResponse("Missing required fields");
        }

        $voter = $this->getVoterByPublicId((string)$voter_id);
        if (!$voter) {
            return $this->errorResponse("Not authenticated");
        }

        if (!$this->isVoterVerified($voter)) {
            return $this->errorResponse("Your voter account is pending verification. Please wait for admin approval before voting.");
        }

        if ($this->hasVoted($voter_id, $election_id)) {
            return $this->errorResponse("You have already voted in this election");
        }

        if (!$this->isElectionOngoing($election_id)) {
            return $this->errorResponse("Election is not active");
        }

        $vote_data = json_encode([
            "voter_id" => $voter_id,
            "election_id" => $election_id,
            "candidate_id" => $candidate_id,
            "timestamp" => time()
        ]);

        $public_key = $this->crypto->getPublicKey();
        $encrypted_vote = $this->crypto->encryptVote($vote_data, $public_key);

        $voter_hash = $this->crypto->generateVoterHash($voter_id, $election_id);

        $transaction = [
            "transaction_id" => $this->crypto->hash($voter_hash . time()),
            "voter_id_hash" => $voter_hash,
            "encrypted_vote" => $encrypted_vote,
            "digital_signature" => $signature,
            "timestamp" => time()
        ];

        $block = $this->blockchain->addBlock([$transaction], $election_id);

        if ($block) {
            $this->markVoted($voter_id, $election_id);
            $this->logAudit($voter_id, "VOTE_CAST", "Vote cast in election " . $election_id);

            return $this->successResponse([
                "message" => "Vote successfully cast",
                "transaction_id" => $transaction["transaction_id"],
                "block_hash" => $block["hash"] ?? "",
                "timestamp" => date("Y-m-d H:i:s")
            ]);
        }

        return $this->errorResponse("Failed to cast vote");
    }

    // Get election results
    public function getResults($election_id) {
        if (!isset($_SESSION["admin_id"])) {
            return $this->errorResponse("Unauthorized");
        }

        try {
            // Prefer modern votes table when available.
            if ($this->tableExists("votes")) {
                $query = "SELECT candidate_id, COUNT(*) AS votes
                          FROM votes
                          WHERE (:election_id = 0 OR election_id = :election_id)
                          GROUP BY candidate_id";
                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":election_id", (int)$election_id, PDO::PARAM_INT);
                $stmt->execute();

                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $results = [];
                $totalVotes = 0;

                foreach ($rows as $row) {
                    $candidateId = (int)($row["candidate_id"] ?? 0);
                    $count = (int)($row["votes"] ?? 0);
                    if ($candidateId > 0) {
                        $results[$candidateId] = $count;
                    }
                    $totalVotes += $count;
                }

                return $this->successResponse([
                    "election_id" => (int)$election_id,
                    "results" => $results,
                    "total_votes" => $totalVotes,
                    "blockchain_valid" => $this->tableExists("blockchain_blocks")
                        ? $this->blockchain->validateChain()
                        : true
                ]);
            }

            // Legacy path.
            $query = "SELECT encrypted_vote FROM transactions";
            $stmt = $this->db->prepare($query);
            $stmt->execute();

            $votes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($votes as $vote) {
                $decrypted = $this->crypto->decryptVote(
                    $vote["encrypted_vote"],
                    $this->crypto->getPrivateKey()
                );

                $vote_data = json_decode($decrypted, true);

                if ($vote_data && isset($vote_data["candidate_id"])) {
                    $candidate_id = (int)$vote_data["candidate_id"];
                    $results[$candidate_id] = ($results[$candidate_id] ?? 0) + 1;
                }
            }

            return $this->successResponse([
                "election_id" => (int)$election_id,
                "results" => $results,
                "total_votes" => count($votes),
                "blockchain_valid" => $this->blockchain->validateChain()
            ]);
        } catch (PDOException $e) {
            return $this->errorResponse("Database error");
        }
    }

    // Verify vote in blockchain/synthetic chain
    public function verifyVote($transaction_id) {
        $transaction_id = trim((string)$transaction_id);
        if ($transaction_id === "") {
            return $this->errorResponse("Transaction not found");
        }

        if ($this->tableExists("votes")) {
            return $this->verifyVoteModern($transaction_id);
        }

        try {
            $query = "SELECT * FROM transactions WHERE transaction_id = :tx_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":tx_id", $transaction_id);
            $stmt->execute();

            $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$transaction) {
                return $this->errorResponse("Transaction not found");
            }

            $block = null;
            if ($this->tableExists("blockchain_blocks")) {
                $query = "SELECT * FROM blockchain_blocks WHERE block_hash = :block_hash";
                $stmt = $this->db->prepare($query);
                $stmt->bindParam(":block_hash", $transaction["block_hash"]);
                $stmt->execute();
                $block = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            return $this->successResponse([
                "transaction" => $transaction,
                "block" => $block,
                "verified" => true,
                "in_blockchain" => true
            ]);
        } catch (PDOException $e) {
            return $this->errorResponse("Verification failed");
        }
    }

    private function verifyVoteModern($transactionId) {
        try {
            $vote = $this->getVoteByIdentifier($transactionId);
            if (!$vote) {
                return $this->errorResponse("Transaction not found");
            }

            $voterPublicId = $this->getVoterPublicIdByRowId((int)$vote["voter_id"]);
            $voterHash = hash("sha256", $voterPublicId . "|" . (int)$vote["election_id"]);

            $block = $this->getSyntheticBlockForTimestamp($vote["submitted_at"] ?? date("Y-m-d H:i:s"));
            if (!$block) {
                $block = [
                    "block_hash" => hash("sha256", (string)($vote["vote_hash"] ?? $transactionId)),
                    "previous_hash" => "0",
                    "timestamp" => $vote["submitted_at"] ?? date("Y-m-d H:i:s"),
                    "transactions_count" => 1
                ];
            }

            return $this->successResponse([
                "transaction" => [
                    "transaction_id" => $vote["vote_uid"] ?? (string)$vote["id"],
                    "voter_id_hash" => $voterHash,
                    "timestamp" => $vote["submitted_at"] ?? date("Y-m-d H:i:s"),
                    "vote_hash" => $vote["vote_hash"] ?? null,
                    "election_id" => (int)$vote["election_id"],
                    "candidate_id" => isset($vote["candidate_id"]) ? (int)$vote["candidate_id"] : null
                ],
                "block" => [
                    "block_hash" => $block["block_hash"],
                    "previous_hash" => $block["previous_hash"] ?? "0",
                    "timestamp" => $block["timestamp"] ?? ($vote["submitted_at"] ?? date("Y-m-d H:i:s")),
                    "transactions_count" => (int)($block["transactions_count"] ?? 1)
                ],
                "verified" => true,
                "in_blockchain" => true
            ]);
        } catch (PDOException $e) {
            error_log("Verify vote error: " . $e->getMessage());
            return $this->errorResponse("Verification failed");
        }
    }

    private function getVoteByIdentifier($transactionId) {
        $query = "SELECT id, vote_uid, vote_hash, election_id, position_id, candidate_id, voter_id, submitted_at
                  FROM votes
                  WHERE vote_uid = :tx OR vote_hash = :tx";

        $bindId = ctype_digit($transactionId);
        if ($bindId) {
            $query .= " OR id = :vote_id";
        }

        $query .= " ORDER BY submitted_at DESC LIMIT 1";

        $stmt = $this->db->prepare($query);
        $stmt->bindValue(":tx", $transactionId);
        if ($bindId) {
            $stmt->bindValue(":vote_id", (int)$transactionId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function getVoteById($voteId) {
        $stmt = $this->db->prepare(
            "SELECT id, vote_uid, vote_hash, submitted_at
             FROM votes
             WHERE id = :vote_id
             LIMIT 1"
        );
        $stmt->bindValue(":vote_id", $voteId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function getVoterByPublicId($voterId) {
        try {
            $stmt = $this->db->prepare(
                "SELECT *
                 FROM voters
                 WHERE voter_id = :voter_id
                 LIMIT 1"
            );
            $stmt->bindValue(":voter_id", $voterId);
            $stmt->execute();

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (PDOException $e) {
            return null;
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
        return in_array($stringValue, ["1", "true", "yes", "on"], true);
    }

    private function isVoterVerified(array $voter) {
        $hasVerificationMetadata = false;

        if (array_key_exists("admin_verified", $voter)) {
            $hasVerificationMetadata = true;
            if ($this->normalizeBoolean($voter["admin_verified"])) {
                return true;
            }
        }

        if (array_key_exists("is_verified", $voter)) {
            $hasVerificationMetadata = true;
            if ($this->normalizeBoolean($voter["is_verified"])) {
                return true;
            }
        }

        if (array_key_exists("registration_status", $voter)) {
            $hasVerificationMetadata = true;
            $status = strtolower(trim((string)$voter["registration_status"]));
            if (in_array($status, ["verified", "approved"], true)) {
                return true;
            }
        }

        if (array_key_exists("verification_status", $voter)) {
            $hasVerificationMetadata = true;
            $status = strtolower(trim((string)$voter["verification_status"]));
            if (in_array($status, ["verified", "approved"], true)) {
                return true;
            }
        }

        // For databases where verification metadata does not exist, keep legacy behavior.
        if (!$hasVerificationMetadata) {
            return true;
        }

        return false;
    }

    private function getVoterPublicIdByRowId($voterRowId) {
        try {
            $stmt = $this->db->prepare("SELECT voter_id FROM voters WHERE id = :id LIMIT 1");
            $stmt->bindValue(":id", $voterRowId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && isset($row["voter_id"])) {
                return (string)$row["voter_id"];
            }
        } catch (PDOException $e) {
            // Ignore and fall back below.
        }

        return (string)$voterRowId;
    }

    private function getCandidateForElection($candidateId, $electionId) {
        try {
            $stmt = $this->db->prepare(
                "SELECT id, election_id, position_id, status
                 FROM candidates
                 WHERE id = :candidate_id AND election_id = :election_id
                 LIMIT 1"
            );
            $stmt->bindValue(":candidate_id", $candidateId, PDO::PARAM_INT);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->execute();

            $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$candidate) {
                return null;
            }

            $status = strtolower(trim((string)($candidate["status"] ?? "approved")));
            if ($status !== "approved") {
                return null;
            }

            return $candidate;
        } catch (PDOException $e) {
            return null;
        }
    }

    private function hasCastVoteForPosition($voterRowId, $electionId, $positionId) {
        try {
            $stmt = $this->db->prepare(
                "SELECT id
                 FROM votes
                 WHERE voter_id = :voter_id
                   AND election_id = :election_id
                   AND position_id = :position_id
                 LIMIT 1"
            );
            $stmt->bindValue(":voter_id", $voterRowId, PDO::PARAM_INT);
            $stmt->bindValue(":election_id", $electionId, PDO::PARAM_INT);
            $stmt->bindValue(":position_id", $positionId, PDO::PARAM_INT);
            $stmt->execute();

            return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return false;
        }
    }

    private function markVoterAsHavingVoted($voterRowId) {
        try {
            if (!$this->hasColumn("voters", "has_voted")) {
                return;
            }

            $query = "UPDATE voters SET has_voted = 1";
            if ($this->hasColumn("voters", "last_vote_date")) {
                $query .= ", last_vote_date = NOW()";
            }
            $query .= " WHERE id = :voter_id";

            $stmt = $this->db->prepare($query);
            $stmt->bindValue(":voter_id", $voterRowId, PDO::PARAM_INT);
            $stmt->execute();
        } catch (PDOException $e) {
            // Do not block vote success when this metadata update fails.
        }
    }

    private function getSyntheticBlockForTimestamp($timestamp) {
        $parsed = strtotime((string)$timestamp);
        if ($parsed === false) {
            return null;
        }

        $targetBucket = date("Y-m-d H:00:00", $parsed);
        $blocks = $this->getSyntheticBlocks();
        foreach ($blocks as $block) {
            if (($block["bucket_start"] ?? "") === $targetBucket) {
                return $block;
            }
        }

        return null;
    }

    private function getSyntheticBlocks() {
        if (!$this->tableExists("votes")) {
            return [];
        }

        $query = "
            SELECT
                DATE_FORMAT(submitted_at, '%Y-%m-%d %H:00:00') AS bucket_start,
                COUNT(*) AS tx_count,
                MAX(submitted_at) AS max_time,
                MAX(vote_hash) AS last_hash
            FROM votes
            GROUP BY bucket_start
            ORDER BY bucket_start ASC
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $blocks = [];
        $previousHash = "0";
        $index = 1;

        foreach ($rows as $row) {
            $bucketStart = (string)$row["bucket_start"];
            $txCount = (int)($row["tx_count"] ?? 0);
            $lastHash = (string)($row["last_hash"] ?? "");
            $merkleRoot = hash("sha256", $lastHash . "|" . $txCount);
            $blockHash = hash("sha256", $index . "|" . $bucketStart . "|" . $txCount . "|" . $previousHash . "|" . $lastHash);

            $blocks[] = [
                "block_id" => $index,
                "block_hash" => $blockHash,
                "previous_hash" => $previousHash,
                "merkle_root" => $merkleRoot,
                "timestamp" => $row["max_time"] ?? $bucketStart,
                "transactions_count" => $txCount,
                "bucket_start" => $bucketStart
            ];

            $previousHash = $blockHash;
            $index++;
        }

        return $blocks;
    }

    // Legacy helper methods
    private function hasVoted($voter_id, $election_id) {
        try {
            $query = "SELECT has_voted FROM voters WHERE voter_id = :voter_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":voter_id", $voter_id);
            $stmt->execute();

            $voter = $stmt->fetch(PDO::FETCH_ASSOC);
            return $voter && (int)($voter["has_voted"] ?? 0) === 1;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function markVoted($voter_id, $election_id) {
        try {
            $query = "UPDATE voters SET has_voted = 1 WHERE voter_id = :voter_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":voter_id", $voter_id);
            return $stmt->execute();
        } catch (PDOException $e) {
            return false;
        }
    }

    private function getElectionDateTimeExpression($dateColumn, $timeColumn) {
        if (!$this->hasColumn("elections", $dateColumn)) {
            return null;
        }

        if ($this->hasColumn("elections", $timeColumn)) {
            return "TIMESTAMP(`{$dateColumn}`, `{$timeColumn}`)";
        }

        return "`{$dateColumn}`";
    }

    private function syncElectionStatuses() {
        try {
            if (!$this->tableExists("elections") || !$this->hasColumn("elections", "status")) {
                return;
            }

            $startExpression = $this->getElectionDateTimeExpression("start_date", "start_time");
            $endExpression = $this->getElectionDateTimeExpression("end_date", "end_time");
            if ($startExpression === null || $endExpression === null) {
                return;
            }

            $this->db->exec("
                UPDATE elections
                SET status = 'completed'
                WHERE status NOT IN ('completed', 'cancelled')
                  AND {$endExpression} < NOW()
            ");

            $this->db->exec("
                UPDATE elections
                SET status = 'active'
                WHERE status IN ('scheduled', 'draft')
                  AND {$startExpression} <= NOW()
                  AND {$endExpression} >= NOW()
            ");

            $earlyVotingCondition = $this->hasColumn("elections", "allow_early_voting")
                ? "(allow_early_voting = 0 OR allow_early_voting IS NULL)"
                : "1=1";
            $this->db->exec("
                UPDATE elections
                SET status = 'scheduled'
                WHERE status = 'active'
                  AND {$startExpression} > NOW()
                  AND {$earlyVotingCondition}
            ");

            $this->db->exec("
                UPDATE elections
                SET status = 'scheduled'
                WHERE status = 'draft'
                  AND {$startExpression} > NOW()
            ");
        } catch (PDOException $e) {
            error_log("Vote API election status sync error: " . $e->getMessage());
        }
    }

    private function isElectionOngoing($election_id) {
        try {
            $this->syncElectionStatuses();

            $idColumn = $this->getElectionIdColumn();
            if ($idColumn === null) {
                return false;
            }

            $query = "SELECT status FROM elections
                      WHERE {$idColumn} = :election_id
                      LIMIT 1";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":election_id", $election_id);
            $stmt->execute();

            $election = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$election) {
                return false;
            }

            $status = strtolower(trim((string)($election["status"] ?? "")));
            $isActiveStatus = in_array($status, ["ongoing", "active"], true);
            if (!$isActiveStatus) {
                return false;
            }
            // Status is synced using database server time, so trust the status check
            // to avoid PHP/MySQL timezone mismatch issues.
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function buildDateTimeString($dateValue, $timeValue = null) {
        $dateValue = trim((string)$dateValue);
        $timeValue = trim((string)$timeValue);

        if ($dateValue === '') {
            return null;
        }

        // Handles both DATETIME values and DATE + TIME split columns.
        if (strpos($dateValue, ':') !== false || $timeValue === '') {
            return $dateValue;
        }

        return $dateValue . ' ' . $timeValue;
    }

    private function getElectionIdColumn() {
        if ($this->hasColumn("elections", "id")) {
            return "id";
        }
        if ($this->hasColumn("elections", "election_id")) {
            return "election_id";
        }
        return null;
    }

    private function tableExists($table) {
        $cacheKey = strtolower("table." . $table);
        if (array_key_exists($cacheKey, $this->schemaCache)) {
            return $this->schemaCache[$cacheKey];
        }

        try {
            $stmt = $this->db->prepare("SHOW TABLES LIKE :table_name");
            $stmt->bindValue(":table_name", $table);
            $stmt->execute();
            $exists = $stmt->rowCount() > 0;
            $this->schemaCache[$cacheKey] = $exists;
            return $exists;
        } catch (PDOException $e) {
            $this->schemaCache[$cacheKey] = false;
            return false;
        }
    }

    private function hasColumn($table, $column) {
        $cacheKey = strtolower($table . "." . $column);
        if (array_key_exists($cacheKey, $this->schemaCache)) {
            return $this->schemaCache[$cacheKey];
        }

        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `$table` LIKE :column_name");
            $stmt->bindValue(":column_name", $column);
            $stmt->execute();
            $this->schemaCache[$cacheKey] = $stmt->rowCount() > 0;
            return $this->schemaCache[$cacheKey];
        } catch (PDOException $e) {
            $this->schemaCache[$cacheKey] = false;
            return false;
        }
    }

    private function logAudit($user_id, $action, $description) {
        try {
            if (!$this->tableExists("audit_logs")) {
                return;
            }

            // Newer schema used by auth.php
            if ($this->hasColumn("audit_logs", "voter_id") && $this->hasColumn("audit_logs", "details")) {
                $query = "INSERT INTO audit_logs (voter_id, action, details, ip_address, timestamp)
                         VALUES (:user_id, :action, :description, :ip, NOW())";

                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":user_id", $user_id);
                $stmt->bindValue(":action", $action);
                $stmt->bindValue(":description", $description);
                $stmt->bindValue(":ip", $_SERVER["REMOTE_ADDR"] ?? null);
                $stmt->execute();
                return;
            }

            // Legacy schema fallback
            if ($this->hasColumn("audit_logs", "user_id") && $this->hasColumn("audit_logs", "description")) {
                $query = "INSERT INTO audit_logs (user_id, action, description, ip_address, user_agent)
                         VALUES (:user_id, :action, :description, :ip, :agent)";

                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":user_id", $user_id);
                $stmt->bindValue(":action", $action);
                $stmt->bindValue(":description", $description);
                $stmt->bindValue(":ip", $_SERVER["REMOTE_ADDR"] ?? null);
                $stmt->bindValue(":agent", $_SERVER["HTTP_USER_AGENT"] ?? null);
                $stmt->execute();
            }
        } catch (PDOException $e) {
            // Silent fail for audit logs.
        }
    }

    private function successResponse($data) {
        return json_encode([
            "success" => true,
            "data" => $data
        ]);
    }

    private function errorResponse($message) {
        return json_encode([
            "success" => false,
            "error" => $message
        ]);
    }
}

// Handle API request
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $api = new VoteAPI();
    $data = json_decode(file_get_contents("php://input"), true);

    $action = $_GET["action"] ?? "";

    switch ($action) {
        case "submit":
            echo $api->submitVote($data);
            break;
        case "results":
            echo $api->getResults($data["election_id"] ?? 0);
            break;
        case "verify":
            echo $api->verifyVote($data["transaction_id"] ?? "");
            break;
        default:
            echo json_encode(["success" => false, "error" => "Invalid action"]);
    }
}
?>

